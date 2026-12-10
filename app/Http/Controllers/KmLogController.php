<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\KmLog;
use App\Models\KmPayment;
use App\Models\KmSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class KmLogController extends Controller
{
    /**
     * Normalize role string for reliable role comparisons.
     */
    private function normalizeUserRole($user): string
    {
        if (!$user) {
            return '';
        }

        $raw = $user->role instanceof \BackedEnum ? $user->role->value : (string) $user->role;

        return strtolower(str_replace([' ', '-', '_'], '', trim($raw)));
    }

    private function isAdminRole(string $role): bool
    {
        return in_array($role, ['superadmin', 'admin'], true);
    }

    private function isSalesManagerRole(string $role): bool
    {
        return $role === 'salesmanager';
    }

    private function isSalesExecutiveRole(string $role): bool
    {
        return $role === 'salesexecutive';
    }

    /**
     * Get the current per-KM reimbursement rate.
     */
    public function getRate(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isAdminRole($role) && !$this->isSalesManagerRole($role) && !$this->isSalesExecutiveRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to view the KM rate.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'message' => 'Per-KM rate retrieved successfully',
                'data' => [
                    'per_km_rate' => KmSetting::currentRate(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('KmLogController@getRate error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to fetch KM rate.',
            ], 500);
        }
    }

    /**
     * Update the global per-KM rate for future KM log entries (Admin only).
     */
    public function updateRate(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isAdminRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin can update the per-KM price.',
                ], 403);
            }

            $validated = $request->validate([
                'per_km_rate' => 'required|numeric|min:0|max:99999.99',
            ]);

            $rate = round((float) $validated['per_km_rate'], 2);

            KmSetting::create([
                'per_km_rate' => $rate,
                'updated_by' => $user?->id,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Per-KM rate updated successfully!',
                'data' => [
                    'per_km_rate' => $rate,
                ],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('KmLogController@updateRate error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to update per-KM rate.',
            ], 500);
        }
    }

    /**
     * List consolidated per-executive KM summaries with server-side filtering & pagination (Admin & Sales Manager).
     */
    public function summary(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isAdminRole($role) && !$this->isSalesManagerRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to view executive KM summaries.',
                ], 403);
            }

            $baseQuery = KmLog::query()
                ->leftJoin('users', 'km_logs.user_id', '=', 'users.id');

            if ($request->filled('user_id') && strtolower((string) $request->user_id) !== 'all') {
                $baseQuery->where('km_logs.user_id', (int) $request->user_id);
            }
            if ($request->filled('from_date')) {
                $baseQuery->whereDate('km_logs.date', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $baseQuery->whereDate('km_logs.date', '<=', $request->to_date);
            }
            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $baseQuery->where(function ($q) use ($search) {
                    $q->where('km_logs.remark', 'like', "%{$search}%")
                        ->orWhere('km_logs.user_name', 'like', "%{$search}%")
                        ->orWhere('users.name', 'like', "%{$search}%")
                        ->orWhere('km_logs.date', 'like', "%{$search}%");
                });
            }

            // Compute total KM across matching logs before status grouping filter
            $statusFilter = strtolower(trim((string) $request->get('status', $request->get('payment_status', 'all'))));
            if ($statusFilter === 'paid' || $statusFilter === 'unpaid') {
                // Keep total KM aligned with summary rows when filtering inside grouped view if needed
            }

            $groupedQuery = (clone $baseQuery)
                ->selectRaw("
                    km_logs.user_id,
                    COALESCE(MAX(users.name), MAX(km_logs.user_name), 'Sales Executive') as user_name,
                    COUNT(km_logs.id) as total_entries,
                    ROUND(COALESCE(SUM(km_logs.km), 0), 1) as total_km,
                    ROUND(COALESCE(SUM(km_logs.amount), 0), 2) as total_amount,
                    ROUND(COALESCE(SUM(CASE WHEN km_logs.payment_status = 'paid' THEN km_logs.km ELSE 0 END), 0), 1) as paid_km,
                    ROUND(COALESCE(SUM(CASE WHEN km_logs.payment_status = 'paid' THEN km_logs.amount ELSE 0 END), 0), 2) as paid_amount,
                    ROUND(COALESCE(SUM(CASE WHEN km_logs.payment_status IS NULL OR km_logs.payment_status != 'paid' THEN km_logs.km ELSE 0 END), 0), 1) as unpaid_km,
                    ROUND(COALESCE(SUM(CASE WHEN km_logs.payment_status IS NULL OR km_logs.payment_status != 'paid' THEN km_logs.amount ELSE 0 END), 0), 2) as unpaid_amount,
                    MAX(km_logs.date) as latest_date
                ")
                ->groupBy('km_logs.user_id');

            $wrappedQuery = DB::query()->fromSub($groupedQuery, 'exec_summary');

            if ($statusFilter === 'unpaid') {
                $wrappedQuery->where('unpaid_km', '>', 0);
            } elseif ($statusFilter === 'paid') {
                $wrappedQuery->where('unpaid_km', '=', 0)->where('paid_km', '>', 0);
            } elseif ($statusFilter === 'partial') {
                $wrappedQuery->where('unpaid_km', '>', 0)->where('paid_km', '>', 0);
            }

            $overallTotalKm = round((float) (clone $wrappedQuery)->sum('total_km'), 1);

            $perPage = (int) $request->get('per_page', 10);
            $perPage = $perPage > 0 ? min($perPage, 100) : 10;

            $paginated = $wrappedQuery
                ->orderByDesc('latest_date')
                ->orderBy('user_name')
                ->paginate($perPage);

            $items = collect($paginated->items())->map(function ($row) {
                $paidKm = (float) $row->paid_km;
                $unpaidKm = (float) $row->unpaid_km;
                $overallStatus = 'Unpaid';
                if ($unpaidKm <= 0 && $paidKm > 0) {
                    $overallStatus = 'Paid';
                } elseif ($unpaidKm > 0 && $paidKm > 0) {
                    $overallStatus = 'Partial';
                }

                return [
                    'user_id' => $row->user_id,
                    'user_name' => $row->user_name,
                    'total_entries' => (int) $row->total_entries,
                    'total_km' => (float) $row->total_km,
                    'total_amount' => (float) $row->total_amount,
                    'paid_km' => $paidKm,
                    'paid_amount' => (float) $row->paid_amount,
                    'unpaid_km' => $unpaidKm,
                    'unpaid_amount' => (float) $row->unpaid_amount,
                    'latest_date' => $row->latest_date,
                    'overall_status' => $overallStatus,
                ];
            })->values();

            return response()->json([
                'status' => true,
                'message' => 'KM executive summaries retrieved successfully',
                'per_km_rate' => KmSetting::currentRate(),
                'total_km' => $overallTotalKm,
                'data' => $items,
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('KmLogController@summary error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching KM summary.',
            ], 500);
        }
    }

    /**
     * List KM travel logs (Super Admin & Sales Manager view all; Sales Executive sees own entries only).
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isAdminRole($role) && !$this->isSalesManagerRole($role) && !$this->isSalesExecutiveRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to view KM travel logs.',
                ], 403);
            }

            $query = KmLog::with([
                'user:id,name,role',
                'payment:id,payment_type,payment_date,reference_no,remark',
            ]);

            if ($this->isSalesExecutiveRole($role)) {
                $query->where('user_id', $user->id);
            } elseif ($request->filled('user_id') && strtolower((string) $request->user_id) !== 'all') {
                $query->where('user_id', (int) $request->user_id);
            }

            if ($request->filled('payment_status') && strtolower((string) $request->payment_status) !== 'all') {
                $statusVal = strtolower(trim((string) $request->payment_status));
                if ($statusVal === 'unpaid') {
                    $query->where(function ($q) {
                        $q->whereNull('payment_status')->orWhere('payment_status', 'unpaid');
                    });
                } else {
                    $query->where('payment_status', $statusVal);
                }
            }

            if ($request->filled('from_date')) {
                $query->whereDate('date', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $query->whereDate('date', '<=', $request->to_date);
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('remark', 'like', "%{$search}%")
                        ->orWhere('user_name', 'like', "%{$search}%")
                        ->orWhere('date', 'like', "%{$search}%")
                        ->orWhere('km', 'like', "%{$search}%")
                        ->orWhereHas('payment', function ($pq) use ($search) {
                            $pq->where('reference_no', 'like', "%{$search}%")
                                ->orWhere('payment_type', 'like', "%{$search}%");
                        });
                });
            }

            $summaryRow = (clone $query)->selectRaw("
                COUNT(*) as total_entries,
                ROUND(COALESCE(SUM(km), 0), 1) as total_km,
                ROUND(COALESCE(SUM(amount), 0), 2) as total_amount,
                SUM(CASE WHEN payment_status IS NULL OR payment_status != 'paid' THEN 1 ELSE 0 END) as unpaid_count,
                ROUND(COALESCE(SUM(CASE WHEN payment_status IS NULL OR payment_status != 'paid' THEN km ELSE 0 END), 0), 1) as unpaid_km,
                ROUND(COALESCE(SUM(CASE WHEN payment_status IS NULL OR payment_status != 'paid' THEN amount ELSE 0 END), 0), 2) as unpaid_amount,
                ROUND(COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN amount ELSE 0 END), 0), 2) as paid_amount
            ")->first();

            $filteredSummary = [
                'total_entries' => (int) ($summaryRow->total_entries ?? 0),
                'total_km' => (float) ($summaryRow->total_km ?? 0),
                'total_amount' => (float) ($summaryRow->total_amount ?? 0),
                'unpaid_count' => (int) ($summaryRow->unpaid_count ?? 0),
                'unpaid_km' => (float) ($summaryRow->unpaid_km ?? 0),
                'unpaid_amount' => (float) ($summaryRow->unpaid_amount ?? 0),
                'paid_amount' => (float) ($summaryRow->paid_amount ?? 0),
            ];

            $ordered = $query->orderByDesc('date')->orderByDesc('id');
            $currentRate = KmSetting::currentRate();

            $isAll = strtolower((string) $request->get('per_page', '')) === 'all' || $request->boolean('all');
            $perPage = (int) $request->get('per_page', 10);
            if (!$isAll) {
                $perPage = $perPage > 0 ? min($perPage, 100) : 10;
                $paginated = $ordered->paginate($perPage);
                $items = collect($paginated->items())->map(fn ($item) => $this->formatLog($item))->values();

                $execUser = ($request->filled('user_id') && strtolower((string) $request->user_id) !== 'all')
                    ? User::select('id', 'name', 'role')->find((int) $request->user_id)
                    : null;

                return response()->json([
                    'status' => true,
                    'message' => 'KM travel logs retrieved successfully',
                    'per_km_rate' => $currentRate,
                    'executive' => $execUser,
                    'summary' => $filteredSummary,
                    'data' => $items,
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                    ],
                ]);
            }

            $logs = $ordered->get()->map(fn ($item) => $this->formatLog($item))->values();

            return response()->json([
                'status' => true,
                'message' => 'KM travel logs retrieved successfully',
                'per_km_rate' => $currentRate,
                'summary' => $filteredSummary,
                'data' => $logs,
                'total' => $logs->count(),
                'total_km' => $filteredSummary['total_km'],
            ]);
        } catch (\Throwable $e) {
            Log::error('KmLogController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching KM logs.',
            ], 500);
        }
    }

    /**
     * Store a new KM entry (Restricted strictly to Sales Executives; locks active per-KM rate).
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isSalesExecutiveRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Sales Executives can log KM travel entries.',
                ], 403);
            }

            $validated = $request->validate([
                'date' => 'required|date',
                'km' => 'required|numeric|min:0.1|max:999999.9',
                'remark' => 'required|string|max:1000',
            ]);

            $rate = KmSetting::currentRate();
            $km = round((float) $validated['km'], 1);
            $amount = round($km * $rate, 2);

            $log = KmLog::create([
                'user_id' => $user->id,
                'user_name' => $user->name,
                'date' => $validated['date'],
                'km' => $km,
                'rate_per_km' => $rate,
                'amount' => $amount,
                'payment_status' => 'unpaid',
                'remark' => trim($validated['remark']),
            ]);

            $log->load(['user:id,name,role', 'payment:id,payment_type,payment_date,reference_no,remark']);

            return response()->json([
                'status' => true,
                'message' => 'KM entry logged successfully!',
                'data' => $this->formatLog($log),
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('KmLogController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while saving KM entry.',
            ], 500);
        }
    }

    /**
     * Display a single KM log entry.
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            $log = KmLog::with(['user:id,name,role', 'payment:id,payment_type,payment_date,reference_no,remark'])->find($id);
            if (!$log) {
                return response()->json([
                    'status' => false,
                    'message' => 'KM entry not found',
                ], 404);
            }

            $canView = $this->isAdminRole($role)
                || $this->isSalesManagerRole($role)
                || ($this->isSalesExecutiveRole($role) && (int) $log->user_id === (int) $user?->id);

            if (!$canView) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to view this KM entry.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'message' => 'KM entry retrieved successfully',
                'data' => $this->formatLog($log),
            ]);
        } catch (\Throwable $e) {
            Log::error('KmLogController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching KM entry.',
            ], 500);
        }
    }

    /**
     * Update an existing unpaid KM log entry (Super Admin or owning Sales Executive).
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            $log = KmLog::find($id);
            if (!$log) {
                return response()->json([
                    'status' => false,
                    'message' => 'KM entry not found',
                ], 404);
            }

            $canModify = $this->isAdminRole($role)
                || ($this->isSalesExecutiveRole($role) && (int) $log->user_id === (int) $user?->id);

            if (!$canModify) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to update this KM entry.',
                ], 403);
            }

            if ($log->payment_status === 'paid') {
                return response()->json([
                    'status' => false,
                    'message' => 'Paid KM entry cannot be edited.',
                ], 422);
            }

            $validated = $request->validate([
                'date' => 'sometimes|required|date',
                'km' => 'sometimes|required|numeric|min:0.1|max:999999.9',
                'remark' => 'sometimes|required|string|max:1000',
            ]);

            if (array_key_exists('km', $validated)) {
                $km = round((float) $validated['km'], 1);
                $validated['km'] = $km;
                $validated['amount'] = round($km * (float) ($log->rate_per_km ?? 0), 2);
            }
            if (array_key_exists('remark', $validated)) {
                $validated['remark'] = trim($validated['remark']);
            }

            $log->update($validated);
            $log->load(['user:id,name,role', 'payment:id,payment_type,payment_date,reference_no,remark']);

            return response()->json([
                'status' => true,
                'message' => 'KM entry updated successfully!',
                'data' => $this->formatLog($log),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('KmLogController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating KM entry.',
            ], 500);
        }
    }

    /**
     * Delete an unpaid KM log entry (Super Admin or owning Sales Executive).
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            $log = KmLog::find($id);
            if (!$log) {
                return response()->json([
                    'status' => false,
                    'message' => 'KM entry not found',
                ], 404);
            }

            $canDelete = $this->isAdminRole($role)
                || ($this->isSalesExecutiveRole($role) && (int) $log->user_id === (int) $user?->id);

            if (!$canDelete) {
                return response()->json([
                    'status' => false,
                    'message' => 'You are not authorized to delete this KM entry.',
                ], 403);
            }

            if ($log->payment_status === 'paid') {
                return response()->json([
                    'status' => false,
                    'message' => 'Paid KM entry cannot be deleted.',
                ], 422);
            }

            $log->delete();

            return response()->json([
                'status' => true,
                'message' => 'KM entry deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('KmLogController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting KM entry.',
            ], 500);
        }
    }

    /**
     * Process payment for selected KM entries or date range for a Sales Executive (Admin only).
     */
    public function processPayment(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $role = $this->normalizeUserRole($user);

            if (!$this->isAdminRole($role)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin can process KM travel payments.',
                ], 403);
            }

            $validated = $request->validate([
                'user_id' => 'required|exists:users,id',
                'payment_type' => 'required|string|max:50',
                'payment_date' => 'required|date',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'search' => 'nullable|string|max:255',
                'log_ids' => 'nullable|array',
                'log_ids.*' => 'integer|exists:km_logs,id',
                'reference_no' => 'nullable|string|max:100',
                'remark' => 'nullable|string|max:1000',
            ]);

            $targetUser = User::findOrFail($validated['user_id']);

            $result = DB::transaction(function () use ($validated, $targetUser, $user) {
                $logsQuery = KmLog::where('user_id', $targetUser->id)
                    ->where(function ($q) {
                        $q->whereNull('payment_status')->orWhere('payment_status', '!=', 'paid');
                    });

                if (!empty($validated['log_ids'])) {
                    $logsQuery->whereIn('id', $validated['log_ids']);
                } else {
                    if (!empty($validated['from_date'])) {
                        $logsQuery->whereDate('date', '>=', $validated['from_date']);
                    }
                    if (!empty($validated['to_date'])) {
                        $logsQuery->whereDate('date', '<=', $validated['to_date']);
                    }
                    if (!empty($validated['search'])) {
                        $search = trim((string) $validated['search']);
                        $logsQuery->where(function ($q) use ($search) {
                            $q->where('remark', 'like', "%{$search}%")
                                ->orWhere('date', 'like', "%{$search}%")
                                ->orWhere('km', 'like', "%{$search}%");
                        });
                    }
                }

                $logs = $logsQuery->lockForUpdate()->get();
                if ($logs->isEmpty()) {
                    return null;
                }

                $totalKm = round((float) $logs->sum('km'), 1);
                $totalAmount = round((float) $logs->sum('amount'), 2);
                $minDate = $logs->min('date');
                $maxDate = $logs->max('date');

                $payment = KmPayment::create([
                    'user_id' => $targetUser->id,
                    'user_name' => $targetUser->name,
                    'from_date' => $validated['from_date'] ?? ($minDate ? $minDate->format('Y-m-d') : null),
                    'to_date' => $validated['to_date'] ?? ($maxDate ? $maxDate->format('Y-m-d') : null),
                    'total_km' => $totalKm,
                    'total_amount' => $totalAmount,
                    'payment_type' => trim($validated['payment_type']),
                    'payment_date' => $validated['payment_date'],
                    'reference_no' => !empty($validated['reference_no']) ? trim($validated['reference_no']) : null,
                    'remark' => !empty($validated['remark']) ? trim($validated['remark']) : null,
                    'paid_by' => $user?->id,
                ]);

                KmLog::whereIn('id', $logs->pluck('id')->all())->update([
                    'payment_status' => 'paid',
                    'km_payment_id' => $payment->id,
                ]);

                return [
                    'payment' => $payment,
                    'paid_count' => $logs->count(),
                ];
            });

            if (!$result) {
                return response()->json([
                    'status' => false,
                    'message' => 'No unpaid KM entries found for the selected period.',
                ], 422);
            }

            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'KM Logs',
                'action' => 'payment',
                'detail' => "Paid Rs. " . number_format($result['payment']->total_amount, 2) . " ({$result['payment']->total_km} KM, {$result['paid_count']} entries) to {$targetUser->name} via {$result['payment']->payment_type}.",
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'KM travel payment completed successfully!',
                'data' => $result['payment'],
                'paid_count' => $result['paid_count'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('KmLogController@processPayment error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to complete KM travel payment.',
            ], 500);
        }
    }

    /**
     * Format log response consistently for the frontend.
     */
    private function formatLog(KmLog $log): array
    {
        return [
            'id' => $log->id,
            'user_id' => $log->user_id,
            'user_name' => $log->user?->name ?? $log->user_name ?? 'Sales Executive',
            'date' => $log->date ? $log->date->format('Y-m-d') : null,
            'km' => (float) $log->km,
            'rate_per_km' => (float) ($log->rate_per_km ?? 0),
            'amount' => (float) ($log->amount ?? 0),
            'payment_status' => $log->payment_status ?: 'unpaid',
            'km_payment_id' => $log->km_payment_id,
            'payment' => $log->payment ? [
                'id' => $log->payment->id,
                'payment_type' => $log->payment->payment_type,
                'payment_date' => $log->payment->payment_date?->format('Y-m-d'),
                'reference_no' => $log->payment->reference_no,
                'remark' => $log->payment->remark,
            ] : null,
            'remark' => $log->remark,
            'created_at' => $log->created_at?->toIso8601String(),
            'updated_at' => $log->updated_at?->toIso8601String(),
        ];
    }
}
