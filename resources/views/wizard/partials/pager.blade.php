{{-- Page numbers under a results table: first, last, and two either side of the current page. --}}
@if ($rows->hasPages())
    @php($current = $rows->currentPage())
    @php($last = $rows->lastPage())
    @php($shown = collect([1, $last])->merge(range(max(1, $current - 2), min($last, $current + 2)))->unique()->sort()->values())
    @php($button = 'inline-flex h-9 min-w-9 items-center justify-center rounded-lg px-3 text-sm font-semibold ring-1')
    <nav class="mt-4 flex flex-wrap items-center justify-center gap-1.5" aria-label="Pages of {{ $label }}">
        @if ($rows->onFirstPage())
            <span class="{{ $button }} text-slate-300 ring-slate-200" aria-disabled="true">Previous</span>
        @else
            <a href="{{ $rows->previousPageUrl() }}" rel="prev" class="{{ $button }} bg-white text-indigo-700 ring-slate-200 hover:bg-indigo-50">Previous</a>
        @endif

        @foreach ($shown as $i => $number)
            @if ($i > 0 && $number - $shown[$i - 1] > 1)
                <span class="px-1 text-slate-400" aria-hidden="true">&hellip;</span>
            @endif
            @if ($number === $current)
                <span class="{{ $button }} bg-indigo-600 text-white ring-indigo-600" aria-current="page">{{ $number }}</span>
            @else
                <a href="{{ $rows->url($number) }}" class="{{ $button }} bg-white text-slate-700 ring-slate-200 hover:bg-indigo-50" aria-label="Page {{ $number }}">{{ $number }}</a>
            @endif
        @endforeach

        @if ($rows->hasMorePages())
            <a href="{{ $rows->nextPageUrl() }}" rel="next" class="{{ $button }} bg-white text-indigo-700 ring-slate-200 hover:bg-indigo-50">Next</a>
        @else
            <span class="{{ $button }} text-slate-300 ring-slate-200" aria-disabled="true">Next</span>
        @endif
    </nav>
@endif
