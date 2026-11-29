<div class="space-y-5">
    <x-staff.page-header title="Benefit Programs" />
    @if (session('benefit_program_notice'))
        <x-feedback>{{ session('benefit_program_notice') }}</x-feedback>
    @endif

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @forelse ($programs as $program)
            @php
                $rules = $eligibility->rulesFor($program);
                $amount = $eligibility->defaultAmount($program);
                $min = $rules['age_min'] ?? 60;
                $max = $rules['age_max'] ?? null;
                $ages = $rules['cadence'] === 'MILESTONE'
                    ? 'Ages '.implode(', ', array_keys($rules['milestones'] ?? []))
                    : ($min === $max ? 'Age '.$min : ($max ? "Ages {$min}–{$max}" : "Ages {$min} and older"));
            @endphp
            <article wire:key="benefit-program-{{ $program->id }}" class="flex min-w-0 flex-col gap-4 rounded-xl border border-[var(--line)] bg-[var(--white)] p-5" aria-labelledby="program-title-{{ $program->id }}">
                <div class="space-y-2">
                    <x-badge :status="$program->status" />
                    <h2 id="program-title-{{ $program->id }}" class="text-base font-semibold">{{ $program->assignmentName() }}</h2>
                    <p class="text-sm text-[var(--muted)]">{{ $program->agency }}</p>
                </div>
                <dl class="grid gap-3 border-t border-[var(--line)] pt-4 text-sm">
                    <div class="grid grid-cols-[1fr_2fr] gap-3">
                        <dt class="text-[var(--muted)]">Eligibility</dt>
                        <dd>
                            {{ $ages }}
                            @if ($rules['local_resident'] ?? false)<div>Verified Santa Maria residents</div>@endif
                            @if ($rules['october_conditions'] ?? false)<div>Verified as bedridden or indigent</div>@endif
                            @if ($rules['office_review'] ?? false)<div>Hospitalization or prior confinement verified</div>@endif
                            @if ($label = $eligibility->documentLabel($rules['document_type'] ?? null))<div>{{ $label }} required</div>@endif
                            @if (isset($rules['claim_window_months']))<div>{{ $rules['claim_window_months'] }}-month claim window</div>@endif
                            @if (isset($rules['cutoff']))<div>Verified by {{ \Illuminate\Support\Carbon::parse('2000-'.$rules['cutoff'])->format('M j') }}</div>@endif
                        </dd>
                    </div>
                    <div class="grid grid-cols-[1fr_2fr] gap-3">
                        <dt class="text-[var(--muted)]">Assignment</dt><dd>{{ $rules['enrolled_only'] ? 'Manual' : 'Automatic' }}</dd>
                    </div>
                    <div class="grid grid-cols-[1fr_2fr] gap-3">
                        <dt class="text-[var(--muted)]">Frequency</dt><dd>{{ \App\Services\Benefits\BenefitEligibility::FREQUENCIES[$rules['cadence']] ?? 'Set by program' }}</dd>
                    </div>
                    <div class="grid grid-cols-[1fr_2fr] gap-3">
                        <dt class="text-[var(--muted)]">Payout month</dt>
                        <dd>{{ isset($rules['payout_month']) ? today()->startOfYear()->month((int) $rules['payout_month'])->monthName : 'Set by schedule' }}</dd>
                    </div>
                    <div class="grid grid-cols-[1fr_2fr] gap-3">
                        <dt class="text-[var(--muted)]">Benefit amount</dt>
                        <dd class="font-medium tabular-nums">
                            @if ($rules['cadence'] === 'MILESTONE')
                                @forelse (collect($rules['milestones'] ?? [])->groupBy(fn ($cash) => (string) (float) $cash, preserveKeys: true) as $cash => $milestones)
                                    <div>PHP {{ number_format((float) $cash, 2) }} at {{ $milestones->keys()->join(', ') }}</div>
                                @empty
                                    Set per schedule
                                @endforelse
                            @else
                                {{ $amount ? 'PHP '.number_format((float) $amount, 2) : 'Set per schedule' }}
                            @endif
                            @if ($rules['groceries'] ?? false)<div>Plus groceries</div>@endif
                        </dd>
                    </div>
                </dl>
                @can('manage', \App\Models\BenefitSchedule::class)
                    <div class="mt-auto border-t border-[var(--line)] pt-3 text-right">
                        <a class="text-button" href="{{ route('benefits.programs.edit', $program) }}" aria-label="Edit {{ $program->assignmentName() }}">Edit program</a>
                    </div>
                @endcan
            </article>
        @empty
            <p class="rounded-xl border border-[var(--line)] bg-[var(--white)] p-5 md:col-span-2 xl:col-span-3">No programs recorded.</p>
        @endforelse
    </div>
</div>
