@extends('layouts.wizard')

@section('title', 'Sign in')

@section('content')
    <x-flow :action="route('login.link')" submit-label="Email me a link" busy-label="Sending…" :back="route('wizard.landing')">
        <x-slide eyebrow="Welcome back" title="Pick up where you left off" hint="Enter your email and we'll send you a sign-in link. There is no password."
                 :error="$errors->first('email')">
            <input class="sw-input" type="email" name="email" value="{{ old('email') }}" placeholder="you@yourcompany.com"
                   autocomplete="email" maxlength="190" required inputmode="email" data-autofocus data-message="Please enter a valid email address.">
        </x-slide>
    </x-flow>
@endsection
