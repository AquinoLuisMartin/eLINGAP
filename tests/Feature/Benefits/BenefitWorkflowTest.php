<?php

namespace Tests\Feature\Benefits;

use App\Enums\BenefitStatus;
use App\Enums\SmsStatus;
use App\Jobs\Benefits\PrepareBenefitRecipients;
use App\Jobs\Sms\SendSmsJob;
use App\Livewire\Administration\Dashboard;
use App\Livewire\Benefits\EditProgram;
use App\Livewire\Benefits\EntitlementReport;
use App\Livewire\Benefits\Programs;
use App\Livewire\Benefits\SchedulePanel;
use App\Livewire\Benefits\SeniorRecord;
use App\Livewire\Benefits\Workspace;
use App\Livewire\Payouts\Details;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitPayment;
use App\Models\BenefitSchedule;
use App\Models\PayoutSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\SmsMessage;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\Benefits\BenefitAssignment;
use App\Services\Benefits\BenefitEligibility;
use App\Services\Benefits\BenefitPayments;
use App\Services\Benefits\BenefitScheduling;
use App\Services\Benefits\BenefitSms;
use App\Services\Benefits\SeniorEligibilityRecord;
use App\Services\Reports\AdminDashboardReport;
use App\Services\SeniorCitizens\IdAssets;
use App\Services\Sms\SmsGateway;
use Database\Seeders\BenefitProgramSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class BenefitWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiple_programs_can_be_assigned_and_repeated_assignment_is_idempotent(): void
    {
        $senior = $this->senior();
        $program = $this->program('december-assistance');
        $other = $this->program('local-social-pension');
        $service = app(BenefitAssignment::class);
        $assignment = $service->assign($senior, $program);
        $this->assertSame($assignment->id, $service->assign($senior, $program)->id);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $other->id)->call('reviewAssignment')->assertHasErrors('programId');

        $service->assign($senior, $other);
        $this->assertEqualsCanonicalizing([$program->id, $other->id], $senior->activeAssignments()->pluck('program_id')->all());
        $this->assertDatabaseCount('beneficiaries', 2);
    }

    public function test_staff_see_all_existing_programs_and_require_documents_for_national_pension(): void
    {
        $senior = $this->senior();
        $first = $this->program('december-assistance');
        $second = $this->program('local-social-pension');
        foreach ([$first, $second] as $program) {
            $senior->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        }
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->assertSee($first->name)->assertSee($second->name);
        $component->set('programId', (string) $this->program('national-social-pension')->id)
            ->call('reviewAssignment')->assertHasErrors('document');
        $this->assertSame(2, $senior->activeAssignments()->count());
    }

    public function test_recipient_preparation_includes_eligible_seniors_assigned_to_another_program(): void
    {
        $assigned = $this->senior();
        $available = $this->senior();
        app(BenefitAssignment::class)->assign($assigned, $this->program('local-social-pension'));

        $schedule = $this->schedule();

        $this->assertEqualsCanonicalizing([$assigned->id, $available->id], $schedule->entitlements()->pluck('senior_citizen_id')->all());
        $this->assertSame(1, $assigned->activeAssignments()->count());
    }

    public function test_admin_cannot_resolve_active_program_assignments(): void
    {
        $senior = $this->senior();
        $program = $this->program('december-assistance');
        $senior->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $program->id)->call('reviewAssignment')->assertForbidden();

        $this->assertSame([$program->id], $senior->activeAssignments()->pluck('program_id')->all());
    }

    public function test_assignment_selection_is_required_before_opening_confirmation(): void
    {
        $senior = $this->senior();

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->call('reviewAssignment')
            ->assertHasErrors(['programId' => 'required'])->assertSee('Select a manual program before saving.')
            ->assertSet('assignmentReview', null)->assertDontSee('Confirm Program Assignment');

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_assignment_confirmation_can_be_cancelled_without_writes(): void
    {
        $senior = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $program = $this->program(Program::OCTOBER);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $program->id)->call('reviewAssignment')
            ->assertHasNoErrors()->assertSee('Confirm Program Assignment')->assertSee($program->name);
        $this->assertDatabaseCount('beneficiaries', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'beneficiary.enrolled']);

        $component->call('cancelAssignmentReview')->assertSet('assignmentReview', null)
            ->assertDontSee('Confirm Program Assignment')->call('confirmAssignment')->assertStatus(422);

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_assignment_cannot_be_saved_without_confirmation(): void
    {
        $senior = $this->senior();
        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $this->program('december-assistance')->id)
            ->call('confirmAssignment')->assertStatus(422);

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_changing_the_selected_program_invalidates_confirmation(): void
    {
        $senior = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $this->program(Program::OCTOBER)->id)->call('reviewAssignment');
        $component->set('programId', (string) $this->program('local-social-pension')->id)
            ->assertSet('assignmentReview', null)->assertDontSee('Confirm Program Assignment')
            ->call('confirmAssignment')->assertStatus(422);

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_program_status_is_rechecked_when_confirming_assignment(): void
    {
        $senior = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $program = $this->program(Program::OCTOBER);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $program->id)->call('reviewAssignment');
        $program->update(['status' => 'INACTIVE']);

        $component->call('confirmAssignment')->assertStatus(422);

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    #[TestWith(['missing'])]
    #[TestWith(['inactive'])]
    public function test_invalid_programs_do_not_open_assignment_confirmation(string $case): void
    {
        $senior = $this->senior();
        $program = $this->program('december-assistance');
        $program->update(['status' => 'INACTIVE']);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) ($case === 'missing' ? 999999 : $program->id))->call('reviewAssignment')
            ->assertHasErrors('programId')->assertSet('assignmentReview', null)->assertDontSee('Confirm Program Assignment');

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_assignment_confirmation_snapshot_cannot_be_changed_by_the_client(): void
    {
        $senior = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $this->program(Program::OCTOBER)->id)->call('reviewAssignment');

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('assignmentReview.program_id', $this->program('local-social-pension')->id);
    }

    public function test_confirming_assignment_rechecks_staff_permission(): void
    {
        $senior = $this->senior();
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $this->program('december-assistance')->id)->call('reviewAssignment');
        $this->actingAs(User::factory()->admin()->create());

        $component->call('confirmAssignment')->assertForbidden();

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
    }

    public function test_verification_and_id_are_both_required_without_separate_enrollment(): void
    {
        Storage::fake('local');
        $senior = $this->senior(['status' => 'PENDING', 'verified_at' => null, 'id_generated_at' => null]);
        $records = app(SeniorEligibilityRecord::class);
        $records->verify($senior, true);
        $this->assertNotNull(app(BenefitEligibility::class)->reason($senior->fresh(), [], today()));
        $this->idPhoto($senior);
        $records->issueId($senior->fresh());
        $this->assertNull(app(BenefitEligibility::class)->reason($senior->fresh(), [], today()));
        $this->assertDatabaseCount('applications', 0);
        $this->assertEqualsCanonicalizing(['december-assistance', Program::LOCAL_PENSION], $senior->activeAssignments()->with('program')->get()->pluck('program.benefit_code')->all());
        $this->assertDatabaseCount('benefit_payments', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'senior_citizen.id_generated', 'auditable_id' => $senior->id]);
    }

    public function test_production_automatically_assigns_age_100_programs_without_enrolling_other_manual_programs(): void
    {
        $this->app->instance('env', 'production');
        Storage::fake('local');
        Program::create([
            'name' => 'Synthetic additional program', 'agency' => 'OSCA', 'status' => 'ACTIVE',
            'benefit_rules' => ['enrolled_only' => false],
        ]);
        $records = app(SeniorEligibilityRecord::class);
        $seniors = collect([80, 90, 100])->mapWithKeys(fn ($age) => [
            $age => $this->senior(['birth_date' => today()->subYearsNoOverflow($age), 'id_generated_at' => null]),
        ]);

        foreach ($seniors as $senior) {
            $this->idPhoto($senior);
            $records->issueId($senior);
        }
        $this->artisan('benefits:sync-assignments')->expectsOutput('0 automatic program assignments saved.')->assertSuccessful();
        $this->artisan('benefits:sync-centenarians')->expectsOutput('0 new centenarian entitlements and 0 program assignments saved.')->assertSuccessful();

        foreach ($seniors as $age => $senior) {
            $expected = match ($age) {
                80 => ['december-assistance', Program::LOCAL_PENSION],
                100 => ['december-assistance-100', Program::EXPANDED_CENTENARIANS, Program::LOCAL_PENSION],
                default => [Program::LOCAL_PENSION],
            };
            $this->assertEqualsCanonicalizing($expected, $senior->activeAssignments()->with('program')->get()->pluck('program.benefit_code')->all());
        }

        $this->assertSame('AGE-100', $this->program(Program::EXPANDED_CENTENARIANS)->benefitEntitlements()->sole()->period_key);
        Livewire::test(SeniorRecord::class, ['seniorId' => $seniors[100]->id])
            ->assertSeeHtml('<li>December Assistance Program (100)</li>')
            ->assertSeeHtml('<li>Expanded Centenarian Program</li>');
        $this->assertDatabaseEmpty('benefit_payments');
        $assignment = app(BenefitAssignment::class)->assign($seniors[90], $this->program('december-assistance-90'));
        $this->assertSame(auth()->id(), $assignment->assigned_by);
    }

    #[TestWith([0])]
    #[TestWith([18])]
    public function test_new_age_60_registrations_qualify_for_december_assistance_on_the_local_id_issuance_date(int $hour): void
    {
        $this->travelTo(now()->setTime($hour, 30));
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $barangay = Barangay::create(['name' => 'Synthetic Barangay', 'code' => 'T0']);
        $response = $this->post(route('senior-citizens.store'), [
            'requirements_status' => 'CHECKED', 'requirements_checks' => ['identity' => true, 'residency' => true, 'authorization' => false],
            'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Applicant',
            'birth_date' => '1966-12-10', 'sex' => 'FEMALE', 'address' => 'Synthetic address',
            'contact_number' => '09171234567',
        ])->assertSessionHasNoErrors();
        $senior = SeniorCitizen::sole();
        $response->assertRedirect(route('senior-id.show', $senior));
        $this->assertDatabaseEmpty('beneficiaries');
        $this->app->instance('env', 'production');

        app(SeniorEligibilityRecord::class)->issueId($senior);

        $senior->refresh();
        $this->assertSame('2026-12-10', $senior->verified_at->toDateString());
        $this->assertSame('2026-12-10', $senior->id_generated_at->toDateString());
        $this->assertSame('ACTIVE', $senior->beneficiaries()
            ->whereRelation('program', 'benefit_code', 'december-assistance')->sole()->status);
    }

    public function test_production_sync_assigns_both_centennial_programs_to_previously_issued_seniors(): void
    {
        $this->app->instance('env', 'production');
        $already100 = $this->senior(['birth_date' => '1926-06-01']);
        $turning100 = $this->senior(['birth_date' => '1926-12-11']);
        $withoutId = $this->senior(['birth_date' => '1926-06-01', 'id_generated_at' => null]);
        $programIds = Program::whereIn('benefit_code', ['december-assistance-100', Program::EXPANDED_CENTENARIANS])->pluck('id')->all();

        $this->artisan('benefits:sync-assignments')->assertSuccessful();
        $this->assertEqualsCanonicalizing($programIds, $already100->activeAssignments()->whereIn('program_id', $programIds)->pluck('program_id')->all());
        $this->assertFalse($turning100->activeAssignments()->whereIn('program_id', $programIds)->exists());
        $this->assertFalse($withoutId->activeAssignments()->exists());

        $this->travel(1)->day();
        $this->artisan('benefits:sync-assignments')->assertSuccessful();
        $this->assertEqualsCanonicalizing($programIds, $turning100->activeAssignments()->whereIn('program_id', $programIds)->pluck('program_id')->all());
        $this->artisan('benefits:sync-assignments')->expectsOutput('0 automatic program assignments saved.')->assertSuccessful();
        $this->assertDatabaseEmpty('benefit_payments');
    }

    public function test_age_program_backfill_populates_the_masterlist_without_changing_existing_assignments(): void
    {
        $this->app->instance('env', 'production');
        $newSenior = $this->senior(['birth_date' => '1966-12-10']);
        $centenarian = $this->senior(['birth_date' => '1926-06-01']);
        $withoutId = $this->senior(['id_generated_at' => null]);
        $outsideTier = $this->senior(['birth_date' => '1936-06-01']);
        $december = $this->program('december-assistance');
        $existing = $outsideTier->beneficiaries()->create([
            'program_id' => $december->id, 'enrolled_on' => today()->subYear(), 'status' => 'ACTIVE', 'assigned_by' => auth()->id(),
        ]);
        $inactive = $this->senior()->beneficiaries()->create([
            'program_id' => $december->id, 'enrolled_on' => today()->subYear(), 'status' => 'INACTIVE',
        ]);
        $inactiveCentenarian = $this->senior(['birth_date' => '1926-06-01']);
        $inactiveMilestone = $inactiveCentenarian->beneficiaries()->create([
            'program_id' => $this->program(Program::EXPANDED_CENTENARIANS)->id,
            'enrolled_on' => today()->subMonth(), 'status' => 'INACTIVE',
        ]);
        $december100 = $this->program('december-assistance-100');
        $inactiveCentenarian->beneficiaries()->create([
            'program_id' => $december100->id, 'enrolled_on' => today()->subMonth(), 'status' => 'INACTIVE',
        ]);
        $centenarianSearch = route('senior-citizens.index', ['search' => $centenarian->osca_id_number, 'search_by' => 'osca_id']);
        $this->get($centenarianSearch)->assertSee('None assigned');

        $migration = require database_path('migrations/2026_12_14_122442_backfill_automatic_age_program_assignments.php');
        $migration->up();
        $migration->up();

        $this->assertSame([$december->id], $newSenior->activeAssignments()->pluck('program_id')->all());
        $this->get($centenarianSearch)->assertSee($december100->name)
            ->assertSee('Expanded Centenarian Program')->assertDontSee('None assigned');
        $this->get(route('senior-citizens.index', ['program_id' => $december100->id]))
            ->assertViewHas('seniorCitizens', fn ($rows) => $rows->modelKeys() === [$centenarian->id]);
        $this->assertSame([$existing->id], $outsideTier->activeAssignments()->get()->modelKeys());
        $this->assertSame('INACTIVE', $inactive->fresh()->status);
        $this->assertSame('INACTIVE', $inactiveMilestone->fresh()->status);
        $this->assertFalse($withoutId->beneficiaries()->exists());
        $entitlement = BenefitEntitlement::sole();
        $this->assertSame($centenarian->id, $entitlement->senior_citizen_id);
        $this->assertSame('AGE-100', $entitlement->period_key);
        $this->assertDatabaseEmpty('benefit_payments');
    }

    public function test_generated_osca_ids_use_the_issuance_year_and_database_sequence(): void
    {
        Storage::fake('local');
        $first = $this->senior(['osca_id_number' => null, 'id_generated_at' => null]);
        $second = $this->senior(['osca_id_number' => null, 'id_generated_at' => null]);
        $records = app(SeniorEligibilityRecord::class);
        $this->idPhoto($first);
        $this->idPhoto($second);
        $records->issueId($first);
        $records->issueId($second);

        $this->assertMatchesRegularExpression('/^26-\d{4,}$/', $first->fresh()->osca_id_number);
        $firstSequence = (int) explode('-', $first->fresh()->osca_id_number)[1];
        $this->assertSame($firstSequence + 1, (int) explode('-', $second->fresh()->osca_id_number)[1]);
        $this->assertStringStartsWith('26-', $second->fresh()->osca_id_number);
        $this->assertDatabaseCount('osca_id_numbers', 2);

        $this->travelTo(now()->setDate(2027, 1, 1));
        $third = $this->senior(['osca_id_number' => null, 'id_generated_at' => null]);
        $this->idPhoto($third);
        $records->issueId($third);
        $this->assertStringStartsWith('27-', $third->fresh()->osca_id_number);
        $this->assertSame($firstSequence + 2, (int) explode('-', $third->fresh()->osca_id_number)[1]);
    }

    public function test_generated_osca_ids_skip_existing_numbers_and_do_not_change_existing_ids(): void
    {
        Storage::fake('local');
        $reserved = DB::table('osca_id_numbers')->insertGetId(['issued_year' => 2026, 'created_at' => now()]);
        $existingNumber = sprintf('26-%04d', $reserved + 1);
        $existing = $this->senior(['osca_id_number' => $existingNumber, 'id_generated_at' => null]);
        $new = $this->senior(['osca_id_number' => null, 'id_generated_at' => null]);
        $records = app(SeniorEligibilityRecord::class);
        $this->idPhoto($existing);
        $this->idPhoto($new);
        $records->issueId($existing);
        $records->issueId($new);

        $this->assertSame($existingNumber, $existing->fresh()->osca_id_number);
        $this->assertSame(sprintf('26-%04d', $reserved + 2), $new->fresh()->osca_id_number);
        Livewire::test(SeniorRecord::class, ['seniorId' => $new->id])->call('issueId')->assertStatus(409);
        $this->assertDatabaseCount('osca_id_numbers', 3);
    }

    #[TestWith(['26-9999'])]
    #[TestWith([null])]
    public function test_profile_updates_cannot_replace_or_clear_the_database_assigned_id(?string $number): void
    {
        $senior = $this->senior(['osca_id_number' => '26-0001']);
        $this->put(route('senior-citizens.update', $senior), [
            'barangay_id' => $senior->barangay_id, 'first_name' => $senior->first_name, 'last_name' => $senior->last_name,
            'birth_date' => $senior->birth_date->toDateString(), 'sex' => $senior->sex,
            'address' => $senior->address, 'contact_number' => $senior->contact_number, 'osca_id_number' => $number,
        ])->assertSessionHasErrors('osca_id_number');

        $this->assertSame('26-0001', $senior->fresh()->osca_id_number);
        $this->assertNotNull($senior->fresh()->id_generated_at);
    }

    public function test_december_base_program_uses_age_range_and_requires_issued_id(): void
    {
        $this->senior(['birth_date' => '1925-01-01', 'verified_at' => '2026-06-30 23:59:00', 'id_generated_at' => '2026-07-01']);
        $eligible = $this->senior(['verified_at' => '2026-07-01', 'id_generated_at' => '2026-07-01']);
        $this->senior(['id_generated_at' => null]);
        $schedule = $this->schedule('december-assistance');
        $this->assertSame([$eligible->id], $schedule->entitlements()->pluck('senior_citizen_id')->all());
        $this->assertSame('500.00', $schedule->entitlements()->sole()->amount);
    }

    public function test_milestone_catchup_preserves_claim_history_across_sequential_program_assignments(): void
    {
        $this->senior(['birth_date' => '1926-06-01', 'verified_at' => '2026-10-01', 'id_generated_at' => '2026-10-01']);
        foreach (['december-assistance-100' => '2026', 'national-milestones' => 'MILESTONES', 'provincial-centenarian' => 'MILESTONES'] as $code => $period) {
            $schedule = $this->schedule($code, ['period_key' => $period, 'available_funds' => '200000']);
            $entry = $schedule->entitlements()->sole();
            $this->publishAndStart($schedule);
            app(BenefitPayments::class)->claim($entry->fresh(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true, 'external_reference' => 'SYNTHETIC-RECEIPT', 'groceries_received' => true]);
            $repeat = $this->schedule($code, ['period_key' => $period]);
            $this->assertSame(0, $repeat->entitlements()->count());
            $entry->seniorCitizen->activeAssignments()->update(['status' => 'INACTIVE']);
        }
        $this->assertDatabaseCount('benefit_payments', 3);
        $this->assertSame('100000.00', BenefitPayment::whereHas('entitlement.program', fn ($q) => $q->where('benefit_code', 'national-milestones'))->sole()->amount);
    }

    public function test_centenarians_become_eligible_on_each_milestone_birthday_and_keep_their_existing_program(): void
    {
        $program = $this->program(Program::EXPANDED_CENTENARIANS);
        $rules = $program->benefit_rules;
        $rules['milestones'][60] = 10000;
        $rules['claim_window_months'] = 18;
        $program->update(['benefit_rules' => $rules]);
        $this->senior(['birth_date' => today()->subYears(60)]);
        $this->senior(['birth_date' => today()->subYears(81)]);
        $pension = $this->program(Program::LOCAL_PENSION);
        $seniors = collect([80, 85, 90, 95, 100])->mapWithKeys(fn ($age) => [
            $age => $this->senior(['birth_date' => today()->subYears($age)->addDay()->toDateString()]),
        ]);
        $senior = $seniors[80];
        app(BenefitAssignment::class)->assign($senior, $pension);
        $inactive = $this->senior(['birth_date' => '1941-12-11', 'status' => 'TRANSFERRED']);
        $deceased = $this->senior(['birth_date' => '1941-12-11', 'status' => 'DECEASED', 'died_on' => today()]);
        $legacySenior = $this->senior(['birth_date' => '1941-12-01']);
        $legacy = PayoutSchedule::create(['program_id' => $program->id, 'reference_number' => 'LEGACY-MILESTONE', 'scheduled_on' => today(), 'status' => 'COMPLETED', 'amount' => 10000, 'created_by' => auth()->id()]);
        $legacy->payouts()->create(['senior_citizen_id' => $legacySenior->id, 'status' => 'RELEASED', 'amount' => 10000, 'released_at' => now()]);

        $this->artisan('benefits:sync-centenarians')->assertSuccessful();
        $this->assertDatabaseCount('benefit_entitlements', 0);
        $this->assertSame(0, $program->beneficiaries()->count());
        $this->travel(1)->day();
        $this->get(route('reports.workspace', ['type' => 'beneficiaries', 'program_id' => $program->id, 'barangay_id' => $senior->barangay_id]))
            ->assertOk()->assertSee('Eligible beneficiaries')->assertSee($senior->osca_id_number)->assertDontSee($seniors[85]->osca_id_number);
        $this->get(route('reports.workspace', ['type' => 'beneficiaries']))->assertOk()->assertSee('Eligible beneficiaries');
        $seniors[85]->benefitEntitlements()->create([
            'program_id' => $program->id, 'period_key' => 'AGE-85', 'milestone_age' => 85, 'status' => 'PENDING',
            'eligibility_on' => today(), 'amount' => 10000, 'rule_snapshot' => $program->benefit_rules,
        ]);
        $previous = $seniors[95]->beneficiaries()->create([
            'program_id' => $program->id, 'status' => 'INACTIVE', 'enrolled_on' => today()->subDay(),
        ]);
        $this->artisan('benefits:sync-centenarians')->assertSuccessful();
        $this->artisan('benefits:sync-centenarians')->assertSuccessful();
        $this->assertSame(5, $program->beneficiaries()->where('status', 'ACTIVE')->count());
        $this->assertSame('ACTIVE', $previous->fresh()->status);
        $this->assertSame(['AGE-80', 'AGE-85', 'AGE-90', 'AGE-95', 'AGE-100'], $program->benefitEntitlements()->orderBy('senior_citizen_id')->pluck('period_key')->all());
        $this->get(route('senior-citizens.index'))->assertOk()->assertSeeInOrder(['Expanded Centenarian Program', 'Localized Social Pension'])
            ->assertDontSee('Expanded Centenarian Program &middot; Age', false)->assertDontSee('Program selection required');
        $this->get(route('senior-citizens.index', ['program_id' => $program->id]))->assertOk()
            ->assertViewHas('seniorCitizens', fn ($records) => $records->total() === 5)
            ->assertDontSee($inactive->osca_id_number)->assertDontSee($deceased->osca_id_number)->assertDontSee($legacySenior->osca_id_number);
        $this->get(route('senior-citizens.index', ['program_id' => $pension->id]))->assertOk()
            ->assertSee($senior->osca_id_number);
        $this->get(route('reports.workspace', ['type' => 'beneficiaries', 'program_id' => $pension->id]))
            ->assertOk()->assertSee($senior->osca_id_number);

        $schedule = $this->schedule(Program::EXPANDED_CENTENARIANS, ['period_key' => 'MILESTONES', 'barangay_ids' => [$senior->barangay_id]]);
        $entry = $schedule->entitlements()->sole();
        $this->publishAndStart($schedule);
        app(BenefitPayments::class)->claim($entry->fresh(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        $this->assertEqualsCanonicalizing([$pension->id, $program->id], $senior->activeAssignments()->pluck('program_id')->all());
        $this->assertSame(1, $this->schedule(Program::LOCAL_PENSION, ['period_key' => '2026-H2', 'barangay_ids' => [$senior->barangay_id]])->entitlements()->count());
        $this->assertSame(0, $this->schedule(Program::EXPANDED_CENTENARIANS, ['period_key' => 'MILESTONES', 'barangay_ids' => [$senior->barangay_id]])->entitlements()->count());
        $this->travel(5)->years();
        $this->artisan('benefits:sync-centenarians')->assertSuccessful();
        $this->assertDatabaseHas('benefit_entitlements', ['senior_citizen_id' => $senior->id, 'program_id' => $program->id, 'period_key' => 'AGE-85', 'status' => 'PENDING']);
        $this->assertSame(1, $senior->beneficiaries()->where('program_id', $program->id)->count());
        $senior->update(['status' => 'TRANSFERRED']);
        $this->artisan('benefits:sync-centenarians')->assertSuccessful();
        $this->assertSame(0, $this->schedule(Program::EXPANDED_CENTENARIANS, ['period_key' => 'MILESTONES', 'barangay_ids' => [$senior->barangay_id]])->entitlements()->count());
        $this->assertDatabaseHas('benefit_payments', ['benefit_entitlement_id' => $entry->id]);
        $this->assertDatabaseHas('benefit_entitlements', ['id' => $entry->id, 'status' => 'CLAIMED']);
    }

    public function test_automatic_december_tiers_and_manual_program_documents_use_existing_senior_records(): void
    {
        Storage::fake('local');
        $seniors = collect([60, 89, 90, 91, 99, 100, 101])->mapWithKeys(fn ($age) => [
            $age => $this->senior(['birth_date' => today()->subYearsNoOverflow($age)->toDateString()]),
        ]);
        $senior = $seniors[90];
        $this->artisan('benefits:sync-assignments')->assertSuccessful();
        $this->artisan('benefits:sync-assignments')->expectsOutput('0 automatic program assignments saved.')->assertSuccessful();
        foreach ([60 => 'december-assistance', 89 => 'december-assistance', 90 => 'december-assistance-90', 100 => 'december-assistance-100'] as $age => $code) {
            $this->assertTrue($seniors[$age]->activeAssignments()->whereRelation('program', 'benefit_code', $code)->exists());
        }
        foreach ([91, 99, 101] as $age) {
            $this->assertFalse($seniors[$age]->activeAssignments()->whereHas('program', fn ($programs) => $programs->whereIn('benefit_code', Program::DECEMBER_PROGRAMS))->exists());
        }
        $this->assertTrue($seniors[100]->activeAssignments()->whereRelation('program', 'benefit_code', Program::PROVINCIAL_CENTENARIAN)->exists());
        $this->assertDatabaseCount('benefit_payments', 0);
        $payout = $this->schedule('december-assistance-100', ['period_key' => '2026', 'amount' => '1']);
        $this->assertSame($seniors[100]->id, $payout->entitlements()->sole()->senior_citizen_id);
        $this->assertSame('10000.00', $payout->entitlements()->sole()->amount);
        $senior->benefitEntitlements()->create([
            'program_id' => $this->program('december-assistance')->id, 'period_key' => '2026', 'status' => 'CLAIMED',
            'eligibility_on' => today(), 'amount' => 500, 'rule_snapshot' => [],
        ]);
        $this->assertSame(0, $this->schedule('december-assistance-90', ['period_key' => '2026'])->entitlements()->count());

        $this->travelBack();
        $senior->forceFill(['verified_at' => now(), 'id_generated_at' => now()])->save();
        $tss = $this->program(Program::TSS);
        $october = $this->program(Program::OCTOBER);
        $national = $this->program(Program::NATIONAL_PENSION);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->assertDontSee('Senior Classifications')
            ->set('programId', (string) $october->id)->assertSee('Senior Classifications')->call('reviewAssignment')->assertHasErrors('programId')
            ->set('classifications.is_indigent', true)->call('reviewClassifications')->call('saveClassifications')
            ->call('reviewAssignment')->assertHasNoErrors()->call('confirmAssignment');
        $component->set('programId', (string) $tss->id)->assertSee('Medical abstract or medical certificate')->call('reviewAssignment')->assertHasErrors('document')
            ->set('document', UploadedFile::fake()->createWithContent('medical.pdf', "%PDF-1.4\nSynthetic medical proof")->mimeType('application/pdf'))
            ->call('reviewAssignment')->assertHasNoErrors('document')->assertHasErrors('hospitalized')->set('hospitalized', true)
            ->call('reviewAssignment')->assertHasNoErrors()->call('confirmAssignment')->assertHasNoErrors();
        $component->set('programId', (string) $national->id)->call('reviewAssignment')->assertHasErrors('document')
            ->set('document', UploadedFile::fake()->createWithContent('pension.pdf', "%PDF-1.4\nSynthetic pension proof")->mimeType('application/pdf'))
            ->call('reviewAssignment')->assertHasNoErrors()->call('confirmAssignment')->assertHasNoErrors();

        $this->assertDatabaseHas('senior_citizen_documents', ['senior_citizen_id' => $senior->id, 'document_type' => 'TSS_MEDICAL']);
        $this->assertDatabaseHas('senior_citizen_documents', ['senior_citizen_id' => $senior->id, 'document_type' => 'NATIONAL_PENSION_SUPPORT']);
        $this->assertEqualsCanonicalizing(['december-assistance-90', Program::EXPANDED_CENTENARIANS, Program::OCTOBER, Program::TSS, Program::NATIONAL_PENSION],
            $senior->activeAssignments()->with('program')->get()->pluck('program.benefit_code')->all());
        $this->assertDatabaseCount('benefit_payments', 0);
    }

    #[TestWith([90, 5000])]
    #[TestWith([100, 10000])]
    public function test_lgu_merge_revalidates_assignments_and_preserves_recorded_claims(int $age, int $amount): void
    {
        $eligible = $this->senior(['birth_date' => (2026 - $age).'-01-01']);
        $tooYoung = $this->senior();
        $target = $this->program('december-assistance-'.$age);
        $legacyName = "LGU Age {$age} Cash Gift";
        $source = DB::table('programs')->insertGetId(['name' => $legacyName, 'agency' => 'Synthetic', 'benefit_code' => 'lgu-age-'.$age, 'status' => 'ACTIVE']);
        $eligible->beneficiaries()->create(['program_id' => $source, 'status' => 'ACTIVE', 'enrolled_on' => '2026-01-03']);
        $assignment = $eligible->beneficiaries()->create(['program_id' => $target->id, 'status' => 'ACTIVE', 'enrolled_on' => '2026-10-01']);
        $invalidAssignment = $tooYoung->beneficiaries()->create(['program_id' => $source, 'status' => 'ACTIVE', 'enrolled_on' => today()]);
        $sourceApplication = DB::table('applications')->insertGetId(['senior_citizen_id' => $eligible->id, 'program_id' => $source, 'application_number' => 'SYN-OLD', 'applied_on' => today()]);
        $targetApplication = DB::table('applications')->insertGetId(['senior_citizen_id' => $eligible->id, 'program_id' => $target->id, 'application_number' => 'SYN-NEW', 'applied_on' => today()]);
        DB::table('application_status_histories')->insert(['application_id' => $sourceApplication, 'to_status' => 'APPROVED']);
        $schedule = BenefitSchedule::create([
            'program_id' => $source, 'reference_number' => 'SYN-OLD-LGU', 'period_key' => 'MILESTONES', 'eligibility_on' => '2026-10-01',
            'scheduled_at' => '2026-10-01 09:00:00', 'location' => 'Synthetic venue', 'barangay_ids' => [],
            'rule_snapshot' => ['program_name' => $legacyName, 'cadence' => 'MILESTONE', 'milestones' => [$age => $amount]],
            'available_funds' => $amount, 'status' => 'CLOSED', 'created_by' => auth()->id(), 'batch_name' => 'Synthetic '.$legacyName,
        ]);
        $entry = $eligible->benefitEntitlements()->create([
            'program_id' => $source, 'benefit_schedule_id' => $schedule->id, 'period_key' => 'AGE-'.$age, 'milestone_age' => $age,
            'amount' => $amount, 'status' => 'CLAIMED', 'eligibility_on' => '2026-10-01', 'rule_snapshot' => ['program_name' => $legacyName],
        ]);
        $duplicate = $eligible->benefitEntitlements()->create([
            'program_id' => $target->id, 'period_key' => 'AGE-'.$age, 'milestone_age' => $age,
            'amount' => $amount, 'status' => 'UNCLAIMED', 'eligibility_on' => '2026-10-01', 'rule_snapshot' => [],
        ]);
        $payment = $entry->payments()->create([
            'benefit_schedule_id' => $schedule->id, 'reference_number' => 'SYN-OLD-PAY', 'amount' => $amount,
            'claimant_type' => 'SELF', 'recorded_by' => auth()->id(), 'paid_at' => '2026-10-01 09:00:00',
        ]);
        DB::table('sms_templates')->insert(['name' => $target->name, 'program_id' => $target->id, 'body' => 'Synthetic current text']);
        $template = DB::table('sms_templates')->insertGetId(['name' => $legacyName, 'program_id' => $source, 'body' => $legacyName]);
        DB::table('sms_messages')->insert(['sms_template_id' => $template, 'benefit_entitlement_id' => $entry->id, 'recipient_number' => '+639000000000', 'message' => $legacyName]);

        $migration = require database_path('migrations/2026_11_29_142157_merge_lgu_cash_gifts_into_december_programs.php');
        DB::transaction(function () use ($migration): void {
            DB::statement('ALTER TABLE benefit_entitlements DISABLE TRIGGER protect_claimed_entitlement');
            DB::statement('ALTER TABLE benefit_schedules DISABLE TRIGGER protect_completed_schedule');
            $migration->up();
            DB::statement('ALTER TABLE benefit_entitlements ENABLE TRIGGER protect_claimed_entitlement');
            DB::statement('ALTER TABLE benefit_schedules ENABLE TRIGGER protect_completed_schedule');
        });

        $this->assertDatabaseMissing('programs', ['id' => $source]);
        $this->assertSame($assignment->id, $eligible->beneficiaries()->sole()->id);
        $this->assertSame('2026-01-03', $assignment->fresh()->enrolled_on->toDateString());
        $this->assertSame('INACTIVE', $invalidAssignment->fresh()->status);
        $this->assertDatabaseHas('application_status_histories', ['application_id' => $targetApplication, 'to_status' => 'APPROVED']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.duplicate_record_merged', 'auditable_id' => $targetApplication]);
        $this->assertSame($target->id, $schedule->fresh()->program_id);
        $this->assertSame('Synthetic '.$target->name, $schedule->fresh()->batch_name);
        $this->assertSame($target->id, $entry->fresh()->program_id);
        $this->assertSame('AGE-'.$age, $entry->fresh()->rule_snapshot['original_period']);
        $this->assertSame('UNCLAIMED', $duplicate->fresh()->status->value);
        $this->assertSame('2026', $entry->fresh()->rule_snapshot['merged_december_year']);
        $this->assertSame($amount.'.00', $payment->fresh()->amount);
        $this->assertDatabaseHas('sms_messages', ['sms_template_id' => $template, 'benefit_entitlement_id' => $entry->id, 'message' => $legacyName]);
        $this->assertSoftDeleted('sms_templates', ['id' => $template, 'program_id' => $target->id]);
        $this->assertSame(0, $this->schedule('december-assistance-'.$age, ['barangay_ids' => [$eligible->barangay_id]])->entitlements()->count());
    }

    public function test_automatic_draft_requires_recipient_amounts_to_publish_without_available_funds(): void
    {
        $this->senior();
        $schedule = $this->schedule('december-assistance', ['available_funds' => '0']);
        $schedule->update(['amount' => null]);
        $schedule->entitlements()->update(['amount' => null]);
        $this->assertDatabaseCount('beneficiaries', 0);
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertDontSee('Check and include')->assertDontSee('Review or exclusion note')->assertDontSee('Needs staff review')
            ->assertDontSee('Include selected')->assertDontSee('Available funds');
        $panel->call('publish')->assertHasErrors('publish');
        $this->assertDatabaseEmpty('beneficiaries');
        $panel->set('amount', '500')->call('fund')->assertHasNoErrors();
        $panel->call('publish')->assertHasNoErrors();
        $this->assertSame('APPROVED', $schedule->fresh()->status);
        $this->assertDatabaseHas('beneficiaries', ['program_id' => $schedule->program_id, 'senior_citizen_id' => $schedule->entitlements()->sole()->senior_citizen_id, 'assigned_by' => auth()->id(), 'status' => 'ACTIVE']);
        $this->assertSame(BenefitStatus::Unclaimed, $schedule->entitlements()->sole()->status);
        $this->assertNull($schedule->entitlements()->sole()->reviewed_at);
    }

    public function test_staff_publish_start_claim_and_close_a_payout_from_the_schedule(): void
    {
        $this->senior();
        $this->senior();
        $outside = $this->senior(['status' => 'TRANSFERRED']);
        $schedule = $this->schedule();
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id]);
        $entries = $schedule->entitlements()->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertDatabaseMissing('benefit_entitlements', ['senior_citizen_id' => $outside->id]);
        $this->assertDatabaseEmpty('beneficiaries');
        $this->assertDatabaseEmpty('benefit_schedule_recipients');

        $panel->call('publish')->assertHasNoErrors()->assertSee('Scheduled');
        $this->assertDatabaseCount('beneficiaries', 2);
        $this->assertDatabaseCount('benefit_schedule_recipients', 2);
        $this->assertDatabaseEmpty('benefit_payments');
        $this->get(route('payouts.home'))->assertRedirect(route('payout-schedules.index'));
        $this->get(route('payout-schedules.index'))->assertSee($schedule->reference_number);
        $this->get(route('payout-schedules.processing'))->assertSee($schedule->reference_number);
        Livewire::test(Details::class)->call('open', 'benefit', $entries[0]->id)->assertViewHas('canClaim', false);

        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('start')->assertHasNoErrors()->assertSee('Ongoing');
        $this->get(route('payout-schedules.processing'))->assertSee($schedule->reference_number);
        Livewire::test(Details::class)->call('open', 'benefit', $entries[0]->id)->call('startClaim')
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $panel->call('reviewFinalization')->call('close')->assertHasErrors('closeConfirmed');
        $panel->set('closeConfirmed', true)->call('close')->assertRedirect(route('payout-schedules.index'));
        $this->get(route('payout-schedules.history'))->assertSee($schedule->reference_number);
        $this->get(route('payout-schedules.processing'))->assertDontSee($schedule->reference_number);
        $this->assertSame(BenefitStatus::Claimed, $entries[0]->fresh()->status);
        $this->assertDatabaseCount('benefit_payments', 1);
        Livewire::test(Details::class)->call('open', 'benefit', $entries[1]->id)->assertViewHas('canClaim', false);

        $draft = BenefitSchedule::where('status', 'DRAFT')->sole();
        Livewire::test(SchedulePanel::class, ['scheduleId' => $draft->id])->call('regenerate')->assertStatus(409);
        $tomorrow = today()->addDay();
        $followUp = Livewire::test(SchedulePanel::class, ['scheduleId' => $draft->id])
            ->assertSee('Pending and unclaimed beneficiaries')->assertSee('Venue not set')->assertDontSee('Refresh eligibility list')
            ->assertViewHas('entries', fn ($rows) => $rows->modelKeys() === [$entries[1]->id]);
        $followUp->call('publish')->assertHasErrors('publish');
        $followUp->call('editSchedule')->assertSet('edit.scheduled_at', '')->assertSet('edit.location', '')
            ->set('edit.location', 'Synthetic follow-up venue')
            ->set('edit.scheduled_at', now()->subHour()->format('Y-m-d\TH:i'))
            ->set('edit.ends_at', now()->addHour()->format('Y-m-d\TH:i'))
            ->call('saveSchedule')->assertHasErrors('edit.scheduled_at');
        $followUp->set('edit.scheduled_at', $tomorrow->copy()->setHour(9)->format('Y-m-d\TH:i'))
            ->set('edit.ends_at', $tomorrow->copy()->setHour(12)->format('Y-m-d\TH:i'))
            ->call('saveSchedule')->assertHasNoErrors()->assertSee('SYNTHETIC FOLLOW-UP VENUE')
            ->call('publish')->assertHasNoErrors()->assertSee('Scheduled');

        $this->travelTo($tomorrow->copy()->setHour(9));
        $followUp->call('start')->assertSee('Ongoing');
        Livewire::test(Details::class)->call('open', 'benefit', $entries[1]->id, $draft->id, false, true)
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->call('confirmClaim')->assertDispatched('payout-claimed');
        $this->assertSame('Unclaimed', $schedule->fresh()->listedEntitlements()->findOrFail($entries[1]->id)->scheduleStatusLabel());
        $this->assertDatabaseHas('benefit_payments', ['benefit_schedule_id' => $draft->id, 'benefit_entitlement_id' => $entries[1]->id]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_approval_checks_every_recipient_across_chunk_boundaries(bool $invalidateLastRecipient): void
    {
        for ($index = 0; $index < 201; $index++) {
            $lastSenior = $this->senior();
        }
        $schedule = $this->schedule('december-assistance', ['available_funds' => '200000']);
        if ($invalidateLastRecipient) {
            $lastSenior->update(['status' => 'DECEASED']);
        }

        if ($invalidateLastRecipient) {
            try {
                app(BenefitScheduling::class)->publish($schedule);
                $this->fail('Approval must reject an ineligible recipient in the second chunk.');
            } catch (ValidationException $exception) {
                $this->assertSame(['The senior record is not verified.'], $exception->errors()['publish']);
            }

            $this->assertSame('DRAFT', $schedule->fresh()->status);
            $this->assertSame(201, $schedule->entitlements()->where('status', 'PENDING')->count());
            $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.schedule_published', 'auditable_id' => $schedule->id]);
        } else {
            app(BenefitScheduling::class)->publish($schedule);

            $this->assertSame('APPROVED', $schedule->fresh()->status);
            $this->assertSame(201, $schedule->entitlements()->where('status', 'UNCLAIMED')->count());
            $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.schedule_published', 'auditable_id' => $schedule->id]);
        }
    }

    public function test_unique_reference_and_payment_confirmation_prevent_double_release(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $entry = $schedule->entitlements()->sole();
        $this->publishAndStart($schedule);
        $modal = $this->claimForm($entry);
        $modal->set('form.receipt_confirmed', false)->call('confirmClaim')->assertHasErrors('form.receipt_confirmed');
        $modal->set('form.receipt_confirmed', true)->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertStringStartsWith('PAY-', BenefitPayment::sole()->reference_number);
        $this->assertSame(BenefitStatus::Claimed, $entry->fresh()->status);
        $modal->call('open', 'benefit', $entry->id)->assertViewHas('canClaim', false);
        $this->assertDatabaseCount('benefit_payments', 1);
    }

    public function test_payment_and_recipient_changes_roll_back_when_the_claim_audit_fails(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $this->publishAndStart($schedule);
        $entry = $schedule->entitlements()->sole();
        Event::listen('eloquent.creating: '.AuditLog::class, function (AuditLog $audit): void {
            if ($audit->action === 'benefit.claimed') {
                throw new RuntimeException('Synthetic audit storage failure');
            }
        });

        try {
            app(BenefitPayments::class)->claim($entry, ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
            $this->fail('The claim must fail when its audit cannot be recorded.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit storage failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('benefit_payments', 0);
        $this->assertSame(BenefitStatus::Unclaimed, $entry->fresh()->status);
        $this->assertNull($entry->fresh()->claimed_at);
        $this->assertDatabaseHas('benefit_schedule_recipients', [
            'benefit_schedule_id' => $schedule->id,
            'benefit_entitlement_id' => $entry->id,
            'outcome' => 'UNCLAIMED',
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.claimed']);
    }

    public function test_unclaimed_rescheduling_preserves_period_amount_and_prior_history(): void
    {
        $this->senior();
        $first = $this->schedule();
        $entry = $first->entitlements()->sole();
        $this->publishAndStart($first);
        app(BenefitScheduling::class)->close($first, true);
        $this->assertSame(BenefitStatus::Unclaimed, $entry->fresh()->status);
        $entry->program->update(['default_amount' => 900]);
        $second = $this->schedule('december-assistance', ['amount' => '900', 'period_key' => '2025']);
        app(BenefitScheduling::class)->reschedule($entry->fresh(), $second);
        $this->assertSame('2026', $entry->fresh()->period_key);
        $this->assertSame('500.00', $entry->fresh()->amount);
        $this->assertSame(BenefitStatus::Pending, $entry->fresh()->status);
        $this->assertNull($entry->fresh()->reviewed_at);
        $this->assertDatabaseHas('benefit_schedule_recipients', ['benefit_schedule_id' => $first->id, 'benefit_entitlement_id' => $entry->id, 'outcome' => 'UNCLAIMED']);
    }

    public function test_refresh_restores_previously_excluded_recipients_who_are_still_eligible(): void
    {
        $senior = $this->senior(['tss_request' => 'Synthetic verified office request', 'tss_verified_at' => now()]);
        $senior->beneficiaries()->create(['program_id' => $this->program(Program::TSS)->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        $schedule = $this->schedule(Program::TSS, ['period_key' => '2026-REQUEST-1', 'amount' => '700']);
        $entry = $schedule->entitlements()->sole();
        $entry->update(['benefit_schedule_id' => null, 'reviewed_at' => now(), 'reviewed_by' => auth()->id(), 'eligibility_on' => today()->subDay()]);
        $schedule->recipients()->create(['benefit_entitlement_id' => $entry->id, 'outcome' => 'EXCLUDED']);
        app(BenefitScheduling::class)->prepare($schedule);
        $this->assertSame(BenefitStatus::Pending, $entry->fresh()->status);
        $this->assertSame($entry->id, $schedule->entitlements()->sole()->id);
        $this->assertNull($entry->fresh()->reviewed_at);
        $this->assertSame($schedule->eligibility_on->toDateString(), $entry->fresh()->eligibility_on->toDateString());
        $this->assertDatabaseEmpty('benefit_schedule_recipients');
        app(BenefitScheduling::class)->publish($schedule);
        $this->assertSame('UNCLAIMED', $schedule->recipients()->sole()->outcome);
    }

    public function test_publishing_rejects_a_prepared_entitlement_with_an_existing_payment(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $entry = $schedule->entitlements()->sole();
        $entry->payments()->create([
            'benefit_schedule_id' => $schedule->id, 'reference_number' => 'SYN-EXISTING-PAYMENT', 'amount' => $entry->amount,
            'claimant_type' => 'SELF', 'recorded_by' => auth()->id(), 'paid_at' => now(),
        ]);

        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('publish')->assertHasErrors('publish')->assertSee('A recipient has already been paid for this benefit.');
        $this->assertSame('DRAFT', $schedule->fresh()->status);
        $this->assertDatabaseEmpty('benefit_schedule_recipients');
    }

    public function test_admin_cannot_reverse_a_confirmed_payment(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $this->publishAndStart($schedule);
        $payment = app(BenefitPayments::class)->claim($schedule->entitlements()->sole(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(EntitlementReport::class)->call('reverse', $payment->id)->assertForbidden();
        $this->assertNull($payment->fresh()->reversed_at);
        $this->assertSame(BenefitStatus::Claimed, $payment->entitlement->status);
    }

    public function test_deceased_record_retains_entitlement_but_blocks_claims_and_payout_sms(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule();
        $this->publish($schedule);
        $senior->update(['status' => 'DECEASED', 'died_on' => today()]);
        $this->assertSame(0, app(BenefitSms::class)->preview($schedule->fresh(), 'Program [PERIOD] PHP [AMOUNT]', null)['eligible']);
        app(BenefitScheduling::class)->start($schedule);
        $this->claimForm($schedule->entitlements()->sole())->call('confirmClaim')->assertHasErrors('form.claim');
        $this->assertDatabaseCount('benefit_entitlements', 1);
        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_death_declaration_ends_program_assignments_and_removes_unpaid_batch_recipients(): void
    {
        Storage::fake('local');
        $verified = ['tss_request' => 'Synthetic verified office request', 'tss_verified_at' => now()];
        $senior = $this->senior($verified);
        $other = $this->senior($verified);
        $program = $this->program(Program::TSS);
        foreach ([$senior, $other] as $recipient) {
            $recipient->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        }
        $otherProgram = Program::create(['name' => 'Synthetic Custom Program', 'agency' => 'Synthetic Agency', 'status' => 'ACTIVE']);
        app(BenefitAssignment::class)->assign($senior, $otherProgram);
        $paidBatch = $this->schedule();
        $this->publishAndStart($paidBatch);
        $payment = app(BenefitPayments::class)->claim($paidBatch->entitlements()->where('senior_citizen_id', $senior->id)->sole(), [
            'mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true,
        ]);
        $ongoing = $this->schedule(Program::TSS, ['period_key' => '2026-REQUEST-1', 'amount' => '700']);
        $this->publishAndStart($ongoing);
        $held = $ongoing->entitlements()->where('senior_citizen_id', $senior->id)->sole();
        app(BenefitPayments::class)->holdForRelease($held);
        $draft = $this->schedule(Program::TSS, ['period_key' => '2026-REQUEST-2', 'amount' => '700']);
        $draftEntry = $draft->entitlements()->where('senior_citizen_id', $senior->id)->sole();

        $this->post(route('senior-citizens.death.store', $senior), [
            'died_on' => today()->toDateString(), 'confirmation' => $senior->osca_id_number,
        ])->assertSessionHasErrors('death_document');
        $this->assertSame(3, $senior->activeAssignments()->count());
        $this->assertNotNull($held->fresh()->release_held_by);

        $this->post(route('senior-citizens.death.store', $senior), [
            'died_on' => today()->toDateString(), 'confirmation' => $senior->osca_id_number,
            'death_document' => UploadedFile::fake()->create('certificate.pdf', 10, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3, $senior->beneficiaries()->where('status', 'INACTIVE')->count());
        $this->assertSame([$other->id], SeniorCitizen::query()->onProgramMasterlist($program->id)->pluck('id')->all());
        $this->get(route('programs.beneficiaries.index', $otherProgram))->assertOk()->assertDontSee($senior->full_name);
        $this->get(route('senior-citizens.index'))->assertOk()->assertDontSee($senior->osca_id_number);
        $this->get(route('senior-citizens.index', ['status' => 'DECEASED']))->assertOk()
            ->assertSee($senior->osca_id_number)->assertSee('None assigned');
        $this->assertNull($held->fresh()->release_held_by);
        $this->assertNull($draftEntry->fresh()->benefit_schedule_id);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $ongoing->id])
            ->assertViewHas('recipientTotal', 1)->assertSee($other->osca_id_number)->assertDontSee($senior->osca_id_number);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $draft->id])
            ->assertViewHas('recipientTotal', 1)->call('publish')->assertHasNoErrors();
        app(BenefitScheduling::class)->close($ongoing, true, $ongoing->fresh()->distributionSummary());
        $this->assertSame(1, $ongoing->fresh()->distributionSummary()['total']);
        $this->assertSame('EXCLUDED', $ongoing->recipients()->where('benefit_entitlement_id', $held->id)->sole()->outcome);
        $this->assertSame(BenefitStatus::Claimed, $payment->entitlement->status);
        $this->assertSame(2, $paidBatch->fresh()->distributionSummary()['total']);
    }

    public function test_october_requires_a_verified_classification_and_an_assignment(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 10));
        $eligible = $this->senior(['is_indigent' => true, 'classification_verified_at' => now(), 'has_local_pension' => true]);
        $this->senior(['is_bedridden' => true, 'is_indigent' => true]);
        $this->senior(['is_bedridden' => true, 'is_indigent' => true, 'classification_verified_at' => now(), 'has_local_pension' => true]);
        app(BenefitAssignment::class)->assign($eligible, $this->program(Program::OCTOBER));
        $schedule = $this->schedule('october-assistance', ['amount' => '300']);
        $this->assertSame([$eligible->id], $schedule->entitlements()->pluck('senior_citizen_id')->all());
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('publish')->assertHasNoErrors()->assertSee('Scheduled');
    }

    public function test_both_pension_programs_cover_separate_cycles(): void
    {
        $nationalSenior = $this->senior(['has_national_pension' => true]);
        $this->senior();
        $nationalProgram = $this->program(Program::NATIONAL_PENSION);
        $nationalSenior->documents()->create(['document_type' => 'NATIONAL_PENSION_SUPPORT', 'path' => 'synthetic-proof.pdf', 'original_name' => 'synthetic-proof.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => auth()->id()]);
        app(BenefitAssignment::class)->assign($nationalSenior, $nationalProgram);
        $national = $this->schedule('national-social-pension', ['period_key' => '2026-Q4', 'amount' => null]);
        $local = $this->schedule('local-social-pension', ['period_key' => '2026-H2']);
        $this->assertNull($national->entitlements()->sole()->amount);
        app(BenefitScheduling::class)->fund($national, '1000');
        $this->assertSame('1000.00', $national->entitlements()->sole()->amount);
        $this->assertSame('500.00', $local->entitlements()->sole()->amount);
    }

    public function test_post_payout_encoding_uses_the_batch_date_for_milestone_eligibility(): void
    {
        $this->senior(['birth_date' => '1945-12-11']);
        $schedule = $this->schedule('national-milestones', ['period_key' => 'MILESTONES']);
        $this->publishAndStart($schedule);
        $this->travelTo(now()->setDate(2026, 12, 12));
        $this->claimForm($schedule->entitlements()->sole())->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertNull(BenefitPayment::sole()->actual_claimed_at);
    }

    public function test_sms_preview_is_scoped_uses_representative_contact_and_cannot_be_replayed(): void
    {
        Queue::fake();
        $senior = $this->senior(['contact_number' => null, 'representative_contact' => '+639171234567']);
        $this->senior(['barangay_id' => $senior->barangay_id, 'contact_number' => null]);
        $this->senior();
        $schedule = $this->schedule('december-assistance', ['barangay_ids' => [$senior->barangay_id]]);
        $this->publish($schedule);
        $service = app(BenefitSms::class);
        $message = $service->template($schedule);
        $preview = $service->preview($schedule->fresh(), $message, $senior->barangay_id);
        $this->assertSame(2, $preview['program_eligible']);
        $this->assertSame(1, $preview['missing_mobile']);
        $this->assertSame(1, $preview['eligible']);
        $this->assertStringContainsString('PHP 500.00', $preview['example']);
        $blast = $service->send($schedule, $message, $senior->barangay_id, $preview['hash']);
        $this->assertDatabaseHas('sms_messages', ['sms_blast_id' => $blast->id, 'recipient_number' => '+639171234567', 'benefit_entitlement_id' => $schedule->entitlements()->where('senior_citizen_id', $senior->id)->sole()->id]);
        $this->expectException(ValidationException::class);
        $service->send($schedule, $message, $senior->barangay_id, $preview['hash']);
    }

    public function test_changed_recipients_invalidate_sms_approval(): void
    {
        Queue::fake();
        $senior = $this->senior();
        $schedule = $this->schedule();
        $this->publish($schedule);
        $service = app(BenefitSms::class);
        $preview = $service->preview($schedule->fresh(), 'Benefit [PERIOD]', null);
        $senior->update(['contact_number' => '+639181234567']);
        $this->expectException(ValidationException::class);
        $service->send($schedule, 'Benefit [PERIOD]', null, $preview['hash']);
    }

    #[TestWith(['QUEUED'])]
    #[TestWith(['SENT'])]
    public function test_later_batches_skip_already_notified_recipients(string $status): void
    {
        Queue::fake();
        $first = $this->senior();
        $second = $this->senior();
        $schedule = $this->schedule();
        $this->publish($schedule);
        $sms = app(BenefitSms::class);
        $firstPreview = $sms->preview($schedule->fresh(), 'First payout notice', $first->barangay_id);
        $firstStaff = auth()->user();
        $otherStaff = User::factory()->create();
        $composer = Livewire::actingAs($otherStaff)->test(SchedulePanel::class, ['scheduleId' => $schedule->id, 'smsOnly' => true])
            ->set('message', 'Updated payout notice')->call('previewSms')->assertSet('preview.eligible', 2);

        $this->actingAs($firstStaff);
        $firstBlast = $sms->send($schedule, 'First payout notice', $first->barangay_id, $firstPreview['hash']);
        $firstBlast->messages()->sole()->update(['status' => $status]);

        $this->actingAs($otherStaff);
        $composer->set('smsApproved', true)->call('sendSms')->assertHasErrors('sms');
        $this->assertDatabaseCount('sms_messages', 1);
        $composer->call('previewSms')->assertSet('preview.eligible', 1)->assertSet('preview.already_notified', 1)
            ->assertSee('Already Notified')->set('smsApproved', true)->call('sendSms')->assertHasNoErrors();

        $this->assertDatabaseCount('sms_messages', 2);
        $this->assertDatabaseHas('sms_messages', ['senior_citizen_id' => $second->id, 'message' => 'Updated payout notice']);
        $this->assertDatabaseMissing('sms_messages', ['senior_citizen_id' => $first->id, 'message' => 'Updated payout notice']);
    }

    public function test_payout_sms_can_be_queued_for_another_period_or_program(): void
    {
        Queue::fake();
        $senior = $this->senior(['verified_at' => '2024-01-01', 'id_generated_at' => '2024-01-01',
            'is_bedridden' => true, 'is_indigent' => true, 'classification_verified_at' => '2024-01-01']);
        app(BenefitAssignment::class)->assign($senior, $this->program(Program::OCTOBER));
        $sms = app(BenefitSms::class);
        foreach ([['december-assistance', '2026'], ['december-assistance', '2025'], ['october-assistance', '2026']] as [$code, $period]) {
            $payoutDate = $code === 'october-assistance' ? '2026-10-10 11:00:00' : '2026-12-10 11:00:00';
            $schedule = $this->schedule($code, ['period_key' => $period, 'amount' => 500, 'scheduled_at' => $payoutDate]);
            $this->publish($schedule);
            $preview = $sms->preview($schedule->fresh(), 'Payout [PERIOD]', null);
            $this->assertSame(1, $preview['eligible']);
            $this->assertSame(0, $preview['already_notified']);
            $this->assertSame($senior->id, $sms->send($schedule, 'Payout [PERIOD]', null, $preview['hash'])->messages()->sole()->senior_citizen_id);
        }
        $this->assertDatabaseCount('sms_messages', 3);
    }

    public function test_admin_can_review_but_cannot_manage_staff_workflow(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule();
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('benefits.workspace'))->assertOk();
        $this->get(route('benefits.programs.edit', $schedule->program_id))->assertForbidden();
        Livewire::test(EditProgram::class, ['program' => $schedule->program])->assertForbidden();
        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->call('issueId')->assertForbidden();
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('publish')->assertForbidden();
        Livewire::test(Workspace::class)->call('createSchedule')->assertForbidden();
    }

    public function test_livewire_pages_render_database_values_and_protect_schedule_identity(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule();
        $this->get(route('benefits.workspace'))->assertOk()->assertSeeLivewire(Programs::class)
            ->assertDontSeeLivewire(EntitlementReport::class)->assertDontSee('Reports and rescheduling');
        $this->get(route('benefits.programs'))->assertOk()->assertSee('Expanded Centenarian Program');
        $this->get(route('senior-citizens.show', $senior))->assertOk()->assertSee('Supporting Documents');
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->assertSee($schedule->reference_number)->assertSee($senior->full_name);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->set('scheduleId', $schedule->id + 1);
    }

    public function test_managed_program_cannot_bypass_staff_review_through_legacy_schedule_endpoint(): void
    {
        $program = $this->program('december-assistance');
        $this->post(route('payout-schedules.store'), ['program_id' => $program->id, 'reference_number' => 'LEGACY-BYPASS', 'scheduled_on' => today()->toDateString(), 'amount' => 500])->assertSessionHasErrors('program_id');
        $this->assertDatabaseCount('payout_schedules', 0);
    }

    public function test_representative_registration_requires_authorization_and_keeps_upload_private(): void
    {
        Storage::fake('local');
        $barangay = Barangay::create(['name' => 'Synthetic Barangay', 'code' => 'REP']);
        $payload = ['requirements_status' => 'REVIEW', 'requirements_checks' => ['identity' => false, 'residency' => false, 'authorization' => false], 'review_reason' => 'Synthetic document needs checking', 'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Representative Applicant', 'birth_date' => '1950-01-01', 'sex' => 'FEMALE', 'address' => 'Synthetic address', 'contact_number' => '09170000001', 'applicant_type' => 'REPRESENTATIVE', 'representative_name' => 'Synthetic Representative', 'representative_relationship' => 'Child', 'representative_contact' => '09171234567'];
        $this->post(route('senior-citizens.store'), $payload)->assertSessionHasErrors('authorization_file');
        $this->post(route('senior-citizens.store'), [...$payload, 'authorization_file' => UploadedFile::fake()->createWithContent('authorization.pdf', "%PDF-1.4\nSynthetic authorization")])->assertSessionHasNoErrors();
        $senior = SeniorCitizen::sole();
        $document = $senior->documents()->sole();
        Storage::disk('local')->assertExists($document->path);
        $this->get(route('senior-citizens.document', [$senior, $document->id]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $other = $this->senior();
        $this->get(route('senior-citizens.document', [$other, $document->id]))->assertNotFound();
        auth()->logout();
        $this->get(route('senior-citizens.document', [$senior, $document->id]))->assertRedirect(route('login'));
    }

    public function test_authorized_person_can_claim_on_an_existing_personal_only_batch_after_verification(): void
    {
        $this->senior();
        $schedule = $this->schedule('december-assistance', ['allow_representative' => false]);
        $this->publishAndStart($schedule);
        $this->claimForm($schedule->entitlements()->sole(), 'REPRESENTATIVE')->set('form.claimant_name', 'Synthetic Representative')
            ->set('form.claimant_relationship', 'Child')->set('form.presented_id_type', 'Philippine Passport')
            ->assertSee('Authorized Person')->call('confirmClaim')->assertHasErrors('form.authorization_checked')
            ->set('form.authorization_checked', true)->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertDatabaseHas('benefit_payments', ['claimant_type' => 'REPRESENTATIVE', 'authorization_verified' => true]);
    }

    #[TestWith(['requirements'])]
    #[TestWith(['inactive'])]
    public function test_release_rechecks_schedule_requirements_date_and_program_status(string $case): void
    {
        $this->senior();
        $attributes = match ($case) {
            'requirements' => ['requirements' => 'Bring OSCA ID'],
            default => [],
        };
        $schedule = $this->schedule('december-assistance', $attributes);
        $this->publishAndStart($schedule);
        if ($case === 'inactive') {
            $schedule->program->update(['status' => 'INACTIVE']);
        }
        $this->claimForm($schedule->entitlements()->sole())->call('confirmClaim')->assertSee(match ($case) {
            'requirements' => 'Confirm the announced requirements',
            default => 'The program is not active for the claim date.',
        });
        $this->assertDatabaseEmpty('benefit_payments');
    }

    public function test_provincial_tracking_requires_groceries_confirmation_without_a_payment_reference(): void
    {
        $this->senior(['birth_date' => '1926-01-01']);
        $schedule = $this->schedule('provincial-centenarian', ['period_key' => 'MILESTONES']);
        $this->publishAndStart($schedule);
        $this->claimForm($schedule->entitlements()->sole())->call('confirmClaim')->assertHasErrors('form.claim')
            ->set('form.groceries_received', true)->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertDatabaseHas('benefit_payments', ['external_reference' => null, 'groceries_received' => true]);
    }

    public function test_tss_requires_office_request_verification(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule('tss', ['period_key' => '2026-REQUEST-1', 'amount' => '1000']);
        $this->assertSame(0, $schedule->entitlements()->count());
        app(SeniorEligibilityRecord::class)->classify($senior, ['is_bedridden' => false, 'is_indigent' => false, 'has_national_pension' => false, 'has_local_pension' => false, 'tss_request' => 'Synthetic confinement checked by office']);
        $senior->documents()->create(['document_type' => 'TSS_MEDICAL', 'path' => 'synthetic-medical.pdf', 'original_name' => 'synthetic-medical.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => auth()->id()]);
        app(BenefitAssignment::class)->assign($senior, $this->program(Program::TSS));
        app(BenefitScheduling::class)->prepare($schedule);
        $this->assertSame(1, $schedule->entitlements()->count());
    }

    #[TestWith([Program::TSS, '2026-REQUEST-1'])]
    #[TestWith([Program::NATIONAL_PENSION, '2026-Q4'])]
    public function test_payout_automatically_includes_and_publishes_eligible_masterlist_enrollments(string $code, string $period): void
    {
        $program = $this->program($code);
        $senior = $this->senior(['tss_request' => 'Synthetic verified office request', 'tss_verified_at' => now()]);
        $unenrolled = $this->senior(['tss_request' => 'Synthetic verified office request', 'tss_verified_at' => now()]);
        $senior->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        $unenrolled->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'INACTIVE']);
        if ($code === Program::TSS) {
            $this->senior()->beneficiaries()->create(['program_id' => $program->id, 'enrolled_on' => today(), 'status' => 'ACTIVE']);
        }

        $schedule = $this->schedule($code, ['period_key' => $period, 'amount' => '700']);
        $this->assertSame([$senior->id], $schedule->entitlements()->pluck('senior_citizen_id')->all());
        $this->assertFalse($senior->documents()->exists());
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertViewHas('recipientTotal', 1)
            ->assertDontSee('Include selected')->assertDontSee('Exclude selected')->assertDontSee('Needs staff review')
            ->call('publish')->assertHasNoErrors()->assertSee('Scheduled');
        $entry = $schedule->entitlements()->sole();
        $this->assertNull($entry->reviewed_at);
        $this->assertDatabaseHas('benefit_schedule_recipients', [
            'benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id,
            'outcome' => 'UNCLAIMED', 'allocated_amount' => '700.00',
        ]);
        $this->assertSame(1, app(BenefitSms::class)->preview($schedule->fresh(), 'Payout [PERIOD]', null)['eligible']);
        app(BenefitScheduling::class)->start($schedule);

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->assertViewHas('canClaim', true);
        $payment = app(BenefitPayments::class)->claim($entry, [
            'mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true,
        ]);
        $this->assertSame('700.00', $payment->amount);
    }

    #[TestWith(['inactive', 'A recipient is no longer enrolled in this program.'])]
    #[TestWith(['unverified', 'An office request and TSS record verification are required.'])]
    public function test_publishing_rechecks_tss_masterlist_eligibility(string $change, string $reason): void
    {
        $program = $this->program(Program::TSS);
        $verified = ['tss_request' => 'Synthetic verified office request', 'tss_verified_at' => now()];
        $senior = $this->senior($verified);
        $invalidated = $this->senior($verified);
        foreach ([$senior, $invalidated] as $enrolled) {
            $enrolled->documents()->create(['document_type' => 'TSS_MEDICAL', 'path' => 'synthetic-medical.pdf', 'original_name' => 'synthetic-medical.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => auth()->id()]);
            app(BenefitAssignment::class)->assign($enrolled, $program);
        }
        $schedule = $this->schedule(Program::TSS, ['period_key' => '2026-REQUEST-1', 'amount' => '700']);
        $this->assertSame(2, $schedule->entitlements()->count());

        if ($change === 'inactive') {
            $invalidated->beneficiaries()->where('program_id', $program->id)->update(['status' => 'INACTIVE']);
        } else {
            $invalidated->forceFill(['tss_verified_at' => null])->save();
        }

        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('publish')->assertHasErrors('publish')->assertSee($reason);
        $this->assertSame('DRAFT', $schedule->fresh()->status);
        $this->assertDatabaseEmpty('benefit_schedule_recipients');
        $panel->call('regenerate')->assertViewHas('recipientTotal', 1)
            ->call('publish')->assertHasNoErrors()->assertSee('Scheduled');
        $this->assertSame($senior->id, $schedule->entitlements()->sole()->senior_citizen_id);
    }

    public function test_existing_amount_survives_rule_changes_and_approved_funding_is_immutable(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $schedule->program->update(['default_amount' => 700, 'benefit_rules' => ['cadence' => 'ANNUAL']]);
        app(BenefitScheduling::class)->fund($schedule, '700');
        $this->assertSame('500.00', $schedule->entitlements()->sole()->amount);
        $this->assertSame(89, $schedule->fresh()->rule_snapshot['age_max']);
        $this->publishAndStart($schedule);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->set('amount', '900')->call('fund')->assertStatus(409);
    }

    public function test_staff_cannot_reverse_payment_or_claim_a_recipient_from_another_schedule(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule();
        $this->publishAndStart($schedule);
        $entry = $schedule->entitlements()->sole();
        $other = $this->schedule('december-assistance', ['barangay_ids' => [$senior->barangay_id]]);
        Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $other->id)->assertNotFound();
        $payment = app(BenefitPayments::class)->claim($entry, ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        Livewire::test(EntitlementReport::class)->call('reverse', $payment->id)->assertForbidden();
        $this->assertNull($payment->fresh()->reversed_at);
    }

    public function test_admin_graphs_and_program_cards_include_new_payments_and_exclude_reversals(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $this->publishAndStart($schedule);
        $payment = app(BenefitPayments::class)->claim($schedule->entitlements()->sole(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        $report = app(AdminDashboardReport::class);
        $this->assertSame(500.0, $report->distribution('Monthly')['released']);
        $this->assertSame(500.0, $report->distribution('Quarterly')['planned']);
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(Dashboard::class)->call('navigate', 'programs')->set('search', $schedule->program->name)->assertSee('PHP 500.00 released');
        $payment->replicate()->fill(['reference_number' => 'HISTORICAL-REVERSED', 'amount' => '750.00', 'reversed_at' => now()])->save();
        $this->assertSame(500.0, $report->distribution('Monthly')['released']);
    }

    public function test_deceased_identity_cannot_be_registered_again(): void
    {
        $senior = $this->senior(['status' => 'DECEASED', 'last_name' => 'Applicant']);

        $this->post(route('senior-citizens.store'), [
            'requirements_status' => 'CHECKED', 'requirements_checks' => ['identity' => true, 'residency' => true, 'authorization' => false],
            'barangay_id' => $senior->barangay_id, 'first_name' => $senior->first_name, 'last_name' => $senior->last_name,
            'birth_date' => $senior->birth_date->toDateString(), 'sex' => 'FEMALE', 'address' => 'Synthetic address', 'contact_number' => '+639171234567',
        ])->assertSessionHasErrors(['first_name' => 'A senior citizen with this name and birth date already exists.'])
            ->assertSessionDoesntHaveErrors(['last_name', 'requirements_status', 'requirements_checks', 'requirements_checks.identity', 'requirements_checks.residency', 'requirements_checks.authorization']);

        $this->assertDatabaseCount('senior_citizens', 1);
    }

    public function test_id_printing_requires_verified_record_and_recorded_issuance(): void
    {
        foreach (['municipality' => 'Synthetic town', 'province' => 'Synthetic province', 'office_name' => 'Synthetic office', 'organization_name' => 'Synthetic organization'] as $key => $value) {
            SystemConfiguration::forceCreate(['key' => $key, 'value' => $value]);
        }
        Storage::fake('local');
        $senior = $this->senior(['id_generated_at' => null]);
        $this->get(route('senior-citizens.id-card', $senior))->assertStatus(422);
        $this->idPhoto($senior);
        app(SeniorEligibilityRecord::class)->issueId($senior);
        $this->get(route('senior-citizens.id-card', $senior))->assertOk()->assertSee($senior->osca_id_number)->assertHeader('Cache-Control', 'no-store, private');
        $senior->update(['status' => 'DECEASED']);
        $this->get(route('senior-citizens.id-card', $senior))->assertStatus(422);
    }

    #[TestWith(['=1+1'])]
    #[TestWith(["\x1b=1+1"])]
    #[TestWith(["\tSynthetic"])]
    public function test_filtered_report_export_escapes_formulas_and_retains_original_period(string $programName): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $schedule->program->update(['name' => $programName]);
        Livewire::test(EntitlementReport::class)->set('status', 'PENDING')->set('period', '2026')->call('export')->assertFileDownloaded('benefit-entitlements.csv');
        $response = app(EntitlementReport::class)->export();
        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();
        $this->assertStringStartsWith('"OSCA ID No.",', $csv);
        $this->assertStringContainsString('ID-0,', $csv);
        $this->assertStringContainsString("'".$programName, $csv);
        $this->assertStringContainsString('2026', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.report_exported']);
    }

    public function test_clearing_a_schedule_program_resets_defaults_without_a_database_error(): void
    {
        $program = $this->program('december-assistance');

        Livewire::test(Workspace::class)
            ->set('form.program_id', (string) $program->id)
            ->assertSet('form.amount', $program->default_amount)
            ->set('form.program_id', '')
            ->assertHasNoErrors()
            ->assertSet('form.amount', '')
            ->assertSet('form.period_key', '2026');
    }

    public function test_staff_can_activate_an_upcoming_program_when_preparing_a_schedule(): void
    {
        $program = Program::where('benefit_code', 'december-assistance')->sole();
        $this->senior();

        $component = Livewire::test(Workspace::class)
            ->assertSee('December Assistance Program (60–89) (Upcoming)')
            ->set('form.program_id', (string) $program->id)
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->call('createSchedule')->assertHasErrors('historicalClaimsChecked');

        $this->assertSame('UPCOMING', $program->fresh()->status);
        $this->assertDatabaseCount('benefit_schedules', 0);

        $component->set('historicalClaimsChecked', true)->call('createSchedule')->assertHasNoErrors();

        $this->assertSame('ACTIVE', $program->fresh()->status);
        $schedule = BenefitSchedule::sole();
        $this->assertSame('DRAFT', $schedule->status);
        $this->assertSame($program->id, $schedule->program_id);
        $this->assertSame(1, $schedule->entitlements()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.program_configured', 'auditable_id' => $program->id, 'user_id' => auth()->id()]);
    }

    public function test_other_creates_a_reusable_program_with_validated_rules_and_a_draft_schedule(): void
    {
        $this->senior();

        Livewire::test(Workspace::class)
            ->set('form.program_id', 'other')
            ->assertSee('Program name')
            ->set('newProgram.name', '  Synthetic provincial aid  ')
            ->set('newProgram.agency', 'Synthetic agency')
            ->set('newProgram.government_level', 'PROVINCIAL')
            ->set('newProgram.cadence', 'QUARTERLY')
            ->assertSet('form.period_key', '2026-Q4')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->set('form.amount', '250')
            ->set('historicalClaimsChecked', true)
            ->call('createSchedule')->assertHasNoErrors();

        $program = Program::where('name', 'Synthetic provincial aid')->sole();
        $this->assertSame('ACTIVE', $program->status);
        $this->assertSame(['cadence' => 'QUARTERLY'], $program->benefit_rules);
        $this->assertSame('250.00', $program->default_amount);
        $this->assertSame(auth()->id(), $program->created_by);
        $schedule = BenefitSchedule::sole();
        $this->assertSame($program->id, $schedule->program_id);
        $this->assertSame('PROVINCIAL', $schedule->rule_snapshot['government_level']);
        $this->assertSame('250.00', $schedule->entitlements()->sole()->amount);
        $this->assertDatabaseCount('benefit_payments', 0);
        $this->senior();
        Livewire::test(Workspace::class)
            ->assertSee('Synthetic provincial aid')
            ->set('form.program_id', (string) $program->id)
            ->assertSet('form.amount', '250.00')
            ->assertSet('form.period_key', '2026-Q4')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic second venue')->set('form.ends_at', '2026-12-10T17:00')
            ->call('createSchedule')->assertHasNoErrors();

        $this->assertDatabaseCount('programs', 10);
        $this->assertDatabaseCount('benefit_schedules', 2);
    }

    public function test_other_requires_a_name_valid_rules_and_historical_review(): void
    {
        $component = Livewire::test(Workspace::class)
            ->set('form.program_id', 'other')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->set('newProgram.government_level', 'INVALID')
            ->call('createSchedule')->assertHasErrors(['newProgram.name', 'newProgram.government_level']);

        $component->set('newProgram.name', 'Synthetic custom aid')
            ->set('newProgram.agency', 'Synthetic agency')
            ->set('newProgram.government_level', 'LGU')
            ->call('createSchedule')->assertHasErrors('historicalClaimsChecked');

        $this->assertDatabaseCount('programs', 9);
        $this->assertDatabaseCount('benefit_schedules', 0);
    }

    public function test_other_rejects_a_case_insensitive_existing_program_name(): void
    {
        Livewire::test(Workspace::class)
            ->set('form.program_id', 'other')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->set('newProgram.name', ' december assistance program (60–89) ')
            ->set('newProgram.agency', 'Synthetic agency')
            ->set('historicalClaimsChecked', true)
            ->call('createSchedule')->assertHasErrors('newProgram.name');

        $this->assertDatabaseCount('programs', 9);
        $this->assertDatabaseCount('benefit_schedules', 0);
    }

    public function test_failed_schedule_creation_rolls_back_new_program_or_activation(): void
    {
        $program = Program::where('benefit_code', 'december-assistance')->sole();

        Livewire::test(Workspace::class)
            ->set('form.program_id', (string) $program->id)
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->set('form.eligibility_on', '2026-10-01')
            ->set('form.scheduled_at', '2026-10-20T12:00')->set('form.ends_at', '2026-10-20T17:00')
            ->set('historicalClaimsChecked', true)
            ->call('createSchedule')->assertHasErrors('scheduled_at');

        $this->assertSame('UPCOMING', $program->fresh()->status);
        $this->assertDatabaseCount('audit_logs', 0);

        Livewire::test(Workspace::class)
            ->set('form.program_id', 'other')
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')
            ->set('newProgram.name', 'Synthetic custom aid')
            ->set('newProgram.agency', 'Synthetic agency')
            ->set('form.period_key', 'invalid')
            ->set('historicalClaimsChecked', true)
            ->call('createSchedule')->assertHasErrors('period');

        $this->assertDatabaseCount('programs', 9);
        $this->assertDatabaseCount('benefit_schedules', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_inactive_program_cannot_be_scheduled_by_tampering_with_selection(): void
    {
        $program = $this->program('december-assistance');
        $component = Livewire::test(Workspace::class)->set('form.program_id', (string) $program->id);
        $program->update(['status' => 'INACTIVE']);

        $component->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Synthetic payout venue')->set('form.ends_at', '2026-12-10T17:00')->call('createSchedule')->assertHasErrors('form.program_id');

        $this->assertDatabaseCount('benefit_schedules', 0);
    }

    #[TestWith(['not-an-id'])]
    #[TestWith([['unexpected']])]
    public function test_schedule_program_selection_validates_before_querying(mixed $programId): void
    {
        Livewire::test(Workspace::class)
            ->set('form.program_id', $programId)
            ->assertHasErrors(['form.program_id' => 'integer']);
    }

    #[TestWith([Workspace::class, 'schedules', 'schedulesPage', 2])]
    #[TestWith([SchedulePanel::class, 'entries', 'recipientsPage', 3])]
    #[TestWith([EntitlementReport::class, 'entries', 'entitlementsPage', 4])]
    public function test_benefit_tables_use_independent_pagination(string $component, string $variable, string $pageName, int $page): void
    {
        $schedule = $this->schedule();

        $instance = Livewire::withQueryParams(['page' => 8, 'schedulesPage' => 2, 'recipientsPage' => 3, 'entitlementsPage' => 4])
            ->test($component, $component === SchedulePanel::class ? ['scheduleId' => $schedule->id] : []);

        $this->assertSame($pageName, $instance->viewData($variable)->getPageName());
        $this->assertSame($page, $instance->viewData($variable)->currentPage());
    }

    public function test_changing_report_filters_resets_only_report_pagination(): void
    {
        $component = Livewire::test(EntitlementReport::class)
            ->call('gotoPage', 3, 'entitlementsPage')
            ->set('status', 'PENDING');

        $this->assertSame(1, $component->viewData('entries')->currentPage());
    }

    public function test_queued_sms_cannot_announce_a_previous_schedule_after_rescheduling(): void
    {
        Queue::fake();
        $this->senior();
        $first = $this->schedule();
        $this->publish($first);
        $sms = app(BenefitSms::class);
        $body = $sms->template($first);
        $preview = $sms->preview($first->fresh(), $body, null);
        $blast = $sms->send($first, $body, null, $preview['hash']);
        $message = $blast->messages()->sole();
        app(BenefitScheduling::class)->start($first);
        app(BenefitScheduling::class)->close($first, true);
        $second = $this->schedule();
        app(BenefitScheduling::class)->reschedule($first->entitlements()->sole(), $second);
        $this->publish($second);
        $nextBody = $sms->template($second);
        $this->assertSame(0, $sms->preview($second->fresh(), $nextBody, null)['already_notified']);
        $gateway = $this->mock(SmsGateway::class);
        $gateway->shouldNotReceive('send');
        (new SendSmsJob($message->id))->handle($gateway);
        $this->assertSame('FAILED', $message->fresh()->status->value);
        $this->post(route('sms.messages.retry', $message))->assertStatus(422);
        $this->assertSame(BenefitStatus::Unclaimed, $second->entitlements()->sole()->status);
        $nextPreview = $sms->preview($second->fresh(), $nextBody, null);
        $replacement = $sms->send($second, $nextBody, null, $nextPreview['hash'])->messages()->sole();
        $this->assertSame($message->benefit_entitlement_id, $replacement->benefit_entitlement_id);
        $this->post(route('sms.messages.retry', $message))->assertUnprocessable();
        $this->assertSame(SmsStatus::Failed, $message->fresh()->status);
    }

    public function test_a_failed_payout_message_can_be_retried_only_once_while_queued(): void
    {
        Queue::fake();
        $this->senior();
        $schedule = $this->schedule();
        $this->publish($schedule);
        $sms = app(BenefitSms::class);
        $preview = $sms->preview($schedule->fresh(), 'Payout [PERIOD]', null);
        $message = $sms->send($schedule, 'Payout [PERIOD]', null, $preview['hash'])->messages()->sole();
        $message->update(['status' => SmsStatus::Failed]);
        $failedPreview = $sms->preview($schedule->fresh(), 'Payout [PERIOD]', null);
        $this->assertSame(0, $failedPreview['eligible']);
        $this->assertSame(1, $failedPreview['already_notified']);
        $this->assertNotSame($preview['hash'], $failedPreview['hash']);

        $this->post(route('sms.messages.retry', $message))->assertRedirect()->assertSessionHas('status', 'Failed SMS queued for retry.');
        $this->assertSame(SmsStatus::Queued, $message->fresh()->status);
        $this->post(route('sms.messages.retry', $message))->assertConflict();
        $this->assertDatabaseCount('sms_messages', 1);
    }

    public function test_background_preparation_is_bounded_and_replaying_a_chunk_does_not_duplicate_recipients(): void
    {
        config(['queue.default' => 'database']);
        for ($index = 0; $index < 101; $index++) {
            $this->senior();
        }
        $schedule = $this->schedule()->fresh();
        $token = $schedule->preparation_token;
        $this->assertNotNull($token);
        $this->assertSame(0, $schedule->entitlements()->count());
        $this->assertDatabaseCount('jobs', 1);

        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();
        app()->call([new PrepareBenefitRecipients($schedule->id, $token, 0, auth()->id()), 'handle']);
        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        $this->assertLessThanOrEqual(16, count($queries), 'One hundred recipients should use bounded bulk queries.');
        $this->assertSame(100, $schedule->entitlements()->count());
        $cursor = (int) $schedule->fresh()->preparation_cursor;
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->assertSee('Preparing recipients...')->assertDontSee('Check and include');
        app()->call([new PrepareBenefitRecipients($schedule->id, $token, 0, auth()->id()), 'handle']);
        $this->assertSame(100, $schedule->entitlements()->count());
        app()->call([new PrepareBenefitRecipients($schedule->id, $token, $cursor, auth()->id()), 'handle']);

        $this->assertSame(101, $schedule->entitlements()->count());
        $this->assertNull($schedule->fresh()->preparation_token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.recipients_prepared', 'auditable_id' => $schedule->id, 'user_id' => auth()->id()]);
    }

    public function test_preparing_schedule_cannot_be_approved_and_cancelled_work_cannot_add_recipients(): void
    {
        config(['queue.default' => 'database']);
        $this->senior();
        $schedule = $this->schedule()->fresh();
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('publish')->assertStatus(409);
        $this->assertDatabaseHas('benefit_schedules', ['id' => $schedule->id, 'status' => 'DRAFT']);

        app(BenefitScheduling::class)->cancel($schedule);
        app()->call([new PrepareBenefitRecipients($schedule->id, $schedule->preparation_token, 0, auth()->id()), 'handle']);

        $this->assertSame(0, $schedule->entitlements()->count());
        $this->assertNull($schedule->fresh()->preparation_token);
    }

    public function test_staff_can_finish_a_stalled_job_and_refresh_eligibility_from_the_masterlist(): void
    {
        config(['queue.default' => 'database']);
        $senior = $this->senior(['birth_date' => today()->subYearsNoOverflow(80)->addDay()]);
        $schedule = $this->schedule(Program::EXPANDED_CENTENARIANS, [
            'period_key' => 'MILESTONES', 'scheduled_at' => now()->addDay()->toDateTimeString(),
        ])->fresh();
        $job = new PrepareBenefitRecipients($schedule->id, $schedule->preparation_token, 0, auth()->id());
        $this->assertSame(0, $schedule->entitlements()->count());
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->assertSee('Checking the Senior Masterlist');
        $panel->call('continuePreparation')->assertDontSee('Preparing recipients...')->assertDontSee('Check and include');
        $entry = $schedule->entitlements()->sole();
        $this->assertSame('AGE-80', $entry->period_key);
        $this->assertSame($senior->id, $entry->senior_citizen_id);

        $job->failed(new RuntimeException('Synthetic stale job.'));
        $this->assertNull($schedule->fresh()->preparation_failed_at);
        $senior->update(['status' => 'TRANSFERRED']);
        $panel->call('regenerate')->call('continuePreparation')->assertSee('No eligible seniors were available');
        $this->assertSame(0, $schedule->entitlements()->count());
        $this->assertNull($entry->fresh()->benefit_schedule_id);
    }

    public function test_failed_preparation_can_retry_without_publishing_a_partial_roster(): void
    {
        config(['queue.default' => 'database']);
        $this->senior();
        $schedule = $this->schedule()->fresh();
        (new PrepareBenefitRecipients($schedule->id, $schedule->preparation_token, 0, auth()->id()))
            ->failed(new RuntimeException('Synthetic preparation failure.'));
        $this->assertNull($schedule->fresh()->preparation_token);
        $this->assertNotNull($schedule->fresh()->preparation_failed_at);

        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertSee('Refresh the eligibility list before publishing this draft.')->call('publish')->assertStatus(409);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('regenerate')->call('continuePreparation')->assertDontSee('Check and include');
        $this->assertNull($schedule->fresh()->preparation_failed_at);
        $this->assertSame(1, $schedule->entitlements()->count());
    }

    public function test_legacy_pension_claims_only_exclude_the_matching_payout_period(): void
    {
        $senior = $this->senior();
        $program = $this->program(Program::LOCAL_PENSION);
        $legacy = PayoutSchedule::create([
            'program_id' => $program->id, 'reference_number' => 'SYN-PENSION-LEGACY',
            'scheduled_on' => '2026-09-01', 'status' => 'COMPLETED', 'amount' => 500, 'created_by' => auth()->id(),
        ]);
        $legacy->payouts()->create(['senior_citizen_id' => $senior->id, 'status' => 'RELEASED', 'amount' => 500]);

        $this->assertSame(0, $this->schedule(Program::LOCAL_PENSION, ['period_key' => '2026-H2'])->entitlements()->count());
        $this->assertSame($senior->id, $this->schedule(Program::LOCAL_PENSION, ['period_key' => '2026-H1'])->entitlements()->sole()->senior_citizen_id);
    }

    public function test_refreshed_preparation_ignores_stale_jobs_and_preserves_existing_reviews(): void
    {
        config(['queue.default' => 'database']);
        $this->senior();
        $schedule = $this->schedule()->fresh();
        $oldToken = $schedule->preparation_token;
        app(BenefitScheduling::class)->prepare($schedule);
        app()->call([new PrepareBenefitRecipients($schedule->id, $oldToken, 0, auth()->id()), 'handle']);
        $this->assertSame(0, $schedule->entitlements()->count());
        $token = $schedule->fresh()->preparation_token;
        app()->call([new PrepareBenefitRecipients($schedule->id, $token, 0, auth()->id()), 'handle']);
        $entry = $schedule->entitlements()->sole();
        $entry->update(['reviewed_at' => now(), 'reviewed_by' => auth()->id(), 'review_note' => 'Synthetic review']);
        app(BenefitScheduling::class)->prepare($schedule);
        app()->call([new PrepareBenefitRecipients($schedule->id, $schedule->fresh()->preparation_token, 0, auth()->id()), 'handle']);
        $this->assertSame('Synthetic review', $entry->fresh()->review_note);
        $this->assertSame(1, $schedule->entitlements()->count());
    }

    #[TestWith(['amount', '-1'])]
    #[TestWith(['available_funds', '-1'])]
    #[TestWith(['status', 'INVALID'])]
    public function test_database_rejects_invalid_schedule_values(string $field, string $value): void
    {
        $schedule = $this->schedule();
        try {
            DB::transaction(fn () => DB::table('benefit_schedules')->where('id', $schedule->id)->update([$field => $value]));
            $this->fail('Invalid schedule data must be rejected by PostgreSQL.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }
        $this->assertDatabaseHas('benefit_schedules', ['id' => $schedule->id, 'status' => 'DRAFT', 'available_funds' => '10000.00']);
    }

    public function test_repeated_benefit_exports_are_throttled(): void
    {
        $component = Livewire::test(EntitlementReport::class);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $component->call('export')->assertFileDownloaded('benefit-entitlements.csv');
        }
        $component->call('export')->assertStatus(429);
    }

    public function test_only_changed_payout_amounts_are_audited(): void
    {
        $schedule = $this->schedule();
        $service = app(BenefitScheduling::class);
        $service->fund($schedule, '500.00');
        $this->assertSame(0, AuditLog::where('action', 'benefit.schedule_funded')->count());
        $service->fund($schedule, '700');
        $service->fund($schedule, '700.00');

        $this->assertSame(1, AuditLog::where('action', 'benefit.schedule_funded')->count());
        $this->assertSame('700.00', $schedule->fresh()->amount);
    }

    public function test_classification_attestation_is_logged_once_until_eligibility_changes(): void
    {
        $senior = $this->senior();
        $data = ['is_bedridden' => false, 'is_indigent' => false, 'has_national_pension' => false, 'has_local_pension' => false, 'tss_request' => null];
        $service = app(SeniorEligibilityRecord::class);
        $service->classify($senior, $data);
        $service->classify($senior, $data);
        $this->assertSame(1, AuditLog::where('action', 'senior_citizen.classifications_verified')->count());
        $service->classify($senior, [...$data, 'is_indigent' => true]);

        $this->assertSame(2, AuditLog::where('action', 'senior_citizen.classifications_verified')->count());
        $this->assertTrue($senior->fresh()->is_indigent);
    }

    public function test_saving_unchanged_program_rules_does_not_duplicate_the_configuration_audit(): void
    {
        $program = $this->program('december-assistance');
        Livewire::test(EditProgram::class, ['program' => $program])
            ->set('form.agency', 'Updated Office')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('benefits.programs'));
        Livewire::test(EditProgram::class, ['program' => $program->fresh()])->call('save')->assertHasNoErrors();
        $this->assertSame(1, AuditLog::where('action', 'benefit.program_configured')->count());
        Livewire::test(EditProgram::class, ['program' => $program->fresh()])
            ->set('form.name', ' localized social pension ')->call('save')->assertHasErrors('form.name');
        $this->assertSame(1, AuditLog::where('action', 'benefit.program_configured')->count());
    }

    public function test_program_editor_cancellation_clears_edits_and_errors_without_saving(): void
    {
        $program = $this->program('december-assistance');
        Livewire::test(EditProgram::class, ['program' => $program])
            ->assertSet('programId', $program->id)
            ->assertSet('form.name', $program->name)
            ->assertSeeHtml('href="'.route('benefits.programs').'"')->assertSee('Cancel')
            ->set('form.name', '')
            ->call('save')->assertHasErrors(['form.name']);
        $this->get(route('benefits.programs.edit', $program))->assertOk()->assertSee($program->name);

        $this->assertSame($program->name, $program->fresh()->name);
        $this->assertSame(0, AuditLog::where('action', 'benefit.program_configured')->count());
    }

    public function test_program_directory_explains_milestone_amounts_and_supports_read_only_access(): void
    {
        $program = $this->program(Program::EXPANDED_CENTENARIANS);
        $program->update(['provisional' => true]);

        Livewire::test(Programs::class)
            ->assertSee('PHP 10,000.00 at 80, 85, 90, 95')
            ->assertDontSee('Provisional rules')
            ->assertSeeHtml('href="'.route('benefits.programs.edit', $program).'"');
        Livewire::test(EditProgram::class, ['program' => $program])
            ->assertSee('Milestone amounts')
            ->assertSet('form.milestones.0.age', 80)
            ->set('form.milestones.0.age', 81)->call('save')->assertHasErrors('form.milestones')
            ->set('form.milestones.0.age', 80)->set('form.milestones.0.amount', '10000.001')
            ->call('save')->assertHasErrors('form.milestones.0.amount')
            ->set('form.milestones.0.amount', '12500.50')->call('save')->assertHasNoErrors();
        $this->assertSame('12500.50', $program->fresh()->benefit_rules['milestones'][80]);

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(Programs::class)
            ->assertSee($program->assignmentName())
            ->assertDontSee('Edit program')
            ->assertDontSee('Save program');
    }

    public function test_program_directory_has_an_empty_state(): void
    {
        Program::query()->delete();

        Livewire::test(Programs::class)->assertSee('No programs recorded')->assertDontSee('Create program');
    }

    public function test_program_rule_changes_revalidate_assignments_and_drafts_while_preserving_claims(): void
    {
        $senior = $this->senior();
        $program = $this->program(Program::LOCAL_PENSION);
        $assignment = app(BenefitAssignment::class)->assign($senior, $program);
        $completed = $this->schedule(Program::LOCAL_PENSION, ['period_key' => '2026-H1']);
        $this->publishAndStart($completed);
        $payment = app(BenefitPayments::class)->claim($completed->entitlements()->sole(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        app(BenefitScheduling::class)->close($completed, true);
        $draft = $this->schedule(Program::LOCAL_PENSION, ['period_key' => '2026-H2']);
        $entry = $draft->entitlements()->sole();

        Livewire::test(EditProgram::class, ['program' => $program])
            ->set('form.age_min', 80)->call('save')->assertHasNoErrors();

        $this->assertSame('INACTIVE', $assignment->fresh()->status);
        $this->assertNotNull($draft->fresh()->preparation_failed_at);
        $this->assertNull($entry->fresh()->benefit_schedule_id);
        app(BenefitScheduling::class)->prepare($draft);
        $this->assertSame(0, $draft->entitlements()->count());
        $this->assertSame('500.00', $payment->fresh()->amount);
        $this->assertSame('CLOSED', $completed->fresh()->status);
        $this->assertSame(BenefitStatus::Claimed, $completed->entitlements()->sole()->status);
    }

    public function test_configured_manual_program_document_requirement_applies_in_the_masterlist(): void
    {
        $program = Program::create([
            'name' => 'Synthetic assistance', 'agency' => 'Synthetic office', 'status' => 'ACTIVE',
            'benefit_code' => 'custom-synthetic-assistance', 'benefit_rules' => ['cadence' => 'ANNUAL'],
        ]);
        $senior = $this->senior();
        Livewire::test(EditProgram::class, ['program' => $program])
            ->assertDontSee('Require a supporting document')
            ->set('form.assignment', 'manual')->assertSee('Require a supporting document')
            ->set('form.document_required', true)
            ->set('form.payout_month', 13)->call('save')->assertHasErrors('form.payout_month')
            ->set('form.payout_month', 12)->set('form.cutoff_date', '2026-12-10')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('12-10', $program->fresh()->benefit_rules['cutoff']);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $program->id)->assertSee('Program supporting document')
            ->call('reviewAssignment')->assertHasErrors('document');
    }

    public function test_messaging_uses_the_selected_payout_details_and_approved_batch_for_delivery(): void
    {
        Queue::fake();
        $senior = $this->senior();
        $outside = $this->senior();
        $schedule = $this->schedule(attributes: ['scheduled_at' => '2026-12-10 09:00', 'ends_at' => '2026-12-10 15:30', 'location' => 'Preview payout venue', 'barangay_ids' => [$senior->barangay_id]]);
        $this->publish($schedule);
        $this->get(route('sms.blasts.create'))->assertOk()->assertSee('Select a scheduled payout')->assertDontSee('Target barangay');
        $this->get(route('sms.blasts.create', ['general' => 1]))->assertOk()->assertSee('Target barangay');
        $this->get(route('sms.blasts.create', ['benefit_schedule_id' => $schedule->id]))->assertOk()->assertDontSee('Target barangay');
        $component = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id, 'smsOnly' => true])
            ->assertSee('Preview payout venue')->assertDontSee('Schedule recipients')
            ->assertSet('message', app(BenefitSms::class)->template($schedule))
            ->call('previewSms')->assertHasNoErrors();
        $this->assertSame(1, $component->get('preview')['eligible']);
        $this->assertDatabaseCount('sms_messages', 0);
        $component->set('smsApproved', true)->call('sendSms')->assertHasNoErrors();
        $message = SmsMessage::sole();
        $this->assertStringContainsString('Dec 10, 2026 9:00 AM - 3:30 PM (Philippine time)', $message->message);
        $this->assertStringContainsString('Location: Preview payout venue', $message->message);
        $this->assertStringNotContainsString('[AMOUNT]', $message->message);
        $this->assertSame($schedule->id, $message->blast->benefit_schedule_id);
        $this->assertNotSame($outside->id, $message->senior_citizen_id);
        $this->assertSame($schedule->entitlements()->sole()->id, $message->benefit_entitlement_id);
    }

    public function test_messaging_rejects_closed_schedules_and_admin_schedule_sending(): void
    {
        $schedule = $this->schedule();
        $schedule->update(['status' => 'CLOSED']);
        $this->get(route('sms.blasts.create', ['benefit_schedule_id' => $schedule->id]))->assertNotFound();
        $schedule = $this->schedule();
        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('sms.blasts.create', ['benefit_schedule_id' => $schedule->id]))->assertForbidden();
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_batch_form_blocks_reserved_barangays_and_uses_only_the_remaining_areas(): void
    {
        $first = $this->senior();
        $second = $this->senior();
        $schedule = $this->schedule(attributes: ['barangay_ids' => [$first->barangay_id], 'batch_name' => 'Batch 1']);
        $component = Livewire::test(Workspace::class, ['initialProgramId' => (string) $schedule->program_id, 'payoutMode' => true])
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Preview venue')->set('form.scheduled_at', '2026-12-10T13:00')->set('form.ends_at', '2026-12-10T15:00')
            ->assertSee('Assigned to Batch 1');
        $this->assertArrayHasKey($first->barangay_id, $component->viewData('reservedBarangays'));
        $component->set('form.barangay_ids', [$first->barangay_id])->call('createSchedule')->assertHasErrors('form.barangay_ids');
        $this->assertDatabaseCount('benefit_schedules', 1);
        $component->set('form.barangay_ids', [])->call('createSchedule')->assertHasNoErrors();
        $created = BenefitSchedule::latest('id')->first();
        $this->assertSame([$second->barangay_id], $created->barangay_ids);
        $this->assertDatabaseCount('benefit_schedules', 2);
    }

    public function test_cancelled_batches_release_barangays_and_other_periods_remain_available(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule(attributes: ['barangay_ids' => [$senior->barangay_id]]);
        $component = Livewire::test(Workspace::class, ['initialProgramId' => (string) $schedule->program_id]);
        $component->set('form.period_key', '2025');
        $this->assertSame([], $component->viewData('reservedBarangays'));
        app(BenefitScheduling::class)->cancel($schedule);
        $component->set('form.period_key', '2026');
        $this->assertSame([], $component->viewData('reservedBarangays'));
    }

    public function test_legacy_all_barangay_batches_block_the_whole_area_on_submission(): void
    {
        $senior = $this->senior();
        $schedule = $this->schedule();
        Livewire::test(Workspace::class, ['initialProgramId' => (string) $schedule->program_id])
            ->set('form.batch_name', 'Synthetic batch')->set('form.location', 'Preview venue')->set('form.scheduled_at', '2026-12-10T13:00')->set('form.ends_at', '2026-12-10T15:00')
            ->call('createSchedule')->assertHasErrors('form.barangay_ids');
        $this->assertDatabaseCount('benefit_schedules', 1);
    }

    private function senior(array $attributes = []): SeniorCitizen
    {
        $barangay = Barangay::create(['name' => 'Synthetic Barangay '.Barangay::count(), 'code' => 'T'.Barangay::count()]);

        return SeniorCitizen::unguarded(fn () => SeniorCitizen::create([
            'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Applicant '.SeniorCitizen::count(), 'birth_date' => '1950-01-01',
            'sex' => 'FEMALE', 'address' => 'Synthetic address', 'contact_number' => '+639171234567',
            'status' => 'VERIFIED', 'verified_at' => '2026-01-01', 'osca_id_number' => 'ID-'.SeniorCitizen::count(), 'id_generated_at' => '2026-01-01', ...$attributes,
        ]));
    }

    private function idPhoto(SeniorCitizen $senior): void
    {
        app(IdAssets::class)->save($senior, UploadedFile::fake()->createWithContent('synthetic.jpg', file_get_contents(base_path('tests/Fixtures/id-photo.jpg'))), 'PHOTO');
    }

    private function program(string $code): Program
    {
        $program = Program::where('benefit_code', $code)->sole();
        $program->update(['status' => 'ACTIVE']);

        return $program;
    }

    public function test_database_rejects_a_second_active_payment_but_preserves_reversal_history(): void
    {
        $this->senior();
        $schedule = $this->schedule();
        $this->publishAndStart($schedule);
        app(BenefitPayments::class)->claim($schedule->entitlements()->sole(), ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
        $payment = BenefitPayment::sole();

        try {
            DB::transaction(fn () => $payment->replicate()->fill(['reference_number' => 'PAY-SYNTHETIC-DUPLICATE'])->save());
            $this->fail('A second active payment must be rejected.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('benefit_payments', 1);
        $payment->replicate()->fill(['reference_number' => 'PAY-HISTORICAL-REVERSAL', 'reversed_at' => now(), 'reversal_reason' => 'Synthetic historical reversal'])->save();
        $this->assertDatabaseCount('benefit_payments', 2);
        $this->assertDatabaseHas('benefit_payments', ['reference_number' => 'PAY-HISTORICAL-REVERSAL', 'reversal_reason' => 'Synthetic historical reversal']);
    }

    private function claimForm(BenefitEntitlement $entry, string $type = 'SELF')
    {
        return Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')
            ->set('form.claimant_type', $type)->set('form.receipt_confirmed', true);
    }

    private function schedule(string $code = 'december-assistance', array $attributes = []): BenefitSchedule
    {
        $program = $this->program($code);

        return app(BenefitScheduling::class)->create($program, [
            'period_key' => '2026', 'eligibility_on' => today()->toDateString(), 'scheduled_at' => now()->subHour()->toDateTimeString(),
            'location' => 'Synthetic payout venue', 'barangay_ids' => [], 'allow_representative' => false,
            'amount' => $program->default_amount, 'available_funds' => '10000', ...$attributes,
        ]);
    }

    private function publishAndStart(BenefitSchedule $schedule): void
    {
        $this->publish($schedule);
        app(BenefitScheduling::class)->start($schedule);
    }

    private function publish(BenefitSchedule $schedule): void
    {
        app(BenefitScheduling::class)->publish($schedule);
    }
}
