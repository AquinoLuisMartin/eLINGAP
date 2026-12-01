<?php

namespace Tests\Feature\Sms;

use App\Models\Barangay;
use App\Models\Beneficiary;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\SmsBlast;
use App\Models\SmsMessage;
use App\Models\SmsTemplate;
use App\Models\User;
use Database\Seeders\BenefitProgramSeeder;
use Database\Seeders\DecemberSmsTemplateSeeder;
use Database\Seeders\ProgramSmsTemplateSeeder;
use Database\Seeders\SampleSmsBroadcastSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class SmsDemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_december_template_update_renames_the_legacy_template_and_creates_the_other_tiers(): void
    {
        $this->seed(BenefitProgramSeeder::class);
        $existingTemplates = SmsTemplate::count();
        $legacy = SmsTemplate::create([
            'name' => 'Annual December Senior Assistance',
            'body' => "OSCA | Annual December Senior Assistance\nPamamahagi ng taunang tulong pinansyal sa mga nakumpirmang benepisyaryo ngayong Disyembre.\nPetsa: [Petsa]",
            'is_active' => true,
        ]);

        $this->seed(DecemberSmsTemplateSeeder::class);
        $this->seed(DecemberSmsTemplateSeeder::class);

        $this->assertDatabaseCount('sms_templates', $existingTemplates + 3);
        $response = $this->actingAs(User::factory()->create())->get(route('sms.blasts.create'))->assertOk();
        $templates = $response->viewData('templates');
        foreach (['december-assistance' => '60–89', 'december-assistance-90' => '90', 'december-assistance-100' => '100'] as $code => $tier) {
            $program = Program::where('benefit_code', $code)->sole();
            $template = $templates->where('program_id', $program->id)->sole();
            $this->assertSame("December Assistance Program ({$tier})", $template->name);
            $this->assertStringContainsString("{$tier} taong gulang", $template->body);
        }
        $this->assertSame('December Assistance Program (60–89)', $legacy->fresh()->name);
        $response->assertDontSee('Annual December Senior Assistance');
    }

    public function test_program_templates_are_visible_and_rerunning_preserves_saved_text(): void
    {
        $this->seed(BenefitProgramSeeder::class);
        Program::create(['name' => 'Inactive sample program', 'agency' => 'OSCA', 'status' => 'COMPLETED']);

        $this->seed(ProgramSmsTemplateSeeder::class);

        $this->assertDatabaseCount('sms_templates', 10);
        $this->assertDatabaseMissing('sms_templates', ['name' => 'Inactive sample program - Iskedyul']);
        $template = SmsTemplate::where('name', 'T.S.S. - Tulong sa Senior')->sole();
        $this->assertStringContainsString('Pagsusuri ng inyong kahilingan', $template->body);
        foreach (SmsTemplate::whereNotNull('program_id')->get() as $saved) {
            foreach (['[Petsa]', '[Oras]', '[Lugar/Venue]', 'OSCA ID o valid ID', 'authorization letter', 'Dumating sa oras', 'Walang bayad'] as $required) {
                $this->assertStringContainsString($required, $saved->body);
            }
            $this->assertNotNull($saved->program_id);
            $this->assertLessThan(650, mb_strlen($saved->body));
        }
        $template->update(['body' => 'Office-approved custom wording.', 'is_active' => false]);

        $this->seed(ProgramSmsTemplateSeeder::class);

        $this->assertDatabaseCount('sms_templates', 10);
        $this->assertDatabaseHas('sms_templates', ['id' => $template->id, 'body' => 'Office-approved custom wording.', 'is_active' => false]);
        $this->actingAs(User::factory()->create())->get(route('sms.templates.index'))
            ->assertSee('Office-approved custom wording.')->assertDontSee(' - Iskedyul')->assertDontSee(' - Mga kinakailangan');
    }

    public function test_consolidation_retires_fragments_in_both_views_without_changing_sent_messages(): void
    {
        $this->seed(BenefitProgramSeeder::class);
        $this->actingAs($staff = User::factory()->create());
        $program = Program::where('benefit_code', 'tss')->sole();
        $old = SmsTemplate::create(['name' => $program->name.' - Iskedyul', 'body' => 'Previous saved schedule wording', 'is_active' => true]);
        SmsTemplate::create(['name' => $program->name.' - Mga kinakailangan', 'body' => 'Previous requirements wording', 'is_active' => true]);
        $message = SmsMessage::create(['sms_template_id' => $old->id, 'recipient_number' => '+639170000001', 'message' => $old->body, 'status' => 'SENT', 'created_by' => $staff->id]);

        $this->seed(ProgramSmsTemplateSeeder::class);
        $this->seed(ProgramSmsTemplateSeeder::class);

        $canonical = SmsTemplate::where('program_id', $program->id)->sole();
        $this->assertSame($canonical->id, $old->fresh()->superseded_by_id);
        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame('Previous saved schedule wording', $message->fresh()->message);
        $this->assertSame($old->id, $message->fresh()->sms_template_id);
        $this->assertDatabaseCount('sms_templates', 12);
        $this->get(route('sms.templates.index'))->assertOk()->assertDontSee('Previous saved schedule wording')->assertDontSee(' - Iskedyul')->assertDontSee(' - Mga kinakailangan');
        $compose = $this->get(route('sms.blasts.create'))->assertOk();
        $this->assertCount(9, $compose->viewData('templates'));
        $this->assertSame($canonical->body, $compose->viewData('templates')->where('program_id', $program->id)->sole()->body);
    }

    public function test_broadcast_history_matches_synthetic_program_beneficiaries_without_sending_sms(): void
    {
        $this->freezeTime();
        $staff = User::factory()->create();
        $program = Program::create(['name' => 'Synthetic assistance', 'agency' => 'OSCA', 'status' => 'ACTIVE']);
        $barangay = Barangay::create(['code' => 'MOCK-SMS', 'name' => 'Synthetic barangay']);
        foreach (['SYNTHETIC ADDRESS - NOT A RESIDENCE', 'Ordinary address'] as $address) {
            $senior = SeniorCitizen::create([
                'barangay_id' => $barangay->id, 'first_name' => 'SYNTHETIC', 'last_name' => 'BENEFICIARY',
                'birth_date' => '1950-01-01', 'sex' => 'FEMALE', 'address' => $address, 'status' => 'VERIFIED',
            ]);
            Beneficiary::create(['program_id' => $program->id, 'senior_citizen_id' => $senior->id, 'status' => 'ACTIVE', 'enrolled_on' => today()]);
        }
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();

        $this->seed(SampleSmsBroadcastSeeder::class);
        $this->seed(SampleSmsBroadcastSeeder::class);

        $this->assertDatabaseCount('sms_blasts', 1);
        $this->assertDatabaseCount('sms_messages', 1);
        $this->assertDatabaseCount('sms_delivery_logs', 1);
        $blast = SmsBlast::sole();
        $this->assertSame(1, $blast->recipient_count);
        $this->assertSame($staff->id, $blast->created_by);
        $this->assertSame('SENT', $blast->messages()->sole()->status->value);
        $this->actingAs($staff)->get(route('sms.blasts.index'))
            ->assertSee('[MOCK BROADCAST]')->assertSee('Synthetic assistance')->assertDontSee('No broadcasts have been queued yet.');
        $this->get(route('sms.blasts.show', $blast))->assertSee('SYNTHETIC BENEFICIARY')->assertSee('Sent');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_broadcast_seeder_without_staff_or_sample_beneficiaries_creates_no_history(): void
    {
        $this->seed(SampleSmsBroadcastSeeder::class);
        $this->assertDatabaseCount('sms_blasts', 0);

        User::factory()->create();
        $this->seed(SampleSmsBroadcastSeeder::class);
        $this->assertDatabaseCount('sms_blasts', 0);
        $this->assertDatabaseCount('sms_messages', 0);
    }

    public function test_sample_broadcasts_are_refused_in_production(): void
    {
        $this->app->instance('env', 'production');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Sample SMS broadcasts are only available outside production.');

        app()->call([new SampleSmsBroadcastSeeder, 'run']);
    }
}
