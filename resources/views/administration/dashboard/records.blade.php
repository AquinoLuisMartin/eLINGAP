<section class="page-intro"><div><p class="section-kicker">Registry monitoring</p><h2>Senior Records Registry</h2><p class="section-subtitle">{{ number_format($this->summary['seniors']) }} registered seniors across {{ number_format($this->barangayCounts->count()) }} barangays.</p></div></section>
<dl class="mb-5 grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4" aria-label="Registry summary">
    @foreach ($this->registryCounts as $label => $total)
        <x-admin.stat-card :label="$label" :value="$total" :icon="$loop->first ? 'users' : 'calendar-days'" wire:key="registry-count-{{ $loop->index }}" />
    @endforeach
</dl>
<div class="panel table-panel" wire:loading.class="data-refreshing" wire:target="search,recordFilter,previousPage,nextPage,gotoPage">
    <div class="table-tools"><div class="filter-pills">
        @foreach (['All', 'VERIFIED', 'DECEASED', 'TRANSFERRED'] as $filter)
            <button wire:key="record-filter-{{ $filter }}" type="button" class="{{ $recordFilter === $filter ? 'selected' : '' }}" aria-pressed="{{ $recordFilter === $filter ? 'true' : 'false' }}" wire:click="$set('recordFilter', '{{ $filter }}')">{{ ucfirst(strtolower($filter)) }}</button>
        @endforeach
    </div></div>
    <p wire:loading wire:target="search,recordFilter" role="status">Updating records...</p>
    <div class="table-scroll" role="region" aria-label="Senior records" tabindex="0"><table><thead><tr><th>OSCA ID No.</th><th>Senior citizen</th><th>Barangay</th><th>Age</th><th>Status</th><th>Last updated</th><th>Details</th></tr></thead><tbody>
        @forelse ($this->filteredRecords as $record)
            <tr wire:key="record-{{ $record->id }}"><td>{{ $record->osca_id_number ?: 'Not issued' }}</td><td>{{ $record->full_name }}</td><td>{{ $record->barangay?->name ?? 'Unassigned' }}</td><td>{{ $record->birth_date->age }}</td><td><span class="ui-label">{{ ucfirst(strtolower($record->status->value)) }}</span></td><td>{{ $record->updated_at->format('M j, Y') }}</td><td><a class="text-button" href="{{ route('administration.senior-citizens.show', $record) }}">Details</a></td></tr>
        @empty
            <tr><td colspan="7"><div class="empty-log-state"><strong>No matching senior records</strong><span>Adjust your search and status filter. Senior registration is managed by OSCA staff.</span></div></td></tr>
        @endforelse
    </tbody></table></div>
    {{ $this->filteredRecords->links('administration.dashboard.pagination') }}
    <div class="table-footer"><span>Showing {{ $this->filteredRecords->firstItem() ?? 0 }}-{{ $this->filteredRecords->lastItem() ?? 0 }} of {{ number_format($this->filteredRecords->total()) }} matching records</span></div>
</div>
