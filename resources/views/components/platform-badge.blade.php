@props(['slug', 'name' => null, 'size' => 'h-12 w-12 text-xl'])
@php
    // Brand-inspired colours, with the initial instead of a logo.
    $styles = [
        'odoo' => 'from-fuchsia-700 to-purple-900',
        'shopify' => 'from-lime-500 to-emerald-700',
        'woocommerce' => 'from-violet-500 to-purple-800',
        'brightpearl' => 'from-sky-400 to-blue-700',
        'cin7' => 'from-teal-400 to-cyan-700',
    ];
    $gradient = $styles[$slug] ?? 'from-slate-500 to-slate-700';
@endphp
<span {{ $attributes->merge(['class' => "inline-flex shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br font-extrabold text-white shadow-md shadow-slate-900/10 $gradient $size"]) }} aria-hidden="true">
    {{ strtoupper(substr($name ?? $slug, 0, 1)) }}
</span>
