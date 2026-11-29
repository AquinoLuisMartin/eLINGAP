<?php

namespace App\Livewire\Benefits;

use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\ProgramConfiguration;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EditProgram extends Component
{
    #[Locked]
    public int $programId;

    public array $form = [];

    public function boot(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
    }

    public function mount(Program $program, BenefitEligibility $eligibility): void
    {
        $this->programId = $program->id;
        $rules = $eligibility->rulesFor($program);
        $this->form = [
            ...$program->only(['name', 'agency', 'government_level', 'status']),
            'government_level' => $program->government_level ?? 'LGU',
            'default_amount' => $eligibility->defaultAmount($program),
            'cadence' => $rules['cadence'],
            'assignment' => $rules['enrolled_only'] ? 'manual' : 'automatic',
            'benefit_type' => ($rules['groceries'] ?? false) ? 'cash_and_groceries' : 'cash',
            'document_required' => isset($rules['document_type']),
            'local_resident' => $rules['local_resident'] ?? false,
            'age_min' => $rules['age_min'] ?? null,
            'age_max' => $rules['age_max'] ?? null,
            'cutoff_date' => isset($rules['cutoff']) ? '2000-'.$rules['cutoff'] : null,
            'payout_month' => $rules['payout_month'] ?? null,
            'claim_window_months' => $rules['claim_window_months'] ?? null,
            'milestones' => collect($rules['milestones'] ?? [])->map(fn ($amount, $age) => ['age' => $age, 'amount' => $amount])->values()->all(),
        ];
    }

    public function addMilestone(): void
    {
        if (count($this->form['milestones']) < 61) {
            $this->form['milestones'][] = ['age' => null, 'amount' => null];
        }
    }

    public function removeMilestone(int $index): void
    {
        unset($this->form['milestones'][$index]);
        $this->resetValidation();
    }

    public function save(BenefitEligibility $eligibility, ProgramConfiguration $configuration): void
    {
        $program = Program::findOrFail($this->programId);
        $current = $eligibility->rulesFor($program);
        $fixed = $eligibility->fixedRules($program);
        $cadence = $fixed['cadence'] ?? ($this->form['cadence'] ?? null);
        $milestone = $cadence === 'MILESTONE';
        $annual = $cadence === 'ANNUAL';
        $recurring = $annual || in_array($cadence, ['QUARTERLY', 'SEMIANNUAL'], true);
        $manual = $fixed['enrolled_only'] ?? (($this->form['assignment'] ?? null) === 'manual');
        $amount = ['numeric', 'decimal:0,2', 'between:0.01,9999999999.99'];
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:180'],
            'form.agency' => ['required', 'string', 'max:180'],
            'form.government_level' => ['required', Rule::in(['LGU', 'PROVINCIAL', 'NATIONAL'])],
            'form.status' => ['required', Rule::in(['ACTIVE', 'UPCOMING', 'INACTIVE'])],
            'form.cadence' => ['required', Rule::in(array_keys(BenefitEligibility::FREQUENCIES))],
            'form.assignment' => ['required', Rule::in(['manual', 'automatic'])],
            'form.benefit_type' => ['required', Rule::in(['cash', 'cash_and_groceries'])],
            'form.default_amount' => [Rule::excludeIf($milestone || $eligibility->fixedAmount($program) !== null), 'nullable', ...$amount],
            'form.document_required' => [Rule::excludeIf(! $manual), 'boolean'],
            'form.local_resident' => ['required', 'boolean'],
            'form.age_min' => [Rule::excludeIf($milestone), 'nullable', 'integer', 'between:60,120'],
            'form.age_max' => [Rule::excludeIf($milestone), 'nullable', 'integer', 'between:60,120'],
            'form.cutoff_date' => [Rule::excludeIf(! $recurring), 'nullable', 'date_format:Y-m-d'],
            'form.payout_month' => [Rule::excludeIf(! $annual), 'nullable', 'integer', 'between:1,12'],
            'form.claim_window_months' => [
                Rule::excludeIf(! $milestone),
                Rule::requiredIf($program->benefit_code === Program::EXPANDED_CENTENARIANS),
                'nullable', 'integer', 'between:1,120',
            ],
            'form.milestones' => [Rule::excludeIf(! $milestone), 'required', 'array', 'min:1', 'max:61'],
            'form.milestones.*' => [Rule::excludeIf(! $milestone), 'array:age,amount'],
            'form.milestones.*.age' => [Rule::excludeIf(! $milestone), 'required', 'integer', 'between:60,120', 'distinct'],
            'form.milestones.*.amount' => [Rule::excludeIf(! $milestone), 'required', ...$amount],
        ])['form'];

        $ages = $milestone ? collect($data['milestones'])->pluck('age')->map(fn ($age) => (int) $age)->sort()->values()->all() : [];
        if ($milestone && isset($fixed['cadence']) && $ages !== collect(array_keys($current['milestones'] ?? []))->sort()->values()->all()) {
            throw ValidationException::withMessages(['form.milestones' => 'The existing milestone ages are required for this program.']);
        }
        $rules = array_replace([
            'cadence' => $cadence,
            'enrolled_only' => $manual,
            'groceries' => $data['benefit_type'] === 'cash_and_groceries',
            'local_resident' => (bool) $data['local_resident'],
        ], $fixed);
        foreach (['age_min', 'age_max', 'payout_month', 'claim_window_months'] as $field) {
            if (! isset($rules[$field]) && filled($data[$field] ?? null)) {
                $rules[$field] = (int) $data[$field];
            }
        }
        if (isset($rules['age_max'], $rules['age_min']) && $rules['age_max'] < $rules['age_min']) {
            throw ValidationException::withMessages(['form.age_max' => 'Maximum age must be at least the minimum age.']);
        }
        if (filled($data['cutoff_date'] ?? null)) {
            $rules['cutoff'] = substr($data['cutoff_date'], 5);
        }
        if ($milestone) {
            $rules['milestones'] = collect($data['milestones'])->mapWithKeys(fn ($row) => [
                (int) $row['age'] => number_format((float) $row['amount'], 2, '.', ''),
            ])->sortKeys()->all();
        }
        if ($manual && ($data['document_required'] ?? false) && ! isset($rules['document_type'])) {
            $rules['document_type'] = $current['document_type'] ?? 'BENEFIT_PROGRAM_'.$program->id;
        }
        foreach (['october_conditions', 'office_review'] as $requirement) {
            if ($current[$requirement] ?? false) {
                $rules[$requirement] = true;
            }
        }
        $configuration->save($program, [
            'name' => trim($data['name']), 'agency' => trim($data['agency']),
            'government_level' => $data['government_level'], 'status' => $data['status'],
            'default_amount' => $eligibility->fixedAmount($program) ?? ($milestone ? $program->default_amount : ($data['default_amount'] ?? null)),
        ], $rules);
        session()->flash('benefit_program_notice', 'Program configuration saved.');
        $this->redirectRoute('benefits.programs');
    }

    public function render(BenefitEligibility $eligibility)
    {
        $program = Program::findOrFail($this->programId);
        $fixed = $eligibility->fixedRules($program);

        return view('livewire.benefits.edit-program', [
            'program' => $program,
            'fixed' => $fixed,
            'currentRules' => $eligibility->rulesFor($program),
            'fixedAmount' => $eligibility->fixedAmount($program),
            'documentLabel' => $eligibility->documentLabel($fixed['document_type'] ?? null),
            'frequencies' => BenefitEligibility::FREQUENCIES,
            'months' => collect(range(1, 12))->mapWithKeys(fn ($month) => [$month => today()->startOfYear()->month($month)->monthName]),
        ]);
    }
}
