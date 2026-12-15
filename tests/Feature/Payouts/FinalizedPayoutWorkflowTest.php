<?php

namespace Tests\Feature\Payouts;

use App\Livewire\Benefits\SchedulePanel;
use App\Livewire\Payouts\Details;
use App\Livewire\Payouts\Index;
use App\Models\Barangay;
use App\Models\BenefitPayment;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\User;
use App\Services\Benefits\BenefitPayments;
use App\Services\Benefits\BenefitScheduling;
use Database\Seeders\BenefitProgramSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class FinalizedPayoutWorkflowTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_rescheduling_a_scheduled_payout_preserves_the_roster_and_prior_claims(bool $previouslyStarted): void
    {
        [$schedule, $entries, $staff] = $this->batch();
        [$claimed, $unpaid] = $entries;
        $payments = app(BenefitPayments::class);
        $payment = null;
        if ($previouslyStarted) {
            app(BenefitScheduling::class)->start($schedule);
            $payment = $payments->claim($claimed, $this->receipt());
            $this->simulatePreviouslyPausedPayout($schedule);
        }
        $date = today()->addDay();

        Livewire::actingAs(User::factory()->admin()->create())->test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertDontSee('Reschedule Payout')->call('saveReschedule')->assertForbidden();

        $panel = Livewire::actingAs($staff)->test(SchedulePanel::class, ['scheduleId' => $schedule->id]);
        $panel->assertSee('Reschedule Payout')->call('reviewReschedule')
            ->set('reschedule.date', $date->toDateString())->set('reschedule.start_time', '13:00')
            ->set('reschedule.end_time', '12:00')->set('reschedule.location', 'replacement venue')
            ->call('saveReschedule')->assertHasErrors('end_time');
        $this->assertSame('Synthetic venue', $schedule->fresh()->location);

        $panel->set('reschedule.end_time', '16:00')->call('saveReschedule')
            ->assertHasNoErrors()->assertSee('REPLACEMENT VENUE')->assertSee('Start Payout');
        $updated = $schedule->fresh();
        $this->assertSame('Scheduled', $updated->workflowLabel());
        $this->assertSame($date->copy()->setHour(13)->toDateTimeString(), $updated->scheduled_at->toDateTimeString());
        $this->assertSame($date->copy()->setHour(16)->toDateTimeString(), $updated->ends_at->toDateTimeString());
        $this->assertSame($entries->modelKeys(), $updated->entitlements()->orderBy('id')->pluck('id')->all());
        if ($payment) {
            $this->assertSame('CLAIMED', $claimed->fresh()->status->value);
            $this->assertNull($payment->fresh()->reversed_at);
        }
        $this->assertSame($previouslyStarted ? $schedule->firstPayoutDay()->toDateString() : $date->toDateString(), $updated->firstPayoutDay()->toDateString());
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.schedule_rescheduled', 'auditable_id' => $schedule->id, 'user_id' => $staff->id]);
        $this->reject(fn () => $payments->claim($unpaid, $this->receipt()), 422);

        $this->travelTo($date->copy()->setHour(13));
        $panel->call('start')->assertSee('Finalize Payout');
        $payments->claim($unpaid, $this->receipt($payment ? ['actual_claimed_at' => $payment->paid_at->format('Y-m-d\TH:i')] : []));
        $this->assertSame('CLAIMED', $unpaid->fresh()->status->value);
    }

    public function test_staff_can_cancel_a_scheduled_payout_and_admins_cannot_cancel_it(): void
    {
        [$schedule, $entries, $staff] = $this->batch();
        Livewire::actingAs(User::factory()->admin()->create())->test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertDontSee('Cancel Payout')->call('cancelPayout')->assertForbidden();
        $this->assertSame('Scheduled', $schedule->fresh()->workflowLabel());

        $this->actingAs($staff)->get(route('payout-schedules.manage', ['benefitSchedule' => $schedule, 'from' => 'processing']))
            ->assertSeeTextInOrder(['Start Payout', 'Reschedule Payout', 'Cancel Payout'])->assertDontSeeText('Finalize Payout');
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('cancelPayout')->assertRedirect(route('payout-schedules.history'));
        $this->assertSame('Cancelled', $schedule->fresh()->workflowLabel());
        $this->assertNull($schedule->fresh()->started_at);
        $this->assertSame(0, $schedule->entitlements()->count());
        $this->assertSame('PENDING', $entries->first()->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'benefit.schedule_cancelled', 'auditable_id' => $schedule->id, 'user_id' => $staff->id,
        ]);
        $this->get(route('payout-schedules.processing'))->assertDontSee($schedule->reference_number);
        $this->get(route('payout-schedules.history'))->assertSee($schedule->reference_number);
    }

    public function test_cancelling_a_previously_paused_payout_preserves_claims_and_releases_the_unpaid_benefits(): void
    {
        [$schedule, $entries] = $this->batch();
        [$claimed, $unpaid] = $entries;
        $scheduling = app(BenefitScheduling::class);
        $scheduling->start($schedule);
        $payment = app(BenefitPayments::class)->claim($claimed, $this->receipt());
        $staleClaim = Livewire::test(Details::class)->call('open', 'benefit', $unpaid->id, null, false, true)
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true);

        $this->simulatePreviouslyPausedPayout($schedule);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('cancelPayout')->assertRedirect(route('payout-schedules.history'));
        $this->assertSame($schedule->id, $claimed->fresh()->benefit_schedule_id);
        $this->assertSame('CLAIMED', $claimed->fresh()->status->value);
        $this->assertNull($payment->fresh()->reversed_at);
        $this->assertNull($unpaid->fresh()->benefit_schedule_id);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertSee('Cancelled')->assertSee('View Claim Details')->assertDontSee('Update Status')
            ->assertViewHas('summary', fn ($summary) => $summary['claimed'] === 1 && $summary['unclaimed'] === 1 && $summary['distributed'] === 500.0);

        $replacement = $scheduling->create($schedule->program()->firstOrFail(), [
            'period_key' => $schedule->period_key, 'eligibility_on' => $schedule->eligibility_on->toDateString(),
            'scheduled_at' => $schedule->scheduled_at, 'location' => 'Synthetic replacement venue', 'amount' => 500,
        ]);
        $this->assertSame($unpaid->id, $replacement->entitlements()->sole()->id);
        $scheduling->publish($replacement);
        $scheduling->start($replacement);
        $staleClaim->call('confirmClaim')->assertSee('Claim not saved');
        $this->assertDatabaseCount('benefit_payments', 1);
        $this->assertSame('Unclaimed', $schedule->fresh()->listedEntitlements()->findOrFail($unpaid->id)->scheduleStatusLabel());
    }

    public function test_a_reserved_release_must_be_resolved_before_rescheduling_or_cancelling_a_payout(): void
    {
        [$schedule, $entries] = $this->batch();
        $schedule->update(['scheduled_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        app(BenefitScheduling::class)->start($schedule);
        $payments = app(BenefitPayments::class);
        $payments->holdForRelease($entries->first());
        $this->simulatePreviouslyPausedPayout($schedule);
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('reviewReschedule')->set('reschedule.date', today()->addDay()->toDateString());
        $panel->call('saveReschedule')->assertHasErrors('reschedule')->assertSee('Resolve reserved releases before rescheduling this payout.');
        $panel->call('cancelPayout')->assertHasErrors('cancelPayout')->assertSee('Resolve reserved releases before cancelling this payout.');
        $this->assertSame('Scheduled', $schedule->fresh()->workflowLabel());
        $this->assertSame(2, $schedule->entitlements()->count());

        $payments->releaseHold($entries->first());
        $panel->call('cancelPayout')->assertRedirect(route('payout-schedules.history'));
        $this->assertSame('Cancelled', $schedule->fresh()->workflowLabel());
    }

    public function test_ongoing_payout_hides_and_rejects_rescheduling_and_cancellation(): void
    {
        [$schedule] = $this->batch();
        $stalePanel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('reviewReschedule');
        app(BenefitScheduling::class)->start($schedule);

        $this->get(route('payout-schedules.manage', ['benefitSchedule' => $schedule, 'from' => 'processing']))
            ->assertSeeText('Finalize Payout')->assertSeeText('Update Status')
            ->assertDontSeeText('Reschedule Payout')->assertDontSeeText('Cancel Payout')->assertDontSeeText('Start Payout');
        $stalePanel->call('saveReschedule')->assertStatus(409);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('cancelPayout')->assertStatus(409);

        $this->assertSame('Ongoing', $schedule->fresh()->workflowLabel());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.schedule_rescheduled', 'auditable_id' => $schedule->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.schedule_cancelled', 'auditable_id' => $schedule->id]);
    }

    public function test_staff_can_resume_after_the_window_and_finalize_with_unclaimed_benefits(): void
    {
        [$schedule, $entries, $staff] = $this->batch();
        $entry = $entries->first();
        $this->assertSame('Scheduled', $schedule->workflowLabel());
        $this->assertSame(['UNCLAIMED'], $entries->pluck('status.value')->unique()->all());
        $this->assertDatabaseEmpty('benefit_payments');

        $this->reject(fn () => app(BenefitPayments::class)->claim($entry, $this->receipt()), 422);
        $staleFinalization = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->call('start')->assertSee('Ongoing')->call('reviewFinalization');
        $this->assertSame($staff->id, $schedule->fresh()->started_by);
        $this->assertDatabaseEmpty('benefit_payments');

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id, false, true)
            ->assertSee('Confirm Benefit Claim')->assertDontSee('Processing method')
            ->assertDontSeeHtml('type="datetime-local"')
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)
            ->call('confirmClaim')->assertDispatched('payout-claimed');
        $payment = BenefitPayment::sole();
        $this->assertNull($payment->actual_claimed_at);
        $this->assertSame($payment->created_at->toDateTimeString(), $payment->paid_at->toDateTimeString());
        $staleFinalization->set('closeConfirmed', true)->call('close')->assertHasErrors('closeConfirmed');

        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertSee('View Claim Details')->assertSee('Update Status')->assertViewHas('summary', fn ($summary) => $summary === [
                'total' => 2, 'claimed' => 1, 'unclaimed' => 1, 'personal' => 1, 'representative' => 0,
                'allocated' => 1000.0, 'distributed' => 500.0, 'undistributed' => 500.0, 'progress' => 50.0,
            ]);
        $this->get(route('payout-schedules.processing'))->assertSee('Continue Processing');
        $table = new \DOMDocument;
        @$table->loadHTML($panel->html());
        $cells = new \DOMXPath($table);
        $this->assertSame(1, $cells->query('//td[@data-label="Action"]/button[contains(., "Update Status")]')->length);
        $this->assertSame(0, $cells->query('//td[@data-label="Claim status"]//button | //td[@data-label="Claim status"]//select')->length);
        $this->assertSame(1, $cells->query('//td[@data-label="Claim status"]/span[text()="Claimed"]')->length);
        $this->assertSame(1, $cells->query('//td[@data-label="Claim status"]/span[text()="Unclaimed"]')->length);
        $panel->set('claimStatus', 'CLAIMED')->assertViewHas('entries', fn ($rows) => $rows->total() === 1);
        $panel->call('reviewFinalization')->call('close')->assertHasErrors('closeConfirmed');
        $stalePanel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('reviewFinalization')->set('closeConfirmed', true);
        $panel->set('closeConfirmed', true)->call('close')->assertRedirect(route('payout-schedules.index'));
        $this->assertSame('Completed', $schedule->fresh()->workflowLabel());
        $this->assertSame($staff->id, $schedule->fresh()->closed_by);
        $unclaimed = $entries->last()->fresh();
        $draft = BenefitSchedule::where('status', 'DRAFT')->sole();
        $this->assertSame($schedule->program_id, $draft->program_id);
        $this->assertSame($draft->id, $unclaimed->benefit_schedule_id);
        $this->assertSame($entries->last()->period_key, $unclaimed->period_key);
        $this->assertSame($entries->last()->amount, $unclaimed->amount);
        $this->assertSame($schedule->id, $entry->fresh()->benefit_schedule_id);
        $this->assertSame('Unclaimed', $schedule->fresh()->listedEntitlements()->findOrFail($unclaimed->id)->scheduleStatusLabel());
        $this->get(route('payout-schedules.index'))->assertSee($draft->reference_number)->assertSee('Date and time not set')
            ->assertDontSee('Synthetic venue');
        $this->get(route('payout-schedules.history'))->assertSee($schedule->reference_number);
        $this->reject(fn () => app(BenefitPayments::class)->claim($unclaimed, $this->receipt()), 422);
        $stalePanel->call('close')->assertStatus(409);
        $this->assertDatabaseCount('benefit_schedules', 2);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertDontSee('Cancel Payout')->call('cancelPayout')->assertStatus(409);
    }

    #[TestWith(['PENDING'])]
    #[TestWith(['UNPAID'])]
    public function test_follow_up_draft_lists_and_filters_pending_and_unclaimed_beneficiaries(string $pendingStatus): void
    {
        [$schedule, $entries] = $this->batch();
        [$pending, $unclaimed] = $entries;
        $pending->update(['status' => $pendingStatus]);
        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('start')
            ->call('reviewFinalization')->set('closeConfirmed', true)
            ->call('close')->assertRedirect(route('payout-schedules.index'));

        $draft = BenefitSchedule::where('status', 'DRAFT')->sole();
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $draft->id])
            ->assertSee('Pending and unclaimed beneficiaries')->assertDontSeeHtml('<option value="CLAIMED"')
            ->assertViewHas('entries', fn ($rows) => $rows->modelKeys() === $entries->modelKeys());
        $panel->set('claimStatus', 'PENDING')
            ->assertViewHas('entries', fn ($rows) => $rows->first()->scheduleStatusLabel() === 'Pending' && $rows->modelKeys() === [$pending->id]);
        $panel->set('claimStatus', 'UNCLAIMED')
            ->assertViewHas('entries', fn ($rows) => $rows->first()->scheduleStatusLabel() === 'Unclaimed' && $rows->modelKeys() === [$unclaimed->id]);
        $this->assertSame('Unclaimed', $schedule->fresh()->listedEntitlements()->findOrFail($pending->id)->scheduleStatusLabel());

        $draft->recipients()->delete();
        $panel->set('claimStatus', 'UNCLAIMED')
            ->assertViewHas('entries', fn ($rows) => $rows->modelKeys() === $entries->modelKeys()
                && $rows->getCollection()->map->scheduleStatusLabel()->unique()->all() === ['Unclaimed']);
    }

    public function test_finalizing_a_fully_claimed_payout_does_not_create_a_follow_up(): void
    {
        [$schedule, $entries] = $this->batch();
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('start');
        foreach ($entries as $entry) {
            app(BenefitPayments::class)->claim($entry, $this->receipt());
        }

        $panel->call('reviewFinalization')->set('closeConfirmed', true)
            ->call('close')->assertRedirect(route('payout-schedules.history'));

        $this->assertSame('Completed', $schedule->fresh()->workflowLabel());
        $this->assertDatabaseCount('benefit_schedules', 1);
        $this->assertDatabaseCount('benefit_payments', 2);
    }

    public function test_staff_can_record_a_live_claim_after_starting_a_batch_before_its_scheduled_date(): void
    {
        $this->travelTo(today()->setHour(10));
        [$schedule, $entries] = $this->batch();
        $entry = $entries->first();
        $schedule->update(['scheduled_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2)]);

        Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->call('start')->assertSee('Ongoing');
        $claim = Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id, false, true);
        $this->assertSame(auth()->id(), $entry->fresh()->release_held_by);
        $claim->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)
            ->call('confirmClaim')->assertDispatched('payout-claimed');

        $payment = BenefitPayment::sole();
        $this->assertTrue($payment->actual_claimed_at->equalTo(now()));
        $this->assertTrue($payment->actual_claimed_at->lt($schedule->scheduled_at));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_marking_a_pending_benefit_unclaimed_updates_the_filter_and_releases_the_reservation(bool $withinWindow): void
    {
        [$schedule, $entries] = $this->batch();
        [$entry, $other] = $entries;
        $schedule->entitlements()->update(['status' => 'UNPAID']);
        $schedule->recipients()->update(['outcome' => 'PENDING']);
        if ($withinWindow) {
            $schedule->update(['ends_at' => now()->addHour()]);
        }
        app(BenefitScheduling::class)->start($schedule);
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])->set('claimStatus', 'PENDING');
        $dialog = Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id, false, true)
            ->assertSee('Mark as Unclaimed');
        $this->assertSame($withinWindow ? auth()->id() : null, $entry->fresh()->release_held_by);

        $dialog->call('markUnclaimed')->assertSet('payoutId', null)->assertSee('Payout marked as unclaimed.')
            ->assertDispatched('payout-marked-unclaimed');

        $this->assertDatabaseHas('benefit_entitlements', ['id' => $entry->id, 'status' => 'UNCLAIMED',
            'release_held_by' => null, 'release_session' => null, 'claimed_at' => null]);
        $this->assertDatabaseHas('benefit_schedule_recipients', [
            'benefit_schedule_id' => $schedule->id, 'benefit_entitlement_id' => $entry->id, 'outcome' => 'UNCLAIMED',
        ]);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $entry->id, 'action' => 'benefit.marked_unclaimed']);
        $this->assertDatabaseEmpty('benefit_payments');
        $panel->dispatch('payout-marked-unclaimed')->assertViewHas('entries', fn ($rows) => $rows->modelKeys() === [$other->id])
            ->set('claimStatus', 'UNCLAIMED')->assertViewHas('entries', fn ($rows) => $rows->modelKeys() === [$entry->id])
            ->assertSee('Update Status');
        Livewire::test(Index::class)->set('status', 'UNCLAIMED')
            ->assertViewHas('payouts', fn ($rows) => $rows->modelKeys() === [$entry->id]);

        $dialog->call('open', 'benefit', $entry->id, $schedule->id, false, true)->assertDontSee('Mark as Unclaimed')
            ->set('form.claimant_type', 'SELF')->set('form.receipt_confirmed', true)->call('confirmClaim')
            ->assertDispatched('payout-claimed');
        $this->assertSame('CLAIMED', $entry->fresh()->status->value);
    }

    public function test_unclaimed_cannot_overwrite_another_release_reservation_or_a_confirmed_claim(): void
    {
        [$schedule, $entries, $staff] = $this->batch();
        $entry = $entries->first();
        $entry->update(['status' => 'PENDING']);
        $schedule->update(['ends_at' => now()->addHour()]);
        app(BenefitScheduling::class)->start($schedule);
        $service = app(BenefitPayments::class);
        $service->holdForRelease($entry);

        $this->actingAs(User::factory()->create());
        $dialog = Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id, false, true);
        $dialog->call('markUnclaimed')->assertSee('Another session has reserved this entitlement for release.')
            ->assertNotDispatched('payout-marked-unclaimed');
        $this->assertSame($staff->id, $entry->fresh()->release_held_by);
        $this->assertSame('PENDING', $entry->fresh()->status->value);

        $this->actingAs($staff);
        $service->claim($entry, $this->receipt(['mode' => 'live']));
        $this->reject(fn () => $service->markUnclaimed($entry), 409);
        $this->assertSame('CLAIMED', $entry->fresh()->status->value);
        $this->assertDatabaseCount('benefit_payments', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.marked_unclaimed']);
    }

    public function test_unclaimed_requires_staff_permission_and_a_cleared_roster_entry(): void
    {
        [$schedule, $entries] = $this->batch();
        $entry = $entries->first();
        $entry->update(['status' => 'PENDING']);
        $schedule->recipients()->where('benefit_entitlement_id', $entry->id)->update(['outcome' => 'SELECTED']);
        app(BenefitScheduling::class)->start($schedule);

        Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id, false, true)
            ->call('markUnclaimed')->assertSee('This beneficiary is not awaiting payment.');
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(Details::class)->call('open', 'benefit', $entry->id, $schedule->id)
            ->assertDontSee('Mark as Unclaimed')->call('markUnclaimed')->assertForbidden();

        $this->assertSame('PENDING', $entry->fresh()->status->value);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'benefit.marked_unclaimed']);
    }

    public function test_live_release_hold_excludes_a_second_operator_until_the_claim_is_locked(): void
    {
        [$schedule, $entries, $staff] = $this->batch();
        $entry = $entries->first();
        app(BenefitScheduling::class)->start($schedule);
        $service = app(BenefitPayments::class);
        $live = $this->receipt(['mode' => 'live']);

        $this->reject(fn () => $service->claim($entry, $live), 409);
        $service->holdForRelease($entry);
        $this->actingAs(User::factory()->create());
        $this->reject(fn () => $service->holdForRelease($entry), 409);
        $this->reject(fn () => $service->claim($entry, $this->receipt()), 409);
        $this->reject(fn () => app(BenefitScheduling::class)->close($schedule, true), 409);
        $this->actingAs($staff);
        $payment = $service->claim($entry, $live);
        $this->assertNotNull($payment->actual_claimed_at);
        $this->assertNull($entry->fresh()->release_held_by);
        $this->reject(fn () => $service->claim($entry, $live), 409);

        foreach ([
            '23505' => fn () => $payment->replicate(['reference_number'])->forceFill(['reference_number' => 'DUPLICATE-CLAIM'])->save(),
            '23514' => fn () => $payment->update(['reversed_at' => now()]),
        ] as $code => $write) {
            try {
                DB::transaction($write);
                $this->fail('The database must reject an invalid payment write.');
            } catch (QueryException $exception) {
                $this->assertSame((string) $code, $exception->getCode());
            }
        }
        try {
            DB::transaction(fn () => $payment->delete());
            $this->fail('The database must reject a confirmed payment deletion.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
        $this->assertDatabaseCount('benefit_payments', 1);
    }

    public function test_representative_requires_both_confirmations_and_no_uploaded_document(): void
    {
        [$schedule, $entries] = $this->batch();
        app(BenefitScheduling::class)->start($schedule);
        $entry = $entries->first();
        $representative = $this->receipt([
            'claimant_type' => 'REPRESENTATIVE', 'claimant_name' => 'Synthetic Representative',
            'claimant_relationship' => 'Child', 'presented_id_type' => 'Philippine Passport',
            'authorization_checked' => true, 'remarks' => 'Synthetic distribution record',
        ]);

        foreach (['authorization_checked', 'receipt_confirmed', 'presented_id_type'] as $field) {
            try {
                app(BenefitPayments::class)->claim($entry, array_diff_key($representative, [$field => null]));
                $this->fail('Required claim details must be validated.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        $this->assertFalse($entry->seniorCitizen()->firstOrFail()->documents()->exists());
        $payment = app(BenefitPayments::class)->claim($entry, $representative);
        $this->assertTrue($payment->authorization_verified);
        $this->assertNotNull($payment->documentary_verified_at);
        $this->assertNull($payment->actual_claimed_at);
        $this->assertSame('Philippine Passport', $payment->presented_id_type);
        $this->assertDatabaseHas('audit_logs', ['action' => 'benefit.documentary_verified', 'auditable_id' => $payment->id]);
        $this->assertSame(1, $schedule->distributionSummary()['representative']);
    }

    public function test_rescheduling_keeps_the_original_batch_allocation_and_outcome(): void
    {
        [$schedule, $entries] = $this->batch();
        $service = app(BenefitScheduling::class);
        $service->start($schedule);
        $service->close($schedule, true);
        $target = BenefitSchedule::create([
            'program_id' => $schedule->program_id, 'reference_number' => 'SYNTHETIC-RESCHEDULE', 'period_key' => $schedule->period_key,
            'eligibility_on' => $schedule->eligibility_on, 'scheduled_at' => now(), 'location' => 'Synthetic venue', 'amount' => 500, 'status' => 'DRAFT',
            'barangay_ids' => [], 'rule_snapshot' => $schedule->rule_snapshot, 'created_by' => auth()->id(),
        ]);
        $entry = $entries->first();
        $service->reschedule($entry, $target);
        $this->assertSame($target->id, $entry->fresh()->benefit_schedule_id);
        $this->assertSame('Unclaimed', $schedule->fresh()->listedEntitlements()->find($entry->id)->scheduleStatusLabel());
        $this->assertSame(1000.0, $schedule->fresh()->distributionSummary()['allocated']);
        $this->assertDatabaseCount('benefit_entitlements', 2);
    }

    public function test_scheduled_recipient_roster_can_be_filtered_without_selection(): void
    {
        [$schedule] = $this->batch();
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertViewHas('recipientTotal', 2)->assertDontSee('Include selected')->assertDontSee('Exclude selected');
        $table = new \DOMDocument;
        @$table->loadHTML($panel->html());
        $cells = new \DOMXPath($table);
        $this->assertSame(['OSCA ID', 'Senior Citizen Name', 'Barangay', 'Benefit Amount', 'Claim Status', 'Claimed By', 'Claim Date', 'Action'],
            array_map(fn ($heading) => trim($heading->textContent), iterator_to_array($cells->query('//*[@id="schedule-recipients"]//th'))));
        $this->assertSame(0, $cells->query('//*[@id="schedule-recipients"]//input[@type="checkbox"]')->length);

        $panel
            ->set('search', 'SYN-0002')->assertViewHas('entries', fn ($rows) => $rows->total() === 1)
            ->assertViewHas('recipientTotal', 2)->set('search', '');
        $panel->call('start')->assertDontSee('Edit Schedule')->assertSee('Update Status');
        $panel->call('editSchedule')->assertStatus(409);
    }

    public function test_edit_schedule_is_visible_only_before_publication(): void
    {
        [$schedule] = $this->batch(publish: false);
        $panel = Livewire::test(SchedulePanel::class, ['scheduleId' => $schedule->id])
            ->assertSee('Edit Schedule')->call('editSchedule')
            ->set('edit.batch_name', 'Updated batch')->set('edit.location', 'Updated venue')->set('edit.remarks', 'Synthetic remarks')
            ->call('saveSchedule')->assertHasNoErrors()->assertSee('UPDATED BATCH');
        $this->assertSame('UPDATED BATCH', $schedule->fresh()->batch_name);
        $this->assertSame('UPDATED VENUE', $schedule->fresh()->location);

        $panel->call('publish')->assertSee('Scheduled')->assertDontSee('Edit Schedule')
            ->assertSee('Send payout SMS')->assertSee('Start Payout')->assertSee('Reschedule Payout')->assertSee('Cancel Payout');
    }

    public function test_post_payout_eligibility_uses_the_actual_date_when_death_occurred_later(): void
    {
        Storage::fake('local');
        [$schedule, $entries] = $this->batch();
        app(BenefitScheduling::class)->start($schedule);
        $entry = $entries->first();
        $senior = $entry->seniorCitizen()->firstOrFail();
        $this->post(route('senior-citizens.death.store', $senior), [
            'died_on' => today()->toDateString(), 'confirmation' => $senior->osca_id_number,
            'death_document' => UploadedFile::fake()->create('certificate.pdf', 10, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('INACTIVE', $senior->beneficiaries()->sole()->status);

        $payment = app(BenefitPayments::class)->claim($entry, $this->receipt([
            'actual_claimed_at' => $schedule->scheduled_at->format('Y-m-d\TH:i'),
        ]));
        $this->assertSame($schedule->scheduled_at->toDateString(), $payment->actual_claimed_at->toDateString());
        $this->assertSame('DECEASED', $entry->seniorCitizen()->firstOrFail()->status->value);
    }

    public function test_a_second_december_program_excludes_the_same_scheduled_year_entitlement(): void
    {
        $this->travelTo('2026-12-01 12:00:00');
        $this->actingAs(User::factory()->create());
        $this->seed(BenefitProgramSeeder::class);
        $barangay = Barangay::create(['name' => 'Synthetic Barangay', 'code' => 'SYN']);
        SeniorCitizen::forceCreate([
            'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Recipient',
            'birth_date' => '1936-12-05', 'sex' => 'FEMALE', 'address' => 'Synthetic address', 'status' => 'VERIFIED',
            'verified_at' => now()->subYear(), 'id_generated_at' => now()->subYear(), 'osca_id_number' => 'SYN-DECEMBER',
        ]);
        $service = app(BenefitScheduling::class);
        $regularProgram = Program::where('benefit_code', 'december-assistance')->sole();
        $ageProgram = Program::where('benefit_code', 'december-assistance-90')->sole();
        $regularProgram->update(['status' => 'ACTIVE']);
        $ageProgram->update(['status' => 'ACTIVE']);
        $fields = [
            'period_key' => '2026', 'eligibility_on' => today()->toDateString(),
            'location' => 'Synthetic venue', 'batch_name' => 'Synthetic December batch',
        ];

        $regular = $service->create($regularProgram, $fields + ['scheduled_at' => '2026-12-02 09:00:00']);
        $service->publish($regular);
        $ageBatch = $service->create($ageProgram, $fields + ['scheduled_at' => '2026-12-06 09:00:00']);

        $this->assertSame(1, $regular->entitlements()->count());
        $this->assertSame(0, $ageBatch->entitlements()->count());
    }

    private function simulatePreviouslyPausedPayout(BenefitSchedule $schedule): void
    {
        $schedule->refresh();
        $schedule->forceFill([
            'started_at' => null, 'started_by' => null,
            'rule_snapshot' => [...$schedule->rule_snapshot, 'original_payout_on' => $schedule->firstPayoutDay()->toDateString()],
        ])->save();
    }

    private function batch(bool $publish = true): array
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $barangay = Barangay::create(['name' => 'Synthetic Barangay', 'code' => 'SYN']);
        $program = Program::create(['name' => 'Synthetic Benefit', 'agency' => 'Synthetic Agency', 'status' => 'ACTIVE',
            'government_level' => 'LGU', 'benefit_rules' => ['enrolled_only' => false]]);
        $encodingDate = now();
        $date = today()->subDay();
        $this->travelTo($date->copy()->setHour(8));
        foreach ([1, 2, 3, 4] as $index) {
            SeniorCitizen::forceCreate([
                'barangay_id' => $barangay->id, 'first_name' => 'Synthetic', 'last_name' => 'Recipient '.$index, 'birth_date' => '1945-01-01',
                'sex' => 'FEMALE', 'address' => 'Synthetic address', 'status' => match ($index) {
                    3 => 'TRANSFERRED', 4 => 'DECEASED', default => 'VERIFIED'
                },
                'verified_at' => now()->subYear(), 'id_generated_at' => now()->subYear(), 'osca_id_number' => 'SYN-000'.$index,
            ]);
        }
        $service = app(BenefitScheduling::class);
        $schedule = $service->create($program, [
            'period_key' => $date->format('Y'), 'eligibility_on' => $date->toDateString(),
            'scheduled_at' => $date->copy()->setHour(9)->toDateTimeString(), 'ends_at' => $date->copy()->setHour(11)->toDateTimeString(),
            'location' => 'Synthetic venue', 'batch_name' => 'Synthetic batch', 'amount' => 500, 'allow_representative' => true,
        ]);
        if ($publish) {
            $service->publish($schedule);
        }
        $this->travelTo($encodingDate);

        return [$schedule->fresh(), $schedule->entitlements()->orderBy('id')->get(), $staff];
    }

    private function receipt(array $fields = []): array
    {
        return $fields + ['mode' => 'recorded', 'claimant_type' => 'SELF', 'receipt_confirmed' => true];
    }

    private function reject(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('Expected the payout action to be rejected.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
