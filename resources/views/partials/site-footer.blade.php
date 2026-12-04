{{--
    The footer of imminentsoftwares.com. The wizard's privacy notice and terms sit next to the copyright line.
    $leaving is added to links that go to the company site.
--}}
@php
    $site = 'https://imminentsoftwares.com';
    $quick = [['Home', '/'], ['About Us', '/about-us/'], ['Career', '/career/'], ['Blog', '/blog/']];
    $offered = [['Enterprise Solutions', '/enterprise-solutions-and-business-process-automation/'], ['Digital Marketing', '/data-driven-digital-marketing/'],
        ['Website Development', '/performance-optimized-website-development/'], ['ERP Integrations', '/erp-integration-multi-channel-retail-ecommerce/']];
@endphp

<footer class="site-footer relative z-0" data-site-footer>
    <div class="site-stars" aria-hidden="true"></div>

    <div class="site-wrap site-footer-grid relative grid gap-y-10 py-16 text-center sm:text-left lg:py-20">
        <div class="site-footer-about px-[15px]">
            <a href="{{ $site }}" {!! $leaving !!} class="inline-block">
                <img src="{{ asset('images/imminent-softwares-logo.png') }}" width="208" height="42" alt="Imminent Softwares" loading="lazy">
            </a>
            <p class="site-footer-text mt-6 sm:mt-10">Plot No. F 26, Phase 8, Industrial Area,<br>Sector 73, Sahibzada Ajit Singh Nagar,<br>Punjab 160071</p>
            <a href="https://share.google/kFE6OL7xXBubgvnmH" target="_blank" rel="noopener noreferrer" class="mt-6 inline-flex items-center gap-1.5 text-sm text-[#e5e7eb] hover:underline"
               aria-label="Imminent Softwares rating on Google: 4.1 out of 5 from 27 Google reviews">
                <span aria-hidden="true" class="tracking-[1px] text-[#fbbc04]">★★★★☆</span>
                <span>4.1 · 27 Google reviews</span>
            </a>
        </div>

        {{-- As on the company site, phones leave the two link lists out. --}}
        <div class="hidden px-[15px] sm:block">
            <h2 class="site-footer-heading">Quick Link</h2>
            <ul>
                @foreach ($quick as [$label, $path])
                    <li><a href="{{ $site.$path }}" {!! $leaving !!} class="site-footer-link">{{ $label }}</a></li>
                @endforeach
            </ul>
        </div>

        <div class="hidden px-[15px] sm:block">
            <h2 class="site-footer-heading">Services</h2>
            <ul>
                @foreach ($offered as [$label, $path])
                    <li><a href="{{ $site.$path }}" {!! $leaving !!} class="site-footer-link">{{ $label }}</a></li>
                @endforeach
            </ul>
        </div>

        <div class="px-[15px]">
            <h2 class="site-footer-heading">Contact Us</h2>
            <p class="site-footer-text">MON-FRI: 9:00AM-6:00PM</p>
        </div>
    </div>

    <div class="relative border-t-2 border-[#1c3244] py-[15px]">
        <div class="site-wrap flex flex-col items-center gap-3 px-[15px] text-center md:flex-row md:justify-between md:text-left">
            <p class="site-footer-text">
                Copyright {{ date('Y') }} imminent softwares All Rights Reserved
                <span class="mx-2 hidden lg:inline" aria-hidden="true">|</span>
                <span class="block lg:inline"><a href="{{ route('legal.privacy') }}" class="hover:text-white hover:underline">Privacy</a> · <a href="{{ route('legal.terms') }}" class="hover:text-white hover:underline">Terms</a></span>
            </p>
            <div class="flex items-center">
                @include('partials.social-links', ['only' => ['facebook', 'twitter', 'linkedin']])
            </div>
        </div>
    </div>
</footer>

{{-- Appears once the footer is on screen, so it never covers a form. --}}
<button type="button" class="site-to-top" aria-label="Back to the top" data-to-top hidden>
    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 15 7-7 7 7"/></svg>
</button>
