{{--
    The header of imminentsoftwares.com: the phone and social bar, then the logo, menu and Contact Us button.
    $leaving is added to links that go to the company site (a new tab while a visitor is in the middle of the steps,
    so nothing they typed is lost).
--}}
@php
    $site = 'https://imminentsoftwares.com';
    $services = [
        ['Enterprise Solutions', '/enterprise-solutions-and-business-process-automation/', '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 12h18"/>',
            ['CRM Systems & Sales Automation', 'Business Process Automation', 'Cloud Infrastructure & DevOps', 'Security, Compliance & Data Governance', 'AI & Machine Learning Solutions', 'SAAS Applications']],
        ['Digital Marketing', '/data-driven-digital-marketing/', '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.8 3 2.8 15 0 18M12 3c-2.8 3-2.8 15 0 18"/>',
            ['Marketing Automation', 'Performance Marketing & Paid Media', 'Conversion Optimization', 'Growth & Acquisition Strategy', 'Content & Engagement Systems', 'Lead Generation & Sales Funnel']],
        ['Website Development', '/performance-optimized-website-development/', '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18m-12 4-2 2 2 2m6-4 2 2-2 2"/>',
            ['Custom Web Solutions', 'Website Performance & Optimization', 'System Integration & API Development', 'Website Maintenance & Support', 'Complete Ecommerce Solution', 'Landing Page & Funnel Development']],
        ['ERP Integrations', '/erp-integration-multi-channel-retail-ecommerce/', '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>',
            ['ERP & Ecommerce Integration', 'Inventory Intelligence & Sync', 'Order Flow Automation', 'Financial Data Integration', 'Custom Integration Logic', 'System Monitoring & Reliability']],
    ];
    $before = [['Home', '/'], ['About Us', '/about-us/']];
    $after = [['Career', '/career/'], ['Blog', '/blog/']];
@endphp

<div class="site-top relative z-10 hidden md:block">
    <div class="site-wrap flex h-[50px] items-center gap-5 px-[15px]">
        <a href="tel:+919216222010" class="inline-flex shrink-0 items-center gap-2 text-base font-light text-white hover:text-indigo-400">
            <svg viewBox="0 0 24 24" class="h-4 w-4" fill="currentColor" aria-hidden="true"><path d="M6.6 10.8a15 15 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25c1.1.37 2.3.57 3.6.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1.02z"/></svg>
            <span>+919216222010</span>
        </a>
        <span class="h-4 w-px bg-white/20" aria-hidden="true"></span>
        <a href="{{ route('wizard.landing') }}" class="shrink-0 font-display text-xs font-bold uppercase tracking-[0.14em] text-white hover:text-indigo-400">Free Sync Wizard</a>
        @include('partials.site-account')
        <div class="ml-auto flex shrink-0 items-center">
            @include('partials.social-links', ['only' => ['facebook', 'twitter', 'linkedin', 'instagram']])
        </div>
    </div>
</div>

<header class="site-header sticky top-0 z-30" data-site-header>
    <div class="site-wrap site-header-row relative flex items-center justify-between px-[15px]">
        <a href="{{ $site }}" {!! $leaving !!} class="shrink-0">
            <img src="{{ asset('images/imminent-logo-light.webp') }}" width="200" height="39" alt="Imminent Softwares" class="h-auto w-[150px] lg:w-[200px]">
        </a>

        <nav class="hidden lg:block" aria-label="Imminent Softwares">
            <ul class="flex items-center gap-8 min-[1200px]:gap-[55px]">
                @foreach ($before as [$label, $path])
                    <li><a href="{{ $site.$path }}" {!! $leaving !!} class="site-nav-link">{{ $label }}</a></li>
                @endforeach
                <li class="site-has-mega" data-mega>
                    <button type="button" class="site-nav-link inline-flex cursor-pointer items-center gap-1.5" aria-expanded="false" aria-controls="site-services">
                        Services
                        <svg viewBox="0 0 10 6" class="h-1.5 w-2.5" fill="currentColor" aria-hidden="true"><path d="M0 0h10L5 6z"/></svg>
                    </button>
                    <div id="site-services" class="site-mega">
                        <div class="grid grid-cols-4 bg-white px-5 py-5 shadow-2xl min-[1200px]:px-10">
                            @foreach ($services as [$title, $path, $icon, $items])
                                <div class="p-[15px]">
                                    <a href="{{ $site.$path }}" {!! $leaving !!} class="group flex items-center gap-3">
                                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-sm bg-brand-pale text-brand-azure">
                                            <svg viewBox="0 0 24 24" class="h-[1.1rem] w-[1.1rem]" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icon !!}</svg>
                                        </span>
                                        <span class="font-display text-base font-semibold leading-5 text-brand-azure group-hover:underline">{{ $title }}</span>
                                    </a>
                                    <ul class="mt-3 border-t border-slate-100 pt-3">
                                        @foreach ($items as $item)
                                            <li class="site-mega-item">{{ $item }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </li>
                @foreach ($after as [$label, $path])
                    <li><a href="{{ $site.$path }}" {!! $leaving !!} class="site-nav-link">{{ $label }}</a></li>
                @endforeach
                <li><a href="{{ $site }}/contact-us/" {!! $leaving !!} class="site-contact">CONTACT US</a></li>
            </ul>
        </nav>

        {{-- Phones and small tablets. A details box, so it opens without JavaScript too. --}}
        <details class="site-menu lg:hidden" data-site-menu>
            <summary class="site-menu-button" aria-label="Menu"><span></span></summary>
            <nav class="site-menu-panel" aria-label="Imminent Softwares menu">
                <ul>
                    @foreach ($before as [$label, $path])
                        <li><a href="{{ $site.$path }}" {!! $leaving !!}>{{ $label }}</a></li>
                    @endforeach
                    <li>
                        <details class="group">
                            <summary class="flex cursor-pointer list-none items-center justify-between py-3 [&::-webkit-details-marker]:hidden">
                                Services
                                <svg viewBox="0 0 24 24" class="h-4 w-4 transition group-open:rotate-180" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </summary>
                            <ul class="pl-4">
                                @foreach ($services as [$title, $path])
                                    <li><a href="{{ $site.$path }}" {!! $leaving !!}>{{ $title }}</a></li>
                                @endforeach
                            </ul>
                        </details>
                    </li>
                    @foreach ($after as [$label, $path])
                        <li><a href="{{ $site.$path }}" {!! $leaving !!}>{{ $label }}</a></li>
                    @endforeach
                </ul>
                <a href="{{ $site }}/contact-us/" {!! $leaving !!} class="site-contact mt-1">CONTACT US</a>
                {{-- Below the tablet size the top bar is hidden, so the wizard's own links are here. --}}
                <div class="mt-4 flex flex-col items-start gap-2 border-t border-[#1c3244] pt-4 md:hidden">
                    <a href="{{ route('wizard.landing') }}" class="font-display text-xs font-bold uppercase tracking-[0.14em] text-white">Free Sync Wizard</a>
                    @include('partials.site-account')
                </div>
            </nav>
        </details>
    </div>
</header>
