@extends('layouts.wizard', ['current' => 1])

@section('title', 'Your sync')

@section('content')
    <div class="sw-card sw-rise p-8 sm:p-12">
        <p class="sw-eyebrow">Welcome back</p>
        <h1 class="sw-title">Your sync</h1>

        <div class="mt-8 flex flex-wrap items-center gap-4">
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

        <p class="mt-6 text-slate-600">Moving {{ collect($session->entities)->map(fn ($e) => strtolower($entities[$e] ?? $e))->join(', ', ' and ') }}.</p>

        <div class="mt-8 flex flex-wrap items-center gap-3">
            <a href="{{ route('wizard.step', [$session, $session->current_step]) }}" class="sw-btn sw-btn-primary">Continue <x-sw-icon name="arrow-right" class="h-5 w-5" /></a>
            <a href="{{ route('wizard.start', ['new' => 1]) }}" class="sw-btn sw-btn-ghost">Start over with different choices</a>
        </div>
    </div>
@endsection
