@extends('layouts.wizard', ['current' => $step])

@section('title', 'Connect '.$platform->name)

@php
    $isSource = $role === 'source';
    $eyebrow = 'Connect '.$platform->name;
    $failure = session('connect_error') ? "We couldn't connect to {$platform->name}. ".session('connect_error') : null;
@endphp

@section('content')
    @if ($connected)
        {{-- Already connected: nothing to ask --}}
        <div class="sw-card p-8 text-center sm:p-12">
            <span class="mx-auto inline-flex h-20 w-20 items-center justify-center rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow-lg shadow-emerald-500/30">
                <x-sw-icon name="check" class="h-10 w-10" />
            </span>
            <h1 class="sw-title mt-6 !text-3xl sm:!text-4xl">{{ $platform->name }} is connected</h1>
            <p class="sw-hint mx-auto">We can reach it, and we saved your details securely.</p>
            <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ route('wizard.step', [$session, $step === 3 ? 4 : min($session->current_step, 5)]) }}" class="sw-btn sw-btn-primary">
                    Continue <x-sw-icon name="arrow-right" class="h-5 w-5" />
                </a>
                <a href="{{ route('wizard.step', [$session, $step]) }}?change=1" class="sw-btn sw-btn-ghost">Use different details</a>
            </div>
        </div>
    @elseif ($fields === [])
        <div class="sw-card p-8 text-center sm:p-12">
            <span class="mx-auto inline-flex h-16 w-16 items-center justify-center rounded-full bg-amber-100 text-amber-700"><x-sw-icon name="warning" class="h-8 w-8" /></span>
            <h1 class="sw-title mt-6 !text-3xl">We can't connect {{ $platform->name }} right now</h1>
            <p class="sw-hint mx-auto">An engineer can finish this with you. Use the button below and we'll be in touch.</p>
        </div>
    @else
        <p class="sw-eyebrow self-start">{{ $eyebrow }}</p>
        <h1 class="sw-title">Enter your {{ $platform->name }} details</h1>
        <p class="sw-hint">{{ count($fields) > 1 ? 'Everything we need is on this screen.' : 'We only need one thing.' }} We test the connection before moving on.</p>

        <form method="POST" action="{{ route('wizard.connect', [$session, $step]) }}" class="mt-9 space-y-6"
              data-plain-form data-focus-first data-busy-label="Testing the connection…" novalidate>
            @csrf

            @if ($failure)
                <p class="sw-error !mt-0" role="alert">{{ $failure }}</p>
            @endif

            <section class="sw-card p-6 sm:p-8">
                <ol class="space-y-7">
                    @foreach ($fields as $i => $field)
                        @php($key = $field['key'])
                        <li class="flex gap-4">
                            <span class="mt-0.5 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-100 font-display text-sm font-black text-indigo-700" aria-hidden="true">{{ $i + 1 }}</span>
                            <div class="min-w-0 flex-1">
                                <label for="{{ $key }}" class="block font-display text-base font-black tracking-[0.02em] text-slate-900">{{ $field['label'] }}</label>
                                @if (filled($field['help'] ?? null))
                                    <p id="{{ $key }}-help" class="mt-1 text-sm leading-relaxed text-slate-600">{{ $field['help'] }}</p>
                                @endif
                                {{-- Every field on show is needed: fields that are an alternative are not shown together. --}}
                                <input class="sw-input mt-3 py-3 text-base" id="{{ $key }}" name="{{ $key }}"
                                       type="{{ $field['type'] === 'password' ? 'password' : ($field['type'] === 'url' ? 'url' : 'text') }}"
                                       value="{{ $field['type'] === 'password' ? '' : old($key) }}"
                                       placeholder="{{ $field['placeholder'] ?? '' }}" maxlength="500" autocomplete="off" spellcheck="false" autocapitalize="off" data-lpignore="true" data-1p-ignore
                                       required @if (filled($field['help'] ?? null)) aria-describedby="{{ $key }}-help" @endif @error($key) aria-invalid="true" @enderror
                                       data-message="{{ $field['type'] === 'url' ? 'Enter the full web address, starting with https://'.(filled($field['placeholder'] ?? null) ? ', for example '.$field['placeholder'] : '').'.' : 'Please fill this in to continue.' }}">
                                <p class="mt-2 text-sm font-medium text-rose-700" data-error-for="{{ $key }}" role="alert" @unless ($errors->has($key)) hidden @endunless>{{ $errors->first($key) }}</p>
                            </div>
                        </li>
                    @endforeach
                </ol>

                <p class="mt-8 flex items-start gap-2 border-t border-slate-100 pt-5 text-sm text-slate-500">
                    <x-sw-icon name="lock" class="mt-0.5 h-4 w-4 shrink-0 text-indigo-500" />
                    <span>{{ $isSource ? "We only read from {$platform->name}." : "We create new records in {$platform->name}. Existing products change only if you ask us to update them, and nothing is deleted." }}
                    Your details are encrypted, and removed when you finish.</span>
                </p>
            </section>

            <div class="flex flex-wrap items-center gap-3">
                @if ($step === 4)
                    <a href="{{ route('wizard.step', [$session, 3]) }}?change=1" class="sw-btn sw-btn-ghost"><x-sw-icon name="arrow-left" class="h-4 w-4" /> Back</a>
                @endif
                <button type="submit" class="sw-btn sw-btn-primary min-w-40">
                    <svg data-spinner hidden class="sw-spin h-5 w-5" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                    <span data-label>Connect and test</span>
                    <x-sw-icon name="arrow-right" class="h-5 w-5" data-arrow />
                </button>
            </div>

            @if ($otherWay)
                <p>
                    @if ($otherWay === 'token')
                        <a href="{{ route('wizard.step', [$session, $step]) }}?alt=1" class="text-sm font-semibold text-indigo-700 underline-offset-4 hover:underline">I have an older access token instead</a>
                    @else
                        <a href="{{ route('wizard.step', [$session, $step]) }}" class="text-sm font-semibold text-indigo-700 underline-offset-4 hover:underline">Use the Client ID and secret instead</a>
                    @endif
                </p>
            @endif
        </form>
    @endif

    {{-- Stuck? Hand it to a person. --}}
    @unless ($connected)
        <form method="POST" action="{{ route('wizard.help', $session) }}"
              class="mt-12 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-2xl p-5 ring-1 {{ $failure ? 'bg-indigo-50 ring-indigo-200' : 'bg-white/60 ring-slate-900/5 backdrop-blur' }}">
            @csrf
            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-100 text-indigo-700"><x-sw-icon name="chat" class="h-5 w-5" /></span>
            <div class="min-w-0 flex-1">
                <p class="font-semibold text-slate-900">{{ $failure ? 'Still stuck?' : 'Not sure where to find these?' }}</p>
                <p class="text-sm text-slate-600">An engineer can connect {{ $platform->name }} with you, using the contact details you gave us.</p>
            </div>
            <button class="sw-btn sw-btn-outline px-5 py-3 text-sm">Let an engineer help me</button>
        </form>
    @endunless
@endsection
