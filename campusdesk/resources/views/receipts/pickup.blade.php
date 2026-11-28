<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Pickup receipt {{ $data['receipt']['code'] }}</title>
    <style>
        @page {
            size: {{ $paper }} portrait;
            margin: 12mm 13mm;
        }

        * {
            font-family: "DejaVu Sans", sans-serif;
            color: #111827;
        }

        body {
            font-size: {{ $paper === 'A6' ? '8pt' : '9.5pt' }};
            line-height: 1.35;
            margin: 0;
        }

        .header {
            border-bottom: 2.5px solid #111827;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }

        .header table {
            width: 100%;
            border-collapse: collapse;
        }

        .header td {
            vertical-align: bottom;
        }

        .university {
            font-size: {{ $paper === 'A6' ? '11pt' : '13pt' }};
            font-weight: bold;
            letter-spacing: 0.4px;
        }

        .platform {
            font-size: 8pt;
            color: #4b5563;
            letter-spacing: 1.6px;
            text-transform: uppercase;
        }

        .receipt-no-label {
            font-size: 7.5pt;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            color: #4b5563;
            text-align: right;
        }

        .receipt-no {
            font-family: "DejaVu Sans Mono", monospace;
            font-size: {{ $paper === 'A6' ? '13pt' : '16pt' }};
            font-weight: bold;
            letter-spacing: 1px;
            text-align: right;
        }

        .issued {
            font-size: 7.5pt;
            color: #4b5563;
            text-align: right;
        }

        .title {
            background: #111827;
            color: #ffffff;
            font-size: {{ $paper === 'A6' ? '8.5pt' : '9.5pt' }};
            font-weight: bold;
            letter-spacing: 2px;
            text-transform: uppercase;
            padding: 5px 8px;
            margin-bottom: 10px;
        }

        table.blocks {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 9px;
        }

        table.blocks > tbody > tr > td {
            width: 50%;
            vertical-align: top;
            padding: 0 6px 0 0;
        }

        .block {
            border: 1px solid #d1d5db;
            padding: 7px 8px;
        }

        .block-title {
            font-size: 7.5pt;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            color: #6b7280;
            padding-bottom: 4px;
            border-bottom: 1px solid #e5e7eb;
            margin-bottom: 5px;
        }

        .row {
            padding: 1.5px 0;
        }

        .label {
            color: #6b7280;
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }

        .value {
            font-weight: bold;
        }

        table.payments {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
        }

        table.payments th {
            background: #f3f4f6;
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            text-align: left;
            padding: 4px 6px;
            border: 1px solid #d1d5db;
        }

        table.payments td {
            padding: 4px 6px;
            border: 1px solid #d1d5db;
            font-size: 8.5pt;
        }

        table.payments td.amount,
        table.payments th.amount {
            text-align: right;
            white-space: nowrap;
        }

        .total {
            text-align: right;
            padding: 3px 6px 8px 0;
            font-weight: bold;
        }

        .office {
            border: 1.5px solid #111827;
            padding: 8px;
            margin-bottom: 9px;
        }

        .office .name {
            font-size: {{ $paper === 'A6' ? '9.5pt' : '10.5pt' }};
            font-weight: bold;
        }

        .instructions {
            font-size: 8pt;
            color: #374151;
            margin: 4px 0 0 0;
            padding-left: 14px;
        }

        .instructions li {
            padding-bottom: 2px;
        }

        .stamp {
            border: 1.5px dashed #6b7280;
            height: {{ $paper === 'A6' ? '58px' : '74px' }};
            text-align: center;
            color: #6b7280;
            font-size: 7.5pt;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            padding-top: 8px;
        }

        .stamp-note {
            font-size: 7pt;
            color: #9ca3af;
            text-transform: none;
            letter-spacing: 0;
            margin-top: 18px;
        }

        .footer {
            margin-top: 8px;
            border-top: 1px solid #d1d5db;
            padding-top: 5px;
            font-size: 6.8pt;
            color: #6b7280;
        }

        .footer .right {
            text-align: right;
        }
    </style>
</head>
<body>

<div class="header">
    <table>
        <tr>
            <td>
                <div class="university">{{ $university }}</div>
                <div class="platform">{{ $platform }} · Document collection</div>
            </td>
            <td>
                <div class="receipt-no-label">Receipt no.</div>
                <div class="receipt-no">{{ $data['receipt']['code'] }}</div>
                <div class="issued">
                    Issued {{ \Illuminate\Support\Carbon::parse($data['receipt']['issued_at'])->setTimezone($timezone)->format($dateFormat) }}
                </div>
            </td>
        </tr>
    </table>
</div>

<div class="title">Document collection receipt</div>

<table class="blocks">
    <tr>
        <td>
            <div class="block">
                <div class="block-title">Student</div>
                <div class="row"><span class="label">Name</span><br><span class="value">{{ $data['student']['name'] }}</span></div>
                <div class="row"><span class="label">Matricule</span><br><span class="value">{{ $data['student']['matricule'] }}</span></div>
                <div class="row"><span class="label">Programme</span><br><span class="value">{{ $data['student']['programme'] }}</span></div>
                <div class="row"><span class="label">Faculty</span><br>{{ $data['student']['faculty'] }}</div>
            </div>
        </td>
        <td>
            <div class="block">
                <div class="block-title">Document</div>
                <div class="row"><span class="label">Type</span><br><span class="value">{{ $data['document']['type'] }}</span></div>
                <div class="row"><span class="label">Processing</span><br><span class="value">{{ $data['document']['tier'] }}</span></div>
                <div class="row"><span class="label">Ready</span><br><span class="value">{{ $data['document']['ready_at'] ? \Illuminate\Support\Carbon::parse($data['document']['ready_at'])->setTimezone($timezone)->format($dateFormat) : '—' }}</span></div>
            </div>
        </td>
    </tr>
</table>

<table class="payments">
    <thead>
        <tr>
            <th>Payment</th>
            <th>Reference</th>
            <th>Date</th>
            <th class="amount">Amount</th>
        </tr>
    </thead>
    <tbody>
    @forelse ($data['payments'] as $payment)
        <tr>
            <td>{{ ucfirst(str_replace('_', ' ', $payment['type'])) }}</td>
            <td>{{ $payment['reference'] }}</td>
            <td>{{ $payment['paid_at'] ? \Illuminate\Support\Carbon::parse($payment['paid_at'])->setTimezone($timezone)->format($dateFormat) : '—' }}</td>
            <td class="amount">{{ number_format($payment['amount']) }} {{ $payment['currency'] }}</td>
        </tr>
    @empty
        <tr>
            <td colspan="4">No settled payments recorded.</td>
        </tr>
    @endforelse
    </tbody>
</table>

<div class="total">Total paid: {{ number_format($data['total_paid']) }} {{ $data['currency'] }}</div>

<div class="office">
    <div class="label">Collect from</div>
    <div class="name">{{ $data['office']['name'] }}</div>
    @if (! empty($data['office']['instructions']))
        <div class="row">{{ $data['office']['instructions'] }}</div>
    @endif
</div>

<ol class="instructions">
    <li>Bring this receipt and your student ID card to the office above.</li>
    <li>If someone is collecting on your behalf, they must present this receipt together with a photocopy of your student ID card.</li>
    <li>Do not share a photograph of this receipt with anyone who is not collecting your document.</li>
</ol>

<div class="stamp">
    Office stamp
    <div class="stamp-note">Staff verify this receipt number in {{ $platform }} before releasing the document.</div>
</div>

<div class="footer">
    <table>
        <tr>
            <td>
                This receipt authorises collection of the document named above, at the office named above, and only for the student named above.
            </td>
            <td class="right">
                Generated {{ $generatedAt->format($dateFormat) }}
            </td>
        </tr>
    </table>
</div>

</body>
</html>
