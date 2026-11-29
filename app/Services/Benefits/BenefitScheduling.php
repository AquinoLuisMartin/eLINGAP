<?php

namespace App\Services\Benefits;

use App\Enums\BenefitStatus;
use App\Jobs\Benefits\PrepareBenefitRecipients;
use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\BenefitScheduleRecipient;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BenefitScheduling
{
    public function __construct(private BenefitEligibility $eligibility, private BenefitAssignment $assignments, private ExpandedCentenarianEligibility $centenarians) {}

    public function create(Program $program, array $data): BenefitSchedule
    {
        Gate::authorize('manage', BenefitSchedule::class);

        return DB::transaction(function () use ($program, $data) {
            $program = Program::query()->lockForUpdate()->findOrFail($program->id);
            abort_unless($program->status === 'ACTIVE', 422, 'Activate the program first.');
            $rules = $this->eligibility->rulesFor($program);
            $on = Carbon::parse($data['eligibility_on']);
            if (filled($data['ends_at'] ?? null)) {
                $start = Carbon::parse($data['scheduled_at']);
                $end = Carbon::parse($data['ends_at']);
                if ($end->lte($start) || ! $end->isSameDay($start)) {
                    throw ValidationException::withMessages(['form.ends_at' => 'Choose an end time after the start time on the same payout date.']);
                }
            }
            $this->eligibility->periods($rules, $on, $data['period_key']);
            if (isset($rules['payout_month']) && (int) Carbon::parse($data['scheduled_at'])->month !== (int) $rules['payout_month']) {
                throw ValidationException::withMessages(['scheduled_at' => 'Schedule this program in its configured payout month.']);
            }
            $barangays = array_unique($data['barangay_ids'] ?? []);
            if ($barangays && Barangay::query()->whereIn('id', $barangays)->where('is_active', true)->count() !== count($barangays)) {
                throw ValidationException::withMessages(['form.barangay_ids' => 'Select active barangays only.']);
            }
            if ($amount = $this->eligibility->fixedAmount($program)) {
                $data['amount'] = $amount;
                $data['eligibility_on'] = Carbon::parse($data['scheduled_at'])->toDateString();
            }
            $snapshot = [...$rules, 'government_level' => $program->government_level, 'program_name' => $program->name];
            $schedule = BenefitSchedule::create([...$data, 'program_id' => $program->id, 'reference_number' => 'SCH-'.Str::ulid(), 'rule_snapshot' => $snapshot, 'created_by' => auth()->id()]);
            $this->prepare($schedule);
            BenefitAudit::record('benefit.schedule_created', $schedule, ['program_id' => $program->id, 'period' => $schedule->period_key]);

            return $schedule;
        });
    }

    public function prepare(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            Program::query()->lockForUpdate()->findOrFail($schedule->program_id);
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409, 'Only draft schedules may generate recipients.');
            abort_if($schedule->rule_snapshot['merged_december_schedule'] ?? false, 422, 'Generate new recipients in a December Assistance schedule.');
            $rules = $this->eligibility->rulesFor($schedule->program, $schedule->rule_snapshot);
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'Activate the program first.');
            if (isset($rules['payout_month']) && (int) $schedule->scheduled_at->timezone(config('app.timezone'))->month !== (int) $rules['payout_month']) {
                throw ValidationException::withMessages(['scheduled_at' => 'Create a draft in the configured payout month.']);
            }
            $this->eligibility->periods($rules, $this->eligibility->preparationDate($schedule, $rules), $schedule->period_key);
            $token = (string) Str::uuid();
            $schedule->forceFill(['preparation_token' => $token, 'preparation_failed_at' => null, 'preparation_cursor' => 0, 'preparation_max_id' => SeniorCitizen::query()->max('id') ?? 0])->save();
            if (config('queue.default') === 'sync' && ! app()->isProduction()) {
                $cursor = 0;
                do {
                    $cursor = app(BenefitRecipientPreparation::class)->process($schedule->id, $token, $cursor, auth()->id(), false);
                } while ($cursor !== null);
            } else {
                PrepareBenefitRecipients::dispatch($schedule->id, $token, 0, auth()->id())->onConnection('database-atomic')->beforeCommit();
            }
        });
    }

    public function review(BenefitEntitlement $entitlement, bool $include, string $note): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($entitlement, $include, $note): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($entitlement->benefit_schedule_id);
            $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            abort_unless($schedule->status === 'DRAFT' && ! $schedule->preparation_token && ! $schedule->preparation_failed_at && $entitlement->benefit_schedule_id === $schedule->id, 409, 'Wait for recipient preparation to finish.');
            if ($include) {
                $senior = SeniorCitizen::query()->lockForUpdate()->findOrFail($entitlement->senior_citizen_id);
                $rules = $this->eligibility->rulesFor($schedule->program, $entitlement->rule_snapshot);
                $date = isset($rules['claim_window_months']) ? $this->eligibility->preparationDate($schedule, $rules) : $entitlement->eligibility_on;
                if ($reason = $this->eligibility->reason($senior, $rules, $date, $entitlement->milestone_age)) {
                    throw ValidationException::withMessages(['review' => $reason]);
                }
                if (! $this->eligibility->barangayIsIncluded($senior, $schedule)) {
                    throw ValidationException::withMessages(['review' => 'The senior is outside the selected barangays.']);
                }
                if ($entitlement->reviewed_at && $entitlement->reviewed_by === auth()->id() && $entitlement->review_note === $note) {
                    return;
                }
            } else {
                abort_if(trim($note) === '', 422, 'An exclusion reason is required.');
                $schedule->recipients()->updateOrCreate(['benefit_entitlement_id' => $entitlement->id], ['outcome' => 'EXCLUDED']);
            }
            $entitlement->update(['reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $note, 'benefit_schedule_id' => $include ? $schedule->id : null]);
            BenefitAudit::record('benefit.recipient_reviewed', $entitlement, ['included' => $include, 'schedule_id' => $schedule->id, 'note' => $note]);
        });
    }

    public function publish(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            Program::query()->lockForUpdate()->findOrFail($schedule->program_id);
            $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409);
            abort_if($schedule->preparation_token, 409, 'Wait for recipient preparation to finish before publishing.');
            abort_if($schedule->preparation_failed_at, 409, 'Refresh the eligibility list before publishing.');
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'The program is not active.');
            $requiresReview = $this->eligibility->requiresRecipientReview($schedule);
            $recipientCount = $schedule->entitlements()->count();
            if (! $recipientCount || $schedule->entitlements()->where(fn ($query) => $query->whereNull('amount')
                ->orWhere('status', '!=', BenefitStatus::Pending)->when($requiresReview, fn ($query) => $query->orWhereNull('reviewed_at')))->exists()) {
                throw ValidationException::withMessages(['publish' => $requiresReview
                    ? 'Review every included recipient and set an amount before publishing.'
                    : 'The schedule must have eligible recipients with funded, pending benefits before publishing.']);
            }
            $requiredFunds = $schedule->entitlements()->sum('amount');
            $enrolledOnly = $this->eligibility->rulesFor($schedule->program, $schedule->rule_snapshot)['enrolled_only'] ?? false;
            if (round((float) $requiredFunds, 2) > (float) $schedule->available_funds) {
                throw ValidationException::withMessages(['publish' => $requiresReview
                    ? 'Available funds cannot cover this list. Exclude recipients to keep their benefits pending.'
                    : 'Available funds cannot cover this list. Increase the available funds or schedule a smaller group of barangays.']);
            }
            $schedule->entitlements()->with(['seniorCitizen' => fn ($query) => $query->orderBy('id')->lockForUpdate(), 'seniorCitizen.activeAssignments', 'seniorCitizen.barangay'])->lockForUpdate()->chunkById(200, function ($entries) use ($schedule, $enrolledOnly): void {
                foreach ($entries as $entry) {
                    $senior = $entry->seniorCitizen;
                    $rules = $this->eligibility->rulesFor($schedule->program, $entry->rule_snapshot);
                    $date = isset($rules['claim_window_months']) ? $this->eligibility->preparationDate($schedule, $rules) : $entry->eligibility_on;
                    if ($reason = $this->eligibility->reason($senior, $rules, $date, $entry->milestone_age)) {
                        throw ValidationException::withMessages(['publish' => $reason]);
                    }
                    if ($reason = $this->eligibility->mergedDecemberReason($schedule, $senior, $entry)) {
                        throw ValidationException::withMessages(['publish' => $reason]);
                    }
                    if (($entry->rule_snapshot['merged_december_year'] ?? false) && $this->eligibility->hasDecemberClaim($senior, $this->eligibility->decemberClaimYear($entry))) {
                        throw ValidationException::withMessages(['publish' => 'December assistance was already claimed for this year.']);
                    }
                    if (! $this->eligibility->barangayIsIncluded($senior, $schedule)) {
                        throw ValidationException::withMessages(['publish' => 'A recipient is outside the selected barangays.']);
                    }
                    if ($schedule->program->benefit_code === Program::EXPANDED_CENTENARIANS) {
                        if ($this->centenarians->hasLegacyPayout($entry, $senior)) {
                            throw ValidationException::withMessages(['publish' => 'A recipient already has a payout for this milestone.']);
                        }

                        continue;
                    }
                    if ($schedule->program->benefit_code === Program::PROVINCIAL_CENTENARIAN && $this->centenarians->hasLegacyPayout($entry, $senior)) {
                        throw ValidationException::withMessages(['publish' => 'A recipient already has a payout for this milestone.']);
                    }
                    $assigned = $senior->activeAssignments->contains('program_id', $schedule->program_id);
                    if ($enrolledOnly && ! $assigned) {
                        throw ValidationException::withMessages(['publish' => 'A recipient is no longer enrolled in this program.']);
                    }
                    $this->assignments->ensurePensionAvailable($senior, $schedule->program);
                    if (! $assigned && (! in_array($schedule->program->benefit_code, Program::DECEMBER_PROGRAMS, true)
                        || $this->eligibility->reason($senior, $schedule->rule_snapshot, today()) === null)) {
                        $this->assignments->assign($senior, $schedule->program);
                        $senior->setRelation('activeAssignments', $senior->activeAssignments()->get());
                    }
                }
                $now = now();
                BenefitScheduleRecipient::query()->upsert($entries->map(fn ($entry) => [
                    'benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id,
                    'outcome' => 'PENDING', 'created_at' => $now, 'updated_at' => $now,
                ])->all(), ['benefit_schedule_id', 'benefit_entitlement_id'], ['outcome', 'updated_at']);
            });
            $schedule->forceFill(['status' => 'APPROVED', 'published_at' => now()])->save();
            BenefitAudit::record('benefit.schedule_published', $schedule, ['recipient_count' => $recipientCount, 'amount' => $requiredFunds]);
        }, 3);
    }

    public function start(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->isPublished() && ! $schedule->isOngoing() && $schedule->scheduled_at->lte(now()), 409, 'Start a published payout once its scheduled time has arrived.');
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'The program is not active.');
            $schedule->forceFill(['started_at' => now()])->save();
            BenefitAudit::record('benefit.schedule_started', $schedule);
        });
    }

    public function fund(BenefitSchedule $schedule, ?string $amount, string $funds): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        validator(['amount' => $amount, 'funds' => $funds], [
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'funds' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
        ])->validate();
        DB::transaction(function () use ($schedule, $amount, $funds): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409, 'Published funding and amounts are immutable.');
            $schedule->fill(['amount' => $amount, 'available_funds' => $funds]);
            if (! $schedule->isDirty(['amount', 'available_funds'])) {
                return;
            }
            $schedule->save();
            if ($amount !== null) {
                $schedule->entitlements()->whereNull('amount')->update(['amount' => $amount]);
            }
            BenefitAudit::record('benefit.schedule_funded', $schedule, ['amount' => $amount, 'available_funds' => $funds]);
        });
    }

    public function cancel(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409);
            $schedule->entitlements()->update(['benefit_schedule_id' => null, 'status' => BenefitStatus::Pending->value, 'reviewed_at' => null, 'reviewed_by' => null]);
            $schedule->recipients()->update(['outcome' => 'PENDING']);
            $schedule->forceFill(['status' => 'CANCELLED', 'preparation_token' => null])->save();
            BenefitAudit::record('benefit.schedule_cancelled', $schedule);
        });
    }

    public function close(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->canProcess(), 409, 'Start the payout before closing it.');
            $schedule->entitlements()->whereIn('status', [BenefitStatus::Pending, BenefitStatus::Unpaid])->update(['status' => BenefitStatus::Unclaimed->value]);
            $schedule->recipients()->whereHas('entitlement', fn ($query) => $query->where('status', BenefitStatus::Unclaimed))->update(['outcome' => 'UNCLAIMED']);
            $schedule->update(['status' => 'CLOSED', 'closed_at' => now()]);
            BenefitAudit::record('benefit.schedule_closed', $schedule);
        });
    }

    public function reschedule(BenefitEntitlement $entitlement, BenefitSchedule $target): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($entitlement, $target): void {
            $scheduleIds = array_filter([$entitlement->benefit_schedule_id, $target->id]);
            $schedules = BenefitSchedule::query()->whereIn('id', $scheduleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $schedules->get($target->id);
            $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            abort_unless($target->status === 'DRAFT' && $target->program_id === $entitlement->program_id, 422, 'Use a draft schedule for the same program.');
            abort_if($target->preparation_token || $target->preparation_failed_at, 409, 'Finish preparing the destination list before rescheduling.');
            abort_if($entitlement->status === BenefitStatus::Claimed, 409, 'Claimed benefits cannot be rescheduled.');
            if ($entitlement->benefit_schedule_id) {
                abort_unless($schedules->get($entitlement->benefit_schedule_id)?->status === 'CLOSED', 409, 'Close the previous schedule before rescheduling.');
                abort_unless($entitlement->status === BenefitStatus::Unclaimed, 409, 'Only unclaimed benefits from a completed payout can be rescheduled.');
            }
            $senior = $entitlement->seniorCitizen;
            abort_unless($this->eligibility->barangayIsIncluded($senior, $target), 422, 'The barangay is outside this batch.');
            $date = isset($entitlement->rule_snapshot['claim_window_months']) ? $target->scheduled_at->copy()->startOfDay() : $entitlement->eligibility_on;
            if ($reason = $this->eligibility->reason($senior, $entitlement->rule_snapshot, $date, $entitlement->milestone_age)) {
                throw ValidationException::withMessages(['reschedule' => $reason]);
            }
            if ($reason = $this->eligibility->mergedDecemberReason($target, $senior, $entitlement)) {
                throw ValidationException::withMessages(['reschedule' => $reason]);
            }
            if (isset($entitlement->rule_snapshot['merged_december_year'])) {
                $year = $this->eligibility->decemberClaimYear($entitlement);
                if ($this->eligibility->hasDecemberClaim($senior, $year) || $target->entitlements()->where('senior_citizen_id', $senior->id)
                    ->where(fn ($query) => $query->where('period_key', $year)->orWhere('rule_snapshot->merged_december_year', $year))->exists()) {
                    throw ValidationException::withMessages(['reschedule' => 'This beneficiary already has December assistance for the same year.']);
                }
            }
            $entitlement->update(['benefit_schedule_id' => $target->id, 'status' => BenefitStatus::Pending, 'reviewed_at' => null, 'reviewed_by' => null, 'amount' => $entitlement->amount ?? $target->amount]);
            BenefitAudit::record('benefit.rescheduled', $entitlement, ['schedule_id' => $target->id, 'original_period' => $entitlement->period_key]);
        });
    }
}
