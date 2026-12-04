@props(['title', 'eyebrow' => null, 'hint' => null, 'error' => null, 'autoadvance' => false])

<section data-slide class="sw-slide" @if ($autoadvance) data-autoadvance @endif @if ($error) data-has-error @endif>
    @if ($eyebrow)
        <p class="sw-eyebrow">{{ $eyebrow }}</p>
    @endif

    <h1 class="sw-title">{{ $title }}</h1>

    @if ($hint)
        <p class="sw-hint">{{ $hint }}</p>
    @endif

    <div class="mt-9">{{ $slot }}</div>

    <p class="sw-error" data-error role="alert" @unless ($error) hidden @endunless>{{ $error }}</p>
</section>
