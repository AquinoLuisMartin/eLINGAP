<?php

namespace Tests\Feature\SeniorCitizens;

use App\Livewire\Benefits\SeniorRecord;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\Beneficiary;
use App\Models\BenefitEntitlement;
use App\Models\PayoutSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\Benefits\BenefitAssignment;
use App\Services\Benefits\SeniorEligibilityRecord;
use App\Services\SeniorCitizens\IdCardLayout;
use App\Services\SeniorCitizens\IdCredential;
use App\Services\SeniorCitizens\IdOfficials;
use Database\Seeders\BenefitProgramSeeder;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OscaConsultationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_milestones_tab_keeps_registration_milestones_and_history_in_reading_order(bool $admin): void
    {
        $senior = $this->senior();
        $this->actingAs($admin ? User::factory()->admin()->create() : User::factory()->create());

        $this->get(route('senior-citizens.show', [$senior, 'section' => 'milestones']))->assertOk()
            ->assertSeeInOrder(['Senior Eligibility &amp; Benefits', 'Age Milestones', 'Benefit and Payment History'], false)
            ->assertDontSee('Registration & Benefits')->assertDontSee('Historical program enrollments')
            ->assertDontSee('TSS office request and verification note')->assertDontSee('Assign benefit')
            ->assertSee('No claimed benefits yet.')
            ->assertSee('Original period')->assertDontSee('Payment references');
    }

    public function test_senior_benefit_history_displays_only_claimed_entitlements(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $program = $this->program();
        foreach (['CLAIMED', 'PENDING', 'UNCLAIMED', 'UNPAID'] as $status) {
            BenefitEntitlement::create([
                'senior_citizen_id' => $senior->id, 'program_id' => $program->id, 'status' => $status,
                'period_key' => 'SYN-'.$status, 'eligibility_on' => today(), 'amount' => 500, 'rule_snapshot' => [],
            ]);
        }

        $this->get(route('senior-citizens.show', [$senior, 'section' => 'milestones']))->assertOk()
            ->assertSee('SYN-CLAIMED')->assertSee('>Claimed</td>', false)
            ->assertDontSee('SYN-PENDING')->assertDontSee('SYN-UNCLAIMED')->assertDontSee('SYN-UNPAID');
        $this->assertDatabaseCount('benefit_entitlements', 4);
    }

    public function test_age_milestones_show_live_eligibility_and_only_expanded_centenarian_claims(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 28)->setTime(12, 0));
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['birth_date' => '1936-11-29']);
        $expanded = $this->program(Program::EXPANDED_CENTENARIANS);
        $local = $this->program('december-assistance-90');
        foreach ([[$expanded, 80], [$local, 90]] as [$program, $age]) {
            $senior->benefitEntitlements()->create([
                'program_id' => $program->id, 'status' => 'CLAIMED', 'period_key' => 'AGE-'.$age, 'milestone_age' => $age,
                'eligibility_on' => today(), 'amount' => 10000, 'rule_snapshot' => [],
            ]);
        }
        $legacy = PayoutSchedule::create([
            'program_id' => $expanded->id, 'reference_number' => 'SYN-LEGACY-MILESTONE', 'scheduled_on' => '2021-12-01',
            'status' => 'COMPLETED', 'amount' => 10000, 'created_by' => auth()->id(),
        ]);
        $legacy->payouts()->create(['senior_citizen_id' => $senior->id, 'status' => 'RELEASED', 'amount' => 10000]);
        $page = route('senior-citizens.show', [$senior, 'section' => 'milestones']);

        $this->get($page)->assertOk()->assertSeeInOrder(['>80</span>', '>Claimed</span>', '>85</span>', '>Claimed</span>', '>90</span>', '>Upcoming</span>', '>95</span>', '>100</span>'], false)
            ->assertDontSee('90+</span>', false)->assertSee('Nov 29, 2026');

        $this->travel(1)->day();
        $this->get($page)->assertOk()->assertSeeInOrder(['>90</span>', '>Eligible</span>', '>95</span>'], false);

        $this->travel(1)->year();
        $this->travel(1)->day();
        $this->get($page)->assertOk()->assertSeeInOrder(['>90</span>', '>Claim window closed</span>', '>95</span>'], false);

        $senior->update(['status' => 'TRANSFERRED']);
        $this->get($page)->assertOk()->assertSeeInOrder(['>80</span>', '>Claimed</span>', '>85</span>', '>Claimed</span>', '>90</span>', '>Not eligible</span>'], false);
        $this->assertDatabaseCount('benefit_entitlements', 2);
    }

    public function test_registration_requires_contact_even_with_a_representative_number(): void
    {
        $senior = $this->senior();
        $this->actingAs(User::factory()->create());

        $this->post(route('senior-citizens.store'), [
            ...$this->registration($senior), 'contact_number' => '', 'representative_contact' => '09170000002',
        ])->assertSessionHasErrors('contact_number');

        $this->assertDatabaseCount('senior_citizens', 1);
    }

    public function test_distinct_middle_names_register_separately_and_full_identity_duplicates_are_rejected(): void
    {
        $senior = $this->senior(['middle_name' => 'Alpha']);
        $this->actingAs(User::factory()->create());
        $input = [...$this->registration($senior), 'middle_name' => 'Beta'];

        $this->post(route('senior-citizens.store'), $input)->assertSessionHasNoErrors();
        $this->post(route('senior-citizens.store'), [...$input, 'middle_name' => 'beta'])->assertSessionHasErrors('first_name');

        $this->assertDatabaseCount('senior_citizens', 2);
        $this->assertDatabaseHas('senior_citizens', ['middle_name' => 'BETA']);
    }

    public function test_profile_edits_check_middle_names_and_prevent_identity_collisions(): void
    {
        $first = $this->senior(['middle_name' => 'Alpha']);
        $second = $this->senior(['middle_name' => 'Beta']);
        $this->actingAs(User::factory()->create());

        $this->put(route('senior-citizens.update', $second), $this->registration($second))->assertSessionHasNoErrors();
        $this->put(route('senior-citizens.update', $second), $this->registration($first))->assertSessionHasErrors('first_name');

        $this->assertSame('BETA', $second->fresh()->middle_name);
    }

    public function test_masterlist_filters_programs_and_pensions_and_searches_middle_names(): void
    {
        $this->actingAs(User::factory()->create());
        $assigned = $this->senior(['middle_name' => 'Searchable', 'has_national_pension' => true]);
        $unassigned = $this->senior(['middle_name' => 'Other']);
        $program = $this->program();
        app(BenefitAssignment::class)->assign($assigned, $program);

        $this->get(route('senior-citizens.index', ['program_id' => $program->id, 'sort' => 'benefits', 'direction' => 'asc']))
            ->assertViewHas('seniorCitizens', fn ($records) => $records->modelKeys() === [$assigned->id])->assertSee('Pensioner')->assertSee($program->name);
        $this->get(route('senior-citizens.index', ['benefit' => 'NONE']))
            ->assertViewHas('seniorCitizens', fn ($records) => $records->modelKeys() === [$unassigned->id]);
        $this->get(route('senior-citizens.index', ['benefit' => 'PENSIONER', 'search' => 'searchable']))
            ->assertViewHas('seniorCitizens', fn ($records) => $records->modelKeys() === [$assigned->id]);
    }

    public function test_masterlist_sorts_program_names_and_rejects_sql_sort_input(): void
    {
        $this->actingAs(User::factory()->create());
        $first = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $second = $this->senior();
        app(BenefitAssignment::class)->assign($first, $this->program(Program::OCTOBER));
        app(BenefitAssignment::class)->assign($second, $this->program('december-assistance'));

        $this->get(route('senior-citizens.index', ['sort' => 'benefits', 'direction' => 'asc']))
            ->assertViewHas('seniorCitizens', fn ($records) => $records->modelKeys() === [$second->id, $first->id]);
        $this->getJson(route('senior-citizens.index', ['sort' => 'id; drop table senior_citizens', 'direction' => 'sideways']))
            ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'direction']);
        $this->assertDatabaseCount('senior_citizens', 2);
    }

    #[TestWith(['id_generated_at'])]
    #[TestWith(['osca_id_number'])]
    #[TestWith(['verified_at'])]
    public function test_benefit_assignment_requires_verification_and_generated_id(string $missing): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior([$missing => null]);
        $program = $this->program();

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->set('programId', (string) $program->id)
            ->call('reviewAssignment')->assertStatus(422);
        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_staff_can_assign_once_and_admin_cannot_assign(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $senior = $this->senior(['is_indigent' => true, 'classification_verified_at' => now()]);
        $program = $this->program(Program::OCTOBER);

        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->set('programId', (string) $program->id)->call('reviewAssignment')->assertHasNoErrors()->assertSee($program->name);
        $this->assertDatabaseCount('beneficiaries', 0);
        $component->call('confirmAssignment')->assertHasNoErrors()->assertSet('assignmentReview', null)
            ->assertSee('Program assignment saved successfully.')->assertDontSee('Confirm Program Assignment');
        app(BenefitAssignment::class)->assign($senior, $program);

        $this->assertDatabaseCount('beneficiaries', 1);
        $this->assertDatabaseHas('beneficiaries', ['senior_citizen_id' => $senior->id, 'program_id' => $program->id, 'assigned_by' => $staff->id]);
        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->set('programId', (string) $program->id)->call('reviewAssignment')->assertForbidden();
    }

    public function test_classification_requires_generated_id(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['id_generated_at' => null]);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->call('reviewClassifications')->call('saveClassifications')->assertStatus(422);

        $this->assertNull($senior->fresh()->classification_verified_at);
    }

    public function test_classification_form_shows_only_bedridden_and_indigent(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['has_national_pension' => true]);
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('programId', (string) $this->program(Program::OCTOBER)->id)
            ->assertSee('Bedridden')->assertSee('Indigent')
            ->assertDontSee('Receives national pension')->assertDontSee('Receives local pension')->assertDontSee('Choose only one social pension.');

        $component->set('classifications.has_local_pension', true)
            ->call('reviewClassifications')->assertHasErrors('classifications')->assertSet('classificationReview', null)
            ->set('classifications', ['is_bedridden' => false, 'is_indigent' => true])
            ->call('reviewClassifications')->call('saveClassifications')->assertHasNoErrors();
        $this->assertTrue($senior->fresh()->is_indigent);
        $this->assertTrue($senior->fresh()->has_national_pension);
        $this->assertFalse($senior->fresh()->has_local_pension);
    }

    #[TestWith([Program::TSS, 'unsupported.docx', 'application/zip', 1])]
    #[TestWith([Program::NATIONAL_PENSION, 'oversized.pdf', 'application/pdf', 10241])]
    #[TestWith([Program::TSS, 'disguised.pdf', 'image/gif', 1])]
    public function test_benefit_upload_shows_requirements_and_rejects_invalid_files(string $code, string $filename, string $mime, int $size): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $program = $this->program($code);
        $automaticProgram = $this->program('december-assistance');
        app(BenefitAssignment::class)->assign($senior, $automaticProgram);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->assertSeeHtml('<li>'.e($automaticProgram->name).'</li>')
            ->set('programId', (string) $program->id)
            ->assertSee('Supported formats: JPG, PNG, PDF, WEBP. Maximum file size: 10 MB.')
            ->set('document', UploadedFile::fake()->create($filename, $size, $mime))
            ->assertHasErrors('document')->assertSet('assignmentReview', null);

        $this->assertDatabaseEmpty('senior_citizen_documents');
    }

    #[TestWith(['has_national_pension', Program::LOCAL_PENSION])]
    #[TestWith(['has_local_pension', Program::NATIONAL_PENSION])]
    public function test_an_existing_pension_classification_blocks_assignment_to_the_other_pension(string $existing, string $oppositeProgram): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior([$existing => true]);
        $program = $this->program($oppositeProgram);

        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id]);
        if ($oppositeProgram === Program::NATIONAL_PENSION) {
            $component->assertSeeHtml('value="'.$program->id.'" disabled');
        } else {
            $component->assertDontSeeHtml('value="'.$program->id.'"');
        }
        $component
            ->set('programId', (string) $program->id)->call('reviewAssignment')->assertHasErrors('programId');
        $this->post(route('programs.beneficiaries.store', $program), ['program_id' => $program->id, 'senior_citizen_id' => $senior->id, 'enrolled_on' => today()->toDateString()])
            ->assertSessionHasErrors('programId');
        $this->assertDatabaseEmpty('beneficiaries');
    }

    public function test_service_rejects_a_conflicting_pension_classification(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $program = $this->program(Program::NATIONAL_PENSION);
        $senior->documents()->create(['document_type' => 'NATIONAL_PENSION_SUPPORT', 'path' => 'synthetic-pension.pdf', 'original_name' => 'synthetic-pension.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => auth()->id()]);
        app(BenefitAssignment::class)->assign($senior, $program);

        try {
            app(SeniorEligibilityRecord::class)->classify($senior, ['is_bedridden' => false, 'is_indigent' => false, 'has_local_pension' => true]);
            $this->fail('The local pension classification should conflict with the national pension assignment.');
        } catch (ValidationException $exception) {
            $this->assertSame([BenefitAssignment::PENSION_CONFLICT], $exception->errors()['pension']);
        }
        $this->assertFalse($senior->fresh()->has_local_pension);
        $this->assertSame($program->id, $senior->activeAssignments()->sole()->program_id);
    }

    public function test_classification_review_and_cancel_do_not_save_the_selected_changes(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();

        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('classifications.is_indigent', true)->call('reviewClassifications')
            ->assertSee('Confirm Classifications')->assertSee('Confirm & Save');
        $this->assertFalse($senior->fresh()->is_indigent);
        $component->call('cancelClassificationReview')->assertDontSee('Confirm Classifications')
            ->assertSet('classifications.is_indigent', true);

        $this->assertFalse($senior->fresh()->is_indigent);
        $this->assertNull($senior->fresh()->classification_verified_at);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'senior_citizen.classifications_verified']);
    }

    public function test_confirming_classifications_saves_reviewed_values_and_preserves_hidden_tss_verification(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $senior = $this->senior(['has_local_pension' => true, 'tss_request' => 'Synthetic existing office verification.',
            'tss_verified_at' => '2026-10-01 09:00:00', 'tss_verified_by' => $staff->id]);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])
            ->set('classifications.is_bedridden', true)
            ->call('reviewClassifications')->call('saveClassifications')->assertHasNoErrors()
            ->assertDontSee('Confirm Classifications')->assertSee('Classifications saved successfully.');

        $senior->refresh();
        $this->assertTrue($senior->is_bedridden);
        $this->assertTrue($senior->has_local_pension);
        $this->assertFalse($senior->is_indigent);
        $this->assertSame('Synthetic existing office verification.', $senior->tss_request);
        $this->assertSame('2026-10-01 09:00:00', $senior->tss_verified_at->toDateTimeString());
        $this->assertSame($staff->id, $senior->tss_verified_by);
        $this->assertSame($staff->id, $senior->classification_verified_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'senior_citizen.classifications_verified', 'auditable_id' => $senior->id]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_classifications_cannot_save_without_a_current_review(bool $changeAfterReview): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $component = Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id]);
        if ($changeAfterReview) {
            $component->call('reviewClassifications')->assertSee('No classifications selected.')
                ->set('classifications.is_indigent', true);
        }

        $component->call('saveClassifications')->assertStatus(422);

        $this->assertFalse($senior->fresh()->is_indigent);
        $this->assertNull($senior->fresh()->classification_verified_at);
    }

    public function test_read_only_admin_cannot_open_classification_review(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $senior = $this->senior();

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->call('reviewClassifications')->assertForbidden();

        $this->assertNull($senior->fresh()->classification_verified_at);
    }

    public function test_external_transfer_records_requester_and_cancels_local_id_and_benefits(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $senior = $this->senior();
        $credential = app(IdCredential::class)->createForIssued($senior);
        app(BenefitAssignment::class)->assign($senior, $this->program());

        $this->post(route('senior-citizens.transfers.store', $senior), [...$this->externalTransfer(), 'reason' => 'Synthetic relocation'])->assertSessionHasNoErrors()->assertRedirect();

        $transfer = $senior->transfers()->sole();
        $this->assertSame('TRANSFERRED', $senior->fresh()->status->value);
        $this->assertSame('SYNTHETIC REQUESTER', $transfer->requester_name);
        $this->assertSame('CHILD', $transfer->requester_relationship);
        $this->assertSame('SYNTHETIC RELOCATION', $transfer->reason);
        $this->assertSame('Synthetic street, Synthetic origin, Santa Maria, Bulacan', $transfer->previous_location);
        $this->assertSame('SYNTHETIC DESTINATION STREET, SYNTHETIC DESTINATION BARANGAY, SYNTHETIC MUNICIPALITY, SYNTHETIC PROVINCE', $transfer->destination);
        $this->assertSame($staff->id, $transfer->recorded_by);
        $this->assertSame('INACTIVE', Beneficiary::sole()->status);
        $this->assertFalse(app(IdCredential::class)->valid($credential->fresh()));
        $this->post(route('senior-id.print', $senior), ['paper' => 'short', 'purpose' => 'REPRINT'])->assertStatus(422);
        $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))->assertSee('Transfer history')->assertSee($transfer->destination)->assertSee('Certificate of Cancellation');
        $this->assertDatabaseHas('senior_citizen_histories', ['senior_citizen_id' => $senior->id, 'action' => 'transferred']);
    }

    public function test_internal_transfer_updates_address_and_retains_immutable_origin_history(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $barangay = Barangay::create(['name' => 'Synthetic destination', 'code' => 'DEST']);
        $input = ['type' => 'INTERNAL', 'requested_by' => 'SELF', 'barangay_id' => $barangay->id, 'destination_address' => 'Synthetic next street', 'transferred_on' => today()->toDateString()];

        $this->post(route('senior-citizens.transfers.store', $senior), $input)->assertSessionHasNoErrors();
        $first = $senior->transfers()->sole();
        $this->post(route('senior-citizens.transfers.store', $senior), [...$input, 'destination_address' => 'Synthetic final street'])->assertSessionHasNoErrors();

        $this->assertSame('VERIFIED', $senior->fresh()->status->value);
        $this->assertSame($barangay->id, $senior->fresh()->barangay_id);
        $this->assertSame('SYNTHETIC FINAL STREET', $senior->fresh()->address);
        $this->assertSame($senior->full_name, $first->requester_name);
        $this->assertSame('Synthetic street, Synthetic origin, Santa Maria, Bulacan', $first->fresh()->previous_location);
        $this->assertDatabaseCount('senior_citizen_transfers', 2);
        $response = $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))
            ->assertSee('Transfer history')->assertSee('Previous location</dt>', false)
            ->assertSee('Synthetic street, Synthetic origin, Santa Maria, Bulacan');
        $this->assertSame(1, substr_count($response->getContent(), 'id="transfers"'));
        $this->assertSame(1, substr_count($response->getContent(), 'action="'.route('senior-citizens.transfers.store', $senior).'"'));

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $formScope = $xpath->query('//form[@x-ref="transferForm"]/ancestor-or-self::*[@x-data][1]')->item(0);
        $dialogScope = $xpath->query('//dialog[@x-ref="transferDialog"]/ancestor-or-self::*[@x-data][1]')->item(0);
        $this->assertNotNull($formScope);
        $this->assertSame($formScope, $dialogScope);
    }

    #[TestWith(['Synthetic street', 'Synthetic street, Synthetic origin, Santa Maria, Bulacan'])]
    #[TestWith(['Synthetic street, SYNTHETIC ORIGIN, santa maria, BULACAN', 'Synthetic street, Synthetic origin, Santa Maria, Bulacan'])]
    #[TestWith(['123-SYNTHETIC ORIGIN', '123-SYNTHETIC ORIGIN, Synthetic origin, Santa Maria, Bulacan'])]
    #[TestWith([', , Synthetic street, , Santa   Maria, Bulacan,', 'Synthetic street, Synthetic origin, Santa Maria, Bulacan'])]
    #[TestWith(['', 'Synthetic origin, Santa Maria, Bulacan'])]
    public function test_transfer_form_displays_complete_current_location_without_duplicate_locality(string $address, string $expected): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['address' => $address]);

        $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))
            ->assertSee('Current location: '.$expected.'</p>', false)
            ->assertSee('Current location</dt>', false)
            ->assertSee('Confirm record transfer')
            ->assertSee('Confirm transfer')
            ->assertSee('Transfer date')
            ->assertSee(':required="type === \'EXTERNAL\'"', false);

        $this->assertSame($address, $senior->fresh()->address);
        $this->assertDatabaseCount('senior_citizen_transfers', 0);
    }

    public function test_current_location_omits_missing_office_components_without_extra_commas(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['address' => 'Synthetic street']);
        SystemConfiguration::query()->whereIn('key', ['municipality', 'province'])->delete();

        $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))
            ->assertSee('Current location: Synthetic street, Synthetic origin</p>', false);

        $this->assertSame('Synthetic street', $senior->fresh()->address);
        $this->assertDatabaseCount('senior_citizen_transfers', 0);
    }

    public function test_transfer_rejects_missing_destination_and_requester(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();

        $this->post(route('senior-citizens.transfers.store', $senior), ['type' => 'EXTERNAL', 'requested_by' => 'OTHER', 'transferred_on' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors(['requester_name', 'requester_relationship', 'destination_address', 'destination_barangay', 'destination_municipality', 'destination_province']);

        $this->assertDatabaseCount('senior_citizen_transfers', 0);
        $this->assertSame('VERIFIED', $senior->fresh()->status->value);
    }

    public function test_self_requested_transfer_preserves_long_valid_full_names(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['first_name' => str_repeat('A', 100), 'middle_name' => str_repeat('B', 100), 'last_name' => str_repeat('C', 100)]);

        $this->post(route('senior-citizens.transfers.store', $senior), [...$this->externalTransfer(), 'requested_by' => 'SELF'])->assertSessionHasNoErrors();

        $this->assertSame($senior->full_name, $senior->transfers()->sole()->requester_name);
    }

    public function test_admin_cannot_record_transfers_and_guest_requires_login(): void
    {
        $senior = $this->senior();
        $this->post(route('senior-citizens.transfers.store', $senior), $this->externalTransfer())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('senior-citizens.transfers.store', $senior), $this->externalTransfer())->assertForbidden();
        $this->assertDatabaseCount('senior_citizen_transfers', 0);
    }

    public function test_transfer_history_escapes_requester_and_destination_content(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $unsafe = '<SCRIPT>SYNTHETIC</SCRIPT>';

        $this->post(route('senior-citizens.transfers.store', $senior), [...$this->externalTransfer(), 'requester_name' => $unsafe, 'destination_address' => $unsafe])->assertSessionHasNoErrors();

        $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))->assertSee($unsafe)->assertDontSee($unsafe, false);
    }

    public function test_internal_transfers_cannot_generate_a_cancellation_certificate(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $this->post(route('senior-citizens.transfers.store', $senior), [
            'type' => 'INTERNAL', 'requested_by' => 'SELF', 'barangay_id' => $senior->barangay_id,
            'destination_address' => 'Synthetic next street', 'transferred_on' => today()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->post(route('senior-citizens.transfers.certificate', [$senior, $senior->transfers()->sole()->id]))->assertStatus(422);

        $this->assertDatabaseMissing('audit_logs', ['action' => 'senior_citizen.cancellation_certificate_generated']);
    }

    public function test_external_transfer_cannot_target_santa_maria_bulacan(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        SystemConfiguration::where('key', 'municipality')->update(['value' => 'Sta. Maria']);

        $this->post(route('senior-citizens.transfers.store', $senior), [...$this->externalTransfer(),
            'destination_municipality' => 'Santa Maria', 'destination_province' => 'Bulacan',
        ])->assertSessionHasErrors('destination_municipality');

        $this->assertSame('VERIFIED', $senior->fresh()->status->value);
        $this->assertDatabaseCount('senior_citizen_transfers', 0);
    }

    public function test_transferred_record_cannot_be_archived_to_revalidate_its_id(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $credential = app(IdCredential::class)->createForIssued($senior);
        $this->post(route('senior-citizens.transfers.store', $senior), $this->externalTransfer())->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create());

        $this->delete(route('administration.senior-citizens.destroy', $senior))->assertForbidden();

        $this->assertSame('TRANSFERRED', $senior->fresh()->status->value);
        $this->assertFalse(app(IdCredential::class)->valid($credential->fresh()));
    }

    public function test_correcting_a_death_declaration_preserves_external_cancellation(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $this->post(route('senior-citizens.transfers.store', $senior), $this->externalTransfer())->assertSessionHasNoErrors();
        $senior->update(['status' => 'DECEASED', 'died_on' => today(), 'death_declared_at' => now()]);
        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create());

        $this->patch(route('senior-citizens.death.correct', $senior), ['reason' => 'Synthetic mistaken declaration'])->assertSessionHasNoErrors();

        $this->assertSame('TRANSFERRED', $senior->fresh()->status->value);
        $this->assertNull($senior->fresh()->died_on);
        $this->assertDatabaseHas('audit_logs', ['action' => 'senior_citizen.deceased_corrected', 'auditable_id' => $senior->id]);
    }

    public function test_transfer_dates_cannot_reverse_existing_history(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 1));
        $this->actingAs(User::factory()->create());
        $senior = $this->senior();
        $this->travel(2)->days();
        $input = ['type' => 'INTERNAL', 'requested_by' => 'SELF', 'barangay_id' => $senior->barangay_id, 'destination_address' => 'Synthetic next street', 'transferred_on' => '2026-10-03'];
        $this->post(route('senior-citizens.transfers.store', $senior), $input)->assertSessionHasNoErrors();

        $this->travelBack();
        $this->travelTo(now()->setDate(2026, 10, 2));
        $this->post(route('senior-citizens.transfers.store', $senior), $input)->assertSessionHasErrors('transferred_on');

        $this->assertDatabaseCount('senior_citizen_transfers', 1);
    }

    #[TestWith(['INTERNAL', null])]
    #[TestWith(['EXTERNAL', null])]
    #[TestWith(['INTERNAL', '2000-01-01'])]
    #[TestWith(['EXTERNAL', '2099-01-01'])]
    public function test_transfer_date_is_recorded_automatically_and_cannot_be_overridden(string $type, ?string $submittedDate): void
    {
        $this->travelTo(now()->setDate(2026, 11, 12)->setTime(14, 30));
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $senior = $this->senior();
        $input = [...$this->externalTransfer(), 'type' => $type, 'barangay_id' => $senior->barangay_id];
        unset($input['transferred_on']);
        if ($submittedDate !== null) {
            $input['transferred_on'] = $submittedDate;
        }
        $this->get(route('senior-citizens.show', [$senior, 'section' => 'transfers']))
            ->assertDontSee('name="transferred_on"', false);

        $this->post(route('senior-citizens.transfers.store', $senior), $input)->assertSessionHasNoErrors();

        $transfer = $senior->transfers()->sole();
        $this->assertSame('2026-11-12', $transfer->transferred_on->toDateString());
        $this->assertSame('2026-11-12 14:30:00', $transfer->created_at->format('Y-m-d H:i:s'));
        $this->assertSame($staff->id, $transfer->recorded_by);
        $this->assertDatabaseHas('senior_citizen_histories', ['senior_citizen_id' => $senior->id, 'action' => 'transferred']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'senior_citizen.transferred', 'auditable_id' => $senior->id]);
    }

    public function test_legacy_enrollment_cannot_bypass_staff_role_or_id_issuance(): void
    {
        $senior = $this->senior(['id_generated_at' => null]);
        $program = $this->program();
        $input = ['program_id' => $program->id, 'senior_citizen_id' => $senior->id, 'enrolled_on' => today()->toDateString()];
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('programs.beneficiaries.store', $program), $input)->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->create());

        $this->post(route('programs.beneficiaries.store', $program), $input)->assertSessionHasErrors('senior_citizen_id');

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    public function test_certificate_is_scoped_to_external_transfer_and_preserves_snapshot(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->officials();
        $senior = $this->senior();
        $this->post(route('senior-citizens.transfers.store', $senior), $this->externalTransfer())->assertSessionHasNoErrors();
        $transfer = $senior->transfers()->sole();
        $senior->update(['first_name' => 'Changed']);
        SystemConfiguration::query()->whereIn('key', ['office_name', 'organization_name', 'municipality', 'province'])->delete();

        $response = $this->post(route('senior-citizens.transfers.certificate', [$senior, $transfer->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        [$logoWidth, $logoHeight] = getimagesize(public_path('images/eLINGAP.png'));
        $this->assertMatchesRegularExpression("~/Subtype /Image\\s+/Width {$logoWidth}\\s+/Height {$logoHeight}\\b~", $response->getContent());
        $this->assertSame('Synthetic Applicant', $transfer->fresh()->senior_name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'senior_citizen.cancellation_certificate_generated', 'auditable_id' => $senior->id]);
        $other = $this->senior();
        $this->post(route('senior-citizens.transfers.certificate', [$other, $transfer->id]))->assertNotFound();
        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('senior-citizens.transfers.certificate', [$senior, $transfer->id]))->assertForbidden();
    }

    #[TestWith(['short'])]
    #[TestWith(['long'])]
    #[TestWith(['a4'])]
    public function test_four_complete_ids_fit_on_one_sheet_at_original_dimensions(string $paper): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->officials();
        $cards = [];
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $senior = $this->senior();
            $ids[] = $senior->id;
            app(IdCredential::class)->createForIssued($senior);
            $cards[] = app(IdCardLayout::class)->data($senior);
        }
        $options = new Options;
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        [$width, $height] = IdCardLayout::PAPERS[$paper];
        $pdf->setPaper([0, 0, $width * 72 / 25.4, $height * 72 / 25.4]);
        $pdf->loadHtml(view('senior-citizens.ids.pdf', [...compact('cards'), 'printLayout' => 'batch'])->render());
        $sides = 0;
        $photos = 0;
        $pdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$sides, &$photos): void {
            $node = $frame->get_node();
            if (! $node instanceof \DOMElement) {
                return;
            }
            $box = $frame->get_border_box();
            if ($node->getAttribute('class') === 'id-card') {
                $sides++;
                $this->assertEqualsWithDelta(85.6 * 72 / 25.4, $box['w'], 0.02);
                $this->assertEqualsWithDelta(53.98 * 72 / 25.4, $box['h'], 0.02);
            }
            if ($node->getAttribute('class') === 'id-photo') {
                $photos++;
                $opening = $frame->get_content_box();
                $this->assertEqualsWithDelta(72, $opening['w'], 0.02);
                $this->assertEqualsWithDelta(72, $opening['h'], 0.02);
                $this->assertEqualsWithDelta($box['w'], $box['h'], 0.02);
            }
        }]]);

        $pdf->render();

        $this->assertSame(8, $sides);
        $this->assertSame(4, $photos);
        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $this->post(route('senior-id.batch-print'), ['senior_ids' => $ids, 'paper' => $paper, 'purpose' => 'FIRST_PRINT', 'reviewed' => true])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(4, AuditLog::where('action', 'senior_citizen.id_print_generated')->count());
    }

    public function test_batch_print_requires_review_and_rejects_duplicate_selection(): void
    {
        $this->actingAs(User::factory()->create());
        $senior = $this->senior(['id_generated_at' => null]);
        $input = ['senior_ids' => [$senior->id], 'paper' => 'a4', 'purpose' => 'FIRST_PRINT'];

        $this->post(route('senior-id.batch-print'), $input)->assertSessionHasErrors('reviewed');
        $this->post(route('senior-id.batch-print'), [...$input, 'senior_ids' => [$senior->id, $senior->id]])->assertSessionHasErrors('senior_ids.0');
        $this->post(route('senior-id.batch-print'), [...$input, 'senior_ids' => array_fill(0, 5, $senior->id)])->assertSessionHasErrors('senior_ids');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'senior_citizen.id_print_generated']);
    }

    public function test_admin_cannot_batch_print_and_inactive_program_cannot_be_assigned(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $senior = $this->senior();
        $this->post(route('senior-id.batch-print'), ['senior_ids' => [$senior->id], 'paper' => 'a4', 'purpose' => 'REPRINT'])->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->create());
        $program = $this->program();
        $program->update(['status' => 'UPCOMING']);

        Livewire::test(SeniorRecord::class, ['seniorId' => $senior->id])->set('programId', (string) $program->id)->call('reviewAssignment')->assertHasErrors('programId');

        $this->assertDatabaseCount('beneficiaries', 0);
    }

    private function senior(array $overrides = []): SeniorCitizen
    {
        foreach (['municipality' => 'Santa Maria', 'province' => 'Bulacan', 'office_name' => 'Synthetic office', 'organization_name' => 'Municipality of Santa Maria'] as $key => $value) {
            if (! SystemConfiguration::query()->where('key', $key)->exists()) {
                SystemConfiguration::forceCreate(['key' => $key, 'value' => $value]);
            }
        }

        $barangay = Barangay::firstOrCreate(['code' => 'SYN-ORIGIN'], ['name' => 'Synthetic origin']);
        $number = SeniorCitizen::count();

        return SeniorCitizen::unguarded(fn () => SeniorCitizen::create([
            'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Applicant', 'birth_date' => '1950-01-01',
            'sex' => 'FEMALE', 'address' => 'Synthetic street', 'contact_number' => '+639170000001',
            'status' => 'VERIFIED', 'verified_at' => now(), 'id_generated_at' => now(), 'osca_id_number' => 'SYN-ID-'.$number,
            ...$overrides,
        ]));
    }

    private function program(string $code = 'december-assistance'): Program
    {
        $this->seed(BenefitProgramSeeder::class);
        $program = Program::where('benefit_code', $code)->sole();
        $program->update(['status' => 'ACTIVE']);

        return $program;
    }

    private function registration(SeniorCitizen $senior): array
    {
        return [
            ...$senior->only(['barangay_id', 'first_name', 'middle_name', 'last_name', 'address', 'sex', 'contact_number']),
            'birth_date' => $senior->birth_date->toDateString(), 'requirements_status' => 'REVIEW',
            'requirements_checks' => ['identity' => false, 'residency' => false, 'authorization' => false], 'review_reason' => 'Synthetic document review',
        ];
    }

    private function externalTransfer(): array
    {
        return ['type' => 'EXTERNAL', 'requested_by' => 'OTHER', 'requester_name' => 'Synthetic Requester', 'requester_relationship' => 'Child',
            'destination_municipality' => 'Synthetic municipality', 'destination_province' => 'Synthetic province', 'destination_barangay' => 'Synthetic destination barangay',
            'destination_address' => 'Synthetic destination street', 'transferred_on' => today()->toDateString()];
    }

    private function officials(): void
    {
        app(IdOfficials::class)->save(['osca_head_name' => 'Synthetic Head', 'municipal_mayor_name' => 'Synthetic Mayor'], [
            'municipal_seal' => UploadedFile::fake()->createWithContent('seal.jpg', file_get_contents(base_path('tests/Fixtures/id-photo.jpg'))),
        ]);
    }
}
