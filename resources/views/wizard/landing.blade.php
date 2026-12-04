@extends('layouts.wizard')

@section('title', 'Free Sync Wizard: try a free sync between your ERP and your store')
@section('width', 'max-w-5xl')

@section('content')
    {{-- Hero --}}
    <section class="py-6 text-center sm:py-12">
        <p class="sw-rise mx-auto mb-6 inline-flex items-center gap-2 rounded-full bg-white/80 px-4 py-2 text-sm font-semibold text-indigo-700 shadow-sm ring-1 ring-slate-900/5 backdrop-blur">
            <x-sw-icon name="sparkles" class="h-4 w-4 text-indigo-600" /> Free to try &middot; about 5 minutes
        </p>

        <h1 class="sw-rise sw-rise-2 mx-auto max-w-4xl text-balance text-5xl font-extrabold leading-[1.04] tracking-tight text-slate-900 sm:text-7xl">
            Move your data between your
            <span class="text-indigo-600">ERP and your store</span>
        </h1>

        <p class="sw-rise sw-rise-3 mx-auto mt-6 max-w-2xl text-balance text-lg leading-relaxed text-slate-600 sm:text-xl">
            Connect both systems, preview exactly what would move, then run a free transfer.
            Duplicates are skipped unless you choose to update products, and you get a record-by-record report.
        </p>

        <div class="sw-rise sw-rise-4 mt-10 flex flex-col items-center justify-center gap-4 sm:flex-row">
            <a href="{{ route('wizard.start') }}" class="sw-btn sw-btn-primary px-9 py-5 text-lg">
                Try a free sync <x-sw-icon name="arrow-right" class="h-5 w-5" />
            </a>
            <a href="#how" class="sw-btn sw-btn-ghost text-base">See how it works</a>
        </div>
    </section>

    {{-- The picture: data moving from one system to another --}}
    <section class="sw-rise sw-rise-4 mx-auto mt-4 w-full max-w-3xl" aria-hidden="true">
        <div class="sw-card flex items-center gap-4 p-5 sm:gap-6 sm:p-8">
            <div class="flex flex-col items-center gap-3">
                <x-platform-badge slug="odoo" name="Odoo" size="h-16 w-16 text-2xl sm:h-20 sm:w-20 sm:text-3xl" class="sw-pulse-ring" />
                <span class="text-sm font-semibold text-slate-700">Your ERP</span>
            </div>

            <div class="flex flex-1 flex-col items-center gap-3">
                <div class="sw-flow-line w-full"><span class="sw-flow-dot"></span><span class="sw-flow-dot"></span><span class="sw-flow-dot"></span></div>
                <div class="flex flex-wrap justify-center gap-2 text-xs font-semibold text-indigo-700">
                    <span class="rounded-full bg-indigo-50 px-3 py-1 ring-1 ring-indigo-100">Products</span>
                    <span class="rounded-full bg-indigo-50 px-3 py-1 ring-1 ring-indigo-100">Stock</span>
                    <span class="rounded-full bg-indigo-50 px-3 py-1 ring-1 ring-indigo-100">Orders</span>
                </div>
            </div>

            <div class="flex flex-col items-center gap-3">
                <x-platform-badge slug="shopify" name="Shopify" size="h-16 w-16 text-2xl sm:h-20 sm:w-20 sm:text-3xl" />
                <span class="text-sm font-semibold text-slate-700">Your store</span>
            </div>
        </div>
    </section>

    {{-- How it works --}}
    <section id="how" class="mt-20 scroll-mt-8">
        <h2 class="text-center text-3xl font-extrabold tracking-tight text-slate-900 sm:text-4xl">Three quick things, then you're done</h2>
        <div class="mt-10 grid gap-5 sm:grid-cols-3">
            @foreach ([
                ['cube', 'Pick what to move', 'Choose your ERP, your store and the data, like products, stock or orders.', 'from-indigo-400 to-indigo-600'],
                ['lock', 'Connect securely', 'Paste your details. We test the live connection and keep them encrypted.', 'from-indigo-600 to-indigo-800'],
                ['bolt', 'Watch it run', 'We check everything first with a dry run, then move it. Nothing existing is changed.', 'from-indigo-800 to-slate-900'],
            ] as [$icon, $title, $text, $gradient])
                <div class="sw-card p-7 transition hover:-translate-y-1 hover:shadow-2xl hover:shadow-indigo-900/10">
                    <span class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-gradient-to-br text-white shadow-lg shadow-indigo-900/10 {{ $gradient }}">
                        <x-sw-icon :name="$icon" class="h-6 w-6" />
                    </span>
                    <h3 class="mt-5 text-lg font-bold text-slate-900">{{ $title }}</h3>
                    <p class="mt-2 leading-relaxed text-slate-600">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>

    {{-- Reassurance --}}
    <section class="mt-16 grid gap-4 sm:grid-cols-3">
        @foreach ([['shield', 'Safe by default', 'We only add new records, unless you ask us to update products. Nothing is deleted.'], ['refresh', 'Dry run first', 'See what would happen before a single record moves.'], ['lock', 'Private by design', 'Your connection details are encrypted and removed when you finish.']] as [$icon, $title, $text])
            <div class="flex items-start gap-4 rounded-2xl bg-white/60 p-5 ring-1 ring-slate-900/5 backdrop-blur">
                <x-sw-icon :name="$icon" class="mt-0.5 h-6 w-6 shrink-0 text-indigo-600" />
                <div>
                    <p class="font-semibold text-slate-900">{{ $title }}</p>
                    <p class="mt-1 text-sm leading-relaxed text-slate-600">{{ $text }}</p>
                </div>
            </div>
        @endforeach
    </section>

    {{-- Works with --}}
    <section class="mt-16 text-center">
        <p class="text-sm font-semibold uppercase tracking-[0.16em] text-slate-400">Works with</p>
        <div class="mt-5 flex flex-wrap items-center justify-center gap-3">
            @foreach ($platforms as $platform)
                <span class="inline-flex items-center gap-3 rounded-full bg-white/80 py-2 pl-2 pr-5 shadow-sm ring-1 ring-slate-900/5 backdrop-blur">
                    <x-platform-badge :slug="$platform->slug" :name="$platform->name" size="h-9 w-9 text-sm" class="!rounded-full" />
                    <span class="font-semibold text-slate-800">{{ $platform->name }}</span>
                    @unless ($platform->isActive())
                        <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Coming soon</span>
                    @endunless
                </span>
            @endforeach
        </div>

        <a href="{{ route('wizard.start') }}" class="sw-btn sw-btn-primary mt-12 px-9 py-5 text-lg">
            Start your free sync <x-sw-icon name="arrow-right" class="h-5 w-5" />
        </a>
    </section>
@endsection
