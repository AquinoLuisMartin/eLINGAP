<?php

namespace App\Http\Controllers\Sms;

use App\Enums\SmsStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sms\CreateSmsBlastRequest;
use App\Jobs\Sms\SendSmsJob;
use App\Models\AuditLog;
use App\Models\Barangay;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\Program;
use App\Models\SeniorCitizen;
use App\Models\SmsBlast;
use App\Models\SmsMessage;
use App\Models\SmsTemplate;
use App\Services\Benefits\BenefitSms;
use App\Services\Sms\BirthdayGreetings;
use App\Services\Sms\SmsService;
use App\Services\Sms\SmsText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SmsBlastController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', SmsMessage::class);

        return view('sms.blasts.index', ['blasts' => SmsBlast::query()->with(['creator:id,first_name,last_name', 'barangay:id,name'])
            ->withCount(['messages as sent_count' => fn ($query) => $query->where('status', SmsStatus::Sent->value), 'messages as failed_count' => fn ($query) => $query->where('status', SmsStatus::Failed->value)])
            ->latest('id')->paginate(15)]);
    }

    public function create(Request $request): View|JsonResponse
    {
        Gate::authorize('create', SmsMessage::class);

        $filters = $request->validate(['barangay_id' => ['nullable', 'integer', 'exists:barangays,id'], 'program_id' => ['nullable', 'integer', 'exists:programs,id'], 'benefit_schedule_id' => ['nullable', 'integer', 'exists:benefit_schedules,id']]);
        $page = [];
        if (! $request->expectsJson()) {
            $payoutSchedules = BenefitSchedule::query()->with('program:id,name')->whereIn('status', ['DRAFT', 'APPROVED'])
                ->whereNull('started_at')->orderByDesc('scheduled_at')->get();
            $selectedPayout = null;
            if ($filters['benefit_schedule_id'] ?? null) {
                Gate::authorize('manage', BenefitSchedule::class);
                $selectedPayout = $payoutSchedules->firstWhere('id', (int) $filters['benefit_schedule_id']);
                abort_unless($selectedPayout, 404, 'This payout schedule is no longer available for messaging.');
            }

            $showGeneral = ! $selectedPayout && ($payoutSchedules->isEmpty() || $request->boolean('general') || Gate::denies('manage', BenefitSchedule::class));
            $page = compact('payoutSchedules', 'selectedPayout', 'showGeneral');
            if (! $showGeneral) {
                return view('sms.blasts.create', $page);
            }
        }

        $programId = isset($filters['program_id']) ? (int) $filters['program_id'] : null;
        $eligible = 0;
        $total = $this->audience($filters['barangay_id'] ?? null, $programId)->count();
        $this->recipients($filters['barangay_id'] ?? null, $programId)->chunkById(200, function ($seniors) use (&$eligible) {
            foreach ($seniors as $senior) {
                if ($senior->smsContact()) {
                    $eligible++;
                }
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['eligible' => $eligible, 'excluded' => $total - $eligible]);
        }

        return view('sms.blasts.create', $page + [
            'programs' => Program::query()->orderBy('name')->get(['id', 'name']),
            'barangays' => Barangay::query()->where('is_active', true)->orderBy('name')->get(),
            'templates' => SmsTemplate::query()->whereNull('superseded_by_id')->where('is_active', true)
                ->where('name', '!=', BirthdayGreetings::TEMPLATE)->orderBy('name')->get(['id', 'name', 'body', 'is_active', 'program_id']),
            'retiredTemplates' => SmsTemplate::withTrashed()->whereNotNull('superseded_by_id')->orWhereNotNull('deleted_at')->orWhere('name', BirthdayGreetings::TEMPLATE)
                ->pluck('id')->map(strval(...))->all(),
            'eligible' => $eligible,
            'excluded' => $total - $eligible,
        ]);
    }

    public function store(CreateSmsBlastRequest $request, SmsService $smsService): RedirectResponse
    {
        $barangayId = $request->integer('barangay_id') ?: null;
        $programId = $request->integer('program_id') ?: null;
        $total = $this->audience($barangayId, $programId)->count();
        $blast = DB::transaction(function () use ($request, $smsService, $barangayId, $programId, $total): SmsBlast {
            $blast = SmsBlast::create(['created_by' => $request->user()->id, 'barangay_id' => $barangayId, 'message' => $request->string('message')->toString()]);
            $sent = 0;
            $this->recipients($barangayId, $programId)->chunkById(200, function ($seniorCitizens) use ($request, $smsService, $blast, &$sent): void {
                $messages = [];
                foreach ($seniorCitizens as $seniorCitizen) {
                    if ($number = $seniorCitizen->smsContact()) {
                        $messages[] = ['recipient_number' => $number, 'message' => $blast->message, 'created_by' => $request->user()->id,
                            'senior_citizen_id' => $seniorCitizen->id, 'sms_blast_id' => $blast->id];
                        $sent++;
                    }
                }
                $smsService->queueMany($messages);
            });
            if ($sent === 0) {
                throw ValidationException::withMessages(['barangay_id' => 'No eligible recipients in this audience.']);
            }
            $blast->update(['recipient_count' => $sent, 'excluded_count' => $total - $sent]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'sms.broadcast', 'auditable_type' => SmsBlast::class, 'auditable_id' => $blast->id, 'new_values' => ['recipient_count' => $sent, 'barangay_id' => $barangayId, 'segments' => SmsText::details($blast->message)['segments']], 'ip_address' => $request->ip()]);

            return $blast;
        });

        return redirect()->route('sms.blasts.show', $blast)->with('status', "$blast->recipient_count SMS messages queued.");
    }

    public function show(SmsBlast $blast): View
    {
        Gate::authorize('viewAny', SmsMessage::class);

        return view('sms.blasts.show', [
            'blast' => $blast->load(['creator:id,first_name,last_name', 'barangay:id,name']),
            'messages' => $blast->messages()->select(['id', 'senior_citizen_id', 'recipient_number', 'message', 'queued_at', 'sent_at', 'status', 'failure_reason'])
                ->with('seniorCitizen:id,osca_id_number,first_name,middle_name,last_name,name_suffix')->latest('id')->paginate(20),
        ]);
    }

    public function retry(Request $request, SmsMessage $message, SmsService $smsService): RedirectResponse
    {
        Gate::authorize('create', SmsMessage::class);
        $delivery = DB::transaction(function () use ($request, $message): string {
            $entitlement = $message->benefit_entitlement_id
                ? BenefitEntitlement::query()->lockForUpdate()->findOrFail($message->benefit_entitlement_id)
                : null;
            $locked = SmsMessage::query()->with('seniorCitizen')->lockForUpdate()->findOrFail($message->id);
            abort_unless($locked->status === SmsStatus::Failed, 409, 'Only failed messages can be retried.');
            if ($entitlement) {
                $scheduleId = $locked->blast?->benefit_schedule_id;
                abort_if($entitlement->activePayoutNotifications()->whereRelation('blast', 'benefit_schedule_id', $scheduleId)->exists(), 409, 'This beneficiary has already been notified for this batch.');
                abort_unless(app(BenefitSms::class)->eligible($entitlement, $scheduleId), 422, 'The payout recipient is no longer eligible for the original schedule.');
            }
            if (str_starts_with($locked->provider_message_id ?? '', 'MOCK-')
                && ($locked->deliveryLogs()->latest('id')->first()?->response_payload['mock'] ?? false) === true) {
                abort_if(app()->isProduction(), 422, 'Mock SMS cannot be resent in production.');
                $locked->update(['status' => SmsStatus::Sent, 'failure_reason' => null, 'sent_at' => now()]);
                $locked->deliveryLogs()->create([
                    'status' => SmsStatus::Sent, 'provider_message_id' => $locked->provider_message_id,
                    'response_payload' => ['mock' => true, 'status' => 'simulated resend', 'sms_sent' => false], 'recorded_at' => now(),
                ]);
                AuditLog::create(['user_id' => $request->user()->id, 'action' => 'sms.mock_resent', 'auditable_type' => SmsMessage::class, 'auditable_id' => $locked->id]);

                return 'mock';
            }
            if ($locked->birthday_year !== null) {
                abort_unless(app(BirthdayGreetings::class)->upcomingDate($locked->seniorCitizen)?->year === $locked->birthday_year,
                    422, 'This birthday is outside the greeting window.');
                $locked->recipient_number = SmsText::mobile($locked->seniorCitizen->contact_number) ?? '';
            } elseif ($locked->senior_citizen_id) {
                abort_unless($locked->seniorCitizen?->status?->value === 'VERIFIED', 422, 'Recipient is no longer eligible.');
                $number = $locked->seniorCitizen->smsContact();
                abort_unless($number, 422, 'Recipient has no valid mobile number.');
                $locked->recipient_number = $number;
            }
            $number = SmsText::mobile($locked->recipient_number);
            abort_unless($number, 422, 'Recipient has no valid mobile number.');
            $locked->recipient_number = $number;
            $locked->status = SmsStatus::Queued;
            $locked->failure_reason = null;
            $locked->queued_at = now();
            $locked->save();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'sms.retried', 'auditable_type' => SmsMessage::class, 'auditable_id' => $locked->id, 'ip_address' => $request->ip()]);
            if ($locked->sms_blast_id === null && $locked->benefit_entitlement_id === null && $locked->birthday_year === null) {
                return 'direct';
            }

            SendSmsJob::dispatch($locked->id)->onConnection('database-atomic')->beforeCommit();

            return 'queued';
        });

        if ($delivery === 'direct') {
            $result = $smsService->deliverNow($message->id);

            return $result->status === SmsStatus::Sent
                ? back()->with('status', 'SMS submitted to the provider.')
                : back()->withErrors(['sms' => $result->failure_reason ?? 'SMS delivery could not be confirmed.']);
        }

        return back()->with('status', $delivery === 'mock' ? 'Mock resend completed. No SMS was sent.' : 'Failed SMS queued for retry.');
    }

    private function audience(?int $barangayId, ?int $programId)
    {
        return SeniorCitizen::query()->when($barangayId, fn ($query) => $query->where('barangay_id', $barangayId))
            ->when($programId, fn ($query) => $query->whereHas('activeAssignments', fn ($assignments) => $assignments->where('program_id', $programId)));
    }

    private function recipients(?int $barangayId, ?int $programId)
    {
        return $this->audience($barangayId, $programId)->select(['id', 'contact_number', 'representative_contact'])->where('status', 'VERIFIED');
    }
}
