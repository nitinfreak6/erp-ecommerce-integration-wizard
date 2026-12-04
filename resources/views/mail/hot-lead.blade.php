<x-mail::message>
# Hot lead: {{ $lead->name }}

**Score {{ $lead->score }}/100**

- Email: {{ $lead->email }}
- Company: {{ $lead->company ?: 'not given' }}
- Role: {{ $lead->job_title ?: 'not given' }}
- Products: {{ $lead->sku_count ?? 'not given' }}
- Orders per month: {{ $lead->monthly_orders ?? 'not given' }}
- Timeline: {{ $lead->timeline ?: 'not given' }}

Why it scored hot:

@foreach ($reasons as $reason)
- {{ $reason }}
@endforeach
</x-mail::message>
