<x-benefit-panel>
    <div class="flex flex-wrap justify-between gap-4">
        <div>
            <p class="section-kicker">{{ $schedule->reference_number }} / {{ $schedule->workflowLabel() }}</p>
            <h3 class="mt-2 text-xl font-semibold">{{ $schedule->program->name }}</h3>
            <p class="mt-1 text-sm text-slate-500">{{ $schedule->payoutWindow() }} / {{ $schedule->location }}</p>
        </div>
        <div class="text-right text-sm">
            <p>{{ number_format($recipientTotal) }} recipients</p>
            @if ($schedule->status === 'DRAFT')
                <p>Required: PHP {{ number_format((float) $requiredFunds, 2) }}</p>
            @endif
        </div>
    </div>
    @if (($schedule->rule_snapshot['government_level'] ?? $schedule->program->government_level) !== 'LGU')
        <p class="my-3 rounded bg-blue-50 p-3 text-sm text-blue-800 dark:bg-blue-950 dark:text-blue-200">Confirm receipt from the provincial or national program.</p>
    @endif
    @if ($notice)<x-feedback>{{ $notice }}</x-feedback>@endif
    <x-benefit-errors />

    @if ($smsOnly)
        @can('manage', \App\Models\BenefitSchedule::class)
            @if ($schedule->isPublished())
                <div class="mt-6 grid items-start gap-5 border-t border-[var(--line)] pt-5 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    <div class="grid gap-3">
                        <label class="field-label" for="payout-sms-message">SMS announcement</label>
                        <textarea id="payout-sms-message" wire:model="message" rows="8" maxlength="1600" aria-describedby="payout-sms-message-help" class="w-full resize-y rounded-lg border border-[var(--line)] bg-[var(--paper)] p-3 text-sm leading-6 text-[var(--ink)]"></textarea>
                        <p id="payout-sms-message-help" class="text-sm text-[var(--muted)]"><code>[PERIOD]</code> and <code>[AMOUNT]</code> come from each recipient's entitlement.</p>
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" class="secondary-button" wire:click="previewSms" wire:loading.attr="disabled">Preview message</button>
                            <span wire:loading wire:target="previewSms" class="text-sm text-[var(--muted)]" role="status">Preparing preview...</span>
                        </div>
                    </div>
                    <section class="grid gap-4 rounded-lg border border-[var(--line)] bg-[var(--paper)] p-4" aria-labelledby="payout-sms-preview-title">
                        <h4 id="payout-sms-preview-title" class="font-semibold">Message preview</h4>
                        @if ($preview)
                            <dl class="grid grid-cols-2 gap-3 text-sm">
                                <div><dt class="text-[var(--muted)]">Eligible for this program</dt><dd class="font-semibold tabular-nums">{{ number_format($preview['program_eligible'] ?? $preview['eligible']) }}</dd></div>
                                <div><dt class="text-[var(--muted)]">Ready to receive SMS</dt><dd class="font-semibold tabular-nums">{{ number_format($preview['eligible']) }}</dd></div>
                                <div><dt class="text-[var(--muted)]">No valid mobile number</dt><dd class="font-semibold tabular-nums">{{ number_format($preview['missing_mobile'] ?? 0) }}</dd></div>
                                <div><dt class="text-[var(--muted)]">Already notified</dt><dd class="font-semibold tabular-nums">{{ number_format($preview['already_notified'] ?? 0) }}</dd></div>
                            </dl>
                            <div class="rounded-md border border-[var(--line)] bg-[var(--white)] p-3 text-sm leading-6 wrap-break-word whitespace-pre-wrap">{{ $preview['example'] ?: 'No recipients are eligible for a new payout SMS.' }}</div>
                            @if ($preview['eligible'] > 0)
                                <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model="smsApproved" class="mt-1"> <span>I reviewed this message and the recipient counts.</span></label>
                                <div class="flex flex-wrap items-center gap-3">
                                    <button type="button" class="primary-button" wire:click="sendSms" wire:loading.attr="disabled">Queue payout SMS</button>
                                    <span wire:loading wire:target="sendSms" class="text-sm text-[var(--muted)]" role="status">Queueing messages...</span>
                                </div>
                            @endif
                        @else
                            <p class="text-sm text-[var(--muted)]">Preview the message to see how it will appear and how many recipients can receive it.</p>
                        @endif
                    </section>
                </div>
                <h4 id="payout-sms-recipients" class="mt-6 scroll-mt-6 border-t border-[var(--line)] pt-5 font-semibold">Batch recipients</h4>
                <x-staff.table label="Payout SMS recipients" class="mt-3">
                    <table><thead><tr><th scope="col">Senior / ID</th><th scope="col">Barangay</th><th scope="col">Original period</th><th scope="col">SMS status</th></tr></thead><tbody>
                        @forelse ($entries as $entry)
                            <tr wire:key="sms-recipient-{{ $entry->id }}">
                                <td>{{ $entry->seniorCitizen->full_name }}<p class="text-xs text-slate-500">{{ $entry->seniorCitizen->osca_id_number }}</p></td>
                                <td>{{ $entry->seniorCitizen->barangay->name }}</td>
                                <td>{{ $entry->period_key }}</td>
                                <td>{{ $entry->already_notified ? 'Already Notified' : 'Not notified' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4">No recipients are assigned to this schedule.</td></tr>
                        @endforelse
                    </tbody></table>
                </x-staff.table>
                @if ($entries->hasPages())
                    {{ $entries->onEachSide(1)->links('components.pagination.livewire', ['label' => 'Payout SMS recipients pagination', 'scrollTarget' => 'payout-sms-recipients']) }}
                @endif
            @else
                <p class="mt-4 text-sm">Publish the payout schedule before sending SMS.</p>
                <a class="secondary-button mt-4" href="{{ route('payout-schedules.manage', $schedule) }}">Review payout schedule</a>
                <pre class="mt-4 whitespace-pre-wrap font-sans text-sm">{{ $message }}</pre>
            @endif
        @endcan
    @else
        @if ($schedule->preparation_token)
            @can('manage', \App\Models\BenefitSchedule::class)
                <p wire:poll.2s="continuePreparation" class="my-3 text-sm" role="status">Preparing recipients...</p>
            @else
                <p wire:poll.10s.visible class="my-3 text-sm" role="status">Preparing recipients...</p>
            @endcan
        @elseif ($schedule->status === 'DRAFT' && $schedule->preparation_failed_at)
            <p class="field-error my-3" role="alert">Refresh the eligibility list before reviewing or publishing this draft.</p>
        @endif
        @can('manage', \App\Models\BenefitSchedule::class)
            @if ($schedule->status === 'DRAFT')
                <form wire:submit="fund" class="my-4 flex flex-wrap items-end gap-3">
                    <label class="field-label">Payout amount for recipients without one<input wire:model="amount" type="number" step="0.01" min="0.01"></label>
                    <button class="secondary-button" wire:loading.attr="disabled">Save payout amount</button>
                </form>
                @if ($requiresRecipientReview)
                    <label class="field-label">Review or exclusion note<textarea wire:model="reviewNote" rows="2" maxlength="1000" placeholder="Required when excluding a recipient"></textarea></label>
                @endif
                <div class="my-4 flex flex-wrap gap-3">
                    <button type="button" class="secondary-button" wire:click="regenerate" wire:loading.attr="disabled">Refresh eligibility list</button>
                    <button type="button" class="primary-button" wire:click="publish" data-confirm-title="Publish payout schedule?" data-confirm="Confirm the beneficiary list and payout amounts." data-confirm-label="Publish schedule" wire:loading.attr="disabled" @disabled($schedule->preparation_token || $schedule->preparation_failed_at || ! $recipientTotal)>Publish schedule</button>
                    <button type="button" class="secondary-button" wire:click="cancel" data-confirm-title="Cancel this draft?" data-confirm="Included benefits will be available for future schedules." data-confirm-label="Cancel draft" data-confirm-tone="danger" wire:loading.attr="disabled">Cancel draft</button>
                </div>
            @elseif ($schedule->isPublished())
                <div class="my-4 flex flex-wrap items-center gap-3">
                    <a class="secondary-button" href="{{ route('sms.blasts.create', ['benefit_schedule_id' => $schedule->id]) }}">Send payout SMS</a>
                    @unless ($schedule->isOngoing())
                        <button type="button" class="primary-button" wire:click="start" wire:loading.attr="disabled" @disabled($schedule->scheduled_at->isFuture())>Start payout</button>
                        @if ($schedule->scheduled_at->isFuture())<p class="text-sm text-slate-500">Available at the scheduled start time.</p>@endif
                    @endunless
                </div>
                @if ($schedule->canProcess())
                    <form wire:submit="close" class="my-4 flex flex-wrap items-center gap-3">
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="closeConfirmed" required> Mark remaining pending benefits as unclaimed.</label>
                        <button type="submit" class="secondary-button" wire:loading.attr="disabled">Close payout</button>
                    </form>
                @endif
            @elseif ($schedule->status === 'CLOSED' && $rescheduleTargets->isNotEmpty())
                <div class="field-label my-4 max-w-lg"><label data-select-label>Reschedule unclaimed benefits</label><x-select label="Reschedule unclaimed benefits" wire:model="targetSchedule"><option value="">Select a draft for this program</option>@foreach ($rescheduleTargets as $target)<option value="{{ $target->id }}">{{ $target->reference_number }} / {{ $target->payoutWindow() }}</option>@endforeach</x-select></div>
            @endif
        @endcan
        <p wire:loading class="my-3 text-sm" role="status">Updating schedule...</p>
        @if ($recipientTotal)
            <div class="mt-4 flex flex-wrap items-center gap-2">
                <a class="secondary-button gap-2" href="{{ route('payout-schedules.recipients.export', [$schedule, 'pdf']) }}"><x-admin.icon name="file-text" size="16" /> Export PDF</a>
                <a class="secondary-button gap-2" href="{{ route('payout-schedules.recipients.export', [$schedule, 'xlsx']) }}"><x-admin.icon name="download" size="16" /> Export XLSX</a>
            </div>
        @endif
        @php
            $canManageRecipients = auth()->user()->can('manage', \App\Models\BenefitSchedule::class);
            $canReviewRecipients = $schedule->status === 'DRAFT' && $requiresRecipientReview && ! $schedule->preparation_token && ! $schedule->preparation_failed_at;
            $canClaimRecipients = $schedule->canProcess();
            $canRescheduleRecipients = $schedule->status === 'CLOSED' && $rescheduleTargets->isNotEmpty();
            $recipientActions = $entries->keyBy('id')->map(fn ($entry) => match (true) {
                ! $canManageRecipients => null,
                $canReviewRecipients => 'review',
                $canClaimRecipients && $schedule->claimIsPending($entry->status) => 'claim',
                $canRescheduleRecipients && $entry->status->value === 'UNCLAIMED' && $entry->benefit_schedule_id === $schedule->id => 'reschedule',
                default => null,
            });
            $showRecipientActions = $recipientActions->filter()->isNotEmpty() || $entries->contains(fn ($entry) => $entry->payments->isNotEmpty());
        @endphp
        <x-staff.table id="schedule-recipients" label="Schedule recipients" class="mt-4 scroll-mt-6">
            <table><thead><tr><th scope="col">Senior / ID</th><th scope="col">Barangay</th><th scope="col">Original period</th><th scope="col">Amount</th><th scope="col">Status</th>@if ($showRecipientActions)<th scope="col">Action</th>@endif</tr></thead><tbody>
                @forelse ($entries as $entry)
                    <tr wire:key="schedule-entry-{{ $entry->id }}">
                        <td><a href="{{ route('senior-citizens.show', $entry->seniorCitizen) }}" class="text-button">{{ $entry->seniorCitizen->full_name }}</a><p class="text-xs text-slate-500">{{ $entry->seniorCitizen->osca_id_number }}</p></td>
                        <td>{{ $entry->seniorCitizen->barangay->name }}</td>
                        <td>{{ $entry->period_key }}</td>
                        <td>{{ $entry->amount === null ? 'Awaiting funds' : 'PHP '.number_format((float) $entry->amount, 2) }}</td>
                        <td>
                            {{ $entry->scheduleStatusLabel() }}
                            @if ($schedule->status === 'DRAFT' && $requiresRecipientReview)<p class="text-xs text-slate-500">{{ $entry->reviewed_at ? 'Staff checked' : 'Needs staff review' }}</p>@endif
                            @if ($entry->already_notified)<p class="text-xs text-slate-500">Already Notified</p>@endif
                            @if ($entry->payments->whereNotNull('reversed_at')->isNotEmpty())<p class="text-xs text-slate-500">Reversed claim</p>@endif
                        </td>
                        @if ($showRecipientActions)
                        <td>
                            @if ($recipientActions[$entry->id] === 'review')
                                <div class="flex gap-3"><button type="button" class="text-button" wire:click="review({{ $entry->id }}, true)" wire:loading.attr="disabled">Check and include</button><button type="button" class="text-button" wire:click="review({{ $entry->id }}, false)" wire:loading.attr="disabled">Exclude</button></div>
                            @elseif ($recipientActions[$entry->id] === 'claim')
                                <button type="button" class="primary-button" wire:click="$dispatch('view-payout', { source: 'benefit', payoutId: {{ $entry->id }} })">Record claim</button>
                            @elseif ($recipientActions[$entry->id] === 'reschedule')
                                <button type="button" class="text-button" wire:click="reschedule({{ $entry->id }})" wire:loading.attr="disabled">Reschedule</button>
                            @endif
                            @if ($entry->payments->isNotEmpty())
                                <button type="button" class="text-button" wire:click="$dispatch('view-payout', { source: 'benefit', payoutId: {{ $entry->id }} })">View claim history</button>
                            @endif
                        </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $showRecipientActions ? 6 : 5 }}">{{ match (true) { (bool) $schedule->preparation_token => 'Checking the Senior Masterlist…', (bool) $schedule->preparation_failed_at => 'Recipient list needs a refresh.', $schedule->status === 'DRAFT' => 'No eligible seniors were available for this program, period, and barangay selection.', default => 'No recipients are assigned to this schedule.' } }}</td></tr>
                @endforelse
            </tbody></table>
        </x-staff.table>
        @if ($entries->hasPages())
            {{ $entries->onEachSide(1)->links('components.pagination.livewire', ['label' => 'Schedule recipients pagination', 'scrollTarget' => 'schedule-recipients']) }}
        @endif
        <livewire:payouts.details />
    @endif
</x-benefit-panel>
