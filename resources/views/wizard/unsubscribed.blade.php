@extends('layouts.wizard')

@section('title', 'Unsubscribed')

@section('content')
    <div class="sw-card sw-rise p-8 text-center sm:p-14">
        <span class="mx-auto inline-flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow-xl shadow-emerald-500/30">
            <x-sw-icon name="check" class="h-12 w-12" />
        </span>
        <h1 class="sw-title mt-8">You're unsubscribed</h1>
        <p class="sw-hint mx-auto">We won't send you any more follow-up emails. Emails about a sync you start yourself, like sign-in links, still arrive.</p>
        <a href="{{ route('wizard.landing') }}" class="sw-btn sw-btn-outline mt-8">Back to the start</a>
    </div>
@endsection
