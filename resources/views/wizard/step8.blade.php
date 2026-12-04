@extends('layouts.wizard', ['current' => 7])

@section('title', 'Results')
@section('width', 'max-w-4xl')

@php
    $attention = $totals['failed'] + $totals['failed_runs'];
    $allGood = $attention === 0;
    $finished = $session->status === 'completed';
    $icons = ['products' => 'cube', 'inventory' => 'layers', 'orders' => 'receipt', 'fulfilment' => 'truck'];
        $pills = [
            'created' => ['Created', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
            'updated' => ['Updated', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
            'skipped_duplicate' => ['Already existed', 'bg-slate-100 text-slate-600 ring-slate-200'],
            'failed' => ['Needs attention', 'bg-rose-50 text-rose-700 ring-rose-200'],
            'deferred' => ['Left for a bigger run', 'bg-amber-50 text-amber-800 ring-amber-200'],
        ];
@endphp

@section('content')
    {{-- The headline --}}
    <header class="sw-rise text-center">
        <span class="mx-auto flex h-24 w-24 items-center justify-center rounded-full text-white shadow-2xl {{ $allGood ? 'bg-gradient-to-br from-emerald-400 to-teal-500 shadow-emerald-500/30' : 'bg-gradient-to-br from-amber-400 to-orange-500 shadow-amber-500/30' }}">
            <x-sw-icon :name="$allGood ? 'sparkles' : 'warning'" class="h-12 w-12" />
        </span>

        <p class="sw-eyebrow mt-8">Your results &middot; {{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }}</p>

        @if ($allGood && $totals['updated'] > 0)
            <h1 class="sw-title">All done. {{ $totals['created'] > 0 ? number_format($totals['created']).' created and ' : '' }}{{ number_format($totals['updated']) }} updated in {{ $session->targetPlatform->name }}.</h1>
        @elseif ($allGood && $totals['created'] > 0)
            <h1 class="sw-title">All done. {{ number_format($totals['created']) }} {{ \Illuminate\Support\Str::plural('record', $totals['created']) }} moved to {{ $session->targetPlatform->name }}.</h1>
        @elseif ($allGood && $runs->contains(fn ($r) => $r->records->contains(fn ($rec) => $rec->payload['warn'] ?? false)))
            <h1 class="sw-title">Nothing was copied. See why below.</h1>
        @elseif ($allGood)
            <h1 class="sw-title">Nothing needed moving. Everything already existed in {{ $session->targetPlatform->name }}.</h1>
        @else
            <h1 class="sw-title">{{ $totals['updated'] > 0 ? number_format($totals['created']).' created, '.number_format($totals['updated']).' updated' : number_format($totals['created']).' moved' }}, {{ number_format($attention) }} {{ $attention === 1 ? 'record needs' : 'records need' }} attention.</h1>
            <p class="sw-hint mx-auto">The list below says what to do about each one. Fix them and run again: anything already moved is skipped.</p>
        @endif
        @if ($earlierRounds > 0)
            <p class="mt-4 text-sm text-slate-500">This shows your latest transfer. {{ $earlierRounds === 1 ? 'The earlier one is' : 'The '.$earlierRounds.' earlier ones are' }} in the report you can download below.</p>
        @endif
    </header>

    {{-- The numbers --}}
    <dl class="sw-rise sw-rise-2 mt-10 grid gap-3 sm:gap-5 {{ $totals['updated'] > 0 ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-3' }}">
        <div class="sw-card p-5 text-center sm:p-7">
            <dd class="bg-gradient-to-br from-emerald-500 to-teal-600 bg-clip-text text-4xl font-extrabold text-transparent sm:text-5xl">{{ number_format($totals['created']) }}</dd>
            <dt class="mt-1 text-sm font-medium text-slate-500">created</dt>
        </div>
        @if ($totals['updated'] > 0)
            <div class="sw-card p-5 text-center sm:p-7">
                <dd class="text-4xl font-extrabold text-indigo-700 sm:text-5xl">{{ number_format($totals['updated']) }}</dd>
                <dt class="mt-1 text-sm font-medium text-slate-500">updated</dt>
            </div>
        @endif
        <div class="sw-card p-5 text-center sm:p-7">
            <dd class="text-4xl font-extrabold text-slate-700 sm:text-5xl">{{ number_format($totals['skipped']) }}</dd>
            <dt class="mt-1 text-sm font-medium text-slate-500">already existed</dt>
        </div>
        <div class="sw-card p-5 text-center sm:p-7">
            <dd class="text-4xl font-extrabold sm:text-5xl {{ $attention ? 'text-rose-600' : 'text-slate-700' }}">{{ number_format($attention) }}</dd>
            <dt class="mt-1 text-sm font-medium text-slate-500">need attention</dt>
        </div>
    </dl>

    {{-- Per type of data --}}
    <div class="sw-rise sw-rise-3 mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($runs as $run)
            <div class="flex items-center gap-4 rounded-2xl bg-white/70 p-4 ring-1 ring-slate-900/5 backdrop-blur">
                <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-100 text-indigo-700"><x-sw-icon :name="$icons[$run->entity] ?? 'cube'" class="h-5 w-5" /></span>
                <div class="min-w-0">
                    <p class="font-bold text-slate-900">{{ $entityLabels[$run->entity] ?? $run->entity }}</p>
                    @if ($run->status === 'failed')
                        <p class="text-sm font-medium text-rose-700">Did not finish.</p>
                    @else
                        <p class="text-sm text-slate-600">
                            @php($changed = $run->records->where('status', 'updated')->count())
                            {{ $run->created }} created &middot; @if ($changed){{ $changed }} updated &middot; @endif{{ $run->skipped }} existed &middot;
                            <span class="{{ $run->failed ? 'font-semibold text-rose-700' : '' }}">{{ $run->failed }} to fix</span>
                        </p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    {{-- The fix list --}}
    @if ($fixList !== [])
        <section class="mt-12" aria-labelledby="fix-heading">
            <h2 id="fix-heading" class="text-2xl font-extrabold tracking-tight text-slate-900">What to fix</h2>
            <ul class="mt-5 space-y-4">
                @foreach ($fixList as $item)
                    <li class="sw-card p-5 sm:p-6">
                        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <span class="text-lg font-bold text-slate-900">{{ $item['count'] }} of your {{ strtolower($item['entity']) === 'inventory' ? 'stock levels' : strtolower($item['entity']) }} {{ $item['count'] === 1 ? 'needs' : 'need' }} attention</span>
                            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $item['entity'] }}</span>
                        </div>
                        <p class="mt-3 rounded-xl bg-rose-50 px-4 py-2.5 text-sm font-medium text-rose-700 ring-1 ring-rose-100">{{ $item['message'] }}</p>
                        <p class="mt-3 flex items-start gap-2 text-slate-700">
                            <x-sw-icon name="bolt" class="mt-0.5 h-5 w-5 shrink-0 text-indigo-500" />
                            <span><span class="font-semibold">What to do:</span> {{ $item['fix'] }}</span>
                        </p>
                        <p class="mt-3 text-sm text-slate-500">
                            {{ implode(', ', array_slice($item['records'], 0, 6)) }}@if ($item['count'] > 6) and {{ $item['count'] - 6 }} more (all in the report)@endif
                        </p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- Moved, with a heads-up (for example a bundle that arrived as one product) --}}
    @php($noted = $runs->flatMap(fn ($r) => $r->records->filter(fn ($rec) => filled($rec->message) && (in_array($rec->status, ['created', 'deferred'], true) || ($rec->payload['warn'] ?? false)))))
    @if ($noted->isNotEmpty())
        <section class="mt-6 rounded-2xl bg-amber-50/70 p-5 ring-1 ring-amber-200/60">
            <h2 class="font-bold text-amber-900">{{ $noted->count() }} {{ $noted->count() === 1 ? 'record' : 'records' }} with something to know</h2>
            <ul class="mt-3 divide-y divide-amber-100 text-sm">
                @foreach ($noted->groupBy('message') as $message => $group)
                    <li class="py-2.5">
                        <p class="text-amber-900"><span class="font-semibold">{{ $group->count() }} {{ $group->count() === 1 ? 'record' : 'records' }}:</span> {{ $message }}</p>
                        <p class="mt-1 text-xs text-slate-600">{{ $group->take(4)->map(fn ($r) => $r->payload['name'] ?? $r->match_key ?? 'Record '.$r->source_ref)->implode(', ') }}@if ($group->count() > 4) and {{ $group->count() - 4 }} more (all in the report)@endif</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- The data itself: every record of each run, and what happened to it --}}
    @foreach ($tables as $table)
        @php($run = $table['run'])
        @php($rows = $table['rows'])
        @php($label = $entityLabels[$run->entity] ?? $run->entity)
        @php($hasQty = $table['hasQuantity'])
        <section id="table-{{ $table['entity'] }}" class="mt-10 scroll-mt-4" aria-label="{{ $label }} moved">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-2xl font-extrabold tracking-tight text-slate-900">{{ $label }}</h2>
                <p class="text-sm text-slate-500">{{ $run->records->count() }} {{ \Illuminate\Support\Str::plural('record', $run->records->count()) }} &middot; {{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }}</p>
            </div>
            @if ($table['searchable'])
                {{-- A plain GET form: it works without JavaScript. The other tables keep their page and search. --}}
                <form method="GET" action="{{ route('wizard.step', [$session, 7]) }}#table-{{ $table['entity'] }}" class="mt-4 flex flex-wrap items-center gap-2" role="search">
                    @foreach (request()->query() as $key => $value)
                        @if (is_string($value) && $key !== $table['entity'].'_q' && $key !== $table['entity'].'_page')
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endif
                    @endforeach
                    <label class="sr-only" for="search-{{ $table['entity'] }}">Search {{ strtolower($label) }}</label>
                    <input id="search-{{ $table['entity'] }}" type="search" name="{{ $table['entity'] }}_q" value="{{ $table['search'] }}" maxlength="100"
                           placeholder="Search by name, {{ $run->entity === 'orders' || $run->entity === 'fulfilment' ? 'order number' : 'SKU' }} or ID"
                           class="w-full rounded-lg border-0 bg-white px-4 py-2.5 text-sm text-slate-900 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500 sm:w-80">
                    <button type="submit" class="sw-btn sw-btn-outline px-4 py-2.5 text-xs">Search</button>
                    @if ($table['search'] !== '')
                        <a href="{{ request()->fullUrlWithoutQuery([$table['entity'].'_q', $table['entity'].'_page']) }}#table-{{ $table['entity'] }}" class="text-sm font-semibold text-indigo-700 hover:underline">Clear</a>
                    @endif
                </form>
            @endif
            @if ($rows->total() === 0)
                <p class="sw-card mt-4 px-5 py-6 text-center text-sm text-slate-600">No {{ strtolower($label) }} match &ldquo;{{ $table['search'] }}&rdquo;.</p>
            @else
            <div class="sw-card mt-4 overflow-x-auto">
                <table class="w-full min-w-[46rem] text-left text-sm">
                    <thead>
                        <tr class="border-b border-slate-100 text-xs font-bold uppercase tracking-[0.08em] text-slate-500">
                            <th class="px-4 py-3 sm:px-5">Record</th>
                            <th class="px-4 py-3">{{ $run->entity === 'orders' || $run->entity === 'fulfilment' ? 'Order' : 'SKU' }}</th>
                            @if ($hasQty)<th class="px-4 py-3 text-right">Quantity</th>@endif
                            <th class="px-4 py-3">Result</th>
                            <th class="px-4 py-3">ID in {{ $session->sourcePlatform->name }}</th>
                            <th class="px-4 py-3 pr-5">ID in {{ $session->targetPlatform->name }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $rec)
                            @php([$pillText, $pillClass] = ($rec->payload['warn'] ?? false) ? [$run->entity === 'products' ? 'Not updated' : 'Not copied', 'bg-amber-50 text-amber-800 ring-amber-200'] : ($pills[$rec->status] ?? [ucfirst(str_replace('_', ' ', $rec->status)), 'bg-slate-100 text-slate-600 ring-slate-200']))
                            <tr class="align-top">
                                <td class="px-4 py-3 font-semibold text-slate-900 sm:px-5">{{ $rec->payload['name'] ?? $rec->match_key ?? 'Record '.$rec->source_ref }}</td>
                                <td class="min-w-[7.5rem] px-4 py-3 font-mono text-xs text-slate-600">{{ $rec->match_key }}</td>
                                @if ($hasQty)<td class="px-4 py-3 text-right tabular-nums text-slate-700">{{ isset($rec->payload['quantity']) ? rtrim(rtrim(number_format((float) $rec->payload['quantity'], 2, '.', ''), '0'), '.') : '' }}</td>@endif
                                <td class="px-4 py-3">
                                    <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $pillClass }}">{{ $pillText }}</span>
                                    @if (filled($rec->message) && $rec->status !== 'created')<span class="mt-1 block max-w-xs text-xs text-slate-500">{{ $rec->message }}</span>@endif
                                </td>
                                <td class="min-w-[9.25rem] max-w-[10rem] break-all px-4 py-3 font-mono text-xs text-slate-600">{{ $rec->sourceId() }}</td>
                                <td class="min-w-[9.25rem] max-w-[10rem] break-all px-4 py-3 pr-5 font-mono text-xs text-slate-600">{{ $rec->targetId() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->hasPages() || $table['search'] !== '')
                <p class="mt-3 text-center text-xs text-slate-500">Showing {{ number_format($rows->firstItem()) }}&ndash;{{ number_format($rows->lastItem()) }} of {{ number_format($rows->total()) }}{{ $table['search'] !== '' ? ' matching (of '.number_format($table['total']).')' : '' }}</p>
            @endif
            @include('wizard.partials.pager', ['rows' => $rows, 'label' => $label])
            @endif
        </section>
    @endforeach

    {{-- The report --}}
    <section class="mt-12" aria-labelledby="report-heading">
        <div class="sw-card flex flex-col gap-5 p-6 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-6 sm:p-8">
            <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-700"><x-sw-icon name="download" class="h-7 w-7" /></span>
            <div class="min-w-0 flex-1 sm:basis-64">
                <h2 id="report-heading" class="text-xl font-bold text-slate-900">Keep a copy</h2>
                <p class="mt-1 text-slate-600">Every record, what happened to it and how to fix it, as a spreadsheet.</p>
            </div>
            <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:flex-wrap">
                <a href="{{ route('wizard.report', $session) }}" class="sw-btn sw-btn-outline w-full px-5 py-3 text-sm sm:w-auto">Download the report (CSV)</a>
                <form method="POST" action="{{ route('wizard.report.email', $session) }}">
                    @csrf
                    <button class="sw-btn sw-btn-outline w-full px-5 py-3 text-sm sm:w-auto">Email it to {{ $session->user->email }}</button>
                </form>
            </div>
        </div>
    </section>

    {{-- The next step --}}
    <section class="mt-6 overflow-hidden rounded-xl border border-brand-cyan/30 bg-gradient-to-br from-slate-900 via-slate-900 to-indigo-900 p-8 text-white shadow-2xl shadow-slate-900/30 sm:p-10" aria-labelledby="next-heading">
        <h2 id="next-heading" class="text-3xl font-extrabold tracking-tight">Want this running all the time?</h2>
        <p class="mt-3 max-w-xl text-lg leading-relaxed text-indigo-50">
            This free sync moved a sample. We can keep {{ $session->sourcePlatform->name }} and {{ $session->targetPlatform->name }} in step automatically, with every record and every data type.
        </p>
        <div class="mt-7 flex flex-wrap items-start gap-3">
            <form method="POST" action="{{ route('wizard.sales', $session) }}">
                @csrf
                <input type="hidden" name="type" value="call">
                <button class="sw-btn bg-white text-indigo-700 shadow-lg hover:-translate-y-0.5 hover:bg-indigo-50"><x-sw-icon name="calendar" class="h-5 w-5" /> {{ $requested['call'] ? 'Book a call again' : 'Book a call' }}</button>
            </form>
            <form method="POST" action="{{ route('wizard.sales', $session) }}">
                @csrf
                <input type="hidden" name="type" value="quote">
                <button class="sw-btn border-2 border-white/60 text-white hover:-translate-y-0.5 hover:bg-white/10"><x-sw-icon name="receipt" class="h-5 w-5" /> {{ $requested['quote'] ? 'Quote requested' : 'Get a quote' }}</button>
            </form>
        </div>
        @if ($requested['call'] && ! $bookingUrl)<p class="mt-4 text-sm text-indigo-100">We have your request and will be in touch.</p>@endif
    </section>

    {{-- Finish --}}
    <div class="mt-10 flex flex-wrap items-center justify-center gap-4">
        @if (! $finished)
            <form method="POST" action="{{ route('wizard.finish', $session) }}">
                @csrf
                <button class="sw-btn bg-slate-900 text-white shadow-lg hover:-translate-y-0.5 hover:bg-slate-800"><x-sw-icon name="lock" class="h-5 w-5" /> Finish and remove my connection details</button>
            </form>
            <a href="{{ route('wizard.step', [$session, 5]) }}" class="sw-btn sw-btn-ghost">{{ $allGood ? 'Move more records' : 'Fix and run again' }}</a>
        @else
            <a href="{{ route('wizard.start', ['new' => 1]) }}" class="sw-btn sw-btn-primary px-9 py-5 text-lg">Start another sync <x-sw-icon name="arrow-right" class="h-5 w-5" /></a>
        @endif
    </div>
@endsection

@section('footer', 'Thanks for trying the Free Sync Wizard.')
