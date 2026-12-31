<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Models\DiscountApproval;
use App\Models\InstallmentInvoice;
use App\Models\Insurance;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadStatus;
use App\Models\Quotation;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DealController extends Controller
{
    /**
     * Display a listing of deals with comprehensive filters and role scoping
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = Deal::with([
                'lead:id,name,phone,email,city,state,brand_name,model_variant,status_name,assigned_to,assigned_user_name',
                'quotation:id,quotation_number,grand_total,subtotal,status',
                'quotation.items',
                'brand:id,name',
                'salesExecutive:id,name,email,role',
                'latestDiscountApproval',
                'payments' => function ($q) {
                    $q->select('id', 'deal_id', 'receipt_number', 'payment_type', 'amount', 'payment_date', 'payment_mode', 'invoice_no', 'transaction_reference', 'bank_name', 'cheque_date', 'cheque_status', 'received_by', 'status', 'approval_stage', 'approval_action_note', 'notes', 'recorded_by', 'recorded_by_name', 'verified_by', 'verified_by_name', 'verified_at')
                      ->orderBy('payment_date', 'desc')
                      ->orderBy('id', 'desc');
                },
            ]);

            // Trash vs Active view
            $viewMode = strtolower((string) ($request->input('view') ?? $request->input('record_view') ?? 'active'));
            if ($viewMode === 'trash' || $request->boolean('trash')) {
                $query->onlyTrashed();
            }

            // Sales Executive & Sales Manager team role scoping
            $this->applyUserOrLeadScope($query, $user, ['sales_executive_id', 'created_by'], 'lead', false);

            // Search Filter
            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('deal_number', 'like', "%{$search}%")
                      ->orWhere('customer_name', 'like', "%{$search}%")
                      ->orWhere('customer_phone', 'like', "%{$search}%")
                      ->orWhere('customer_email', 'like', "%{$search}%")
                      ->orWhere('model_variant', 'like', "%{$search}%")
                      ->orWhere('vin_chassis_number', 'like', "%{$search}%")
                      ->orWhere('brand_name', 'like', "%{$search}%");
                });
            }

            // Filter by Deal Status (Delivery Stage)
            if ($request->filled('deal_status')) {
                $query->where('deal_status', $request->deal_status);
            }

            // Filter by Discount Approval Status
            if ($request->filled('discount_approval_status')) {
                $query->where('discount_approval_status', $request->discount_approval_status);
            }

            // Filter by Price Revision Approval Status
            if ($request->filled('price_revision_status')) {
                $prs = trim((string) $request->price_revision_status);
                if ($prs === 'pending') {
                    $query->whereIn('price_revision_status', ['manager_pending', 'admin_pending']);
                } else {
                    $query->where('price_revision_status', $prs);
                }
            }

            // Filter by Payment Status (unpaid, partially_paid, paid, refunded)
            $paymentStatus = $request->input('payment_status') ?? $request->input('paymentStatus');
            if (!empty($paymentStatus)) {
                if (is_array($paymentStatus)) {
                    $query->whereIn('payment_status', $paymentStatus);
                } elseif (str_contains($paymentStatus, ',')) {
                    $query->whereIn('payment_status', array_map('trim', explode(',', $paymentStatus)));
                } else {
                    $query->where('payment_status', trim($paymentStatus));
                }
            }

            // Filter by Insurance: e.g. has_insurance = 'No' or 'Yes' (Task 8)
            if ($request->filled('has_insurance') || $request->filled('insurance')) {
                $insVal = strtolower(trim($request->input('has_insurance') ?? $request->input('insurance')));
                if ($insVal === 'no' || $insVal === '0' || $insVal === 'false') {
                    $query->whereDoesntHave('insurances');
                } elseif ($insVal === 'yes' || $insVal === '1' || $insVal === 'true') {
                    $query->whereHas('insurances');
                }
            }

            // Filter by Brand
            if ($request->filled('brand_id')) {
                $query->where('brand_id', $request->brand_id);
            }

            // Filter by Sales Executive
            if ($request->filled('sales_executive_id')) {
                $query->where('sales_executive_id', $request->sales_executive_id);
            }

            // Date range filters
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
            $singleDate = $request->input('date');

            $dateField = $request->input('date_field', 'booking_date');
            if (!in_array($dateField, ['booking_date', 'created_at', 'expected_delivery_date', 'actual_delivery_date'])) {
                $dateField = 'booking_date';
            }

            if (!empty($singleDate)) {
                $query->where(function ($q) use ($dateField, $singleDate) {
                    $q->whereDate($dateField, $singleDate);
                    if ($dateField === 'booking_date') {
                        $q->orWhere(function ($sq) use ($singleDate) {
                            $sq->whereNull('booking_date')->whereDate('created_at', $singleDate);
                        });
                    }
                });
            } else {
                if (!empty($startDate) || !empty($endDate)) {
                    $query->where(function ($q) use ($dateField, $startDate, $endDate) {
                        $q->where(function ($sq) use ($dateField, $startDate, $endDate) {
                            if (!empty($startDate)) $sq->whereDate($dateField, '>=', $startDate);
                            if (!empty($endDate)) $sq->whereDate($dateField, '<=', $endDate);
                        });
                        if ($dateField === 'booking_date') {
                            $q->orWhere(function ($sq) use ($startDate, $endDate) {
                                $sq->whereNull('booking_date');
                                if (!empty($startDate)) $sq->whereDate('created_at', '>=', $startDate);
                                if (!empty($endDate)) $sq->whereDate('created_at', '<=', $endDate);
                            });
                        }
                    });
                }
            }

            // Pagination or Full List
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1;

            if (!$isAll) {
                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->latest('id')->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Deals retrieved successfully',
                    'data' => $paginated->items(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                        'from' => $paginated->firstItem(),
                        'to' => $paginated->lastItem(),
                    ],
                ]);
            }

            $deals = $query->latest('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'Deals retrieved successfully',
                'data' => $deals,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => count($deals),
                    'total' => count($deals),
                    'from' => count($deals) > 0 ? 1 : null,
                    'to' => count($deals),
                ],
                'total' => $deals->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching deals.',
            ], 500);
        }
    }

    /**
     * Get pre-filled deal structure from a Lead (and optional Quotation)
     */
    public function getLeadForDeal($lead_id)
    {
        try {
            $lead = Lead::with(['brand', 'model', 'variant', 'source', 'status', 'assignedUser', 'latestQuotation.items'])->find($lead_id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found',
                ], 404);
            }

            $latestQuotation = $lead->latestQuotation;
            $totalAmount = $latestQuotation ? (float) $latestQuotation->grand_total : 0.0;

            return response()->json([
                'status' => true,
                'message' => 'Lead deal template retrieved successfully',
                'data' => [
                    'lead_id' => $lead->id,
                    'quotation_id' => $latestQuotation?->id,
                    'quotation_number' => $latestQuotation?->quotation_number,
                    'customer_name' => $lead->name,
                    'customer_email' => $lead->email,
                    'customer_phone' => $lead->phone,
                    'customer_city' => $lead->city,
                    'customer_state' => $lead->state,
                    'customer_posting' => $lead->posting,
                    'posting' => $lead->posting,
                    'customer_address' => trim(implode(', ', array_filter([$lead->city, $lead->state]))),
                    'vehicle_segment' => $lead->vehicle_segment ?? '4 Wheeler',
                    'brand_id' => $lead->brand_id,
                    'brand_name' => $lead->brand_name,
                    'model_variant' => $lead->model_variant,
                    'color' => '',
                    'total_amount' => $totalAmount,
                    'discount_amount' => 0.0,
                    'net_amount' => $totalAmount,
                    'booking_date' => now()->format('Y-m-d'),
                    'expected_delivery_date' => now()->addDays(14)->format('Y-m-d'),
                    'sales_executive_id' => $lead->assigned_to,
                    'sales_executive_name' => $lead->assigned_user_name,
                    'payment_terms' => $latestQuotation?->payment_terms ?? 'Booking token advance on order, balance payment before vehicle registration and delivery.',
                    'delivery_terms' => $latestQuotation?->delivery_terms ?? 'Subject to vehicle allocation, PDI clearance, and full payment receipt.',
                    'notes' => "Converted from Lead #{$lead->id} (" . ($lead->name) . ")",
                    'insurance' => 'Yes',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@getLeadForDeal error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while getting lead details.',
            ], 500);
        }
    }

    /**
     * Convert a Lead into a Deal (with optional Quotation and initial token advance payment)
     */
    public function convertLead(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);

            $validated = $request->validate([
                'lead_id' => 'required|exists:leads,id',
                'quotation_id' => 'required|exists:quotations,id',
                'total_amount' => 'required|numeric|min:0',
                'price_breakdown' => 'nullable|array',
                'discount_amount' => 'nullable|numeric|min:0',
                'cash_discount' => 'nullable|numeric|min:0',
                'accessories_discount' => 'nullable',
                'other_discount' => 'nullable|numeric|min:0',
                'color' => 'nullable|string|max:100',
                'vin_chassis_number' => 'nullable|string|max:100',
                'engine_number' => 'nullable|string|max:100',
                'registration_number' => 'nullable|string|max:100',
                'booking_date' => 'nullable|date',
                'expected_delivery_date' => 'nullable|date',
                'deal_status' => 'nullable|string|max:50',
                'payment_terms' => 'nullable|string',
                'delivery_terms' => 'nullable|string',
                'notes' => 'nullable|string',
                'sales_executive_id' => 'nullable|exists:users,id',
                'sales_executive_name' => 'nullable|string|max:150',
                'received_by' => 'nullable|string|max:255',
                'transaction_reference' => 'nullable|string|max:150',
                'reference' => 'nullable|string|max:150',
                'utr' => 'nullable|string|max:150',
                'transaction_no' => 'nullable|string|max:150',
                'reference_no' => 'nullable|string|max:150',
                'bank_name' => 'nullable|string|max:100',
                'bank' => 'nullable|string|max:100',

                // Optional Customer details overrides
                'customer_name' => 'nullable|string|max:255',
                'customer_email' => 'nullable|email|max:255',
                'customer_phone' => 'nullable|string|max:50',
                'customer_city' => 'nullable|string|max:100',
                'customer_state' => 'nullable|string|max:100',
                'customer_address' => 'nullable|string',

                // Optional Vehicle & Brand details
                'vehicle_segment' => 'nullable|string|max:50',
                'brand_id' => 'nullable',
                'brand_name' => 'nullable|string|max:100',
                'model_variant' => 'nullable|string|max:255',

                // Optional Insurance flag & details ('Yes' to create insurance record)
                'has_insurance' => 'nullable',
                'insurance' => 'nullable',
                'insurance_company' => 'nullable|string|max:150',
                'policy_number' => 'nullable|string|max:100',
                'insurance_type' => 'nullable|string|max:50',
                'policy_start_date' => 'nullable|date',
                'policy_expiry_date' => 'nullable|date',
                'reminder_days_before' => 'nullable|integer|min:1',
                'reminder_date' => 'nullable|date',
                'vehicle_number' => 'nullable|string|max:100',
                'insurance_premium' => 'nullable|numeric|min:0',
                'premium_amount' => 'nullable|numeric|min:0',
                'insurance_amount' => 'nullable|numeric|min:0',
                'idv_amount' => 'nullable|numeric|min:0',
                'insurance_notes' => 'nullable|string',

                // Optional Initial Payment details
                'initial_payment' => 'nullable|array',
                'initial_payment.amount' => 'nullable|numeric|min:1',
                'initial_payment.payment_type' => 'nullable|string',
                'initial_payment.payment_mode' => 'nullable|string',
                'initial_payment.payment_date' => 'nullable|date',
                'initial_payment.transaction_reference' => 'nullable|string|max:150',
                'initial_payment.reference' => 'nullable|string|max:150',
                'initial_payment.utr' => 'nullable|string|max:150',
                'initial_payment.transaction_no' => 'nullable|string|max:150',
                'initial_payment.reference_no' => 'nullable|string|max:150',
                'initial_payment.reference_number' => 'nullable|string|max:150',
                'initial_payment.bank_name' => 'nullable|string|max:100',
                'initial_payment.bank' => 'nullable|string|max:100',
                'initial_payment.received_by' => 'nullable|string|max:255',
                'initial_payment.notes' => 'nullable|string',
                'initial_payment.auto_clear' => 'nullable|boolean',
                'initial_payment.invoice_no' => 'nullable|string|max:100|unique:deal_payments,invoice_no',
                'invoice_no' => 'nullable|string|max:100|unique:deal_payments,invoice_no',
            ]);

            $quotationRecord = DB::table('quotations')->where('id', $validated['quotation_id'])->first();
            if ($quotationRecord && !empty($quotationRecord->lead_id) && (int) $quotationRecord->lead_id !== (int) $validated['lead_id']) {
                return response()->json([
                    'status' => false,
                    'message' => 'Selected quotation does not belong to this lead.',
                ], 422);
            }

            return DB::transaction(function () use ($validated, $user, $request) {
                $lead = Lead::findOrFail($validated['lead_id']);

                $totalAmount = (float) $validated['total_amount'];
                $cashDiscount = (float) ($validated['cash_discount'] ?? 0);
                $accessoriesDiscount = Deal::normalizeAccessoriesDiscount(
                    $validated['accessories_discount'] ?? $request->input('accessories_discount') ?? '0'
                );
                $accNumeric = Deal::accessoriesNumericValue($accessoriesDiscount);
                $hasAccValue = Deal::hasAccessoriesDiscount($accessoriesDiscount);
                $otherDiscount = (float) ($validated['other_discount'] ?? 0);
                $sumThreeDiscounts = round($cashDiscount + $accNumeric + $otherDiscount, 2);
                if ($sumThreeDiscounts > 0) {
                    $discountAmount = $sumThreeDiscounts;
                } else {
                    $discountAmount = (float) ($validated['discount_amount'] ?? 0);
                    if ($discountAmount > 0) {
                        $otherDiscount = $discountAmount;
                    }
                }
                $hasAnyDiscount = ($discountAmount > 0) || $hasAccValue;
                $isSuperAdminActor = $this->isSuperAdminRole($user);
                $requiresDiscountApproval = $hasAnyDiscount && !$isSuperAdminActor;
                $autoApproveDiscount = $hasAnyDiscount && $isSuperAdminActor;
                $netAmount = max(0.0, $totalAmount - $discountAmount);

                // Resolve Brand ID safely (validate against brands table to prevent 1452 foreign key error)
                $brandId = $validated['brand_id'] ?? $request->input('brand_id') ?? $lead->brand_id;
                $brandName = $validated['brand_name'] ?? $request->input('brand_name') ?? $lead->brand_name;

                if (!empty($brandId)) {
                    $brandExists = DB::table('brands')->where('id', $brandId)->exists();
                    if (!$brandExists) {
                        // If provided brand_id does not exist, try finding brand by name or set to null
                        if (!empty($brandName)) {
                            $foundBrand = DB::table('brands')->where('name', $brandName)->first();
                            $brandId = $foundBrand?->id;
                        } else {
                            $brandId = null;
                        }
                    }
                } elseif (!empty($brandName)) {
                    $foundBrand = DB::table('brands')->where('name', $brandName)->first();
                    $brandId = $foundBrand?->id;
                } else {
                    $brandId = null;
                }

                // Resolve Quotation ID safely
                $quotationId = $validated['quotation_id'];

                // Resolve Sales Executive ID safely
                $salesExecId = $validated['sales_executive_id'] ?? $request->input('sales_executive_id') ?? $lead->assigned_to ?? $user?->id;
                if ($salesExecId && !DB::table('users')->where('id', $salesExecId)->exists()) {
                    $salesExecId = ($user?->id && DB::table('users')->where('id', $user->id)->exists()) ? $user->id : null;
                }
                $salesExecName = $validated['sales_executive_name'] ?? $request->input('sales_executive_name') ?? $lead->assigned_user_name ?? $user?->name;

                // Resolve Creator ID safely
                $creatorId = $user?->id;
                if ($creatorId && !DB::table('users')->where('id', $creatorId)->exists()) {
                    $creatorId = null;
                }

                $customerName = $validated['customer_name'] ?? $request->input('customer_name') ?? $lead->name;
                $customerEmail = $validated['customer_email'] ?? $request->input('customer_email') ?? $lead->email;
                $customerPhone = $validated['customer_phone'] ?? $request->input('customer_phone') ?? $lead->phone;
                $customerCity = $validated['customer_city'] ?? $request->input('customer_city') ?? $lead->city;
                $customerState = $validated['customer_state'] ?? $request->input('customer_state') ?? $lead->state;
                $customerAddress = $validated['customer_address'] ?? $request->input('customer_address') ?? trim(implode(', ', array_filter([$customerCity, $customerState])));
                $vehicleSegment = $validated['vehicle_segment'] ?? $request->input('vehicle_segment') ?? $lead->vehicle_segment ?? '4 Wheeler';
                $modelVariant = $validated['model_variant'] ?? $request->input('model_variant') ?? $lead->model_variant;

                // Create Deal record
                $deal = Deal::create([
                    'deal_number' => Deal::generateDealNumber(),
                    'lead_id' => $lead->id,
                    'quotation_id' => $quotationId,
                    'customer_name' => $customerName,
                    'customer_email' => $customerEmail,
                    'customer_phone' => $customerPhone,
                    'customer_city' => $customerCity,
                    'customer_state' => $customerState,
                    'customer_address' => $customerAddress,
                    'vehicle_segment' => $vehicleSegment,
                    'brand_id' => $brandId,
                    'brand_name' => $brandName,
                    'model_variant' => $modelVariant,
                    'color' => $validated['color'] ?? $request->input('color') ?? null,
                    'vin_chassis_number' => $validated['vin_chassis_number'] ?? $request->input('vin_chassis_number') ?? null,
                    'engine_number' => $validated['engine_number'] ?? $request->input('engine_number') ?? null,
                    'registration_number' => $validated['registration_number'] ?? $request->input('registration_number') ?? null,
                    'total_amount' => $totalAmount,
                    'price_breakdown' => Deal::normalizePriceBreakdown($validated['price_breakdown'] ?? $request->input('price_breakdown')),
                    'price_revision_status' => 'none',
                    'discount_amount' => $discountAmount,
                    'cash_discount' => $cashDiscount,
                    'accessories_discount' => $accessoriesDiscount,
                    'other_discount' => $otherDiscount,
                    'discount_approval_status' => $autoApproveDiscount ? 'approved' : ($requiresDiscountApproval ? 'pending' : 'none'),
                    'net_amount' => $netAmount,
                    'total_paid' => 0.0,
                    'balance_due' => $netAmount,
                    'payment_status' => 'unpaid',
                    'deal_status' => $validated['deal_status'] ?? 'booking_confirmed',
                    'booking_date' => $validated['booking_date'] ?? now()->format('Y-m-d'),
                    'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                    'sales_executive_id' => $salesExecId,
                    'sales_executive_name' => $salesExecName,
                    'created_by' => $creatorId,
                    'payment_terms' => $validated['payment_terms'] ?? null,
                    'delivery_terms' => $validated['delivery_terms'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                ]);

                // Always create Insurance record on deal conversion (insurance is always included)
                $insuranceInput = $validated['insurance'] ?? $request->input('insurance');
                $shouldCreateInsurance = true;

                if ($insuranceInput !== null) {
                    if (is_string($insuranceInput)) {
                        $cleaned = strtolower(trim($insuranceInput));
                        $shouldCreateInsurance = !in_array($cleaned, ['no', 'n', 'false', '0']);
                    } elseif (is_bool($insuranceInput)) {
                        $shouldCreateInsurance = $insuranceInput;
                    } elseif (is_numeric($insuranceInput)) {
                        $shouldCreateInsurance = (int) $insuranceInput !== 0;
                    } elseif (is_array($insuranceInput)) {
                        $status = $insuranceInput['status'] ?? $insuranceInput['insurance'] ?? null;
                        if (is_string($status)) {
                            $shouldCreateInsurance = !in_array(strtolower(trim($status)), ['no', 'n', 'false', '0']);
                        } elseif ($status !== null) {
                            $shouldCreateInsurance = (bool) $status;
                        }
                    }
                }

                if ($shouldCreateInsurance) {
                    $insDetails = is_array($insuranceInput) ? $insuranceInput : [];

                    $rawStartDate = $validated['policy_start_date'] 
                        ?? $request->input('policy_start_date') 
                        ?? ($insDetails['policy_start_date'] ?? null);
                    $delivDate = !empty($rawStartDate) ? $rawStartDate : (
                        $deal->actual_delivery_date 
                        ?? $deal->expected_delivery_date 
                        ?? $deal->booking_date 
                        ?? now()->format('Y-m-d')
                    );

                    $rawExpiryDate = $validated['policy_expiry_date'] 
                        ?? $request->input('policy_expiry_date') 
                        ?? ($insDetails['policy_expiry_date'] ?? null);
                    $expiryDate = !empty($rawExpiryDate) ? $rawExpiryDate : (
                        \Illuminate\Support\Carbon::parse($delivDate)->addDays(365)->format('Y-m-d')
                    );

                    $rawReminderDays = $validated['reminder_days_before'] 
                        ?? $request->input('reminder_days_before') 
                        ?? ($insDetails['reminder_days_before'] ?? null);
                    $reminderDays = !empty($rawReminderDays) ? (int) $rawReminderDays : null;

                    $rawReminderDate = $validated['reminder_date'] 
                        ?? $request->input('reminder_date') 
                        ?? ($insDetails['reminder_date'] ?? null);
                    $reminderDate = !empty($rawReminderDate) ? $rawReminderDate : (
                        $reminderDays ? \Illuminate\Support\Carbon::parse($expiryDate)->subDays($reminderDays)->format('Y-m-d') : null
                    );

                    $insuranceCompany = $validated['insurance_company'] 
                        ?? $request->input('insurance_company') 
                        ?? ($insDetails['insurance_company'] ?? null);
                    $insuranceCompany = !empty(trim((string)$insuranceCompany)) ? trim((string)$insuranceCompany) : null;

                    $policyNumber = $validated['policy_number'] 
                        ?? $request->input('policy_number') 
                        ?? ($insDetails['policy_number'] ?? null);
                    $policyNumber = !empty(trim((string)$policyNumber)) ? trim((string)$policyNumber) : null;

                    $rawInsuranceType = $validated['insurance_type'] 
                        ?? $request->input('insurance_type') 
                        ?? ($insDetails['insurance_type'] ?? null);
                    $insuranceType = !empty(trim((string)$rawInsuranceType)) ? trim((string)$rawInsuranceType) : null;

                    $vehicleNumber = $validated['vehicle_number'] 
                        ?? $request->input('vehicle_number') 
                        ?? ($insDetails['vehicle_number'] ?? null)
                        ?? $deal->registration_number;
                    $vehicleNumber = !empty(trim((string)$vehicleNumber)) ? trim((string)$vehicleNumber) : null;

                    $premiumAmount = (float) (
                        $validated['premium_amount'] 
                        ?? $validated['insurance_premium'] 
                        ?? $validated['insurance_amount'] 
                        ?? $request->input('premium_amount') 
                        ?? $request->input('insurance_premium') 
                        ?? $request->input('insurance_amount') 
                        ?? ($insDetails['premium_amount'] ?? 0.00)
                    );

                    $idvAmount = isset($validated['idv_amount']) 
                        ? (float) $validated['idv_amount'] 
                        : ($request->filled('idv_amount') ? (float) $request->input('idv_amount') : null);

                    $insuranceNotes = $validated['insurance_notes'] 
                        ?? $request->input('insurance_notes') 
                        ?? $request->input('insurance_note') 
                        ?? ($insDetails['notes'] ?? null);
                    $insuranceNotes = !empty(trim((string)$insuranceNotes)) ? trim((string)$insuranceNotes) : null;

                    Insurance::create([
                        'deal_id' => $deal->id,
                        'lead_id' => $lead->id,
                        'vehicle_id' => $deal->vehicle_variant_id ?? $lead->vehicle_variant_id ?? null,
                        'customer_id' => $lead->id,
                        'customer_name' => $deal->customer_name,
                        'customer_phone' => $deal->customer_phone,
                        'customer_email' => $deal->customer_email,
                        'customer_address' => $deal->customer_city,
                        'vehicle_name' => $deal->model_variant,
                        'vehicle_number' => $vehicleNumber,
                        'registration_number' => $vehicleNumber,
                        'vin_chassis_number' => $deal->vin_chassis_number,
                        'engine_number' => $deal->engine_number,
                        'insurance_company' => $insuranceCompany,
                        'policy_number' => $policyNumber,
                        'insurance_type' => $insuranceType,
                        'policy_start_date' => !empty($rawStartDate) ? $rawStartDate : null,
                        'policy_expiry_date' => !empty($rawExpiryDate) ? $rawExpiryDate : null,
                        'delivery_date' => $delivDate,
                        'start_date' => $delivDate,
                        'expiry_date' => $expiryDate,
                        'next_insurance_date' => $expiryDate,
                        'reminder_days_before' => $reminderDays,
                        'reminder_date' => $reminderDate,
                        'renewal_status' => 'Pending',
                        'premium_amount' => $premiumAmount,
                        'idv_amount' => $idvAmount,
                        'status' => 'active',
                        'notes' => $insuranceNotes,
                        'created_by' => $creatorId,
                        'sales_executive_id' => $deal->sales_executive_id,
                        'sales_executive_name' => $deal->sales_executive_name,
                    ]);
                }

                if ($requiresDiscountApproval) {
                    $accDisplay = Deal::formatAccessoriesDisplay($accessoriesDiscount);
                    $routing = $this->resolveDiscountRouting($user, $salesExecId ? (int) $salesExecId : null);
                    $isManagerStep = $routing['approval_stage'] === 'manager_pending';
                    $pendingNoteTarget = $isManagerStep ? 'Sales Manager approval first (then Admin)' : 'Super Admin approval';

                    DiscountApproval::create([
                        'lead_id' => $lead->id,
                        'deal_id' => $deal->id,
                        'follow_up_id' => null,
                        'requested_by' => $user?->id ?? $salesExecId,
                        'sales_manager_id' => $routing['sales_manager_id'],
                        'discount_amount' => $discountAmount,
                        'cash_discount' => $cashDiscount,
                        'accessories_discount' => $accessoriesDiscount,
                        'other_discount' => $otherDiscount,
                        'proposed_price' => $netAmount,
                        'reason' => "Deal #{$deal->deal_number} Discount Request (Cash: ₹" . number_format($cashDiscount, 0) . ", Accessories: {$accDisplay}, Other: ₹" . number_format($otherDiscount, 0) . ")",
                        'status' => 'pending',
                        'approval_stage' => $routing['approval_stage'],
                    ]);

                    $notifier = app(NotificationService::class);
                    $discDisplay = '₹' . number_format((float) $discountAmount, 0);
                    if ($isManagerStep && !empty($routing['sales_manager_id'])) {
                        $notifier->sendToUser(
                            (int) $routing['sales_manager_id'],
                            'New Discount Approval Request',
                            "Deal #{$deal->deal_number} ({$lead->name}) requests a {$discDisplay} discount. Awaiting your approval.",
                            'discount_requested',
                            'discount_approval',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $lead->id]
                        );
                    } elseif ($isManagerStep) {
                        $notifier->sendToRoles(
                            [UserRole::SALES_MANAGER->value],
                            'New Discount Approval Request',
                            "Deal #{$deal->deal_number} ({$lead->name}) requests a {$discDisplay} discount. Awaiting your approval.",
                            'discount_requested',
                            'discount_approval',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $lead->id],
                            $user?->id ? (int) $user->id : null
                        );
                    } else {
                        $notifier->sendToRoles(
                            [UserRole::SUPER_ADMIN->value],
                            'New Discount Approval Request',
                            "Deal #{$deal->deal_number} ({$lead->name}) requests a {$discDisplay} discount. Awaiting Admin approval.",
                            'discount_requested',
                            'discount_approval',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $lead->id],
                            $user?->id ? (int) $user->id : null
                        );
                    }

                    $bookingDoneStatus = LeadStatus::firstOrCreate(
                        ['name' => 'Booking Done'],
                        ['status' => 'Active']
                    );

                    $lead->status_name = 'Booking Done';
                    $lead->status_id = $bookingDoneStatus->id;
                    $lead->discount_approval_status = 'pending';
                    $lead->requested_discount = $discountAmount;
                    $lead->approved_discount = 0.00;
                    $lead->save();

                    LeadFollowUp::create([
                        'lead_id' => $lead->id,
                        'user_id' => $user?->id ?? $lead->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                        'user_name' => $user?->name ?? 'System',
                        'follow_up_date' => now()->format('Y-m-d'),
                        'follow_up_time' => now()->format('H:i:s'),
                        'type' => 'Deal Converted',
                        'notes' => "Lead converted into Deal #{$deal->deal_number} (Discount approval pending). Total Deal Value: " . number_format($netAmount, 2),
                        'next_follow_up_date' => null,
                        'status' => 'Booking Done',
                    ]);

                    if (!empty($quotationId)) {
                        Quotation::where('id', $quotationId)->update([
                            'status' => 'accepted',
                        ]);
                    }
                } else {
                    // No discount OR direct Super Admin conversion with discount -> immediate Booking Done (auto-approved)
                    $bookingDoneStatus = \App\Models\LeadStatus::firstOrCreate(
                        ['name' => 'Booking Done'],
                        ['status' => 'Active']
                    );
                    $lead->status_name = 'Booking Done';
                    if ($bookingDoneStatus) {
                        $lead->status_id = $bookingDoneStatus->id;
                    }
                    $lead->discount_approval_status = $autoApproveDiscount ? 'approved' : 'none';
                    $lead->requested_discount = $autoApproveDiscount ? $discountAmount : 0.00;
                    $lead->approved_discount = $autoApproveDiscount ? $discountAmount : 0.00;
                    $lead->save();

                    $accDisplay = Deal::formatAccessoriesDisplay($accessoriesDiscount);
                    $discSuffix = $autoApproveDiscount
                        ? " Direct Admin Discount Approved (Cash: ₹" . number_format($cashDiscount, 0) . ", Accessories: {$accDisplay}, Other: ₹" . number_format($otherDiscount, 0) . ")."
                        : "";

                    LeadFollowUp::create([
                        'lead_id' => $lead->id,
                        'user_id' => $user?->id ?? $lead->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                        'user_name' => $user?->name ?? 'System',
                        'follow_up_date' => now()->format('Y-m-d'),
                        'follow_up_time' => now()->format('H:i:s'),
                        'type' => 'Deal Converted',
                        'notes' => "Lead converted into Deal #{$deal->deal_number}.{$discSuffix} Total Deal Value: " . number_format($netAmount, 2),
                        'next_follow_up_date' => null,
                        'status' => 'Booking Done',
                    ]);

                    // If Quotation exists, mark it as accepted
                    if (!empty($quotationId)) {
                        Quotation::where('id', $quotationId)->update([
                            'status' => 'accepted',
                        ]);
                    }
                }

                // Create initial payment receipt if provided
                $initPay = $validated['initial_payment'] ?? $request->input('initial_payment') ?? [];
                $initAmount = (float) ($initPay['amount'] ?? $request->input('initial_payment.amount') ?? $request->input('amount') ?? 0);

                if ($initAmount > 0) {
                    $actorRoleNorm = $user ? strtolower(str_replace([' ', '-'], '_', trim((string) $user->role))) : '';
                    $isSuperAdminActor = in_array($actorRoleNorm, ['admin', 'super_admin'], true);
                    $isAccountantActor = in_array($actorRoleNorm, ['accountant', 'accounts', 'accounts_manager', 'cashier'], true);

                    if ($isSuperAdminActor) {
                        $payApprovalStage = 'approved';
                        $autoClear = true;
                        $payApprovalNote = 'Approved by Super Admin (' . ($user?->name ?: 'Admin') . ')';
                    } elseif ($isAccountantActor) {
                        $payApprovalStage = 'admin_pending';
                        $autoClear = false;
                        $payApprovalNote = 'Submitted by Accountant (' . ($user?->name ?: 'Accountant') . '), pending Super Admin';
                    } else {
                        $payApprovalStage = 'accountant_pending';
                        $autoClear = false;
                        $payApprovalNote = 'Pending Accountant approval';
                    }

                    $transactionRef = $initPay['transaction_reference'] 
                        ?? $initPay['reference'] 
                        ?? $initPay['utr'] 
                        ?? $initPay['transaction_no'] 
                        ?? $initPay['reference_no'] 
                        ?? $initPay['reference_number'] 
                        ?? $request->input('initial_payment.transaction_reference') 
                        ?? $request->input('initial_payment.reference') 
                        ?? $request->input('initial_payment.utr') 
                        ?? $request->input('initial_payment.transaction_no') 
                        ?? $request->input('initial_payment.reference_no') 
                        ?? $request->input('initial_payment.reference_number') 
                        ?? $validated['transaction_reference'] 
                        ?? $validated['reference'] 
                        ?? $validated['utr'] 
                        ?? $validated['transaction_no'] 
                        ?? $validated['reference_no'] 
                        ?? $request->input('transaction_reference') 
                        ?? $request->input('reference') 
                        ?? $request->input('utr') 
                        ?? $request->input('transaction_no') 
                        ?? $request->input('reference_no') 
                        ?? null;

                    $bankName = $initPay['bank_name'] 
                        ?? $initPay['bank'] 
                        ?? $request->input('initial_payment.bank_name') 
                        ?? $request->input('initial_payment.bank') 
                        ?? $validated['bank_name'] 
                        ?? $validated['bank'] 
                        ?? $request->input('bank_name') 
                        ?? $request->input('bank') 
                        ?? null;

                    $receivedBy = $initPay['received_by'] 
                        ?? $request->input('initial_payment.received_by') 
                        ?? $validated['received_by'] 
                        ?? $request->input('received_by') 
                        ?? null;

                    $invoiceNo = $initPay['invoice_no'] 
                        ?? $request->input('initial_payment.invoice_no') 
                        ?? $validated['invoice_no'] 
                        ?? $request->input('invoice_no') 
                        ?? null;
                    $invoiceNo = !empty($invoiceNo) ? trim($invoiceNo) : null;

                    $payment = DealPayment::create([
                        'receipt_number' => DealPayment::generateReceiptNumber(),
                        'deal_id' => $deal->id,
                        'lead_id' => $lead->id,
                        'payment_type' => $initPay['payment_type'] ?? $request->input('initial_payment.payment_type') ?? 'token_advance',
                        'amount' => $initAmount,
                        'payment_date' => $initPay['payment_date'] ?? $request->input('initial_payment.payment_date') ?? now()->format('Y-m-d'),
                        'payment_mode' => $initPay['payment_mode'] ?? $request->input('initial_payment.payment_mode') ?? 'upi',
                        'invoice_no' => $invoiceNo,
                        'transaction_reference' => $transactionRef,
                        'bank_name' => $bankName,
                        'received_by' => $receivedBy,
                        'status' => $autoClear ? 'cleared' : 'pending',
                        'approval_stage' => $payApprovalStage,
                        'approval_action_note' => $payApprovalNote,
                        'notes' => $initPay['notes'] ?? $request->input('initial_payment.notes') ?? 'Initial booking token advance payment',
                        'recorded_by' => $user?->id,
                        'recorded_by_name' => $user?->name,
                        'verified_by' => $autoClear ? $user?->id : null,
                        'verified_by_name' => $autoClear ? $user?->name : null,
                        'verified_at' => $autoClear ? now() : null,
                    ]);

                    $deal->refresh();

                    $payNotifier = app(NotificationService::class);
                    $payAmountDisplay = '₹' . number_format((float) $payment->amount, 0);
                    if ($payApprovalStage === 'accountant_pending') {
                        $payNotifier->sendToRoles(
                            [UserRole::ACCOUNTANT->value],
                            'New Invoice Approval Request',
                            "Advance payment ({$payAmountDisplay}) for Deal #{$deal->deal_number} awaits Accountant approval.",
                            'invoice_requested',
                            'deal_payment',
                            (int) $payment->id,
                            ['payment_id' => $payment->id, 'deal_id' => $deal->id],
                            $user?->id ? (int) $user->id : null
                        );
                    } elseif ($payApprovalStage === 'admin_pending') {
                        $payNotifier->sendToRoles(
                            [UserRole::SUPER_ADMIN->value],
                            'New Invoice Approval Request',
                            "Advance payment ({$payAmountDisplay}) for Deal #{$deal->deal_number} awaits Super Admin approval.",
                            'invoice_requested',
                            'deal_payment',
                            (int) $payment->id,
                            ['payment_id' => $payment->id, 'deal_id' => $deal->id],
                            $user?->id ? (int) $user->id : null
                        );
                    }
                }

                $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments', 'insurances']);

                return response()->json([
                    'status' => true,
                    'message' => $requiresDiscountApproval
                        ? 'Booking created and discount request sent for approval!'
                        : ($autoApproveDiscount
                            ? 'Lead converted to booking with direct Admin discount approved!'
                            : 'Lead converted to booking successfully!'),
                    'requires_discount_approval' => $requiresDiscountApproval,
                    'data' => $deal,
                ], 201);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealController@convertLead error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while converting lead to deal.',
            ], 500);
        }
    }

    /**
     * Store a newly created Deal directly
     */
    public function store(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);

            $validated = $request->validate([
                'lead_id' => 'required|exists:leads,id',
                'quotation_id' => 'required|exists:quotations,id',
                'customer_name' => 'required|string|max:255',
                'customer_phone' => 'required|string|max:50',
                'customer_email' => 'nullable|email|max:255',
                'customer_city' => 'nullable|string|max:100',
                'customer_state' => 'nullable|string|max:100',
                'customer_address' => 'nullable|string',
                'vehicle_segment' => 'nullable|string|max:50',
                'brand_id' => 'nullable|exists:brands,id',
                'brand_name' => 'nullable|string|max:100',
                'model_variant' => 'required|string|max:255',
                'color' => 'nullable|string|max:100',
                'vin_chassis_number' => 'nullable|string|max:100',
                'engine_number' => 'nullable|string|max:100',
                'registration_number' => 'nullable|string|max:100',
                'total_amount' => 'required|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
                'cash_discount' => 'nullable|numeric|min:0',
                'accessories_discount' => 'nullable',
                'other_discount' => 'nullable|numeric|min:0',
                'booking_date' => 'required|date',
                'expected_delivery_date' => 'nullable|date',
                'deal_status' => 'nullable|string|max:50',
                'sales_executive_id' => 'nullable|exists:users,id',
                'sales_executive_name' => 'nullable|string|max:150',
                'payment_terms' => 'nullable|string',
                'delivery_terms' => 'nullable|string',
                'notes' => 'nullable|string',
            ]);

            $totalAmount = (float) $validated['total_amount'];
            $discountAmount = (float) ($validated['discount_amount'] ?? 0);
            $netAmount = max(0.0, $totalAmount - $discountAmount);
            $normalizedAcc = Deal::normalizeAccessoriesDiscount(
                $validated['accessories_discount'] ?? $request->input('accessories_discount') ?? '0'
            );

            $deal = Deal::create(array_merge($validated, [
                'deal_number' => Deal::generateDealNumber(),
                'accessories_discount' => $normalizedAcc,
                'net_amount' => $netAmount,
                'total_paid' => 0.0,
                'balance_due' => $netAmount,
                'payment_status' => 'unpaid',
                'created_by' => $user?->id,
            ]));

            $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments']);

            return response()->json([
                'status' => true,
                'message' => 'Deal created successfully!',
                'data' => $deal,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while creating deal.',
            ], 500);
        }
    }

    /**
     * Display the specified Deal with complete payment history and ledger
     */
    public function show($id)
    {
        try {
            $user = $this->currentAuthUser();
            $deal = Deal::with([
                'lead',
                'quotation.items',
                'brand',
                'salesExecutive',
                'creator',
                'payments.recordedBy:id,name,role',
                'payments.verifiedBy:id,name,role',
            ])->find($id);

            if (!$deal) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deal not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to view this deal.',
                ], 403);
            }

            // Recalculate and ensure consistency
            $deal->recalculateFinancials();

            return response()->json([
                'status' => true,
                'message' => 'Deal details retrieved successfully',
                'data' => $deal,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching deal details.',
            ], 500);
        }
    }

    /**
     * Update the specified Deal
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $this->currentAuthUser($request);
            $deal = Deal::with('lead')->find($id);

            if (!$deal) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deal not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to update this deal.',
                ], 403);
            }

            $validated = $request->validate([
                'customer_name' => 'sometimes|string|max:255',
                'customer_phone' => 'sometimes|string|max:50',
                'customer_email' => 'nullable|email|max:255',
                'customer_city' => 'nullable|string|max:100',
                'customer_state' => 'nullable|string|max:100',
                'customer_address' => 'nullable|string',
                'vehicle_segment' => 'nullable|string|max:50',
                'brand_id' => 'nullable|exists:brands,id',
                'brand_name' => 'nullable|string|max:100',
                'model_variant' => 'sometimes|string|max:255',
                'color' => 'nullable|string|max:100',
                'vin_chassis_number' => 'nullable|string|max:100',
                'engine_number' => 'nullable|string|max:100',
                'registration_number' => 'nullable|string|max:100',
                'total_amount' => 'sometimes|numeric|min:0',
                'price_breakdown' => 'nullable|array',
                'price_revision_reason' => 'nullable|string|max:1000',
                'discount_amount' => 'nullable|numeric|min:0',
                'cash_discount' => 'nullable|numeric|min:0',
                'accessories_discount' => 'nullable',
                'other_discount' => 'nullable|numeric|min:0',
                'booking_date' => 'sometimes|date',
                'expected_delivery_date' => 'nullable|date',
                'actual_delivery_date' => 'nullable|date',
                'deal_status' => 'sometimes|string|max:50',
                'payment_status' => 'sometimes|string|max:50',
                'sales_executive_id' => 'nullable|exists:users,id',
                'sales_executive_name' => 'nullable|string|max:150',
                'payment_terms' => 'nullable|string',
                'delivery_terms' => 'nullable|string',
                'notes' => 'nullable|string',
                'cancellation_reason' => 'nullable|string',
            ]);

            $isSuperAdminActor = $this->isSuperAdminRole($user);

            $hasDiscountInputs = $request->hasAny(['cash_discount', 'accessories_discount', 'other_discount', 'discount_amount']);
            $prevCash = (float) ($deal->cash_discount ?? 0);
            $prevAcc = Deal::normalizeAccessoriesDiscount($deal->accessories_discount ?? '0');
            $prevOther = (float) ($deal->other_discount ?? 0);
            $prevTotalDisc = (float) ($deal->discount_amount ?? 0);
            $prevTotalAmount = (float) ($deal->total_amount ?? 0);
            $prevPriceBreakdown = is_array($deal->price_breakdown) ? $deal->price_breakdown : null;

            $prevDealStatus = strtolower((string) ($deal->deal_status ?? ''));

            $fillData = $validated;
            unset($fillData['total_amount'], $fillData['price_breakdown'], $fillData['price_revision_reason']);
            $deal->fill($fillData);

            // Prevent storing discount states inside delivery stage
            if (in_array($deal->deal_status, ['discount_pending', 'discount_rejected'])) {
                $deal->deal_status = 'booking_confirmed';
            }

            $priceRevisionMessage = null;
            $hasPriceInputs = $request->hasAny(['total_amount', 'price_breakdown']);
            $incomingBreakdown = $request->has('price_breakdown')
                ? Deal::normalizePriceBreakdown($request->input('price_breakdown'))
                : $prevPriceBreakdown;
            $incomingTotalAmount = isset($validated['total_amount'])
                ? (float) $validated['total_amount']
                : ($incomingBreakdown ? (float) array_sum($incomingBreakdown) : $prevTotalAmount);

            $breakdownChanged = $request->has('price_breakdown') && ($incomingBreakdown !== $prevPriceBreakdown);
            $totalAmountChanged = abs($incomingTotalAmount - $prevTotalAmount) > 0.01;
            $priceChanged = $hasPriceInputs && ($breakdownChanged || $totalAmountChanged);

            if ($priceChanged) {
                if ($isSuperAdminActor) {
                    $deal->total_amount = $incomingTotalAmount;
                    if ($incomingBreakdown !== null) {
                        $deal->price_breakdown = $incomingBreakdown;
                    }
                    $deal->pending_price_breakdown = null;
                    $deal->price_revision_status = 'approved';
                    $deal->price_revision_requested_by = $user?->id;
                    $deal->price_revision_reason = $request->input('price_revision_reason') ?: 'Updated directly by Super Admin';
                    $deal->price_revision_action_at = now();

                    ActivityLog::record([
                        'user_id' => $user?->id,
                        'module' => 'Deals',
                        'action' => 'update',
                        'detail' => "Deal #{$deal->deal_number} price updated directly by Super Admin from ₹" . number_format($prevTotalAmount, 0) . " to ₹" . number_format($incomingTotalAmount, 0) . ".",
                        'ip_address' => ActivityLog::getClientIpv4($request),
                    ]);
                } else {
                    $routing = $this->resolveDiscountRouting($user, $deal->sales_executive_id ? (int) $deal->sales_executive_id : null);
                    $deal->pending_price_breakdown = [
                        'breakdown' => $incomingBreakdown,
                        'total_amount' => $incomingTotalAmount,
                        'previous_total_amount' => $prevTotalAmount,
                        'requested_by_name' => $user?->name ?? 'Staff',
                    ];
                    $deal->price_revision_status = $routing['approval_stage'];
                    $deal->price_revision_requested_by = $user?->id;
                    $deal->price_revision_manager_id = $routing['sales_manager_id'];
                    $deal->price_revision_reason = $request->input('price_revision_reason') ?: 'Post-deal price revision requested';
                    $deal->price_revision_action_at = now();

                    $priceRevisionMessage = $routing['approval_stage'] === 'manager_pending'
                        ? 'Deal updated. Price change request sent to Sales Manager for approval.'
                        : 'Deal updated. Price change request sent to Super Admin for approval.';

                    $priceNotifier = app(NotificationService::class);
                    $newPriceDisplay = '₹' . number_format($incomingTotalAmount, 0);
                    if ($routing['approval_stage'] === 'manager_pending' && !empty($routing['sales_manager_id'])) {
                        $priceNotifier->sendToUser(
                            (int) $routing['sales_manager_id'],
                            'New Price Revision Request',
                            "Deal #{$deal->deal_number} requests a price update to {$newPriceDisplay}. Awaiting your approval.",
                            'price_revision_requested',
                            'price_revision',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id]
                        );
                    } elseif ($routing['approval_stage'] === 'manager_pending') {
                        $priceNotifier->sendToRoles(
                            [UserRole::SALES_MANAGER->value],
                            'New Price Revision Request',
                            "Deal #{$deal->deal_number} requests a price update to {$newPriceDisplay}. Awaiting your approval.",
                            'price_revision_requested',
                            'price_revision',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id],
                            $user?->id ? (int) $user->id : null
                        );
                    } else {
                        $priceNotifier->sendToRoles(
                            [UserRole::SUPER_ADMIN->value],
                            'New Price Revision Request',
                            "Deal #{$deal->deal_number} requests a price update to {$newPriceDisplay}. Awaiting Admin approval.",
                            'price_revision_requested',
                            'price_revision',
                            (int) $deal->id,
                            ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id],
                            $user?->id ? (int) $user->id : null
                        );
                    }
                }
            }

            $effectiveTotalForDiscount = (float) $deal->total_amount;

            if ($hasDiscountInputs || $isSuperAdminActor && $priceChanged) {
                $totalAmount = $effectiveTotalForDiscount;

                if ($request->hasAny(['cash_discount', 'accessories_discount', 'other_discount'])) {
                    $cash = (float) ($validated['cash_discount'] ?? $deal->cash_discount ?? 0);
                    $acc = $request->has('accessories_discount')
                        ? Deal::normalizeAccessoriesDiscount($validated['accessories_discount'] ?? $request->input('accessories_discount') ?? '0')
                        : $prevAcc;
                    $accNumeric = Deal::accessoriesNumericValue($acc);
                    $other = (float) ($validated['other_discount'] ?? $deal->other_discount ?? 0);
                    $newDiscount = round($cash + $accNumeric + $other, 2);
                } else {
                    $newDiscount = (float) ($validated['discount_amount'] ?? $deal->discount_amount ?? 0);
                    $cash = $prevCash;
                    $acc = $prevAcc;
                    $accNumeric = Deal::accessoriesNumericValue($acc);
                    $other = $newDiscount > 0 ? max(0.0, $newDiscount - $cash - $accNumeric) : 0.0;
                }

                $hasAccValue = Deal::hasAccessoriesDiscount($acc);

                if ($newDiscount > $totalAmount) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Total discount amount cannot exceed total deal amount.',
                    ], 422);
                }

                $discountChanged = abs($cash - $prevCash) > 0.001
                    || ($acc !== $prevAcc)
                    || abs($other - $prevOther) > 0.001
                    || abs($newDiscount - $prevTotalDisc) > 0.001;

                $curDiscStatus = strtolower((string) ($deal->discount_approval_status ?? 'none'));
                $curDealStatus = strtolower((string) ($deal->deal_status ?? ''));

                if ($discountChanged && $hasDiscountInputs && !$isSuperAdminActor) {
                    if (in_array($curDealStatus, ['delivered', 'cancelled'], true)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Discount cannot be requested after deal is delivered or cancelled.',
                        ], 422);
                    }
                    if (!in_array($curDiscStatus, ['pending', 'none', 'rejected', ''], true)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Discount is already approved and cannot be edited by non-admin.',
                        ], 422);
                    }
                    if (max(0.0, $totalAmount - $newDiscount) < (float) ($deal->total_paid ?? 0)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Net deal amount after discount cannot be less than total paid amount.',
                        ], 422);
                    }
                }

                $deal->cash_discount = $cash;
                $deal->accessories_discount = $acc;
                $deal->other_discount = $other;
                $deal->discount_amount = $newDiscount;
                $deal->net_amount = max(0.0, $totalAmount - $newDiscount);

                if ($discountChanged && $hasDiscountInputs) {
                    DiscountApproval::where('deal_id', $deal->id)
                        ->where('status', 'pending')
                        ->update([
                            'status' => 'rejected',
                            'approval_stage' => 'rejected',
                            'remarks' => $isSuperAdminActor ? 'Superseded by direct Super Admin deal update' : 'Superseded by updated deal discount',
                            'action_at' => now(),
                            'action_by' => $user?->id,
                        ]);

                    if ($newDiscount > 0 || $hasAccValue) {
                        if ($isSuperAdminActor) {
                            $deal->discount_approval_status = 'approved';
                            if (!empty($deal->quotation_id)) {
                                Quotation::where('id', $deal->quotation_id)->update(['status' => 'accepted']);
                            }
                            if ($deal->lead_id && ($lead = Lead::find($deal->lead_id))) {
                                $bookingDoneStatus = LeadStatus::firstOrCreate(['name' => 'Booking Done'], ['status' => 'Active']);
                                $lead->update([
                                    'status_id' => $bookingDoneStatus->id,
                                    'status_name' => 'Booking Done',
                                    'discount_approval_status' => 'approved',
                                    'requested_discount' => $newDiscount,
                                    'approved_discount' => $newDiscount,
                                ]);
                            }
                        } else {
                            $deal->discount_approval_status = 'pending';
                            $accDisplay = Deal::formatAccessoriesDisplay($acc);
                            $routing = $this->resolveDiscountRouting($user, $deal->sales_executive_id ? (int) $deal->sales_executive_id : null);

                            DiscountApproval::create([
                                'lead_id' => $deal->lead_id,
                                'deal_id' => $deal->id,
                                'follow_up_id' => null,
                                'requested_by' => $user?->id ?? $deal->sales_executive_id,
                                'sales_manager_id' => $routing['sales_manager_id'],
                                'discount_amount' => $newDiscount,
                                'cash_discount' => $cash,
                                'accessories_discount' => $acc,
                                'other_discount' => $other,
                                'proposed_price' => $deal->net_amount,
                                'reason' => "Deal #{$deal->deal_number} Discount Updated (Cash: ₹" . number_format($cash, 0) . ", Accessories: {$accDisplay}, Other: ₹" . number_format($other, 0) . ")",
                                'status' => 'pending',
                                'approval_stage' => $routing['approval_stage'],
                            ]);

                            $updNotifier = app(NotificationService::class);
                            $updDiscDisplay = '₹' . number_format((float) $newDiscount, 0);
                            if ($routing['approval_stage'] === 'manager_pending' && !empty($routing['sales_manager_id'])) {
                                $updNotifier->sendToUser(
                                    (int) $routing['sales_manager_id'],
                                    'Discount Update Approval Request',
                                    "Deal #{$deal->deal_number} updated discount to {$updDiscDisplay}. Awaiting your approval.",
                                    'discount_requested',
                                    'discount_approval',
                                    (int) $deal->id,
                                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id]
                                );
                            } elseif ($routing['approval_stage'] === 'manager_pending') {
                                $updNotifier->sendToRoles(
                                    [UserRole::SALES_MANAGER->value],
                                    'Discount Update Approval Request',
                                    "Deal #{$deal->deal_number} updated discount to {$updDiscDisplay}. Awaiting your approval.",
                                    'discount_requested',
                                    'discount_approval',
                                    (int) $deal->id,
                                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id],
                                    $user?->id ? (int) $user->id : null
                                );
                            } else {
                                $updNotifier->sendToRoles(
                                    [UserRole::SUPER_ADMIN->value],
                                    'Discount Update Approval Request',
                                    "Deal #{$deal->deal_number} updated discount to {$updDiscDisplay}. Awaiting Admin approval.",
                                    'discount_requested',
                                    'discount_approval',
                                    (int) $deal->id,
                                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id],
                                    $user?->id ? (int) $user->id : null
                                );
                            }

                            if ($deal->lead_id && ($lead = Lead::find($deal->lead_id))) {
                                $pendingStatus = LeadStatus::firstOrCreate(['name' => 'Discount Pending'], ['status' => 'Active']);
                                $lead->update([
                                    'status_id' => $pendingStatus->id,
                                    'status_name' => 'Discount Pending',
                                    'discount_approval_status' => 'pending',
                                    'requested_discount' => $newDiscount,
                                    'approved_discount' => 0.00,
                                ]);
                            }
                        }
                    } else {
                        $deal->discount_approval_status = 'none';
                        if ($deal->lead_id && ($lead = Lead::find($deal->lead_id))) {
                            $bookingDoneStatus = LeadStatus::firstOrCreate(['name' => 'Booking Done'], ['status' => 'Active']);
                            $lead->update([
                                'status_id' => $bookingDoneStatus->id,
                                'status_name' => 'Booking Done',
                                'discount_approval_status' => 'none',
                                'requested_discount' => 0.00,
                                'approved_discount' => 0.00,
                            ]);
                        }
                    }
                }
            }

            $deal->save();
            $deal->recalculateFinancials();

            $newDealStatus = strtolower((string) ($deal->deal_status ?? ''));
            if ($newDealStatus === 'delivered' && $prevDealStatus !== 'delivered' && $deal->lead_id) {
                $deliveredLeadStatus = LeadStatus::firstOrCreate(
                    ['name' => 'Delivered'],
                    ['status' => 'Active']
                );
                if ($deal->lead) {
                    $deal->lead->update([
                        'status_id' => $deliveredLeadStatus->id,
                        'status_name' => 'Delivered',
                    ]);
                }

                $alreadyDeliveredLogged = LeadFollowUp::where('lead_id', $deal->lead_id)
                    ->where('type', 'System / Delivered')
                    ->where('notes', 'like', "%#{$deal->deal_number}%")
                    ->exists();

                if (!$alreadyDeliveredLogged) {
                    LeadFollowUp::create([
                        'lead_id' => $deal->lead_id,
                        'user_id' => $user?->id ?? $deal->sales_executive_id ?? $deal->lead?->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                        'follow_up_date' => now()->toDateString(),
                        'follow_up_time' => now()->format('h:i A'),
                        'type' => 'System / Delivered',
                        'notes' => "Deal #{$deal->deal_number} marked as Delivered." . ($deal->actual_delivery_date ? " Delivery Date: {$deal->actual_delivery_date}." : ""),
                        'next_follow_up_date' => null,
                        'status' => 'Delivered',
                    ]);
                }
            }

            if (isset($validated['deal_status']) && strtolower($validated['deal_status']) === 'cancelled') {
                $this->deleteLinkedInsurances($deal);
                ActivityLog::record([
                    'user_id' => $user?->id,
                    'module' => 'Deals',
                    'action' => 'delete',
                    'detail' => "Deal #{$deal->deal_number} ({$deal->customer_name}) status updated to Cancelled." . (!empty($validated['cancellation_reason']) ? " Reason: {$validated['cancellation_reason']}" : ""),
                    'ip_address' => ActivityLog::getClientIpv4($request),
                ]);
            }

            $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments', 'latestDiscountApproval']);

            return response()->json([
                'status' => true,
                'message' => $priceRevisionMessage ?? 'Deal updated successfully',
                'data' => $deal,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating deal.',
            ], 500);
        }
    }

    /**
     * Remove the specified Deal from storage
     */
    public function destroy($id)
    {
        try {
            $user = $this->currentAuthUser();
            $deal = Deal::with('lead')->find($id);

            if (!$deal) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deal not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to delete this deal.',
                ], 403);
            }

            $this->deleteLinkedInsurances($deal);
            $deal->delete();

            $user = request()->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'Deals',
                'action' => 'delete',
                'detail' => "Deal #{$deal->deal_number} ({$deal->customer_name}) cancelled / moved to trash.",
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Deal moved to trash successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting deal.',
            ], 500);
        }
    }

    /**
     * Restore a soft-deleted deal from trash
     */
    public function restore($id)
    {
        try {
            $deal = Deal::onlyTrashed()->findOrFail($id);
            $deal->restore();

            if (strtolower((string) $deal->deal_status) !== 'cancelled') {
                Insurance::onlyTrashed()->where('deal_id', $deal->id)->restore();
            }

            return response()->json([
                'status' => true,
                'message' => 'Deal restored successfully!',
                'data' => $deal,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@restore error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while restoring deal.',
            ], 500);
        }
    }

    /**
     * Permanently delete a deal from database
     */
    public function forceDelete($id)
    {
        try {
            $deal = Deal::withTrashed()->findOrFail($id);
            
            // Delete associated payments and insurances
            $this->deleteLinkedInsurances($deal, true);
            $deal->payments()->delete();
            $deal->forceDelete();

            return response()->json([
                'status' => true,
                'message' => "Deal #{$deal->deal_number} permanently deleted",
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@forceDelete error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while permanently deleting deal.',
            ], 500);
        }
    }

    /**
     * Aggregate metrics & KPIs for Deals and Bookings
     */
    public function stats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $dealQuery = Deal::query();
            $paymentQuery = DealPayment::query();

            $this->applyUserOrLeadScope($dealQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);
            if ($this->isSalesManagerRole($user) || $this->isSalesExecutiveRole($user)) {
                $teamIds = $this->getScopedTeamUserIds($user, true);
                $paymentQuery->whereHas('deal', function ($dq) use ($teamIds) {
                    $dq->whereIn('sales_executive_id', !empty($teamIds) ? $teamIds : [-1])
                       ->orWhereIn('created_by', !empty($teamIds) ? $teamIds : [-1]);
                });
            }

            // Optional date range filtering for stats
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
            if (!empty($startDate)) {
                $dealQuery->whereDate('booking_date', '>=', $startDate);
            }
            if (!empty($endDate)) {
                $dealQuery->whereDate('booking_date', '<=', $endDate);
            }

            // Total Active Deals: Exclude cancelled and pending-discount deals (rejected discounts proceed at original price)
            $activeConfirmedDeals = (clone $dealQuery)
                ->where('deal_status', '!=', 'cancelled')
                ->where(function ($q) {
                    $q->whereNull('discount_approval_status')
                      ->orWhere('discount_approval_status', '!=', 'pending');
                });
            $totalDeals = (clone $activeConfirmedDeals)->count();
            $totalGrossValue = (float) (clone $activeConfirmedDeals)->sum('net_amount');
            $totalCollected = (float) (clone $dealQuery)->sum('total_paid');
            $totalPendingBalance = (float) (clone $activeConfirmedDeals)->sum('balance_due');

            $activeBookings = (clone $activeConfirmedDeals)->where('deal_status', '!=', 'delivered')->count();
            $deliveredDeals = (clone $dealQuery)->where('deal_status', 'delivered')->count();
            $fullyPaidDeals = (clone $dealQuery)->where('payment_status', 'paid')->count();
            $pendingPaymentsCount = (clone $paymentQuery)->where('status', 'pending')->count();

            return response()->json([
                'status' => true,
                'message' => 'Deal analytics retrieved successfully',
                'data' => [
                    'total_deals' => $totalDeals,
                    'total_gross_value' => $totalGrossValue,
                    'total_collected' => $totalCollected,
                    'total_pending_balance' => $totalPendingBalance,
                    'active_bookings' => $activeBookings,
                    'delivered_deals' => $deliveredDeals,
                    'fully_paid_deals' => $fullyPaidDeals,
                    'pending_payment_verifications' => $pendingPaymentsCount,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@stats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching deal statistics.',
            ], 500);
        }
    }

    /**
     * Process Money Return / Refund and Cancel Deal
     * Endpoint: POST /api/deals/{id}/refund-cancel
     */
    public function refundAndCancel(Request $request, $id)
    {
        try {
            $user = $this->currentAuthUser($request);

            $validated = $request->validate([
                'refund_amount' => 'required|numeric|min:0',
                'cancellation_fee' => 'nullable|numeric|min:0',
                'payment_mode' => 'required|string',
                'transaction_reference' => 'nullable|string|max:255',
                'bank_name' => 'nullable|string|max:255',
                'reason' => 'nullable|string|max:500',
                'notes' => 'nullable|string|max:1000',
            ]);

            return DB::transaction(function () use ($validated, $user, $request, $id) {
                $deal = Deal::with(['payments', 'lead'])->findOrFail($id);

                if ($deal->deal_status === 'cancelled') {
                    return response()->json([
                        'status' => false,
                        'message' => "Deal #{$deal->deal_number} is already cancelled.",
                    ], 400);
                }

                $refundAmount = (float) $validated['refund_amount'];
                $cancellationFee = 0.0;
                $reason = !empty($validated['reason']) ? $validated['reason'] : 'Customer requested deal cancellation';

                // Total received so far from customer
                $currentPaid = (float) $deal->payments()
                    ->whereNotIn('status', ['rejected', 'bounced'])
                    ->where('payment_type', '!=', 'refund')
                    ->sum('amount');

                if ($refundAmount > $currentPaid) {
                    return response()->json([
                        'status' => false,
                        'message' => "Refund amount (Rs. " . number_format($refundAmount) . ") cannot exceed total paid amount (Rs. " . number_format($currentPaid) . ").",
                    ], 422);
                }

                $receiptNo = DealPayment::generateReceiptNumber();
                $yearMonth = date('Y/m');
                $invNo = "DAL-REF/{$yearMonth}/" . str_pad($deal->id, 4, '0', STR_PAD_LEFT);

                // 1. Record Refund Entry in deal_payments if refundAmount > 0
                $refundPayment = null;
                if ($refundAmount > 0) {
                    $refundPayment = DealPayment::create([
                        'receipt_number' => $receiptNo,
                        'deal_id' => $deal->id,
                        'lead_id' => $deal->lead_id,
                        'payment_type' => 'refund',
                        'amount' => -abs($refundAmount),
                        'payment_date' => now()->toDateString(),
                        'payment_mode' => $validated['payment_mode'],
                        'transaction_reference' => $validated['transaction_reference'] ?: ('REF-' . strtoupper(uniqid())),
                        'bank_name' => $validated['bank_name'] ?: 'HDFC Bank',
                        'status' => 'verified',
                        'notes' => "Deal Cancelled & Money Returned. Refund: Rs. " . number_format($refundAmount) . ($cancellationFee > 0 ? " (Fee Deducted: Rs. " . number_format($cancellationFee) . ")" : "") . ". Reason: " . $reason,
                        'recorded_by' => $user?->id,
                        'recorded_by_name' => $user?->name ?? 'Admin',
                        'verified_by' => $user?->id,
                        'verified_by_name' => $user?->name ?? 'Admin',
                        'verified_at' => now(),
                        'invoice_no' => $invNo,
                    ]);
                }

                // 2. Mark Deal as Cancelled & Update Financials
                $netRetainedPaid = max(0.0, $currentPaid - $refundAmount);
                $deal->deal_status = 'cancelled';
                $deal->total_paid = $netRetainedPaid;
                $deal->balance_due = 0.00;
                $deal->payment_status = ($netRetainedPaid <= 0) ? 'refunded' : 'partially_refunded';

                $cancellationLog = "[CANCELLED & REFUNDED on " . now()->format('d M Y, h:i A') . "] Refund: Rs. " . number_format($refundAmount) . ($cancellationFee > 0 ? ", Fee Deducted: Rs. " . number_format($cancellationFee) : "") . ", Reason: " . $reason;
                $deal->notes = trim(($deal->notes ? $deal->notes . "\n" : "") . $cancellationLog);
                $deal->saveQuietly();

                // 3. Update Connected Lead Status to Lost / Deal Cancelled
                if ($deal->lead) {
                    $lostStatus = LeadStatus::where('name', 'like', '%Lost%')->first();
                    if ($lostStatus) {
                        $deal->lead->status_id = $lostStatus->id;
                        $deal->lead->status_name = $lostStatus->name;
                    } else {
                        $deal->lead->status_name = 'Deal Cancelled';
                    }
                    $deal->lead->saveQuietly();

                    LeadFollowUp::create([
                        'lead_id' => $deal->lead->id,
                        'user_id' => $user?->id,
                        'user_name' => $user?->name ?? 'Admin',
                        'follow_up_date' => now()->toDateString(),
                        'follow_up_time' => now()->format('h:i A'),
                        'type' => 'System / Deal Cancellation',
                        'status' => 'Lost to Competitor / Lost of Lead',
                        'outcome' => 'Lost to Competitor / Lost of Lead',
                        'notes' => $cancellationLog,
                    ]);
                }

                // 4. Delete any linked Insurance records so cancelled deals are removed from insurance tracking
                $this->deleteLinkedInsurances($deal);

                // 5. Update any existing Installment Invoices for this deal to 'Cancelled'
                InstallmentInvoice::where('deal_id', $deal->id)->update([
                    'status' => 'Cancelled',
                ]);

                // 5. If this deal is linked to a CustomerToken, record Credit Note in InstallmentInvoice
                if ($refundAmount > 0) {
                    $token = \App\Models\CustomerToken::where('deal_id', $deal->id)
                        ->orWhere('lead_id', $deal->lead_id)
                        ->first();

                    if (!$token) {
                        $existingInv = InstallmentInvoice::where('deal_id', $deal->id)->first();
                        if ($existingInv && $existingInv->token_id) {
                            $token = \App\Models\CustomerToken::find($existingInv->token_id);
                        }
                    }

                    if ($token) {
                        InstallmentInvoice::create([
                            'token_id' => $token->id,
                            'invoice_number' => $invNo,
                            'invoice_date' => now()->toDateString(),
                            'deal_id' => $deal->id,
                            'lead_id' => $deal->lead_id,
                            'customer_name' => $deal->customer_name,
                            'customer_phone' => $deal->customer_phone,
                            'booked_vehicle' => $deal->model_variant,
                            'bill_type' => 'Credit Note / Refund Voucher',
                            'invoice_amount' => -abs($refundAmount),
                            'tax_amount' => 0.00,
                            'net_payable' => -abs($refundAmount),
                            'payment_mode' => $validated['payment_mode'],
                            'transaction_reference' => $validated['transaction_reference'] ?: ('REF-' . strtoupper(uniqid())),
                            'payment_status' => 'Refunded',
                            'status' => 'Cancelled',
                            'notes' => $cancellationLog,
                            'created_by' => $user?->id,
                        ]);
                        if (method_exists($token, 'recalculateLedger')) {
                            $token->recalculateLedger();
                        }
                    }
                }

                // 6. Log in Activity Log
                ActivityLog::record([
                    'user_id' => $user?->id,
                    'module' => 'Deals',
                    'action' => 'delete',
                    'detail' => "Deal #{$deal->deal_number} ({$deal->customer_name}) cancelled. Refund of Rs. " . number_format($refundAmount) . " processed." . ($reason ? " Reason: {$reason}" : ""),
                    'ip_address' => ActivityLog::getClientIpv4($request),
                ]);

                return response()->json([
                    'status' => true,
                    'message' => "Deal #{$deal->deal_number} cancelled successfully. Refund of Rs. " . number_format($refundAmount) . " recorded.",
                    'data' => [
                        'deal' => $deal->fresh(['payments', 'lead']),
                        'refund_payment' => $refundPayment,
                        'voucher' => [
                            'voucher_number' => $invNo,
                            'receipt_number' => $receiptNo,
                            'date' => now()->toDateString(),
                            'deal_number' => $deal->deal_number,
                            'customer_name' => $deal->customer_name,
                            'customer_phone' => $deal->customer_phone,
                            'vehicle' => $deal->model_variant,
                            'total_deal_amount' => $deal->total_amount,
                            'total_received' => $currentPaid,
                            'cancellation_fee' => $cancellationFee,
                            'refund_amount' => $refundAmount,
                            'net_retained' => $netRetainedPaid,
                            'payment_mode' => $validated['payment_mode'],
                            'transaction_reference' => $validated['transaction_reference'] ?: 'CASH / PROCESSED',
                            'reason' => $reason,
                        ],
                    ],
                ]);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealController@refundAndCancel error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while processing refund and cancellation.',
            ], 500);
        }
    }

    /**
     * Determine initial 2-level discount approval stage & target Sales Manager.
     * Sales Executives route to their assigned Sales Manager first ('manager_pending');
     * Sales Managers / Admin / Backoffice route directly to Admin ('admin_pending').
     */
    private function resolveDiscountRouting(?\App\Models\User $actor, ?int $salesExecId = null): array
    {
        if ($actor && !$this->isSalesExecutiveRole($actor)) {
            return ['sales_manager_id' => null, 'approval_stage' => 'admin_pending'];
        }

        $exec = $actor ?: ($salesExecId ? \App\Models\User::find($salesExecId) : null);
        if ($exec && $this->isSalesExecutiveRole($exec) && !empty($exec->sales_manager_id)) {
            $managerActive = \App\Models\User::where('id', $exec->sales_manager_id)
                ->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'deleted');
                })
                ->exists();

            if ($managerActive) {
                return [
                    'sales_manager_id' => (int) $exec->sales_manager_id,
                    'approval_stage' => 'manager_pending',
                ];
            }
        }

        return ['sales_manager_id' => null, 'approval_stage' => 'admin_pending'];
    }

    /**
     * Two-tier approval for post-deal price revision:
     * Sales Executive -> Sales Manager ('manager_pending' -> 'admin_pending') -> Super Admin ('approved').
     * Sales Manager -> Super Admin ('admin_pending' -> 'approved').
     */
    public function approvePriceRevision(Request $request, $id)
    {
        try {
            $user = $this->currentAuthUser($request);
            $deal = Deal::with('lead')->find($id);
            if (!$deal) {
                return response()->json(['status' => false, 'message' => 'Deal not found'], 404);
            }

            $stage = strtolower((string) ($deal->price_revision_status ?? 'none'));
            if (!in_array($stage, ['manager_pending', 'admin_pending'], true) || empty($deal->pending_price_breakdown)) {
                return response()->json([
                    'status' => false,
                    'message' => 'No pending price revision request found for this deal.',
                ], 422);
            }

            $isSuperAdmin = $this->isSuperAdminRole($user);
            $isManager = $this->isSalesManagerRole($user);

            if (!$isSuperAdmin && !$isManager) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Sales Manager or Super Admin can approve price revisions.',
                ], 403);
            }

            if ($isManager && !$isSuperAdmin) {
                if ($stage !== 'manager_pending') {
                    return response()->json([
                        'status' => false,
                        'message' => 'This price revision is awaiting final Super Admin approval.',
                    ], 403);
                }
                if (!$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'You can only approve price revisions for your own team.',
                    ], 403);
                }

                $deal->price_revision_status = 'admin_pending';
                $deal->price_revision_action_at = now();
                $deal->save();

                ActivityLog::record([
                    'user_id' => $user?->id,
                    'module' => 'Deals',
                    'action' => 'update',
                    'detail' => "Deal #{$deal->deal_number} price revision approved by Sales Manager and forwarded to Super Admin.",
                    'ip_address' => ActivityLog::getClientIpv4($request),
                ]);

                $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments', 'latestDiscountApproval']);

                $priceNotifier = app(NotificationService::class);
                $mgrName = $user?->name ?: 'Sales Manager';
                $priceNotifier->sendToRoles(
                    [UserRole::SUPER_ADMIN->value],
                    'Final Price Revision Approval Needed',
                    "Deal #{$deal->deal_number} price revision approved by {$mgrName}. Awaiting your final approval.",
                    'price_revision_admin_pending',
                    'price_revision',
                    (int) $deal->id,
                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id],
                    $user?->id ? (int) $user->id : null
                );

                $requesterId = $deal->price_revision_requested_by ?? $deal->sales_executive_id ?? $deal->created_by;
                if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                    $priceNotifier->sendToUser(
                        (int) $requesterId,
                        'Price Revision Approved by Manager',
                        "Your price revision request for Deal #{$deal->deal_number} was approved by {$mgrName} and forwarded to Super Admin.",
                        'price_revision_manager_approved',
                        'price_revision',
                        (int) $deal->id,
                        ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id]
                    );
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Approved by Sales Manager and forwarded to Super Admin for final approval.',
                    'data' => $deal,
                ]);
            }

            // Super Admin final approval: only when stage is 'admin_pending'
            if ($stage !== 'admin_pending') {
                return response()->json([
                    'status' => false,
                    'message' => 'This price revision must be approved by the Sales Manager first.',
                ], 403);
            }

            $pending = $deal->pending_price_breakdown;
            $prevTotal = (float) ($deal->total_amount ?? 0);
            $newTotal = (float) ($pending['total_amount'] ?? $prevTotal);
            $newBreakdown = $pending['breakdown'] ?? null;

            $deal->total_amount = $newTotal;
            if (is_array($newBreakdown)) {
                $deal->price_breakdown = Deal::normalizePriceBreakdown($newBreakdown);
            }
            $deal->pending_price_breakdown = null;
            $deal->price_revision_status = 'approved';
            $deal->price_revision_reason = 'Approved by Super Admin (' . ($user?->name ?: 'Admin') . ')';
            $deal->price_revision_action_at = now();
            $deal->save();
            $deal->recalculateFinancials();

            $newDealStatus = strtolower((string) ($deal->deal_status ?? ''));
            if ($newDealStatus === 'delivered' && $prevDealStatus !== 'delivered' && $deal->lead_id) {
                $deliveredLeadStatus = LeadStatus::firstOrCreate(
                    ['name' => 'Delivered'],
                    ['status' => 'Active']
                );
                if ($deal->lead) {
                    $deal->lead->update([
                        'status_id' => $deliveredLeadStatus->id,
                        'status_name' => 'Delivered',
                    ]);
                }

                $alreadyDeliveredLogged = LeadFollowUp::where('lead_id', $deal->lead_id)
                    ->where('type', 'System / Delivered')
                    ->where('notes', 'like', "%#{$deal->deal_number}%")
                    ->exists();

                if (!$alreadyDeliveredLogged) {
                    LeadFollowUp::create([
                        'lead_id' => $deal->lead_id,
                        'user_id' => $user?->id ?? $deal->sales_executive_id ?? $deal->lead?->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                        'follow_up_date' => now()->toDateString(),
                        'follow_up_time' => now()->format('h:i A'),
                        'type' => 'System / Delivered',
                        'notes' => "Deal #{$deal->deal_number} marked as Delivered." . ($deal->actual_delivery_date ? " Delivery Date: {$deal->actual_delivery_date}." : ""),
                        'next_follow_up_date' => null,
                        'status' => 'Delivered',
                    ]);
                }
            }

            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'Deals',
                'action' => 'update',
                'detail' => "Deal #{$deal->deal_number} price revision approved by Super Admin (₹" . number_format($prevTotal, 0) . " -> ₹" . number_format($newTotal, 0) . ").",
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments', 'latestDiscountApproval']);

            $requesterId = $deal->price_revision_requested_by ?? $deal->sales_executive_id ?? $deal->created_by;
            if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                $adminName = $user?->name ?: 'Super Admin';
                app(NotificationService::class)->sendToUser(
                    (int) $requesterId,
                    'Price Revision Approved',
                    "Your price revision request for Deal #{$deal->deal_number} (₹" . number_format($newTotal, 0) . ") was approved by {$adminName}.",
                    'price_revision_approved',
                    'price_revision',
                    (int) $deal->id,
                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Price revision approved and deal totals updated.',
                'data' => $deal,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@approvePriceRevision error: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to approve price revision.'], 500);
        }
    }

    /**
     * Reject a pending post-deal price revision request.
     */
    public function rejectPriceRevision(Request $request, $id)
    {
        try {
            $user = $this->currentAuthUser($request);
            $deal = Deal::with('lead')->find($id);
            if (!$deal) {
                return response()->json(['status' => false, 'message' => 'Deal not found'], 404);
            }

            $stage = strtolower((string) ($deal->price_revision_status ?? 'none'));
            if (!in_array($stage, ['manager_pending', 'admin_pending'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'No pending price revision request found for this deal.',
                ], 422);
            }

            $isSuperAdmin = $this->isSuperAdminRole($user);
            $isManager = $this->isSalesManagerRole($user);

            if (!$isSuperAdmin && !$isManager) {
                return response()->json(['status' => false, 'message' => 'Unauthorized.'], 403);
            }
            if ($isManager && !$isSuperAdmin) {
                if ($stage !== 'manager_pending' || !$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                    return response()->json(['status' => false, 'message' => 'Unauthorized for this price revision stage.'], 403);
                }
            } elseif ($isSuperAdmin && $stage !== 'admin_pending') {
                return response()->json([
                    'status' => false,
                    'message' => 'This price revision is awaiting Sales Manager review first.',
                ], 403);
            }

            $actorRoleLabel = $isSuperAdmin ? 'Super Admin' : 'Sales Manager';
            $actorName = $user?->name ?: $actorRoleLabel;
            $reason = trim((string) ($request->input('reason') ?? ''));
            $deal->pending_price_breakdown = null;
            $deal->price_revision_status = 'rejected';
            $deal->price_revision_reason = "Rejected by {$actorRoleLabel} ({$actorName})" . ($reason && $reason !== 'Price change rejected' ? " - {$reason}" : '');
            $deal->price_revision_action_at = now();
            $deal->save();

            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'Deals',
                'action' => 'update',
                'detail' => "Deal #{$deal->deal_number} price revision rejected. Reason: {$reason}",
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments', 'latestDiscountApproval']);

            $requesterId = $deal->price_revision_requested_by ?? $deal->sales_executive_id ?? $deal->created_by;
            if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                app(NotificationService::class)->sendToUser(
                    (int) $requesterId,
                    'Price Revision Rejected',
                    "Your price revision request for Deal #{$deal->deal_number} was rejected by {$actorName}." . ($reason ? " Reason: {$reason}" : ''),
                    'price_revision_rejected',
                    'price_revision',
                    (int) $deal->id,
                    ['deal_id' => $deal->id, 'lead_id' => $deal->lead_id]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Price revision request rejected.',
                'data' => $deal,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealController@rejectPriceRevision error: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to reject price revision.'], 500);
        }
    }

    /**
     * Delete linked Insurance records when a Deal is cancelled or removed.
     */
    private function deleteLinkedInsurances(Deal $deal, bool $force = false): void
    {
        $insurances = Insurance::withTrashed()->where('deal_id', $deal->id)->get();
        foreach ($insurances as $ins) {
            if ($force) {
                $ins->renewalHistories()->delete();
                $ins->forceDelete();
            } else {
                // Keep renewalHistories intact on soft delete so restoring the deal preserves policy history
                $ins->delete();
            }
        }
    }
}
