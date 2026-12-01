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
                <p>Available: PHP {{ number_format((float) $schedule->available_funds, 2) }}</p>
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
                <div class="mt-5 grid gap-4 md:grid-cols-2">
                    <div class="field-label"><label data-select-label>Audience</label><x-select label="Audience" wire:model="smsBarangay"><option value="">Entire scheduled batch</option>@foreach ($barangays as $barangay)<option wire:key="sms-barangay-{{ $barangay->id }}" value="{{ $barangay->id }}">{{ $barangay->name }}</option>@endforeach</x-select></div>
                    <label class="field-label">SMS announcement<textarea wire:model="message" rows="10" maxlength="1600"></textarea><span class="field-helper">[PERIOD] and [AMOUNT] come from each recipient's entitlement.</span></label>
                    <div><button type="button" class="secondary-button" wire:click="previewSms" wire:loading.attr="disabled">Preview message and audience</button></div>
                    @if ($preview)
                        <div class="rounded-lg border border-[var(--line)] p-4">
                            <p class="text-sm">{{ $preview['eligible'] }} recipients / {{ $preview['excluded'] }} excluded ({{ $preview['already_notified'] ?? 0 }} Already Notified)</p>
                            <pre class="mt-3 whitespace-pre-wrap font-sans text-sm">{{ $preview['example'] ?: 'No recipients are eligible for a new payout SMS.' }}</pre>
                        </div>
                        @if ($preview['eligible'] > 0)
                            <label class="text-sm"><input type="checkbox" wire:model="smsApproved"> I reviewed this message and audience.</label>
                            <div><button type="button" class="primary-button" wire:click="sendSms" wire:loading.attr="disabled">Queue payout SMS</button></div>
                        @endif
                    @endif
                </div>
                <x-staff.table id="payout-sms-recipients" label="Payout SMS recipients" class="mt-4 scroll-mt-6">
                    <table><thead><tr><th scope="col">Senior / ID</th><th scope="col">Original period</th><th scope="col">SMS status</th></tr></thead><tbody>
                        @forelse ($entries as $entry)
                            <tr wire:key="sms-recipient-{{ $entry->id }}">
                                <td>{{ $entry->seniorCitizen->full_name }}<p class="text-xs text-slate-500">{{ $entry->seniorCitizen->osca_id_number }}</p></td>
                                <td>{{ $entry->period_key }}</td>
                                <td>{{ $entry->already_notified ? 'Already Notified' : 'Not notified' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3">No recipients are assigned to this schedule.</td></tr>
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
                    <label class="field-label">Amount for unfunded entitlements<input wire:model="amount" type="number" step="0.01" min="0.01"></label>
                    <label class="field-label">Available funds<input wire:model="funds" type="number" step="0.01" min="0" required></label>
                    <button class="secondary-button" wire:loading.attr="disabled">Save funding</button>
                </form>
                @if ($requiresRecipientReview)
                    <label class="field-label">Review or exclusion note<textarea wire:model="reviewNote" rows="2" maxlength="1000" placeholder="Required when excluding a recipient"></textarea></label>
                @endif
                <div class="my-4 flex flex-wrap gap-3">
                    <button type="button" class="secondary-button" wire:click="regenerate" wire:loading.attr="disabled">Refresh eligibility list</button>
                    <button type="button" class="primary-button" wire:click="publish" data-confirm-title="Publish payout schedule?" data-confirm="Confirm the beneficiary list and funding for this payout." data-confirm-label="Publish schedule" wire:loading.attr="disabled" @disabled($schedule->preparation_token || $schedule->preparation_failed_at || ! $recipientTotal)>Publish schedule</button>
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
        @php($showRecipientActions = $schedule->status !== 'DRAFT' || $requiresRecipientReview)
        <x-staff.table id="schedule-recipients" label="Schedule recipients" class="mt-4 scroll-mt-6">
            <table><thead><tr><th scope="col">Senior / ID</th><th scope="col">Barangay</th><th scope="col">Original period</th><th scope="col">Amount</th><th scope="col">Status</th>@if ($showRecipientActions)<th scope="col">Action</th>@endif</tr></thead><tbody>
                @forelse ($entries as $entry)
                    <tr wire:key="schedule-entry-{{ $entry->id }}">
                        <td><a href="{{ route('senior-citizens.show', $entry->seniorCitizen) }}" class="text-button">{{ $entry->seniorCitizen->full_name }}</a><p class="text-xs text-slate-500">{{ $entry->seniorCitizen->osca_id_number }}</p></td>
                        <td>{{ $entry->seniorCitizen->barangay->name }}</td>
                        <td>{{ $entry->period_key }}</td>
                        <td>{{ $entry->amount === null ? 'Awaiting funds' : 'PHP '.number_format((float) $entry->amount, 2) }}</td>
                        <td>
                            {{ match ($entry->historical_outcome ?? $entry->status->value) { 'UNPAID', 'SELECTED' => 'Pending', 'REVERSED' => 'Unclaimed', default => ucfirst(strtolower($entry->historical_outcome ?? $entry->status->value)) } }}
                            @if ($schedule->status === 'DRAFT' && $requiresRecipientReview)<p class="text-xs text-slate-500">{{ $entry->reviewed_at ? 'Staff checked' : 'Needs staff review' }}</p>@endif
                            @if ($entry->already_notified)<p class="text-xs text-slate-500">Already Notified</p>@endif
                            @if ($entry->payments->whereNotNull('reversed_at')->isNotEmpty())<p class="text-xs text-slate-500">Reversed claim</p>@endif
                        </td>
                        @if ($showRecipientActions)
                        <td>
                            @can('manage', \App\Models\BenefitSchedule::class)
                                @if ($schedule->status === 'DRAFT' && ! $schedule->preparation_token && ! $schedule->preparation_failed_at)
                                    <div class="flex gap-3"><button type="button" class="text-button" wire:click="review({{ $entry->id }}, true)" wire:loading.attr="disabled">Check and include</button><button type="button" class="text-button" wire:click="review({{ $entry->id }}, false)" wire:loading.attr="disabled">Exclude</button></div>
                                @elseif ($schedule->canProcess() && $schedule->claimIsPending($entry->status))
                                    <button type="button" class="primary-button" wire:click="$dispatch('view-payout', { source: 'benefit', payoutId: {{ $entry->id }} })">Record claim</button>
                                @elseif ($schedule->status === 'CLOSED' && $entry->status->value === 'UNCLAIMED' && $entry->benefit_schedule_id === $schedule->id && $rescheduleTargets->isNotEmpty())
                                    <button type="button" class="text-button" wire:click="reschedule({{ $entry->id }})" wire:loading.attr="disabled">Reschedule</button>
                                @endif
                            @endcan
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
