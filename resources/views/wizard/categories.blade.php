@extends('layouts.wizard', ['current' => 5])

@section('title', 'Match your categories')
@section('width', 'max-w-4xl')

@section('content')
    @if (session('connect_error'))
        <div class="sw-error mb-6" role="alert"><x-sw-icon name="warning" class="h-5 w-5 shrink-0" /> {{ session('connect_error') }}</div>
    @endif

    @if ($loadError)
        <div class="sw-card p-8 text-center sm:p-12" role="alert">
            <span class="mx-auto inline-flex h-16 w-16 items-center justify-center rounded-full bg-rose-100 text-rose-600"><x-sw-icon name="warning" class="h-8 w-8" /></span>
            <h1 class="sw-title mt-6 !text-3xl">We couldn't load your categories</h1>
            <p class="sw-hint mx-auto">{{ $loadError }}</p>
            <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ route('wizard.categories', $session) }}" class="sw-btn sw-btn-primary"><x-sw-icon name="refresh" class="h-5 w-5" /> Try again</a>
                <a href="{{ route('wizard.step', [$session, 6]) }}" class="sw-btn sw-btn-ghost">Continue without categories</a>
            </div>
        </div>
    @else
        <p class="sw-eyebrow self-start">Where it goes</p>
        <h1 class="sw-title">Match your categories</h1>
        <p class="sw-hint">Pick a {{ $session->targetPlatform->name }} category once for each main category. It covers all its {{ ($updating ?? false) ? 'products, new ones and ones being updated' : 'new products' }}, sub-categories too. You can leave any of them empty.</p>

        <noscript><p class="sw-error mt-6">Choosing categories needs JavaScript. You can continue without matching any.</p></noscript>

        <form method="POST" action="{{ route('wizard.categories.save', $session) }}" class="mt-9 space-y-6" novalidate
              data-category-form data-search-url="{{ route('wizard.categories.search', $session) }}">
            @csrf

            <section class="sw-card px-5 py-2 sm:px-8">
                <div class="hidden gap-6 border-b border-slate-200 py-3 text-xs font-bold uppercase tracking-[0.08em] text-slate-500 sm:grid sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]" aria-hidden="true">
                    <span>{{ $session->sourcePlatform->name }} category</span>
                    <span>{{ $session->targetPlatform->name }} category</span>
                </div>

                <ul class="divide-y divide-slate-100">
                    @foreach ($groups as $group)
                        @php($subs = $group['subs'])
                        <li class="py-4">
                            <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)] sm:items-center sm:gap-6">
                                <p id="category-label-{{ $group['row'] }}" class="min-w-0" title="{{ implode(', ', $group['examples']) }}{{ $group['count'] > count($group['examples']) ? ' and '.($group['count'] - count($group['examples'])).' more' : '' }}">
                                    <span class="font-semibold text-slate-900">{{ $group['label'] }}</span>
                                    <span class="text-sm text-slate-500">({{ $group['count'] }} {{ $group['count'] === 1 ? 'product' : 'products' }})</span>
                                    @if ($group['kind'] === 'website')<span class="block text-xs text-slate-500">Website category</span>@endif
                                </p>

                                @include('wizard.partials.category-picker', ['row' => $group['row'], 'match' => $chosen[$group['key']] ?? null, 'empty' => 'Select category', 'none' => 'No category'])
                            </div>

                            @if ($subs !== [])
                                {{-- Open when something in it is already chosen or needs attention. --}}
                                @php($open = collect($subs)->contains(fn ($sub) => isset($chosen[$sub['key']]) || $errors->has('categories.'.$sub['row'])))
                                <details class="group mt-2" @if ($open) open @endif>
                                    <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 text-sm font-semibold text-indigo-700 hover:underline [&::-webkit-details-marker]:hidden">
                                        <svg class="h-3.5 w-3.5 transition group-open:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                                        Set sub-categories separately ({{ count($subs) }})
                                    </summary>
                                    <ul class="mt-3 space-y-3">
                                        @foreach ($subs as $sub)
                                            {{-- Only the name is indented, so every dropdown stays in one straight column. --}}
                                            <li class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)] sm:items-center sm:gap-6">
                                                <p id="category-label-{{ $sub['row'] }}" class="min-w-0 border-l-2 border-indigo-100 pl-4">
                                                    <span class="text-slate-900">{{ $sub['label'] }}</span>
                                                    <span class="text-sm text-slate-500">({{ $sub['count'] }} {{ $sub['count'] === 1 ? 'product' : 'products' }})</span>
                                                </p>

                                                @include('wizard.partials.category-picker', ['row' => $sub['row'], 'match' => $chosen[$sub['key']] ?? null, 'empty' => 'Same as '.$sub['above'], 'none' => 'Same as '.$sub['above']])
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ route('wizard.step', [$session, 5]) }}" class="sw-btn sw-btn-ghost"><x-sw-icon name="arrow-left" class="h-4 w-4" /> Back</a>
                <button type="submit" class="sw-btn sw-btn-primary min-w-40">Continue <x-sw-icon name="arrow-right" class="h-5 w-5" /></button>
            </div>
        </form>
    @endif
@endsection
