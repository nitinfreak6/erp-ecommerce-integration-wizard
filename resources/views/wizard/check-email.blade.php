@extends('layouts.wizard')

@section('title', 'Check your email')

@section('content')
    <div class="sw-card sw-rise p-8 text-center sm:p-14">
        <span class="sw-pulse-ring mx-auto inline-flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-indigo-700 text-white shadow-xl shadow-indigo-500/30">
            <x-sw-icon name="envelope" class="h-11 w-11" />
        </span>
        <h1 class="sw-title mt-8">Check your email</h1>
        @if ($generic)
            <p class="sw-hint mx-auto">If there is an account for <strong class="text-slate-900">{{ $email }}</strong>, we have sent a sign-in link to it.</p>
        @else
            <p class="sw-hint mx-auto">That email already has an account. We sent a link to <strong class="text-slate-900">{{ $email }}</strong> so you can continue securely.</p>
        @endif
        <p class="mt-4 text-sm text-slate-500">The link works for 60 minutes.</p>
    </div>
@endsection

@section('footer', 'Can\'t find it? Check your spam folder.')
