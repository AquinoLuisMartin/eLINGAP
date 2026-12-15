<?php

namespace App\Livewire\Benefits;

use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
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

    public string $notice = '';

    public string $amount = '';

    public string $search = '';

    public string $barangay = '';

    public string $claimStatus = '';

    public array $edit = [];

    #[Locked]
    public bool $editing = false;

    public array $reschedule = [];

    #[Locked]
    public bool $rescheduling = false;

    #[Locked]
    public bool $finalizing = false;

    #[Locked]
    public ?array $reviewedSummary = null;

    public string $message = '';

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

    public function updated(string $field): void
    {
        if (in_array($field, ['search', 'barangay', 'claimStatus'], true)) {
            $this->resetPage('recipientsPage');
        }
    }

    public function editSchedule(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $schedule = $this->schedule();
        abort_unless($schedule->canEdit(), 409);
        $this->cancelReschedule();
        $this->edit = [
            'batch_name' => $schedule->batch_name ?? '', 'location' => $schedule->location,
            'scheduled_at' => $schedule->needsSchedulingDetails() ? '' : $schedule->scheduled_at->format('Y-m-d\TH:i'),
            'ends_at' => $schedule->ends_at?->format('Y-m-d\TH:i') ?? '', 'remarks' => $schedule->remarks ?? '',
        ];
        $this->editing = true;
    }

    public function saveSchedule(BenefitScheduling $service): void
    {
        foreach (['location', 'batch_name'] as $field) {
            if (is_string($this->edit[$field] ?? null)) {
                $this->edit[$field] = mb_strtoupper($this->edit[$field]);
            }
        }

        $service->edit($this->schedule(), $this->edit);
        $this->reset('editing', 'preview', 'smsApproved');
        $this->resetValidation();
        $this->message = app(BenefitSms::class)->template($this->schedule());
        $this->notice = 'Payout schedule updated.';
    }

    public function reviewReschedule(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $schedule = $this->schedule();
        abort_unless(! $this->smsOnly && $schedule->isScheduled(), 409);
        $this->reset('editing');
        $this->resetValidation();
        $this->reschedule = [
            'date' => $schedule->scheduled_at->toDateString(),
            'start_time' => $schedule->scheduled_at->format('H:i'),
            'end_time' => $schedule->ends_at?->format('H:i'),
            'location' => $schedule->location,
        ];
        $this->rescheduling = true;
    }

    public function cancelReschedule(): void
    {
        $this->reset('rescheduling', 'reschedule');
        $this->resetValidation();
    }

    public function saveReschedule(BenefitScheduling $service): void
    {
        abort_unless(! $this->smsOnly, 409);
        $service->rescheduleScheduled($this->schedule(), $this->reschedule);
        $this->cancelReschedule();
        $this->reset('preview', 'smsApproved');
        $this->message = app(BenefitSms::class)->template($this->schedule());
        $this->notice = 'Payout rescheduled. Select Start Payout when you are ready to record claims.';
    }

    public function publish(BenefitScheduling $service): void
    {
        $service->publish($this->schedule());
        $this->notice = 'Payout published. The SMS announcement is ready to review.';
    }

    public function start(BenefitScheduling $service): void
    {
        $service->start($this->schedule());
        $this->cancelReschedule();
        $this->reset('editing');
        $this->notice = 'Payout is ongoing. Staff can now record claims.';
    }

    public function regenerate(BenefitScheduling $service): void
    {
        $service->prepare($this->schedule());
        $this->resetPage('recipientsPage');
        $this->notice = 'Recipient refresh requested.';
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
        $this->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99']]);
        $service->fund($this->schedule(), $this->amount ?: null);
        $this->notice = 'Payout amount saved. Existing recipient amounts were preserved.';
    }

    public function reviewFinalization(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $schedule = $this->schedule();
        abort_unless($schedule->isOngoing(), 409);
        $this->reset('closeConfirmed');
        $this->reviewedSummary = $schedule->distributionSummary();
        $this->finalizing = true;
    }

    public function cancelFinalization(): void
    {
        $this->reset('finalizing', 'closeConfirmed', 'reviewedSummary');
    }

    public function close(BenefitScheduling $service): void
    {
        abort_unless($this->finalizing, 409);
        $this->validate(['closeConfirmed' => ['accepted']], ['closeConfirmed.accepted' => 'Confirm that the payout records reflect the actual distribution.']);
        $draft = $service->finalize($this->schedule(), $this->closeConfirmed, $this->reviewedSummary);
        if ($draft) {
            session()->flash('status', 'Payout completed. Open the follow-up draft to set a new date, time, and venue for unclaimed benefits.');
            $this->redirectRoute('payout-schedules.index');

            return;
        }

        session()->flash('status', 'Payout completed. No follow-up draft was needed.');
        $this->redirectRoute('payout-schedules.history');
    }

    public function reschedule(int $id, BenefitScheduling $service): void
    {
        abort_unless($this->schedule()->status === 'CLOSED', 409);
        $this->validate(['targetSchedule' => ['required', 'integer', 'exists:benefit_schedules,id']]);
        $service->reschedule($this->entry($id), BenefitSchedule::findOrFail($this->targetSchedule));
        $this->notice = 'Original entitlement moved to the new draft.';
    }

    #[On('payout-claimed')]
    #[On('payout-marked-unclaimed')]
    public function refreshClaims(): void
    {
        $this->reset('preview', 'smsApproved');
    }

    public function cancel(BenefitScheduling $service): void
    {
        $service->cancel($this->schedule());
        $this->notice = 'Draft cancelled. Entitlements remain pending.';
    }

    public function cancelPayout(BenefitScheduling $service): void
    {
        abort_unless(! $this->smsOnly, 409);
        $service->cancel($this->schedule(), published: true);
        session()->flash('status', 'Payout cancelled. Unpaid benefits are available for future schedules.');
        $this->redirectRoute('payout-schedules.history');
    }

    public function previewSms(BenefitSms $service): void
    {
        $this->validate(['message' => ['required', 'string', 'max:1600']]);
        $this->preview = $service->preview($this->schedule(), $this->message, null);
        $this->smsApproved = false;
    }

    public function sendSms(BenefitSms $service): void
    {
        $this->validate(['smsApproved' => ['accepted'], 'message' => ['required', 'string', 'max:1600']]);
        abort_unless(isset($this->preview['hash']), 422, 'Preview the message first.');
        $blast = $service->send($this->schedule(), $this->message, null, $this->preview['hash']);
        $this->reset('preview', 'smsApproved');
        $this->notice = $blast->recipient_count.' payout SMS messages queued. Failed sends remain available for staff retry.';
    }

    public function render(): View
    {
        $schedule = $this->schedule();
        $canEdit = ! $this->smsOnly && $schedule->canEdit() && Gate::allows('manage', BenefitSchedule::class);
        $canReschedule = $schedule->status === 'CLOSED' && $schedule->program->status === 'ACTIVE'
            && Gate::allows('manage', BenefitSchedule::class) && $schedule->entitlements()->where('status', 'UNCLAIMED')->exists();
        $entries = $schedule->listedEntitlements()
            ->when(filled($this->search), fn ($query) => $query->whereHas('seniorCitizen', fn ($query) => $query->searchable(mb_substr(trim($this->search), 0, 100))))
            ->when(ctype_digit($this->barangay), fn ($query) => $query->whereRelation('seniorCitizen', 'barangay_id', (int) $this->barangay))
            ->when(in_array($this->claimStatus, ['CLAIMED', 'PENDING', 'UNCLAIMED'], true), fn ($query) => $query
                ->whereHas('payments', fn ($query) => $query->where('benefit_schedule_id', $schedule->id)->whereNull('reversed_at'), $this->claimStatus === 'CLAIMED' ? '>=' : '<', 1))
            ->when($this->claimStatus === 'PENDING' && $schedule->isPublished(), fn ($query) => $query->whereIn('status', ['PENDING', 'UNPAID']))
            ->when($this->claimStatus === 'UNCLAIMED' && $schedule->isPublished(), fn ($query) => $query->where('status', 'UNCLAIMED'))
            ->when($schedule->isFollowUpDraft() && in_array($this->claimStatus, ['PENDING', 'UNCLAIMED'], true), fn ($query) => $query
                ->whereIn('id', $schedule->recipients()->where('outcome', 'PENDING')->select('benefit_entitlement_id'), 'and', $this->claimStatus === 'UNCLAIMED'))
            ->withExists(['payoutNotifications as already_notified' => fn ($query) => $query->whereRelation('blast', 'benefit_schedule_id', $schedule->id)])
            ->with(['payments' => fn ($query) => $query->where('benefit_schedule_id', $schedule->id)->latest('id')])
            ->paginate(15, pageName: 'recipientsPage');
        $summary = $schedule->distributionSummary();
        $schedule->load(['creator', 'starter', 'closer']);
        $barangays = $this->smsOnly ? collect() : Barangay::query()->orderBy('name')->get(['id', 'name']);

        return view('livewire.benefits.schedule-panel', [
            'schedule' => $schedule,
            'entries' => $entries,
            'recipientTotal' => $summary['total'],
            'requiredFunds' => $summary['allocated'],
            'summary' => $summary,
            'canEdit' => $canEdit,
            'canReschedule' => $canReschedule,
            'barangays' => $barangays,
            'batchBarangays' => $barangays->whereIn('id', $schedule->barangay_ids ?? [])->implode('name', ', '),
            'rescheduleTargets' => $canReschedule
                ? BenefitSchedule::query()->where('program_id', $schedule->program_id)->where('status', 'DRAFT')->whereNull('preparation_token')
                    ->whereNull('rule_snapshot->follow_up_of')
                    ->whereNull('preparation_failed_at')->orderBy('scheduled_at')->get(['id', 'reference_number', 'scheduled_at', 'ends_at'])
                : collect(),
        ]);
    }
}
