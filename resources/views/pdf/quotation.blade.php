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

    // Indian comma formatter (e.g. 788108 -> 7,88,108)
    $formatINR = function ($num) {
        $n = (int) round((float) $num);
        if ($n <= 0) {
            return '0';
        }
        $str = (string) $n;
        if (strlen($str) <= 3) {
            return $str;
        }
        $last3 = substr($str, -3);
        $rest = substr($str, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        return $rest . ',' . $last3;
    };

    // 3. PARAMETER VALUES
    $csdPrice = ($firstItem && $firstItem->unit_price > 0) ? $formatINR($firstItem->unit_price) : '0';

    $findVal = function(array $patterns) use ($quotation, $formatINR) {
        foreach ($patterns as $pattern) {
            $it = $quotation->items->first(function($item) use ($pattern) {
                return stripos($item->item_name ?? '', $pattern) !== false;
            });
            if ($it && $it->unit_price && $it->unit_price > 0) {
                return $formatINR($it->unit_price);
            }
        }
        return '0';
    };

    $hasItem = function(array $patterns) use ($quotation) {
        foreach ($patterns as $pattern) {
            $exists = $quotation->items->contains(function($item) use ($pattern) {
                return stripos($item->item_name ?? '', $pattern) !== false;
            });
            if ($exists) return true;
        }
        return false;
    };

    $gjRto = $findVal(['Gujarat RTO', 'Gujarat State RTO', 'GJ RTO']);
    $bhRto = $findVal(['BH RTO', 'BH Series']);
    $crtm = $findVal(['CRTM']);
    $rtoRows = [];
    if ($hasItem(['Gujarat RTO', 'Gujarat State RTO', 'GJ RTO'])) {
        $rtoRows[] = ['label' => 'GUJARAT RTO', 'val' => $gjRto];
    }
    if ($hasItem(['BH RTO', 'BH Series'])) {
        $rtoRows[] = ['label' => 'BH RTO', 'val' => $bhRto];
    }
    if ($hasItem(['CRTM'])) {
        $rtoRows[] = ['label' => 'CRTM', 'val' => $crtm];
    }
    if (empty($rtoRows)) {
        $rtoRows[] = ['label' => 'GUJARAT RTO', 'val' => $gjRto];
    }
    $insurance = $findVal(['Insurance']);
    $accessories = $findVal(['Accessories']);
    $amc = $findVal(['AMC']);
    $msRewardVal = $findVal(['MS Rewards', 'M.S REWORD']);
    $msReward = $msRewardVal !== '0'
        ? $msRewardVal
        : (($firstItem && $firstItem->discount > 0) ? $formatINR($firstItem->discount) : ($quotation->discount > 0 ? $formatINR($quotation->discount) : '0'));
    $serviceCharge = $findVal(['Service Charge']);
    $modelDifference = $findVal(['Model Difference']);
    $transportation = $findVal(['Transportation']);

    $displayDate = \Carbon\Carbon::parse($quotation->quotation_date ?? now())->format('d/m/Y');
    $clientName = strtoupper($quotation->customer_name ?? '');
    $clientPhone = $quotation->customer_phone ?? ($quotation->lead?->phone ?? '');
    $grandTotal = $formatINR($quotation->grand_total);

    $markDataUri = '';
    $markFile = public_path('image/da-mark.png');
    if (file_exists($markFile)) {
        $markDataUri = 'data:image/png;base64,' . base64_encode(file_get_contents($markFile));
    } elseif (file_exists(public_path('image/logo.png'))) {
        $markDataUri = 'data:image/png;base64,' . base64_encode(file_get_contents(public_path('image/logo.png')));
    }

    $wordmarkDataUri = '';
    $wordmarkFile = public_path('image/da-wordmark.png');
    if (file_exists($wordmarkFile)) {
        $wordmarkDataUri = 'data:image/png;base64,' . base64_encode(file_get_contents($wordmarkFile));
    }

    $creator = $quotation->creator;
    $rawRole = strtolower(trim((string) ($creator->role ?? '')));
    $senderRoleLabel = match ($rawRole) {
        'super admin', 'admin' => 'Admin',
        'sales manager' => 'Sales Manager',
        'sales executive' => 'Sales Executive',
        'backoffice', 'back office' => 'Back Office',
        default => ($creator?->role ?: 'Executive'),
    };
    $executiveName = $creator->name ?? 'Admin User';
    $executivePhone = $creator->phone ?? '';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Quotation {{ $quotation->quotation_number }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm 10mm;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: "DejaVu Sans", sans-serif;
        }
        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 10px;
            color: #1e293b;
            padding: 4px 6px;
            line-height: 1.28;
        }
        .content-wrap {
            position: relative;
            z-index: 1;
        }
        .letterhead-top {
            width: 100%;
            margin-bottom: 10px;
            border-bottom: 1.5px solid #475569;
            padding-bottom: 6px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-left {
            width: 36%;
            vertical-align: middle;
            text-align: left;
        }
        .header-right {
            width: 64%;
            vertical-align: middle;
            text-align: right;
        }
        .letterhead-phone {
            font-size: 12.5px;
            font-weight: 800;
            color: #1e293b;
            margin-top: 3px;
            letter-spacing: 0.4px;
        }
        .letterhead-office {
            text-align: center;
            font-size: 9px;
            color: #0f172a;
            margin-top: 5px;
            line-height: 1.35;
        }
        .branches-footer {
            width: 100%;
            margin-top: 10px;
            border-top: 1.5px solid #475569;
            padding-top: 6px;
            text-align: center;
            font-size: 8.5px;
            line-height: 1.4;
            color: #0f172a;
        }
        .branch-accent {
            color: #991b1b;
            font-weight: bold;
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
            margin-bottom: 12px;
            border: 2px solid #334155;
        }
        .sheet-table th {
            background-color: #94a3b8;
            color: #0f172a;
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            padding: 7px 10px;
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
            padding: 5px 10px;
            font-size: 10px;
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
            font-size: 11px;
            padding: 7px 10px;
        }
        .row-total td.total-label {
            color: #92400e;
        }
        .row-total td.total-val {
            color: #b91c1c;
            font-size: 12.5px;
            text-align: center;
        }

        .footer-table {
            width: 100%;
            margin-top: 12px;
            border-top: 1px solid #cbd5e1;
            padding-top: 8px;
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
    @if($markDataUri)
        <img
            src="{{ $markDataUri }}"
            alt=""
            style="position: fixed; top: 165px; left: 50%; margin-left: -140px; width: 280px; opacity: 0.08; z-index: 0;"
        >
    @endif
    <div class="content-wrap">
    <!-- Official Letterhead Header (SS 1 Top Format) -->
    <div class="letterhead-top">
        <table class="header-table">
            <tr>
                <td class="header-left">
                    @if($markDataUri)
                        <img src="{{ $markDataUri }}" alt="Defence Autolink Logo" style="height: 68px; width: auto; max-width: 100%;">
                    @else
                        <div style="font-size: 16px; font-weight: 800; color: #1e3a8a;">DEFENCE AUTOLINK</div>
                    @endif
                </td>
                <td class="header-right">
                    @if($wordmarkDataUri)
                        <img src="{{ $wordmarkDataUri }}" alt="Defence Autolink - CSD Multi Brand Car Dealer" style="height: 64px; width: auto; max-width: 100%;">
                    @else
                        <div style="font-size: 18px; font-weight: 800; color: #1e293b;">DEFENCE AUTOLINK</div>
                    @endif
                </td>
            </tr>
        </table>
        <div class="letterhead-office">
            <div><strong>Head Office :</strong> D/601, 6th Floor, SG Business Hub, Nr. Gota Flyover, S. G. Highway, Gota, Ahmedabad-380060.</div>
            <div><strong>E-mail :</strong> defenceautolink@gmail.com</div>
        </div>
    </div>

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

    <!-- Main Dealership Quotation Grid Table -->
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
            @foreach ($rtoRows as $rtoRow)
                <tr>
                    <td>{{ $rtoRow['label'] }}</td>
                    <td class="cell-val">{{ $rtoRow['val'] }}</td>
                </tr>
            @endforeach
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
                <td class="total-val"><span style="font-family: 'DejaVu Sans', sans-serif; font-weight: bold;">&#8377;</span> {{ $grandTotal }}/-</td>
            </tr>
            <tr>
                <td colspan="2" style="background-color: #fff7ed; color: #b91c1c; font-weight: 800; text-align: center; padding: 7px 12px; font-size: 10.5px;">
                    <div>Price applicable at the time of delivery</div>
                    <div style="font-size: 9px; font-weight: 700; color: #7f1d1d; margin-top: 2px;">
                        Note : This Quotation is not valid for Bank Loan Purpose
                    </div>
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
                <strong>{{ $senderRoleLabel }}:</strong> <span class="exec-highlight">{{ $executiveName }}</span><br>
                @if(!empty($executivePhone))
                <span>Contact: +91 {{ preg_replace('/^\+?91\s*/', '', (string) $executivePhone) }}</span>
                @endif
            </td>
            <td class="footer-right">
                <div class="sig-title">For DEFENCE AUTOLINK</div>
                <div class="sig-subtitle">(Authorized Multi-Brand Dealership Signatory)</div>
            </td>
        </tr>
    </table>

    <!-- Official Letterhead Branches & Social Footer (SS 1 Bottom Format) -->
    <div class="branches-footer">
        <div class="branch-accent">: Branches :</div>
        <div style="font-weight: bold; margin-top: 2px;">
            Ahmedabad - Gandhinagar - Dhrangadhra - Vadodara - Bhavnagar
        </div>
        <div style="margin-top: 3px; font-weight: 600;">
            Website : <a href="https://www.defenceautolink.com" style="color: #0f172a; text-decoration: none;">www.defenceautolink.com</a>
            &nbsp;&nbsp;|&nbsp;&nbsp;
            Instagram : <a href="https://instagram.com/defenceautolink" style="color: #0f172a; text-decoration: none;">defenceautolink</a>
        </div>
    </div>
    </div>

</body>
</html>
