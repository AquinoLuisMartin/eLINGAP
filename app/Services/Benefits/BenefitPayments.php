<?php

namespace App\Services\Benefits;

use App\Enums\BenefitStatus;
use App\Models\BenefitEntitlement;
use App\Models\BenefitPayment;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BenefitPayments
{
    public function __construct(private BenefitEligibility $eligibility, private ExpandedCentenarianEligibility $centenarians) {}

    public function claim(BenefitEntitlement $entitlement, array $data): BenefitPayment
    {
        Gate::authorize('manage', BenefitSchedule::class);
        validator($data, [
            'claimant_type' => ['required', 'in:SELF,REPRESENTATIVE'],
            'identity_checked' => ['accepted'],
            'authorization_checked' => ['required_if:claimant_type,REPRESENTATIVE', 'accepted_if:claimant_type,REPRESENTATIVE'],
            'groceries_received' => ['sometimes', 'boolean'],
            'requirements_checked' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($entitlement, $data) {
            $schedule = BenefitSchedule::query()->with('program')->lockForUpdate()->findOrFail($entitlement->benefit_schedule_id);
            $demo = (bool) ($schedule->rule_snapshot['local_demo'] ?? false);
            if ($demo) {
                abort_unless(app()->environment('local') && in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true), 403, 'Demo payout schedules can only be used with a local database.');
            }
            $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($entitlement->id);
            $senior = SeniorCitizen::query()->lockForUpdate()->findOrFail($entitlement->senior_citizen_id);
            abort_unless($schedule->claimIsPending($entitlement->status) && $entitlement->benefit_schedule_id === $schedule->id, 409, 'This entitlement is not awaiting payment.');
            abort_unless($schedule->canProcess(), 422, 'The payout must be ongoing before recording a claim.');
            abort_unless($this->eligibility->recipientClearedForClaim($schedule, $entitlement), 422, 'The beneficiary must be cleared before recording a claim.');
            abort_unless($schedule->program->status === 'ACTIVE', 422, 'The program is not active.');
            abort_unless($this->eligibility->barangayIsIncluded($senior, $schedule), 422, 'The senior is outside the selected barangays.');
            abort_unless($entitlement->amount > 0 && round((float) $schedule->entitlements()->sum('amount'), 2) <= (float) $schedule->available_funds, 422, 'Funding must cover the payout schedule.');
            if (isset($data['reviewed_amount'])) {
                abort_unless($data['reviewed_amount'] === $entitlement->amount && $data['reviewed_schedule_id'] === $schedule->id, 409, 'The payout details changed. Review the claim again.');
            }
            $rules = $this->eligibility->rulesFor($schedule->program, $entitlement->rule_snapshot);
            $on = isset($rules['claim_window_months']) ? today() : $entitlement->eligibility_on;
            if ($reason = $this->eligibility->reason($senior, $rules, $on, $entitlement->milestone_age)) {
                throw ValidationException::withMessages(['claim' => $reason]);
            }
            $requiresAssignment = in_array($schedule->program->benefit_code, Program::MANUAL_PROGRAMS, true)
                || ($entitlement->rule_snapshot['enrolled_only'] ?? false);
            abort_if($requiresAssignment && ! $senior->activeAssignments()->where('program_id', $schedule->program_id)->exists(), 422, 'The beneficiary is no longer active in this program.');
            if ($schedule->published_at !== null) {
                abort_unless($schedule->recipients()->where('benefit_entitlement_id', $entitlement->id)->whereIn('outcome', ['PENDING', 'REVERSED'])->exists(), 409, 'This beneficiary is not scheduled for payout.');
                if (! in_array($schedule->program->benefit_code, [...Program::DECEMBER_PROGRAMS, Program::EXPANDED_CENTENARIANS], true)) {
                    abort_unless(SeniorCitizen::query()->onProgramMasterlist($schedule->program_id)->whereKey($senior->id)->exists(), 422, 'The beneficiary is no longer active in this program.');
                }
            }
            abort_if(in_array($schedule->program->benefit_code, [Program::EXPANDED_CENTENARIANS, Program::PROVINCIAL_CENTENARIAN], true) && $this->centenarians->hasLegacyPayout($entitlement, $senior), 409, 'This milestone already has a payout.');
            if (in_array($schedule->program->benefit_code, Program::DECEMBER_PROGRAMS, true)) {
                $year = $this->eligibility->decemberClaimYear($entitlement);
                abort_if($this->eligibility->hasDecemberClaim($senior, $year), 409, 'December assistance was already claimed for this year.');
                if ($reason = $this->eligibility->mergedDecemberReason($schedule, $senior, $entitlement)) {
                    throw ValidationException::withMessages(['claim' => $reason]);
                }
            } else {
                $legacyPayouts = $this->eligibility->legacyPeriodPayouts($schedule->program_id, $rules['cadence'] ?? '', $entitlement->period_key);
                abort_if($legacyPayouts?->where('senior_citizen_id', $senior->id)->exists(), 409, 'This benefit has already been paid for the same period.');
            }
            if ($entitlement->payments()->whereNull('reversed_at')->exists()) {
                abort(409, 'This benefit has already been paid.');
            }
            if ($data['claimant_type'] === 'REPRESENTATIVE') {
                abort_unless($schedule->allow_representative && ($data['claimant_name'] ?? $senior->representative_name) && $senior->documents()->where('document_type', 'AUTHORIZATION')->exists(), 422, 'Representative claiming requires schedule permission and recorded authorization.');
            }
            if ($schedule->requirements && ! ($data['requirements_checked'] ?? false)) {
                throw ValidationException::withMessages(['claim' => 'Confirm the announced requirements before recording payment.']);
            }
            if (($entitlement->rule_snapshot['groceries'] ?? false) && ! ($data['groceries_received'] ?? false)) {
                throw ValidationException::withMessages(['claim' => 'Confirm receipt of groceries for this benefit.']);
            }
            $claimant = [
                'claimant_name' => $data['claimant_type'] === 'SELF' ? $senior->full_name : ($data['claimant_name'] ?? $senior->representative_name),
                'claimant_relationship' => $data['claimant_type'] === 'SELF' ? null : ($data['claimant_relationship'] ?? $senior->representative_relationship),
                'claimant_contact' => $data['claimant_type'] === 'SELF' ? $senior->contact_number : ($data['claimant_contact'] ?? $senior->representative_contact),
            ];
            validator($claimant, [
                'claimant_name' => ['required', 'string', 'max:350'],
                'claimant_relationship' => [$data['claimant_type'] === 'REPRESENTATIVE' ? 'required' : 'nullable', 'string', 'max:100'],
                'claimant_contact' => ['nullable', 'string', 'max:30'],
            ])->validate();
            if ($data['claimant_type'] === 'SELF' && array_key_exists('claimant_name', $data)) {
                abort_unless(array_intersect_key($data, $claimant) === $claimant, 409, 'The claimant details changed. Review the claim again.');
            }
            $payment = BenefitPayment::create([
                'benefit_entitlement_id' => $entitlement->id, 'benefit_schedule_id' => $schedule->id,
                'reference_number' => ($demo ? 'DEMO-LOCAL-' : 'PAY-').Str::ulid(), 'amount' => $entitlement->amount,
                'claimant_type' => $data['claimant_type'], 'external_reference' => $data['external_reference'] ?? null,
                ...$claimant,
                'identity_verified' => true, 'authorization_verified' => $data['claimant_type'] === 'REPRESENTATIVE',
                'groceries_received' => $data['groceries_received'] ?? false, 'recorded_by' => auth()->id(), 'paid_at' => now(),
            ]);
            $entitlement->update(['status' => BenefitStatus::Claimed, 'claimed_at' => now()]);
            $schedule->recipients()->where('benefit_entitlement_id', $entitlement->id)->update(['outcome' => 'CLAIMED']);
            BenefitAudit::record($demo ? 'local_demo.benefit_claimed' : 'benefit.claimed', $entitlement, ['reference' => $payment->reference_number, 'payment_id' => $payment->id, 'claimant_type' => $payment->claimant_type, 'identity_verified' => true, 'authorization_verified' => $payment->authorization_verified, 'local_demo' => $demo]);

            return $payment;
        });
    }

    public function reverse(BenefitPayment $payment, string $reason): void
    {
        Gate::authorize('reverse', BenefitPayment::class);
        validator(['reason' => $reason], ['reason' => ['required', 'string', 'min:10', 'max:1000']])->validate();
        DB::transaction(function () use ($payment, $reason): void {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($payment->benefit_schedule_id);
            $entitlement = BenefitEntitlement::query()->lockForUpdate()->findOrFail($payment->benefit_entitlement_id);
            $payment = BenefitPayment::query()->lockForUpdate()->findOrFail($payment->id);
            abort_if($payment->reversed_at || $entitlement->status !== BenefitStatus::Claimed, 409, 'Only an active claimed payment can be reversed.');
            $payment->update(['reversed_at' => now(), 'reversed_by' => auth()->id(), 'reversal_reason' => $reason]);
            $status = match (true) {
                $schedule->status === 'CLOSED' => BenefitStatus::Unclaimed,
                $schedule->published_at !== null => BenefitStatus::Pending,
                default => BenefitStatus::Unpaid,
            };
            $entitlement->update(['status' => $status, 'claimed_at' => null]);
            $schedule->recipients()->where('benefit_entitlement_id', $entitlement->id)->update(['outcome' => 'REVERSED']);
            BenefitAudit::record('benefit.payment_reversed', $payment, ['reason' => $reason, 'original_reference' => $payment->reference_number]);
        });
    }
}
