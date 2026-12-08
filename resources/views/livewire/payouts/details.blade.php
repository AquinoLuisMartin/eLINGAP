<div>
    @if ($record)
        <div wire:key="payout-details-{{ $source }}-{{ $payoutId }}" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="payout-details-title" x-data="{}" x-trap.inert.noscroll="true" @keydown.escape.window="$refs.closePayout.click()">
            <section class="max-h-[90dvh] w-full max-w-2xl overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-lg dark:border-slate-700 dark:bg-slate-900">
                <header class="flex items-center justify-between gap-3 border-b border-slate-200 p-4 dark:border-slate-700">
                    <h2 id="payout-details-title" class="text-lg font-semibold">{{ $claimFormOpen && $canClaim ? 'Confirm Benefit Claim' : 'Payout Details' }}</h2>
                    <button type="button" x-ref="closePayout" wire:click="close" class="secondary-button" wire:loading.attr="disabled" @if ($claimFormOpen && $ownsHold) data-confirm="Close and release this claim for another staff member? Continue only if the benefit has not been handed over." @endif>Close</button>
                </header>
                @if ($message)
                    <div class="fixed top-5 right-5 z-[60] w-80 max-w-[calc(100vw-2.5rem)] rounded-lg border border-[var(--line)] bg-[var(--white)] p-4 shadow-lg" role="{{ $succeeded ? 'status' : 'alert' }}">
                        <p class="text-sm font-semibold">{{ $succeeded ? 'Claim saved' : 'Claim not saved' }}</p>
                        <p class="mt-1 text-sm">{{ $message }}</p>
                        <button type="button" wire:click="dismissMessage" class="text-button mt-3">Dismiss</button>
                    </div>
                @endif
                <div class="flex flex-col gap-4 p-4">
                    <h3 class="text-sm font-semibold">Beneficiary &amp; Payout Information</h3>
                    <dl class="grid gap-3 rounded-lg border border-[var(--line)] p-3 text-sm sm:grid-cols-2">
                        @foreach ([
                            'Beneficiary' => $record->seniorCitizen->surname_first_name,
                            'OSCA ID' => $record->seniorCitizen->osca_id_number ?: 'Not issued',
                            'Barangay' => $record->seniorCitizen->barangay->name,
                            'Program' => $isBenefit ? $record->program->name : $record->schedule->program->name,
                            'Payout reference' => $batch?->reference_number ?? 'Not scheduled',
                            'Payout period' => $isBenefit ? $record->period_key : $record->schedule->scheduled_on->format('M j, Y'),
                            'Payout amount' => $record->amount !== null ? \App\Support\PhilippineCurrency::format($record->amount) : 'Not yet assigned',
                            'Payout status' => $isBenefit ? ($batch?->workflowLabel() ?? 'Not scheduled') : $batch->status,
                            'Claim status' => match ($record->status->value) { 'CLAIMED', 'RELEASED' => 'Claimed', 'UNPAID' => 'Pending', default => ucfirst(strtolower($record->status->value)) },
                        ] as $label => $value)
                            <div wire:key="payout-detail-{{ $loop->index }}"><dt class="text-xs text-[var(--muted)]">{{ $label }}</dt><dd class="mt-1 wrap-anywhere font-medium">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($isBenefit && $canClaim)
                        @if ($claimFormOpen)
                            <form wire:submit="confirmClaim" class="grid gap-3">
                                @if ($record->release_held_by && ! $ownsHold)
                                    <p class="text-sm font-semibold">Another session is processing this claim.</p>
                                    @if ($record->release_held_by === auth()->id())
                                        <button type="button" class="text-button justify-self-start" wire:click="releaseHold" wire:loading.attr="disabled" data-confirm-title="Cancel the release reservation?" data-confirm="Cancel only if the benefit has not been handed over." data-confirm-label="Cancel reservation">Cancel reservation</button>
                                        <button type="button" class="text-button justify-self-start" wire:click="resumeHold" wire:loading.attr="disabled" data-confirm-title="Resume the reserved claim here?" data-confirm="Stop using the earlier session for this claim before continuing here." data-confirm-label="Resume reservation">Resume reservation</button>
                                    @endif
                                @endif
                                <div class="field-label">
                                    <label data-select-label>Claimed by</label>
                                    <x-select label="Claimed by" wire:model.live="form.claimant_type" required>
                                        <option value="">Select recipient type</option>
                                        <option value="SELF">Senior Citizen (Personal Claim)</option>
                                        <option value="REPRESENTATIVE">Authorized Person</option>
                                    </x-select>
                                </div>
                                @if ($form['claimant_type'] === 'REPRESENTATIVE')
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <label class="field-label">Representative's full name<input wire:model.live.blur="form.claimant_name" maxlength="350" required></label>
                                        <label class="field-label">Relationship to senior citizen<input wire:model.live.blur="form.claimant_relationship" maxlength="100" required></label>
                                        <label class="field-label">Presented valid ID type<input wire:model.live.blur="form.presented_id_type" maxlength="100" required></label>
                                        <label class="field-label">Remarks (optional)<input wire:model="form.remarks" maxlength="1000"></label>
                                    </div>
                                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="form.authorization_checked" required><span><strong>Confirm Documentary Verification</strong><br>I confirm that the authorized representative's identity, authorization letter, and applicable supporting documents have been physically presented and verified.</span></label>
                                @endif
                                @if ($record->schedule->requirements)
                                    <p class="text-sm text-[var(--muted)]">Requirements: {{ $record->schedule->requirements }}</p>
                                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="form.requirements_checked" required>I checked the announced requirements.</label>
                                @endif
                                @if ($record->rule_snapshot['groceries'] ?? false)
                                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="form.groceries_received" required>The claimant received the groceries.</label>
                                @endif
                                @if ($form['claimant_type'])
                                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model.live="form.receipt_confirmed" required><span><strong>Confirm Benefit Receipt</strong><br>{{ $form['claimant_type'] === 'SELF' ? "I confirm that the senior citizen's identity has been verified and the assistance has been successfully received." : 'I confirm that the authorized representative has successfully received the assistance on behalf of the senior citizen.' }}</span></label>
                                @endif
                                <p class="text-sm text-[var(--muted)]">The date and time are recorded automatically when you confirm.</p>
                                <p class="text-sm font-semibold">Once confirmed, this claim cannot be modified or reverted to Unclaimed.</p>
                                <x-benefit-errors />
                                @php
                                    $representativeReady = $form['claimant_type'] === 'REPRESENTATIVE' && $form['authorization_checked']
                                        && filled($form['claimant_name']) && filled($form['claimant_relationship']) && filled($form['presented_id_type']);
                                    $ready = $form['receipt_confirmed'] && ($form['claimant_type'] === 'SELF' || $representativeReady)
                                        && (! $record->schedule->requirements || $form['requirements_checked'])
                                        && (! ($record->rule_snapshot['groceries'] ?? false) || $form['groceries_received'])
                                        && ($ownsHold || (! $record->release_held_by && ! $record->schedule->isWithinPayoutWindow(now())));
                                @endphp
                                <div class="flex justify-end gap-2"><button type="button" class="secondary-button" wire:click="cancelClaim" wire:loading.attr="disabled" @if ($ownsHold) data-confirm="Cancel and release this claim for another staff member? Continue only if the benefit has not been handed over." @endif>Cancel</button><button type="submit" class="primary-button" wire:loading.attr="disabled" @disabled(! $ready)>Confirm Claim</button></div>
                            </form>
                        @else
                            <div class="flex justify-end"><button type="button" class="primary-button" wire:click="startClaim" wire:loading.attr="disabled">Record Claim</button></div>
                        @endif
                    @elseif (! in_array($record->status->value, ['CLAIMED', 'RELEASED']))
                        <div class="flex flex-col items-start gap-2">
                            <p class="text-xs text-[var(--muted)]">Claim recording requires an ongoing payout, a scheduled beneficiary, and available funding.</p>
                        </div>
                    @endif
                    @if ($isBenefit && $record->payments->isNotEmpty())
                        <section class="border-t border-[var(--line)] pt-4" aria-label="Claim Information">
                            <div class="mb-3 flex items-center gap-3"><h3 class="text-sm font-semibold">Claim Information</h3>@if ($record->payments->whereNull('reversed_at')->isNotEmpty())<x-badge status="CLAIMED" />@endif</div>
                            @if ($record->payments->whereNull('reversed_at')->isEmpty())<p class="mb-3 text-sm text-[var(--muted)]">No claim has been recorded for this payout.</p>@endif
                            <x-payout-claim-history :payments="$record->payments" :show-demo-notice="false" />
                        </section>
                    @elseif (! $isBenefit && $record->released_at)
                        <div class="flex items-center gap-3"><h3 class="text-sm font-semibold">Claim Information</h3>@if ($record->status->value === 'RELEASED')<x-badge status="CLAIMED" />@endif</div>
                        @php
                            $legacyProxy = in_array($record->claimant_type, ['PROXY', 'REPRESENTATIVE'], true);
                            $legacyFields = [
                                'Amount released' => \App\Support\PhilippineCurrency::format($record->amount),
                                'Claim date/time' => $record->released_at->format('M j, Y g:i A'),
                                'Claimant' => $record->claimant_name ?: 'Not recorded',
                                'Claim method' => $legacyProxy ? 'Proxy' : ($record->claimant_type === 'SELF' ? 'Personal' : 'Not recorded'),
                            ];
                            if ($legacyProxy) {
                                $legacyFields['Relationship'] = $record->claimant_relationship ?: 'Not recorded';
                                $legacyFields['Contact number'] = $record->claimant_contact ?: 'Not recorded';
                            }
                            $legacyFields['Processing staff'] = $record->releasedBy?->full_name ?: 'Staff account unavailable';
                            $legacyFields['Identity verification'] = match ($record->osca_id_checked) { true => 'Verified', false => 'Not verified', default => 'Not recorded' };
                            if ($legacyProxy) {
                                $legacyFields['Authorization verification'] = match ($record->authorization_checked) { true => 'Verified', false => 'Not verified', default => 'Not recorded' };
                            }
                        @endphp
                        <dl class="grid gap-x-4 gap-y-3 rounded-lg border border-[var(--line)] p-3 text-sm sm:grid-cols-2">
                            @foreach ($legacyFields as $label => $value)
                                <div wire:key="legacy-claim-{{ $loop->index }}" class="min-w-0"><dt class="text-xs text-[var(--muted)]">{{ $label }}</dt><dd class="mt-1 wrap-anywhere font-semibold text-(--navy) dark:text-slate-100">{{ $value }}</dd></div>
                            @endforeach
                        </dl>
                    @else
                        <section class="border-t border-[var(--line)] pt-3">
                            <h3 class="text-sm font-semibold">Claim Information</h3>
                            <p class="mt-2 text-sm text-[var(--muted)]">No claim has been recorded for this payout.</p>
                        </section>
                    @endif
                </div>
            </section>
        </div>
    @endif
    @if ($message && ($succeeded || ! $record))
        <div wire:key="payout-claim-notification" class="fixed top-5 right-5 z-[60] w-80 max-w-[calc(100vw-2.5rem)] rounded-lg border border-[var(--line)] bg-[var(--white)] p-4 shadow-lg" role="{{ $succeeded ? 'status' : 'alert' }}" x-data="{ visible: true }" x-init="setTimeout(() => visible = false, 3000)" x-show="visible" x-transition.opacity>
            <p class="text-sm">{{ $message }}</p>
        </div>
    @endif
</div>
