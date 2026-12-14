<?php

namespace App\Services\Benefits;

use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AutomaticProgramAssignments
{
    public function __construct(private BenefitEligibility $eligibility, private ExpandedCentenarianEligibility $centenarians) {}

    public function sync(?int $seniorId = null, ?int $programId = null, bool $missingOnly = false): int
    {
        $programs = Program::query()->whereIn('status', ['ACTIVE', 'UPCOMING'])
            ->when($programId !== null, fn ($query) => $query->whereKey($programId))
            ->where(fn ($query) => $query->whereNotNull('benefit_code')
                ->orWhere('benefit_rules->enrolled_only', false))
            ->get()->filter(fn (Program $program) => $program->benefit_code !== Program::EXPANDED_CENTENARIANS && ! $this->eligibility->rulesFor($program)['enrolled_only']);
        $rulesByProgram = $programs->mapWithKeys(fn (Program $program) => [$program->id => $this->eligibility->rulesFor($program)]);
        $renewableIds = $missingOnly ? [] : $rulesByProgram->reject(fn ($rules) => $rules['cadence'] === 'MILESTONE')->keys()->all();
        $on = today();
        $count = $programId === null || $this->centenarians->program()?->id === $programId
            ? $this->centenarians->sync($seniorId, backfillAge100: $missingOnly)['assignments'] : 0;
        if ($programs->isEmpty()) {
            return $count;
        }
        SeniorCitizen::query()->where('status', 'VERIFIED')->whereNotNull('id_generated_at')
            ->when($seniorId !== null, fn ($query) => $query->whereKey($seniorId))
            ->when($missingOnly && $programId !== null, fn ($query) => $query
                ->whereDoesntHave('beneficiaries', fn ($assignments) => $assignments->where('program_id', $programId)))
            ->select('id')->chunkById(200, function ($batch) use ($programs, $rulesByProgram, $renewableIds, $on, $missingOnly, &$count): void {
                $count += DB::transaction(function () use ($batch, $programs, $rulesByProgram, $renewableIds, $on, $missingOnly): int {
                    $seniors = SeniorCitizen::query()->whereKey($batch->modelKeys())->orderBy('id')->lockForUpdate()
                        ->with(['barangay', 'beneficiaries.program'])->get();
                    $changed = 0;
                    foreach ($seniors as $senior) {
                        $active = $senior->beneficiaries->where('status', 'ACTIVE');
                        $qualified = $programs->filter(fn (Program $program) => ! (
                            $program->benefit_code === Program::LOCAL_PENSION
                            && $active->contains('program.benefit_code', Program::NATIONAL_PENSION)
                        ) && $this->qualifies($senior, $rulesByProgram[$program->id], $on));
                        foreach ($qualified as $program) {
                            $assignment = $senior->beneficiaries->firstWhere('program_id', $program->id)
                                ?? $senior->beneficiaries()->make(['program_id' => $program->id, 'enrolled_on' => $on]);
                            if (! $assignment->exists || (! $missingOnly && $assignment->status !== 'ACTIVE')) {
                                $assignment->fill(['status' => 'ACTIVE', 'assigned_at' => now(), 'assigned_by' => null])->save();
                                BenefitAudit::record('beneficiary.enrolled', $assignment, ['program_id' => $program->id, 'automatic' => true]);
                                $changed++;
                            }
                        }
                        foreach ($active->whereIn('program_id', $renewableIds)->whereNotIn('program_id', $qualified->modelKeys()) as $assignment) {
                            $assignment->update(['status' => 'INACTIVE']);
                            BenefitAudit::record('beneficiary.deactivated', $assignment, ['reason' => 'automatic_eligibility_changed']);
                        }
                    }

                    return $changed;
                }, 3);
            });

        return $count;
    }

    private function qualifies(SeniorCitizen $senior, array $rules, Carbon $on): bool
    {
        if ($rules['cadence'] === 'MILESTONE') {
            return collect(array_keys($rules['milestones'] ?? []))
                ->contains(fn ($age) => $this->eligibility->reason($senior, $rules, $on, (int) $age) === null);
        }

        return $this->eligibility->reason($senior, $rules, $on) === null;
    }
}
