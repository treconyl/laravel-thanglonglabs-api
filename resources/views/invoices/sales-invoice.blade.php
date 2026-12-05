<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>Đơn hàng kiêm phiếu xuất kho - {{ $order->code }}</title>
    {{-- dompdf: tables only (no flex/grid), DejaVu Sans is the bundled face with Vietnamese glyphs. --}}
    <style>
        @page {
            margin: 9mm 9mm 12mm;
        }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 8pt;
            color: #111;
            line-height: 1.4;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        td, th {
            padding: 0;
            vertical-align: top;
        }
        .nowrap { white-space: nowrap; }
        .num { text-align: right; white-space: nowrap; }
        .center { text-align: center; }
        .strong { font-weight: bold; }

        /* Label/value pairs: the label column shrinks to its text and never wraps. */
        .kv td { padding: 0.8pt 0; }
        .kv td.k {
            width: 1%;
            white-space: nowrap;
            padding-right: 5pt;
            color: #555;
        }

        .header { margin-bottom: 7pt; }
        .brand td { vertical-align: middle; }
        .logo { height: 26pt; margin-right: 5pt; }
        .brand-name {
            font-size: 11pt;
            font-weight: bold;
            color: #b45309;
            white-space: nowrap;
        }
        .seller { margin-top: 4pt; font-size: 7.5pt; }
        .doc { text-align: right; }
        .doc-title {
            font-size: 11.5pt;
            font-weight: bold;
            line-height: 1.25;
            margin-bottom: 4pt;
        }
        .doc-meta { white-space: nowrap; }

        .buyer {
            border-top: 1pt solid #111;
            margin-bottom: 8pt;
        }
        .buyer tr:first-child td { padding-top: 5pt; }
        .kv td.col-right { padding-left: 12pt; }

        /* Repeats on every page so a loose continuation page still names its order. */
        .page-footer {
            position: fixed;
            bottom: -7mm;
            left: 0;
            right: 0;
            font-size: 6.5pt;
            color: #555;
        }
        .page-number:after { content: "Trang " counter(page); }

        table.items { margin-bottom: 6pt; }
        table.items thead { display: table-header-group; }
        table.items tr { page-break-inside: avoid; }
        table.items th {
            font-size: 7.5pt;
            font-weight: bold;
            text-align: left;
            padding: 3.5pt 3pt;
            border-top: 1pt solid #111;
            border-bottom: 0.75pt solid #111;
            white-space: nowrap;
        }
        table.items th.num, table.items th.center { text-align: right; }
        table.items th.center { text-align: center; }
        table.items td { padding: 3pt 3pt; }
        table.items tr.main td { border-top: 0.5pt solid #c8c8c8; }
        table.items tr.detail td {
            font-size: 7pt;
            color: #444;
            padding-top: 0;
        }
        table.items tbody tr:first-child td { border-top: none; }
        table.items tfoot td { border-top: 0.75pt solid #111; padding: 0; }

        .summary { page-break-inside: avoid; }
        .totals { width: auto; margin-left: auto; }
        .totals td { padding: 1.5pt 0 1.5pt 14pt; }
        .totals td.label { text-align: right; white-space: nowrap; }
        .totals td.value { text-align: right; white-space: nowrap; font-weight: bold; min-width: 62pt; }
        .totals tr.rule td { border-top: 0.5pt solid #c8c8c8; padding-top: 3pt; }
        .totals tr.grand td {
            border-top: 1pt solid #111;
            padding-top: 3.5pt;
            font-size: 9.5pt;
            font-weight: bold;
        }
        .in-words { margin-top: 6pt; }
        .in-words em { font-weight: bold; }

        .signatures { margin-top: 12pt; page-break-inside: avoid; }
        .signatures td { width: 20%; text-align: center; height: 62pt; }
        .signatures .role { font-weight: bold; white-space: nowrap; }
        .signatures .sub { font-size: 6.5pt; font-style: italic; color: #555; }
    </style>
</head>
<body>
    @php
        // Whole quantities print as integers ("5"), fractional ones keep two decimals ("1,50").
        $formatQuantity = fn ($quantity) => number_format((float) $quantity, floor((float) $quantity) == (float) $quantity ? 0 : 2, ',', '.');
        $formatMoney = fn ($amount) => number_format((float) $amount, 0, ',', '.');
    @endphp

    <table class="page-footer">
        <tr>
            <td>Mã đơn hàng: {{ $order->code }}</td>
            <td class="page-number" style="text-align: right;"></td>
        </tr>
    </table>

    <table class="header">
        <tr>
            <td style="width: 58%;">
                <table class="brand" style="width: auto;">
                    <tr>
                        @if($logoPath)
                            <td><img class="logo" src="{{ $logoPath }}" alt="Logo"></td>
                        @endif
                        <td class="brand-name">{{ config('brand.name') }}</td>
                    </tr>
                </table>
                <table class="kv seller">
                    @if(!empty($company['name']))
                        <tr><td class="k">Đơn vị bán hàng:</td><td class="strong">{{ $company['name'] }}</td></tr>
                    @endif
                    @if(!empty($company['address']))
                        <tr><td class="k">Địa chỉ người bán:</td><td>{{ $company['address'] }}</td></tr>
                    @endif
                    @if(!empty($company['phone']))
                        <tr><td class="k">Điện thoại:</td><td>{{ $company['phone'] }}</td></tr>
                    @endif
                </table>
            </td>
            <td class="doc" style="width: 42%;">
                <div class="doc-title">ĐƠN HÀNG KIÊM<br>PHIẾU XUẤT KHO</div>
                <div class="doc-meta">Mã đơn hàng: <span class="strong">{{ $order->code }}</span></div>
                <div class="doc-meta">Ngày {{ $order->created_at?->format('d') }} tháng {{ $order->created_at?->format('m') }} năm {{ $order->created_at?->format('Y') }}</div>
            </td>
        </tr>
    </table>

    @php
        // Short fields pair up in two columns; long ones (address, notes) span the full width.
        // Empty optional fields are dropped so no bare label is ever printed.
        $buyerLeft = array_values(array_filter([
            ['Họ tên người mua hàng:', $customerName, true],
            ['Tên lô hàng:', $coupleName, true],
        ], fn ($field) => ! empty($field[1])));
        $buyerRight = array_values(array_filter([
            ['Mã số thuế:', $customerTaxCode, true],
            ['Điện thoại:', $customerPhone, false],
        ], fn ($field) => ! empty($field[1])));
        $buyerWide = array_values(array_filter([
            ['Địa chỉ người mua:', $customerAddress],
            ['Diễn giải / Ghi chú:', $order->notes],
        ], fn ($field) => ! empty($field[1])));
    @endphp
    <table class="kv buyer">
        @for($i = 0; $i < max(count($buyerLeft), count($buyerRight)); $i++)
            <tr>
                @if(isset($buyerLeft[$i]))
                    <td class="k">{{ $buyerLeft[$i][0] }}</td>
                    <td class="{{ $buyerLeft[$i][2] ? 'strong' : '' }}" style="width: 52%;">{{ $buyerLeft[$i][1] }}</td>
                @else
                    <td class="k"></td><td style="width: 52%;"></td>
                @endif
                @if(isset($buyerRight[$i]))
                    <td class="k col-right">{{ $buyerRight[$i][0] }}</td>
                    <td class="{{ $buyerRight[$i][2] ? 'strong' : '' }}">{{ $buyerRight[$i][1] }}</td>
                @else
                    <td class="k col-right"></td><td></td>
                @endif
            </tr>
        @endfor
        @foreach($buyerWide as [$label, $value])
            <tr><td class="k">{{ $label }}</td><td colspan="3">{{ $value }}</td></tr>
        @endforeach
    </table>

    <table class="items">
        <thead>
            <tr>
                <th class="center" style="width: 6%;">Stt</th>
                <th>Tên hàng</th>
                <th class="center" style="width: 9%;">ĐVT</th>
                <th class="num" style="width: 8%;">S.L</th>
                @if(! $hidePrice)
                    <th class="num" style="width: 14%;">Đơn giá</th>
                    <th class="num" style="width: 16%;">Thành tiền</th>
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
                <tr class="{{ $isDetail ? 'detail' : 'main' }}">
                    <td class="center">{{ $isDetail ? '' : $rowNumber }}</td>
                    <td>{{ $isDetail ? '↳ ' : '' }}{{ $line['name'] }}</td>
                    <td class="center">{{ $line['unit'] }}</td>
                    <td class="num">{{ $formatQuantity($line['quantity']) }}</td>
                    @if(! $hidePrice)
                        <td class="num">{{ $formatMoney($line['unit_price']) }}</td>
                        <td class="num">{{ $formatMoney($line['amount']) }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr><td colspan="{{ $hidePrice ? 4 : 6 }}"></td></tr>
        </tfoot>
    </table>

    @if(! $hidePrice)
        <div class="summary">
            <table class="totals">
                <tr>
                    <td class="label">Cộng tiền hàng:</td>
                    <td class="value">{{ $formatMoney($subtotal) }}</td>
                </tr>
                @if(($rushSurcharge ?? 0) > 0)
                    <tr>
                        <td class="label">Phụ phí đơn gấp (10%):</td>
                        <td class="value">{{ $formatMoney($rushSurcharge) }}</td>
                    </tr>
                @endif
                @if($showDiscount)
                    <tr>
                        <td class="label">Chiết khấu khách hàng:</td>
                        <td class="value">{{ $formatMoney($discountTotal ?? 0) }}</td>
                    </tr>
                @endif
                <tr>
                    <td class="label">Thuế suất GTGT: 0 %, Tiền thuế GTGT:</td>
                    <td class="value">0</td>
                </tr>
                @if($withPreviousDebt)
                    <tr class="rule">
                        <td class="label">Tiền hàng đơn mới:</td>
                        <td class="value">{{ $formatMoney($currentOrderTotal) }}</td>
                    </tr>
                    <tr>
                        <td class="label">Công nợ cũ:</td>
                        <td class="value">{{ $formatMoney($previousDebt ?? 0) }}</td>
                    </tr>
                    <tr class="grand">
                        <td class="label">Tổng cộng tiền hàng:</td>
                        <td class="value">{{ $formatMoney($total) }}</td>
                    </tr>
                @else
                    <tr class="grand">
                        <td class="label">Tiền hàng đơn mới:</td>
                        <td class="value">{{ $formatMoney($currentOrderTotal) }}</td>
                    </tr>
                @endif
            </table>

            <div class="in-words">Số tiền bằng chữ: <em>{{ $amountInWords }}</em></div>
        </div>
    @endif

    <table class="signatures">
        <tr>
            <td><div class="role">Giám sát</div><div class="sub">(Ký, họ tên)</div></td>
            <td><div class="role">NV G Hàng</div><div class="sub">(Ký, họ tên)</div></td>
            <td><div class="role">Người nhận</div><div class="sub">(Ký, họ tên)</div></td>
            <td><div class="role">Kế toán</div><div class="sub">(Ký, họ tên)</div></td>
            <td><div class="role">NV Quầy</div><div class="sub">(Ký, họ tên)</div></td>
        </tr>
    </table>
</body>
</html>
