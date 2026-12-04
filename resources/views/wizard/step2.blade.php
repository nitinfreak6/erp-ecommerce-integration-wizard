@extends('layouts.wizard', ['current' => 2])

@section('title', 'About you and your business')
@section('width', 'max-w-4xl')

@php
    $channelIcons = ['shopify' => 'bag', 'woocommerce' => 'bag', 'amazon' => 'cube', 'ebay' => 'cube', 'b2b' => 'building', 'retail' => 'store', 'other' => 'globe'];
    $timelineMeta = [
        'now' => ['bolt', 'Right away', "We're ready to go"],
        'quarter' => ['calendar', 'This quarter', 'In the next few months'],
        'later' => ['clock', 'Later this year', 'Planning ahead'],
        'exploring' => ['sparkles', 'Just exploring', 'Seeing what is possible'],
    ];
    $sizes = [['Under 100', 50], ['100 – 500', 300], ['500 – 5,000', 2000], ['5,000+', 10000]];
    $label = 'mb-2 block font-display text-xs font-bold uppercase tracking-[0.12em] text-slate-600';
    $field = 'sw-input py-3 text-base';
@endphp

@section('content')
    <p class="sw-eyebrow self-start">Your free account</p>
    <h1 class="sw-title">Tell us a little about you and your business</h1>
    <p class="sw-hint">This sets up your free account and helps us size your sync. Rough answers are perfect.</p>

    <form method="POST" action="{{ route('wizard.contact', $session) }}" class="mt-9 space-y-8" data-plain-form novalidate>
        @csrf

        @if ($errors->any())
            <p class="sw-error" role="alert">Please check the highlighted answers below.</p>
        @endif

        {{-- About you --}}
        <section class="sw-card p-6 sm:p-8">
            <h2 class="font-display text-lg font-black tracking-[0.02em] text-slate-900">About you</h2>
            <div class="mt-5 grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="name" class="{{ $label }}">Your name</label>
                    <input id="name" class="{{ $field }}" type="text" name="name" value="{{ old('name', $user?->name) }}" placeholder="Your full name"
                           autocomplete="name" maxlength="100" required data-message="Please tell us your name." @error('name') aria-invalid="true" @enderror>
                    @error('name')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                </div>

                @unless ($user)
                    <div>
                        <label for="email" class="{{ $label }}">Work email</label>
                        <input id="email" class="{{ $field }}" type="email" name="email" value="{{ old('email') }}" placeholder="you@yourcompany.com"
                               autocomplete="email" maxlength="190" required inputmode="email" data-message="Please enter a valid email address." @error('email') aria-invalid="true" @enderror>
                        @error('email')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                        <p class="mt-2 text-xs text-slate-500">We'll email a quick link to confirm it's you. No password needed.</p>
                    </div>
                @endunless

                <div>
                    <label for="company" class="{{ $label }}">Company</label>
                    <input id="company" class="{{ $field }}" type="text" name="company" value="{{ old('company', $user?->company) }}" placeholder="Company name"
                           autocomplete="organization" maxlength="150" required data-message="Please tell us your company." @error('company') aria-invalid="true" @enderror>
                    @error('company')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="job_title" class="{{ $label }}">Your role</label>
                    <input id="job_title" class="{{ $field }}" type="text" name="job_title" value="{{ old('job_title', $user?->job_title) }}" placeholder="e.g. Operations manager"
                           autocomplete="organization-title" maxlength="100" required data-message="Please tell us your role." @error('job_title') aria-invalid="true" @enderror>
                    @error('job_title')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        {{-- About your business --}}
        <section class="sw-card p-6 sm:p-8">
            <h2 class="font-display text-lg font-black tracking-[0.02em] text-slate-900">About your business</h2>

            <div class="mt-5 grid gap-6 sm:grid-cols-2">
                <div>
                    <label for="sku_count" class="{{ $label }}">Roughly how many products do you sell?</label>
                    <input class="{{ $field }}" type="number" id="sku_count" name="sku_count" min="0" max="100000000" inputmode="numeric"
                           value="{{ old('sku_count', $lead?->sku_count) }}" placeholder="e.g. 250" required data-message="Enter a number, even a rough one." @error('sku_count') aria-invalid="true" @enderror>
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($sizes as [$text, $value])
                            <button type="button" class="sw-chip px-2.5" data-fill="#sku_count" data-value="{{ $value }}">{{ $text }}</button>
                        @endforeach
                    </div>
                    @error('sku_count')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="monthly_orders" class="{{ $label }}">How many orders do you get each month?</label>
                    <input class="{{ $field }}" type="number" id="monthly_orders" name="monthly_orders" min="0" max="100000000" inputmode="numeric"
                           value="{{ old('monthly_orders', $lead?->monthly_orders) }}" placeholder="e.g. 400" required data-message="Enter a number, even a rough one." @error('monthly_orders') aria-invalid="true" @enderror>
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($sizes as [$text, $value])
                            <button type="button" class="sw-chip px-2.5" data-fill="#monthly_orders" data-value="{{ $value }}">{{ $text }}</button>
                        @endforeach
                    </div>
                    @error('monthly_orders')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
                </div>
            </div>

            <div class="mt-8">
                <p class="{{ $label }}">Where do you sell? <span class="font-sans font-medium normal-case tracking-normal text-slate-500">Pick all that apply.</span></p>
                <div class="grid gap-3 sm:grid-cols-2" data-choice-group data-required data-message="Choose at least one sales channel.">
                    @foreach ($channels as $key => $name)
                        <label class="sw-choice">
                            <input type="checkbox" name="channels[]" value="{{ $key }}" class="sr-only" @checked(in_array($key, old('channels', $lead?->channels ?? [])))>
                            <span class="sw-choice-face">
                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-100 text-indigo-700"><x-sw-icon :name="$channelIcons[$key] ?? 'cube'" class="h-5 w-5" /></span>
                                <span class="text-base font-semibold text-slate-900">{{ $name }}</span>
                                <span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span>
                            </span>
                        </label>
                    @endforeach
                </div>
                @if ($errors->first('channels') ?: $errors->first('channels.*'))
                    <p class="mt-2 text-sm font-medium text-rose-700">{{ $errors->first('channels') ?: $errors->first('channels.*') }}</p>
                @endif
            </div>

            <div class="mt-8">
                <p class="{{ $label }}">When would you like this running?</p>
                <div class="grid gap-3 sm:grid-cols-2" data-choice-group data-required data-message="Tell us roughly when you'd like this running.">
                    @foreach ($timelines as $key => $name)
                        @php([$icon, $title, $note] = $timelineMeta[$key] ?? ['clock', $name, ''])
                        <label class="sw-choice">
                            <input type="radio" name="timeline" value="{{ $key }}" class="sr-only" @checked(old('timeline', $lead?->timeline) === $key)>
                            <span class="sw-choice-face">
                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-100 text-indigo-700"><x-sw-icon :name="$icon" class="h-5 w-5" /></span>
                                <span class="min-w-0">
                                    <span class="block text-base font-semibold text-slate-900">{{ $title }}</span>
                                    <span class="block text-sm text-slate-500">{{ $note }}</span>
                                </span>
                                <span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span>
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('timeline')<p class="mt-2 text-sm font-medium text-rose-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <p class="sw-error" data-error role="alert" hidden></p>

        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ route('wizard.step', [$session, 1]) }}" class="sw-btn sw-btn-ghost"><x-sw-icon name="arrow-left" class="h-4 w-4" /> Back</a>
            <button type="submit" name="action" value="continue" class="sw-btn sw-btn-primary min-w-40">Continue <x-sw-icon name="arrow-right" class="h-5 w-5" /></button>
            <button type="submit" name="action" value="save_later" formnovalidate class="text-sm font-semibold text-indigo-700 underline-offset-4 hover:underline">Save and finish later</button>
        </div>
        <p class="-mt-4 text-sm text-slate-400">"Save and finish later" emails you a link to pick up where you left off.</p>
        <p class="-mt-4 max-w-2xl text-sm text-slate-500">
            By continuing you agree to the <a href="{{ route('legal.terms') }}" target="_blank" rel="noopener" class="font-semibold text-indigo-700 underline">terms</a>
            and the <a href="{{ route('legal.privacy') }}" target="_blank" rel="noopener" class="font-semibold text-indigo-700 underline">privacy notice</a>.
            We'll email you about your sync, and may send a short follow-up afterwards. Every email can be unsubscribed from.
        </p>
    </form>
@endsection
