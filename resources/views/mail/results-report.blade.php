<x-mail::message>
# Your sync results

{{ $session->sourcePlatform->name }} to {{ $session->targetPlatform->name }}

- **{{ $totals['created'] }}** created
@if ($totals['updated'] ?? 0)
- **{{ $totals['updated'] }}** updated
@endif
- **{{ $totals['skipped'] }}** already existed
- **{{ $totals['failed'] + $totals['failed_runs'] }}** need attention

@if ($fixList !== [])
## What to fix

@foreach ($fixList as $item)
- **{{ $item['count'] }} {{ strtolower($item['entity']) }}**: {{ $item['message'] }} {{ $item['fix'] }} ({{ implode(', ', array_slice($item['records'], 0, 5) )}}@if ($item['count'] > 5) and {{ $item['count'] - 5 }} more, all in the attached file @endif)
@endforeach
@else
Everything that could be moved was moved. Nothing needs fixing.
@endif

The full list of records is attached as a spreadsheet (CSV).

<x-mail::button :url="$resultsUrl">
See your results
</x-mail::button>

That link signs you in and works for 7 days, so please don't forward it.
</x-mail::message>
