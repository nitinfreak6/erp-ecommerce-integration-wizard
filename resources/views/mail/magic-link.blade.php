<x-mail::message>
# Hi {{ $name }},

Use the button below to sign in and continue your free sync. The link works for 60 minutes.

<x-mail::button :url="$url">
Sign in
</x-mail::button>

If you didn't ask for this, you can ignore this email. Nobody can sign in without the link.
</x-mail::message>
