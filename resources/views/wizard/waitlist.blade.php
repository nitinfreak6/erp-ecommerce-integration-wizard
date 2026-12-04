@extends('layouts.wizard')

@section('title', 'Coming soon')

@section('content')
    <div class="sw-rise mb-10 flex flex-wrap items-center gap-3">
        @foreach ($inactive as $platform)
            <span class="inline-flex items-center gap-3 rounded-full bg-white/80 py-2 pl-2 pr-5 shadow-sm ring-1 ring-slate-900/5 backdrop-blur">
                <x-platform-badge :slug="$platform->slug" :name="$platform->name" size="h-9 w-9 text-sm" class="!rounded-full" />
                <span class="font-semibold text-slate-800">{{ $platform->name }}</span>
                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Coming soon</span>
            </span>
        @endforeach
    </div>

    <x-flow :action="route('wizard.waitlist')" submit-label="Join the waitlist" busy-label="Adding you…"
            :back="route('wizard.start', ['new' => 1])">
        @foreach ($inactive as $platform)
            <input type="hidden" name="platforms[]" value="{{ $platform->id }}">
        @endforeach

        <x-slide eyebrow="Coming soon"
                 :title="$inactive->pluck('name')->join(', ', ' and ').' '.($inactive->count() > 1 ? 'are' : 'is').' coming soon'"
                 :hint="'We are not ready to sync '.($inactive->count() > 1 ? 'these' : 'this').' yet. Join the waitlist and we will tell you the moment it is live. First, what should we call you?'"
                 :error="$errors->first('name')">
            <input class="sw-input" type="text" name="name" value="{{ old('name', auth()->user()?->name) }}" placeholder="Your name"
                   autocomplete="name" maxlength="100" required data-autofocus data-message="Please tell us your name.">
        </x-slide>

        <x-slide eyebrow="Coming soon" title="Where should we send the news?" hint="One email when it's ready, nothing else."
                 :error="$errors->first('email') ?: $errors->first('platforms') ?: $errors->first('platforms.*')">
            <input class="sw-input" type="email" name="email" value="{{ old('email', auth()->user()?->email) }}" placeholder="you@yourcompany.com"
                   autocomplete="email" maxlength="190" required inputmode="email" data-message="Please enter a valid email address.">
        </x-slide>
    </x-flow>
@endsection

@section('footer', "We'll only email you about this. By joining you agree to our privacy notice and terms, linked below.")
