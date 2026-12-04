@extends('layouts.wizard', ['current' => 1])

@section('title', 'Choose what to sync')
@section('width', 'max-w-4xl')

@php
    $all = $erps->concat($ecoms);
    $entityMeta = [
        'products' => ['cube', 'Products', 'Names, prices and SKUs'],
        'inventory' => ['layers', 'Stock levels', 'How many you have'],
        'orders' => ['receipt', 'Orders', 'What your customers bought'],
        'fulfilment' => ['truck', 'Shipments', 'Tracking and delivery'],
    ];
    $typeLabel = ['erp' => 'ERP', 'ecom' => 'Online store'];
@endphp

@section('content')
    <x-flow :action="route('wizard.store')" submit-label="Continue" busy-label="One moment…" :back="route('wizard.landing')">

        {{-- Where does the data live? --}}
        <x-slide eyebrow="Let's get started" title="Where does your data live today?" hint="Pick the system you want to copy from."
                 :error="$errors->first('source_platform_id')" autoadvance>
            <div class="grid gap-3 sm:grid-cols-2" data-choice-group data-required data-message="Pick the system your data is in.">
                @foreach ($all as $platform)
                    <label class="sw-choice" data-platform data-type="{{ $platform->type }}">
                        <input type="radio" name="source_platform_id" value="{{ $platform->id }}" class="sr-only" @checked((int) old('source_platform_id') === $platform->id)>
                        <span class="sw-choice-face">
                            <x-platform-badge :slug="$platform->slug" :name="$platform->name" />
                            <span class="min-w-0">
                                <span class="block text-lg font-bold text-slate-900">{{ $platform->name }}</span>
                                <span class="block text-sm text-slate-500">{{ $typeLabel[$platform->type] ?? '' }}</span>
                            </span>
                            @unless ($platform->isActive())
                                <span class="ml-auto rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-800">Coming soon</span>
                            @else
                                <span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span>
                            @endunless
                        </span>
                    </label>
                @endforeach
            </div>
        </x-slide>

        {{-- Where should it go? --}}
        <x-slide eyebrow="Great choice" title="And where should it go?" hint="We'll show the systems that pair with your first choice."
                 :error="$errors->first('target_platform_id')" autoadvance>
            <div class="grid gap-3 sm:grid-cols-2" data-choice-group data-required data-message="Pick where the data should go.">
                @foreach ($all as $platform)
                    <label class="sw-choice" data-platform data-type="{{ $platform->type }}">
                        <input type="radio" name="target_platform_id" value="{{ $platform->id }}" class="sr-only" @checked((int) old('target_platform_id') === $platform->id)>
                        <span class="sw-choice-face">
                            <x-platform-badge :slug="$platform->slug" :name="$platform->name" />
                            <span class="min-w-0">
                                <span class="block text-lg font-bold text-slate-900">{{ $platform->name }}</span>
                                <span class="block text-sm text-slate-500">{{ $typeLabel[$platform->type] ?? '' }}</span>
                            </span>
                            @unless ($platform->isActive())
                                <span class="ml-auto rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-800">Coming soon</span>
                            @else
                                <span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span>
                            @endunless
                        </span>
                    </label>
                @endforeach
            </div>
        </x-slide>

        {{-- What to move? --}}
        <x-slide eyebrow="Almost there" title="What would you like to move?" hint="Pick one or more. We only offer what works for this pair."
                 :error="$errors->first('entities') ?: $errors->first('entities.*')">
            <div class="grid gap-3 sm:grid-cols-2" data-choice-group data-required data-message="Pick at least one type of data.">
                @foreach ($entities as $key => $label)
                    @php([$icon, $name, $note] = $entityMeta[$key] ?? ['cube', $label, ''])
                    <label class="sw-choice" data-entity="{{ $key }}">
                        <input type="checkbox" name="entities[]" value="{{ $key }}" class="sr-only" @checked(in_array($key, old('entities', [])))>
                        <span class="sw-choice-face">
                            <span class="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-700"><x-sw-icon :name="$icon" class="h-6 w-6" /></span>
                            <span class="min-w-0">
                                <span class="block text-lg font-bold text-slate-900">{{ $name }}</span>
                                <span class="block text-sm text-slate-500" data-note data-default="{{ $note }}">{{ $note }}</span>
                            </span>
                            <span class="sw-choice-check"><x-sw-icon name="check" class="h-3.5 w-3.5" /></span>
                        </span>
                    </label>
                @endforeach
            </div>
        </x-slide>
    </x-flow>
@endsection

@push('scripts')
<script>
    (() => {
        const capabilities = @json($capabilities);
        const form = document.querySelector('[data-flow]');
        const slides = [...form.querySelectorAll('[data-slide]')];
        const [, targetSlide, dataSlide] = slides;
        const checked = (name) => form.querySelector(`input[name="${name}"]:checked`);
        const typeOf = (input) => input?.closest('[data-platform]')?.dataset.type;

        // The target must be the other kind of system: an ERP pairs with a store and the other way round.
        targetSlide.addEventListener('flow:enter', () => {
            const sourceType = typeOf(checked('source_platform_id'));
            targetSlide.querySelectorAll('[data-platform]').forEach((card) => {
                const same = card.dataset.type === sourceType;
                card.hidden = same;
                if (same) card.querySelector('input').checked = false;
            });
        });

        // Only offer data that works for the chosen pair.
        dataSlide.addEventListener('flow:enter', () => {
            const s = checked('source_platform_id')?.value, t = checked('target_platform_id')?.value;
            const allowed = (capabilities[s] || {})[t] || [];
            dataSlide.querySelectorAll('[data-entity]').forEach((card) => {
                const input = card.querySelector('input');
                const ok = allowed.includes(card.dataset.entity);
                input.disabled = !ok;
                if (!ok) input.checked = false;
                const note = card.querySelector('[data-note]');
                note.textContent = ok ? note.dataset.default : 'Not available for this pair yet';
            });
        });
    })();
</script>
@endpush
