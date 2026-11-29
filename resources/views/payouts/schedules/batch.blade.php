@extends('layouts.app')

@section('content')
    @php($list = match ($schedule->workflowLabel()) { 'Completed', 'Cancelled' => 'payout-schedules.history', 'Ongoing' => 'payout-schedules.processing', 'Scheduled' => request('from') === 'processing' ? 'payout-schedules.processing' : 'payout-schedules.index', default => 'payout-schedules.index' })
    <x-workspace-navigation section="payouts" :active="$list" />
    <x-staff.page-header title="Payout schedule">
        <a class="primary-button" href="{{ route($list) }}">Back to {{ match ($list) { 'payout-schedules.history' => 'history', 'payout-schedules.processing' => 'processing', default => 'schedules' } }}</a>
    </x-staff.page-header>
    <livewire:benefits.schedule-panel :schedule-id="$schedule->id" />
@endsection
