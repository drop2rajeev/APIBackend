{{-- Simple previous / next pager for any LengthAwarePaginator. --}}
@if ($paginator->hasPages())
    <div class="d-flex align-items-center justify-content-between px-4 py-3 small" style="border-top: 1px solid var(--sa-border)">
        <span class="sa-muted">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} of {{ number_format($paginator->total()) }}</span>
        <div class="d-flex gap-2">
            <a href="{{ $paginator->previousPageUrl() ?? '#' }}" class="btn sa-btn-ghost sa-btn-sm {{ $paginator->onFirstPage() ? 'disabled' : '' }}">Previous</a>
            <span class="sa-muted align-self-center">Page {{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
            <a href="{{ $paginator->nextPageUrl() ?? '#' }}" class="btn sa-btn-ghost sa-btn-sm {{ $paginator->hasMorePages() ? '' : 'disabled' }}">Next</a>
        </div>
    </div>
@endif
