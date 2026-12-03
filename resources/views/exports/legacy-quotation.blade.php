<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 34px 38px 42px; }
        body { font-family: DejaVu Sans, sans-serif; color: #292929; font-size: 9px; }
        .brand { width: 210px; height: auto; }
        .heading { float: right; color: #8f3037; text-align: right; font-size: 17px; font-weight: bold; max-width: 330px; }
        .brand-row { height: 96px; border-bottom: 2px solid #8f3037; margin-bottom: 12px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .meta td { width: 50%; padding: 4px 2px; vertical-align: top; }
        .subject { font-size: 12px; font-weight: bold; margin: 12px 0 6px; }
        .intro { line-height: 1.5; margin: 3px 0; }
        .notice { color: #8f3037; font-weight: bold; margin: 8px 0; }
        table.items { border-collapse: collapse; width: 100%; margin-top: 14px; table-layout: fixed; }
        .items th { background: #8f3037; color: #fff; padding: 7px 5px; text-align: left; }
        .items td { border: .5px solid #c7c7c7; padding: 6px 5px; vertical-align: top; overflow-wrap: break-word; }
        .items .no { width: 5%; } .items .work { width: 45%; } .items .unit { width: 8%; }
        .items .qty { width: 10%; text-align: right; } .items .rate { width: 14%; text-align: right; } .items .amount { width: 18%; text-align: right; }
        .line-title { font-weight: bold; } .spec { margin-top: 4px; white-space: pre-wrap; }
        .extra { margin-top: 4px; white-space: pre-wrap; }
        .photo { max-width: 130px; max-height: 85px; margin: 4px 5px 0 0; }
        .totals { width: 45%; margin: 12px 0 12px auto; border-collapse: collapse; }
        .totals td { padding: 6px; background: #f8f0f1; } .totals td:last-child { text-align: right; font-weight: bold; }
        .terms-title { font-weight: bold; font-size: 11px; margin: 20px 0 7px; }
        .terms { white-space: pre-wrap; line-height: 1.4; }
        .signature { margin-top: 28px; text-align: right; page-break-inside: avoid; }
        .signature img { display: block; width: 100px; height: 100px; margin-left: auto; }
        .footer { position: fixed; bottom: -23px; left: 0; right: 0; border-top: 1px solid #8f3037; padding-top: 5px; font-size: 8px; color: #686868; }
    </style>
</head>
<body>
@php
    $quote = $quote ?? [];
    $columns = $columns ?? [];
    $lines = $lines ?? [];
    $photos = $photos ?? [];
    $isPo = $isPo ?? false;
    $amount = static fn ($line) => (float) ($line['quantity'] ?? 0) * (float) ($line['rate'] ?? 0);
    $subtotal = array_reduce($lines, static fn ($total, $line) => $total + $amount((array) $line), 0.0);
    $tax = (float) ($quote['tax'] ?? 0);
    $money = static function ($value): string {
        $parts = explode('.', number_format((float) $value, 2, '.', ''));
        $whole = $parts[0];
        $lastThree = substr($whole, -3);
        $prefix = substr($whole, 0, -3);
        if ($prefix !== '') $lastThree = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $prefix).','.$lastThree;
        return $lastThree.'.'.$parts[1];
    };
    $dateParts = explode('-', substr((string) ($quote['created'] ?? ''), 0, 10));
    $dateText = count($dateParts) === 3 ? implode('-', array_reverse($dateParts)) : substr((string) ($quote['created'] ?? ''), 0, 10);
@endphp
<div class="brand-row">
    <img class="brand" src="{{ $logo }}" alt="Elite Space Interiors">
    <div class="heading">{{ $isPo ? 'CLIENT PO' : (!empty($quote['amendment_po_id']) ? 'PO AMENDMENT QUOTATION' : 'QUOTATION') }}<br><span style="font-size:10px">{{ $quote['number'] ?? '' }}</span></div>
</div>
<table class="meta"><tr><td><b>To:</b> {{ $quote['client'] ?? '' }}</td><td><b>{{ $isPo ? 'PO No.' : 'Quotation No.' }}:</b> {{ $quote['number'] ?? '' }}</td></tr><tr><td><b>Location:</b> {{ ($quote['location'] ?? '') ?: '—' }}</td><td><b>Date:</b> {{ $dateText }}</td></tr></table>
<div class="subject">Subject: {{ $quote['project'] ?? '' }}</div>
<div><b>Reference:</b> {{ ($quote['reference'] ?? '') ?: '—' }}</div>
@if($isPo)<div><b>Source quotation:</b> {{ $quote['quote_number'] ?? '' }}</div>@elseif(!empty($quote['amendment_po_id']) && !empty($quote['amendment_po_number']))<div><b>Amendment to PO:</b> {{ $quote['amendment_po_number'] }}</div>@endif
<p class="intro">Dear Sir / Madam,</p><p class="intro">Greetings from Elite Space Interiors.</p><p class="intro">As discussed, please find our commercial offer below. We look forward to your valued order.</p>
@if(collect($lines)->contains(fn ($line) => ($line['approval_status'] ?? 'Approved') !== 'Approved'))<div class="notice">Rate review pending for this older quotation.</div>@endif
<table class="items"><thead><tr><th class="no">No.</th><th class="work">Work item / description</th><th class="unit">Unit</th><th class="qty">Qty</th><th class="rate">Rate (INR)</th><th class="amount">Amount (INR)</th></tr></thead><tbody>
@foreach($lines as $index => $line)
<tr><td>{{ $index + 1 }}</td><td><div class="line-title">{{ $line['description'] ?? '' }}</div>@if(!empty($line['specification']))<div class="spec">{{ $line['specification'] }}</div>@endif
@foreach($columns as $column)
    @php($extra = (array) (($line['extra'] ?? [])[$column['id'] ?? ''] ?? []))
    @if(!empty($extra['text']))
        <div class="extra">{{ $column['title'] ?? '' }}: {{ $extra['text'] }}</div>
    @endif
    @if(!empty($extra['imageId']) && isset($photos[$extra['imageId']]))
        <img class="photo" src="{{ $photos[$extra['imageId']]['dataUri'] }}" alt="{{ $column['title'] ?? 'Item image' }}">
    @endif
@endforeach
</td><td>{{ $line['unit'] ?? '' }}</td><td style="text-align:right">{{ $money($line['quantity'] ?? 0) }}</td><td style="text-align:right">{{ $money($line['rate'] ?? 0) }}</td><td style="text-align:right">{{ $money($amount((array) $line)) }}</td></tr>
@endforeach
</tbody></table>
<table class="totals"><tr><td>Subtotal</td><td>{{ $money($subtotal) }}</td></tr><tr><td>Tax ({{ $tax }}%)</td><td>{{ $money($subtotal * $tax / 100) }}</td></tr><tr><td>Grand total (INR)</td><td>{{ $money($subtotal * (1 + $tax / 100)) }}</td></tr></table>
<div class="terms-title">Terms and conditions</div><div class="terms">{{ ($quote['terms'] ?? '') ?: '—' }}</div>
@unless($isPo)<div class="signature"><div>For Elite Space Interiors</div><img src="{{ $signature }}" alt="Authorized signatory"><b>Authorized Signatory</b></div>@endunless
<div class="footer">Elite Space Interiors</div>
</body>
</html>
