@extends('public.layout')
@section('title', ($invoice->status->value === 'draft' ? 'Draft invoice ' : 'Invoice ').$invoice->number)
@section('content')
@php($money = fn ($value) => $invoice->currency->value.' '.number_format((float) $value, 2))
<style>
table{width:100%;border-collapse:collapse;margin:32px 0 16px}th,td{padding:10px 8px;border-bottom:1px solid #dfe3ea;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.n{text-align:right;white-space:nowrap}.total td{border:0;padding:4px 8px}.parties{display:flex;flex-wrap:wrap;gap:16px 48px}.parties p{white-space:pre-line}
@media print{main{max-width:none;padding:0}.screen{display:none}}
</style>
<p class="muted screen">Use Print in your browser to print this page or save it as a PDF.</p>
<h1>{{ ['draft' => 'Draft invoice', 'void' => 'Void invoice'][$invoice->status->value] ?? ($invoice->gst ? 'Tax invoice' : 'Invoice') }} {{ $invoice->number }}</h1>
<div class="parties">
<p><strong>From</strong><br>{{ implode("\n", array_filter([$from['business_name'], $from['address'], $from['business_number']])) }}</p>
<p><strong>To</strong><br>{{ implode("\n", array_filter([$invoice->client->name, $invoice->bill_to])) }}</p>
<p><strong>Issued</strong><br>{{ $invoice->issue_date->format('j F Y') }}</p>
<p><strong>Due</strong><br>{{ $invoice->due_date->format('j F Y') }}</p>
</div>
<table>
<thead><tr><th>Description</th><th class="n">Quantity</th><th class="n">Price</th><th class="n">Amount</th></tr></thead>
<tbody>
@foreach ($invoice->lines as $line)
<tr><td>{{ $line->description }}</td><td class="n">{{ (float) $line->quantity }}</td><td class="n">{{ number_format((float) $line->unit_price, 2) }}</td><td class="n">{{ number_format((float) $line->amount, 2) }}</td></tr>
@endforeach
</tbody>
<tbody class="total">
<tr><td colspan="3" class="n">Subtotal</td><td class="n">{{ $money($invoice->subtotal) }}</td></tr>
@if ($invoice->gst)<tr><td colspan="3" class="n">GST</td><td class="n">{{ $money($invoice->gst_amount) }}</td></tr>@endif
<tr><td colspan="3" class="n"><strong>Total</strong></td><td class="n"><strong>{{ $money($invoice->total) }}</strong></td></tr>
</tbody>
</table>
@if ($invoice->paid_at)<p>Paid on {{ $invoice->paid_at->format('j F Y') }}</p>
@elseif ($from['bank_details'])<h2>How to pay</h2><p style="white-space:pre-line">{{ $from['bank_details'] }}</p>@endif
<p>Reference: invoice {{ $invoice->number }}</p>
@if ($from['payment_note'])<p style="white-space:pre-line">{{ $from['payment_note'] }}</p>@endif
@endsection
