@extends('layouts.wizard', ['current' => 6])

@section('title', 'Review and run')
@section('width', 'max-w-4xl')

@if ($running)
    @push('head')<meta http-equiv="refresh" content="3">@endpush
@endif

@php
    $icons = ['products' => 'cube', 'inventory' => 'layers', 'orders' => 'receipt', 'fulfilment' => 'truck'];
@endphp

@section('content')
    <div class="{{ $running ? '' : 'sw-rise' }}">
        <p class="sw-eyebrow">Almost there</p>
        <h1 class="sw-title">Ready when you are</h1>
        <p class="sw-hint">Take a look, run a quick check, then we'll move everything over.</p>
    </div>

    @if (session('connect_error'))
        <div class="sw-error mt-8" role="alert"><x-sw-icon name="warning" class="h-5 w-5 shrink-0" /> {{ session('connect_error') }}</div>
    @endif

    {{-- What will happen --}}
    <section class="sw-card {{ $running ? '' : 'sw-rise sw-rise-2' }} mt-8 p-6 sm:p-8">
        <div class="flex flex-wrap items-center gap-4">
            <div class="flex items-center gap-3">
                <x-platform-badge :slug="$session->sourcePlatform->slug" :name="$session->sourcePlatform->name" />
                <span class="text-lg font-bold text-slate-900">{{ $session->sourcePlatform->name }}</span>
            </div>
            <x-sw-icon name="arrow-right" class="h-6 w-6 text-indigo-400" />
            <div class="flex items-center gap-3">
                <x-platform-badge :slug="$session->targetPlatform->slug" :name="$session->targetPlatform->name" />
                <span class="text-lg font-bold text-slate-900">{{ $session->targetPlatform->name }}</span>
            </div>
        </div>

        <ul class="mt-6 grid gap-3 sm:grid-cols-2">
            @foreach ($counts as $entity => $n)
                <li class="flex items-center gap-3 rounded-2xl bg-indigo-50/70 px-4 py-3 ring-1 ring-indigo-100">
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-white text-indigo-600 shadow-sm"><x-sw-icon :name="$icons[$entity] ?? 'cube'" class="h-5 w-5" /></span>
                    <span><span class="block font-bold text-slate-900">{{ number_format($n) }} {{ \Illuminate\Support\Str::plural($entity === 'inventory' ? 'stock level' : \Illuminate\Support\Str::singular(strtolower($entityLabels[$entity])), $n) }}</span><span class="text-sm text-slate-500">will be checked and moved</span></span>
                </li>
            @endforeach
            @foreach ($labels as $name => $value)
                <li class="flex items-center gap-3 rounded-2xl bg-white px-4 py-3 ring-1 ring-slate-900/5">
                    <span class="text-sm text-slate-500">{{ $name }}</span><span class="ml-auto font-semibold text-slate-900">{{ $value }}</span>
                </li>
            @endforeach
        </ul>

        @php($groups = isset($counts['products']) ? (array) ($session->selection['category_groups'] ?? []) : [])
        @if ($groups !== [])
            <div class="mt-4 rounded-2xl bg-white px-4 py-3 ring-1 ring-slate-900/5">
                <p class="text-sm font-bold text-slate-900">Category matches</p>
                <ul class="mt-2 space-y-1.5 text-sm">
                    @foreach ($groups as $group)
                        {{-- Sub-categories are listed only when they have a choice of their own. --}}
                        @php($own = array_values(array_filter($group['subs'] ?? [], fn ($sub) => isset($session->mapping['categories'][$sub['key']]))))
                        <li class="flex flex-wrap gap-x-2">
                            <span class="font-semibold text-slate-900">{{ $group['label'] }}</span>
                            <span class="text-slate-400" aria-hidden="true">&rarr;</span>
                            <span class="text-slate-600">{{ $session->mapping['categories'][$group['key']]['name'] ?? 'No '.$session->targetPlatform->name.' category'.($own !== [] ? ', except below' : '') }}</span>
                        </li>
                        @foreach ($own as $sub)
                            <li class="flex flex-wrap gap-x-2 pl-5">
                                <span class="text-slate-900">{{ $sub['label'] }}</span>
                                <span class="text-slate-400" aria-hidden="true">&rarr;</span>
                                <span class="text-slate-600">{{ $session->mapping['categories'][$sub['key']]['name'] }}</span>
                            </li>
                        @endforeach
                    @endforeach
                </ul>
                <a href="{{ route('wizard.categories', $session) }}" class="mt-2 inline-block text-sm font-semibold text-indigo-700 hover:underline">Change category matches</a>
            </div>
        @endif

        <ul class="mt-6 space-y-2 text-sm text-slate-600">
            @if ($updating)
                <li class="flex items-start gap-2"><x-sw-icon name="warning" class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" /> <span><strong>Updates are on.</strong> Products that already exist in {{ $session->targetPlatform->name }}, matched by SKU, are changed where {{ $session->sourcePlatform->name }} is different: {{ $updateTerms['changes'] ?? 'the details that differ' }}. {{ $updateTerms['kept'] ?? '' }} Nothing is deleted.</span></li>
                @if (count($counts) > 1)<li class="flex items-start gap-2"><x-sw-icon name="check" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" /> Other records that already exist are skipped.</li>@endif
            @else
                <li class="flex items-start gap-2"><x-sw-icon name="shield" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" /> Create only: nothing that already exists in {{ $session->targetPlatform->name }} is changed or deleted.</li>
                <li class="flex items-start gap-2"><x-sw-icon name="check" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" /> Records that already exist are skipped, matched by SKU.</li>
            @endif
            @if ($session->targetPlatform->slug === 'shopify')
                @if ($session->sourcePlatform->slug === 'odoo' && config('connectors.shopify.publish_when_published', true))
                    <li class="flex items-start gap-2"><x-sw-icon name="check" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" /> <span>Products that are <strong>published</strong> in Odoo are published in Shopify, so shoppers can see them. All other new products arrive as <strong>drafts</strong>.</span></li>
                @else
                    <li class="flex items-start gap-2"><x-sw-icon name="check" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" /> New products arrive in Shopify as <strong>drafts</strong>, so nothing goes live on your store.</li>
                @endif
            @endif
        </ul>

        <a href="{{ route('wizard.step', [$session, 5]) }}" class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-indigo-700 hover:underline">
            <x-sw-icon name="arrow-left" class="h-4 w-4" /> Change these choices
        </a>
    </section>

    {{-- The real transfer is running --}}
    @if ($running)
        <section class="sw-card mt-6 p-8 text-center" role="status">
            <span class="sw-pulse-ring mx-auto inline-flex h-20 w-20 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-indigo-700 text-white shadow-xl shadow-indigo-500/30">
                <svg class="sw-spin h-9 w-9" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
            </span>
            <h2 class="mt-6 text-2xl font-extrabold text-slate-900">Your transfer is running…</h2>
            <p class="mx-auto mt-2 max-w-md text-slate-600">This page refreshes by itself. You can also come back later with your sign-in link.</p>
            <ul class="mx-auto mt-6 flex max-w-md flex-wrap justify-center gap-2">
                @foreach ($liveRuns as $run)
                    <li class="rounded-full bg-indigo-50 px-4 py-1.5 text-sm font-semibold text-indigo-700 ring-1 ring-indigo-100">
                        {{ $entityLabels[$run->entity] ?? $run->entity }}: {{ str_replace('_', ' ', $run->status) }}
                    </li>
                @endforeach
            </ul>
        </section>
    @else
        @foreach ($liveRuns->where('status', 'failed') as $run)
            <div class="sw-error mt-6" role="alert"><x-sw-icon name="warning" class="h-5 w-5 shrink-0" /> {{ $entityLabels[$run->entity] ?? $run->entity }} could not be transferred: {{ $run->error }}</div>
        @endforeach

        {{-- 1. The check --}}
        <section class="sw-card mt-6 p-6 sm:p-8">
            <div class="flex items-start gap-4">
                <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-100 font-extrabold text-indigo-700">1</span>
                <div>
                    <h2 class="text-xl font-bold text-slate-900">Dry run</h2>
                    <p class="mt-1 text-slate-600">We check every record and tell you what would happen. Nothing is created.</p>
                </div>
            </div>

            @if ($dryRuns->isNotEmpty())
                <div class="mt-6 space-y-5">
                    @foreach ($dryRuns as $run)
                        <div class="rounded-2xl bg-white/80 p-5 ring-1 ring-slate-900/5">
                            <p class="font-bold text-slate-900">{{ $entityLabels[$run->entity] ?? $run->entity }}</p>
                            @if ($run->status === 'failed')
                                <p class="mt-2 text-sm font-medium text-rose-700">{{ $run->error }}</p>
                            @else
                                @php($headsUp = $run->records->filter(fn ($rec) => in_array($rec->status, ['would_create', 'deferred'], true) || ($rec->payload['warn'] ?? false))->groupBy('message'))
                                @php($leftOut = $run->records->where('status', 'deferred')->count())
                                @php($changing = $run->records->where('status', 'would_update')->values())
                                <div class="mt-3 flex flex-wrap gap-2 text-sm font-semibold">
                                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-emerald-700 ring-1 ring-emerald-100">{{ $run->created }} would be created</span>
                                    @if ($updating && $run->entity === 'products')<span class="rounded-full bg-indigo-50 px-3 py-1 text-indigo-700 ring-1 ring-indigo-200">{{ $changing->count() }} would be updated</span>@endif
                                    <span class="rounded-full bg-slate-100 px-3 py-1 text-slate-600">{{ $run->skipped }} {{ (int) $run->skipped === 1 ? 'already exists' : 'already exist' }} (skipped)</span>
                                    <span class="rounded-full px-3 py-1 {{ $run->failed ? 'bg-rose-50 text-rose-700 ring-1 ring-rose-100' : 'bg-slate-100 text-slate-600' }}">{{ $run->failed }} with problems</span>
                                    @if ($leftOut ?? 0)<span class="rounded-full bg-amber-50 px-3 py-1 text-amber-800 ring-1 ring-amber-100">{{ $leftOut }} left for a bigger run</span>@endif
                                </div>
                                @php($problems = $run->records->where('status', 'failed'))
                                @if ($problems->isNotEmpty())
                                    <ul class="mt-4 divide-y divide-slate-100 rounded-xl border border-slate-100 text-sm">
                                        @foreach ($problems->take(10) as $rec)
                                            <li class="flex flex-wrap justify-between gap-x-4 gap-y-1 px-4 py-2.5">
                                                <span class="font-medium text-slate-800">{{ $rec->payload['name'] ?? $rec->match_key ?? 'Record '.$rec->source_ref }}</span>
                                                <span class="text-rose-700">{{ $rec->message }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($problems->count() > 10)<p class="mt-2 text-xs text-slate-500">and {{ $problems->count() - 10 }} more.</p>@endif
                                @endif
                                {{-- Every change, before anything is changed --}}
                                @if ($changing->isNotEmpty())
                                    <div class="mt-4 rounded-xl border border-indigo-200 bg-indigo-50/50">
                                        <p class="px-4 pt-3 text-sm font-bold text-slate-900">What would change in {{ $session->targetPlatform->name }}</p>
                                        <ul class="mt-1 max-h-96 divide-y divide-indigo-100 overflow-y-auto text-sm" tabindex="0">
                                            @foreach ($changing as $rec)
                                                <li class="px-4 py-3">
                                                    <p class="font-semibold text-slate-900">{{ $rec->payload['name'] ?? $rec->match_key }} <span class="font-normal text-slate-500">{{ $rec->match_key }}</span></p>
                                                    <ul class="mt-1.5 space-y-1">
                                                        @foreach ($rec->payload['changes'] ?? [] as $change)
                                                            <li class="flex flex-wrap items-baseline gap-x-2 break-words">
                                                                <span class="w-24 shrink-0 text-slate-500">{{ $change['label'] }}</span>
                                                                <span class="text-slate-500 line-through decoration-slate-400">{{ $change['from'] }}</span>
                                                                <span class="text-slate-400" aria-hidden="true">&rarr;</span><span class="sr-only">becomes</span>
                                                                <span class="font-semibold text-slate-900">{{ $change['to'] }}</span>
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                    @if (filled($rec->payload['note'] ?? null))<p class="mt-1.5 text-xs text-amber-800">{{ $rec->payload['note'] }}</p>@endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                {{-- Records that go through with a heads-up (a bundle, a variant), one line per message --}}
                                @foreach ($headsUp as $message => $group)
                                    <p class="mt-3 rounded-xl bg-amber-50 px-4 py-2.5 text-sm text-amber-900 ring-1 ring-amber-100">
                                        <span class="font-semibold">{{ $group->count() }} {{ $group->count() === 1 ? 'record' : 'records' }}:</span> {{ $message }}
                                        <span class="block text-xs text-amber-700">{{ $group->take(3)->map(fn ($r) => $r->payload['name'] ?? $r->match_key ?? 'Record '.$r->source_ref)->implode(', ') }}@if ($group->count() > 3) and {{ $group->count() - 3 }} more @endif</span>
                                    </p>
                                @endforeach
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('wizard.dryrun', $session) }}" class="mt-6" data-busy-form>
                @csrf
                <button class="sw-btn {{ $dryDone ? 'sw-btn-outline' : 'sw-btn-primary' }}" data-busy-text="Checking your records…">
                    <x-sw-icon name="refresh" class="h-5 w-5" /> {{ $dryDone ? 'Run the dry run again' : 'Run a dry run' }}
                </button>
            </form>
        </section>

        {{-- 2. The move --}}
        <section class="sw-card mt-5 p-6 sm:p-8 {{ $dryDone ? '' : 'opacity-70' }}">
            <div class="flex items-start gap-4">
                <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl {{ $dryDone ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-400' }} font-extrabold">2</span>
                <div class="min-w-0 flex-1">
                    <h2 class="text-xl font-bold {{ $dryDone ? 'text-slate-900' : 'text-slate-400' }}">Run the transfer</h2>
                    @if ($dryDone)
                        <p class="mt-1 text-slate-600">The records marked "would be created" above will be created in {{ $session->targetPlatform->name }}.@if ($updating) The changes listed under "What would change" will be made to products already there.@endif</p>
                        <form method="POST" action="{{ route('wizard.run', $session) }}" class="mt-5" data-busy-form>
                            @csrf
                            <button class="sw-btn sw-btn-primary px-9 py-5 text-lg" data-busy-text="Starting…">Run the transfer <x-sw-icon name="arrow-right" class="h-5 w-5" /></button>
                        </form>
                    @else
                        <p class="mt-1 flex items-center gap-2 text-slate-500"><x-sw-icon name="lock" class="h-4 w-4" /> Do the dry run first. It unlocks this step.</p>
                    @endif
                </div>
            </div>
        </section>
    @endif
@endsection

@push('scripts')
<script>
    // Give the slow buttons a busy state so nobody clicks twice.
    document.querySelectorAll('[data-busy-form]').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button');
            button.disabled = true;
            button.innerHTML = '<svg class="sw-spin h-5 w-5" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg> ' + button.dataset.busyText;
        });
    });
</script>
@endpush
