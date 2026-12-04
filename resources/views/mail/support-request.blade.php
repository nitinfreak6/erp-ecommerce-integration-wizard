<x-mail::message>
# An engineer's help was requested

- Visitor: {{ $session->user->name }} ({{ $session->user->email }})
- Company: {{ $session->user->company ?: 'not given' }}
- Sync: {{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }}
- Stuck at step: {{ $session->current_step }}

The lead is flagged for support in the admin.
</x-mail::message>
