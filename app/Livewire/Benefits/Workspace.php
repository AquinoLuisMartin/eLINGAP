<?php

namespace App\Livewire\Benefits;

use App\Models\Barangay;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Services\Benefits\BenefitAudit;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\BenefitScheduling;
use App\Services\OfficeSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class Workspace extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $selectedSchedule = null;

    #[Locked]
    public bool $payoutMode = false;

    public array $form = ['program_id' => '', 'period_key' => '', 'eligibility_on' => '', 'scheduled_at' => '', 'ends_at' => '', 'location' => '', 'batch_name' => '', 'remarks' => '', 'barangay_ids' => [], 'requirements' => '', 'amount' => ''];

    public array $newProgram = ['name' => '', 'agency' => '', 'government_level' => 'LGU', 'cadence' => 'ANNUAL'];

    public bool $historicalClaimsChecked = false;

    public function boot(): void
    {
        Gate::authorize('viewAny', BenefitSchedule::class);
    }

    public function mount(OfficeSettings $settings, ?string $initialProgramId = null, bool $payoutMode = false, ?int $initialScheduleId = null): void
    {
        $this->newProgram['agency'] = $settings->values()['office_name'] ?? '';
        $this->form['eligibility_on'] = today()->toDateString();
        $this->form['scheduled_at'] = now()->format('Y-m-d\TH:i');
        $this->form['period_key'] = (string) now()->year;
        $this->payoutMode = $payoutMode;
        if ($initialProgramId !== null && $initialScheduleId === null) {
            $this->form['program_id'] = $initialProgramId;
            $this->updatedFormProgramId();
            if (is_string(old('scheduled_on')) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', old('scheduled_on'))) {
                $this->form['scheduled_at'] = old('scheduled_on').'T08:00';
            }
            $this->form['amount'] = old('amount', $this->form['amount']);
        }
        if ($initialScheduleId !== null) {
            abort_unless(BenefitSchedule::query()->whereKey($initialScheduleId)->where('program_id', $initialProgramId)->exists(), 404);
            $this->form['program_id'] = $initialProgramId;
            $this->selectedSchedule = $initialScheduleId;
        }
    }

    public function updatedFormProgramId(): void
    {
        $this->historicalClaimsChecked = false;
        $this->resetValidation();
        if ($this->form['program_id'] === 'other') {
            $this->form['amount'] = '';
            $this->setPeriod($this->newProgram['cadence']);

            return;
        }
        $this->validateOnly('form.program_id', ['form.program_id' => ['nullable', 'integer', $this->availableProgramRule()]]);
        $program = filled($this->form['program_id']) ? Program::find($this->form['program_id']) : null;
        $eligibility = app(BenefitEligibility::class);
        $this->form['amount'] = $program ? ($eligibility->defaultAmount($program) ?? '') : '';
        $this->setPeriod($program ? $eligibility->rulesFor($program)['cadence'] : '');
    }

    public function updatedNewProgramCadence(): void
    {
        $this->validateOnly('newProgram.cadence', ['newProgram.cadence' => ['required', 'in:ANNUAL,QUARTERLY,SEMIANNUAL,ON_DEMAND']]);
        if ($this->form['program_id'] === 'other') {
            $this->setPeriod($this->newProgram['cadence']);
        }
    }

    private function availableProgramRule(): Exists
    {
        return Rule::exists('programs', 'id')->whereIn('status', ['ACTIVE', 'UPCOMING']);
    }

    private function setPeriod(string $cadence): void
    {
        $this->form['period_key'] = match ($cadence) {
            'QUARTERLY' => now()->year.'-Q'.now()->quarter,
            'SEMIANNUAL' => now()->year.'-H'.(now()->month <= 6 ? 1 : 2),
            'MILESTONE' => 'MILESTONES',
            'ON_DEMAND' => now()->year.'-REQUEST-1',
            default => (string) now()->year,
        };
    }

    public function createSchedule(BenefitScheduling $service): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        foreach (['location', 'batch_name'] as $field) {
            if (is_string($this->form[$field] ?? null)) {
                $this->form[$field] = mb_strtoupper($this->form[$field]);
            }
        }

        $data = $this->validate([
            'form.program_id' => $this->form['program_id'] === 'other' ? ['required', 'in:other'] : ['required', 'integer', $this->availableProgramRule()],
            'form.period_key' => ['required', 'string', 'max:40'],
            'form.eligibility_on' => ['required', 'date', 'before_or_equal:today'],
            'form.scheduled_at' => ['bail', 'required', 'date_format:Y-m-d\TH:i', 'after_or_equal:form.eligibility_on'],
            'form.ends_at' => ['bail', 'required', 'date_format:Y-m-d\TH:i', 'after:form.scheduled_at'],
            'form.location' => ['required', 'string', 'max:250'], 'form.batch_name' => ['required', 'string', 'max:100'],
            'form.remarks' => ['nullable', 'string', 'max:1500'],
            'form.barangay_ids' => ['array'], 'form.barangay_ids.*' => ['integer', 'distinct', Rule::exists('barangays', 'id')->where('is_active', true)],
            'form.requirements' => ['nullable', 'string', 'max:1500'],
            'form.amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
        ], [
            'form.scheduled_at.date_format' => 'Choose a valid payout date and start time.',
            'form.ends_at.date_format' => 'Choose a valid payout end time.',
            'form.ends_at.after' => 'Choose an end time after the start time on the same payout date.',
        ], ['form.scheduled_at' => 'payout start time', 'form.ends_at' => 'payout end time'])['form'];
        $data['amount'] = $data['amount'] === '' ? null : $data['amount'];
        $data['barangay_ids'] = array_map('intval', $data['barangay_ids']);
        $custom = [];
        if ($data['program_id'] === 'other') {
            foreach (['name', 'agency'] as $field) {
                if (is_string($this->newProgram[$field] ?? null)) {
                    $this->newProgram[$field] = trim($this->newProgram[$field]);
                }
            }
            $custom = $this->validate([
                'newProgram.name' => ['required', 'string', 'max:180'],
                'newProgram.agency' => ['required', 'string', 'max:180'],
                'newProgram.government_level' => ['required', 'in:LGU,PROVINCIAL,NATIONAL'],
                'newProgram.cadence' => ['required', 'in:ANNUAL,QUARTERLY,SEMIANNUAL,ON_DEMAND'],
            ])['newProgram'];
        }
        $schedule = DB::transaction(function () use ($service, $data, $custom) {
            if ($custom) {
                $this->validate(['historicalClaimsChecked' => ['accepted']]);
                DB::select('SELECT pg_advisory_xact_lock(194701, 2)');
                if (Program::query()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($custom['name'])])->exists()) {
                    throw ValidationException::withMessages(['newProgram.name' => 'This program already exists. Select it from the list or configure it in Benefit Programs.']);
                }
                $program = Program::create([
                    'name' => $custom['name'], 'agency' => $custom['agency'], 'government_level' => $custom['government_level'],
                    'benefit_code' => 'custom-'.Str::ulid(), 'benefit_rules' => ['cadence' => $custom['cadence']],
                    'default_amount' => $data['amount'], 'status' => 'ACTIVE', 'created_by' => auth()->id(),
                ]);
                BenefitAudit::record('benefit.program_configured', $program, ['rules' => $program->benefit_rules, 'historical_claims_checked' => true]);
            } else {
                $program = Program::query()->lockForUpdate()->findOrFail($data['program_id']);
                if ($program->status === 'UPCOMING') {
                    $this->validate(['historicalClaimsChecked' => ['accepted']]);
                    $program->update(['status' => 'ACTIVE']);
                    BenefitAudit::record('benefit.program_configured', $program, ['rules' => $program->benefit_rules, 'historical_claims_checked' => true]);
                }
            }

            $reserved = $this->reservedBarangays($program, $data['period_key']);
            if (array_intersect($data['barangay_ids'], array_keys($reserved))) {
                throw ValidationException::withMessages(['form.barangay_ids' => 'A selected barangay is already assigned to another batch for this program and period. Choose the remaining barangays.']);
            }
            if ($data['barangay_ids'] === []) {
                $data['barangay_ids'] = Barangay::query()->where('is_active', true)->whereNotIn('id', array_keys($reserved))->pluck('id')->all();
            }
            if ($data['barangay_ids'] === [] && $reserved !== []) {
                throw ValidationException::withMessages(['form.barangay_ids' => 'All barangays are already assigned to batches for this program and period.']);
            }

            return $service->create($program, $data);
        });
        $this->form['program_id'] = (string) $schedule->program_id;
        $this->reset('newProgram', 'historicalClaimsChecked');
        $this->newProgram['agency'] = app(OfficeSettings::class)->values()['office_name'] ?? '';
        $this->selectedSchedule = $schedule->id;
        $this->resetPage('schedulesPage');
    }

    public function openSchedule(int $id): void
    {
        BenefitSchedule::findOrFail($id);
        $this->selectedSchedule = $id;
    }

    private function reservedBarangays(Program $program, string $period): array
    {
        $isDecemberTier = in_array($program->benefit_code, Program::DECEMBER_PROGRAMS, true);
        $schedules = BenefitSchedule::query()->where('program_id', $program->id)->where('period_key', $period)
            ->where(fn ($query) => $query->whereIn('status', ['DRAFT', 'APPROVED'])
                ->when(! $isDecemberTier, fn ($query) => $query
                    ->orWhere(fn ($query) => $query->where('status', 'CLOSED')->whereNull('published_at'))))
            ->when($period === 'MILESTONES', fn ($query) => $query->whereYear('eligibility_on', (int) substr($this->form['eligibility_on'], 0, 4)))
            ->orderBy('id')->get(['barangay_ids', 'batch_name', 'reference_number']);
        $reserved = [];
        $allBarangayIds = null;
        foreach ($schedules as $schedule) {
            $ids = $schedule->barangay_ids ?: ($allBarangayIds ??= Barangay::query()->pluck('id')->all());
            foreach ($ids as $id) {
                $reserved[$id] = $schedule->batch_name ?: $schedule->reference_number;
            }
        }

        return $reserved;
    }

    public function render(BenefitEligibility $eligibility): View
    {
        $programs = Program::query()->whereIn('status', ['ACTIVE', 'UPCOMING'])->orderBy('name')->get(['id', 'name', 'status', 'benefit_code', 'benefit_rules']);
        $selected = $programs->firstWhere('id', $this->form['program_id']);

        return view('livewire.benefits.workspace', [
            'programs' => $programs,
            'selectedProgram' => $selected,
            'selectedCadence' => $selected ? $eligibility->rulesFor($selected)['cadence'] : null,
            'reservedBarangays' => $selected ? $this->reservedBarangays($selected, $this->form['period_key']) : [],
            'barangays' => Barangay::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'schedules' => $this->payoutMode ? null : BenefitSchedule::query()->with('program:id,name,government_level')->withCount('entitlements')->latest('id')->paginate(10, pageName: 'schedulesPage'),
        ]);
    }
}
