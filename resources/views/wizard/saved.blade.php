@extends('layouts.wizard')

@section('title', 'Progress saved')

@section('content')
    <div class="sw-card sw-rise p-8 text-center sm:p-14">
        <span class="mx-auto inline-flex h-24 w-24 items-center justify-center rounded-full bg-gradient-to-br from-indigo-500 to-indigo-700 text-white shadow-xl shadow-indigo-500/30">
            <x-sw-icon name="envelope" class="h-11 w-11" />
        </span>
        <h1 class="sw-title mt-8">Your progress is saved</h1>
        <p class="sw-hint mx-auto">We emailed a link to <strong class="text-slate-900">{{ $email }}</strong>. Use it any time in the next 7 days to pick up where you left off.</p>
    </div>
@endsection

@section('footer', 'Can\'t find it? Check your spam folder.')
