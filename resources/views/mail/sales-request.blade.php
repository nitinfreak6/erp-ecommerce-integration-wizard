<x-mail::message>
# {{ $type === 'call' ? 'A call was requested' : 'A quote was requested' }}

- Name: {{ $lead->name }}
- Email: {{ $lead->email }}
- Company: {{ $lead->company ?: 'not given' }}
- Role: {{ $lead->job_title ?: 'not given' }}
- Score: {{ $lead->score }}/100 ({{ $lead->temperature ?: 'not scored' }})
- Products: {{ $lead->sku_count ?? 'not given' }}
- Orders per month: {{ $lead->monthly_orders ?? 'not given' }}
- Timeline: {{ $lead->timeline ?: 'not given' }}
- Sync: {{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }}
</x-mail::message>
