<?php

namespace App\Services\Benefits;

use App\Jobs\Benefits\PrepareBenefitRecipients;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\BenefitScheduleRecipient;
use App\Models\Payout;
use App\Models\Program;
use App\Models\SeniorCitizen;
use Illuminate\Support\Facades\DB;
use Throwable;

class BenefitRecipientPreparation
{
    public function __construct(private BenefitEligibility $eligibility, private ExpandedCentenarianEligibility $centenarians) {}

    public function resume(BenefitSchedule $schedule, int $requestedBy): void
    {
        if ($schedule->status !== 'DRAFT' || ! $schedule->preparation_token) {
            return;
        }

        $cursor = (int) $schedule->preparation_cursor;
        $token = $schedule->preparation_token;
        try {
            for ($batch = 0; $batch < 5; $batch++) {
                $next = $this->process($schedule->id, $token, $cursor, $requestedBy, $batch === 4);
                if ($next === null) {
                    return;
                }
                $cursor = $next;
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($schedule->id, $token, $cursor, $requestedBy);
        }
    }

    public function fail(int $scheduleId, string $token, int $cursor, int $requestedBy): void
    {
        DB::transaction(function () use ($scheduleId, $token, $cursor, $requestedBy): void {
            $schedule = BenefitSchedule::query()->whereKey($scheduleId)->where('status', 'DRAFT')
                ->where('preparation_token', $token)->where('preparation_cursor', $cursor)->lockForUpdate()->first();
            if ($schedule) {
                $schedule->forceFill(['preparation_token' => null, 'preparation_failed_at' => now()])->save();
                BenefitAudit::record('benefit.recipients_preparation_failed', $schedule, ['cursor' => $cursor], $requestedBy);
            }
        });
    }

    public function process(int $scheduleId, string $token, int $cursor, int $requestedBy, bool $queueNext): ?int
    {
        return DB::transaction(function () use ($scheduleId, $token, $cursor, $requestedBy, $queueNext): ?int {
            $schedule = BenefitSchedule::query()->lockForUpdate()->findOrFail($scheduleId);
            if ($schedule->status !== 'DRAFT' || $schedule->preparation_token !== $token || (int) $schedule->preparation_cursor !== $cursor) {
                return null;
            }
            $program = $schedule->program;
            $rules = $this->eligibility->rulesFor($program, $schedule->rule_snapshot);
            $date = $this->eligibility->preparationDate($schedule, $rules);
            $periods = $this->eligibility->periods($rules, $date, $schedule->period_key);
            $periodKeys = array_column($periods, 'key');
            $legacy = $this->eligibility->legacyPeriodPayouts($program->id, $rules['cadence'], $schedule->period_key, includePending: true);
            $centenarianCandidates = $program->benefit_code === Program::EXPANDED_CENTENARIANS
                ? $this->centenarians->candidates((clone $program)->fill(['benefit_rules' => $rules]), $date)
                : null;
            $candidates = SeniorCitizen::query()
                ->where('status', 'VERIFIED')->whereNotNull('verified_at')->whereNotNull('id_generated_at')
                ->whereNull('died_on')->whereNull('death_declared_at')
                ->when($rules['enrolled_only'] ?? false, fn ($query) => $query->onProgramMasterlist($program->id))
                ->when(in_array($program->benefit_code, Program::DECEMBER_PROGRAMS, true), fn ($query) => $query
                    ->whereNotExists($this->eligibility->decemberClaims($schedule->period_key)->selectRaw('1')->whereColumn('senior_citizen_id', 'senior_citizens.id'))
                    ->whereNotExists($this->eligibility->otherDecemberBatch($schedule->period_key, $schedule->id)->selectRaw('1')->whereColumn('senior_citizen_id', 'senior_citizens.id'))
                    ->whereNotExists($this->eligibility->legacyDecemberClaims($schedule->period_key)->selectRaw('1')->whereColumn('senior_citizen_id', 'senior_citizens.id')))
                ->when($legacy, fn ($query) => $query->whereNotExists($legacy->selectRaw('1')->whereColumn('senior_citizen_id', 'senior_citizens.id')))
                ->when($centenarianCandidates, fn ($query) => $query->whereIn('id', (clone $centenarianCandidates)->select('senior_citizens.id')))
                ->when($program->benefit_code === Program::PROVINCIAL_CENTENARIAN, fn ($query) => $query->whereNotExists(
                    Payout::query()->selectRaw('1')->whereColumn('senior_citizen_id', 'senior_citizens.id')
                        ->where('status', 'RELEASED')->whereHas('schedule', fn ($schedule) => $schedule->where('program_id', $program->id)
                        ->whereRaw("scheduled_on >= (senior_citizens.birth_date + interval '100 years')::date"))
                ))
                ->when($schedule->barangay_ids, fn ($query) => $query->whereIn('barangay_id', $schedule->barangay_ids))
                ->when($rules['exclude_national_pension'] ?? false, fn ($query) => $query->whereDoesntHave('activeAssignments', fn ($assignment) => $assignment->whereRelation('program', 'benefit_code', Program::NATIONAL_PENSION)));
            $seniors = SeniorCitizen::query()->where('id', '>', $cursor)->where('id', '<=', $schedule->preparation_max_id)
                ->where(fn ($query) => $query->whereIn('id', (clone $candidates)->select('senior_citizens.id'))
                    ->orWhereHas('benefitEntitlements', fn ($entries) => $entries->where('benefit_schedule_id', $scheduleId)->whereIn('period_key', $periodKeys)))
                ->when($rules['local_resident'] ?? false, fn ($query) => $query->with('barangay'))
                ->when(isset($rules['document_type']) && ($rules['enrolled_only'] ?? false), fn ($query) => $query
                    ->with(['activeAssignments' => fn ($query) => $query->where('program_id', $program->id)]))
                ->orderBy('id')->limit(100)->get();
            $eligible = $candidates->whereKey($seniors->modelKeys())->pluck('id')->flip();
            $centenarianAges = $centenarianCandidates?->whereKey($seniors->modelKeys())->get()->groupBy('id');
            $snapshot = json_encode($rules, JSON_THROW_ON_ERROR);
            $rows = [];
            foreach ($seniors->filter(fn ($senior) => $eligible->has($senior->id)) as $senior) {
                foreach ($periods as $period) {
                    if ($centenarianAges !== null && ! $centenarianAges->get($senior->id)?->contains('milestone_age', $period['age'])) {
                        continue;
                    }
                    $on = $this->eligibility->periodDate($rules, $date, $period['key']);
                    if ($this->eligibility->payoutReason($senior, $program, $rules, $on, $period['age'])) {
                        continue;
                    }
                    $rows[$senior->id.':'.$period['key']] = [
                        'program_id' => $schedule->program_id, 'senior_citizen_id' => $senior->id, 'period_key' => $period['key'],
                        'milestone_age' => $period['age'], 'eligibility_on' => $on->toDateString(),
                        'amount' => $period['age'] ? $rules['milestones'][$period['age']] : $schedule->amount,
                        'rule_snapshot' => $snapshot,
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                }
            }
            $attached = $schedule->entitlements()->whereIn('senior_citizen_id', $seniors->modelKeys())
                ->whereIn('period_key', $periodKeys)->where('status', 'PENDING')->get(['id', 'senior_citizen_id', 'period_key']);
            $stale = $attached->reject(fn ($entry) => isset($rows[$entry->senior_citizen_id.':'.$entry->period_key]));
            if ($stale->isNotEmpty()) {
                $schedule->entitlements()->whereKey($stale->modelKeys())->update([
                    'benefit_schedule_id' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null,
                ]);
            }
            if ($rows) {
                BenefitEntitlement::query()->insertOrIgnore(array_values($rows));
                $entries = BenefitEntitlement::query()->where('program_id', $schedule->program_id)
                    ->whereIn('senior_citizen_id', array_column($rows, 'senior_citizen_id'))
                    ->whereIn('period_key', array_column($rows, 'period_key'))
                    ->whereNull('benefit_schedule_id')->where('status', 'PENDING')->whereDoesntHave('payments', fn ($query) => $query->whereNull('reversed_at'))
                    ->whereNotIn('id', BenefitScheduleRecipient::query()->select('benefit_entitlement_id')
                        ->where('benefit_schedule_id', $scheduleId)->where('outcome', '!=', 'EXCLUDED'))
                    ->orderBy('id')->lockForUpdate()->get();
                $entries = $entries->filter(fn ($entry) => isset($rows[$entry->senior_citizen_id.':'.$entry->period_key]));
                if ($entries->isNotEmpty()) {
                    $excluded = $schedule->recipients()->where('outcome', 'EXCLUDED');
                    foreach (array_unique(array_column($rows, 'period_key')) as $periodKey) {
                        $row = collect($rows)->firstWhere('period_key', $periodKey);
                        BenefitEntitlement::query()->whereIn('id', $entries->modelKeys())->where('period_key', $periodKey)
                            ->where(fn ($query) => $query->whereNull('reviewed_at')
                                ->orWhereIn('id', (clone $excluded)->select('benefit_entitlement_id')))
                            ->whereDoesntHave('payments')->update([
                                'eligibility_on' => $row['eligibility_on'], 'rule_snapshot' => $snapshot, 'milestone_age' => $row['milestone_age'],
                            ]);
                        $amount = $row['amount'];
                        BenefitEntitlement::query()->whereIn('id', $entries->modelKeys())->where('period_key', $periodKey)
                            ->where(fn ($query) => $query->whereNull('amount')->when($rules['cadence'] === 'MILESTONE', fn ($query) => $query->orWhereNotIn('id', BenefitScheduleRecipient::query()->select('benefit_entitlement_id'))))
                            ->whereDoesntHave('payments')->update(['amount' => $amount]);
                    }
                    $excluded->whereIn('benefit_entitlement_id', $entries->modelKeys())->delete();
                    BenefitEntitlement::query()->whereIn('id', $entries->modelKeys())->update([
                        'benefit_schedule_id' => $scheduleId, 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null,
                    ]);
                }
            }
            if ($seniors->count() < 100) {
                $schedule->forceFill(['preparation_token' => null])->save();
                BenefitAudit::record('benefit.recipients_prepared', $schedule, [], $requestedBy);

                return null;
            }
            $next = (int) $seniors->last()->id;
            $schedule->forceFill(['preparation_cursor' => $next])->save();
            if ($queueNext) {
                PrepareBenefitRecipients::dispatch($scheduleId, $token, $next, $requestedBy)->onConnection('database-atomic')->beforeCommit();
            }

            return $next;
        }, 3);
    }
}
