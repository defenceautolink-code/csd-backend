@php
    $firstItem = $quotation->items->first();
    
    // 1. CAR and MODEL
    $carName = '';
    $modelSpec = '';
    if ($firstItem && str_contains($firstItem->item_name, '–')) {
        $parts = explode('–', $firstItem->item_name);
        $carName = trim($parts[0] ?? '');
        $modelSpec = trim($parts[1] ?? '');
    } elseif ($firstItem && str_contains($firstItem->item_name, '-')) {
        $parts = explode('-', $firstItem->item_name);
        $carName = trim($parts[0] ?? '');
        $modelSpec = trim($parts[1] ?? '');
    } elseif ($quotation->subject) {
        $cleanSubj = trim(preg_replace('/^Official Vehicle Quotation\s*[–-]?\s*/i', '', $quotation->subject));
        if (preg_match('/^(.*?)\s*\((.*?)\)$/', $cleanSubj, $matches)) {
            $carName = trim($matches[1]);
            $modelSpec = trim($matches[2]);
        } else {
            $carName = $cleanSubj;
            $modelSpec = 'STANDARD';
        }
    }
    if (empty($carName)) {
        $carName = 'MARUTI SUZUKI BREZZA';
    }
    if (empty($modelSpec)) {
        $modelSpec = 'ZXI DUAL TONE';
    }

    // 2. FUEL / VARIANT
    $variantFuel = 'PETROL';
    if ($firstItem && $firstItem->description && stripos($firstItem->description, 'Fuel / Variant Type:') !== false) {
        $variantFuel = trim(preg_replace('/.*Fuel \/ Variant Type:\s*/i', '', $firstItem->description)) ?: 'PETROL';
    }

    // 3. PARAMETER VALUES
    $csdPrice = ($firstItem && $firstItem->unit_price > 0) ? number_format($firstItem->unit_price, 0) : '0';

    $findVal = function(array $patterns) use ($quotation) {
        foreach ($patterns as $pattern) {
            $it = $quotation->items->first(function($item) use ($pattern) {
                return stripos($item->item_name ?? '', $pattern) !== false;
            });
            if ($it && $it->unit_price && $it->unit_price > 0) {
                return number_format($it->unit_price, 0);
            }
        }
        return '0';
    };

    $gjRto = $findVal(['Gujarat RTO', 'Gujarat State RTO', 'GJ RTO']);
    $bhRto = $findVal(['BH RTO', 'BH Series']);
    $crtm = $findVal(['CRTM']);
    $insurance = $findVal(['Insurance']);
    $accessories = $findVal(['Accessories']);
    $amc = $findVal(['AMC']);
    $msRewardVal = $findVal(['MS Rewards', 'M.S REWORD']);
    $msReward = $msRewardVal !== '0'
        ? $msRewardVal
        : (($firstItem && $firstItem->discount > 0) ? number_format($firstItem->discount, 0) : ($quotation->discount > 0 ? number_format($quotation->discount, 0) : '0'));
    $serviceCharge = $findVal(['Service Charge']);
    $modelDifference = $findVal(['Model Difference']);
    $transportation = $findVal(['Transportation']);

    $displayDate = \Carbon\Carbon::parse($quotation->quotation_date ?? now())->format('d/m/Y');
    $clientName = strtoupper($quotation->customer_name ?? '');
    $clientPhone = $quotation->customer_phone ?? ($quotation->lead?->phone ?? '');
    $grandTotal = number_format($quotation->grand_total, 0);

    $logoDataUri = '';
    $logoFile = public_path('image/logo.png');
    if (file_exists($logoFile)) {
        $logoDataUri = 'data:image/png;base64,' . base64_encode(file_get_contents($logoFile));
    }

    $executiveName = $quotation->creator->name ?? 'Admin User';
    $executivePhone = $quotation->creator->phone ?? '98000 11111';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Quotation {{ $quotation->quotation_number }}</title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
        }
        body {
            font-size: 11px;
            color: #1e293b;
            padding: 25px 32px;
            line-height: 1.35;
        }
        .content-wrap {
            position: relative;
            z-index: 1;
        }
        .header-table {
            width: 100%;
            margin-bottom: 14px;
            border-bottom: 2px solid #334155;
            padding-bottom: 12px;
        }
        .header-left {
            width: 35%;
            vertical-align: middle;
        }
        .logo-box {
            display: inline-block;
            vertical-align: middle;
            width: 48px;
            height: 48px;
            background-color: #1e3a8a;
            color: #ffffff;
            font-weight: 800;
            font-size: 20px;
            text-align: center;
            line-height: 48px;
            border-radius: 6px;
        }
        .logo-text {
            display: inline-block;
            vertical-align: middle;
            margin-left: 8px;
        }
        .logo-text-navy {
            font-size: 16px;
            font-weight: 800;
            color: #1e3a8a;
            line-height: 1.1;
            letter-spacing: 0.5px;
        }
        .logo-text-blue {
            font-size: 16px;
            font-weight: 800;
            color: #2563eb;
            line-height: 1.1;
            letter-spacing: 0.5px;
        }
        .header-right {
            width: 65%;
            vertical-align: middle;
            text-align: center;
        }
        .dealership-title {
            font-size: 24px;
            font-weight: 800;
            color: #b91c1c;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            margin-bottom: 4px;
        }
        .address-box {
            background-color: #e2e8f0;
            border-radius: 4px;
            padding: 5px 12px;
            font-size: 9.5px;
            font-weight: bold;
            color: #1e293b;
            line-height: 1.35;
            display: inline-block;
            width: 90%;
        }

        .meta-table {
            width: 100%;
            margin-top: 10px;
            margin-bottom: 12px;
        }
        .meta-left {
            width: 38%;
            font-weight: bold;
            font-size: 10.5px;
            color: #0f172a;
            vertical-align: middle;
            text-align: left;
            line-height: 1.4;
        }
        .meta-center {
            width: 24%;
            text-align: center;
            vertical-align: middle;
        }
        .quote-badge {
            border: 2px solid #0f172a;
            color: #b91c1c;
            font-weight: bold;
            font-size: 12px;
            padding: 3px 16px;
            display: inline-block;
            letter-spacing: 1px;
        }
        .meta-right {
            width: 38%;
            text-align: right;
            font-weight: bold;
            font-size: 11px;
            color: #0f172a;
            vertical-align: middle;
        }
        .client-name {
            color: #2563eb;
            text-transform: uppercase;
        }

        .sheet-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
            border: 2px solid #334155;
        }
        .sheet-table th {
            background-color: #94a3b8;
            color: #0f172a;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            padding: 9px 12px;
            border: 1px solid #334155;
        }
        .sheet-table th.th-left {
            width: 55%;
            text-align: left;
        }
        .sheet-table th.th-right {
            width: 45%;
            text-align: center;
        }
        .sheet-table td {
            padding: 7px 12px;
            font-size: 10.5px;
            border: 1px solid #334155;
            vertical-align: middle;
            font-weight: 600;
            color: #0f172a;
        }
        .sheet-table td.cell-val {
            text-align: center;
        }
        .sheet-table td.cell-bold {
            font-weight: 700;
        }
        .row-total td {
            background-color: #fef3c7;
            font-weight: 800;
            font-size: 11.5px;
            padding: 9px 12px;
        }
        .row-total td.total-label {
            color: #92400e;
        }
        .row-total td.total-val {
            color: #b91c1c;
            font-size: 13.5px;
            text-align: center;
        }

        .footer-table {
            width: 100%;
            margin-top: 18px;
            border-top: 1px solid #cbd5e1;
            padding-top: 10px;
        }
        .footer-left {
            width: 60%;
            vertical-align: bottom;
            font-size: 9.5px;
            color: #334155;
            line-height: 1.4;
        }
        .exec-highlight {
            color: #2563eb;
            font-weight: bold;
        }
        .footer-note {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 3px;
        }
        .footer-right {
            width: 40%;
            vertical-align: bottom;
            text-align: right;
        }
        .sig-title {
            font-weight: bold;
            color: #0f172a;
            font-size: 10.5px;
        }
        .sig-subtitle {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 2px;
        }
    </style>
</head>
<body>
    @if($logoDataUri)
        <img
            src="{{ $logoDataUri }}"
            alt=""
            style="position: fixed; top: 32%; left: 50%; margin-left: -240px; width: 480px; opacity: 0.16; z-index: 0;"
        >
    @endif

    <div class="content-wrap">
    <!-- Header Section with Website Logo, Red Heading and Dealership Address -->
    <table class="header-table">
        <tr>
            <td class="header-left">
                @if($logoDataUri)
                    <img src="{{ $logoDataUri }}" alt="Defence Autolink Logo" style="height: 110px; width: auto; max-width: 100%;">
                @else
                    <div class="logo-text-navy">DEFENCE AUTOLINK</div>
                @endif
            </td>
            <td class="header-right">
                <div class="dealership-title">DEFENCE AUTOLINK</div>
                <div class="address-box">
                    D-601, S G BUSINESS HUB, S G HIGHWAY,
                    <br>
                    Ahmedabad, Gujarat - 382470
                </div>
            </td>
        </tr>
    </table>

    <!-- Meta Details Row: Client + Mobile (Left), QUOTATION Badge (Center) & Date (Right) -->
    <table class="meta-table">
        <tr>
            <td class="meta-left">
                @if($clientName)
                    <div>CLIENT: <span class="client-name">{{ $clientName }}</span></div>
                @endif
                @if($clientPhone)
                    <div style="font-size: 10px; color: #0f172a; margin-top: 2px;">MOBILE: {{ $clientPhone }}</div>
                @endif
            </td>
            <td class="meta-center">
                <div class="quote-badge">QUOTATION</div>
            </td>
            <td class="meta-right">
                DATE : {{ $displayDate }}
            </td>
        </tr>
    </table>

    <!-- Main Dealership Quotation Grid Table (Exact Card Match) -->
    <table class="sheet-table">
        <thead>
            <tr>
                <th class="th-left">
                    CAR: {{ strtoupper($carName) }}
                </th>
                <th class="th-right">
                    MODEL: {{ strtoupper($modelSpec) }}
                </th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>CSD PRICE</td>
                <td class="cell-val cell-bold">{{ $csdPrice }}</td>
            </tr>
            <tr>
                <td>GUJARAT RTO</td>
                <td class="cell-val">{{ $gjRto }}</td>
            </tr>
            <tr>
                <td>BH RTO</td>
                <td class="cell-val">{{ $bhRto }}</td>
            </tr>
            <tr>
                <td>CRTM</td>
                <td class="cell-val">{{ $crtm }}</td>
            </tr>
            <tr>
                <td>INSURANCE</td>
                <td class="cell-val">{{ $insurance }}</td>
            </tr>
            <tr>
                <td>ACCESSORIES</td>
                <td class="cell-val cell-bold">{{ $accessories }}</td>
            </tr>
            <tr>
                <td>AMC</td>
                <td class="cell-val">{{ $amc }}</td>
            </tr>
            <tr>
                <td>MS REWARDS</td>
                <td class="cell-val">{{ $msReward }}</td>
            </tr>
            <tr>
                <td>SERVICE CHARGE</td>
                <td class="cell-val">{{ $serviceCharge }}</td>
            </tr>
            <tr>
                <td>MODEL DIFFERENCE</td>
                <td class="cell-val">{{ $modelDifference }}</td>
            </tr>
            <tr>
                <td>TRANSPORTATION</td>
                <td class="cell-val">{{ $transportation }}</td>
            </tr>
            <tr class="row-total">
                <td class="total-label">ON ROAD</td>
                <td class="total-val">₹ {{ $grandTotal }}/-</td>
            </tr>
            <tr>
                <td colspan="2" style="background-color: #fff7ed; color: #b91c1c; font-weight: 800; text-align: center; padding: 7px 12px; font-size: 10.5px;">
                    Price applicable at the time of delivery
                </td>
            </tr>
        </tbody>
    </table>

    <!-- Terms & Conditions -->
    <div style="border: 1px solid #cbd5e1; border-radius: 4px; padding: 8px 12px; margin-bottom: 12px; font-size: 9.5px; line-height: 1.45; color: #0f172a;">
        <div style="font-weight: bold; font-size: 10px; margin-bottom: 3px;">Terms &amp; Conditions:</div>
        <ol style="margin: 0; padding-left: 16px;">
            <li>Insurance &amp; Registration charge may change at the time of delivery in case price change of car.</li>
            <li>Bank loan Quotation and Availability Certificate only issue after booking of car.</li>
            <li>Manufacturer reserves right to change model, colour, cosmetic parts w/o any prior notice.</li>
            <li>No interest will be paid on the deposit amount.</li>
            <li>Price will be applicable at the time of delivery.</li>
            <li>Subject to Ahmedabad Jurisdiction only.</li>
            <li style="color: #dc2626; font-weight: bold;">Municipal tax will be extra if applicable in your city.</li>
        </ol>
    </div>

    <!-- Footer & Signatures -->
    <table class="footer-table">
        <tr>
            <td class="footer-left">
                <strong>Executive:</strong> <span class="exec-highlight">{{ $executiveName }}</span><br>
                <span>Contact: +91 {{ $executivePhone }}</span>
            </td>
            <td class="footer-right">
                <div class="sig-title">For DEFENCE AUTOLINK</div>
                <div class="sig-subtitle">(Authorized Multi-Brand Dealership Signatory)</div>
            </td>
        </tr>
    </table>
    </div>

</body>
</html>
