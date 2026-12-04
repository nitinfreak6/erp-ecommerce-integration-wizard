@extends('layouts.wizard')

@section('title', 'Terms of use')

@section('content')
    <div class="sw-card sw-rise p-6 sm:p-10">
        <p class="sw-eyebrow">Terms</p>
        <h1 class="sw-title !text-4xl">Terms of use</h1>
        <p class="mt-3 text-sm text-slate-500">Last updated {{ $updated }}</p>

        <div class="mt-8 space-y-8 text-base leading-relaxed text-slate-700 [&_h2]:mb-3 [&_h2]:font-display [&_h2]:text-lg [&_h2]:font-black [&_h2]:tracking-[0.02em] [&_h2]:text-slate-900 [&_li]:mt-2 [&_ul]:list-disc [&_ul]:pl-6 [&_a]:font-semibold [&_a]:text-indigo-700 [&_a]:underline">
            <p>By using the Free Sync Wizard you agree to these terms. The wizard is a free tool from Imminent Softwares for trying a data sync between two business systems.</p>

            <section>
                <h2>What the free sync does</h2>
                <ul>
                    <li>It moves a sample of your data: up to {{ number_format($perRun) }} records in a run and {{ number_format($perFlow) }} in total for each pair of systems.</li>
                    <li>It reads from your source system and creates new records in your target system. It changes products that already exist there only if you choose &ldquo;Also update products that already exist&rdquo;, and its dry run shows each change first. It does not delete anything.</li>
                    <li>Stock levels and similar figures are set the first time a record is created. They are not kept in step afterwards.</li>
                </ul>
            </section>

            <section>
                <h2>Your responsibilities</h2>
                <ul>
                    <li>Only connect systems that you own or are allowed to connect.</li>
                    <li>Keep your sign-in link and your keys to yourself. Use a test or sandbox system if you are unsure.</li>
                    <li>The records the wizard creates are real records in your target system. Check them, and remove any you do not want.</li>
                </ul>
            </section>

            <section>
                <h2>No guarantees</h2>
                <p>The wizard is provided as it is. We take care with it, but we cannot promise that it will always be available, that it will work with every setup, or that every record will move. Systems differ, and a record can be left out when it does not fit the other system. The results page says what happened to each one.</p>
            </section>

            <section>
                <h2>Our responsibility</h2>
                <p>To the extent the law allows, Imminent Softwares is not liable for indirect or lost-profit losses, or for data problems in your own systems, that come from using this free tool. Nothing in these terms limits any right you have that cannot be limited by law.</p>
            </section>

            <section>
                <h2>Fair use and changes</h2>
                <p>Please do not try to get around the free limits, to probe the wizard for weaknesses, or to connect systems that are not yours. We may stop or change the free tool, or these terms, at any time. The date at the top shows the latest version.</p>
            </section>

            <section>
                <h2>Questions</h2>
                <p>
                    @if ($contactEmail)
                        Write to <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a>.
                    @else
                        Contact us through <a href="https://imminentsoftwares.com/" rel="noopener">imminentsoftwares.com</a>.
                    @endif
                    How we handle your details is in the <a href="{{ route('legal.privacy') }}">privacy notice</a>.
                </p>
            </section>
        </div>
    </div>
@endsection
