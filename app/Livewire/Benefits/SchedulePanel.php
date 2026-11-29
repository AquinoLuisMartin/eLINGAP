<?php

namespace App\Livewire\Benefits;

use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\BenefitScheduleRecipient;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\BenefitPayments;
use App\Services\Benefits\BenefitRecipientPreparation;
use App\Services\Benefits\BenefitScheduling;
use App\Services\Benefits\BenefitSms;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class SchedulePanel extends Component
{
    use WithPagination;

    #[Locked]
    public int $scheduleId;

    #[Locked]
    public bool $smsOnly = false;

    public string $reviewNote = '';

    public string $notice = '';

    public string $amount = '';

    public string $funds = '0';

    public string $claimant = 'SELF';

    public bool $requirementsChecked = false;

    public bool $groceriesReceived = false;

    public bool $paymentConfirmed = false;

    public bool $identityChecked = false;

    public bool $authorizationChecked = false;

    public string $message = '';

    public string $smsBarangay = '';

    public bool $smsApproved = false;

    public bool $closeConfirmed = false;

    public string $targetSchedule = '';

    #[Locked]
    public array $preview = [];

    public function boot(): void
    {
        Gate::authorize('viewAny', BenefitSchedule::class);
    }

    public function mount(int $scheduleId, bool $smsOnly = false): void
    {
        $this->scheduleId = $scheduleId;
        $this->smsOnly = $smsOnly;
        $schedule = $this->schedule();
        $this->amount = $schedule->amount ?? '';
        $this->funds = $schedule->available_funds;
        $this->message = app(BenefitSms::class)->template($schedule);
    }

    private function schedule(): BenefitSchedule
    {
        return BenefitSchedule::query()->with('program')->findOrFail($this->scheduleId);
    }

    private function entry(int $id): BenefitEntitlement
    {
        $entry = BenefitEntitlement::query()->where('benefit_schedule_id', $this->scheduleId)->find($id);
        abort_unless($entry, 404);

        return $entry;
    }

    public function review(int $id, bool $include, BenefitScheduling $service): void
    {
        $this->validate(['reviewNote' => ['nullable', 'string', 'max:1000']]);
        $service->review($this->entry($id), $include, $this->reviewNote);
        $this->notice = $include ? 'Recipient checked and included.' : 'Benefit remains pending for a later schedule.';
    }

    public function publish(BenefitScheduling $service): void
    {
        $service->publish($this->schedule());
        $this->notice = 'Payout published. The SMS announcement is ready to review.';
    }

    public function start(BenefitScheduling $service): void
    {
        $service->start($this->schedule());
        $this->notice = 'Payout is ongoing. Staff can now record claims.';
    }

    public function regenerate(BenefitScheduling $service): void
    {
        $service->prepare($this->schedule());
        $this->resetPage('recipientsPage');
        $this->notice = 'Recipient preparation requested. Review the list once preparation finishes.';
    }

    public function continuePreparation(BenefitRecipientPreparation $preparation): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        if (! $this->smsOnly) {
            $preparation->resume($this->schedule(), auth()->id());
        }
    }

    public function fund(BenefitScheduling $service): void
    {
        $this->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'], 'funds' => ['required', 'numeric', 'min:0', 'max:999999999999.99']]);
        $service->fund($this->schedule(), $this->amount ?: null, $this->funds);
        $this->notice = 'Funding recorded. Previously recorded entitlement amounts were preserved.';
    }

    public function close(BenefitScheduling $service): void
    {
        $this->validate(['closeConfirmed' => ['accepted']], ['closeConfirmed.accepted' => 'Confirm that remaining pending benefits should be marked unclaimed.']);
        $service->close($this->schedule());
        session()->flash('status', 'Payout completed. Remaining pending benefits were marked unclaimed.');
        $this->redirectRoute('payout-schedules.history');
    }

    public function reschedule(int $id, BenefitScheduling $service): void
    {
        abort_unless($this->schedule()->status === 'CLOSED', 409);
        $this->validate(['targetSchedule' => ['required', 'integer', 'exists:benefit_schedules,id']]);
        $service->reschedule($this->entry($id), BenefitSchedule::findOrFail($this->targetSchedule));
        $this->notice = 'Original entitlement moved to the new draft for review.';
    }

    #[On('payout-claimed')]
    public function refreshClaims(): void
    {
        $this->reset('preview', 'smsApproved');
    }

    public function cancel(BenefitScheduling $service): void
    {
        $service->cancel($this->schedule());
        $this->notice = 'Draft cancelled. Entitlements remain pending.';
    }

    public function claim(int $id, BenefitPayments $service): void
    {
        $this->validate([
            'claimant' => ['required', 'in:SELF,REPRESENTATIVE'],
            'requirementsChecked' => ['boolean'], 'groceriesReceived' => ['boolean'], 'paymentConfirmed' => ['accepted'],
            'identityChecked' => ['accepted'], 'authorizationChecked' => ['required_if:claimant,REPRESENTATIVE', 'accepted_if:claimant,REPRESENTATIVE'],
        ]);
        $service->claim($this->entry($id), ['claimant_type' => $this->claimant, 'identity_checked' => $this->identityChecked, 'authorization_checked' => $this->authorizationChecked, 'requirements_checked' => $this->requirementsChecked, 'groceries_received' => $this->groceriesReceived]);
        $this->reset('paymentConfirmed', 'identityChecked', 'authorizationChecked', 'requirementsChecked', 'groceriesReceived');
        $this->notice = 'Claim recorded successfully.';
    }

    public function previewSms(BenefitSms $service): void
    {
        $this->validate(['message' => ['required', 'string', 'max:1600'], 'smsBarangay' => ['nullable', 'integer', 'exists:barangays,id']]);
        $this->preview = $service->preview($this->schedule(), $this->message, $this->smsBarangay ? (int) $this->smsBarangay : null);
        $this->smsApproved = false;
    }

    public function sendSms(BenefitSms $service): void
    {
        $this->validate(['smsApproved' => ['accepted'], 'message' => ['required', 'string', 'max:1600'], 'smsBarangay' => ['nullable', 'integer', 'exists:barangays,id']]);
        abort_unless(isset($this->preview['hash']), 422, 'Preview the message first.');
        $blast = $service->send($this->schedule(), $this->message, $this->smsBarangay ? (int) $this->smsBarangay : null, $this->preview['hash']);
        $this->reset('preview', 'smsApproved');
        $this->notice = $blast->recipient_count.' payout SMS messages queued. Failed sends remain available for staff retry.';
    }

    public function render(BenefitEligibility $eligibility): View
    {
        $schedule = $this->schedule();
        $entries = BenefitEntitlement::query()->select(['id', 'benefit_schedule_id', 'senior_citizen_id', 'period_key', 'amount', 'status', 'reviewed_at'])
            ->where(fn ($query) => $query->where('benefit_schedule_id', $schedule->id)
                ->when($schedule->status === 'CLOSED', fn ($query) => $query->orWhereIn('id', $schedule->recipients()->whereIn('outcome', ['CLAIMED', 'UNCLAIMED', 'REVERSED'])->select('benefit_entitlement_id'))))
            ->when($schedule->status === 'CLOSED', fn ($query) => $query->addSelect(['historical_outcome' => BenefitScheduleRecipient::query()
                ->select('outcome')->where('benefit_schedule_id', $schedule->id)->whereColumn('benefit_entitlement_id', 'benefit_entitlements.id')]))
            ->withExists('activePayoutNotifications as already_notified')
            ->with([
                'seniorCitizen:id,barangay_id,osca_id_number,first_name,middle_name,last_name,name_suffix,status',
                'seniorCitizen.barangay:id,name', 'payments' => fn ($query) => $query->where('benefit_schedule_id', $schedule->id)->select(['id', 'benefit_entitlement_id', 'reversed_at']),
            ])->orderBy('id')->paginate(15, pageName: 'recipientsPage');

        return view('livewire.benefits.schedule-panel', [
            'schedule' => $schedule,
            'requiresRecipientReview' => $eligibility->requiresRecipientReview($schedule),
            'entries' => $entries,
            'recipientTotal' => $entries->total(),
            'requiredFunds' => $schedule->entitlements()->sum('amount'),
            'barangays' => Barangay::query()->when($schedule->barangay_ids, fn ($query) => $query->whereIn('id', $schedule->barangay_ids))->orderBy('name')->get(['id', 'name']),
            'rescheduleTargets' => $schedule->status === 'CLOSED' && Gate::allows('manage', BenefitSchedule::class)
                ? BenefitSchedule::query()->where('program_id', $schedule->program_id)->where('status', 'DRAFT')->whereNull('preparation_token')
                    ->whereNull('preparation_failed_at')->orderBy('scheduled_at')->get(['id', 'reference_number', 'scheduled_at', 'ends_at'])
                : collect(),
        ]);
    }
}
