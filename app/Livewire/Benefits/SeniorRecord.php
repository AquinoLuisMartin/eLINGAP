<?php

namespace App\Livewire\Benefits;

use App\Enums\BenefitStatus;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Services\Benefits\BenefitAssignment;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\ExpandedCentenarianEligibility;
use App\Services\Benefits\SeniorEligibilityRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class SeniorRecord extends Component
{
    use WithFileUploads, WithPagination;

    public const CLASSIFICATION_LABELS = ['is_bedridden' => 'Bedridden', 'is_indigent' => 'Indigent'];

    #[Locked]
    public int $seniorId;

    public bool $documentsChecked = false;

    public array $classifications = ['is_bedridden' => false, 'is_indigent' => false];

    public string $notice = '';

    public string $programId = '';

    public $document = null;

    public bool $hospitalized = false;

    #[Locked]
    public ?array $assignmentReview = null;

    #[Locked]
    public ?array $classificationReview = null;

    public function reviewAssignment(BenefitAssignment $assignments, BenefitEligibility $eligibility): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $this->assignmentReview = null;
        $data = $this->validate(['programId' => ['required', 'integer', Rule::exists('programs', 'id')->whereIn('status', ['ACTIVE', 'UPCOMING'])]], ['programId.required' => 'Select a manual program before saving.']);
        $senior = SeniorCitizen::findOrFail($this->seniorId);
        abort_unless($senior->status->value === 'VERIFIED' && $senior->verified_at && $senior->id_generated_at && $senior->osca_id_number && ! $senior->died_on && ! $senior->death_declared_at, 422, 'Register, verify and generate the OSCA ID before assigning benefits.');
        $program = Program::findOrFail($data['programId']);
        $rules = $eligibility->rulesFor($program);
        if (! $rules['enrolled_only']) {
            throw ValidationException::withMessages(['programId' => 'Select a manual program.']);
        }
        $assignments->ensurePensionAvailable($senior, $program);
        if (isset($rules['document_type'])) {
            $this->validate(['document' => BenefitAssignment::SUPPORTING_DOCUMENT_RULES]);
        }
        if ($program->benefit_code === Program::TSS) {
            $this->validate(['hospitalized' => ['accepted']]);
        }
        if ($program->benefit_code === Program::OCTOBER && (! $senior->classification_verified_at || (! $senior->is_bedridden && ! $senior->is_indigent))) {
            throw ValidationException::withMessages(['programId' => 'Save a verified bedridden or indigent classification first.']);
        }
        $this->assignmentReview = [
            'program_id' => $program->id, 'program_name' => $program->name,
            'replaces_local_pension' => $program->benefit_code === Program::NATIONAL_PENSION
                && $senior->activeAssignments()->whereRelation('program', 'benefit_code', Program::LOCAL_PENSION)->exists(),
        ];
        $this->notice = '';
    }

    public function cancelAssignmentReview(): void
    {
        $this->assignmentReview = null;
    }

    public function updatedProgramId(): void
    {
        $this->assignmentReview = null;
        $this->reset('document', 'hospitalized');
        $this->resetValidation(['programId', 'document', 'hospitalized']);
    }

    public function updatedDocument(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $this->assignmentReview = null;
        $this->resetValidation('document');
        if ($this->document !== null) {
            $this->validate(['document' => BenefitAssignment::SUPPORTING_DOCUMENT_RULES]);
        }
    }

    public function confirmAssignment(BenefitAssignment $assignments, BenefitEligibility $eligibility): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        abort_unless($this->assignmentReview !== null && (string) $this->assignmentReview['program_id'] === $this->programId, 422, 'Confirm the selected program before saving.');
        $senior = SeniorCitizen::findOrFail($this->seniorId);
        $program = Program::findOrFail($this->assignmentReview['program_id']);
        $rules = $eligibility->rulesFor($program);
        if (! $rules['enrolled_only']) {
            throw ValidationException::withMessages(['programId' => 'Select a manual program.']);
        }
        if (isset($rules['document_type'])) {
            $this->validate(['document' => BenefitAssignment::SUPPORTING_DOCUMENT_RULES]);
        }
        $assignments->assign($senior, $program, ['document' => $this->document, 'hospitalized' => $this->hospitalized]);
        $this->reset('programId', 'assignmentReview', 'document', 'hospitalized');
        $this->notice = 'Program assignment saved successfully. Payout and claim history retained.';
    }

    public function mount(int $seniorId): void
    {
        $this->seniorId = $seniorId;
        $senior = SeniorCitizen::findOrFail($seniorId);
        $this->classifications = $senior->only(array_keys($this->classifications));
    }

    public function boot(): void
    {
        Gate::authorize('viewAny', BenefitSchedule::class);
    }

    public function verify(SeniorEligibilityRecord $service): void
    {
        $this->validate(['documentsChecked' => ['accepted']]);
        $service->verify(SeniorCitizen::findOrFail($this->seniorId), $this->documentsChecked);
        $this->notice = 'Central registration verified.';
    }

    public function issueId(SeniorEligibilityRecord $service): void
    {
        $service->issueId(SeniorCitizen::findOrFail($this->seniorId));
        $this->notice = 'OSCA ID generated. The issuance date is recorded for eligibility.';
    }

    public function reviewClassifications(): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        $validated = $this->validate([
            'classifications' => ['required', 'array:is_bedridden,is_indigent'],
            'classifications.is_bedridden' => ['required', 'boolean'], 'classifications.is_indigent' => ['required', 'boolean'],
        ]);
        $this->classificationReview = $validated['classifications'];
        $this->notice = '';
    }

    public function cancelClassificationReview(): void
    {
        $this->classificationReview = null;
    }

    public function updatedClassifications(): void
    {
        $this->classificationReview = null;
        $this->resetValidation(['classifications', 'classifications.is_bedridden', 'classifications.is_indigent']);
    }

    public function saveClassifications(SeniorEligibilityRecord $service): void
    {
        Gate::authorize('manage', BenefitSchedule::class);
        abort_unless($this->classificationReview !== null, 422, 'Review the selected classifications before saving.');
        $service->classify(SeniorCitizen::findOrFail($this->seniorId), $this->classificationReview);
        $this->classificationReview = null;
        $this->notice = 'Classifications saved successfully.';
    }

    public function render(ExpandedCentenarianEligibility $centenarians, BenefitEligibility $eligibility)
    {
        $senior = SeniorCitizen::with('activeAssignments.program')->findOrFail($this->seniorId);
        $programs = Program::query()->whereIn('status', ['ACTIVE', 'UPCOMING'])->orderBy('name')
            ->get(['id', 'name', 'benefit_code', 'benefit_rules'])->filter(fn (Program $program) => $eligibility->rulesFor($program)['enrolled_only']);
        $selected = $programs->firstWhere('id', $this->programId);
        $selectedRules = $selected ? $eligibility->rulesFor($selected) : [];

        return view('livewire.benefits.senior-record', [
            'senior' => $senior,
            'milestones' => $centenarians->milestonesFor($senior),
            'selectedProgramCode' => $selected?->benefit_code,
            'selectedDocumentLabel' => $eligibility->documentLabel($selectedRules['document_type'] ?? null),
            'classificationLabels' => self::CLASSIFICATION_LABELS,
            'unavailablePensions' => BenefitAssignment::unavailablePensionPrograms($senior),
            'activeProgramCodes' => $senior->activeAssignments->pluck('program.benefit_code'),
            'programs' => $programs,
            'entitlements' => BenefitEntitlement::query()->whereBelongsTo($senior)->where('status', BenefitStatus::Claimed)
                ->with(['program', 'payments' => fn ($query) => $query->whereNull('reversed_at')->latest('paid_at')->latest('id'), 'payments.recordedBy'])
                ->latest('id')->paginate(10, ['*'], 'seniorBenefitsPage'),
        ]);
    }
}
