<?php

namespace Tests\Feature\Payouts;

use App\Models\Barangay;
use App\Models\Beneficiary;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\User;
use App\Services\Benefits\BenefitScheduling;
use Database\Seeders\BenefitProgramSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PayoutScheduleBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_schedules_create_only_eligible_payouts_with_bounded_writes(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'local-social-pension')->sole();
        $program->update(['benefit_code' => null, 'status' => 'ACTIVE']);
        $barangay = Barangay::create(['name' => 'Synthetic area', 'code' => 'BATCH']);
        $rows = [];
        for ($index = 1; $index <= 402; $index++) {
            $rows[] = ['barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Record',
                'birth_date' => '1948-01-01', 'sex' => 'FEMALE', 'address' => 'Synthetic address', 'status' => $index === 402 ? 'DECEASED' : 'VERIFIED',
                'verified_at' => '2025-01-01', 'id_generated_at' => '2025-01-01', 'osca_id_number' => 'SYN-BATCH-'.$index];
        }
        SeniorCitizen::insert($rows);
        Beneficiary::insert(SeniorCitizen::pluck('id')->map(fn ($id) => ['program_id' => $program->id, 'senior_citizen_id' => $id, 'enrolled_on' => '2026-01-01', 'status' => 'ACTIVE'])->all());
        DB::connection()->enableQueryLog();

        config(['queue.default' => 'sync']);
        app(BenefitScheduling::class)->create($program, ['period_key' => '2026-H2', 'eligibility_on' => '2026-11-20',
            'scheduled_at' => '2026-12-10 08:00:00', 'amount' => '500', 'location' => 'Synthetic venue', 'barangay_ids' => [$barangay->id]]);

        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        $writes = array_filter($queries, fn ($query) => str_starts_with(strtolower($query['query']), 'insert into "benefit_entitlements"'));
        $this->assertLessThanOrEqual(5, count($writes));
        $this->assertSame(401, BenefitSchedule::sole()->entitlements()->where('status', 'PENDING')->where('amount', '500.00')->count());
        $this->assertDatabaseEmpty('benefit_schedule_recipients');
        $this->assertDatabaseEmpty('payouts');
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.schedule_created']);
    }
}
