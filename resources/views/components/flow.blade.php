{{--
    One question per screen. Put <x-slide> sections inside; the form shows them one at a time.
    Optional named slot "footer" renders under the buttons (for secondary actions).
--}}
@props([
    'action',
    'submitLabel' => 'Continue',
    'submitName' => null,
    'submitValue' => null,
    'busyLabel' => 'One moment…',
    'back' => null,
])

<form method="POST" action="{{ $action }}" class="sw-flow" data-flow data-submit-label="{{ $submitLabel }}" data-busy-label="{{ $busyLabel }}" novalidate>
    @csrf

    <div>{{ $slot }}</div>

    <div class="mt-10 flex flex-wrap items-center gap-3">
        <button type="button" data-back hidden class="sw-btn sw-btn-ghost">
            <x-sw-icon name="arrow-left" class="h-4 w-4" /> Back
        </button>
        @if ($back)
            <a href="{{ $back }}" data-back-link class="sw-btn sw-btn-ghost">
                <x-sw-icon name="arrow-left" class="h-4 w-4" /> Back
            </a>
        @endif

        {{-- Before JavaScript starts this is the real submit button; afterwards it is replaced by Next. --}}
        <button type="button" data-next class="sw-btn sw-btn-primary min-w-40">
            <svg data-spinner hidden class="sw-spin h-5 w-5" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
            <span data-label>Next</span>
            <x-sw-icon name="arrow-right" class="h-5 w-5" data-arrow />
        </button>

        <button type="submit" data-submit class="sw-btn sw-btn-primary min-w-40" @if ($submitName) name="{{ $submitName }}" value="{{ $submitValue }}" @endif>
            {{ $submitLabel }} <x-sw-icon name="arrow-right" class="h-5 w-5" />
        </button>

        <span data-hint hidden class="ml-1 hidden items-center gap-1.5 text-sm text-slate-400 sm:inline-flex">
            or press <kbd class="sw-kbd">Enter ↵</kbd>
        </span>
    </div>

    @isset($footer)
        <div class="mt-8">{{ $footer }}</div>
    @endisset
</form>
