<?php

namespace App\Services\Benefits;

use App\Enums\SeniorCitizenStatus;
use App\Models\Beneficiary;
use App\Models\BenefitEntitlement;
use App\Models\Payout;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ExpandedCentenarianEligibility
{
    public function __construct(private BenefitEligibility $eligibility = new BenefitEligibility) {}

    public function program(bool $includeInactive = false): ?Program
    {
        return Program::query()->where('benefit_code', Program::EXPANDED_CENTENARIANS)
            ->unless($includeInactive, fn ($query) => $query->whereIn('status', ['ACTIVE', 'UPCOMING']))->first();
    }

    public function milestonesFor(SeniorCitizen $senior): array
    {
        $program = $this->program(includeInactive: true);
        $on = today();
        $activeSenior = $senior->status === SeniorCitizenStatus::Verified && ! $senior->died_on && ! $senior->death_declared_at;
        $available = $program && in_array($program->status, ['ACTIVE', 'UPCOMING'], true);
        $eligibleAges = $activeSenior && $available
            ? $this->candidates($program, $on)->whereKey($senior->id)->pluck('milestone_age')->all()
            : [];
        $claimed = $program ? $senior->benefitEntitlements()->where('program_id', $program->id)
            ->where('status', 'CLAIMED')->pluck('period_key')->all() : [];
        $legacy = $program ? $this->legacyPayouts($program->id)->where('payouts.senior_citizen_id', $senior->id)
            ->select(['payouts.status', 'payout_schedules.scheduled_on'])->toBase()->get() : collect();
        $rules = $program ? $this->eligibility->rulesFor($program) : [];
        $months = (int) ($rules['claim_window_months'] ?? 12);

        return array_map(function (int $age) use ($senior, $rules, $on, $activeSenior, $available, $eligibleAges, $claimed, $legacy, $months): array {
            $birthday = $senior->birth_date->copy()->addYearsNoOverflow($age);
            $deadline = $birthday->copy()->addMonthsNoOverflow($months);
            $legacyForAge = $legacy->filter(fn ($payout) => $payout->scheduled_on >= $birthday->toDateString()
                && $payout->scheduled_on <= $deadline->toDateString());

            return [
                'age' => $age,
                'date' => $birthday,
                'status' => match (true) {
                    in_array('AGE-'.$age, $claimed, true), $legacyForAge->contains('status', 'RELEASED') => 'Claimed',
                    ! $activeSenior => 'Not eligible',
                    $birthday->gt($on) => 'Upcoming',
                    ! $available || ! isset($rules['milestones'][$age]) => 'Not eligible',
                    in_array($age, $eligibleAges) => 'Eligible',
                    $on->gt($deadline) => 'Claim window closed',
                    $legacyForAge->contains('status', 'PENDING') => 'Payout pending',
                    default => 'Not eligible',
                },
            ];
        }, Program::EXPANDED_CENTENARIAN_AGES);
    }

    public function candidates(Program $program, Carbon $on): Builder
    {
        $rules = $this->eligibility->rulesFor($program);
        $ages = array_keys($rules['milestones'] ?? []);
        $months = (int) ($rules['claim_window_months'] ?? 12);
        $milestones = DB::query()->selectRaw('unnest(ARRAY['.implode(',', array_fill(0, count($ages), '?')).']::integer[]) as age', $ages);
        $birthday = 'cast(birth_date + make_interval(years => milestones.age) as date)';
        $date = $on->toDateString();
        $nextDay = $on->copy()->addDay()->startOfDay()->format('Y-m-d H:i:sP');

        return SeniorCitizen::query()->select(['senior_citizens.id', 'milestones.age as milestone_age'])
            ->crossJoinSub($milestones, 'milestones')
            ->where('senior_citizens.status', 'VERIFIED')->whereNull('died_on')->whereNull('death_declared_at')
            ->whereNotNull('osca_id_number')->where('osca_id_number', '!=', '')
            ->where('verified_at', '<', $nextDay)->where('id_generated_at', '<', $nextDay)
            ->when($rules['local_resident'] ?? false, fn ($query) => $query->whereRelation('barangay', 'is_active', true)
                ->whereRaw("(requirements_checks ->> 'residency') IS DISTINCT FROM 'false'"))
            ->whereRaw("$birthday <= ?::date and $birthday + make_interval(months => ?) >= ?::date", [$date, $months, $date])
            ->whereRaw('extract(year from age(?::date, birth_date)) = milestones.age', [$date])
            ->whereNotExists(BenefitEntitlement::query()->selectRaw('1')
                ->whereColumn('senior_citizen_id', 'senior_citizens.id')->where('program_id', $program->id)
                ->whereRaw("period_key = 'AGE-' || milestones.age")->where('status', 'CLAIMED'))
            ->whereNotExists($this->legacyPayouts($program->id)
                ->whereColumn('payouts.senior_citizen_id', 'senior_citizens.id')
                ->whereRaw("payout_schedules.scheduled_on between $birthday and $birthday + make_interval(months => ?)", [$months]));
    }

    public function hasLegacyPayout(BenefitEntitlement $entry, SeniorCitizen $senior): bool
    {
        if ($entry->milestone_age === null) {
            return false;
        }

        $birthday = $senior->birth_date->copy()->addYearsNoOverflow($entry->milestone_age);
        $months = $entry->rule_snapshot['claim_window_months']
            ?? ($entry->program->benefit_code === Program::EXPANDED_CENTENARIANS ? 12 : null);

        return $this->legacyPayouts($entry->program_id)->where('payouts.senior_citizen_id', $senior->id)
            ->where('payout_schedules.scheduled_on', '>=', $birthday->toDateString())
            ->when($months !== null, fn ($query) => $query->where('payout_schedules.scheduled_on', '<=', $birthday->copy()->addMonthsNoOverflow((int) $months)->toDateString()))
            ->exists();
    }

    public function legacyClaimIsDuplicate(Payout $payout, SeniorCitizen $senior): bool
    {
        $schedule = $payout->schedule;
        $rules = $this->eligibility->rulesFor($schedule->program);
        $months = $rules['claim_window_months']
            ?? ($schedule->program->benefit_code === Program::EXPANDED_CENTENARIANS ? 12 : null);
        foreach (array_keys($rules['milestones'] ?? []) as $age) {
            $birthday = $senior->birth_date->copy()->addYearsNoOverflow($age);
            $lastDay = $months === null ? null : $birthday->copy()->addMonthsNoOverflow((int) $months);
            if ($schedule->scheduled_on->lt($birthday) || ($lastDay && $schedule->scheduled_on->gt($lastDay))) {
                continue;
            }
            if ($senior->benefitEntitlements()->where('program_id', $schedule->program_id)->where('period_key', 'AGE-'.$age)->where('status', 'CLAIMED')->exists()
                || $this->legacyPayouts($schedule->program_id)->where('payouts.senior_citizen_id', $senior->id)->where('payouts.status', 'RELEASED')
                    ->where('payout_schedules.scheduled_on', '>=', $birthday->toDateString())
                    ->when($lastDay, fn ($query) => $query->where('payout_schedules.scheduled_on', '<=', $lastDay->toDateString()))->exists()) {
                return true;
            }
        }

        return false;
    }

    public function sync(?int $seniorId = null, bool $backfillAge100 = false): array
    {
        $totals = ['entitlements' => 0, 'assignments' => 0];
        if (! $program = $this->program()) {
            return $totals;
        }

        $on = today();
        $rules = $this->eligibility->rulesFor($program);
        $milestones = $rules['milestones'] ?? [];
        $automaticMilestones = $backfillAge100 || $rules['enrolled_only'] ? array_intersect_key($milestones, [100 => true]) : $milestones;
        $eligible = $this->candidates($program, $on)
            ->when($backfillAge100, fn ($query) => $query
                ->whereDoesntHave('beneficiaries', fn ($assignments) => $assignments->where('program_id', $program->id)));

        $snapshot = json_encode([...$rules, 'government_level' => $program->government_level, 'program_name' => $program->name], JSON_THROW_ON_ERROR);
        foreach ($automaticMilestones as $age => $amount) {
            $atAge = (clone $eligible)->where('milestones.age', $age);
            (clone $atAge)
                ->when($seniorId !== null, fn ($query) => $query->whereKey($seniorId))
                ->chunkById(200, function ($candidates) use ($atAge, $program, $on, $snapshot, $age, $amount, $backfillAge100, &$totals): void {
                    $counts = DB::transaction(function () use ($candidates, $atAge, $program, $on, $snapshot, $age, $amount, $backfillAge100): array {
                        SeniorCitizen::query()->whereKey($candidates->modelKeys())->orderBy('id')->lockForUpdate()->get(['id']);
                        $eligibleIds = (clone $atAge)->whereKey($candidates->modelKeys())->toBase()->pluck('id');
                        $now = now();
                        $entitlements = BenefitEntitlement::query()->insertOrIgnore($eligibleIds->map(fn ($id) => [
                            'program_id' => $program->id, 'senior_citizen_id' => $id,
                            'period_key' => 'AGE-'.$age, 'milestone_age' => $age,
                            'eligibility_on' => $on->toDateString(), 'amount' => $amount,
                            'rule_snapshot' => $snapshot, 'created_at' => $now, 'updated_at' => $now,
                        ])->all());

                        $existing = Beneficiary::query()->where('program_id', $program->id)->whereIn('senior_citizen_id', $eligibleIds);
                        $assignments = $backfillAge100 ? 0 : (clone $existing)->where('status', 'INACTIVE')
                            ->update(['status' => 'ACTIVE', 'assigned_at' => $now, 'assigned_by' => null]);
                        $assignments += Beneficiary::query()->insertOrIgnore($eligibleIds->diff($existing->pluck('senior_citizen_id'))->map(fn ($id) => [
                            'program_id' => $program->id, 'senior_citizen_id' => $id, 'enrolled_on' => $on->toDateString(),
                            'status' => 'ACTIVE', 'assigned_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                        ])->values()->all());

                        return ['entitlements' => $entitlements, 'assignments' => $assignments];
                    }, 3);
                    $totals['entitlements'] += $counts['entitlements'];
                    $totals['assignments'] += $counts['assignments'];
                }, 'senior_citizens.id', 'id');
        }

        return $totals;
    }

    private function legacyPayouts(int $programId): Builder
    {
        return Payout::query()->selectRaw('1')->join('payout_schedules', 'payout_schedules.id', '=', 'payouts.payout_schedule_id')
            ->where('payout_schedules.program_id', $programId)->whereIn('payouts.status', ['PENDING', 'RELEASED']);
    }
}
