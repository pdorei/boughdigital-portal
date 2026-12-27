@extends('public.layout')
@section('title', 'Proposal for '.$company)
@section('content')
<p class="muted">Prepared for {{ $company }} by {{ \App\Services\Platform\PortalSender::name() }}</p>
<h1>{{ $content['headline'] ?? $company }}</h1>
@php($facts = array_filter(['Organic visits a month' => $figures['traffic'] ?? null, 'Keywords you are missing' => $figures['gap'] ?? null, 'Value of those searches a month' => $figures['value'] ?? null], fn ($value) => $value !== null))
@if ($facts)
<dl class="figures">@foreach ($facts as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ str_starts_with($label, 'Value') ? 'US$' : '' }}{{ number_format($value) }}</dd></div>@endforeach</dl>
@if (($figures['source'] ?? null) === 'semrush')
<p class="muted small">Semrush data{{ isset($figures['checked_at']) ? ' of '.\Carbon\CarbonImmutable::parse($figures['checked_at'])->format('j F Y') : '' }}. Visits are estimates.@isset($figures['value']) The value is what every search for {{ number_format($figures['value_keywords']) }} of these keywords would cost as a click on an ad. It is not a forecast.@endisset</p>
@endif
@endif
@if (! empty($figures['competitors']))
<p>You share the search results with {{ implode(', ', $figures['competitors']) }}.</p>
@endif
@foreach (['findings' => 'What we found', 'gaps' => 'Where you are missing out', 'quick_wins' => 'Quick wins', 'plan' => 'Your first 90 days'] as $key => $title)
@if (! empty($content[$key]))
<h2>{{ $title }}</h2>
<ul>@foreach ($content[$key] as $line)<li>{{ $line }}</li>@endforeach</ul>
@endif
@endforeach
@if (! empty($content['examples']))
<h2>Examples of our work</h2>
<ul>@foreach ($content['examples'] as $example)<li><a href="{{ $example['url'] }}" rel="noopener noreferrer">{{ $example['title'] }}</a></li>@endforeach</ul>
@endif
@if ($booking)
<a class="btn" href="{{ $booking }}" rel="noopener noreferrer">Book a call</a>
@endif
@endsection
