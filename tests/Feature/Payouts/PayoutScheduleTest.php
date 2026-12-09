<?php

namespace Tests\Feature\Payouts;

use App\Livewire\Benefits\SchedulePanel;
use App\Livewire\Benefits\Workspace;
use App\Models\Barangay;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\User;
use App\Services\OfficeSettings;
use Database\Seeders\BenefitProgramSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class PayoutScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_schedule_requires_program_selection_before_showing_schedule_fields(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('payout-schedules.create'))
            ->assertSee('Continue to schedule details')
            ->assertDontSeeLivewire(Workspace::class)
            ->assertDontSee('Prepare eligible recipient list')
            ->assertDontSee('Generate Payout Masterlist');

        $this->assertDatabaseCount('benefit_schedules', 0);
    }

    public function test_december_schedule_keeps_the_fixed_amount_and_leaves_available_funds_for_review(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $component = Livewire::test(Workspace::class, ['initialProgramId' => (string) $program->id, 'payoutMode' => true]);
        $document = new \DOMDocument;
        @$document->loadHTML($component->html());
        $inputs = $document->getElementsByTagName('input');
        $editableFields = [];
        foreach ($inputs as $input) {
            if (in_array($input->getAttribute('wire:model'), ['form.amount', 'form.available_funds'], true)
                && ! $input->hasAttribute('readonly') && ! $input->hasAttribute('disabled')) {
                $editableFields[] = $input->getAttribute('wire:model');
            }
        }
        $this->assertSame([], $editableFields);
        $component->assertSee('Fixed program amount.')->assertDontSee('Funds available for this schedule (PHP)');

        $component->set('form.amount', '600')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic venue')->set('form.scheduled_at', '2026-12-10T12:00')
            ->set('historicalClaimsChecked', true)->set('form.ends_at', '2026-12-10T17:00')->call('createSchedule')->assertHasNoErrors()
            ->assertSeeLivewire(SchedulePanel::class);

        $this->assertDatabaseHas('benefit_schedules', [
            'program_id' => $program->id, 'amount' => '500.00', 'available_funds' => '0.00', 'status' => 'DRAFT',
        ]);
        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_payout_program_dropdown_includes_catalog_enrolled_programs_and_other(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        Program::where('benefit_code', 'tss')->update(['benefit_code' => null, 'status' => 'ACTIVE']);
        Program::where('benefit_code', 'october-assistance')->update(['status' => 'INACTIVE']);

        $this->get(route('payout-schedules.create'))
            ->assertSee('December Assistance Program (60–89)')
            ->assertSee('National Social Pension')
            ->assertSee('T.S.S. - Tulong sa Senior')
            ->assertSee('Other - enter a new program')
            ->assertDontSee('Paglingap kay Lolo at Lola');
    }

    public function test_catalog_selection_opens_the_reviewed_schedule_form_inside_payouts(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();

        $this->get(route('payout-schedules.create', ['program_id' => $program->id]))
            ->assertSeeLivewire(Workspace::class)
            ->assertSee('Prepare eligible recipient list')
            ->assertSee('Activate this program for payout scheduling.')
            ->assertDontSee('Benefits Workspace</h2>', false);

        Livewire::test(Workspace::class, ['initialProgramId' => (string) $program->id, 'payoutMode' => true])
            ->assertSet('form.program_id', (string) $program->id)
            ->assertSet('form.amount', '500.00')
            ->assertSet('payoutMode', true);
        $this->assertSame('UPCOMING', $program->fresh()->status);
        $this->assertDatabaseCount('benefit_schedules', 0);
    }

    public function test_schedule_creation_failure_logs_a_short_diagnostic(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'national-milestones')->sole();
        $failure = new RuntimeException('Synthetic private exception detail');
        $this->mock(OfficeSettings::class)->shouldReceive('values')->andThrow($failure);
        Exceptions::fake();
        Log::shouldReceive('error')->once()->with('Payout schedule page failed.', [
            'failure_type' => RuntimeException::class,
            'origin' => basename($failure->getFile()).':'.$failure->getLine(),
            'application_frame' => null,
            'sqlstate' => null,
        ]);

        $this->get(route('payout-schedules.create', ['program_id' => $program->id]))->assertServerError();
    }

    public function test_imported_milestone_batches_keep_their_barangay_assignments_when_opening_a_new_schedule(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'national-milestones')->sole();
        $barangay = Barangay::create(['name' => 'Synthetic barangay', 'code' => 'SYN']);
        Barangay::create(['name' => 'Synthetic unassigned barangay', 'code' => 'SYN2']);
        $schedule = $this->schedule($program);
        $schedule->update([
            'period_key' => 'MILESTONES',
            'barangay_ids' => json_encode([$barangay->id], JSON_THROW_ON_ERROR),
            'status' => 'CLOSED',
        ]);

        $response = $this->get(route('payout-schedules.create', ['program_id' => $program->id]));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'Assigned to '.$schedule->reference_number));
    }

    #[TestWith(['december-assistance'])]
    #[TestWith(['december-assistance-90'])]
    #[TestWith(['december-assistance-100'])]
    public function test_closed_december_batches_release_barangays_for_new_schedules(string $code): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', $code)->sole();
        $barangay = Barangay::create(['name' => 'Synthetic barangay', 'code' => 'SYN']);
        $schedule = $this->schedule($program);
        $schedule->update(['status' => 'CLOSED', 'batch_name' => 'Annual December Senior Assistance']);

        $this->get(route('payout-schedules.create', ['program_id' => $program->id]))
            ->assertOk()->assertDontSee('Assigned to Annual December Senior Assistance');

        Livewire::test(Workspace::class, ['initialProgramId' => (string) $program->id, 'payoutMode' => true])
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic venue')->set('form.scheduled_at', '2026-12-10T12:00')
            ->set('form.ends_at', '2026-12-10T17:00')->set('historicalClaimsChecked', true)
            ->set('form.barangay_ids', [$barangay->id])->call('createSchedule')->assertHasNoErrors();

        $this->assertSame([$barangay->id], BenefitSchedule::whereKeyNot($schedule->id)->sole()->barangay_ids);
    }

    public function test_hidden_eligibility_fields_keep_program_defaults_for_submission(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 29)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();

        Livewire::test(Workspace::class, ['initialProgramId' => (string) $program->id, 'payoutMode' => true])
            ->assertDontSee('Program and eligibility')->assertDontSee('Frequency:')
            ->assertDontSee('wire:model="form.period_key"', false)->assertDontSee('wire:model="form.eligibility_on"', false)
            ->assertSee('Funding')->assertSet('form.period_key', '2026')
            ->assertSet('form.eligibility_on', '2026-10-29')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic venue')->set('form.scheduled_at', '2026-12-10T12:00')->set('historicalClaimsChecked', true)
            ->set('form.ends_at', '2026-12-10T17:00')->call('createSchedule')->assertHasNoErrors();

        $schedule = BenefitSchedule::sole();
        $this->assertSame('2026', $schedule->period_key);
        $this->assertSame('2026-12-10', $schedule->eligibility_on->toDateString());
    }

    public function test_other_can_create_a_new_program_and_schedule_from_the_payout_page(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
        $staff = User::factory()->create();
        $this->actingAs($staff);

        $this->get(route('payout-schedules.create', ['program_id' => 'other']))
            ->assertSeeLivewire(Workspace::class)
            ->assertSee('Program name')
            ->assertSee('Government level');

        Livewire::test(Workspace::class, ['initialProgramId' => 'other', 'payoutMode' => true])
            ->set('newProgram.name', 'Localized Social Pension')
            ->set('newProgram.agency', 'OSCA Santa Maria')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')
            ->set('form.amount', '750')
            ->set('historicalClaimsChecked', true)
            ->set('form.ends_at', '2026-12-10T17:00')->call('createSchedule')->assertHasNoErrors()
            ->assertSeeLivewire(SchedulePanel::class);

        $program = Program::where('name', 'Localized Social Pension')->sole();
        $schedule = BenefitSchedule::sole();
        $this->assertSame($program->id, $schedule->program_id);
        $this->assertSame($staff->id, $schedule->created_by);
        $this->assertSame('DRAFT', $schedule->status);
        $this->assertDatabaseCount('benefit_payments', 0);
        $this->get(route('payout-schedules.index'))->assertSee('Localized Social Pension')->assertSee($schedule->reference_number);
        $this->get(route('payout-schedules.create', ['program_id' => $program->id, 'schedule_id' => $schedule->id]))
            ->assertSee('Review payout schedule')->assertSee($schedule->reference_number)->assertSeeLivewire(SchedulePanel::class);
    }

    public function test_enrolled_programs_use_the_unified_schedule_form(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'tss')->sole();
        $program->update(['benefit_code' => null, 'status' => 'ACTIVE']);

        $this->get(route('payout-schedules.create', ['program_id' => $program->id]))
            ->assertSeeLivewire(Workspace::class)
            ->assertSee('Payout date')
            ->assertSee('Prepare eligible recipient list');
    }

    public function test_payout_selection_rejects_inactive_programs_and_mismatched_schedules(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $inactive = Program::where('benefit_code', 'october-assistance')->sole();
        $inactive->update(['status' => 'INACTIVE']);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $other = Program::where('benefit_code', 'december-assistance-90')->sole();
        $schedule = $this->schedule($program);

        $this->get(route('payout-schedules.create', ['program_id' => $inactive->id]))->assertUnprocessable();
        $this->get(route('payout-schedules.create', ['program_id' => $other->id, 'schedule_id' => $schedule->id]))->assertNotFound();
        $this->assertDatabaseCount('benefit_schedules', 1);
    }

    public function test_existing_schedules_remain_reviewable_when_the_program_becomes_inactive(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $schedule = $this->schedule($program);
        $program->update(['status' => 'INACTIVE']);

        $this->get(route('payout-schedules.create', ['program_id' => $program->id, 'schedule_id' => $schedule->id]))
            ->assertSee('Review payout schedule')->assertSee($schedule->reference_number);
    }

    public function test_schedule_review_displays_recipient_preparation_in_progress(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $schedule = $this->schedule($program);
        $schedule->forceFill(['preparation_token' => '00000000-0000-4000-8000-000000000001'])->save();

        $this->get(route('payout-schedules.create', ['program_id' => $program->id, 'schedule_id' => $schedule->id]))
            ->assertSeeLivewire(SchedulePanel::class)
            ->assertSee($schedule->reference_number)
            ->assertSeeTextInOrder(['Barangays in this batch', 'All barangays'])
            ->assertSee('Preparing recipients...');
    }

    public function test_empty_draft_displays_saved_batch_barangays_above_the_roster_filter(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance-100')->sole();
        $schedule = $this->schedule($program);
        $east = Barangay::create(['name' => 'Synthetic East', 'code' => 'SYN-E']);
        $west = Barangay::create(['name' => 'Synthetic West', 'code' => 'SYN-W']);
        $schedule->update(['barangay_ids' => [$west->id, $east->id]]);

        $this->get(route('payout-schedules.manage', $schedule))
            ->assertSeeTextInOrder(['Barangays in this batch', 'Synthetic East, Synthetic West', 'Filter roster by barangay'])
            ->assertSeeText('No eligible seniors were available');
    }

    public function test_admin_can_review_schedules_but_cannot_open_staff_program_creation(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $schedule = $this->schedule($program);

        $this->get(route('payout-schedules.create', ['program_id' => 'other']))->assertForbidden();
        $this->get(route('payout-schedules.create', ['program_id' => $program->id]))->assertForbidden();
        $this->get(route('payout-schedules.create', ['program_id' => $program->id, 'schedule_id' => $schedule->id]))
            ->assertSee($schedule->reference_number)->assertDontSee('Prepare eligible recipient list');
    }

    public function test_guests_cannot_open_payout_scheduling(): void
    {
        $this->get(route('payout-schedules.create'))->assertRedirect(route('login'));
    }

    #[TestWith(['APPROVED', 'Unclaimed', 2100])]
    #[TestWith(['CLOSED', 'Unclaimed', 16])]
    public function test_schedule_recipient_downloads_include_all_listed_rows_and_outcomes(string $status, string $outcome, int $recipientCount): void
    {
        $this->travelTo('2026-12-18 08:00:00');
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $schedule = $this->schedule($program);
        $schedule->update([
            'status' => $status,
            'scheduled_at' => $status === 'APPROVED' ? now()->addDay() : now(),
            'ends_at' => $status === 'APPROVED' ? now()->addDay()->setHour(14) : null,
        ]);
        $barangay = Barangay::create(['name' => 'Synthetic area', 'code' => 'EXPORT']);
        $assignedCount = $status === 'CLOSED' ? $recipientCount - 1 : $recipientCount;
        foreach (range(1, $recipientCount + 1) as $index) {
            $senior = SeniorCitizen::create([
                'barangay_id' => $barangay->id, 'first_name' => 'Synthetic '.$index, 'last_name' => 'Recipient',
                'birth_date' => '1948-01-01', 'sex' => 'FEMALE', 'address' => 'Synthetic address',
                'status' => 'VERIFIED', 'osca_id_number' => sprintf('00-%04d', $index),
            ]);
            $entry = $senior->benefitEntitlements()->create([
                'program_id' => $program->id, 'benefit_schedule_id' => $index <= $assignedCount ? $schedule->id : null,
                'period_key' => '2026', 'eligibility_on' => today(), 'amount' => 500, 'status' => 'PENDING', 'rule_snapshot' => [],
            ]);
            if ($index === $recipientCount && $status === 'CLOSED') {
                $schedule->recipients()->create(['benefit_entitlement_id' => $entry->id, 'outcome' => 'UNCLAIMED']);
            }
        }
        $pdfUrl = route('payout-schedules.recipients.export', [$schedule, 'pdf']);
        $xlsxUrl = route('payout-schedules.recipients.export', [$schedule, 'xlsx']);

        $page = $this->get(route('payout-schedules.manage', $schedule))->assertOk()->assertSee($pdfUrl)->assertSee($xlsxUrl);
        if ($status === 'CLOSED') {
            $page->assertSeeInOrder(['OSCA ID', 'Senior Citizen Name', 'Barangay', 'Benefit Amount', 'Claim Status', 'Claimed By', 'Claim Date', 'Action'])
                ->assertDontSee('Update Status');
        }
        $filename = 'December Assistance Program (60-89) - '.($status === 'APPROVED' ? '2026-12-19 8-00 AM to 2-00 PM' : '2026-12-18 8-00 AM');
        $pdf = $this->get($pdfUrl)->assertDownload($filename.'.pdf')->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        preg_match('/\/Type \/Pages\s+\/Kids\s*\[[^\]]*\]\s*\/Count\s+(\d+)/s', $pdf->getContent(), $matches);
        $this->assertGreaterThanOrEqual((int) ceil($recipientCount / 35), (int) ($matches[1] ?? 0));

        $xlsx = $this->get($xlsxUrl)->assertDownload($filename.'.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'payout-xlsx-');
        try {
            file_put_contents($path, $xlsx->streamedContent());
            $book = IOFactory::createReader('Xlsx')->load($path);
            $sheet = $book->getSheetByName('Records');
            $lastRow = $recipientCount + 1;
            $this->assertSame($lastRow, $sheet->getHighestDataRow());
            $this->assertSame(sprintf('00-%04d', $recipientCount), $sheet->getCell('A'.$lastRow)->getValue());
            $this->assertSame('PHP 500.00', $sheet->getCell('E'.$lastRow)->getFormattedValue());
            $this->assertSame($outcome, $sheet->getCell('F'.$lastRow)->getValue());
            $this->assertSame('Signature', $sheet->getCell('I1')->getValue());
            $this->assertSame('Encoding timestamp', $sheet->getCell('L1')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    private function schedule(Program $program): BenefitSchedule
    {
        return BenefitSchedule::create([
            'program_id' => $program->id, 'reference_number' => 'SCH-SYNTHETIC-REVIEW', 'period_key' => '2026',
            'eligibility_on' => today(), 'scheduled_at' => now(), 'location' => 'Synthetic venue', 'barangay_ids' => [],
            'rule_snapshot' => [...$program->benefit_rules, 'government_level' => $program->government_level],
            'amount' => '500', 'available_funds' => '10000', 'created_by' => auth()->id(),
        ]);
    }
}
