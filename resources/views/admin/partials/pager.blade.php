{{-- Previous / next pager: "x–y of N" for a length-aware paginator; a simple one (big logs, no COUNT query) shows the page number only. --}}
@if ($paginator->hasPages())
    @php $knowsTotal = $paginator instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator; @endphp
    <div class="d-flex align-items-center justify-content-between px-4 py-3 small" style="border-top: 1px solid var(--sa-border)">
        <span class="sa-muted">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }}@if ($knowsTotal) of {{ number_format($paginator->total()) }}@endif</span>
        <div class="d-flex gap-2">
            <a href="{{ $paginator->previousPageUrl() ?? '#' }}" class="btn sa-btn-ghost sa-btn-sm {{ $paginator->onFirstPage() ? 'disabled' : '' }}">Previous</a>
            <span class="sa-muted align-self-center">Page {{ $paginator->currentPage() }}@if ($knowsTotal) / {{ $paginator->lastPage() }}@endif</span>
            <a href="{{ $paginator->nextPageUrl() ?? '#' }}" class="btn sa-btn-ghost sa-btn-sm {{ $paginator->hasMorePages() ? '' : 'disabled' }}">Next</a>
        </div>
    </div>
@endif
