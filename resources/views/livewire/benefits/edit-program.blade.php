<div class="space-y-5">
    @php
        $cadence = $fixed['cadence'] ?? ($form['cadence'] ?? null);
        $milestone = $cadence === 'MILESTONE';
        $manual = $fixed['enrolled_only'] ?? (($form['assignment'] ?? null) === 'manual');
    @endphp
    <x-staff.page-header title="Edit Program" :description="$program->assignmentName()">
        <a class="secondary-button" href="{{ route('benefits.programs') }}">Back to Benefit Programs</a>
    </x-staff.page-header>
    <x-benefit-errors />
    <form wire:submit="save" class="space-y-5">
        <fieldset class="min-w-0 rounded-xl border border-[var(--line)] bg-[var(--white)] p-5">
            <h2 class="mb-4 text-base font-semibold">Program details</h2>
            <div class="grid gap-4 md:grid-cols-2">
                @foreach (['name' => 'Program name', 'agency' => 'Agency'] as $key => $label)
                    <x-form-field name="form.{{ $key }}" :label="$label" required>
                        <input id="form-{{ $key }}" wire:model="form.{{ $key }}" maxlength="180" required>
                    </x-form-field>
                @endforeach
                @foreach ([
                    'government_level' => ['Government level', ['LGU' => 'Local government', 'PROVINCIAL' => 'Provincial government', 'NATIONAL' => 'National government']],
                    'status' => ['Status', ['ACTIVE' => 'Active', 'UPCOMING' => 'Upcoming', 'INACTIVE' => 'Inactive']],
                ] as $key => [$label, $options])
                    <x-form-field name="form.{{ $key }}" :label="$label" required>
                        <x-select id="form-{{ $key }}" wire:model="form.{{ $key }}" required>
                            @foreach ($options as $value => $text)<option value="{{ $value }}">{{ $text }}</option>@endforeach
                        </x-select>
                    </x-form-field>
                @endforeach
            </div>
        </fieldset>
        <fieldset class="min-w-0 rounded-xl border border-[var(--line)] bg-[var(--white)] p-5">
            <h2 class="mb-4 text-base font-semibold">Assignment and eligibility</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <x-form-field name="form.assignment" label="Assignment method" required>
                    <x-select id="form-assignment" wire:model.live="form.assignment" :disabled="isset($fixed['enrolled_only'])" required>
                        <option value="automatic">Automatic</option>
                        <option value="manual">Manual</option>
                    </x-select>
                </x-form-field>
                <div class="grid content-center gap-2">
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.local_resident" @disabled(isset($fixed['local_resident']))> Require verified Santa Maria residency</label>
                    @if ($currentRules['october_conditions'] ?? false)<p class="text-sm text-[var(--muted)]">Requires verified bedridden or indigent classification.</p>@endif
                    @if ($currentRules['office_review'] ?? false)<p class="text-sm text-[var(--muted)]">Requires verification of hospitalization or prior confinement.</p>@endif
                </div>
                @unless ($milestone)
                    @foreach (['age_min' => 'Minimum age', 'age_max' => 'Maximum age'] as $key => $label)
                        <x-form-field name="form.{{ $key }}" :label="$label">
                            <input id="form-{{ $key }}" type="number" wire:model="form.{{ $key }}" min="60" max="120" step="1" @readonly(isset($fixed[$key]))>
                        </x-form-field>
                    @endforeach
                @endunless
                @if ($manual)
                    <div wire:key="document-requirement" class="space-y-2">
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.document_required" @disabled($documentLabel)> Require a supporting document</label>
                        @if ($documentLabel)<p class="text-sm text-[var(--muted)]">{{ $documentLabel }}</p>@endif
                    </div>
                @endif
            </div>
        </fieldset>
        <fieldset class="min-w-0 rounded-xl border border-[var(--line)] bg-[var(--white)] p-5">
            <h2 class="mb-4 text-base font-semibold">Benefit and frequency</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <x-form-field name="form.benefit_type" label="Benefit type" required>
                    <x-select id="form-benefit_type" wire:model="form.benefit_type" :disabled="isset($fixed['groceries'])" required>
                        <option value="cash">Cash</option>
                        <option value="cash_and_groceries">Cash and groceries</option>
                    </x-select>
                </x-form-field>
                <x-form-field name="form.cadence" label="Frequency" required>
                    <x-select id="form-cadence" wire:model.live="form.cadence" :disabled="isset($fixed['cadence'])" required>
                        @foreach ($frequencies as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </x-select>
                </x-form-field>
                @unless ($milestone)
                    <x-form-field name="form.default_amount" label="Cash per recipient (PHP)" hint="Leave blank to set the amount per schedule.">
                        <input id="form-default_amount" type="number" wire:model="form.default_amount" min="0.01" max="9999999999.99" step="0.01" @readonly($fixedAmount !== null)>
                    </x-form-field>
                @endunless
                @if ($cadence === 'ANNUAL')
                    <x-form-field name="form.payout_month" label="Payout month">
                        <x-select id="form-payout_month" wire:model="form.payout_month" :disabled="isset($fixed['payout_month'])">
                            <option value="">Set by schedule</option>
                            @foreach ($months as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                        </x-select>
                    </x-form-field>
                @endif
                @if (in_array($cadence, ['ANNUAL', 'QUARTERLY', 'SEMIANNUAL'], true))
                    <x-form-field name="form.cutoff_date" label="Verification cutoff" hint="The month and day repeat each year.">
                        <input id="form-cutoff_date" type="date" wire:model="form.cutoff_date">
                    </x-form-field>
                @endif
                @if ($milestone)
                    <x-form-field name="form.claim_window_months" label="Claim window after birthday (months)" :required="$program->benefit_code === \App\Models\Program::EXPANDED_CENTENARIANS">
                        <input id="form-claim_window_months" type="number" wire:model="form.claim_window_months" min="1" max="120" step="1" @required($program->benefit_code === \App\Models\Program::EXPANDED_CENTENARIANS)>
                    </x-form-field>
                @endif
            </div>
            @if ($milestone)
                <div class="mt-4 space-y-3 border-t border-[var(--line)] pt-4">
                    <h3 class="text-sm font-semibold">Milestone amounts</h3>
                    @foreach ($form['milestones'] as $index => $row)
                        <div wire:key="milestone-{{ $index }}" class="flex flex-wrap items-start gap-3">
                            <x-form-field name="form.milestones.{{ $index }}.age" label="Age" class="w-24" required>
                                <input id="form-milestones-{{ $index }}-age" type="number" wire:model="form.milestones.{{ $index }}.age" min="60" max="120" step="1" required @readonly(isset($fixed['cadence']))>
                            </x-form-field>
                            <x-form-field name="form.milestones.{{ $index }}.amount" label="Cash amount (PHP)" class="w-48" required>
                                <input id="form-milestones-{{ $index }}-amount" type="number" wire:model="form.milestones.{{ $index }}.amount" min="0.01" max="9999999999.99" step="0.01" required>
                            </x-form-field>
                            @unless (isset($fixed['cadence']))
                                <x-button variant="text" class="mt-7" wire:click="removeMilestone({{ $index }})">Remove</x-button>
                            @endunless
                        </div>
                    @endforeach
                    @unless (isset($fixed['cadence']))
                        <x-button variant="secondary" wire:click="addMilestone">Add milestone</x-button>
                    @endunless
                </div>
            @endif
        </fieldset>
        <div class="flex flex-wrap justify-end gap-3">
            <a class="secondary-button" href="{{ route('benefits.programs') }}">Cancel</a>
            <x-button type="submit" wire:loading.attr="disabled">Save program</x-button>
        </div>
    </form>
</div>
