{{-- The stock report (StockReportPage) on A4: opening, in, out and closing per product between two dates and times. --}}
@php
    $kg = fn (string $v) => number_format((float) $v, 2);
    $md = fn (string $v) => number_format((float) bcdiv($v, '40', 2), 2);
    $sum = fn ($list, string $k) => array_reduce($list->all(), fn ($c, $r) => bcadd($c, $r[$k], 3), '0');
@endphp
<html>
<head><meta charset="utf-8">@include('pdf.styles')</head>
<body>
@include('pdf.letterhead', ['title' => 'STOCK REPORT', 'titleUr' => 'اسٹاک رپورٹ', 'small' => false])

<table class="grid">
    <tr>
        <td class="label" style="width: 14%;">From</td><td class="b" style="width: 36%;">{{ $from->format('d M Y, h:i A') }}</td>
        <td class="label" style="width: 14%;">To</td><td class="b">{{ $to->format('d M Y, h:i A') }}</td>
    </tr>
    <tr>
        <td class="label">Printed</td><td>{{ $printedAt->format('d M Y, h:i A') }}{{ $printedBy ? ' by '.$printedBy : '' }}</td>
        <td class="label">Stock</td><td>{{ $labels[$category] ?? 'Paddy, rice and everything' }} · {{ $godownName ?? 'all godowns' }}</td>
    </tr>
</table>

@forelse (collect($rows)->groupBy('category') as $cat => $list)
    <table class="grid" repeat_header="1" style="font-size: 8.5pt;">
        <thead>
            <tr><th colspan="{{ $byGodown ? 7 : 6 }}">{{ $labels[$cat] ?? $cat }}</th></tr>
            <tr>
                <th>Product</th>@if ($byGodown)<th>Godown</th>@endif
                <th class="r">Opening (kg)</th><th class="r">In (kg)</th><th class="r">Out (kg)</th><th class="r">Closing (kg)</th><th class="r">Closing (maund)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($list as $r)
                <tr>
                    <td>{{ $r['product'] }}</td>@if ($byGodown)<td>{{ $r['godown'] ?? '—' }}</td>@endif
                    <td class="num">{{ $kg($r['opening_kg']) }}</td><td class="num">{{ $kg($r['in_kg']) }}</td><td class="num">{{ $kg($r['out_kg']) }}</td>
                    <td class="num b">{{ $kg($r['closing_kg']) }}</td><td class="num">{{ $md($r['closing_kg']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td @if ($byGodown) colspan="2" @endif>Total</td>
                <td class="num">{{ $kg($sum($list, 'opening_kg')) }}</td><td class="num">{{ $kg($sum($list, 'in_kg')) }}</td><td class="num">{{ $kg($sum($list, 'out_kg')) }}</td>
                <td class="num">{{ $kg($sum($list, 'closing_kg')) }}</td><td class="num">{{ $md($sum($list, 'closing_kg')) }}</td>
            </tr>
        </tbody>
    </table>
@empty
    <div class="box">No stock movement in this time.</div>
@endforelse

<div class="box small muted">From the stock ledger: every gate receipt, bill, dispatch, milling input and output, transfer and adjustment in this time. 1 maund = 40 kg.</div>
@include('pdf.signatures', ['signs' => [['Prepared by', 'تیار کنندہ', $printedBy], ['Store keeper', 'اسٹور کیپر'], ['Checked by (second person)', 'جانچ کنندہ']]])
</body>
</html>
