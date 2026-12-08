@extends('layouts.app')

@section('content')
@php($history = in_array($schedule->status, ['CLOSED', 'COMPLETED', 'CANCELLED'], true))
<x-workspace-navigation section="payouts" :active="$history ? 'payout-schedules.history' : 'payout-schedules.processing'" />
<x-staff.page-header :title="$schedule->reference_number" :description="$schedule->program->name">
    <a class="primary-button" href="{{ route($history ? 'payout-schedules.history' : 'payout-schedules.processing') }}">Back to {{ $history ? 'history' : 'processing' }}</a>
</x-staff.page-header>
<section class="panel mb-5">
    <dl class="workspace-detail-grid">
        <div><dt>Scheduled date</dt><dd>{{ $schedule->scheduled_on->format('M j, Y') }}</dd></div>
        <div><dt>Amount</dt><dd>{{ \App\Support\PhilippineCurrency::format($schedule->amount) }}</dd></div>
    </dl>
</section>
@can('manage', \App\Models\BenefitSchedule::class)
    @if ($schedule->status === 'SCHEDULED')
        <form method="POST" action="{{ route('payout-schedules.legacy.start', $schedule) }}" class="mb-5" data-confirm-title="Start Payout?" data-confirm="Start recording claims for this payout batch.">
            @csrf
            @method('PATCH')
            <button type="submit" class="primary-button">Start Payout</button>
        </form>
    @elseif ($schedule->status === 'ONGOING')
        <details class="panel mb-5">
            <summary class="font-semibold">Finalize Payout</summary>
            <p class="my-3">{{ $claimedCount }} claimed · {{ $unclaimedCount }} unclaimed · {{ \App\Support\PhilippineCurrency::format($distributedAmount) }} distributed</p>
            <form method="POST" action="{{ route('payout-schedules.legacy.finalize', $schedule) }}" class="grid gap-3">
                @csrf
                @method('PATCH')
                <label class="flex items-start gap-2"><input type="checkbox" name="confirmed" value="1" required><span>I confirm that all recorded claim statuses and recipient information accurately reflect the actual distribution of benefits.</span></label>
                <div><button type="submit" class="primary-button">Confirm Finalization</button></div>
            </form>
        </details>
    @endif
@endcan
<x-staff.table label="Scheduled payouts" class="rounded-lg border bg-white">
    <table class="w-full text-left text-sm">
        <thead><tr><th scope="col">Beneficiary</th><th scope="col">Status</th><th scope="col" class="text-right">Action</th></tr></thead>
        <tbody>
            @forelse ($payouts as $payout)
                <tr><td>{{ $payout->seniorCitizen->full_name }}</td><td><x-badge :status="$payout->status->value === 'RELEASED' ? 'CLAIMED' : 'UNCLAIMED'" /></td><td class="text-right"><a class="secondary-button" href="{{ route('payouts.show', $payout) }}">View payout</a></td></tr>
            @empty
                <tr><td colspan="3" class="p-6 text-center">No payouts on this schedule.</td></tr>
            @endforelse
        </tbody>
    </table>
</x-staff.table>
<div class="mt-4">{{ $payouts->links() }}</div>
@endsection
