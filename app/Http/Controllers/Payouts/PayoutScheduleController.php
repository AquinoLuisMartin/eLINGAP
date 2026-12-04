<?php

namespace App\Http\Controllers\Payouts;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payouts\StorePayoutScheduleRequest;
use App\Models\AuditLog;
use App\Models\BenefitEntitlement;
use App\Models\BenefitSchedule;
use App\Models\PayoutSchedule;
use App\Models\Program;
use App\Services\Reports\StaffReportPdf;
use App\Services\Reports\StaffReportSpreadsheet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PayoutScheduleController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', PayoutSchedule::class);
        $tab = match (true) {
            request()->routeIs('payout-schedules.history') => 'history',
            request()->routeIs('payout-schedules.processing') => 'processing',
            default => 'schedules',
        };
        $schedules = BenefitSchedule::query()->select(['id', 'program_id', 'reference_number', 'batch_name', 'scheduled_at', 'ends_at', 'location', 'status', 'published_at', 'started_at'])->with('program:id,name');
        match ($tab) {
            'history' => $schedules->whereIn('status', ['CLOSED', 'CANCELLED']),
            'processing' => $schedules->where('status', 'APPROVED'),
            default => $schedules->where(fn ($query) => $query->where('status', 'DRAFT')->orWhere(fn ($query) => $query->where('status', 'APPROVED')->whereNull('started_at')
                ->where(fn ($query) => $query->whereNotNull('published_at')->orWhere('scheduled_at', '>', now())))),
        };

        return view('payouts.schedules.index', [
            'tab' => $tab,
            'schedules' => $schedules->latest('scheduled_at')->latest('id')->paginate(15),
            'legacySchedules' => $tab === 'schedules' ? null : PayoutSchedule::query()->with('program:id,name')
                ->when($tab === 'processing', fn ($query) => $query->whereNotIn('status', ['CLOSED', 'COMPLETED', 'CANCELLED'])
                    ->whereHas('payouts', fn ($query) => $query->where('status', 'PENDING')))
                ->latest('scheduled_on')->latest('id')->paginate(15, pageName: 'legacyPage'),
        ]);
    }

    public function manage(BenefitSchedule $benefitSchedule): View
    {
        Gate::authorize('viewAny', BenefitSchedule::class);

        return view('payouts.schedules.batch', ['schedule' => $benefitSchedule]);
    }

    public function exportRecipients(Request $request, BenefitSchedule $benefitSchedule, string $format, StaffReportPdf $pdf, StaffReportSpreadsheet $spreadsheet): Response
    {
        Gate::authorize('viewAny', BenefitSchedule::class);

        $query = $benefitSchedule->listedEntitlements();
        $total = (clone $query)->count();
        $isPdf = $format === 'pdf';

        $benefitSchedule->load('program:id,name');
        $data = [
            'title' => 'Payout recipient masterlist',
            'type' => 'schedule-recipients',
            'headings' => ['OSCA ID', 'Senior citizen', 'Barangay', 'Original period', 'Amount', 'Status'],
            'rows' => $query->lazyById(200)->map(fn (BenefitEntitlement $entry) => [
                $entry->seniorCitizen->osca_id_number ?? 'Not issued',
                $entry->seniorCitizen->full_name,
                $entry->seniorCitizen->barangay->name,
                $entry->period_key,
                $entry->amount === null ? 'Awaiting funds' : ($isPdf ? 'PHP '.number_format((float) $entry->amount, 2) : (float) $entry->amount),
                $entry->scheduleStatusLabel(),
            ]),
            'total' => $total,
            'generatedAt' => now(),
            'generatedBy' => $request->user()->full_name,
            'filterLabels' => ['Schedule' => $benefitSchedule->reference_number, 'Program' => $benefitSchedule->program->name],
            'summary' => ['Payout window' => $benefitSchedule->payoutWindow(), 'Venue' => $benefitSchedule->location, 'Schedule status' => $benefitSchedule->workflowLabel()],
        ];
        $programName = Str::of(Str::ascii($benefitSchedule->program->name))
            ->replaceMatches('/[<>:"\/\\\\|?*%\x00-\x1F\x7F]/', ' ')->squish()->limit(120, '')->trim(' .')->toString();
        $start = $benefitSchedule->scheduled_at;
        $end = $benefitSchedule->ends_at;
        $window = $start->format('Y-m-d g-i A');
        if ($end !== null) {
            $window .= ' to '.$end->format($start->isSameDay($end) ? 'g-i A' : 'Y-m-d g-i A');
        }
        $filename = ($programName ?: 'Payout program').' - '.$window.'.'.$format;
        $headers = ['Cache-Control' => 'private, no-store'];
        $download = $isPdf
            ? response($pdf->renderScheduleMasterlist($data), 200, $headers + ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"'])
            : response()->streamDownload(fn () => $spreadsheet->write($data), $filename, $headers + ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);

        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'report.exported', 'new_values' => ['report' => 'schedule-recipients', 'schedule_id' => $benefitSchedule->id, 'format' => $format, 'total' => $total], 'ip_address' => $request->ip()]);

        return $download;
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', PayoutSchedule::class);

        $canScheduleBenefits = $request->user()->can('manage', BenefitSchedule::class);
        $selection = $request->validate([
            'program_id' => $request->input('program_id') === 'other'
                ? ['nullable', 'in:other']
                : ['nullable', 'integer', Rule::exists('programs', 'id')],
            'schedule_id' => ['nullable', 'integer', 'exists:benefit_schedules,id'],
        ]);
        $selected = $selection['program_id'] ?? null;
        $program = filled($selected) && $selected !== 'other' ? Program::findOrFail($selected) : null;
        $scheduleId = $selection['schedule_id'] ?? null;
        if ($scheduleId !== null) {
            abort_unless($program && BenefitSchedule::query()->where('program_id', $program->id)->whereKey($scheduleId)->exists(), 404);
        } elseif ($program) {
            abort_unless(in_array($program->status, ['ACTIVE', 'UPCOMING'], true), 422, 'Select an active or upcoming program.');
        }
        if ($selected !== null && $scheduleId === null) {
            Gate::authorize('manage', BenefitSchedule::class);
        }

        return view('payouts.schedules.create', [
            'programs' => $canScheduleBenefits ? Program::query()->whereIn('status', ['ACTIVE', 'UPCOMING'])->orderBy('name')->get(['id', 'name']) : collect(),
            'selectedProgramId' => $selected, 'selectedProgram' => $program,
            'selectedScheduleId' => $scheduleId, 'canScheduleBenefits' => $canScheduleBenefits,
        ]);
    }

    public function store(StorePayoutScheduleRequest $request): RedirectResponse
    {
        Gate::authorize('manage', BenefitSchedule::class);

        return redirect()->route('payout-schedules.create', ['program_id' => $request->integer('program_id')])
            ->withInput($request->only('scheduled_on', 'amount'))
            ->with('status', 'Review the schedule details and prepare the eligible beneficiary list.');
    }

    public function show(PayoutSchedule $payoutSchedule): View
    {
        Gate::authorize('view', $payoutSchedule);

        return view('payouts.schedules.show', [
            'schedule' => $payoutSchedule->load('program:id,name'),
            'payouts' => $payoutSchedule->payouts()->select(['id', 'payout_schedule_id', 'senior_citizen_id', 'status'])
                ->with('seniorCitizen:id,first_name,middle_name,last_name,name_suffix')->latest('id')->paginate(20),
        ]);
    }
}
