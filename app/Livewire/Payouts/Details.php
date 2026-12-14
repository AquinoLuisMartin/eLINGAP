<?php

namespace App\Livewire\Payouts;

use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\IdType;
use App\Models\Payout;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\BenefitPayments;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Details extends Component
{
    #[Locked]
    public ?int $payoutId = null;

    #[Locked]
    public string $source = 'benefit';

    #[Locked]
    public ?int $scheduleId = null;

    #[Locked]
    public bool $readOnly = false;

    #[Locked]
    public bool $claimFormOpen = false;

    #[Locked]
    public ?string $reviewedRecipient = null;

    public array $form = [
        'claimant_type' => '', 'claimant_name' => '', 'claimant_relationship' => '',
        'presented_id_type' => '', 'remarks' => '', 'authorization_checked' => false,
        'receipt_confirmed' => false, 'requirements_checked' => false, 'groceries_received' => false,
    ];

    #[Locked]
    public string $message = '';

    #[Locked]
    public bool $succeeded = false;

    public function boot(): void
    {
        Gate::authorize('viewAny', Payout::class);
    }

    #[On('view-payout')]
    public function open(string $source, int $payoutId, ?int $scheduleId = null, bool $readOnly = false, bool $claim = false): void
    {
        abort_unless(in_array($source, ['benefit', 'legacy'], true), 404);
        $this->reset('form', 'message', 'succeeded', 'claimFormOpen', 'reviewedRecipient');
        $this->resetValidation();
        $this->source = $source;
        $this->payoutId = $payoutId;
        $this->scheduleId = $scheduleId;
        $this->readOnly = $readOnly;
        if ($source === 'benefit' && $scheduleId !== null) {
            $entry = $this->record();
            if ($entry->benefit_schedule_id !== $scheduleId) {
                abort_unless(BenefitSchedule::findOrFail($scheduleId)->listedEntitlements()->whereKey($payoutId)->exists(), 404);
                $this->readOnly = true;
            }
        }
        if ($claim) {
            $this->startClaim();
        }
    }

    public function close(): void
    {
        $this->cancelClaim();
        $this->reset('payoutId', 'scheduleId', 'readOnly');
    }

    public function dismissMessage(): void
    {
        $this->message = '';
    }

    public function startClaim(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $entry = $this->record();
        if (! $entry instanceof BenefitEntitlement || ! $this->canClaim($entry)) {
            $this->showError('Start the payout before recording a claim.');

            return;
        }
        $this->resetValidation();
        $this->message = '';
        $this->scheduleId ??= $entry->benefit_schedule_id;
        $this->claimFormOpen = true;
        $this->reviewedRecipient = $entry->seniorCitizen->full_name;
        if ($entry->schedule->isWithinPayoutWindow(now())) {
            try {
                app(BenefitPayments::class)->holdForRelease($entry);
            } catch (ValidationException|HttpExceptionInterface $exception) {
                $this->showError($exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : $exception->getMessage());
            }
        }
    }

    public function cancelClaim(): void
    {
        if ($this->claimFormOpen) {
            $entry = $this->record();
            $payments = app(BenefitPayments::class);
            if ($entry instanceof BenefitEntitlement && ($this->scheduleId === null || $entry->benefit_schedule_id === $this->scheduleId) && $payments->ownsHold($entry)) {
                $payments->releaseHold($entry, currentSessionOnly: true);
            }
        }
        $this->reset('claimFormOpen', 'form', 'reviewedRecipient');
        $this->resetValidation();
    }

    public function updatedForm(mixed $value, ?string $field): void
    {
        if ($field === 'claimant_type') {
            $this->form['authorization_checked'] = false;
            $this->form['receipt_confirmed'] = false;
        }
    }

    public function releaseHold(BenefitPayments $payments): void
    {
        $entry = $this->record();
        abort_unless($entry instanceof BenefitEntitlement && $this->canClaim($entry), 409);
        $payments->releaseHold($entry);
        $this->cancelClaim();
    }

    public function resumeHold(BenefitPayments $payments): void
    {
        $entry = $this->record();
        abort_unless($entry instanceof BenefitEntitlement && $this->claimFormOpen && $this->canClaim($entry), 409);
        $payments->resumeHold($entry);
        $this->message = '';
    }

    public function markUnclaimed(BenefitPayments $payments): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $entry = $this->record();
        if (! $entry instanceof BenefitEntitlement || ! $this->claimFormOpen || ! $this->canClaim($entry)) {
            $this->showError('Open the claim form for an ongoing payout before marking it unclaimed.');

            return;
        }

        try {
            $payments->markUnclaimed($entry);
            $this->close();
            $this->succeeded = true;
            $this->message = 'Payout marked as unclaimed.';
            $this->dispatch('payout-marked-unclaimed');
        } catch (HttpExceptionInterface $exception) {
            $this->showError($exception->getMessage() ?: 'This payout can no longer be marked unclaimed.');
        } catch (Throwable $exception) {
            report($exception);
            $this->showError('The payout status could not be saved. Please try again.');
        }
    }

    public function confirmClaim(BenefitPayments $payments): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $entry = $this->record();
        if (! $entry instanceof BenefitEntitlement || ! $this->claimFormOpen || ! $this->canClaim($entry)) {
            $this->showError('Open the claim form for an ongoing payout before confirming receipt.');

            return;
        }
        try {
            $payments->claim($entry, [...Arr::except($this->form, ['mode', 'actual_claimed_at']), 'reviewed_recipient' => $this->reviewedRecipient]);
            $this->close();
            $this->succeeded = true;
            $this->message = 'Claim recorded successfully.';
            $this->dispatch('payout-claimed');
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }
            $this->showError(collect($exception->errors())->flatten()->first());
        } catch (HttpExceptionInterface $exception) {
            $this->showError($exception->getMessage() ?: 'This payout can no longer be claimed. Refresh and review its details.');
        } catch (Throwable $exception) {
            report($exception);
            $this->showError('The claim could not be saved. No payment was recorded. Please try again.');
        }
    }

    private function showError(string $message): void
    {
        $this->succeeded = false;
        $this->message = $message;
    }

    private function record(): BenefitEntitlement|Payout|null
    {
        if (! $this->payoutId) {
            return null;
        }
        if ($this->source === 'legacy') {
            $record = Payout::with(['seniorCitizen.barangay', 'schedule.program', 'releasedBy'])->findOrFail($this->payoutId);
            Gate::authorize('view', $record);

            return $record;
        }
        Gate::authorize('viewAny', BenefitSchedule::class);

        return BenefitEntitlement::with(['seniorCitizen.barangay', 'program', 'schedule.program',
            'payments' => fn ($query) => $query->when($this->scheduleId, fn ($query, $id) => $query->where('benefit_schedule_id', $id))->latest('paid_at')->latest('id'),
            'payments.recordedBy',
        ])->findOrFail($this->payoutId);
    }

    private function canClaim(BenefitEntitlement $entry): bool
    {
        return ! $this->readOnly && Gate::allows('manage', BenefitSchedule::class)
            && ($this->scheduleId === null || $entry->benefit_schedule_id === $this->scheduleId)
            && $entry->schedule?->claimIsPending($entry->status)
            && app(BenefitEligibility::class)->recipientClearedForClaim($entry->schedule, $entry)
            && $entry->amount > 0
            && $entry->schedule->canProcess()
            && $entry->payments->whereNull('reversed_at')->isEmpty();
    }

    public function render()
    {
        $record = $this->record();
        $batch = $record instanceof BenefitEntitlement && $this->scheduleId !== null && $record->benefit_schedule_id !== $this->scheduleId
            ? BenefitSchedule::findOrFail($this->scheduleId)
            : $record?->schedule;
        $canClaim = $record instanceof BenefitEntitlement && $this->canClaim($record);

        return view('livewire.payouts.details', [
            'record' => $record,
            'batch' => $batch,
            'isBenefit' => $record instanceof BenefitEntitlement,
            'canClaim' => $canClaim,
            'ownsHold' => $record instanceof BenefitEntitlement && app(BenefitPayments::class)->ownsHold($record),
            'idTypes' => $canClaim && $this->claimFormOpen && $this->form['claimant_type'] === 'REPRESENTATIVE'
                ? IdType::query()->where('is_active', true)->where('code', '!=', IdType::NO_VALID_ID)
                    ->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])
                : collect(),
        ]);
    }
}
