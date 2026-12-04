<x-mail::message>
# Hi {{ $name }},

@if ($kind === 'reminder_1h')
Your free sync is saved and ready. It takes a few minutes to finish.
@elseif ($kind === 'reminder_24h')
Your free sync is still waiting. Pick it up right where you stopped.
@else
Your progress is saved. Use the button below whenever you're ready.
@endif

<x-mail::button :url="$url">
Continue my free sync
</x-mail::button>

This link works for 7 days and signs you in, so please don't forward it.
</x-mail::message>
