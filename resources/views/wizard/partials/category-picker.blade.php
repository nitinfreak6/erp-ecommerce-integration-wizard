{{--
    One category dropdown. $row is its number in the form, $match the saved choice (or null), $empty what the
    closed box says with no choice, $none the first line of the list, which clears a choice.
--}}
@php($full = (string) ($match['name'] ?? ''))
<div class="min-w-0" data-category-picker data-empty="{{ $empty }}" data-none="{{ $none }}">
    <input type="hidden" name="categories[{{ $row }}]" value="{{ old("categories.$row", $match['id'] ?? '') }}" data-category-id>
    <div class="relative">
        <button type="button" id="category-box-{{ $row }}" data-category-box aria-haspopup="listbox" aria-expanded="false"
                aria-labelledby="category-label-{{ $row }} category-text-{{ $row }}" title="{{ $full }}" @error("categories.$row") aria-invalid="true" @enderror
                class="flex h-12 w-full items-center justify-between gap-3 rounded-lg border-2 border-slate-200 bg-white px-4 text-left text-base text-slate-900 outline-none transition hover:border-indigo-300 focus-visible:border-indigo-500 focus-visible:ring-4 focus-visible:ring-indigo-500/20 aria-expanded:border-indigo-500">
            <span id="category-text-{{ $row }}" data-category-text class="truncate {{ $full === '' ? 'text-slate-400' : '' }}">{{ $full === '' ? $empty : \Illuminate\Support\Str::afterLast($full, ' > ') }}</span>
            <svg class="h-4 w-4 shrink-0 text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </button>

        <div data-category-panel hidden class="absolute left-0 right-0 z-20 mt-1 rounded-lg bg-white shadow-xl ring-1 ring-slate-900/10">
            <div class="p-2">
                <input type="text" class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20"
                       placeholder="Search categories" maxlength="80" autocomplete="off" spellcheck="false" data-lpignore="true" data-1p-ignore
                       role="combobox" aria-label="Search {{ $session->targetPlatform->name }} categories" aria-expanded="true" aria-autocomplete="list" aria-controls="category-list-{{ $row }}" data-category-search>
            </div>
            <p class="px-3 pb-1 text-xs text-slate-500" data-category-status role="status" aria-live="polite"></p>
            <ul id="category-list-{{ $row }}" role="listbox" aria-label="{{ $session->targetPlatform->name }} categories" class="max-h-64 overflow-y-auto pb-1" data-category-list></ul>
        </div>
    </div>
    <p class="mt-1 text-sm font-medium text-rose-700" role="alert" @unless ($errors->has("categories.$row")) hidden @endunless>{{ $errors->first("categories.$row") }}</p>
</div>
