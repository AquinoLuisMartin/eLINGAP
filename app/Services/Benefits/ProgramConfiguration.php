<?php

namespace App\Services\Benefits;

use App\Models\Beneficiary;
use App\Models\BenefitSchedule;
use App\Models\BenefitScheduleRecipient;
use App\Models\Program;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProgramConfiguration
{
    public function __construct(private BenefitEligibility $eligibility, private AutomaticProgramAssignments $assignments) {}

    public function save(Program $record, array $attributes, array $rules): void
    {
        Gate::authorize('manage', BenefitSchedule::class);

        DB::transaction(function () use ($record, $attributes, $rules): void {
            DB::select('SELECT pg_advisory_xact_lock(194701, 2)');
            $program = Program::query()->lockForUpdate()->findOrFail($record->id);
            $name = mb_strtolower($attributes['name']);
            if ($name !== mb_strtolower(trim($program->name)) && (Program::isRetiredDecemberName($name)
                || Program::query()->whereKeyNot($program->id)->whereRaw('lower(trim(name)) = ?', [$name])->exists())) {
                throw ValidationException::withMessages(['form.name' => 'A program with this name already exists or has been retired.']);
            }
            $previousAmount = $this->eligibility->defaultAmount($program);
            $before = $program->only(array_keys($attributes));
            $oldRules = $this->eligibility->rulesFor($program);
            $before['benefit_rules'] = $oldRules;
            $program->fill($attributes);
            if (array_filter($oldRules) != array_filter($rules)) {
                $program->benefit_rules = $rules;
            }
            if (! $program->isDirty()) {
                return;
            }
            $newRules = $this->eligibility->rulesFor($program);
            $eligibilityChanged = $program->isDirty('status') || $this->eligibilityRules($oldRules) != $this->eligibilityRules($newRules);
            $draftsChanged = $program->isDirty(['benefit_rules', 'status', 'default_amount']);
            $program->save();
            if ($draftsChanged) {
                $this->invalidateDrafts($program, $previousAmount);
            }
            if ($eligibilityChanged) {
                $this->revalidateAssignments($program);
            }
            BenefitAudit::record('benefit.program_configured', $program, [
                'before' => $before,
                'after' => [...$program->only(array_keys($attributes)), 'benefit_rules' => $this->eligibility->rulesFor($program)],
            ]);
        }, 3);
    }

    private function eligibilityRules(array $rules): array
    {
        return [...Arr::except(array_filter($rules), ['groceries', 'milestones']), 'milestones' => array_keys($rules['milestones'] ?? [])];
    }

    private function invalidateDrafts(Program $program, ?string $previousAmount): void
    {
        $rules = $this->eligibility->rulesFor($program);
        BenefitSchedule::query()->where('program_id', $program->id)->where('status', 'DRAFT')->lockForUpdate()->eachById(function (BenefitSchedule $schedule) use ($rules, $program, $previousAmount): void {
            if ($schedule->rule_snapshot['merged_december_schedule'] ?? false) {
                return;
            }
            $entries = $schedule->entitlements()->where('status', 'PENDING')->whereDoesntHave('payments')
                ->whereNotIn('id', BenefitScheduleRecipient::query()->select('benefit_entitlement_id'));
            $amount = $schedule->amount === $previousAmount ? $this->eligibility->defaultAmount($program) : $schedule->amount;
            if ($amount !== $schedule->amount) {
                (clone $entries)->whereNull('milestone_age')->where('amount', $schedule->amount)->update(['amount' => null]);
            }
            $entries->update(['benefit_schedule_id' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null]);
            $schedule->forceFill([
                'rule_snapshot' => [...$rules, 'government_level' => $program->government_level, 'program_name' => $program->name],
                'amount' => $amount,
                'preparation_token' => null,
                'preparation_failed_at' => now(),
            ])->save();
        });
    }

    private function revalidateAssignments(Program $program): void
    {
        $rules = $this->eligibility->rulesFor($program);
        $available = in_array($program->status, ['ACTIVE', 'UPCOMING'], true);
        $on = today();
        Beneficiary::query()->where('program_id', $program->id)->where('status', 'ACTIVE')
            ->with(['seniorCitizen.barangay', 'seniorCitizen.documents' => fn ($query) => $query->where('document_type', $rules['document_type'] ?? '')])
            ->eachById(function (Beneficiary $assignment) use ($rules, $available, $on): void {
                $senior = $assignment->seniorCitizen;
                $qualified = $available && $this->eligibility->reason($senior, $rules, $on) === null;
                if ($qualified && $rules['cadence'] === 'MILESTONE') {
                    $qualified = collect(array_keys($rules['milestones'] ?? []))->contains(fn ($age) => $senior->birth_date->copy()->addYearsNoOverflow((int) $age)->lte($on));
                }
                if (! $qualified) {
                    $assignment->update(['status' => 'INACTIVE']);
                    BenefitAudit::record('beneficiary.deactivated', $assignment, ['reason' => 'program_configuration_changed']);
                }
            });
        if ($available && ! $rules['enrolled_only']) {
            $this->assignments->sync(programId: $program->id);
        }
    }
}
