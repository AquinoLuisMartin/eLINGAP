@extends('layouts.app')

@section('content')
    <x-workspace-navigation section="payouts" />
    <x-staff.page-header :title="match ($tab) { 'processing' => 'Payout Processing', 'history' => 'Payout History', default => 'Payout Schedules' }">
        @if ($tab === 'schedules')
            @can('manage', \App\Models\BenefitSchedule::class)
                <a class="primary-button" href="{{ route('payout-schedules.create') }}">New payout schedule</a>
            @endcan
        @elseif ($tab === 'history')
            <a class="secondary-button" href="{{ route('payouts.index', ['status' => 'CLAIMED']) }}">View claim records</a>
        @endif
    </x-staff.page-header>

    <x-staff.table label="Payout schedules">
        <table>
            <thead><tr><th scope="col">Reference / Batch</th><th scope="col">Program</th><th scope="col">Payout window</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
            <tbody>
                @forelse ($schedules as $schedule)
                    <tr>
                        <td>{{ $schedule->reference_number }}@if ($schedule->batch_name)<p class="text-xs text-slate-500">{{ $schedule->batch_name }}</p>@endif</td>
                        <td>{{ $schedule->program->name }}</td>
                        <td>{{ $schedule->payoutWindow() }}<p class="text-xs text-slate-500">{{ $schedule->location }}</p></td>
                        <td><x-badge :status="$schedule->workflowLabel()" /></td>
                        <td><a class="text-button" href="{{ route('payout-schedules.manage', ['benefitSchedule' => $schedule, ...($tab === 'processing' ? ['from' => 'processing'] : [])]) }}">{{ match ($schedule->workflowLabel()) { 'Draft' => 'Review schedule', 'Scheduled' => $tab === 'processing' ? 'Open for processing' : 'Open schedule', 'Ongoing' => 'Process payout', default => 'View schedule' } }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">{{ match ($tab) { 'processing' => 'No published payouts to process.', 'history' => 'No completed or cancelled schedules.', default => 'No draft or scheduled payouts.' } }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-staff.table>
    {{ $schedules->links() }}

    @if ($legacySchedules?->isNotEmpty())
        <h3 class="mb-3 mt-6 text-lg font-semibold">Legacy payout schedules</h3>
        <x-staff.table label="Legacy payout schedules">
            <table>
                <thead><tr><th scope="col">Reference</th><th scope="col">Program</th><th scope="col">Date</th><th scope="col">Amount</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @foreach ($legacySchedules as $schedule)
                        <tr><td><a class="text-button" href="{{ route('payout-schedules.show', $schedule) }}">{{ $schedule->reference_number }}</a></td><td>{{ $schedule->program->name }}</td><td>{{ $schedule->scheduled_on->format('M j, Y') }}</td><td>{{ \App\Support\PhilippineCurrency::format($schedule->amount) }}</td><td><x-badge :status="$schedule->status" /></td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-staff.table>
        {{ $legacySchedules->links() }}
    @endif
@endsection
