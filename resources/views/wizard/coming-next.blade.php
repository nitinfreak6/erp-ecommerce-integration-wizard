@extends('layouts.wizard', ['current' => $step])

@section('title', $labels[$step])

@section('content')
    <div class="sw-card p-8 text-center sm:p-12">
        <h1 class="sw-title !text-3xl">{{ $labels[$step] }}</h1>
        <p class="sw-hint mx-auto">
            {{ $session->sourcePlatform->name }} and {{ $session->targetPlatform->name }} are both connected.
            This part isn't available yet.
        </p>
    </div>
@endsection
