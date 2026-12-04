<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Đơn hàng kiêm phiếu xuất kho - {{ $order->code }}</title>
    <style>
        @page {
            margin: 8mm 10mm;
        }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #111;
            line-height: 1.35;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }

        .header {
            margin-bottom: 6px;
        }
        .header td {
            vertical-align: middle;
        }
        .brand {
            width: 25%;
        }
        .logo-img {
            max-width: 65px;
            max-height: 45px;
        }
        .brand-text {
            padding-left: 6px;
        }
        .brand-name {
            font-weight: bold;
            font-size: 14px;
            color: #d97706;
            letter-spacing: 0.5px;
        }
        .brand-sub {
            font-size: 8px;
            color: #555;
            letter-spacing: 1.5px;
        }
        .title {
            text-align: center;
            width: 50%;
        }
        .title h1 {
            margin: 0;
            font-size: 15px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .meta {
            text-align: right;
            width: 25%;
            font-size: 11px;
        }
        .invoice-no {
            font-weight: bold;
        }

        .issue-date {
            text-align: center;
            font-style: italic;
            margin-bottom: 8px;
            font-size: 10px;
        }

        .info {
            margin-bottom: 8px;
            font-size: 11px;
        }
        .info td, .info th {
            padding: 1.5px 0;
            vertical-align: top;
        }
        .info th {
            width: 18%;
            text-align: left;
            font-weight: normal;
        }
        .info td.em {
            font-weight: bold;
        }

        table.items {
            border: 1px solid #333;
            margin-bottom: 6px;
        }
        table.items th, table.items td {
            border: 1px solid #333;
            padding: 3px 4px;
            font-size: 10px;
        }
        table.items th {
            background-color: #f0f0f0;
            text-align: center;
            font-weight: bold;
        }
        table.items td.center { text-align: center; }
        table.items td.right { text-align: right; }
        table.items tr.detail td {
            font-size: 9px;
            color: #555;
            padding-top: 1px;
            padding-bottom: 1px;
        }

        .totals {
            width: 60%;
            margin-left: auto;
            margin-bottom: 6px;
            font-size: 11px;
        }
        .totals td {
            padding: 1.5px 4px;
        }
        .totals td.label {
            text-align: right;
        }
        .totals td.value {
            text-align: right;
            font-weight: bold;
            width: 35%;
        }
        .totals tr.rule td { border-top: 1px solid #333; }
        .totals tr.grand td { font-weight: bold; font-size: 12px; }

        .in-words { margin-top: 4px; font-style: italic; font-size: 10px; }

        .footer { margin-top: 15px; }
        .footer table { width: 100%; border-collapse: collapse; }
        .footer td { width: 20%; text-align: center; vertical-align: top; padding-top: 2px; }
        .footer .role { font-weight: bold; font-size: 10px; }
        .footer .sub { font-style: italic; font-size: 9px; color: #555; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td class="brand">
                <table>
                    <tr>
                        @if($logoPath)
                            <td><img class="logo-img" src="{{ $logoPath }}" alt="Logo"></td>
                        @endif
                        <td class="brand-text">
                            <div class="brand-name">{{ config('brand.name') }}</div>
                        </td>
                    </tr>
                </table>
            </td>
            <td class="title">
                <h1>ĐƠN HÀNG KIÊM PHIẾU XUẤT KHO</h1>
            </td>
            <td class="meta">
                <div class="invoice-no">Mã đơn hàng: {{ $order->code }}</div>
            </td>
        </tr>
    </table>

    <div class="issue-date">Ngày {{ $order->created_at?->format('d') }} Tháng {{ $order->created_at?->format('m') }} Năm {{ $order->created_at?->format('Y') }}</div>

    <table class="info">
        <tr><th>Đơn vị bán hàng:</th><td>{{ $company['name'] }}</td></tr>
        @if(!empty($company['address']))
            <tr><th>Địa chỉ người bán:</th><td>{{ $company['address'] }}</td></tr>
        @endif
        @if(!empty($company['phone']))
            <tr><th>Điện thoại:</th><td>{{ $company['phone'] }}</td></tr>
        @endif
        <tr><th>Họ tên người mua hàng:</th><td class="em">{{ $customerName }}</td></tr>
        @if($coupleName)
            <tr><th>Tên lô hàng:</th><td class="em">{{ $coupleName }}</td></tr>
        @endif
        <tr><th>Địa chỉ người mua:</th><td>{{ $customerAddress ?: '-' }}</td></tr>
        @if(!empty($customerTaxCode))
            <tr><th>Mã số thuế:</th><td class="em">{{ $customerTaxCode }}</td></tr>
        @endif
        <tr><th>Điện thoại:</th><td>{{ $customerPhone ?: '-' }}</td></tr>
        @if($order->notes)
            <tr><th>Diễn giải / Ghi chú:</th><td>{{ $order->notes }}</td></tr>
        @endif
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: {{ $hidePrice ? '8%' : '6%' }};">Stt</th>
                <th style="width: {{ $hidePrice ? '72%' : '45%' }};">Tên hàng</th>
                <th style="width: {{ $hidePrice ? '10%' : '9%' }};">ĐVT</th>
                <th style="width: {{ $hidePrice ? '10%' : '9%' }};">S.L</th>
                @if(! $hidePrice)
                    <th style="width: 15%;">Đơn giá</th>
                    <th style="width: 16%;">Thành tiền</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @php($rowNumber = 0)
            @foreach($lines as $line)
                @php($isDetail = $line['is_detail'] ?? false)
                @if(! $isDetail)
                    @php($rowNumber++)
                @endif
                <tr class="{{ $isDetail ? 'detail' : '' }}">
                    <td class="center">{{ $isDetail ? '' : $rowNumber }}</td>
                    <td>{{ $isDetail ? '↳ ' : '' }}{{ $line['name'] }}</td>
                    <td class="center">{{ $line['unit'] }}</td>
                    <td class="right">{{ number_format($line['quantity'], 2, ',', '.') }}</td>
                    @if(! $hidePrice)
                        <td class="right">{{ number_format($line['unit_price'], 0, ',', '.') }}</td>
                        <td class="right">{{ number_format($line['amount'], 0, ',', '.') }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    @if(! $hidePrice)
        <table class="totals">
            <tr>
                <td class="label">Cộng tiền hàng:</td>
                <td class="value">{{ number_format($subtotal, 0, ',', '.') }}</td>
            </tr>
            @if(($rushSurcharge ?? 0) > 0)
                <tr>
                    <td class="label">Phụ phí đơn gấp (10%):</td>
                    <td class="value">{{ number_format($rushSurcharge, 0, ',', '.') }}</td>
                </tr>
            @endif
            @if($showDiscount)
                <tr>
                    <td class="label">Chiết khấu khách hàng:</td>
                    <td class="value">{{ number_format($discountTotal ?? 0, 0, ',', '.') }}</td>
                </tr>
            @endif
            <tr>
                <td class="label">Thuế suất GTGT: 0 %, Tiền thuế GTGT:</td>
                <td class="value">0</td>
            </tr>
            @if($withPreviousDebt)
                <tr class="rule">
                    <td class="label">Tiền hàng đơn mới:</td>
                    <td class="value">{{ number_format($currentOrderTotal, 0, ',', '.') }}</td>
                </tr>
                <tr>
                    <td class="label">Công nợ cũ:</td>
                    <td class="value">{{ number_format($previousDebt ?? 0, 0, ',', '.') }}</td>
                </tr>
                <tr class="grand">
                    <td class="label">Tổng cộng tiền hàng:</td>
                    <td class="value">{{ number_format($total, 0, ',', '.') }}</td>
                </tr>
            @else
                <tr class="rule grand">
                    <td class="label">Tiền hàng đơn mới:</td>
                    <td class="value">{{ number_format($currentOrderTotal, 0, ',', '.') }}</td>
                </tr>
            @endif
        </table>

        <div class="in-words">Số tiền bằng chữ: {{ $amountInWords }}</div>
    @endif

    <div class="footer">
        <table>
            <tr>
                <td><div class="role">Giám sát</div><div class="sub">(Ký, họ tên)</div></td>
                <td><div class="role">NV G Hàng</div><div class="sub">(Ký, họ tên)</div></td>
                <td><div class="role">Người nhận</div><div class="sub">(Ký, họ tên)</div></td>
                <td><div class="role">Kế toán</div><div class="sub">(Ký, họ tên)</div></td>
                <td><div class="role">NV Quầy</div><div class="sub">(Ký, họ tên)</div></td>
            </tr>
        </table>
    </div>
</body>
</html>
