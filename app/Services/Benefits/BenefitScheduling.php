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
            $data['barangay_ids'] = array_values($barangays);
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
            abort_if($schedule->isFollowUp(), 409, 'Follow-up payouts use the unclaimed beneficiaries from the original batch.');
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

    public function publish(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            Program::query()->lockForUpdate()->findOrFail($schedule->program_id);
            $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409);
            if ($schedule->needsSchedulingDetails()) {
                throw ValidationException::withMessages(['publish' => 'Set the new payout date, time, and venue before publishing.']);
            }
            abort_if($schedule->preparation_token, 409, 'Wait for recipient preparation to finish before publishing.');
            abort_if($schedule->preparation_failed_at, 409, 'Refresh the eligibility list before publishing.');
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'The program is not active.');
            $schedule->entitlements()->where('status', BenefitStatus::Pending)
                ->whereHas('seniorCitizen', fn ($query) => $query->where('status', 'DECEASED')->whereNotNull('death_declared_at'))
                ->whereDoesntHave('payments', fn ($query) => $query->whereNull('reversed_at'))->update(['benefit_schedule_id' => null]);
            $recipientCount = $schedule->entitlements()->count();
            if (! $recipientCount || $schedule->entitlements()->where(fn ($query) => $query->whereNull('amount')
                ->orWhere('status', '!=', BenefitStatus::Pending))->exists()) {
                throw ValidationException::withMessages(['publish' => 'The schedule must have eligible recipients with pending benefits and payout amounts before publishing.']);
            }
            if ($schedule->entitlements()->whereHas('payments', fn ($query) => $query->whereNull('reversed_at'))->exists()) {
                throw ValidationException::withMessages(['publish' => 'A recipient has already been paid for this benefit.']);
            }
            $requiredFunds = $schedule->entitlements()->sum('amount');
            $enrolledOnly = $this->eligibility->rulesFor($schedule->program, $schedule->rule_snapshot)['enrolled_only'] ?? false;
            $schedule->entitlements()->with(['seniorCitizen' => fn ($query) => $query->orderBy('id')->lockForUpdate(), 'seniorCitizen.activeAssignments', 'seniorCitizen.barangay'])->lockForUpdate()->chunkById(200, function ($entries) use ($schedule, $enrolledOnly): void {
                $decemberConflicts = [];
                if (in_array($schedule->program->benefit_code, Program::DECEMBER_PROGRAMS, true)) {
                    foreach ($entries->groupBy($this->eligibility->decemberClaimYear(...)) as $year => $yearEntries) {
                        $seniorIds = $yearEntries->pluck('senior_citizen_id');
                        $decemberConflicts[$year] = $this->eligibility->decemberClaims((string) $year)->whereIn('senior_citizen_id', $seniorIds)->select('senior_citizen_id')
                            ->union($this->eligibility->otherDecemberBatch((string) $year, $schedule->id)->whereIn('senior_citizen_id', $seniorIds)->select('senior_citizen_id'))
                            ->union($this->eligibility->legacyDecemberClaims((string) $year)->whereIn('senior_citizen_id', $seniorIds)->select('senior_citizen_id'))
                            ->pluck('senior_citizen_id')->flip();
                    }
                }
                foreach ($entries as $entry) {
                    $senior = $entry->seniorCitizen;
                    $rules = $this->eligibility->rulesFor($schedule->program, $entry->rule_snapshot);
                    $date = isset($rules['claim_window_months']) ? $this->eligibility->preparationDate($schedule, $rules) : $entry->eligibility_on;
                    if ($reason = $this->eligibility->payoutReason($senior, $schedule->program, $rules, $date, $entry->milestone_age)) {
                        throw ValidationException::withMessages(['publish' => $reason]);
                    }
                    if ($reason = $this->eligibility->mergedDecemberReason($schedule, $senior, $entry)) {
                        throw ValidationException::withMessages(['publish' => $reason]);
                    }
                    if (($decemberConflicts[$this->eligibility->decemberClaimYear($entry)] ?? null)?->has($senior->id)) {
                        throw ValidationException::withMessages(['publish' => 'December assistance is already scheduled or claimed for this year.']);
                    }
                    if (! $this->eligibility->barangayIsIncluded($senior, $schedule)) {
                        throw ValidationException::withMessages(['publish' => 'A recipient is outside the selected barangays.']);
                    }
                    $assigned = $senior->activeAssignments->contains('program_id', $schedule->program_id);
                    if ($enrolledOnly && ! $assigned) {
                        throw ValidationException::withMessages(['publish' => 'A recipient is no longer enrolled in this program.']);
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
                    'outcome' => 'UNCLAIMED', 'allocated_amount' => $entry->amount, 'created_at' => $now, 'updated_at' => $now,
                ])->all(), ['benefit_schedule_id', 'benefit_entitlement_id'], ['outcome', 'allocated_amount', 'updated_at']);
            });
            $schedule->entitlements()->update(['status' => BenefitStatus::Unclaimed]);
            $schedule->forceFill(['status' => 'APPROVED', 'published_at' => now()])->save();
            BenefitAudit::record('benefit.schedule_published', $schedule, ['recipient_count' => $recipientCount, 'amount' => $requiredFunds]);
        }, 3);
    }

    public function start(BenefitSchedule $schedule): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule): void {
            $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->isScheduled(), 409, 'Only scheduled payouts can be started.');
            abort_unless($schedule->entitlements()->exists(), 422, 'Include at least one beneficiary before starting.');
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'The program is not active.');
            $schedule->forceFill(['started_at' => now(), 'started_by' => auth()->id()])->save();
            BenefitAudit::record('benefit.schedule_started', $schedule);
        });
    }

    public function edit(BenefitSchedule $schedule, array $data): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $data = validator($data, [
            'batch_name' => ['required', 'string', 'max:100'], 'location' => ['required', 'string', 'max:250'],
            'scheduled_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:scheduled_at'],
            'remarks' => ['nullable', 'string', 'max:1500'],
        ])->validate();
        $start = Carbon::parse($data['scheduled_at']);
        $end = Carbon::parse($data['ends_at']);
        if (! $start->isSameDay($end)) {
            throw ValidationException::withMessages(['edit.ends_at' => 'Choose an end time on the same payout date.']);
        }
        DB::transaction(function () use ($schedule, $data, $start): void {
            Program::query()->lockForUpdate()->findOrFail($schedule->program_id);
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->canEdit() && ! $schedule->preparation_token, 409, 'The payout can only be edited before processing.');
            if ($schedule->isFollowUp() && $start->lte(now())) {
                throw ValidationException::withMessages(['edit.scheduled_at' => 'Choose a future date and time for the follow-up payout.']);
            }
            $rules = $this->eligibility->rulesFor($schedule->program, $schedule->rule_snapshot);
            if ((isset($rules['payout_month']) && $start->month !== (int) $rules['payout_month']) || $start->lt($schedule->eligibility_on)) {
                throw ValidationException::withMessages(['edit.scheduled_at' => 'Choose a date that satisfies the program payout month and eligibility date.']);
            }
            $schedule->fill($data)->save();
            BenefitAudit::record('benefit.schedule_edited', $schedule, ['fields' => array_keys($schedule->getChanges())]);
        }, 3);
    }

    public function rescheduleScheduled(BenefitSchedule $schedule, array $data): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule, $data): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->isScheduled(), 409, 'Only scheduled payouts can be rescheduled here.');
            $data = validator($data, [
                'date' => ['required', 'date_format:Y-m-d'],
                'start_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
                'location' => ['required', 'string', 'max:250'],
            ], ['end_time.after' => 'Choose an end time after the start time.'])->validate();
            $start = Carbon::parse($data['date'].' '.$data['start_time']);
            $end = Carbon::parse($data['date'].' '.$data['end_time']);

            if ($schedule->entitlements()->whereNotNull('release_held_by')->exists()) {
                throw ValidationException::withMessages(['reschedule' => 'Resolve reserved releases before rescheduling this payout.']);
            }
            $rules = $this->eligibility->rulesFor($schedule->program, $schedule->rule_snapshot);
            if ($start->lte(now()) || $start->lt($schedule->eligibility_on)
                || (isset($rules['payout_month']) && $start->month !== (int) $rules['payout_month'])) {
                throw ValidationException::withMessages(['date' => 'Choose a future time on an eligible payout date for this program.']);
            }

            $previous = $schedule->only(['scheduled_at', 'ends_at', 'location']);
            $schedule->fill([
                'scheduled_at' => $start, 'ends_at' => $end, 'location' => mb_strtoupper($data['location']),
            ])->save();
            BenefitAudit::record('benefit.schedule_rescheduled', $schedule, [
                'previous' => $previous, 'current' => $schedule->only(['scheduled_at', 'ends_at', 'location']),
            ]);
        }, 3);
    }

    public function fund(BenefitSchedule $schedule, ?string $amount): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        validator(['amount' => $amount], [
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
        ])->validate();
        DB::transaction(function () use ($schedule, $amount): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->status === 'DRAFT', 409, 'Published payout amounts are immutable.');
            $schedule->fill(['amount' => $amount]);
            if (! $schedule->isDirty('amount')) {
                return;
            }
            $schedule->save();
            if ($amount !== null) {
                $schedule->entitlements()->whereNull('amount')->update(['amount' => $amount]);
            }
            BenefitAudit::record('benefit.schedule_funded', $schedule, ['amount' => $amount]);
        });
    }

    public function cancel(BenefitSchedule $schedule, bool $published = false): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($schedule, $published): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($published ? $schedule->isScheduled() : $schedule->status === 'DRAFT', 409);
            if ($schedule->entitlements()->whereNotNull('release_held_by')->exists()) {
                throw ValidationException::withMessages(['cancelPayout' => 'Resolve reserved releases before cancelling this payout.']);
            }
            if ($published) {
                $schedule->entitlements()->select(['id', 'status', 'amount'])->withExists([
                    'payments as confirmed_payment_exists' => fn ($query) => $query->whereNull('reversed_at'),
                ])->chunkById(200, function ($entries) use ($schedule): void {
                    $now = now();
                    BenefitScheduleRecipient::query()->upsert($entries->map(fn ($entry) => [
                        'benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id,
                        'outcome' => $entry->confirmed_payment_exists || $entry->status === BenefitStatus::Claimed
                            ? BenefitStatus::Claimed->value : BenefitStatus::Unclaimed->value,
                        'allocated_amount' => $entry->amount, 'created_at' => $now, 'updated_at' => $now,
                    ])->all(), ['benefit_schedule_id', 'benefit_entitlement_id'], ['outcome', 'allocated_amount', 'updated_at']);
                });
            } else {
                $schedule->recipients()->update(['outcome' => 'PENDING']);
            }
            $schedule->entitlements()->whereIn('status', [BenefitStatus::Pending, BenefitStatus::Unpaid, BenefitStatus::Unclaimed])
                ->whereDoesntHave('payments', fn ($query) => $query->whereNull('reversed_at'))
                ->update(['benefit_schedule_id' => null, 'status' => BenefitStatus::Pending->value, 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null]);
            $schedule->forceFill(['status' => 'CANCELLED', 'preparation_token' => null, 'preparation_failed_at' => null])->save();
            BenefitAudit::record('benefit.schedule_cancelled', $schedule);
        }, 3);
    }

    public function finalize(BenefitSchedule $schedule, bool $confirmed, array $reviewedSummary): ?BenefitSchedule
    {
        return $this->complete($schedule, $confirmed, $reviewedSummary, followUp: true);
    }

    public function close(BenefitSchedule $schedule, bool $confirmed, ?array $reviewedSummary = null): void
    {
        $this->complete($schedule, $confirmed, $reviewedSummary, followUp: false);
    }

    private function createFollowUp(BenefitSchedule $schedule): ?BenefitSchedule
    {
        $outstanding = $schedule->entitlements()
            ->whereIn('id', $schedule->recipients()->where('outcome', 'UNCLAIMED')->select('benefit_entitlement_id'))
            ->whereDoesntHave('payments', fn ($query) => $query->whereNull('reversed_at'));
        if (! $outstanding->exists()) {
            return null;
        }

        $rules = $schedule->rule_snapshot ?? [];
        unset($rules['original_payout_on']);
        $draft = BenefitSchedule::create([
            ...$schedule->only(['program_id', 'period_key', 'eligibility_on', 'scheduled_at', 'barangay_ids', 'requirements', 'allow_representative', 'amount']),
            'reference_number' => 'SCH-'.Str::ulid(),
            'batch_name' => 'Follow-up for '.$schedule->reference_number,
            'location' => '',
            'rule_snapshot' => [...$rules, 'follow_up_of' => $schedule->id],
            'created_by' => auth()->id(),
        ]);
        $now = now();
        BenefitScheduleRecipient::query()->insertUsing(
            ['benefit_schedule_id', 'benefit_entitlement_id', 'outcome', 'allocated_amount', 'created_at', 'updated_at'],
            (clone $outstanding)->selectRaw(
                "?::bigint, id, case when status = 'UNCLAIMED' then 'UNCLAIMED' else 'PENDING' end, amount, ?::timestamptz, ?::timestamptz",
                [$draft->id, $now, $now],
            )->getQuery()->toBase(),
        );
        $count = $outstanding->update([
            'benefit_schedule_id' => $draft->id, 'status' => BenefitStatus::Pending,
            'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null,
        ]);
        BenefitAudit::record('benefit.schedule_created', $draft, ['follow_up_of' => $schedule->id, 'recipient_count' => $count]);

        return $draft;
    }

    private function complete(BenefitSchedule $schedule, bool $confirmed, ?array $reviewedSummary, bool $followUp): ?BenefitSchedule
    {
        Gate::authorize('manage', BenefitSchedule::class);
        abort_unless($confirmed, 422, 'Confirm that recorded claims reflect the actual distribution.');

        return DB::transaction(function () use ($schedule, $reviewedSummary, $followUp): ?BenefitSchedule {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless($schedule->canProcess(), 409, 'Start the payout before closing it.');
            $schedule->entitlements()->whereNotNull('release_held_by')
                ->whereDoesntHave('seniorCitizen', fn ($query) => $query->withoutDeathDeclaration())
                ->update(['release_held_by' => null, 'release_session' => null]);
            abort_if($schedule->entitlements()->whereNotNull('release_held_by')->exists(), 409, 'Resolve the reserved releases before finalizing.');
            if ($reviewedSummary !== null && $reviewedSummary != $schedule->distributionSummary()) {
                throw ValidationException::withMessages(['closeConfirmed' => 'The distribution changed. Cancel and reopen Finalize Payout to review the latest totals.']);
            }
            $schedule->entitlements()->select(['id', 'status', 'amount'])->withExists([
                'seniorCitizen as recipient_is_living' => fn ($query) => $query->withoutDeathDeclaration(),
                'payments as batch_payment_exists' => fn ($query) => $query->where('benefit_schedule_id', $schedule->id)->whereNull('reversed_at'),
            ])->chunkById(200, function ($entries) use ($schedule): void {
                $now = now();
                BenefitScheduleRecipient::query()->upsert($entries->map(fn ($entry) => [
                    'benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id,
                    'outcome' => match (true) {
                        ! $entry->recipient_is_living && ! $entry->batch_payment_exists => 'EXCLUDED',
                        $entry->status === BenefitStatus::Claimed => 'CLAIMED',
                        default => 'UNCLAIMED',
                    },
                    'allocated_amount' => $entry->amount, 'created_at' => $now, 'updated_at' => $now,
                ])->all(), ['benefit_schedule_id', 'benefit_entitlement_id'], ['outcome', 'allocated_amount', 'updated_at']);
            });
            $draft = $followUp ? $this->createFollowUp($schedule) : null;
            $schedule->entitlements()->whereIn('status', [BenefitStatus::Pending, BenefitStatus::Unpaid])->update(['status' => BenefitStatus::Unclaimed->value]);
            $schedule->forceFill(['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => auth()->id()])->save();
            BenefitAudit::record('benefit.schedule_closed', $schedule);

            return $draft;
        }, 3);
    }

    public function reschedule(BenefitEntitlement $entitlement, BenefitSchedule $target): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        DB::transaction(function () use ($entitlement, $target): void {
            $scheduleIds = array_filter([$entitlement->benefit_schedule_id, $target->id]);
            $schedules = BenefitSchedule::query()->with('program')->whereIn('id', $scheduleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $schedules->get($target->id);
            $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            abort_unless($target->status === 'DRAFT' && $target->program_id === $entitlement->program_id, 422, 'Use a draft schedule for the same program.');
            abort_if($target->isFollowUp(), 409, 'Follow-up payouts use the unclaimed beneficiaries from the original batch.');
            abort_if($target->preparation_token || $target->preparation_failed_at, 409, 'Finish preparing the destination list before rescheduling.');
            abort_if($entitlement->status === BenefitStatus::Claimed, 409, 'Claimed benefits cannot be rescheduled.');
            abort_if($entitlement->payments()->whereNull('reversed_at')->exists(), 409, 'This entitlement has already been paid.');
            if ($entitlement->benefit_schedule_id) {
                abort_unless($schedules->get($entitlement->benefit_schedule_id)?->status === 'CLOSED', 409, 'Close the previous schedule before rescheduling.');
                abort_unless($entitlement->status === BenefitStatus::Unclaimed, 409, 'Only unclaimed benefits from a completed payout can be rescheduled.');
            }
            $senior = SeniorCitizen::query()->lockForUpdate()->findOrFail($entitlement->senior_citizen_id);
            abort_unless($target->program->status === 'ACTIVE', 422, 'The program is not active.');
            abort_unless($this->eligibility->barangayIsIncluded($senior, $target), 422, 'The barangay is outside this batch.');
            $rules = $this->eligibility->rulesFor($target->program, $entitlement->rule_snapshot);
            $date = isset($rules['claim_window_months']) ? $target->scheduled_at->copy()->startOfDay() : $entitlement->eligibility_on;
            if ($reason = $this->eligibility->payoutReason($senior, $target->program, $rules, $date, $entitlement->milestone_age)) {
                throw ValidationException::withMessages(['reschedule' => $reason]);
            }
            if ($reason = $this->eligibility->mergedDecemberReason($target, $senior, $entitlement)) {
                throw ValidationException::withMessages(['reschedule' => $reason]);
            }
            abort_if(($rules['enrolled_only'] ?? false) && ! $senior->activeAssignments()->where('program_id', $target->program_id)->exists(), 422, 'The beneficiary is no longer enrolled.');
            abort_if($this->eligibility->legacyPeriodPayouts($target->program_id, $rules['cadence'], $entitlement->period_key, true)
                ?->where('senior_citizen_id', $senior->id)->exists(), 409, 'This entitlement already has a legacy payout.');
            if (in_array($target->program->benefit_code, Program::DECEMBER_PROGRAMS, true)) {
                $year = $this->eligibility->decemberClaimYear($entitlement);
                abort_if($this->eligibility->hasDecemberClaim($senior, $year)
                    || $this->eligibility->otherDecemberBatch($year, $target->id)->where('senior_citizen_id', $senior->id)->exists(),
                    409, 'December assistance is already scheduled or claimed for this year.');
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
