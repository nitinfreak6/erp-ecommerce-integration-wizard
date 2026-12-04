@extends('layouts.wizard')

@section('title', 'You are on the list')

@section('content')
    <div class="sw-card sw-rise p-8 text-center sm:p-14">
        <span class="mx-auto inline-flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow-xl shadow-emerald-500/30">
            <x-sw-icon name="check" class="h-12 w-12" />
        </span>
        <h1 class="sw-title mt-8">You are on the waitlist</h1>
        <p class="sw-hint mx-auto">We will email you when {{ collect($names)->join(', ', ' and ') }} {{ count($names) > 1 ? 'are' : 'is' }} ready.</p>
        <a href="{{ route('wizard.start', ['new' => 1]) }}" class="sw-btn sw-btn-outline mt-8">Try a different combination</a>
    </div>
@endsection
