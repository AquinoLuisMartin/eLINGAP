<x-benefit-panel>
    <header class="grid gap-5 border-b border-[var(--line)] pb-5 lg:grid-cols-[minmax(0,1fr)_auto]">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <p class="section-kicker wrap-anywhere">{{ $schedule->reference_number }}</p>
                <x-badge :status="$schedule->workflowLabel()" />
            </div>
            <h3 class="mt-2 text-xl font-semibold sm:text-2xl">{{ $schedule->program->name }}</h3>
            @if ($schedule->batch_name)<p class="font-medium">{{ $schedule->batch_name }}</p>@endif
            <dl class="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div>
                    <dt class="text-[var(--muted)]">Payout window</dt>
                    <dd class="mt-1 font-medium">{{ $schedule->payoutWindow() }}</dd>
                </div>
                <div>
                    <dt class="text-[var(--muted)]">Venue</dt>
                    <dd class="mt-1 font-medium wrap-break-word">{{ $schedule->needsSchedulingDetails() ? 'Venue not set' : $schedule->location }}</dd>
                </div>
                @unless ($smsOnly)
                    <div class="sm:col-span-2">
                        <dt class="text-[var(--muted)]">Barangays in this batch</dt>
                        <dd class="mt-1 font-medium">{{ ! $schedule->barangay_ids ? 'All barangays' : ($batchBarangays ?: 'Saved barangays unavailable') }}</dd>
                    </div>
                @endunless
            </dl>
            @if ($schedule->remarks)<p class="mt-3 text-sm text-[var(--muted)]">{{ $schedule->remarks }}</p>@endif
        </div>
        <dl class="flex flex-wrap gap-x-6 gap-y-3 self-start rounded-lg border border-[var(--line)] bg-[var(--paper)] px-4 py-3 text-sm">
            <div>
                <dt class="text-[var(--muted)]">Recipients</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums">{{ number_format($recipientTotal) }}</dd>
            </div>
            @if ($schedule->status === 'DRAFT')
                <div>
                    <dt class="text-[var(--muted)]">Required funds</dt>
                    <dd class="mt-1 text-lg font-semibold tabular-nums">{{ \App\Support\PhilippineCurrency::format($requiredFunds) }}</dd>
                </div>
            @endif
        </dl>
    </header>
    @if (($schedule->rule_snapshot['government_level'] ?? $schedule->program->government_level) !== 'LGU')
        <p class="my-3 rounded bg-blue-50 p-3 text-sm text-blue-800 dark:bg-blue-950 dark:text-blue-200">Confirm receipt from the provincial or national program.</p>
    @endif
    @if ($notice)<x-feedback class="mt-4">{{ $notice }}</x-feedback>@endif
    <x-benefit-errors />

    @if ($smsOnly)
        @can('manage', \App\Models\BenefitSchedule::class)
            @if ($schedule->isPublished() && ! $schedule->isOngoing())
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
            <p class="field-error my-3" role="alert">Refresh the eligibility list before publishing this draft.</p>
        @endif
        @can('manage', \App\Models\BenefitSchedule::class)
            @if ($canEdit && $schedule->status === 'DRAFT')
                <div class="my-3"><button type="button" class="secondary-button" wire:click="editSchedule" wire:loading.attr="disabled">{{ $schedule->needsSchedulingDetails() ? 'Set payout details' : 'Edit Schedule' }}</button></div>
                @if ($editing)
                    <form wire:submit="saveSchedule" class="my-4 grid gap-3 sm:grid-cols-2">
                        <label class="field-label">Batch name<input wire:model="edit.batch_name" data-uppercase class="uppercase" maxlength="100" required></label>
                        <label class="field-label">Payout venue<input wire:model="edit.location" data-uppercase class="uppercase" maxlength="250" required></label>
                        <label class="field-label">Payout date and start time<input type="datetime-local" wire:model="edit.scheduled_at" required></label>
                        <label class="field-label">Payout date and end time<input type="datetime-local" wire:model="edit.ends_at" required></label>
                        <label class="field-label sm:col-span-2">Remarks (optional)<textarea wire:model="edit.remarks" maxlength="1500" rows="2"></textarea></label>
                        <div><button type="submit" class="primary-button" wire:loading.attr="disabled">Save Schedule</button></div>
                    </form>
                @endif
            @endif
            @if ($schedule->status === 'DRAFT')
                <form wire:submit="fund" class="my-4 flex flex-wrap items-end gap-3">
                    <label class="field-label">Payout amount for recipients without one<input wire:model="amount" type="number" step="0.01" min="0.01"></label>
                    <button class="secondary-button" wire:loading.attr="disabled">Save payout amount</button>
                </form>
                <div class="my-4 flex flex-wrap gap-3">
                    @unless ($schedule->isFollowUp())
                        <button type="button" class="secondary-button" wire:click="regenerate" wire:loading.attr="disabled">Refresh eligibility list</button>
                    @endunless
                    <button type="button" class="primary-button" wire:click="publish" data-confirm-title="Publish payout schedule?" data-confirm="Publish this schedule for its eligible recipients." data-confirm-label="Publish schedule" wire:loading.attr="disabled" @disabled($schedule->preparation_token || $schedule->preparation_failed_at || $schedule->needsSchedulingDetails() || ! $recipientTotal)>Publish schedule</button>
                    <button type="button" class="secondary-button" wire:click="cancel" data-confirm-title="Cancel this draft?" data-confirm="Included benefits will be available for future schedules." data-confirm-label="Cancel draft" data-confirm-tone="danger" wire:loading.attr="disabled">Cancel draft</button>
                </div>
            @elseif ($schedule->isPublished() && ! $finalizing)
                <div class="my-4 flex flex-wrap items-center gap-3">
                    @if ($schedule->isOngoing())
                        <button type="button" class="primary-button" wire:click="reviewFinalization" wire:loading.attr="disabled">Finalize Payout</button>
                    @else
                        <a class="secondary-button" href="{{ route('sms.blasts.create', ['benefit_schedule_id' => $schedule->id]) }}">Send payout SMS</a>
                        <button type="button" class="primary-button" wire:click="start" wire:loading.attr="disabled" data-confirm-title="Start Payout?" data-confirm="Starting this payout allows claims to be recorded." data-confirm-label="Start Payout">Start Payout</button>
                        <button type="button" class="secondary-button" wire:click="reviewReschedule" wire:loading.attr="disabled" aria-expanded="{{ $rescheduling ? 'true' : 'false' }}">Reschedule Payout</button>
                        <button type="button" class="danger-button" wire:click="cancelPayout" wire:loading.attr="disabled" data-confirm-title="Cancel this payout?" data-confirm="Recorded payments stay in the batch history. Unpaid benefits become available for a future schedule." data-confirm-label="Cancel Payout" data-confirm-tone="danger">Cancel Payout</button>
                    @endif
                </div>
                @if ($rescheduling && $schedule->isScheduled())
                    <form wire:submit="saveReschedule" class="my-4 grid gap-3 rounded-lg border border-[var(--line)] p-4 sm:grid-cols-2" aria-labelledby="reschedule-payout-title">
                        <div class="sm:col-span-2">
                            <h4 id="reschedule-payout-title" class="font-semibold">Reschedule Payout</h4>
                            <p class="text-sm">Update the payout date, time, and venue. The beneficiary list stays with this batch.</p>
                        </div>
                        <label class="field-label">New payout date<input type="date" wire:model="reschedule.date" required></label>
                        <label class="field-label">New venue<input wire:model="reschedule.location" data-uppercase class="uppercase" maxlength="250" required></label>
                        <label class="field-label">Start time (Philippine time)<input type="time" wire:model="reschedule.start_time" required></label>
                        <label class="field-label">End time (Philippine time)<input type="time" wire:model="reschedule.end_time" required></label>
                        <div class="flex flex-wrap gap-2 sm:col-span-2">
                            <button type="submit" class="primary-button" wire:loading.attr="disabled">Save new schedule</button>
                            <button type="button" class="secondary-button" wire:click="cancelReschedule" wire:loading.attr="disabled">Cancel</button>
                        </div>
                    </form>
                @endif
            @elseif ($schedule->status === 'CLOSED' && $canReschedule)
                <div class="my-4 flex flex-wrap items-end gap-3">
                    @if ($rescheduleTargets->isNotEmpty())
                        <div class="field-label max-w-lg"><label data-select-label>Reschedule Unclaimed</label><x-select label="Reschedule Unclaimed" wire:model="targetSchedule"><option value="">Select a draft for this program</option>@foreach ($rescheduleTargets as $target)<option value="{{ $target->id }}">{{ $target->reference_number }} / {{ $target->payoutWindow() }}</option>@endforeach</x-select></div>
                    @endif
                    <a class="secondary-button" href="{{ route('payout-schedules.create', ['program_id' => $schedule->program_id]) }}">Create reschedule draft</a>
                </div>
            @endif
        @endcan
        @if ($schedule->isPublished() || $schedule->status === 'CLOSED' || ($schedule->status === 'CANCELLED' && $recipientTotal))
            <section class="my-4 rounded-lg border border-[var(--line)] p-4" aria-label="Payout Summary">
                <h4 class="font-semibold">{{ $finalizing ? 'Review distribution before finalizing' : 'Payout Summary' }}</h4>
                <dl class="mt-3 grid grid-cols-2 gap-3 text-sm md:grid-cols-3">
                    @foreach (['Total Beneficiaries' => 'total', 'Claimed Beneficiaries' => 'claimed', 'Unclaimed Beneficiaries' => 'unclaimed', 'Personal Claims' => 'personal', 'Authorized Representative Claims' => 'representative'] as $label => $key)
                        <div><dt>{{ $label }}</dt><dd class="font-semibold">{{ number_format($summary[$key]) }}</dd></div>
                    @endforeach
                    @foreach (['Total Allocated Amount' => 'allocated', 'Total Distributed Amount' => 'distributed', 'Remaining Undistributed Amount' => 'undistributed'] as $label => $key)
                        <div><dt>{{ $label }}</dt><dd class="font-semibold">{{ \App\Support\PhilippineCurrency::format($summary[$key]) }}</dd></div>
                    @endforeach
                    <div><dt>Distribution Progress</dt><dd class="font-semibold">{{ $summary['progress'] }}%</dd></div>
                </dl>
                @if ($finalizing && $schedule->isOngoing())
                    <form wire:submit="close" class="mt-4 grid gap-3">
                        <p class="text-sm">Pending and unclaimed benefits without a recorded payment will move to a follow-up draft in Payout Schedules.</p>
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="closeConfirmed" required><span><strong>Confirm Payout Completion</strong><br>I confirm that all recorded claim statuses and recipient information accurately reflect the actual distribution of benefits.</span></label>
                        <div class="flex gap-2"><button type="button" class="secondary-button" wire:click="cancelFinalization">Cancel</button><button type="submit" class="primary-button" wire:loading.attr="disabled" @disabled(! $closeConfirmed)>Confirm Finalization</button></div>
                    </form>
                @endif
            </section>
            <dl class="my-3 grid gap-2 text-sm sm:grid-cols-3">
                @foreach (['Created' => [$schedule->created_at, $schedule->creator], 'Started' => [$schedule->started_at, $schedule->starter], 'Completed' => [$schedule->closed_at, $schedule->closer]] as $label => [$timestamp, $staff])
                    @if ($timestamp)<div><dt class="font-semibold">{{ $label }}</dt><dd>{{ $timestamp->format('M j, Y g:i A') }}<br>{{ $staff?->full_name ?? 'Staff not recorded' }}</dd></div>@endif
                @endforeach
            </dl>
        @endif
        <p wire:loading class="my-3 text-sm" role="status">Updating schedule...</p>
        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-[var(--line)] pt-4">
            <h4 class="text-base font-semibold">{{ $schedule->isFollowUpDraft() ? 'Pending and unclaimed beneficiaries' : 'Beneficiary list' }}</h4>
            @if ($recipientTotal)
                <div class="flex flex-wrap items-center gap-2">
                    <a class="secondary-button gap-2" href="{{ route('payout-schedules.recipients.export', [$schedule, 'pdf']) }}"><x-admin.icon name="file-text" size="16" /> Print Beneficiary List</a>
                    <a class="secondary-button gap-2" href="{{ route('payout-schedules.recipients.export', [$schedule, 'xlsx']) }}"><x-admin.icon name="download" size="16" /> Export XLSX</a>
                </div>
            @endif
        </div>
        <div class="mt-4 grid gap-3 sm:grid-cols-3">
            <label class="field-label">Search name or OSCA ID<input type="search" wire:model.live.debounce.300ms="search" maxlength="100"></label>
            <div class="field-label">
                <label data-select-label>Filter roster by barangay</label>
                <x-select label="Filter roster by barangay" wire:model.live="barangay" searchable>
                    <option value="">All in this roster</option>
                    @foreach ($barangays as $option)
                        <option wire:key="schedule-barangay-{{ $option->id }}" value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </x-select>
            </div>
            @if ($schedule->isPublished() || $schedule->status === 'CLOSED' || $schedule->isFollowUpDraft())
                <div class="field-label">
                    <label data-select-label>Claim status</label>
                    <x-select label="Claim status" wire:model.live="claimStatus">
                        <option value="">All statuses</option>
                        @unless ($schedule->isFollowUpDraft())
                            <option value="CLAIMED">Claimed</option>
                        @endunless
                        @if ($schedule->isPublished() || $schedule->isFollowUpDraft())
                            <option value="PENDING">Pending</option>
                        @endif
                        <option value="UNCLAIMED">Unclaimed</option>
                    </x-select>
                </div>
            @endif
        </div>
        @php
            $canManageRecipients = auth()->user()->can('manage', \App\Models\BenefitSchedule::class);
            $canClaimRecipients = $schedule->canProcess();
            $canRescheduleRecipients = $schedule->status === 'CLOSED' && $rescheduleTargets->isNotEmpty();
            $recipientActions = $entries->keyBy('id')->map(fn ($entry) => match (true) {
                ! $canManageRecipients => null,
                $canClaimRecipients && $schedule->claimIsPending($entry->status) => 'claim',
                $canRescheduleRecipients && $entry->status->value === 'UNCLAIMED' && $entry->benefit_schedule_id === $schedule->id => 'reschedule',
                default => null,
            });
        @endphp
        <x-staff.table id="schedule-recipients" label="Schedule recipients" class="mt-4 scroll-mt-6">
            <table class="w-full xl:table-fixed max-lg:block max-lg:min-w-0! max-lg:[&_thead]:sr-only max-lg:[&_tbody]:block max-lg:[&_tr]:grid max-lg:[&_tr]:grid-cols-2 [&_:is(th,td)]:whitespace-normal! [&_:is(th,td)]:wrap-anywhere max-lg:[&_td]:block max-lg:[&_td]:min-w-0 max-lg:[&_td]:before:block max-lg:[&_td]:before:text-xs max-lg:[&_td]:before:font-medium max-lg:[&_td]:before:content-[attr(data-label)]">
                <thead>
                    <tr>
                        <th scope="col" class="xl:w-[max(7%,7rem)]">OSCA ID</th>
                        <th scope="col" class="xl:w-[25%]">Senior Citizen Name</th>
                        <th scope="col" class="xl:w-[12%]">Barangay</th>
                        <th scope="col" class="xl:w-[10%]">Benefit Amount</th>
                        <th scope="col" class="xl:w-[8%]">Claim Status</th>
                        <th scope="col" class="xl:w-[12%]">Claimed By</th>
                        <th scope="col" class="xl:w-[13%]">Claim Date</th>
                        <th scope="col" class="xl:w-[13%]">Action</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($entries as $entry)
                    @php($payment = $entry->payments->firstWhere('reversed_at', null))
                    <tr wire:key="schedule-entry-{{ $entry->id }}">
                        <td data-label="OSCA ID"><span class="whitespace-nowrap">{{ $entry->seniorCitizen->osca_id_number }}</span></td>
                        <td data-label="Senior citizen"><a href="{{ route('senior-citizens.show', $entry->seniorCitizen) }}" class="text-[var(--blue)] hover:underline dark:text-blue-300">{{ $entry->seniorCitizen->full_name }}</a></td>
                        <td data-label="Barangay">{{ $entry->seniorCitizen->barangay->name }}</td>
                        <td data-label="Benefit amount">{{ $entry->payoutAmount() === null ? 'Awaiting funds' : \App\Support\PhilippineCurrency::format($entry->payoutAmount()) }}</td>
                        <td data-label="Claim status">
                            <x-badge :status="match (true) {
                                (bool) $payment, $entry->scheduleStatusLabel() === 'Claimed' => 'CLAIMED',
                                $schedule->status === 'CLOSED', $entry->scheduleStatusLabel() === 'Unclaimed' => 'UNCLAIMED',
                                default => 'PENDING',
                            }" class="min-w-max whitespace-nowrap" />
                        </td>
                        <td data-label="Claimed by">{{ $payment?->claimant_name ?? '—' }}</td>
                        <td data-label="Claim date">
                            @if ($payment?->actual_claimed_at)
                                {{ $payment->actual_claimed_at->format('M j, Y g:i A') }}
                            @elseif ($payment?->created_at)
                                <span class="text-sm">Recorded {{ $payment->created_at->format('M j, Y g:i A') }}</span>
                            @else
                                —
                            @endif
                        </td>
                        <td data-label="Action">
                            @if ($recipientActions[$entry->id] === 'claim' && ! $payment)
                                <button type="button" class="secondary-button h-auto! max-w-full whitespace-normal!" wire:click="$dispatch('view-payout', { source: 'benefit', payoutId: {{ $entry->id }}, scheduleId: {{ $schedule->id }}, claim: true })">Update Status</button>
                            @elseif ($recipientActions[$entry->id] === 'reschedule')
                                <button type="button" class="text-button" wire:click="reschedule({{ $entry->id }})" wire:loading.attr="disabled">Reschedule</button>
                            @endif
                            @if ($entry->payments->isNotEmpty())
                                <button type="button" class="text-button" wire:click="$dispatch('view-payout', { source: 'benefit', payoutId: {{ $entry->id }}, scheduleId: {{ $schedule->id }}, readOnly: true })">View Claim Details</button>
                            @elseif (! $recipientActions[$entry->id] && ! $entry->already_notified)
                                —
                            @endif
                            @if ($entry->already_notified)<p class="mt-1 text-xs text-slate-500">Already Notified</p>@endif
                            @if ($entry->payments->whereNotNull('reversed_at')->isNotEmpty())<p class="mt-1 text-xs text-slate-500">Reversed claim</p>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="max-lg:col-span-2" colspan="8">{{ match (true) { (bool) $schedule->preparation_token => 'Checking the Senior Masterlist…', (bool) $schedule->preparation_failed_at => 'Recipient list needs a refresh.', $schedule->status === 'DRAFT' && ! $recipientTotal => 'No eligible seniors were available for this program, period, and barangay selection.', default => 'No beneficiaries match this view.' } }}</td></tr>
                @endforelse
            </tbody></table>
        </x-staff.table>
        @if ($entries->hasPages())
            {{ $entries->links('components.pagination.livewire', [
                'label' => 'Schedule recipients pagination',
                'scrollTarget' => 'schedule-recipients',
                'compact' => true,
            ]) }}
        @endif
        <livewire:payouts.details />
    @endif
</x-benefit-panel>
