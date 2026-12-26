<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DealPaymentController extends Controller
{
    private function scopePaymentsToUser($query, ?\App\Models\User $user)
    {
        if (!$user || (!$this->isSalesManagerRole($user) && !$this->isSalesExecutiveRole($user))) {
            return $query;
        }
        $ids = $this->getScopedTeamUserIds($user, true);
        $ids = !empty($ids) ? $ids : [-1];
        return $query->where(function ($q) use ($ids) {
            $q->whereIn('recorded_by', $ids)
              ->orWhereHas('deal', function ($dq) use ($ids) {
                  $dq->whereIn('sales_executive_id', $ids)
                     ->orWhereIn('created_by', $ids)
                     ->orWhereHas('lead', fn ($lq) => $lq->withTrashed()->whereIn('assigned_to', $ids));
              });
        });
    }

    /**
     * Display a listing of payment receipts with filters & search
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = DealPayment::with([
                'deal:id,deal_number,customer_name,customer_phone,model_variant,total_amount,net_amount,total_paid,balance_due,payment_status',
                'lead:id,name,phone,email',
                'recordedBy:id,name,role',
                'verifiedBy:id,name,role',
            ]);

            $this->scopePaymentsToUser($query, $user);

            // Filter by Deal ID
            if ($request->filled('deal_id')) {
                $query->where('deal_id', $request->deal_id);
            }

            // Filter by Lead ID
            if ($request->filled('lead_id')) {
                $query->where('lead_id', $request->lead_id);
            }

            // Filter by Payment Status (pending, cleared, bounced, rejected, refunded)
            $statusFilter = $request->input('payment_status') ?? $request->input('paymentStatus') ?? $request->input('status');
            if (!empty($statusFilter)) {
                if (is_array($statusFilter)) {
                    $query->whereIn('status', $statusFilter);
                } elseif (str_contains($statusFilter, ',')) {
                    $query->whereIn('status', array_map('trim', explode(',', $statusFilter)));
                } else {
                    $query->where('status', trim($statusFilter));
                }
            }

            // Filter by 2-tier Invoice Approval Stage (accountant_pending, admin_pending, approved, rejected)
            if ($request->filled('approval_stage')) {
                $stageReq = trim((string) $request->approval_stage);
                if ($stageReq === 'pending') {
                    $query->whereIn('approval_stage', ['accountant_pending', 'admin_pending']);
                } else {
                    $query->where('approval_stage', $stageReq);
                }
            }

            // Filter by Payment Type (token_advance, down_payment, bank_finance, exchange_bonus, balance_payment, refund)
            if ($request->filled('payment_type')) {
                $query->where('payment_type', $request->payment_type);
            }

            // Filter by Payment Mode (upi, neft_rtgs, cheque, cash, card_pos, bank_disbursal)
            if ($request->filled('payment_mode')) {
                $query->where('payment_mode', $request->payment_mode);
            }

            // Filter by Invoice No
            if ($request->filled('invoice_no')) {
                $query->where('invoice_no', 'like', "%" . trim($request->invoice_no) . "%");
            } elseif ($request->filled('invoice_number')) {
                $query->where('invoice_no', 'like', "%" . trim($request->invoice_number) . "%");
            }

            // Date range filters (start_date, end_date, from_date, to_date)
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
            $singleDate = $request->input('date');

            if (!empty($singleDate)) {
                $query->whereDate('payment_date', $singleDate);
            } else {
                if (!empty($startDate)) {
                    $query->whereDate('payment_date', '>=', $startDate);
                }
                if (!empty($endDate)) {
                    $query->whereDate('payment_date', '<=', $endDate);
                }
            }

            // Search Filter (Receipt Number, Invoice No, Transaction reference, Bank name, or Customer name)
            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('receipt_number', 'like', "%{$search}%")
                      ->orWhere('invoice_no', 'like', "%{$search}%")
                      ->orWhere('transaction_reference', 'like', "%{$search}%")
                      ->orWhere('bank_name', 'like', "%{$search}%")
                      ->orWhereHas('deal', function ($dq) use ($search) {
                          $dq->where('customer_name', 'like', "%{$search}%")
                             ->orWhere('customer_phone', 'like', "%{$search}%")
                             ->orWhere('deal_number', 'like', "%{$search}%");
                      });
                });
            }

            // Sort payments by payment_date in descending order (latest first) to display latest payment invoice at the top
            $query->orderBy('payment_date', 'desc')->orderBy('id', 'desc');

            // Pagination or Full List
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1;

            if (!$isAll) {
                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Payments retrieved successfully',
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

            $payments = $query->get();

            return response()->json([
                'status' => true,
                'message' => 'Payments retrieved successfully',
                'data' => $payments,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $payments->count(),
                    'total' => $payments->count(),
                    'from' => $payments->count() > 0 ? 1 : null,
                    'to' => $payments->count(),
                ],
                'total' => $payments->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching payments.',
            ], 500);
        }
    }

    /**
     * Get payment history and ledger for a specific Deal
     */
    public function getByDeal($deal_id)
    {
        try {
            $user = $this->currentAuthUser();
            $deal = Deal::with('lead')->find($deal_id);

            if (!$deal) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deal not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $deal->sales_executive_id, $deal->created_by, $deal->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to view payments for this deal.',
                ], 403);
            }

            $deal->recalculateFinancials();

            $payments = DealPayment::with([
                'recordedBy:id,name,role',
                'verifiedBy:id,name,role',
            ])
            ->where('deal_id', $deal_id)
            ->orderBy('payment_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

            return response()->json([
                'status' => true,
                'message' => 'Deal payments retrieved successfully',
                'data' => [
                    'deal_id' => $deal->id,
                    'deal_number' => $deal->deal_number,
                    'customer_name' => $deal->customer_name,
                    'customer_phone' => $deal->customer_phone,
                    'model_variant' => $deal->model_variant,
                    'financial_summary' => [
                        'total_amount' => $deal->total_amount,
                        'discount_amount' => $deal->discount_amount,
                        'net_amount' => $deal->net_amount,
                        'total_paid' => $deal->total_paid,
                        'balance_due' => $deal->balance_due,
                        'payment_percentage' => $deal->payment_percentage,
                        'payment_status' => $deal->payment_status,
                    ],
                    'payments' => $payments,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@getByDeal error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching deal payments.',
            ], 500);
        }
    }

    /**
     * Get pending payment clearances for Accountant queue
     */
    public function getPendingClearances(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);
            $query = DealPayment::with([
                'deal:id,deal_number,customer_name,customer_phone,model_variant,net_amount,total_paid,balance_due',
                'recordedBy:id,name,role',
            ])
            ->where('status', 'pending');

            $this->scopePaymentsToUser($query, $user);

            $payments = $query->latest('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'Pending payment clearances retrieved successfully',
                'data' => $payments,
                'total_pending' => $payments->count(),
                'total_pending_amount' => (float) $payments->sum('amount'),
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@getPendingClearances error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching pending clearances.',
            ], 500);
        }
    }

    /**
     * Record a new payment transaction against a Deal
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            // Merge common alias field names if primary field names are missing
            if (!$request->has('transaction_reference')) {
                $ref = $request->input('reference') ?? $request->input('utr') ?? $request->input('transaction_no') ?? $request->input('reference_no') ?? $request->input('reference_number');
                if ($ref !== null) {
                    $request->merge(['transaction_reference' => $ref]);
                }
            }
            if (!$request->has('bank_name')) {
                $bank = $request->input('bank');
                if ($bank !== null) {
                    $request->merge(['bank_name' => $bank]);
                }
            }
            if (!$request->has('invoice_no')) {
                $inv = $request->input('invoice_number') ?? $request->input('invoice') ?? $request->input('bill_no') ?? $request->input('bill_number');
                if ($inv !== null) {
                    $request->merge(['invoice_no' => $inv]);
                }
            }

            $validated = $request->validate([
                'deal_id' => 'required|exists:deals,id',
                'amount' => 'required|numeric|min:1',
                'payment_type' => 'required|string|in:token_advance,down_payment,bank_finance,exchange_bonus,part_payment,balance_payment,accessory_payment,refund',
                'payment_mode' => 'required|string|in:upi,neft_rtgs,cheque,cash,card_pos,bank_disbursal',
                'payment_date' => 'required|date',
                'invoice_no' => 'required|string|max:100|unique:deal_payments,invoice_no',
                'transaction_reference' => 'nullable|string|max:150',
                'reference' => 'nullable|string|max:150',
                'utr' => 'nullable|string|max:150',
                'transaction_no' => 'nullable|string|max:150',
                'bank_name' => 'nullable|string|max:100',
                'bank' => 'nullable|string|max:100',
                'cheque_date' => 'nullable|date',
                'payment_proof' => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:5120', // 5MB max
                'received_by' => 'nullable|string|max:255',
                'notes' => 'nullable|string',
                'auto_clear' => 'nullable|boolean',
            ]);

            $deal = Deal::findOrFail($validated['deal_id']);

            // Block recording payment while discount approval is pending
            if (strtolower((string) ($deal->discount_approval_status ?? 'none')) === 'pending' || strtolower((string) $deal->deal_status) === 'discount_pending') {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment cannot be recorded while discount approval is pending. Wait until Admin or Sales Manager approves or rejects the discount.',
                ], 422);
            }

            // Frontend provides the generated invoice_no
            $invoiceNo = trim($validated['invoice_no']);

            // Handle payment proof upload if provided
            $proofPath = null;
            if ($request->hasFile('payment_proof')) {
                $file = $request->file('payment_proof');
                $filename = 'payment_proof_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $proofPath = $file->storeAs('payment_proofs', $filename, 'public');
            }

            // 2-Tier Invoice Approval Routing:
            // Super Admin -> approved immediately
            // Accountant -> admin_pending (goes to Super Admin)
            // Sales Executive / Sales Manager / Backoffice -> accountant_pending (Accountant first, then Super Admin)
            $roleNorm = $user ? strtolower(str_replace([' ', '-'], '_', trim((string) $user->role))) : '';
            $isSuperAdminActor = in_array($roleNorm, ['admin', 'super_admin'], true);
            $isAccountantActor = in_array($roleNorm, ['accountant', 'accounts', 'accounts_manager', 'cashier'], true);

            if ($isSuperAdminActor) {
                $approvalStage = 'approved';
                $shouldClear = true;
                $approvalNote = 'Approved by Super Admin (' . ($user?->name ?: 'Admin') . ')';
                $responseMessage = 'Payment & invoice recorded and approved!';
            } elseif ($isAccountantActor) {
                $approvalStage = 'admin_pending';
                $shouldClear = false;
                $approvalNote = 'Submitted by Accountant (' . ($user?->name ?: 'Accountant') . '), pending Super Admin';
                $responseMessage = 'Invoice recorded and sent to Super Admin for approval.';
            } else {
                $approvalStage = 'accountant_pending';
                $shouldClear = false;
                $approvalNote = 'Pending Accountant approval';
                $responseMessage = 'Invoice recorded and sent to Accountant for approval.';
            }

            $payment = DealPayment::create([
                'receipt_number' => DealPayment::generateReceiptNumber(),
                'deal_id' => $deal->id,
                'lead_id' => $deal->lead_id,
                'payment_type' => $validated['payment_type'],
                'amount' => (float) $validated['amount'],
                'payment_date' => $validated['payment_date'],
                'payment_mode' => $validated['payment_mode'],
                'invoice_no' => $invoiceNo,
                'transaction_reference' => $validated['transaction_reference'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'cheque_date' => $validated['cheque_date'] ?? null,
                'cheque_status' => $validated['payment_mode'] === 'cheque' ? ($shouldClear ? 'cleared' : 'pending_clearance') : null,
                'payment_proof_path' => $proofPath,
                'received_by' => $validated['received_by'] ?? null,
                'status' => $shouldClear ? 'cleared' : 'pending',
                'approval_stage' => $approvalStage,
                'approval_action_note' => $approvalNote,
                'notes' => $validated['notes'] ?? null,
                'recorded_by' => $user?->id,
                'recorded_by_name' => $user?->name,
                'verified_by' => $shouldClear ? $user?->id : null,
                'verified_by_name' => $shouldClear ? $user?->name : null,
                'verified_at' => $shouldClear ? now() : null,
            ]);

            $deal->refresh();
            $deal->recalculateFinancials();
            $deal->refresh();
            $deal->load(['lead', 'quotation', 'brand', 'salesExecutive', 'payments']);
            $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

            $notifier = app(NotificationService::class);
            $amountDisplay = '₹' . number_format((float) $payment->amount, 0);
            if ($approvalStage === 'accountant_pending') {
                $notifier->sendToRoles(
                    [UserRole::ACCOUNTANT->value],
                    'New Invoice Approval Request',
                    "Invoice {$payment->invoice_no} ({$amountDisplay}) for Deal #{$deal->deal_number} awaits Accountant approval.",
                    'invoice_requested',
                    'deal_payment',
                    (int) $payment->id,
                    ['payment_id' => $payment->id, 'deal_id' => $deal->id],
                    $user?->id ? (int) $user->id : null
                );
            } elseif ($approvalStage === 'admin_pending') {
                $notifier->sendToRoles(
                    [UserRole::SUPER_ADMIN->value],
                    'New Invoice Approval Request',
                    "Invoice {$payment->invoice_no} ({$amountDisplay}) for Deal #{$deal->deal_number} awaits Super Admin approval.",
                    'invoice_requested',
                    'deal_payment',
                    (int) $payment->id,
                    ['payment_id' => $payment->id, 'deal_id' => $deal->id],
                    $user?->id ? (int) $user->id : null
                );
            }

            return response()->json([
                'status' => true,
                'message' => $responseMessage,
                'data' => [
                    'payment' => $payment,
                    'invoice_no' => $payment->invoice_no,
                    'deal_financial_summary' => [
                        'deal_id' => $deal->id,
                        'deal_number' => $deal->deal_number,
                        'total_amount' => (float) $deal->total_amount,
                        'discount_amount' => (float) $deal->discount_amount,
                        'net_amount' => (float) $deal->net_amount,
                        'total_paid' => (float) $deal->total_paid,
                        'balance_due' => (float) $deal->balance_due,
                        'balance_amount' => (float) ($deal->balance_amount ?? $deal->balance_due),
                        'payment_status' => $deal->payment_status,
                    ],
                ],
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while recording payment.',
            ], 500);
        }
    }

    /**
     * Display a specific payment receipt
     */
    public function show($id)
    {
        try {
            $payment = DealPayment::with([
                'deal.lead',
                'deal.brand',
                'deal.salesExecutive',
                'recordedBy',
                'verifiedBy',
            ])->find($id);

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment receipt not found',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment receipt details retrieved successfully',
                'data' => $payment,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching payment details.',
            ], 500);
        }
    }

    /**
     * Update payment details (if not yet locked/cleared or updated by Accountant/Admin)
     */
    public function update(Request $request, $id)
    {
        try {
            $payment = DealPayment::find($id);

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment receipt not found',
                ], 404);
            }

            // Merge common alias field names if primary field names are missing
            if (!$request->has('transaction_reference')) {
                $ref = $request->input('reference') ?? $request->input('utr') ?? $request->input('transaction_no') ?? $request->input('reference_no') ?? $request->input('reference_number');
                if ($ref !== null) {
                    $request->merge(['transaction_reference' => $ref]);
                }
            }
            if (!$request->has('bank_name')) {
                $bank = $request->input('bank');
                if ($bank !== null) {
                    $request->merge(['bank_name' => $bank]);
                }
            }
            if (!$request->has('invoice_no')) {
                $inv = $request->input('invoice_number') ?? $request->input('invoice') ?? $request->input('bill_no') ?? $request->input('bill_number');
                if ($inv !== null) {
                    $request->merge(['invoice_no' => $inv]);
                }
            }

            $validated = $request->validate([
                'amount' => 'sometimes|numeric|min:1',
                'payment_type' => 'sometimes|string|in:token_advance,down_payment,bank_finance,exchange_bonus,part_payment,balance_payment,accessory_payment,refund',
                'payment_mode' => 'sometimes|string|in:upi,neft_rtgs,cheque,cash,card_pos,bank_disbursal',
                'payment_date' => 'sometimes|date',
                'invoice_no' => 'sometimes|nullable|string|max:100|unique:deal_payments,invoice_no,' . $payment->id,
                'transaction_reference' => 'nullable|string|max:150',
                'reference' => 'nullable|string|max:150',
                'utr' => 'nullable|string|max:150',
                'transaction_no' => 'nullable|string|max:150',
                'bank_name' => 'nullable|string|max:100',
                'bank' => 'nullable|string|max:100',
                'cheque_date' => 'nullable|date',
                'received_by' => 'nullable|string|max:255',
                'notes' => 'nullable|string',
            ]);

            if (array_key_exists('invoice_no', $validated)) {
                $validated['invoice_no'] = !empty(trim($validated['invoice_no'] ?? '')) ? trim($validated['invoice_no']) : null;
            }
            unset($validated['invoice_number'], $validated['reference'], $validated['utr'], $validated['transaction_no'], $validated['bank']);

            $payment->update($validated);

            if ($payment->deal) {
                $payment->deal->recalculateFinancials();
                $payment->deal->refresh();
            }

            $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

            return response()->json([
                'status' => true,
                'message' => 'Payment receipt updated successfully',
                'data' => $payment,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating payment.',
            ], 500);
        }
    }

    /**
     * Accountant / Cashier Verification endpoint (Clear, Reject, or Bounce payment)
     */
    public function verify(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $payment = DealPayment::find($id);

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment receipt not found',
                ], 404);
            }

            $validated = $request->validate([
                'action' => 'required|string|in:clear,reject,bounce',
                'rejection_reason' => 'required_if:action,reject|nullable|string|max:500',
                'notes' => 'nullable|string',
            ]);

            $action = $validated['action'];

            if ($action === 'clear') {
                $payment->status = 'cleared';
                $payment->verified_by = $user?->id;
                $payment->verified_by_name = $user?->name ?? 'Accountant';
                $payment->verified_at = now();
                $payment->rejection_reason = null;
                if ($payment->payment_mode === 'cheque') {
                    $payment->cheque_status = 'cleared';
                }
                $message = "Payment receipt #{$payment->receipt_number} of " . number_format($payment->amount, 2) . " has been verified & cleared!";
            } elseif ($action === 'reject') {
                $payment->status = 'rejected';
                $payment->rejection_reason = $validated['rejection_reason'] ?? 'Payment verification rejected by accounts.';
                $payment->verified_by = $user?->id;
                $payment->verified_by_name = $user?->name ?? 'Accountant';
                $payment->verified_at = now();
                $message = "Payment receipt #{$payment->receipt_number} has been rejected.";
            } elseif ($action === 'bounce') {
                $payment->status = 'bounced';
                $payment->cheque_status = 'bounced';
                $payment->rejection_reason = $validated['rejection_reason'] ?? 'Cheque / transaction returned or bounced.';
                $payment->verified_by = $user?->id;
                $payment->verified_by_name = $user?->name ?? 'Accountant';
                $payment->verified_at = now();
                $message = "Payment receipt #{$payment->receipt_number} marked as bounced.";
            }

            if (!empty($validated['notes'])) {
                $payment->notes = trim(($payment->notes ? $payment->notes . "\n" : "") . "Verification Note: " . $validated['notes']);
            }

            $payment->save();

            if ($payment->deal) {
                $payment->deal->recalculateFinancials();
                $payment->deal->refresh();
            }

            $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

            return response()->json([
                'status' => true,
                'message' => $message,
                'data' => [
                    'payment' => $payment,
                    'deal_financial_summary' => [
                        'deal_id' => $payment->deal->id,
                        'deal_number' => $payment->deal->deal_number,
                        'net_amount' => $payment->deal->net_amount,
                        'total_paid' => $payment->deal->total_paid,
                        'balance_due' => $payment->deal->balance_due,
                        'payment_status' => $payment->deal->payment_status,
                    ],
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@verify error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while verifying payment.',
            ], 500);
        }
    }

    /**
     * Remove / Void the specified payment receipt
     */
    public function destroy($id)
    {
        try {
            $payment = DealPayment::find($id);

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment receipt not found',
                ], 404);
            }

            $deal = $payment->deal;
            $receiptNumber = $payment->receipt_number;

            $payment->delete();

            if ($deal) {
                $deal->recalculateFinancials();
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment receipt deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting payment.',
            ], 500);
        }
    }

    /**
     * Payment collection analytics & summary KPIs
     */
    public function stats(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);
            $today = now()->format('Y-m-d');
            $thisMonthStart = now()->startOfMonth()->format('Y-m-d');

            $clearedBase = $this->scopePaymentsToUser(DealPayment::where('status', 'cleared'), $user);
            $pendingBase = $this->scopePaymentsToUser(DealPayment::where('status', 'pending'), $user);

            $totalClearedOverall = (float) (clone $clearedBase)->sum('amount');
            $clearedToday = (float) (clone $clearedBase)->whereDate('payment_date', $today)->sum('amount');
            $clearedThisMonth = (float) (clone $clearedBase)->whereDate('payment_date', '>=', $thisMonthStart)->sum('amount');

            $pendingClearancesCount = (clone $pendingBase)->count();
            $pendingClearancesAmount = (float) (clone $pendingBase)->sum('amount');

            // Payment mode breakdown
            $modeBreakdown = (clone $clearedBase)
                ->select('payment_mode', DB::raw('count(*) as count'), DB::raw('sum(amount) as total_amount'))
                ->groupBy('payment_mode')
                ->get();

            // Payment type breakdown
            $typeBreakdown = (clone $clearedBase)
                ->select('payment_type', DB::raw('count(*) as count'), DB::raw('sum(amount) as total_amount'))
                ->groupBy('payment_type')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Payment collection metrics retrieved successfully',
                'data' => [
                    'total_cleared_overall' => $totalClearedOverall,
                    'cleared_today' => $clearedToday,
                    'cleared_this_month' => $clearedThisMonth,
                    'pending_clearances_count' => $pendingClearancesCount,
                    'pending_clearances_amount' => $pendingClearancesAmount,
                    'mode_breakdown' => $modeBreakdown,
                    'type_breakdown' => $typeBreakdown,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@stats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching payment statistics.',
            ], 500);
        }
    }

    /**
     * Get Invoice Register KPI statistics from database
     */
    public function invoiceStats(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);
            $dealBase = Deal::query();
            $this->applyUserOrLeadScope($dealBase, $user, ['sales_executive_id', 'created_by'], 'lead', false);

            $totalDeals = (clone $dealBase)->count();
            $totalDealVolume = (float) (clone $dealBase)->sum('net_amount');
            if ($totalDealVolume == 0) {
                $totalDealVolume = (float) (clone $dealBase)->sum('total_amount');
            }

            $paymentBase = $this->scopePaymentsToUser(DealPayment::where('status', '!=', 'rejected'), $user);
            $totalCollected = (float) (clone $paymentBase)->sum('amount');
            $totalPending = max(0.0, $totalDealVolume - $totalCollected);
            $totalInvoicesCount = (clone $paymentBase)
                ->whereNotNull('invoice_no')
                ->where('invoice_no', '!=', '')
                ->count();
            if ($totalInvoicesCount == 0) {
                $totalInvoicesCount = (clone $paymentBase)->count();
            }

            return response()->json([
                'status' => true,
                'message' => 'Invoice stats retrieved successfully',
                'data' => [
                    'total_deal_volume' => $totalDealVolume,
                    'total_deals_count' => $totalDeals,
                    'total_collected' => $totalCollected,
                    'total_pending' => $totalPending,
                    'total_invoices_count' => $totalInvoicesCount,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@invoiceStats error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch invoice stats: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Two-tier approval for Generated Invoices / Payments:
     * Accountant approves 'accountant_pending' -> 'admin_pending'.
     * Super Admin approves 'admin_pending' -> 'approved' (clears payment & updates deal balance).
     */
    public function approveInvoice(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $payment = DealPayment::with('deal')->find($id);
            if (!$payment) {
                return response()->json(['status' => false, 'message' => 'Invoice / payment not found'], 404);
            }

            $stage = strtolower((string) ($payment->approval_stage ?? 'approved'));
            if (!in_array($stage, ['accountant_pending', 'admin_pending'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'This invoice is not pending approval.',
                ], 422);
            }

            $roleNorm = $user ? strtolower(str_replace([' ', '-'], '_', trim((string) $user->role))) : '';
            $isSuperAdmin = in_array($roleNorm, ['admin', 'super_admin'], true);
            $isAccountant = in_array($roleNorm, ['accountant', 'accounts', 'accounts_manager', 'cashier'], true);

            if (!$isSuperAdmin && !$isAccountant) {
                return response()->json(['status' => false, 'message' => 'Unauthorized to approve invoices.'], 403);
            }

            if ($isAccountant && !$isSuperAdmin) {
                if ($stage !== 'accountant_pending') {
                    return response()->json([
                        'status' => false,
                        'message' => 'This invoice is already forwarded to Super Admin.',
                    ], 403);
                }

                $payment->approval_stage = 'admin_pending';
                $payment->approval_action_note = 'Approved by Accountant (' . ($user?->name ?: 'Accountant') . '), pending Super Admin';
                $payment->save();

                $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

                $notifier = app(NotificationService::class);
                $dealLabel = $payment->deal?->deal_number ? "Deal #{$payment->deal->deal_number}" : "Invoice #{$payment->invoice_no}";
                $amountDisplay = '₹' . number_format((float) $payment->amount, 0);
                $requesterId = $payment->recorded_by ?? $payment->deal?->sales_executive_id ?? $payment->deal?->created_by;

                $notifier->sendToRoles(
                    [UserRole::SUPER_ADMIN->value],
                    'Final Invoice Approval Needed',
                    "{$dealLabel} payment ({$amountDisplay}) approved by Accountant. Awaiting your final approval.",
                    'invoice_admin_pending',
                    'deal_payment',
                    (int) $payment->id,
                    ['payment_id' => $payment->id, 'deal_id' => $payment->deal_id],
                    $user?->id ? (int) $user->id : null
                );

                if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                    $notifier->sendToUser(
                        (int) $requesterId,
                        'Invoice Approved by Accountant',
                        "Your invoice/payment ({$amountDisplay}) for {$dealLabel} was approved by Accountant and forwarded to Super Admin.",
                        'invoice_accountant_approved',
                        'deal_payment',
                        (int) $payment->id,
                        ['payment_id' => $payment->id, 'deal_id' => $payment->deal_id]
                    );
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Approved by Accountant and forwarded to Super Admin for final approval.',
                    'data' => $payment,
                ]);
            }

            // Super Admin final approval: only when stage is 'admin_pending'
            if ($stage !== 'admin_pending') {
                return response()->json([
                    'status' => false,
                    'message' => 'This invoice must be approved by Accountant first.',
                ], 403);
            }

            $payment->approval_stage = 'approved';
            $payment->status = 'cleared';
            $payment->verified_by = $user?->id;
            $payment->verified_by_name = $user?->name ?: 'Super Admin';
            $payment->verified_at = now();
            $payment->rejection_reason = null;
            $payment->approval_action_note = 'Approved by Super Admin (' . ($user?->name ?: 'Admin') . ')';
            if ($payment->payment_mode === 'cheque') {
                $payment->cheque_status = 'cleared';
            }
            $payment->save();

            if ($payment->deal) {
                $payment->deal->recalculateFinancials();
            }

            $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

            $requesterId = $payment->recorded_by ?? $payment->deal?->sales_executive_id ?? $payment->deal?->created_by;
            if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                $dealLabel = $payment->deal?->deal_number ? "Deal #{$payment->deal->deal_number}" : "Invoice #{$payment->invoice_no}";
                $amountDisplay = '₹' . number_format((float) $payment->amount, 0);
                app(NotificationService::class)->sendToUser(
                    (int) $requesterId,
                    'Invoice Approved — PDF Unlocked',
                    "Your invoice/payment ({$amountDisplay}) for {$dealLabel} has been approved by Super Admin.",
                    'invoice_approved',
                    'deal_payment',
                    (int) $payment->id,
                    ['payment_id' => $payment->id, 'deal_id' => $payment->deal_id]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Invoice approved by Super Admin and deal balance updated.',
                'data' => $payment,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@approveInvoice error: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to approve invoice.'], 500);
        }
    }

    /**
     * Reject a pending Generated Invoice / Payment at Accountant or Super Admin stage.
     */
    public function rejectInvoice(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $payment = DealPayment::with('deal')->find($id);
            if (!$payment) {
                return response()->json(['status' => false, 'message' => 'Invoice / payment not found'], 404);
            }

            $stage = strtolower((string) ($payment->approval_stage ?? 'approved'));
            if (!in_array($stage, ['accountant_pending', 'admin_pending'], true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'This invoice is not pending approval.',
                ], 422);
            }

            $roleNorm = $user ? strtolower(str_replace([' ', '-'], '_', trim((string) $user->role))) : '';
            $isSuperAdmin = in_array($roleNorm, ['admin', 'super_admin'], true);
            $isAccountant = in_array($roleNorm, ['accountant', 'accounts', 'accounts_manager', 'cashier'], true);

            if (!$isSuperAdmin && !$isAccountant) {
                return response()->json(['status' => false, 'message' => 'Unauthorized to reject invoices.'], 403);
            }
            if ($isAccountant && !$isSuperAdmin && $stage !== 'accountant_pending') {
                return response()->json(['status' => false, 'message' => 'Unauthorized for this approval stage.'], 403);
            }
            if ($isSuperAdmin && $stage !== 'admin_pending') {
                return response()->json(['status' => false, 'message' => 'This invoice must be reviewed by Accountant first.'], 403);
            }

            $actorRoleLabel = $isSuperAdmin ? 'Super Admin' : 'Accountant';
            $actorName = $user?->name ?: $actorRoleLabel;
            $reason = trim((string) ($request->input('reason') ?? ''));

            $payment->approval_stage = 'rejected';
            $payment->status = 'rejected';
            $payment->rejection_reason = $reason ?: 'Invoice rejected';
            $payment->approval_action_note = "Rejected by {$actorRoleLabel} ({$actorName})" . ($reason && $reason !== 'Invoice rejected' ? " - {$reason}" : '');
            $payment->verified_by = $user?->id;
            $payment->verified_by_name = $actorName;
            $payment->verified_at = now();
            $payment->save();

            if ($payment->deal) {
                $payment->deal->recalculateFinancials();
            }

            $payment->load(['deal', 'lead', 'recordedBy', 'verifiedBy']);

            $requesterId = $payment->recorded_by ?? $payment->deal?->sales_executive_id ?? $payment->deal?->created_by;
            if ($requesterId && (int) $requesterId !== (int) ($user?->id ?? 0)) {
                $dealLabel = $payment->deal?->deal_number ? "Deal #{$payment->deal->deal_number}" : "Invoice #{$payment->invoice_no}";
                $amountDisplay = '₹' . number_format((float) $payment->amount, 0);
                app(NotificationService::class)->sendToUser(
                    (int) $requesterId,
                    'Invoice / Payment Rejected',
                    "Your invoice/payment ({$amountDisplay}) for {$dealLabel} was rejected by {$actorRoleLabel}." . ($reason ? " Reason: {$reason}" : ''),
                    'invoice_rejected',
                    'deal_payment',
                    (int) $payment->id,
                    ['payment_id' => $payment->id, 'deal_id' => $payment->deal_id]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Invoice rejected.',
                'data' => $payment,
            ]);
        } catch (\Throwable $e) {
            Log::error('DealPaymentController@rejectInvoice error: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to reject invoice.'], 500);
        }
    }
}
