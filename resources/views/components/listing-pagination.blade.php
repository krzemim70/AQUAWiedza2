@props(['paginator'])

@if ($paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = [];
        for ($i = 1; $i <= $last; $i++) {
            if ($i === 1 || $i === $last || abs($i - $current) <= 2) {
                $pages[] = $i;
            }
        }
    @endphp
    <nav class="listing-pagination" aria-label="Paginacja wyników">
        <p class="!mb-0 text-sm text-muted tabular-nums">
            Wyświetlono {{ $paginator->firstItem() }} do {{ $paginator->lastItem() }} z {{ $paginator->total() }}
        </p>

        <ul class="listing-pagination-list">
            <li>
                @if ($paginator->onFirstPage())
                    <span class="listing-page-link listing-page-disabled" aria-disabled="true">Poprzednia</span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="listing-page-link">Poprzednia</a>
                @endif
            </li>

            @php($previousPage = null)
            @foreach ($pages as $pageNumber)
                @if ($previousPage !== null && $pageNumber - $previousPage > 1)
                    <li><span class="listing-page-ellipsis" aria-hidden="true">…</span></li>
                @endif
                <li>
                    @if ($pageNumber === $current)
                        <span class="listing-page-link listing-page-current tabular-nums" aria-current="page">{{ $pageNumber }}</span>
                    @else
                        <a
                            href="{{ $paginator->url($pageNumber) }}"
                            class="listing-page-link tabular-nums"
                            aria-label="Strona {{ $pageNumber }}"
                        >{{ $pageNumber }}</a>
                    @endif
                </li>
                @php($previousPage = $pageNumber)
            @endforeach

            <li>
                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="listing-page-link">Następna</a>
                @else
                    <span class="listing-page-link listing-page-disabled" aria-disabled="true">Następna</span>
                @endif
            </li>
        </ul>
    </nav>
@endif
