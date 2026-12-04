@extends('layouts.wizard', ['current' => 5])

@section('title', 'Choose records')
@section('width', 'max-w-4xl')

@php
    $labels = \App\Http\Controllers\WizardController::ENTITIES;
    $icons = ['products' => 'cube', 'inventory' => 'layers', 'orders' => 'receipt', 'fulfilment' => 'truck'];
    $cap = $limits['cap'];
@endphp

@section('content')
    @if (session('connect_error'))
        <div class="sw-error mb-6" role="alert"><x-sw-icon name="warning" class="h-5 w-5 shrink-0" /> {{ session('connect_error') }}</div>
    @endif

    @if ($loadError)
        <div class="sw-card p-8 text-center sm:p-12" role="alert">
            <span class="mx-auto inline-flex h-16 w-16 items-center justify-center rounded-full bg-rose-100 text-rose-600"><x-sw-icon name="warning" class="h-8 w-8" /></span>
            <h1 class="sw-title mt-6 !text-3xl">We couldn't load your data</h1>
            <p class="sw-hint mx-auto">{{ $loadError }}</p>
            <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ route('wizard.step', [$session, 5]) }}" class="sw-btn sw-btn-primary"><x-sw-icon name="refresh" class="h-5 w-5" /> Try again</a>
                <a href="{{ route('wizard.step', [$session, 3]) }}?change=1" class="sw-btn sw-btn-ghost">Use different details</a>
            </div>
        </div>
    @else
        {{-- Over the free limit --}}
        @if (session('over_limit'))
            @php($over = session('over_limit'))
            <div class="mb-8 rounded-2xl bg-amber-50 p-6 ring-1 ring-amber-200" role="alert">
                <p class="text-lg font-bold text-amber-900">That's {{ number_format($over['total']) }} records, over the free limit of {{ number_format($over['cap']) }} for one run.</p>
                <p class="mt-1 text-amber-900/80">Lower the numbers to fit, or talk to us about moving more.</p>
                <form method="POST" action="{{ route('wizard.more', $session) }}" class="mt-4">
                    @csrf
                    <button class="sw-btn border-2 border-amber-600 bg-white px-5 py-3 text-sm text-amber-900 hover:bg-amber-100">Contact us for more</button>
                </form>
            </div>
        @endif

        <x-flow :action="route('wizard.select', $session)" submit-label="Review" busy-label="Checking…"
                :back="route('wizard.step', [$session, 4])">

            @foreach ($entities as $entity)
                {{-- "How many inventory" reads wrong; the rest of the wizard already says stock levels --}}
                @php($name = ['inventory' => 'stock levels'][$entity] ?? strtolower($labels[$entity]))
                @php($max = $available[$entity])
                <x-slide eyebrow="What to move" :title="'How many '.$name.' should we move?'"
                         :hint="number_format($max).' available in '.$session->sourcePlatform->name.($entity === 'products' ? ' (each size or colour counts as one)' : '').'. The free plan moves up to '.number_format($cap).' records in one run.'"
                         :error="$errors->first('counts.'.$entity) ?: ($loop->first ? $errors->first('counts') : null)">
                    <div class="flex flex-wrap items-center gap-x-6 gap-y-4">
                        <input class="sw-input !w-44 text-center !text-3xl" type="number" id="counts_{{ $entity }}" name="counts[{{ $entity }}]"
                               min="0" max="{{ $max }}" inputmode="numeric" required data-sync="#range_{{ $entity }}"
                               value="{{ old('counts.'.$entity, $defaults[$entity] ?? 0) }}" data-message="Enter a number from 0 to {{ number_format($max) }}.">
                        <div class="min-w-48 flex-1">
                            <input class="sw-range" type="range" id="range_{{ $entity }}" min="0" max="{{ $max }}" step="1" tabindex="-1" aria-label="How many {{ $name }}"
                                   value="{{ old('counts.'.$entity, $defaults[$entity] ?? 0) }}" data-sync="#counts_{{ $entity }}">
                            <div class="mt-2 flex justify-between text-xs font-medium text-slate-400"><span>0</span><span>{{ number_format($max) }}</span></div>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap gap-2">
                        @if ($max >= 5)<button type="button" class="sw-chip" data-fill="#counts_{{ $entity }}" data-value="5">Just 5, to try</button>@endif
                        <button type="button" class="sw-chip" data-fill="#counts_{{ $entity }}" data-value="{{ min($max, $cap) }}">As many as I can ({{ number_format(min($max, $cap)) }})</button>
                    </div>

                    {{-- Off unless the visitor ticks it: it is the one thing here that changes what is already there --}}
                    @if ($entity === 'products' && $updateTerms)
                        <label class="mt-6 flex cursor-pointer items-start gap-3 rounded-2xl bg-white p-4 ring-1 ring-slate-900/10 has-[:checked]:bg-indigo-50 has-[:checked]:ring-2 has-[:checked]:ring-indigo-500">
                            <input type="checkbox" name="update_existing" value="1" class="mt-1 h-5 w-5 shrink-0 accent-indigo-600"
                                   @checked(old('update_existing', $session->selection['update_existing'] ?? false)) aria-describedby="update-existing-help">
                            <span>
                                <span class="block font-bold text-slate-900">Also update products that already exist</span>
                                <span id="update-existing-help" class="mt-1 block text-sm leading-relaxed text-slate-600">
                                    Where {{ $session->sourcePlatform->name }} is different, we change {{ $updateTerms['changes'] }} in {{ $session->targetPlatform->name }}.
                                    This replaces edits made to those there{{ $updateTerms['public'] ? ', and shoppers see changes to published products at once' : '' }}.
                                    {{ $updateTerms['kept'] }} The dry run shows every change first.
                                </span>
                            </span>
                        </label>
                    @endif

                    @if (! empty($previews[$entity]))
                        <details class="mt-6 rounded-2xl bg-white/70 p-4 ring-1 ring-slate-900/5">
                            <summary class="cursor-pointer text-sm font-semibold text-indigo-700">Peek at the first {{ count($previews[$entity]) }}</summary>
                            <ul class="mt-3 divide-y divide-slate-100 text-sm text-slate-700">
                                @foreach ($previews[$entity] as $r)
                                    <li class="flex justify-between gap-4 py-2">
                                        @if ($entity === 'orders')
                                            <span>{{ $r['reference'] ?? '(no number)' }}@if (! empty($r['customer']['name'])) &middot; {{ $r['customer']['name'] }}@endif</span>
                                            <span class="text-slate-400">{{ count($r['lines'] ?? []) }} {{ \Illuminate\Support\Str::plural('line', count($r['lines'] ?? [])) }}@if (isset($r['total'])) &middot; {{ $r['currency'] }} {{ number_format($r['total'], 2) }}@endif</span>
                                        @elseif ($entity === 'fulfilment')
                                            <span>Order {{ $r['order_reference'] ?? '(none)' }}</span>
                                            <span class="text-slate-400">{{ $r['tracking'] ?? 'no tracking number' }}@if (! empty($r['carrier'])) &middot; {{ $r['carrier'] }}@endif</span>
                                        @else
                                            <span>{{ $r['name'] ?? '(no name)' }}</span>
                                            <span class="text-slate-400">{{ $r['sku'] ?? 'no SKU' }}@if ($entity === 'inventory' && isset($r['quantity'])) &middot; {{ rtrim(rtrim(number_format($r['quantity'], 2), '0'), '.') }} units @endif</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </x-slide>
            @endforeach

            {{-- Where it goes: one screen per choice --}}
            @foreach ($fields as $f)
                @php($opts = $options[$f['key']] ?? [])
                @php($chosen = (string) old('mapping.'.$f['key'], $mapping[$f['key']] ?? ''))
                <x-slide eyebrow="Where it goes" :title="$f['label'].'?'" :hint="$f['help'] ?? null" :error="$errors->first('mapping.'.$f['key'])">
                    @if ($opts === [])
                        <div class="rounded-2xl bg-amber-50 p-5 text-amber-900 ring-1 ring-amber-200">
                            {{ $session->targetPlatform->name }} has nothing to choose here yet{{ $f['required'] ? '. Create one there, then reload this page' : '' }}.
                        </div>
                    @else
                        <div class="grid gap-3 sm:grid-cols-2" @if ($f['required']) data-choice-group data-required data-message="Please choose one." @endif>
                            @unless ($f['required'])
                                <label class="sw-choice">
                                    <input type="radio" name="mapping[{{ $f['key'] }}]" value="" class="sr-only" @checked($chosen === '')>
                                    <span class="sw-choice-face"><span class="text-base font-semibold text-slate-900">None, keep it simple</span><span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span></span>
                                </label>
                            @endunless
                            @foreach ($opts as $id => $label)
                                <label class="sw-choice">
                                    <input type="radio" name="mapping[{{ $f['key'] }}]" value="{{ $id }}" class="sr-only" @checked($chosen === (string) $id)>
                                    <span class="sw-choice-face"><span class="text-base font-semibold text-slate-900">{{ $label }}</span><span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span></span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                </x-slide>
            @endforeach
        </x-flow>
    @endif
@endsection

@section('footer')
    The free plan moves up to {{ number_format($limits['per_run']) }} records per run and {{ number_format($limits['per_flow']) }} in total.
@endsection
