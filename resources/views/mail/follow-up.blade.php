<x-mail::message>
# Hi {{ explode(' ', trim($lead->name))[0] }},

@if ($kind === 'warm')
Thanks for trying the Free Sync Wizard. The free run moves a sample of your data.

If it looked useful, we can keep your systems in step automatically, with every record and every type of data, so nobody has to copy things across by hand.

@if ($actionUrl)
<x-mail::button :url="$actionUrl">
Book a short call
</x-mail::button>

@endif
Prefer to ask a question first? Just reply to this email.
@else
You tried the Free Sync Wizard a few days ago. If you'd like another look, it takes about five minutes, and nothing that already exists in your systems is ever changed.

@if ($actionUrl)
<x-mail::button :url="$actionUrl">
Try the free sync
</x-mail::button>

@endif
No pressure. If now isn't the right time, you can ignore this.
@endif

<x-mail::subcopy>
You're getting this because you tried the Free Sync Wizard. [Unsubscribe]({{ $unsubscribeUrl }}) and we won't email you again. [Privacy notice]({{ route('legal.privacy') }})
@if (config('wizard.company_address'))
{{ config('wizard.company_address') }}
@endif
</x-mail::subcopy>
</x-mail::message>
