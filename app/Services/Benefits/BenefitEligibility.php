<?php

namespace App\Services\Benefits;

use App\Enums\SeniorCitizenStatus;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\Payout;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class BenefitEligibility
{
    public const FREQUENCIES = [
        'ANNUAL' => 'Annual', 'QUARTERLY' => 'Quarterly', 'SEMIANNUAL' => 'Every six months',
        'MILESTONE' => 'At age milestones', 'ON_DEMAND' => 'Upon request',
    ];

    public function rulesFor(Program $program, ?array $snapshot = null): array
    {
        $rules = isset($snapshot['cadence'])
            ? $snapshot
            : array_replace($program->benefit_rules ?? [], $snapshot ?? []);

        $defaults = ['cadence' => isset($rules['milestones']) ? 'MILESTONE' : 'ANNUAL', 'enrolled_only' => $program->benefit_code === null];
        if ($program->benefit_code === Program::EXPANDED_CENTENARIANS) {
            $defaults['claim_window_months'] = 12;
            $rules['milestones'] = array_intersect_key($rules['milestones'] ?? [], array_flip(Program::EXPANDED_CENTENARIAN_AGES));
        }

        return array_replace($defaults, $rules, $this->fixedRules($program));
    }

    public function fixedRules(Program $program): array
    {
        $rules = match ($program->benefit_code) {
            'december-assistance' => ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 60, 'age_max' => 89, 'enrolled_only' => false],
            'december-assistance-90' => ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 90, 'age_max' => 90, 'enrolled_only' => false],
            'december-assistance-100' => ['cadence' => 'ANNUAL', 'payout_month' => 12, 'age_min' => 100, 'age_max' => 100, 'enrolled_only' => false],
            Program::NATIONAL_PENSION => ['enrolled_only' => true, 'document_type' => 'NATIONAL_PENSION_SUPPORT'],
            Program::OCTOBER => ['cadence' => 'ANNUAL', 'enrolled_only' => true, 'payout_month' => 10, 'october_conditions' => true],
            Program::TSS => ['cadence' => 'ON_DEMAND', 'enrolled_only' => true, 'office_review' => true, 'document_type' => 'TSS_MEDICAL'],
            Program::LOCAL_PENSION => ['enrolled_only' => false, 'local_resident' => true, 'exclude_national_pension' => true],
            Program::EXPANDED_CENTENARIANS => ['cadence' => 'MILESTONE', 'enrolled_only' => false, 'exact_milestone_age' => true],
            Program::PROVINCIAL_CENTENARIAN => ['cadence' => 'MILESTONE', 'enrolled_only' => false, 'groceries' => true],
            default => [],
        };

        if (app()->isProduction() && ! in_array($program->benefit_code, ['december-assistance', 'december-assistance-100', Program::LOCAL_PENSION], true)) {
            $rules['enrolled_only'] = true;
        }

        return $rules;
    }

    public function recipientClearedForClaim(BenefitSchedule $schedule, BenefitEntitlement $entitlement): bool
    {
        return $schedule->published_at !== null || $entitlement->reviewed_at !== null;
    }

    public function defaultAmount(Program $program): ?string
    {
        return $this->fixedAmount($program) ?? $program->default_amount;
    }

    public function fixedAmount(Program $program): ?string
    {
        return match ($program->benefit_code) {
            'december-assistance' => '500.00',
            'december-assistance-90' => '5000.00',
            'december-assistance-100' => '10000.00',
            default => null,
        };
    }

    public function documentLabel(?string $type): ?string
    {
        return match ($type) {
            'NATIONAL_PENSION_SUPPORT' => 'National Social Pension supporting document',
            'TSS_MEDICAL' => 'Medical abstract or medical certificate',
            null => null,
            default => 'Program supporting document',
        };
    }

    public function preparationDate(BenefitSchedule $schedule, array $rules): Carbon
    {
        if (isset($rules['claim_window_months']) || in_array($schedule->program->benefit_code, Program::DECEMBER_PROGRAMS, true)) {
            return $schedule->scheduled_at->copy()->timezone(config('app.timezone'))->startOfDay();
        }

        return $schedule->eligibility_on;
    }

    public function reason(SeniorCitizen $senior, array $rules, Carbon $on, ?int $milestone = null): ?string
    {
        if ($senior->status !== SeniorCitizenStatus::Verified || ! $senior->verified_at || $senior->died_on || $senior->death_declared_at) {
            return 'The senior record is not verified.';
        }
        if (! $senior->osca_id_number || ! $senior->id_generated_at) {
            return 'OSCA ID issuance has not been recorded.';
        }
        if ($senior->birth_date->copy()->addYears(60)->gt($on)) {
            return 'The senior has not reached age 60.';
        }
        $nextDay = $on->copy()->timezone(config('app.timezone'))->addDay()->startOfDay();
        if ($senior->verified_at->gte($nextDay) || $senior->id_generated_at->gte($nextDay)) {
            return 'Verification and ID issuance must precede eligibility.';
        }
        if ((isset($rules['age_min']) && $senior->birth_date->copy()->addYearsNoOverflow((int) $rules['age_min'])->gt($on))
            || (isset($rules['age_max']) && $senior->birth_date->copy()->addYearsNoOverflow((int) $rules['age_max'] + 1)->lte($on))) {
            return 'The senior is outside the age range for this program.';
        }
        if (($rules['local_resident'] ?? false) && (! $senior->barangay?->is_active || ($senior->requirements_checks['residency'] ?? true) === false)) {
            return 'Verified local residency is required.';
        }
        if (($rules['exclude_national_pension'] ?? false) && $senior->has_national_pension) {
            return 'Seniors receiving national pension are ineligible for local pension.';
        }
        if ($cutoff = $rules['cutoff'] ?? null) {
            [$month, $day] = explode('-', $cutoff);
            $monthStart = $on->copy()->setDate($on->year, (int) $month, 1);
            $deadline = $monthStart->day(min((int) $day, $monthStart->daysInMonth))->endOfDay();
            if ($senior->verified_at->gt($deadline)) {
                return 'Verification missed the program cutoff.';
            }
        }
        if (($rules['exact_milestone_age'] ?? false) && ($milestone === null || ! isset($rules['milestones'][$milestone])
            || (int) $senior->birth_date->diffInYears($on) !== $milestone)) {
            return 'The senior must currently be at an eligible milestone age.';
        }
        if ($rules['exact_milestone_age'] ?? false) {
            $age = (int) $senior->birth_date->diffInYears($on);
            if (! isset($rules['milestones'][$age]) || ($milestone !== null && $milestone !== $age)) {
                return 'The senior is outside the eligible milestone age for this program.';
            }
        }
        if ($milestone !== null) {
            $birthday = $senior->birth_date->copy()->addYearsNoOverflow($milestone);
            if ($birthday->gt($on)) {
                return 'The milestone age has not been reached.';
            }
            if (isset($rules['claim_window_months']) && $on->gt($birthday->copy()->addMonthsNoOverflow((int) $rules['claim_window_months']))) {
                return 'The national milestone claim window requires staff review.';
            }
        }
        if ($rules['october_conditions'] ?? false) {
            if (! $senior->classification_verified_at || (! $senior->is_bedridden && ! $senior->is_indigent)) {
                return 'A verified bedridden or indigent classification is required.';
            }
        }
        if (isset($rules['document_type']) && ! ($senior->relationLoaded('documents')
            ? $senior->documents->contains('document_type', $rules['document_type'])
            : $senior->documents()->where('document_type', $rules['document_type'])->exists())) {
            return 'Upload the required supporting document for this program.';
        }
        if (($rules['office_review'] ?? false) && (! $senior->tss_verified_at || ! $senior->tss_request)) {
            return 'An office request and TSS record verification are required.';
        }

        return null;
    }

    public function payoutReason(SeniorCitizen $senior, Program $program, array $rules, Carbon $on, ?int $milestone = null): ?string
    {
        if (isset($rules['document_type']) && ($rules['enrolled_only'] ?? false)) {
            $enrolled = $senior->relationLoaded('activeAssignments')
                ? $senior->activeAssignments->contains('program_id', $program->id)
                : $senior->activeAssignments()->where('program_id', $program->id)->exists();
            if ($enrolled) {
                unset($rules['document_type']);
            }
        }

        return $this->reason($senior, $rules, $on, $milestone);
    }

    public function barangayIsIncluded(SeniorCitizen $senior, BenefitSchedule $schedule): bool
    {
        return ! $schedule->barangay_ids || in_array($senior->barangay_id, $schedule->barangay_ids);
    }

    public function decemberClaims(string $period): Builder
    {
        return $this->decemberEntitlements($period)->where('status', 'CLAIMED');
    }

    public function decemberEntitlements(string $period): Builder
    {
        return BenefitEntitlement::query()->where(fn ($query) => $query->where('period_key', $period)
            ->orWhere('rule_snapshot->merged_december_year', $period)
            ->orWhere(fn ($query) => $query->where('period_key', 'like', 'AGE-%')->whereNull('rule_snapshot->merged_december_year')
                ->whereYear('eligibility_on', (int) $period)))
            ->whereHas('program', fn ($query) => $query->whereIn('benefit_code', Program::DECEMBER_PROGRAMS));
    }

    public function decemberClaimYear(BenefitEntitlement $entry): string
    {
        return $entry->rule_snapshot['merged_december_year'] ?? (preg_match('/^\d{4}$/', $entry->period_key) ? $entry->period_key : $entry->eligibility_on->format('Y'));
    }

    public function otherDecemberBatch(string $year, int $scheduleId): Builder
    {
        return $this->decemberEntitlements($year)->where('benefit_schedule_id', '!=', $scheduleId)
            ->whereRelation('schedule', 'status', 'APPROVED');
    }

    public function hasDecemberClaim(SeniorCitizen $senior, string $year): bool
    {
        return $this->decemberClaims($year)->where('senior_citizen_id', $senior->id)->exists()
            || $this->legacyDecemberClaims($year)->where('senior_citizen_id', $senior->id)->exists();
    }

    public function mergedDecemberReason(BenefitSchedule $schedule, SeniorCitizen $senior, BenefitEntitlement $entry): ?string
    {
        if (! ($schedule->rule_snapshot['merged_december_schedule'] ?? false) && ! isset($entry->rule_snapshot['merged_december_year'])) {
            return null;
        }
        $date = $schedule->scheduled_at->copy()->startOfDay();

        return $date->month !== 12
            ? 'Move this beneficiary to a December payout schedule.'
            : $this->reason($senior, $this->rulesFor($schedule->program), $date);
    }

    public function legacyDecemberClaims(string $period): Builder
    {
        return Payout::query()->where('status', 'RELEASED')->whereHas('schedule', fn ($query) => $query
            ->whereYear('scheduled_on', (int) $period)
            ->whereHas('program', fn ($query) => $query->whereIn('benefit_code', Program::DECEMBER_PROGRAMS)));
    }

    public function legacyPeriodPayouts(int $programId, string $cadence, string $period, bool $includePending = false): ?Builder
    {
        $year = (int) substr($period, 0, 4);
        $months = match (true) {
            $cadence === 'ANNUAL' && preg_match('/^\d{4}$/', $period) => 12,
            $cadence === 'QUARTERLY' && preg_match('/^\d{4}-Q[1-4]$/', $period) => 3,
            $cadence === 'SEMIANNUAL' && preg_match('/^\d{4}-H[12]$/', $period) => 6,
            default => null,
        };
        if (! $months || ! $year) {
            return null;
        }
        $month = $months === 12 ? 1 : 1 + $months * ((int) substr($period, -1) - 1);
        if ($month < 1 || $month > 12) {
            return null;
        }
        $start = Carbon::create($year, $month, 1);

        return Payout::query()->whereHas('schedule', fn ($query) => $query->where('program_id', $programId)
            ->where('scheduled_on', '>=', $start->toDateString())
            ->where('scheduled_on', '<', $start->copy()->addMonths($months)->toDateString()))
            ->where(fn ($query) => $query->where('status', 'RELEASED')->when($includePending, fn ($query) => $query
                ->orWhere(fn ($query) => $query->where('status', 'PENDING')->whereHas('schedule', fn ($schedule) => $schedule
                    ->whereNotIn('status', ['CLOSED', 'COMPLETED', 'CANCELLED'])))));
    }

    public function periodForLegacySchedule(Program $program, Carbon $date): ?string
    {
        return match ($this->rulesFor($program)['cadence']) {
            'ANNUAL' => $date->format('Y'),
            'QUARTERLY' => $date->year.'-Q'.$date->quarter,
            'SEMIANNUAL' => $date->year.'-H'.($date->month <= 6 ? 1 : 2),
            default => null,
        };
    }

    public function periods(array $rules, Carbon $on, string $cycle): array
    {
        $cadence = $rules['cadence'];
        if ($cadence === 'MILESTONE') {
            return array_map(fn ($age) => ['key' => 'AGE-'.$age, 'age' => (int) $age], array_keys($rules['milestones']));
        }
        $valid = match ($cadence) {
            'ANNUAL' => preg_match('/^\d{4}$/', $cycle),
            'QUARTERLY' => preg_match('/^\d{4}-Q[1-4]$/', $cycle),
            'SEMIANNUAL' => preg_match('/^\d{4}-H[12]$/', $cycle),
            'ON_DEMAND' => preg_match('/^\d{4}-[A-Z0-9-]{1,30}$/', $cycle),
            default => false,
        };
        $year = (int) substr($cycle, 0, 4);
        if (! $valid || $year < 1 || $year > $on->year) {
            throw ValidationException::withMessages(['period' => 'Use a valid benefit period for the program cadence, no later than the eligibility year.']);
        }

        return [['key' => $cycle, 'age' => null]];
    }

    public function periodDate(array $rules, Carbon $on, string $key): Carbon
    {
        if ($rules['cadence'] === 'MILESTONE' || $rules['cadence'] === 'ON_DEMAND') {
            return $on->copy();
        }
        $year = (int) substr($key, 0, 4);
        $month = match ($rules['cadence']) {
            'QUARTERLY' => (int) substr($key, -1) * 3,
            'SEMIANNUAL' => (int) substr($key, -1) * 6,
            default => (int) ($rules['payout_month'] ?? 12),
        };

        return Carbon::create($year, $month, 1)->endOfMonth()->startOfDay()->min($on);
    }
}
