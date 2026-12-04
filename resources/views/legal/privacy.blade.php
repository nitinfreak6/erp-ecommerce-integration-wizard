@extends('layouts.wizard')

@section('title', 'Privacy notice')

@section('content')
    <div class="sw-card sw-rise p-6 sm:p-10">
        <p class="sw-eyebrow">Privacy</p>
        <h1 class="sw-title !text-4xl">Privacy notice</h1>
        <p class="mt-3 text-sm text-slate-500">Last updated {{ $updated }}</p>

        <div class="mt-8 space-y-8 text-base leading-relaxed text-slate-700 [&_h2]:mb-3 [&_h2]:font-display [&_h2]:text-lg [&_h2]:font-black [&_h2]:tracking-[0.02em] [&_h2]:text-slate-900 [&_li]:mt-2 [&_ul]:list-disc [&_ul]:pl-6 [&_a]:font-semibold [&_a]:text-indigo-700 [&_a]:underline">
            <p>The Free Sync Wizard is run by Imminent Softwares. It copies a small sample of your data from one business system to another so you can see how a sync would work. This page explains what we keep while you do that, and why.</p>

            <section>
                <h2>What we collect</h2>
                <ul>
                    <li><strong>About you:</strong> your name, work email, company and role.</li>
                    <li><strong>About your business:</strong> the rough number of products and orders, where you sell, and when you want this running.</li>
                    <li><strong>Your sync:</strong> which two systems you picked, what you chose to move, and the result of each run.</li>
                    <li><strong>Connection details:</strong> the address, keys or tokens you paste in so we can reach your systems.</li>
                </ul>
            </section>

            <section>
                <h2>What we keep from your systems</h2>
                <p>A run reads the records you chose and creates them in the other system. For each record we keep only its ID, its name or order number, a stock quantity where relevant, and what happened to it (created, skipped or failed). We do not keep customer names, email addresses, phone numbers or street addresses, and we do not keep copies of your product or order data.</p>
            </section>

            <section>
                <h2>Your connection details</h2>
                <p>They are stored encrypted and used only to run your sync. We remove them when you finish, and in any case after {{ $credentialHours }} hours without activity. We only read from the system you are copying from. In the system you are copying to, we create new records. We change products that already exist there only if you choose &ldquo;Also update products that already exist&rdquo;, and we show you each change first. We never delete anything.</p>
            </section>

            <section>
                <h2>Why we use your details</h2>
                <ul>
                    <li>To set up your free account and run your sync.</li>
                    <li>To email you a sign-in link, your results report, and a link to pick up where you left off if you save your progress.</li>
                    <li>To understand how big your business is, so our team can offer the right help if you ask for a quote or a call.</li>
                    <li>To send you a small number of follow-up emails about what you tried. Every one has an unsubscribe link, and we stop straight away when you use it. Emails about a sync you started yourself, such as sign-in links, still arrive.</li>
                </ul>
            </section>

            <section>
                <h2>Who sees it</h2>
                <p>Our team can see your account details and your sync results. We use a hosting provider and an email delivery service to run the wizard, and they handle your data only on our behalf. We do not sell your details.</p>
            </section>

            <section>
                <h2>Your choices</h2>
                <p>You can ask us to show you what we hold about you, correct it, or delete it. You can also unsubscribe from follow-up emails at any time using the link in them.
                    @if ($contactEmail)
                        Write to <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a>.
                    @else
                        Contact us through <a href="https://imminentsoftwares.com/" rel="noopener">imminentsoftwares.com</a>.
                    @endif
                </p>
            </section>

            <p class="text-sm text-slate-500">See also the <a href="{{ route('legal.terms') }}">terms of use</a>.</p>
        </div>
    </div>
@endsection
