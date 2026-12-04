@extends('layouts.wizard')

@section('title', 'An engineer will contact you')

@section('content')
    <div class="sw-card sw-rise p-8 text-center sm:p-14">
        <span class="mx-auto inline-flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow-xl shadow-emerald-500/30">
            <x-sw-icon name="chat" class="h-11 w-11" />
        </span>
        <h1 class="sw-title mt-8">An engineer will help you connect</h1>
        <p class="sw-hint mx-auto">
            We have flagged your {{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }} sync for our team.
            They will contact you at <strong class="text-slate-900">{{ $session->user->email }}</strong>.
        </p>
        <a href="{{ route('wizard.start', ['new' => 1]) }}" class="sw-btn sw-btn-outline mt-8">Start a different sync</a>
    </div>
@endsection
