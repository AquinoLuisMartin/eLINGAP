<div>
    @if ($record)
        @php
            $showClaimForm = $isBenefit && $canClaim && $claimFormOpen;
        @endphp
        <div wire:key="payout-details-{{ $source }}-{{ $payoutId }}" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="payout-details-title" x-data="{}" x-trap.inert.noscroll="true" @keydown.escape.window="$refs.closePayout.click()">
            <section class="flex max-h-[calc(100dvh-1.5rem)] w-full max-w-3xl flex-col overflow-hidden rounded-xl border border-[var(--line)] bg-[var(--white)] shadow-lg sm:max-h-[calc(100dvh-3rem)]">
                <header class="flex shrink-0 items-center justify-between gap-3 border-b border-[var(--line)] px-4 py-3 sm:px-6">
                    <h2 id="payout-details-title" class="text-lg font-semibold">{{ $showClaimForm ? 'Confirm Benefit Claim' : 'Payout Details' }}</h2>
                    <button type="button" x-ref="closePayout" wire:click="close" class="secondary-button" wire:loading.attr="disabled" @if ($claimFormOpen && $ownsHold) data-confirm="Close and release this claim for another staff member? Continue only if the benefit has not been handed over." @endif>Close</button>
                </header>
                @if ($message)
                    <div class="fixed top-5 right-5 z-[60] w-80 max-w-[calc(100vw-2.5rem)] rounded-lg border border-[var(--line)] bg-[var(--white)] p-4 shadow-lg" role="{{ $succeeded ? 'status' : 'alert' }}">
                        <p class="text-sm font-semibold">{{ $succeeded ? 'Claim saved' : 'Claim not saved' }}</p>
                        <p class="mt-1 text-sm">{{ $message }}</p>
                        <button type="button" wire:click="dismissMessage" class="text-button mt-3">Dismiss</button>
                    </div>
                @endif
                <div class="min-h-0 space-y-5 overflow-y-auto overscroll-contain px-4 py-4 sm:px-6">
                    <section class="overflow-hidden rounded-lg border border-[var(--line)]" aria-labelledby="payout-beneficiary-title">
                        <h3 id="payout-beneficiary-title" @class(['sr-only' => $showClaimForm, 'border-b border-[var(--line)] px-4 py-3 text-sm font-semibold' => ! $showClaimForm])>Beneficiary &amp; Payout Information</h3>
                        <dl class="grid gap-3 bg-[var(--paper)] px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                            <div class="min-w-0">
                                <dt class="text-xs text-[var(--muted)]">Beneficiary</dt>
                                <dd class="wrap-anywhere font-semibold">{{ $record->seniorCitizen->surname_first_name }}</dd>
                            </div>
                            <div class="sm:text-right">
                                <dt class="text-xs text-[var(--muted)]">Payout amount</dt>
                                <dd class="text-lg font-semibold tabular-nums">{{ $record->amount !== null ? \App\Support\PhilippineCurrency::format($record->amount) : 'Not yet assigned' }}</dd>
                            </div>
                        </dl>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 px-4 py-3 text-sm sm:grid-cols-3">
                            @foreach ([
                                'OSCA ID' => $record->seniorCitizen->osca_id_number ?: 'Not issued',
                                'Barangay' => $record->seniorCitizen->barangay->name,
                                'Program' => $isBenefit ? $record->program->name : $record->schedule->program->name,
                                'Payout period' => $isBenefit ? $record->period_key : $record->schedule->scheduled_on->format('M j, Y'),
                                'Payout status' => $isBenefit ? ($batch?->workflowLabel() ?? 'Not scheduled') : $batch->status,
                                'Claim status' => match ($record->status->value) { 'CLAIMED', 'RELEASED' => 'Claimed', 'UNPAID' => 'Pending', default => ucfirst(strtolower($record->status->value)) },
                            ] as $label => $value)
                                <div wire:key="payout-detail-{{ $loop->index }}" class="min-w-0">
                                    <dt class="text-xs text-[var(--muted)]">{{ $label }}</dt>
                                    <dd class="wrap-anywhere font-medium">{{ $value }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @if ($showClaimForm)
                            <details class="border-t border-[var(--line)] px-4 py-2 text-xs">
                                <summary class="cursor-pointer text-[var(--muted)]">Payout reference</summary>
                                <p class="mt-1 wrap-anywhere font-mono">{{ $batch?->reference_number ?? 'Not scheduled' }}</p>
                            </details>
                        @else
                            <dl class="border-t border-[var(--line)] px-4 py-2 text-xs">
                                <dt class="text-[var(--muted)]">Payout reference</dt>
                                <dd class="mt-1 wrap-anywhere font-mono">{{ $batch?->reference_number ?? 'Not scheduled' }}</dd>
                            </dl>
                        @endif
                    </section>
                    @if ($isBenefit && $canClaim)
                        @if ($showClaimForm)
                            <form id="payout-claim-form-{{ $payoutId }}" wire:submit="confirmClaim" class="grid gap-3">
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
                                        <label class="field-label">Representative's full name<input wire:model.live.blur="form.claimant_name" data-uppercase maxlength="350" required></label>
                                        <label class="field-label">Relationship to senior citizen<input wire:model.live.blur="form.claimant_relationship" data-uppercase maxlength="100" required></label>
                                        <div class="field-label">
                                            <label data-select-label>Presented valid ID type</label>
                                            <x-select label="Presented valid ID type" wire:model.live="form.presented_id_type" searchable inline required>
                                                <option value="" hidden>Select an ID type</option>
                                                @foreach ($idTypes as $idType)
                                                    <option wire:key="claim-id-type-{{ $idType->id }}" value="{{ $idType->name }}">{{ $idType->name }}</option>
                                                @endforeach
                                            </x-select>
                                        </div>
                                        <label class="field-label">Remarks (optional)<input wire:model="form.remarks" maxlength="1000"></label>
                                    </div>
                                @endif
                                @if ($form['claimant_type'] || $record->schedule->requirements || ($record->rule_snapshot['groceries'] ?? false))
                                    <fieldset class="grid min-w-0 gap-2">
                                        <legend class="mb-2 text-sm font-semibold">Confirmations</legend>
                                        @if ($form['claimant_type'] === 'REPRESENTATIVE')
                                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-[var(--line)] p-3 text-sm">
                                                <input type="checkbox" class="mt-1 size-4 shrink-0" wire:model.live="form.authorization_checked" required>
                                                <span>
                                                    <strong data-field-label class="block font-semibold">Confirm Documentary Verification</strong>
                                                    <span class="block text-[var(--muted)]">I verified the representative's identity, authorization letter, and applicable supporting documents in person.</span>
                                                </span>
                                            </label>
                                        @endif
                                        @if ($record->schedule->requirements)
                                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-[var(--line)] p-3 text-sm">
                                                <input type="checkbox" class="mt-1 size-4 shrink-0" wire:model.live="form.requirements_checked" required>
                                                <span>
                                                    <strong data-field-label class="block font-semibold">I checked the announced requirements.</strong>
                                                    <span class="block wrap-anywhere text-[var(--muted)]">{{ $record->schedule->requirements }}</span>
                                                </span>
                                            </label>
                                        @endif
                                        @if ($record->rule_snapshot['groceries'] ?? false)
                                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-[var(--line)] p-3 text-sm">
                                                <input type="checkbox" class="mt-1 size-4 shrink-0" wire:model.live="form.groceries_received" required>
                                                <span data-field-label class="font-semibold">The claimant received the groceries.</span>
                                            </label>
                                        @endif
                                        @if ($form['claimant_type'])
                                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-[var(--line)] p-3 text-sm">
                                                <input type="checkbox" class="mt-1 size-4 shrink-0" wire:model.live="form.receipt_confirmed" required>
                                                <span>
                                                    <strong data-field-label class="block font-semibold">Confirm Benefit Receipt</strong>
                                                    <span class="block text-[var(--muted)]">{{ $form['claimant_type'] === 'SELF' ? "I verified the senior citizen's identity and confirmed they received the assistance." : 'I confirm the representative received the assistance on behalf of the senior citizen.' }}</span>
                                                </span>
                                            </label>
                                        @endif
                                    </fieldset>
                                @endif
                                <x-benefit-errors />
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
                    @elseif (! $showClaimForm)
                        <section class="border-t border-[var(--line)] pt-3">
                            <h3 class="text-sm font-semibold">Claim Information</h3>
                            <p class="mt-2 text-sm text-[var(--muted)]">No claim has been recorded for this payout.</p>
                        </section>
                    @endif
                </div>
                @if ($showClaimForm)
                    @php
                        $representativeReady = $form['claimant_type'] === 'REPRESENTATIVE' && $form['authorization_checked']
                            && filled($form['claimant_name']) && filled($form['claimant_relationship']) && filled($form['presented_id_type']);
                        $ready = $form['receipt_confirmed'] && ($form['claimant_type'] === 'SELF' || $representativeReady)
                            && (! $record->schedule->requirements || $form['requirements_checked'])
                            && (! ($record->rule_snapshot['groceries'] ?? false) || $form['groceries_received'])
                            && ($ownsHold || (! $record->release_held_by && ! $record->schedule->isWithinPayoutWindow(now())));
                    @endphp
                    <footer class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-t border-[var(--line)] bg-[var(--paper)] px-4 py-3 sm:px-6">
                        <div class="text-xs">
                            <p class="font-semibold">Confirmed claims are final.</p>
                            <p class="text-[var(--muted)]">The claim time is recorded automatically.</p>
                        </div>
                        <div class="ml-auto flex flex-wrap justify-end gap-2">
                            <button type="button" class="secondary-button" wire:click="cancelClaim" wire:loading.attr="disabled" @if ($ownsHold) data-confirm="Cancel and release this claim for another staff member? Continue only if the benefit has not been handed over." @endif>Cancel</button>
                            @if (in_array($record->status->value, ['PENDING', 'UNPAID'], true))
                                <button type="button" class="secondary-button" wire:click="markUnclaimed" wire:loading.attr="disabled"
                                    data-confirm-title="Mark this payout as unclaimed?" data-confirm="Continue only if the benefit has not been handed over. A claim can still be recorded later while the payout is ongoing." data-confirm-label="Mark as Unclaimed"
                                    @disabled($record->release_held_by && ! $ownsHold)>Mark as Unclaimed</button>
                            @endif
                            <button type="submit" form="payout-claim-form-{{ $payoutId }}" class="primary-button" wire:loading.attr="disabled" @disabled(! $ready)>Confirm Claim</button>
                        </div>
                    </footer>
                @endif
            </section>
        </div>
    @endif
    @if ($message && ($succeeded || ! $record))
        <div wire:key="payout-claim-notification" class="fixed top-5 right-5 z-[60] w-80 max-w-[calc(100vw-2.5rem)] rounded-lg border border-[var(--line)] bg-[var(--white)] p-4 shadow-lg" role="{{ $succeeded ? 'status' : 'alert' }}" x-data="{ visible: true }" x-init="setTimeout(() => visible = false, 3000)" x-show="visible" x-transition.opacity>
            <p class="text-sm">{{ $message }}</p>
        </div>
    @endif
</div>
