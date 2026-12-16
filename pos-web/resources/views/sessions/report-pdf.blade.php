<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan sesi kasir {{ $session->id }}</title>
    <style>
        @page { size: A4 portrait; margin: 42pt 42pt 48pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.45; color: #172335; }
        h1, h2, h3, p { margin: 0; }
        h1 { font-size: 19pt; line-height: 1.25; margin: 4pt 0 9pt; color: #10263e; }
        h2 { font-size: 11pt; margin: 14pt 0 7pt; color: #17334c; }
        .brand { font-size: 8pt; letter-spacing: 1.1pt; color: #167d80; font-weight: bold; text-transform: uppercase; }
        .muted { color: #637286; font-size: 7.6pt; }
        .header { border-bottom: 2pt solid #167d80; padding-bottom: 10pt; margin-bottom: 10pt; }
        .header-table, .metrics, .plain, .data { width: 100%; border-collapse: collapse; }
        .header-table td { vertical-align: top; }
        .header-table td:last-child { width: 40%; text-align: right; }
        .label { color: #637286; font-size: 7pt; text-transform: uppercase; letter-spacing: .4pt; }
        .value { font-size: 9pt; font-weight: bold; }
        .metrics { margin-top: 10pt; table-layout: fixed; }
        .metrics td { width: 33.33%; padding: 10pt; border: 1pt solid #d7e4e5; background: #f2f8f8; vertical-align: top; }
        .metrics .value { display: block; font-size: 12pt; color: #10263e; margin-top: 3pt; }
        .two-col { width: 100%; border-collapse: separate; border-spacing: 10pt 0; margin-left: -10pt; margin-right: -10pt; }
        .two-col td { width: 50%; vertical-align: top; }
        .plain td { border-bottom: 1pt solid #e3eaed; padding: 5pt 0; }
        .plain td:last-child { text-align: right; font-weight: bold; }
        .plain .total td { border-top: 1pt solid #aabec6; font-weight: bold; }
        .data { table-layout: fixed; }
        .data thead { display: table-header-group; }
        .data th { color: #fff; background: #173d4d; padding: 7pt 6pt; text-align: left; font-size: 7.4pt; }
        .data td { padding: 7pt 6pt; border-bottom: 1pt solid #e0e8ec; vertical-align: top; overflow-wrap: anywhere; }
        .data tr { page-break-inside: avoid; }
        .data .right { text-align: right; }
        .data .detail td { background: #f7fafb; color: #4d6173; padding-top: 4pt; padding-bottom: 5pt; font-size: 7.5pt; }
        .data .void td { background: #fff5f0; color: #884623; font-size: 7.6pt; }
        .status { font-weight: bold; color: #1f6870; }
        .status.void-status { color: #a04e2a; }
        .note { margin-top: 9pt; font-size: 7.6pt; color: #637286; }
        .warning { padding: 8pt 10pt; margin-top: 10pt; border-left: 3pt solid #c67832; background: #fff6ea; font-size: 8pt; }
    </style>
</head>
<body>
    <div class="header">
        <table class="header-table">
            <tr>
                <td>
                    <p class="brand">POSIR - POS Kasir Pintar</p>
                    <h1>Laporan sesi kasir</h1>
                    <p class="value">{{ $store->name }}</p>
                    @if($store->address)<p class="muted">{{ $store->address }}</p>@endif
                    @if($store->phone)<p class="muted">{{ $store->phone }}</p>@endif
                </td>
                <td>
                    <p class="label">Sesi</p><p class="value">{{ $session->id }}</p>
                    <p class="label" style="margin-top: 8pt">Kasir</p><p class="value">{{ $session->opened_by ?: 'Tidak dicatat' }}</p>
                    <p class="muted" style="margin-top: 8pt">Dicetak {{ $printed_at }}</p>
                </td>
            </tr>
        </table>
    </div>

    <table class="plain">
        <tr><td>Waktu buka</td><td>{{ $period['opened_at'] }}</td></tr>
        <tr><td>Waktu tutup</td><td>{{ $period['closed_at'] }}</td></tr>
    </table>

    <table class="metrics">
        <tr>
            <td><span class="label">Transaksi selesai</span><span class="value">{{ number_format($summary['orders_count'], 0, ',', '.') }}</span></td>
            <td><span class="label">Omzet setelah Void</span><span class="value">{{ $format_rupiah($summary['revenue']) }}</span></td>
            <td><span class="label">Transaksi Void</span><span class="value">{{ $summary['void_count'] }} / {{ $format_rupiah($summary['void_total']) }}</span></td>
        </tr>
    </table>

    <table class="two-col"><tr><td>
        <h2>Pendapatan per metode</h2>
        <table class="plain">
            @foreach($summary['payment_methods'] as $method => $value)
                <tr><td>{{ $payment_labels[$method] ?? $method }}</td><td>{{ $format_rupiah($value) }}</td></tr>
            @endforeach
        </table>
        <p class="note">Hanya transaksi selesai. Void tercatat terpisah. Nilai Void tidak menandakan dana elektronik otomatis dikembalikan.</p>
    </td><td>
        <h2>Rekonsiliasi kas saat tutup</h2>
        <table class="plain">
            <tr><td>Modal awal</td><td>{{ $format_rupiah((int) $session->opening_cash) }}</td></tr>
            <tr><td>Kas seharusnya</td><td>{{ $format_rupiah($summary['expected_cash']) }}</td></tr>
            <tr><td>Kas dihitung</td><td>{{ $summary['counted_cash'] === null ? 'Belum dicatat' : $format_rupiah($summary['counted_cash']) }}</td></tr>
            <tr class="total"><td>Selisih</td><td>{{ $summary['difference'] === null ? 'Belum dicatat' : $format_rupiah($summary['difference']) }}</td></tr>
        </table>
        <p class="note">Tunai dikembalikan lewat Void: {{ $format_rupiah($summary['cash_returned_total']) }}.</p>
    </td></tr></table>

    @if(count($post_close_corrections))
        <div class="warning">
            <strong>Koreksi setelah sesi ditutup.</strong> Pengembalian tunai berikut terjadi sesudah waktu tutup;
            nilai kas saat penutupan di atas tetap memakai snapshot awal.
            @foreach($post_close_corrections as $correction)
                <p style="margin-top: 5pt">{{ $correction['sale_number'] }} - {{ $correction['voided_at'] }} -
                    {{ $format_rupiah($correction['cash_returned_amount']) }} tunai dikembalikan.
                    Alasan: {{ $correction['reason'] }}</p>
            @endforeach
        </div>
    @endif

    <h2>Seluruh transaksi sesi ({{ count($transactions) }})</h2>
    <table class="data">
        <thead><tr>
            <th style="width: 19%">Nomor / waktu</th>
            <th style="width: 25%">Pemesan</th>
            <th style="width: 17%">Pembayaran</th>
            <th style="width: 14%">Status</th>
            <th style="width: 25%; text-align: right">Nominal</th>
        </tr></thead>
        <tbody>
        @forelse($transactions as $sale)
            <tr>
                <td><strong>{{ $sale['number'] }}</strong><br><span class="muted">{{ $sale['sold_at'] }}</span></td>
                <td>{{ $sale['customer_name'] ?: 'Tanpa nama pemesan' }}</td>
                <td>{{ $sale['payment_method'] }}</td>
                <td><span class="status {{ $sale['status'] === 'VOID' ? 'void-status' : '' }}">{{ $sale['status'] }}</span></td>
                <td class="right"><strong>{{ $format_rupiah($sale['total']) }}</strong></td>
            </tr>
            @if($sale['payment_method'] === 'Campuran' || count($sale['payment_allocations']) > 1)
                <tr class="detail"><td colspan="5">Rincian pembayaran:
                    @foreach($sale['payment_allocations'] as $method => $amount)
                        {{ $payment_labels[$method] ?? ucfirst($method) }} {{ $format_rupiah($amount) }}@if(! $loop->last) · @endif
                    @endforeach
                </td></tr>
            @endif
            @if(($sale['discount'] ?? 0) || ($sale['voucher_code'] ?? null) || ($sale['tax'] ?? 0) || ($sale['rounding_amount'] ?? 0))
                <tr class="detail"><td colspan="5">Subtotal {{ $format_rupiah($sale['subtotal'] ?? 0) }} · Diskon {{ $format_rupiah($sale['discount'] ?? 0) }}
                    @if($sale['voucher_code'] ?? null) · Voucher {{ $sale['voucher_code'] }} {{ $format_rupiah($sale['voucher_discount'] ?? 0) }}@endif
                    @if($sale['tax'] ?? 0) · {{ strtoupper($sale['tax_type'] ?? 'pajak') }} {{ $format_rupiah($sale['tax']) }}@endif
                    @if($sale['rounding_amount'] ?? 0) · Pembulatan {{ $format_rupiah($sale['rounding_amount']) }}@endif
                </td></tr>
            @endif
            @foreach($sale['items'] as $item)
                <tr class="detail"><td colspan="5">{{ $item['origin'] }}: {{ $item['name'] }}
                    x{{ number_format($item['qty'], 0, ',', '.') }} - {{ $format_rupiah($item['line_total']) }}</td></tr>
            @endforeach
            @if($sale['void'])
                <tr class="void"><td colspan="5">
                    <strong>VOID {{ $sale['void']['voided_at'] }}</strong> - {{ $sale['void']['reason'] }}.
                    Oleh {{ $sale['void']['actor'] }}; persetujuan {{ $sale['void']['approval_method'] }}
                    @if($sale['void']['approver']) oleh {{ $sale['void']['approver'] }}@endif.
                    Tunai dikembalikan {{ $format_rupiah($sale['void']['cash_returned_amount']) }}.
                </td></tr>
            @endif
        @empty
            <tr><td colspan="5" class="muted">Tidak ada transaksi pada sesi ini.</td></tr>
        @endforelse
        </tbody>
    </table>

    @if(count($refunds))
        <h2>Riwayat Refund terdahulu</h2>
        <table class="data">
            <thead><tr><th>Transaksi</th><th>Metode</th><th>Waktu</th><th>Alasan</th><th style="text-align: right">Nominal</th></tr></thead>
            <tbody>
            @foreach($refunds as $refund)
                <tr><td>{{ $refund['sale_number'] }}</td><td>{{ $refund['method'] }}</td><td>{{ $refund['refunded_at'] }}</td>
                    <td>{{ $refund['reason'] }}<br><span class="muted">{{ $refund['actor'] }}</span></td>
                    <td class="right">{{ $format_rupiah($refund['amount']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

</body>
</html>
