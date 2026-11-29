@extends('layouts.app')
@section('content')
<x-workspace-navigation section="payouts" active="payout-schedules.index" />
<div class="w-full min-w-0 max-w-full space-y-5">
<x-staff.page-header :title="$selectedScheduleId ? 'Review payout schedule' : 'New payout schedule'">
    <a href="{{ route('payout-schedules.index') }}" class="primary-button">&larr; Back to schedules</a>
</x-staff.page-header>
@if ($selectedScheduleId)
    <p class="mb-5 text-lg font-medium">{{ $selectedProgram->name }}</p>
@else
<form method="GET" action="{{ route('payout-schedules.create') }}" class="grid gap-4 rounded-lg border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900 sm:p-6">
    <div class="field-label"><label data-select-label>Program</label>

        <x-select id="payout-program" label="Program" name="program_id" required class="mt-2 block w-full">
            <option value="">Select program</option>
            @foreach ($programs as $program)<option value="{{ $program->id }}" @selected((string) $selectedProgramId === (string) $program->id)>{{ $program->name }}</option>@endforeach
            @if ($canScheduleBenefits)<option value="other" @selected($selectedProgramId === 'other')>Other - enter a new program</option>@endif
        </x-select>
    </div>
    <div class="flex justify-end"><x-button type="submit" class="w-full sm:w-auto">{{ $selectedProgramId ? 'Change program' : 'Continue to schedule details' }}</x-button></div>
</form>
@endif
@if ($selectedProgramId)
    <livewire:benefits.workspace :initial-program-id="(string) $selectedProgramId" :payout-mode="true" :initial-schedule-id="$selectedScheduleId" :key="'payout-program-'.$selectedProgramId.'-'.$selectedScheduleId" />
@endif
</div>
@endsection
