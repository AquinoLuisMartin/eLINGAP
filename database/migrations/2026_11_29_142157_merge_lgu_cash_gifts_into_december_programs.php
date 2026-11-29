<?php

use App\Models\Application;
use App\Models\Beneficiary;
use App\Models\Program;
use App\Services\Benefits\BenefitEligibility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '10s'");
        DB::statement('LOCK TABLE programs, applications, beneficiaries, benefit_schedules, benefit_entitlements, payout_schedules, sms_templates IN EXCLUSIVE MODE');

        foreach ([90, 100] as $age) {
            $target = Program::query()->where('benefit_code', 'december-assistance-'.$age)->firstOrFail();
            $legacyName = "LGU Age {$age} Cash Gift";
            if ($target->name === $legacyName) {
                $target->update(['name' => "December Assistance Program ({$age})"]);
            }
            $sources = Program::query()->whereKeyNot($target->id)
                ->where(fn ($query) => $query->where('benefit_code', 'lgu-age-'.$age)->orWhere('name', $legacyName))->get();
            $this->mergeTemplates($target, $legacyName, $sources->modelKeys());
            foreach ($sources as $source) {
                $this->moveProgram($source, $target);
            }
            if ($sources->isNotEmpty()) {
                if ($target->status === 'UPCOMING' && $sources->contains('status', 'ACTIVE')) {
                    $target->update(['status' => 'ACTIVE']);
                }
                $this->revalidateAssignments($target);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep the consolidated records and their history.
    }

    private function moveProgram(Program $source, Program $target): void
    {
        $this->mergeUniqueRows('applications', Application::class, $source->id, $target->id, function ($legacy, $current): void {
            DB::table('application_status_histories')->where('application_id', $legacy->id)->update(['application_id' => $current->id]);
            DB::table('beneficiaries')->where('application_id', $legacy->id)->update(['application_id' => $current->id]);
        });
        $this->mergeUniqueRows('beneficiaries', Beneficiary::class, $source->id, $target->id, function ($legacy, $current): void {
            DB::table('beneficiaries')->where('id', $current->id)->update([
                'enrolled_on' => min($legacy->enrolled_on, $current->enrolled_on),
                'application_id' => $current->application_id ?? $legacy->application_id,
                'status' => $legacy->status === 'ACTIVE' ? 'ACTIVE' : $current->status,
            ]);
        });

        DB::update(<<<'SQL'
            UPDATE benefit_entitlements AS entry
            SET program_id = ?,
                period_key = CASE WHEN EXISTS (
                    SELECT 1 FROM benefit_entitlements AS target
                    WHERE target.program_id = ? AND target.senior_citizen_id = entry.senior_citizen_id
                    AND target.period_key = entry.period_key
                ) THEN 'MERGED-' || entry.id ELSE entry.period_key END,
                rule_snapshot = entry.rule_snapshot::jsonb || jsonb_build_object(
                    'program_name', CAST(? AS text),
                    'original_period', entry.period_key,
                    'merged_december_year', COALESCE((
                        SELECT EXTRACT(YEAR FROM schedule.scheduled_at AT TIME ZONE 'Asia/Manila')::int
                        FROM benefit_schedules AS schedule WHERE schedule.id = entry.benefit_schedule_id
                    ), EXTRACT(YEAR FROM entry.eligibility_on)::int)::text
                )
            WHERE entry.program_id = ?
            SQL, [$target->id, $target->id, $target->name, $source->id]);

        DB::update(<<<'SQL'
            UPDATE benefit_schedules
            SET program_id = ?, batch_name = replace(batch_name, ?, ?),
                rule_snapshot = rule_snapshot::jsonb
                || jsonb_build_object('program_name', CAST(? AS text), 'merged_december_schedule', true)
            WHERE program_id = ?
            SQL, [$target->id, $source->name, $target->name, $target->name, $source->id]);
        DB::table('payout_schedules')->where('program_id', $source->id)->update(['program_id' => $target->id]);
        DB::table('audit_logs')->where('auditable_type', Program::class)->where('auditable_id', $source->id)->update(['auditable_id' => $target->id]);
        DB::table('programs')->where('id', $source->id)->delete();
    }

    private function mergeUniqueRows(string $table, string $model, int $from, int $to, Closure $merge): void
    {
        DB::table($table)->where('program_id', $from)->chunkById(200, function ($rows) use ($table, $model, $to, $merge): void {
            $targets = DB::table($table)->where('program_id', $to)->whereIn('senior_citizen_id', $rows->pluck('senior_citizen_id'))->get()->keyBy('senior_citizen_id');
            foreach ($rows as $legacy) {
                if (! $current = $targets->get($legacy->senior_citizen_id)) {
                    DB::table($table)->where('id', $legacy->id)->update(['program_id' => $to]);

                    continue;
                }
                $merge($legacy, $current);
                DB::table('audit_logs')->where('auditable_type', $model)->where('auditable_id', $legacy->id)->update(['auditable_id' => $current->id]);
                DB::table('audit_logs')->insert([
                    'action' => 'benefit.duplicate_record_merged', 'auditable_type' => $model, 'auditable_id' => $current->id,
                    'old_values' => json_encode($legacy, JSON_THROW_ON_ERROR),
                    'new_values' => json_encode(['program_id' => $to], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table($table)->where('id', $legacy->id)->delete();
            }
        });
    }

    private function mergeTemplates(Program $target, string $legacyName, array $sourceIds): void
    {
        $templates = DB::table('sms_templates')->where(fn ($query) => $query->whereIn('program_id', $sourceIds)->orWhere('name', $legacyName))->orderBy('id')->get();
        if ($templates->isEmpty()) {
            return;
        }
        $keeper = DB::table('sms_templates')->whereNull('deleted_at')->where(function ($query) use ($target): void {
            $query->where('program_id', $target->id)->orWhere('name', $target->name);
        })->orderByRaw('case when program_id = ? then 0 else 1 end', [$target->id])->first('id');

        foreach ($templates as $template) {
            $changes = ['program_id' => $target->id, 'body' => str_replace($legacyName, $target->name, $template->body)];
            if ($template->name === $legacyName) {
                $changes['name'] = $target->name;
            }
            if ($keeper && ! $template->deleted_at && $keeper->id !== $template->id) {
                $changes += ['deleted_at' => now(), 'superseded_by_id' => $keeper->id];
            }
            DB::table('sms_templates')->where('id', $template->id)->update($changes);
            if (! $keeper && ! $template->deleted_at) {
                $keeper = $template;
            }
        }
        if ($keeper) {
            DB::table('sms_templates')->where('id', $keeper->id)->whereNull('program_id')->update(['program_id' => $target->id]);
        }
    }

    private function revalidateAssignments(Program $target): void
    {
        $eligibility = app(BenefitEligibility::class);
        $rules = $eligibility->rulesFor($target);
        $today = today();
        Beneficiary::query()->where('program_id', $target->id)->where('status', 'ACTIVE')
            ->with('seniorCitizen')->chunkById(200, function ($assignments) use ($eligibility, $rules, $today): void {
                $ineligible = $assignments->filter(fn (Beneficiary $assignment) => $eligibility->reason($assignment->seniorCitizen, $rules, $today) !== null);
                Beneficiary::query()->whereKey($ineligible->modelKeys())->update(['status' => 'INACTIVE']);
            });
    }
};
