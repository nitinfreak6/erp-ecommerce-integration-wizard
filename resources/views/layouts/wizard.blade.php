@php
    // The bar at the top fills as the visitor moves through the journey, and the numbered steps show where they are.
    // The step number in the address is the number shown here.
    $journey = [1 => 'Choose', 2 => 'About you', 3 => 'Source', 4 => 'Target', 5 => 'Records', 6 => 'Review', 7 => 'Results'];
    $shownStep = $journey[$current ?? 0] ?? null ? (int) $current : 0;
    $ranges = [1 => [4, 20], 2 => [22, 36], 3 => [38, 50], 4 => [52, 64], 5 => [66, 78], 6 => [80, 95], 7 => [100, 100]];
    [$progressFrom, $progressTo] = $ranges[$current ?? 0] ?? [0, 0];
    // In the middle of the steps, the header and footer links to the company site open a new tab.
    $leaving = $shownStep > 0 ? 'target="_blank" rel="noopener"' : '';
@endphp
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#021b2f">
    <title>@yield('title', 'Free Sync Wizard')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body class="relative min-h-screen bg-brand-pale font-sans text-slate-800 antialiased">
    <div class="sw-bg" aria-hidden="true"><span class="sw-blob sw-blob-1"></span><span class="sw-blob sw-blob-2"></span><span class="sw-blob sw-blob-3"></span></div>

    @if (($current ?? 0) > 0)
        <div class="sw-progress" data-progress data-from="{{ $progressFrom }}" data-to="{{ $progressTo }}" role="progressbar" aria-label="Your progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progressFrom }}">
            <div class="sw-progress-bar" style="width: {{ $progressFrom }}%"></div>
        </div>
    @endif

    @include('partials.site-header', ['leaving' => $leaving])

    @if ($shownStep > 0)
        <nav class="relative z-10 mx-auto w-full max-w-4xl px-5 pt-6 sm:px-8" aria-label="Your steps">
            <ol class="flex items-start">
                @foreach ($journey as $n => $name)
                    @php($state = $n < $shownStep ? 'done' : ($n === $shownStep ? 'now' : 'next'))
                    <li class="relative flex flex-1 flex-col items-center text-center" @if ($state === 'now') aria-current="step" @endif>
                        @unless ($loop->first)
                            <span class="absolute right-1/2 top-4 -z-0 h-0.5 w-full {{ $state === 'next' ? 'bg-slate-200' : 'bg-indigo-500' }}" aria-hidden="true"></span>
                        @endunless
                        <span class="relative z-10 grid h-8 w-8 place-items-center rounded-full font-display text-sm font-bold
                            {{ $state === 'done' ? 'bg-indigo-500 text-white' : ($state === 'now' ? 'bg-brand-navy text-white ring-4 ring-indigo-500/30' : 'bg-white text-slate-400 ring-2 ring-slate-200') }}">
                            @if ($state === 'done')<x-sw-icon name="check" class="h-4 w-4" />@else{{ $n }}@endif
                        </span>
                        <span class="mt-2 text-[0.7rem] font-bold uppercase tracking-[0.08em] sm:text-xs {{ $state === 'now' ? 'text-slate-900' : 'hidden text-slate-400 sm:block' }}">{{ $name }}</span>
                    </li>
                @endforeach
            </ol>
        </nav>
    @endif

    <main class="relative z-10 mx-auto flex min-h-[calc(100vh-13rem)] w-full @yield('width', 'max-w-3xl') flex-col justify-center px-5 pb-10 pt-8 sm:px-8">
        @if (session('status'))
            <div class="mb-8 flex items-start gap-3 rounded-2xl bg-emerald-50 px-5 py-4 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200" role="status">
                <x-sw-icon name="check" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" />
                <span>{{ session('status') }}</span>
            </div>
        @endif

        @yield('content')
    </main>

    {{-- The page's own closing line, above the company footer --}}
    <p class="relative z-0 mx-auto w-full max-w-6xl px-5 pb-8 text-center text-xs text-slate-500 sm:px-8">@yield('footer', 'Free to try · No card needed')</p>

    @include('partials.site-footer', ['leaving' => $leaving])

    @stack('scripts')
</body>
</html>
