<?php

namespace Tests\Feature\Payouts;

use App\Livewire\Benefits\EntitlementReport;
use App\Livewire\Benefits\SchedulePanel;
use App\Livewire\Benefits\SeniorRecord;
use App\Livewire\Payouts\Details;
use App\Livewire\Payouts\Index;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitPayment;
use App\Models\BenefitSchedule;
use App\Models\BenefitScheduleRecipient;
use App\Models\IdType;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\User;
use App\Services\Benefits\BenefitAudit;
use App\Services\Benefits\BenefitPayments;
use App\Services\Benefits\BenefitScheduling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PayoutDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_references_are_hidden_across_history_schedule_and_reports_without_changing_saved_values(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $payment = $this->historicalPayment($entry, ['external_reference' => 'HISTORICAL-REFERENCE']);
        BenefitAudit::record('benefit.claimed', $entry, ['payment_id' => $payment->id]);
        $originalPayment = $payment->fresh()->getAttributes();
        $audit = AuditLog::where('action', 'benefit.claimed')->sole();
        $originalAudit = $audit->getAttributes();

        $history = Livewire::test(SeniorRecord::class, ['seniorId' => $entry->senior_citizen_id])
            ->assertDontSee('Payment references')->assertDontSee($payment->reference_number)->assertDontSee('HISTORICAL-REFERENCE')
            ->assertSee('Claim Information')->assertSee('Synthetic Recipient');
        $document = new \DOMDocument;
        @$document->loadHTML($history->html());
        $headings = [];
        foreach ((new \DOMXPath($document))->query('//table/thead/tr/th') as $heading) {
            $headings[] = trim($heading->textContent);
        }
        $this->assertSame(['Program', 'Original period', 'Amount', 'Status'], $headings);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $entry->benefit_schedule_id])
            ->assertDontSee($payment->reference_number)->assertDontSee('Payment reference')
            ->assertDontSeeHtml('wire:model="externalReference"');
        Livewire::test(EntitlementReport::class)->assertDontSee($payment->reference_number)->assertDontSee('Payment references');
        $response = app(EntitlementReport::class)->export();
        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();
        $this->assertStringNotContainsString('Payment references', $csv);
        $this->assertStringNotContainsString($payment->reference_number, $csv);
        $this->assertStringContainsString('Claim history', $csv);
        $this->assertSame($originalPayment, $payment->fresh()->getAttributes());
        $this->assertSame($originalAudit, $audit->fresh()->getAttributes());
    }

    #[TestWith([null, 'Not recorded'])]
    #[TestWith([false, 'Not verified'])]
    #[TestWith([true, 'Verified'])]
    public function test_claim_information_has_read_only_fields_and_uses_saved_verification_values(?bool $verified, string $label): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $modal = Livewire::test(Details::class);
        $this->historicalPayment($entry, ['claimant_type' => 'REPRESENTATIVE', 'claimant_name' => 'Synthetic Proxy', 'claimant_relationship' => 'Child', 'claimant_contact' => '+639170000002', 'identity_verified' => $verified, 'authorization_verified' => $verified]);

        $modal->call('open', 'benefit', $entry->id);

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$modal->html());
        $xpath = new \DOMXPath($document);
        $section = $xpath->query('//section[@aria-label="Claim Information"]')->item(0);
        $this->assertNotNull($section);
        $this->assertSame('Claimed', trim($xpath->query('.//h3/following-sibling::span', $section)->item(0)->textContent));
        $fields = [];
        foreach ($xpath->query('.//dl/div', $section) as $field) {
            $fields[trim($field->getElementsByTagName('dt')->item(0)->textContent)] = trim($field->getElementsByTagName('dd')->item(0)->textContent);
        }
        $this->assertSame('₱500.00', $fields['Amount released']);
        $this->assertSame('Synthetic Proxy', $fields['Claimant']);
        $this->assertSame('Authorized Representative', $fields['Claim method']);
        $this->assertSame('Child', $fields['Relationship']);
        $this->assertSame('+639170000002', $fields['Contact number']);
        $this->assertSame($label, $fields['Identity verification']);
        $this->assertSame($label, $fields['Authorization verification']);
        $this->assertSame(auth()->user()->full_name, $fields['Processing staff']);
        $this->assertSame(0, $xpath->query('.//input | .//select | .//textarea | .//button', $section)->length);
    }

    public function test_modal_hides_demo_notices_without_changing_saved_data_or_demo_markers(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $modal = Livewire::test(Details::class);
        $payment = $this->historicalPayment($entry, ['reference_number' => 'DEMO-LOCAL-SYNTHETIC']);
        $entry->schedule->update(['rule_snapshot' => ['local_demo' => true]]);

        $modal->call('open', 'benefit', $entry->id)->assertDontSee('Local demo only');
        app()->instance('env', 'local');
        try {
            $modal->call('open', 'benefit', $entry->id)->assertDontSee('Local demo only')
                ->assertDontSee('No funds released')->assertDontSee('funding are simulated')->assertSee('Claim Information');
            $this->assertSame('DEMO-LOCAL-SYNTHETIC', $payment->fresh()->reference_number);
            $this->assertTrue($entry->schedule->fresh()->rule_snapshot['local_demo']);
            $this->assertSame('CLAIMED', $entry->fresh()->status->value);

            $unclaimed = $entry->replicate();
            $unclaimed->fill(['period_key' => '2026-Q3', 'status' => 'UNCLAIMED', 'claimed_at' => null]);
            $unclaimed->save();
            $modal->call('open', 'benefit', $unclaimed->id)->assertDontSee('Local demo only')
                ->assertDontSee('funding are simulated')->assertSee('Beneficiary & Payout Information')->assertSee('Unclaimed');
            $this->assertSame('UNCLAIMED', $unclaimed->fresh()->status->value);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    public function test_live_release_uses_one_confirmation_then_returns_to_the_table(): void
    {
        $this->travelTo(today()->setHour(12));
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')
            ->assertSee('Confirm Benefit Claim')->assertDontSee('Reserve before release')
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);
        $this->assertSame(auth()->id(), $entry->fresh()->release_held_by);

        $document = new \DOMDocument;
        @$document->loadHTML($modal->html());
        $this->assertSame(1, (new \DOMXPath($document))->query('//*[@role="dialog"]')->length);
        $this->assertDatabaseEmpty('benefit_payments');
        $modal->call('confirmClaim')->assertSet('payoutId', null)->assertDispatched('payout-claimed');
        $this->assertNotNull(BenefitPayment::sole()->actual_claimed_at);
    }

    #[TestWith(['LGU'])]
    #[TestWith(['PROVINCIAL'])]
    #[TestWith(['NATIONAL'])]
    public function test_claims_save_without_a_payment_reference_for_every_government_level(string $level): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->program->update(['government_level' => $level]);

        $this->claimForm($entry)->assertDontSee('Payment reference')
            ->set('form.external_reference', ['unexpected' => 'removed field'])
            ->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $payment = BenefitPayment::sole();
        $this->assertNull($payment->external_reference);
        $this->assertSame($payment->reference_number, AuditLog::where('action', 'benefit.claimed')->sole()->new_values['reference']);
    }

    #[TestWith(['SELF'])]
    #[TestWith(['REPRESENTATIVE'])]
    public function test_ready_unclaimed_payouts_open_a_verified_claim_form_and_save_only_after_confirmation(string $type): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->update(['status' => 'UNCLAIMED']);
        $entry->schedule->update(['allow_representative' => true]);
        $modal = $this->claimForm($entry, $type)->assertViewHas('canClaim', true)->assertSee('Confirm Benefit Claim');
        if ($type === 'REPRESENTATIVE') {
            $modal->set('form.claimant_name', 'Synthetic Proxy')->set('form.claimant_relationship', 'Child')
                ->set('form.presented_id_type', 'Philippine Passport')->set('form.authorization_checked', true);
        }
        $document = new \DOMDocument;
        @$document->loadHTML($modal->html());
        $xpath = new \DOMXPath($document);
        $formId = $xpath->query('//form[@*[name()="wire:submit"]="confirmClaim"]')->item(0)?->getAttribute('id');
        $this->assertNotEmpty($formId);
        $this->assertSame(1, $xpath->query('//footer//button[@type="submit" and @form="'.$formId.'" and not(@disabled)]')->length);

        $this->assertDatabaseEmpty('benefit_payments');
        $modal->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertDatabaseHas('benefit_payments', ['benefit_entitlement_id' => $entry->id, 'claimant_type' => $type, 'recorded_by' => auth()->id()]);
        $modal->call('open', 'benefit', $entry->id)->assertViewHas('canClaim', false);
    }

    #[TestWith(['CLOSED', 500])]
    #[TestWith(['DRAFT', 500])]
    public function test_unclaimed_payouts_without_an_approved_schedule_remain_view_only(string $status, int $funds): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->update(['status' => 'UNCLAIMED']);
        $entry->schedule->update(['status' => $status, 'available_funds' => $funds]);

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->assertViewHas('canClaim', false)
            ->assertDontSeeHtml('wire:click="startClaim"')->call('startClaim')->assertSet('claimFormOpen', false);

        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_demo_payouts_cannot_be_claimed_outside_the_local_environment(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->schedule->update(['rule_snapshot' => ['local_demo' => true]]);

        try {
            app(BenefitPayments::class)->claim($entry, ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true]);
            $this->fail('A demo payout must not be processed outside the local environment.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_identity_and_receipt_confirmation_is_required_in_the_modal_and_payment_service(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $this->claimForm($entry)->set('form.receipt_confirmed', false)->call('confirmClaim')->assertHasErrors('form.receipt_confirmed');
        try {
            app(BenefitPayments::class)->claim($entry, ['mode' => 'recorded', 'claimant_type' => 'SELF']);
            $this->fail('The backend must reject a claim without receipt confirmation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('receipt_confirmed', $exception->errors());
        }
        $this->assertDatabaseEmpty('benefit_payments');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.claimed']);
    }

    public function test_proxy_details_and_authorization_are_required_and_saved_from_confirmation(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->schedule->update(['allow_representative' => true]);
        $modal = $this->claimForm($entry, 'REPRESENTATIVE');
        $modal->call('confirmClaim')->assertHasErrors(['form.claimant_name', 'form.claimant_relationship', 'form.presented_id_type', 'form.authorization_checked']);
        $modal->call('cancelClaim')->assertSet('claimFormOpen', false);
        $this->assertDatabaseEmpty('benefit_payments');

        IdType::query()->where('code', 'postal_id')->update(['is_active' => false]);
        $modal = $this->claimForm($entry, 'REPRESENTATIVE')->assertSee('Philippine Passport')
            ->assertDontSee('No Valid ID Available')->assertDontSee('Postal ID')
            ->set('form.claimant_name', 'Synthetic Proxy')->set('form.claimant_relationship', 'Child')
            ->set('form.authorization_checked', true);
        foreach (['No Valid ID Available', 'Postal ID'] as $invalidId) {
            $modal->set('form.presented_id_type', $invalidId)->call('confirmClaim')->assertHasErrors('form.presented_id_type');
        }
        $this->assertDatabaseEmpty('benefit_payments');
        $modal->set('form.presented_id_type', 'Philippine Passport')->call('confirmClaim')->call('open', 'benefit', $entry->id)
            ->assertSeeInOrder(['Claim method', 'Authorized Representative'])->assertSeeInOrder(['Authorization verification', 'Verified']);
        $this->assertSame('Philippine Passport', BenefitPayment::sole()->presented_id_type);
        $this->assertNull($entry->seniorCitizen->fresh()->representative_name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.documentary_verified', 'auditable_id' => BenefitPayment::sole()->id]);
    }

    public function test_confirmed_claim_saves_a_snapshot_audit_and_shared_history_and_remains_viewable(): void
    {
        $this->travelTo(now()->startOfSecond());
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $entry = $this->entry();

        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)
            ->assertSee('Payout Details')->assertSee('Synthetic Claim Program')->assertSee('2026-Q4')
            ->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->assertSee('Confirm Benefit Claim');

        $this->assertDatabaseCount('benefit_payments', 0);
        $modal->call('confirmClaim')->assertSee('Claim recorded successfully.')->assertDispatched('payout-claimed');

        $payment = BenefitPayment::sole();
        $this->assertSame('CLAIMED', $entry->fresh()->status->value);
        $this->assertTrue($entry->fresh()->claimed_at->equalTo(now()));
        $this->assertSame($entry->id, $payment->benefit_entitlement_id);
        $this->assertSame('Synthetic Recipient', $payment->claimant_name);
        $this->assertNull($payment->claimant_contact);
        $this->assertSame($staff->id, $payment->recorded_by);
        $this->assertTrue($payment->paid_at->equalTo(now()));
        $this->assertDatabaseHas('benefit_schedule_recipients', ['benefit_entitlement_id' => $entry->id, 'outcome' => 'CLAIMED']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.claimed', 'auditable_id' => $entry->id]);
        Livewire::test(Index::class)->assertViewHas('counts', fn ($counts) => $counts['CLAIMED'] === 1)->assertSee('RECIPIENT, SYNTHETIC');
        Livewire::test(SeniorRecord::class, ['seniorId' => $entry->senior_citizen_id])
            ->assertSee('Claimed')->assertDontSee($payment->reference_number)->assertSee($staff->full_name);

        $entry->seniorCitizen->update(['first_name' => 'Changed']);
        $modal->call('open', 'benefit', $entry->id)->assertSee('Claim Information')
            ->assertSee('Synthetic Recipient')->assertSee('Claimed')
            ->assertDontSee('Relationship')->assertDontSee('Contact number')->assertDontSee('Authorization verification')
            ->call('confirmClaim')->assertSee('Open the claim form');
        $this->assertDatabaseCount('benefit_payments', 1);
    }

    public function test_direct_confirmation_and_concurrent_duplicate_claims_cannot_create_a_second_payment(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $first = Livewire::test(Details::class)->call('open', 'benefit', $entry->id);
        $first->call('confirmClaim')->assertSee('Open the claim form');
        $this->assertDatabaseCount('benefit_payments', 0);
        $first->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);
        $second = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);

        $first->call('confirmClaim');
        $second->call('confirmClaim')->assertSee('Claim not saved');

        $this->assertDatabaseCount('benefit_payments', 1);
        $this->assertSame(1, AuditLog::where('action', 'benefit.claimed')->count());
    }

    #[TestWith(['DRAFT', 500, 'UNPAID'])]
    #[TestWith(['APPROVED', 500, 'PENDING'])]
    public function test_claim_recording_is_blocked_without_approval_or_recipient_review(string $scheduleStatus, int $funds, string $status): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->schedule->update(['status' => $scheduleStatus, 'available_funds' => $funds]);
        $entry->update(['status' => $status, 'reviewed_at' => null]);

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id)
            ->assertViewHas('canClaim', false)->call('confirmClaim')->assertSee('Claim not saved');

        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_a_claim_can_be_recorded_with_zero_available_funds(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->schedule->update(['available_funds' => 0]);

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->assertViewHas('canClaim', true)
            ->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)
            ->call('confirmClaim')->assertSee('Claim recorded successfully.');

        $this->assertDatabaseCount('benefit_payments', 1);
        $this->assertSame('CLAIMED', $entry->fresh()->status->value);
    }

    public function test_two_payouts_for_one_senior_are_claimed_independently(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $other = $entry->replicate();
        $other->period_key = '2026-Q3';
        $other->save();
        $entry->schedule->update(['available_funds' => 1000]);

        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->call('confirmClaim');

        $this->assertSame('UNPAID', $other->fresh()->status->value);
        $modal->call('open', 'benefit', $other->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->call('confirmClaim');
        $this->assertDatabaseCount('benefit_payments', 2);
        $this->assertSame(2, BenefitPayment::distinct('benefit_entitlement_id')->count('benefit_entitlement_id'));
        $this->assertSame('CLAIMED', $other->fresh()->status->value);
    }

    public function test_claim_failure_rolls_back_payment_status_and_audit_and_shows_an_error(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);
        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->action === 'benefit.claimed') {
                throw new \RuntimeException('Synthetic audit failure');
            }
        });

        try {
            $modal->call('confirmClaim')->assertSee('The claim could not be saved.');
            $this->assertDatabaseCount('benefit_payments', 0);
            $this->assertSame('UNPAID', $entry->fresh()->status->value);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.claimed']);
            $this->assertDatabaseHas('benefit_schedule_recipients', ['benefit_entitlement_id' => $entry->id, 'outcome' => 'SELECTED']);
        } finally {
            AuditLog::flushEventListeners();
        }
    }

    public function test_admin_can_view_but_cannot_record_a_claim(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id)
            ->assertViewHas('canClaim', false)->call('startClaim')->assertForbidden();

        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_representative_claim_does_not_overwrite_registered_claimant_details(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->schedule->update(['allow_representative' => true]);
        $entry->seniorCitizen->update(['representative_name' => 'Registered Representative']);
        $this->claimForm($entry, 'REPRESENTATIVE')->set('form.claimant_name', 'Actual Representative')
            ->set('form.claimant_relationship', 'Child')->set('form.presented_id_type', 'Philippine Passport')
            ->set('form.authorization_checked', true)->call('confirmClaim')->assertSee('Claim recorded successfully.');
        $this->assertDatabaseHas('benefit_payments', ['benefit_entitlement_id' => $entry->id, 'claimant_name' => 'Actual Representative']);
        $this->assertSame('Registered Representative', $entry->seniorCitizen->fresh()->representative_name);
    }

    public function test_changed_claimant_details_require_a_fresh_confirmation(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);
        $entry->seniorCitizen->update(['first_name' => 'Changed']);

        $modal->call('confirmClaim')->assertSee('The claimant details changed.');

        $this->assertDatabaseCount('benefit_payments', 0);
    }

    public function test_historical_reversals_remain_visible_when_a_replacement_is_recorded(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $original = $this->historicalPayment($entry, ['reversed_at' => now(), 'reversal_reason' => 'Synthetic historical correction']);
        $modal = $this->claimForm($entry)->call('confirmClaim')->call('open', 'benefit', $entry->id)
            ->assertDontSee($original->reference_number)->assertSee('Reversed claim')->assertSee('Synthetic historical correction');
        $replacement = BenefitPayment::whereNull('reversed_at')->sole();
        $this->assertSame([$replacement->id, $original->id], $modal->viewData('record')->payments->modelKeys());
        $history = Livewire::test(SeniorRecord::class, ['seniorId' => $entry->senior_citizen_id])->assertDontSee('Reversed claim');
        $this->assertSame([$replacement->id], $history->viewData('entitlements')->first()->payments->modelKeys());
    }

    public function test_announced_requirements_remain_required_while_national_claims_need_no_payment_reference(): void
    {
        $this->actingAs(User::factory()->create());
        $entry = $this->entry();
        $entry->program->update(['government_level' => 'NATIONAL']);
        $entry->schedule->update(['requirements' => 'Synthetic identity document']);
        $modal = Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);

        $modal->call('confirmClaim')->assertSee('Confirm the announced requirements');
        $this->assertDatabaseCount('benefit_payments', 0);
        $modal->set('form.requirements_checked', true)->call('confirmClaim')
            ->assertSee('Claim recorded successfully.');
        $this->assertDatabaseHas('benefit_payments', ['benefit_entitlement_id' => $entry->id, 'external_reference' => null]);
    }

    private function claimForm(BenefitEntitlement $entry, string $type = 'SELF')
    {
        return Livewire::test(Details::class)->call('open', 'benefit', $entry->id)->call('startClaim')
            ->set('form.claimant_type', $type)->set('form.receipt_confirmed', true);
    }

    private function historicalPayment(BenefitEntitlement $entry, array $attributes): BenefitPayment
    {
        $payment = BenefitPayment::create($attributes + [
            'benefit_entitlement_id' => $entry->id, 'benefit_schedule_id' => $entry->benefit_schedule_id,
            'reference_number' => 'SYNTHETIC-HISTORY', 'amount' => $entry->amount, 'claimant_type' => 'SELF',
            'claimant_name' => $entry->seniorCitizen->full_name, 'recorded_by' => auth()->id(), 'paid_at' => now(),
        ]);
        if (! $payment->reversed_at) {
            $entry->update(['status' => 'CLAIMED', 'claimed_at' => now()]);
        }

        return $payment;
    }

    private function entry(): BenefitEntitlement
    {
        $program = Program::create(['name' => 'Synthetic Claim Program', 'agency' => 'Synthetic agency', 'status' => 'ACTIVE', 'government_level' => 'LGU']);
        $barangay = Barangay::create(['name' => 'Synthetic area', 'code' => 'SYN']);
        $senior = SeniorCitizen::forceCreate(['barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Recipient', 'birth_date' => '1948-01-01', 'sex' => 'FEMALE', 'address' => 'Synthetic address', 'status' => 'VERIFIED', 'verified_at' => now()->subYear(), 'id_generated_at' => now()->subYear(), 'osca_id_number' => '26-1234', 'contact_number' => '+639170000001']);
        $schedule = BenefitSchedule::create(['program_id' => $program->id, 'reference_number' => 'SYN-CLAIM', 'period_key' => '2026-Q4', 'eligibility_on' => today(), 'scheduled_at' => now()->subHour(), 'location' => 'Synthetic venue', 'barangay_ids' => [], 'rule_snapshot' => [], 'amount' => 500, 'available_funds' => 500, 'status' => 'APPROVED', 'created_by' => auth()->id(), 'approved_by' => auth()->id(), 'approved_at' => now()]);
        $entry = BenefitEntitlement::create(['program_id' => $program->id, 'senior_citizen_id' => $senior->id, 'benefit_schedule_id' => $schedule->id, 'period_key' => '2026-Q4', 'eligibility_on' => today(), 'amount' => 500, 'status' => 'UNPAID', 'reviewed_at' => now(), 'reviewed_by' => auth()->id(), 'rule_snapshot' => []]);
        BenefitScheduleRecipient::create(['benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id, 'outcome' => 'SELECTED']);

        app(BenefitScheduling::class)->start($schedule);

        return $entry;
    }
}
