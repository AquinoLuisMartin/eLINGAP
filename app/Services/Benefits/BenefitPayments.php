<?php

namespace App\Services\Benefits;

use App\Enums\BenefitStatus;
use App\Enums\SeniorCitizenStatus;
use App\Models\BenefitEntitlement;
use App\Models\BenefitPayment;
use App\Models\BenefitSchedule;
use App\Models\IdType;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BenefitPayments
{
    public function __construct(private BenefitEligibility $eligibility, private ExpandedCentenarianEligibility $centenarians) {}

    public function holdForRelease(BenefitEntitlement $entitlement): void
    {
        Gate::authorize('manage', BenefitSchedule::class);

        DB::transaction(function () use ($entitlement): void {
            $schedule = $this->lockSchedule($entitlement);
            [$entry] = $this->lockPayableEntitlement($entitlement, $schedule, now());
            $this->ensureHoldAvailable($entry);
            if ($entry->release_session === null) {
                $entry->forceFill(['release_held_by' => auth()->id(), 'release_session' => $this->releaseSession()])->save();
                BenefitAudit::record('benefit.release_held', $entry);
            }
        }, 3);
    }

    public function releaseHold(BenefitEntitlement $entitlement, bool $currentSessionOnly = false): void
    {
        Gate::authorize('manage', BenefitSchedule::class);

        DB::transaction(function () use ($entitlement, $currentSessionOnly): void {
            $entry = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            if ($currentSessionOnly && ! $this->ownsHold($entry)) {
                return;
            }
            abort_unless($entry->release_held_by === auth()->id(), 403);
            $entry->forceFill(['release_held_by' => null, 'release_session' => null])->save();
            BenefitAudit::record('benefit.release_hold_cancelled', $entry);
        }, 3);
    }

    public function resumeHold(BenefitEntitlement $entitlement): void
    {
        Gate::authorize('manage', BenefitSchedule::class);

        DB::transaction(function () use ($entitlement): void {
            $entry = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            abort_unless($entry->release_held_by === auth()->id(), 403);
            $entry->forceFill(['release_session' => $this->releaseSession()])->save();
            BenefitAudit::record('benefit.release_hold_resumed', $entry);
        }, 3);
    }

    public function ownsHold(BenefitEntitlement $entry): bool
    {
        return $entry->release_held_by === auth()->id() && $entry->release_session === $this->releaseSession();
    }

    private function releaseSession(): string
    {
        return hash('sha256', session()->getId());
    }

    private function ensureHoldAvailable(BenefitEntitlement $entry): void
    {
        abort_if($entry->release_session !== null && ! $this->ownsHold($entry), 409, 'Another session has reserved this entitlement for release.');
    }

    public function markUnclaimed(BenefitEntitlement $entitlement): void
    {
        Gate::authorize('manage', BenefitSchedule::class);

        DB::transaction(function () use ($entitlement): void {
            $schedule = $this->lockSchedule($entitlement);
            abort_unless($schedule->canProcess(), 409, 'Only an ongoing payout can be marked unclaimed.');
            $entry = $schedule->entitlements()->lockForUpdate()->findOrFail($entitlement->id);
            $previous = $entry->status;
            abort_unless(in_array($previous, [BenefitStatus::Pending, BenefitStatus::Unpaid], true)
                && $this->eligibility->recipientClearedForClaim($schedule, $entry), 409, 'This payout is no longer pending.');
            $this->ensureHoldAvailable($entry);
            abort_if($entry->payments()->whereNull('reversed_at')->exists(), 409, 'This benefit has already been paid.');
            $recipient = $schedule->recipients()->where('benefit_entitlement_id', $entry->id);
            $awaitingPayment = $schedule->published_at !== null
                ? (clone $recipient)->whereIn('outcome', ['PENDING', 'UNCLAIMED', 'REVERSED'])->exists()
                : ! (clone $recipient)->whereIn('outcome', ['CLAIMED', 'EXCLUDED'])->exists();
            abort_unless($awaitingPayment, 409, 'This beneficiary is not awaiting payment.');

            $entry->forceFill(['status' => BenefitStatus::Unclaimed, 'release_held_by' => null, 'release_session' => null])->save();
            $recipient->update(['outcome' => 'UNCLAIMED']);
            BenefitAudit::record('benefit.marked_unclaimed', $entry, ['previous_status' => $previous->value]);
        }, 3);
    }

    public function claim(BenefitEntitlement $entitlement, array $data): BenefitPayment
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $validated = validator($data, [
            'mode' => ['sometimes', 'required', 'in:live,recorded'],
            'claimant_type' => ['required', 'in:SELF,REPRESENTATIVE'],
            'receipt_confirmed' => ['accepted'],
            'authorization_checked' => ['required_if:claimant_type,REPRESENTATIVE', 'accepted_if:claimant_type,REPRESENTATIVE'],
            'claimant_name' => ['required_if:claimant_type,REPRESENTATIVE', 'nullable', 'string', 'max:350'],
            'claimant_relationship' => ['required_if:claimant_type,REPRESENTATIVE', 'nullable', 'string', 'max:100'],
            'presented_id_type' => ['exclude_unless:claimant_type,REPRESENTATIVE', 'bail', 'required', 'string', 'max:100',
                Rule::exists(IdType::class, 'name')->where('is_active', true)->whereNot('code', IdType::NO_VALID_ID),
            ],
            'reviewed_recipient' => ['nullable', 'string', 'max:350'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'actual_claimed_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'before_or_equal:now'],
            'groceries_received' => ['sometimes', 'boolean'],
            'requirements_checked' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($entitlement, $validated) {
            $now = now();
            $schedule = $this->lockSchedule($entitlement);
            $automatic = ! isset($validated['mode']);
            $mode = $validated['mode'] ?? ($schedule->isWithinPayoutWindow($now) ? 'live' : 'recorded');
            $actual = filled($validated['actual_claimed_at'] ?? null) ? Carbon::parse($validated['actual_claimed_at']) : null;
            $actual ??= $mode === 'live' ? $now : null;
            $eligibilityDate = $actual ?? ($automatic && $mode === 'recorded' && $now->gte($schedule->scheduled_at)
                ? $schedule->scheduled_at : null);
            [$entry, $senior] = $this->lockPayableEntitlement($entitlement, $schedule, $eligibilityDate, $mode === 'recorded');
            $this->ensureHoldAvailable($entry);
            if ($mode === 'live') {
                abort_unless($this->ownsHold($entry), 409, 'Reopen the claim before confirming receipt.');
            }
            $representative = $validated['claimant_type'] === 'REPRESENTATIVE';
            abort_if(isset($validated['reviewed_recipient']) && $validated['reviewed_recipient'] !== $senior->full_name, 409, 'The claimant details changed. Reopen the claim and verify the recipient.');
            if ($schedule->requirements && ! ($validated['requirements_checked'] ?? false)) {
                throw ValidationException::withMessages(['claim' => 'Confirm the announced requirements before recording payment.']);
            }
            if (($entry->rule_snapshot['groceries'] ?? false) && ! ($validated['groceries_received'] ?? false)) {
                throw ValidationException::withMessages(['claim' => 'Confirm receipt of groceries for this benefit.']);
            }

            $demo = (bool) ($schedule->rule_snapshot['local_demo'] ?? false);
            $payment = BenefitPayment::create([
                'benefit_entitlement_id' => $entry->id, 'benefit_schedule_id' => $schedule->id,
                'reference_number' => ($demo ? 'DEMO-LOCAL-' : 'PAY-').Str::ulid(), 'amount' => $entry->amount,
                'claimant_type' => $validated['claimant_type'],
                'claimant_name' => $representative ? trim($validated['claimant_name']) : $senior->full_name,
                'claimant_relationship' => $representative ? trim($validated['claimant_relationship']) : null,
                'identity_verified' => true, 'authorization_verified' => $representative,
                'documentary_verified_at' => $representative ? $now : null,
                'presented_id_type' => $representative ? trim($validated['presented_id_type']) : null,
                'remarks' => $validated['remarks'] ?? null,
                'groceries_received' => $validated['groceries_received'] ?? false, 'recorded_by' => auth()->id(),
                'paid_at' => $actual ?? $now, 'actual_claimed_at' => $actual,
            ]);
            $entry->forceFill(['status' => BenefitStatus::Claimed, 'claimed_at' => $payment->paid_at,
                'release_held_by' => null, 'release_session' => null])->save();
            $schedule->recipients()->where('benefit_entitlement_id', $entry->id)->update(['outcome' => 'CLAIMED']);
            if ($representative) {
                BenefitAudit::record('benefit.documentary_verified', $payment);
            }
            BenefitAudit::record($demo ? 'local_demo.benefit_claimed' : 'benefit.claimed', $entry,
                ['reference' => $payment->reference_number, 'payment_id' => $payment->id, 'claimant_type' => $payment->claimant_type,
                    'identity_verified' => true, 'authorization_verified' => $representative, 'actual_claimed_at' => $actual?->toDateTimeString(), 'local_demo' => $demo]);

            return $payment;
        }, 3);
    }

    private function lockSchedule(BenefitEntitlement $entitlement): BenefitSchedule
    {
        $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($entitlement->benefit_schedule_id);
        if ($schedule->rule_snapshot['local_demo'] ?? false) {
            abort_unless(app()->environment('local') && in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true), 403, 'Demo payout schedules can only be used with a local database.');
        }

        return $schedule;
    }

    private function lockPayableEntitlement(BenefitEntitlement $entitlement, BenefitSchedule $schedule, ?Carbon $eligibilityDate, bool $recorded = false): array
    {
        $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
        $senior = SeniorCitizen::query()->lockForUpdate()->findOrFail($entitlement->senior_citizen_id);
        abort_unless($schedule->claimIsPending($entitlement->status) && $entitlement->benefit_schedule_id === $schedule->id, 409, 'This entitlement is not awaiting payment.');
        abort_unless($schedule->canProcess(), 422, 'The payout must be ongoing before recording a claim.');
        abort_unless($this->eligibility->recipientClearedForClaim($schedule, $entitlement), 422, 'The beneficiary must be cleared before recording a claim.');
        abort_unless($this->eligibility->barangayIsIncluded($senior, $schedule), 422, 'The senior is outside the selected barangays.');
        abort_unless($entitlement->amount > 0, 422, 'A positive payout amount is required.');
        $rules = $this->eligibility->rulesFor($schedule->program, $entitlement->rule_snapshot);
        abort_if(($eligibilityDate ?? now())->lt($schedule->firstPayoutDay()), 422, 'The actual claim date cannot precede the payout date.');
        $on = ($eligibilityDate ?? (isset($rules['claim_window_months']) ? now() : $entitlement->eligibility_on))->copy()->startOfDay();
        $historical = $recorded && $eligibilityDate && $on->lt(today());
        $program = $schedule->program;
        abort_unless($program->status === 'ACTIVE' || ($historical && $program->ends_on?->gte($on)
            && (! $program->starts_on || $program->starts_on->lte($on))), 422, 'The program is not active for the claim date.');
        $eligibleSenior = $historical ? $this->seniorAtClaimDate($senior, $on) : $senior;
        $endedAssignmentIds = [];
        if ($eligibleSenior !== $senior && $senior->status === SeniorCitizenStatus::Deceased) {
            $endedAssignmentIds = $senior->histories()->where('action', 'deceased_declared')->latest('id')->first()?->changes['ended_assignment_ids'] ?? [];
            $eligibleSenior->setRelation('activeAssignments', $senior->beneficiaries()->whereDate('enrolled_on', '<=', $on)
                ->where(fn ($query) => $query->where('status', 'ACTIVE')->orWhereIn('id', $endedAssignmentIds))->get());
        }
        if ($reason = $this->eligibility->payoutReason($eligibleSenior, $program, $rules, $on, $entitlement->milestone_age)) {
            throw ValidationException::withMessages(['claim' => $reason]);
        }
        $requiresAssignment = in_array($program->benefit_code, Program::MANUAL_PROGRAMS, true)
            || ($entitlement->rule_snapshot['enrolled_only'] ?? false)
            || ($this->eligibility->fixedRules($program)['enrolled_only'] ?? false)
            || ($schedule->published_at !== null && ! in_array($program->benefit_code, [...Program::DECEMBER_PROGRAMS, Program::EXPANDED_CENTENARIANS], true));
        if ($requiresAssignment) {
            $assignments = $senior->beneficiaries()->where('program_id', $program->id)
                ->when($historical, fn ($query) => $query->whereDate('enrolled_on', '<=', $on))
                ->where(fn ($query) => $query->where('status', 'ACTIVE')->orWhereIn('id', $endedAssignmentIds)
                    ->when($eligibleSenior->status !== $senior->status && $senior->status === SeniorCitizenStatus::Transferred,
                        fn ($query) => $query->orWhere(fn ($query) => $query->where('status', 'INACTIVE')->whereDate('updated_at', '>', $on))));
            abort_unless($assignments->exists(), 422, 'The beneficiary is not active in this program for the claim date.');
        }
        if ($schedule->published_at !== null) {
            abort_unless($schedule->recipients()->where('benefit_entitlement_id', $entitlement->id)->whereIn('outcome', ['PENDING', 'UNCLAIMED', 'REVERSED'])->exists(), 409, 'This beneficiary is not scheduled for payout.');
        }
        abort_if(in_array($schedule->program->benefit_code, [Program::EXPANDED_CENTENARIANS, Program::PROVINCIAL_CENTENARIAN], true) && $this->centenarians->hasLegacyPayout($entitlement, $senior), 409, 'This milestone already has a payout.');
        if (in_array($schedule->program->benefit_code, Program::DECEMBER_PROGRAMS, true)) {
            $year = $this->eligibility->decemberClaimYear($entitlement);
            abort_if($this->eligibility->hasDecemberClaim($senior, $year), 409, 'December assistance was already claimed for this year.');
            abort_if($this->eligibility->decemberEntitlements($year)->where('senior_citizen_id', $senior->id)
                ->whereKeyNot($entitlement->id)->whereNotNull('release_held_by')->exists(), 409, 'December assistance is already reserved for release.');
            if ($reason = $this->eligibility->mergedDecemberReason($schedule, $eligibleSenior, $entitlement)) {
                throw ValidationException::withMessages(['claim' => $reason]);
            }
        } else {
            $legacyPayouts = $this->eligibility->legacyPeriodPayouts($schedule->program_id, $rules['cadence'] ?? '', $entitlement->period_key);
            abort_if($legacyPayouts?->where('senior_citizen_id', $senior->id)->exists(), 409, 'This benefit has already been paid for the same period.');
        }
        if ($entitlement->payments()->whereNull('reversed_at')->exists()) {
            abort(409, 'This benefit has already been paid.');
        }

        return [$entitlement, $senior];
    }

    private function seniorAtClaimDate(SeniorCitizen $senior, Carbon $date): SeniorCitizen
    {
        $wasAlive = $senior->status === SeniorCitizenStatus::Deceased && $senior->died_on?->gt($date);
        $wasLocal = $senior->status === SeniorCitizenStatus::Transferred
            && $senior->transfers()->where('type', 'EXTERNAL')->whereDate('transferred_on', '>', $date)->exists()
            && ! $senior->transfers()->where('type', 'EXTERNAL')->whereDate('transferred_on', '<=', $date)->exists();
        if ($wasAlive || $wasLocal) {
            return (clone $senior)->forceFill(['status' => SeniorCitizenStatus::Verified, 'died_on' => null, 'death_declared_at' => null]);
        }

        return $senior;
    }
}
