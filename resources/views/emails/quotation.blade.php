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
        : (($firstItem && $firstItem->discount > 0) ? number_format($firstItem->discount, 0) : ($quotation->discount > 0 ? number_format($quotation->discount, 0) : '0'));
    $serviceCharge = $findVal(['Service Charge']);
    $modelDifference = $findVal(['Model Difference']);
    $transportation = $findVal(['Transportation']);

    $displayDate = \Carbon\Carbon::parse($quotation->quotation_date ?? now())->format('d/m/Y');
    $clientName = strtoupper($quotation->customer_name ?? '');
    $clientPhone = $quotation->customer_phone ?? ($quotation->lead?->phone ?? '');
    $grandTotal = number_format($quotation->grand_total, 0);

    $markFile = public_path('image/da-mark.png');
    $hasMark = file_exists($markFile);
    $wordmarkFile = public_path('image/da-wordmark.png');
    $hasWordmark = file_exists($wordmarkFile);
    $watermarkFile = public_path('image/da-mark-watermark.png');
    $hasWatermark = file_exists($watermarkFile);
    $logoFile = public_path('image/logo.png');
    $hasLogo = file_exists($logoFile);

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
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Official Quotation {{ $quotation->quotation_number }} - Defence Autolink</title>
    <style>
        html, body {
            margin: 0 !important;
            padding: 0 !important;
            height: 100% !important;
            width: 100% !important;
            background-color: #f1f5f9;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }
        * {
            box-sizing: border-box;
        }
        table, td {
            border-collapse: collapse !important;
        }
        .email-wrapper {
            width: 100%;
            background-color: #f1f5f9;
            padding: 24px 12px;
        }
        .email-container {
            max-width: 660px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid #cbd5e1;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.08);
        }
        .email-header {
            background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 60%, #2563eb 100%);
            padding: 26px 24px;
            color: #ffffff;
            text-align: center;
        }
        .logo-badge {
            display: inline-block;
            background: #ffffff;
            color: #1e3a8a;
            font-weight: 900;
            font-size: 18px;
            padding: 6px 14px;
            border-radius: 8px;
            letter-spacing: 1px;
            margin-bottom: 10px;
        }
        .header-title {
            margin: 0 0 4px 0;
            font-size: 22px;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #ffffff;
        }
        .header-subtitle {
            margin: 0;
            font-size: 12.5px;
            color: #cbd5e1;
            letter-spacing: 0.3px;
        }
        .email-body {
            padding: 26px 24px;
        }
        .greeting {
            font-size: 16px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 12px;
        }
        .intro-text {
            font-size: 14px;
            line-height: 1.6;
            color: #334155;
            margin-bottom: 20px;
        }

        /* Vehicle Highlight Banner */
        .vehicle-highlight-card {
            background: #f8fafc;
            border: 1.5px solid #2563eb;
            border-radius: 10px;
            padding: 16px 18px;
            margin-bottom: 22px;
        }
        .vh-title {
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1px;
            color: #2563eb;
            text-transform: uppercase;
            margin-bottom: 8px;
        }
        .vh-car-name {
            font-size: 18px;
            font-weight: 800;
            color: #0f172a;
            margin-bottom: 4px;
        }
        .vh-model-spec {
            font-size: 13.5px;
            font-weight: 600;
            color: #475569;
            margin-bottom: 12px;
        }
        .vh-meta-table {
            width: 100%;
            border-top: 1px solid #e2e8f0;
            padding-top: 10px;
            margin-top: 10px;
        }
        .vh-meta-td {
            font-size: 12.5px;
            color: #64748b;
            padding: 3px 0;
        }
        .vh-meta-val {
            font-weight: 700;
            color: #0f172a;
        }

        /* Dealership Card Table (1:1 replica of Defence Autolink Quotation Card) */
        .quote-card-container {
            border: 2px solid #334155;
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 22px;
            background: #ffffff;
        }
        .card-top-bar {
            background: #f1f5f9;
            padding: 12px 16px;
            border-bottom: 2px solid #334155;
        }
        .top-table {
            width: 100%;
        }
        .top-left {
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
        }
        .top-badge {
            text-align: center;
        }
        .badge-box {
            display: inline-block;
            border: 1.5px solid #0f172a;
            color: #b91c1c;
            font-weight: 800;
            font-size: 11.5px;
            padding: 2px 14px;
            letter-spacing: 1px;
        }
        .top-right {
            text-align: right;
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
        }

        .breakdown-table {
            width: 100%;
            border-collapse: collapse;
        }
        .breakdown-table th {
            background-color: #94a3b8;
            color: #0f172a;
            font-size: 12px;
            font-weight: 800;
            padding: 9px 12px;
            border: 1px solid #334155;
            text-transform: uppercase;
        }
        .breakdown-table td {
            padding: 8px 12px;
            font-size: 12px;
            border: 1px solid #334155;
            font-weight: 600;
            color: #0f172a;
        }
        .col-left {
            width: 55%;
            text-align: left;
        }
        .col-right {
            width: 45%;
            text-align: center;
        }
        .row-total-bar td {
            background-color: #fef3c7;
            padding: 11px 12px;
        }
        .total-title {
            color: #92400e;
            font-weight: 800;
            font-size: 13px;
        }
        .total-amount {
            color: #b91c1c;
            font-weight: 900;
            font-size: 15px;
            text-align: center;
        }

        /* Attached PDF Callout Box */
        .pdf-alert-box {
            background-color: #ecfdf5;
            border: 1.5px dashed #059669;
            border-radius: 8px;
            padding: 14px 16px;
            margin-bottom: 22px;
        }
        .pdf-alert-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #065f46;
            margin-bottom: 4px;
        }
        .pdf-alert-desc {
            font-size: 12px;
            color: #047857;
            line-height: 1.45;
            margin: 0;
        }

        /* Executive Contact Box */
        .exec-box {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 14px 16px;
            margin-bottom: 18px;
        }
        .exec-title {
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.8px;
            color: #64748b;
            text-transform: uppercase;
            margin-bottom: 6px;
        }
        .exec-name {
            font-size: 14px;
            font-weight: 700;
            color: #0f172a;
        }
        .exec-phone {
            font-size: 13px;
            color: #2563eb;
            font-weight: 600;
            margin-top: 2px;
        }

        /* Email Footer */
        .email-footer {
            background-color: #0f172a;
            padding: 22px 20px;
            color: #94a3b8;
            font-size: 12px;
            text-align: center;
            line-height: 1.5;
        }
        .footer-company {
            color: #ffffff;
            font-weight: 800;
            font-size: 14px;
            letter-spacing: 1px;
            margin-bottom: 4px;
        }
        .footer-address {
            color: #cbd5e1;
            font-size: 11.5px;
            margin-bottom: 6px;
        }
        .footer-disclaimer {
            font-size: 10px;
            color: #64748b;
            margin-top: 10px;
            border-top: 1px solid #1e293b;
            padding-top: 10px;
        }

        @media only screen and (max-width: 600px) {
            .email-wrapper {
                padding: 8px 4px !important;
            }
            .email-header {
                padding: 20px 14px !important;
            }
            .email-body {
                padding: 18px 14px !important;
            }
            .vh-car-name {
                font-size: 16px !important;
            }
            .breakdown-table th, .breakdown-table td {
                padding: 7px 8px !important;
                font-size: 11px !important;
            }
        }
    </style>
</head>
<body>
    <div class="email-wrapper">
        <div class="email-container">
            <!-- Official Letterhead Header (SS 1 Format) -->
            <div style="background: #ffffff; padding: 20px 24px 12px 24px; border-bottom: 1.5px solid #475569;">
                <table style="width: 100%; border-collapse: collapse;">
                    <tr>
                        <td style="width: 36%; vertical-align: middle; text-align: left;">
                            @if($hasMark && isset($message))
                                <img src="{{ $message->embed($markFile) }}" alt="Defence Autolink Logo" style="height: 76px; width: auto; max-width: 100%; display: block;">
                            @elseif($hasMark)
                                <img src="{{ asset('image/da-mark.png') }}" alt="Defence Autolink Logo" style="height: 76px; width: auto; max-width: 100%; display: block;">
                            @elseif($hasLogo && isset($message))
                                <img src="{{ $message->embed($logoFile) }}" alt="Defence Autolink Logo" style="height: 76px; width: auto; display: block;">
                            @endif
                        </td>
                        <td style="width: 64%; vertical-align: middle; text-align: right;">
                            @if($hasWordmark && isset($message))
                                <img src="{{ $message->embed($wordmarkFile) }}" alt="Defence Autolink" style="height: 70px; width: auto; max-width: 100%; display: inline-block;">
                            @elseif($hasWordmark)
                                <img src="{{ asset('image/da-wordmark.png') }}" alt="Defence Autolink" style="height: 70px; width: auto; max-width: 100%; display: inline-block;">
                            @else
                                <div style="font-size: 18px; font-weight: 800; color: #0f172a;">DEFENCE AUTOLINK</div>
                            @endif
                        </td>
                    </tr>
                </table>
                <div style="text-align: center; font-size: 11.5px; color: #0f172a; line-height: 1.45; margin-top: 10px;">
                    <div><strong>Head Office :</strong> D/601, 6th Floor, SG Business Hub, Nr. Gota Flyover, S. G. Highway, Gota, Ahmedabad-380060.</div>
                    <div><strong>E-mail :</strong> defenceautolink@gmail.com</div>
                </div>
            </div>

            <!-- Body Content -->
            <div class="email-body">
                <div class="greeting">Dear {{ $quotation->customer_name }},</div>
                <p class="intro-text">
                    Greetings from <strong>Defence Autolink</strong>! Thank you for inquiring with us. We are pleased to provide you with the official vehicle quotation for your requested car: <strong>{{ $carName }} ({{ $modelSpec }})</strong>.
                    Please find the complete quotation card breakdown below and download the attached official PDF for your records, bank finance, and booking procedures.
                </p>

                <!-- Vehicle Highlight Snapshot Card -->
                <div class="vehicle-highlight-card">
                    <div class="vh-title">SELECTED VEHICLE DETAILS</div>
                    <div class="vh-car-name">{{ strtoupper($carName) }}</div>
                    <div class="vh-model-spec">Model & Variant: <strong>{{ strtoupper($modelSpec) }}</strong> &bull; Fuel: <strong>{{ strtoupper($variantFuel) }}</strong></div>
                    
                    <table class="vh-meta-table">
                        <tr>
                            <td class="vh-meta-td" style="width: 50%;">
                                Quotation Ref: <span class="vh-meta-val">{{ $quotation->quotation_number }}</span>
                            </td>
                            <td class="vh-meta-td" style="width: 50%; text-align: right;">
                                Date: <span class="vh-meta-val">{{ $displayDate }}</span>
                            </td>
                        </tr>
                        <tr>
                            <td class="vh-meta-td" style="width: 50%;">
                                Dealership: <span class="vh-meta-val">Defence Autolink</span>
                            </td>
                            <td class="vh-meta-td" style="width: 50%; text-align: right;">
                                Net Estimate: <span class="vh-meta-val" style="color: #b91c1c; font-size: 13.5px;">₹ {{ $grandTotal }}/-</span>
                            </td>
                        </tr>
                    </table>
                </div>

                @php
                    $watermarkSrc = $hasWatermark
                        ? (isset($message) ? $message->embed($watermarkFile) : asset('image/da-mark-watermark.png'))
                        : '';
                @endphp
                <div style="{{ $watermarkSrc ? "background-image: url('{$watermarkSrc}'); background-repeat: no-repeat; background-position: center 55%; background-size: 400px auto;" : '' }}">
                <!-- Official Defence Autolink Card Layout Table -->
                <div class="quote-card-container" style="background: transparent;">
                    <div class="card-top-bar">
                        <table class="top-table">
                            <tr>
                                <td class="top-left" style="width: 38%; text-align: left;">
                                    @if($clientName)
                                        <div>CLIENT: <span style="color: #2563eb;">{{ $clientName }}</span></div>
                                    @endif
                                    @if($clientPhone)
                                        <div style="font-size: 11px; color: #0f172a; margin-top: 2px;">MOBILE: {{ $clientPhone }}</div>
                                    @endif
                                </td>
                                <td class="top-badge" style="width: 24%;">
                                    <span class="badge-box">QUOTATION</span>
                                </td>
                                <td class="top-right" style="width: 38%; text-align: right;">
                                    DATE : {{ $displayDate }}
                                </td>
                            </tr>
                        </table>
                    </div>

                    <table class="breakdown-table">
                        <thead>
                            <tr>
                                <th class="col-left">CAR: {{ strtoupper($carName) }}</th>
                                <th class="col-right">MODEL: {{ strtoupper($modelSpec) }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>CSD PRICE</td>
                                <td class="col-right" style="font-weight: 700;">{{ $csdPrice }}</td>
                            </tr>
                            @foreach ($rtoRows as $rtoRow)
                                <tr>
                                    <td>{{ $rtoRow['label'] }}</td>
                                    <td class="col-right">{{ $rtoRow['val'] }}</td>
                                </tr>
                            @endforeach
                            <tr>
                                <td>INSURANCE</td>
                                <td class="col-right">{{ $insurance }}</td>
                            </tr>
                            <tr>
                                <td>ACCESSORIES</td>
                                <td class="col-right" style="font-weight: 700;">{{ $accessories }}</td>
                            </tr>
                            <tr>
                                <td>AMC</td>
                                <td class="col-right">{{ $amc }}</td>
                            </tr>
                            <tr>
                                <td>MS REWARDS</td>
                                <td class="col-right">{{ $msReward }}</td>
                            </tr>
                            <tr>
                                <td>SERVICE CHARGE</td>
                                <td class="col-right">{{ $serviceCharge }}</td>
                            </tr>
                            <tr>
                                <td>MODEL DIFFERENCE</td>
                                <td class="col-right">{{ $modelDifference }}</td>
                            </tr>
                            <tr>
                                <td>TRANSPORTATION</td>
                                <td class="col-right">{{ $transportation }}</td>
                            </tr>
                            <tr class="row-total-bar">
                                <td class="total-title">ON ROAD</td>
                                <td class="total-amount">₹ {{ $grandTotal }}/-</td>
                            </tr>
                            <tr>
                                <td colspan="2" style="background-color: rgba(255, 247, 237, 0.72); color: #b91c1c; font-weight: 800; text-align: center; padding: 8px 12px; font-size: 12px;">
                                    Price applicable at the time of delivery
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Terms & Conditions -->
                <div style="background-color: transparent; border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; font-size: 11.5px; line-height: 1.55; color: #0f172a;">
                    <div style="font-weight: 800; font-size: 12.5px; margin-bottom: 6px; color: #0f172a;">Terms &amp; Conditions:</div>
                    <ol style="margin: 0; padding-left: 18px;">
                        <li>Insurance &amp; Registration charge may change at the time of delivery in case price change of car.</li>
                        <li>Bank loan Quotation and Availability Certificate only issue after booking of car.</li>
                        <li>Manufacturer reserves right to change model, colour, cosmetic parts w/o any prior notice.</li>
                        <li>No interest will be paid on the deposit amount.</li>
                        <li>Price will be applicable at the time of delivery.</li>
                        <li>Subject to Ahmedabad Jurisdiction only.</li>
                        <li style="color: #dc2626; font-weight: 700;">Municipal tax will be extra if applicable in your city.</li>
                    </ol>
                </div>
                </div>

                <!-- Attached PDF Notice Callout -->
                <div class="pdf-alert-box">
                    <div class="pdf-alert-title">&#128206; Official Dealership PDF Card Attached</div>
                    <p class="pdf-alert-desc">
                        A signed and authorized copy of this quotation (<strong>Quotation-{{ $quotation->quotation_number }}.pdf</strong>) has been generated and attached to this email. You can directly view, download, or print it.
                    </p>
                </div>

                @if(!empty($customMessage))
                <div style="background: #f8fafc; border-left: 4px solid #2563eb; padding: 12px 16px; margin-bottom: 20px; font-size: 13px; color: #334155;">
                    <strong>Message from Sales Executive:</strong><br>
                    {{ $customMessage }}
                </div>
                @endif

                <!-- Executive / Contact Person -->
                <div class="exec-box">
                    <div class="exec-title">Sales Executive & Assistance</div>
                    <div class="exec-name">{{ $executiveName }}</div>
                    <div class="exec-phone">Phone / WhatsApp: +91 {{ $executivePhone }}</div>
                    <div style="font-size: 12px; color: #64748b; margin-top: 4px;">
                        Authorized Multi-Brand Dealership Signatory &bull; Defence Autolink
                    </div>
                </div>

                <p style="font-size: 13px; color: #475569; line-height: 1.5; margin-bottom: 0;">
                    Should you require any customization, loan assistance, or test-drive booking, please feel free to reach out to our executive or reply directly to this email.
                </p>
            </div>

            <!-- Official Branches & Contact Footer (SS 1 Bottom Format) -->
            <div style="background-color: #ffffff; border-top: 1.5px solid #475569; padding: 14px 20px; text-align: center; font-size: 11px; line-height: 1.5; color: #0f172a;">
                <div style="font-weight: 800; color: #991b1b; margin-bottom: 2px;">: Branches :</div>
                <div style="font-weight: 700; color: #0f172a;">
                    Ahmedabad - Gandhinagar - Dhrangadhra - Vadodara - Bhavnagar
                </div>
                <div style="margin-top: 4px; font-weight: 600; color: #1e293b;">
                    Website : <a href="https://www.defenceautolink.com" target="_blank" rel="noopener noreferrer" style="color: #2563eb; text-decoration: none;">www.defenceautolink.com</a>
                    &nbsp;&nbsp;|&nbsp;&nbsp;
                    Instagram : <a href="https://instagram.com/defenceautolink" target="_blank" rel="noopener noreferrer" style="color: #dc2626; text-decoration: none;">defenceautolink</a>
                </div>
                <div style="font-size: 10px; color: #64748b; margin-top: 8px; border-top: 1px solid #e2e8f0; padding-top: 8px;">
                    {{ $senderRoleLabel }}: {{ $executiveName }}@if(!empty($executivePhone)) (+91 {{ preg_replace('/^\+?91\s*/', '', (string) $executivePhone) }})@endif &bull; E-mail: defenceautolink@gmail.com
                </div>
            </div>
        </div>
    </div>
</body>
</html>
