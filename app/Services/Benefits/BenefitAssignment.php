<?php

namespace App\Services\Benefits;

use App\Models\Beneficiary;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Services\SeniorCitizens\IdentityDocuments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class BenefitAssignment
{
    public function __construct(private BenefitEligibility $eligibility, private IdentityDocuments $documents) {}

    public const PENSION_CONFLICT = 'A senior citizen can receive only one social pension at a time.';

    public const SUPPORTING_DOCUMENT_RULES = ['required', 'file', 'extensions:pdf,png,jpg,jpeg,webp', 'mimetypes:application/pdf,image/png,image/jpeg,image/webp', 'max:10240'];

    public static function unavailablePensionPrograms(SeniorCitizen $senior): array
    {
        return array_keys(array_filter([
            Program::NATIONAL_PENSION => $senior->has_local_pension,
            Program::LOCAL_PENSION => $senior->has_national_pension,
        ]));
    }

    public function ensurePensionAvailable(SeniorCitizen $senior, Program $program): void
    {
        if (in_array($program->benefit_code, self::unavailablePensionPrograms($senior), true)) {
            throw ValidationException::withMessages(['programId' => self::PENSION_CONFLICT]);
        }
        if ($program->benefit_code === Program::LOCAL_PENSION && $senior->activeAssignments()->whereRelation('program', 'benefit_code', Program::NATIONAL_PENSION)->exists()) {
            throw ValidationException::withMessages(['programId' => self::PENSION_CONFLICT]);
        }
    }

    public function assign(SeniorCitizen $senior, Program $program, array $data = []): Beneficiary
    {
        Gate::authorize('manage', BenefitSchedule::class);

        $stored = null;
        try {
            return DB::transaction(function () use ($senior, $program, $data, &$stored) {
                $program = Program::query()->lockForUpdate()->findOrFail($program->id);
                $senior = SeniorCitizen::query()->lockForUpdate()->findOrFail($senior->id);
                abort_unless($senior->status->value === 'VERIFIED' && $senior->verified_at && $senior->id_generated_at && $senior->osca_id_number && ! $senior->died_on && ! $senior->death_declared_at, 422, 'Register, verify and generate the OSCA ID before assigning benefits.');
                $rules = $this->eligibility->rulesFor($program);
                abort_unless($program->status === 'ACTIVE' || ($program->status === 'UPCOMING' && $rules['enrolled_only']), 422, 'The program is unavailable for assignment.');
                $this->ensurePensionAvailable($senior, $program);
                $assignment = $senior->beneficiaries()->firstOrNew(['program_id' => $program->id]);
                $alreadyAssigned = $assignment->exists && $assignment->status === 'ACTIVE';
                if ($alreadyAssigned && ! isset($data['document'])) {
                    return $assignment;
                }
                if (isset($rules['document_type']) && isset($data['document'])) {
                    Validator::make($data, ['document' => self::SUPPORTING_DOCUMENT_RULES])->validate();
                    $stored = $this->documents->store($data['document']);
                    $senior->documents()->create([...$stored, 'document_type' => $rules['document_type'], 'uploaded_by' => auth()->id()]);
                }
                if ($program->benefit_code === Program::TSS && ! $senior->tss_verified_at) {
                    Validator::make($data, ['hospitalized' => ['accepted']])->validate();
                    $senior->forceFill(['tss_request' => 'Hospitalization or previous confinement confirmed.', 'tss_verified_at' => now(), 'tss_verified_by' => auth()->id()])->save();
                }
                if ($program->benefit_code === Program::EXPANDED_CENTENARIANS) {
                    if (! app(ExpandedCentenarianEligibility::class)->candidates($program, today())->whereKey($senior->id)->exists()) {
                        throw ValidationException::withMessages(['programId' => 'The senior is not eligible for an Expanded Centenarian Program milestone.']);
                    }
                } elseif ($reason = $this->eligibility->reason($senior, $rules, today())) {
                    throw ValidationException::withMessages(['programId' => $reason]);
                } elseif ($rules['cadence'] === 'MILESTONE' && ! collect(array_keys($rules['milestones'] ?? []))
                    ->contains(fn ($age) => $this->eligibility->reason($senior, $rules, today(), (int) $age) === null)) {
                    throw ValidationException::withMessages(['programId' => 'The senior does not qualify for a configured milestone.']);
                }
                if ($program->benefit_code === Program::NATIONAL_PENSION) {
                    $senior->activeAssignments()->whereRelation('program', 'benefit_code', Program::LOCAL_PENSION)->get()->each(function (Beneficiary $local): void {
                        $local->update(['status' => 'INACTIVE']);
                        BenefitAudit::record('beneficiary.deactivated', $local, ['reason' => 'national_pension_assigned']);
                    });
                }
                if ($alreadyAssigned) {
                    BenefitAudit::record('beneficiary.supporting_document_added', $assignment, ['program_id' => $program->id]);

                    return $assignment;
                }
                $assignment->fill([
                    'enrolled_on' => $data['enrolled_on'] ?? today()->toDateString(),
                    'application_id' => $data['application_id'] ?? null,
                    'status' => 'ACTIVE', 'assigned_by' => auth()->id(), 'assigned_at' => now(),
                ])->save();
                $senior->histories()->create(['changed_by' => auth()->id(), 'action' => 'benefit_assigned', 'changes' => ['program_id' => $program->id]]);
                BenefitAudit::record('beneficiary.enrolled', $assignment, ['program_id' => $program->id, 'senior_citizen_id' => $senior->id]);

                return $assignment;
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                $this->documents->delete($stored['storage_disk'], $stored['path']);
            }
            throw $exception;
        }
    }
}
