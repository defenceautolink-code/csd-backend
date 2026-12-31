<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Deal;
use App\Models\DiscountApproval;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadStatus;
use App\Models\Quotation;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DiscountApprovalController extends Controller
{
    /**
     * Apply role-based scoping to a DiscountApproval query.
     * Sales Manager sees only their team's / assigned discount requests;
     * Sales Executive sees only their own requests;
     * Super Admin sees all.
     */
    private function scopeApprovalsForUser($query, ?User $user, bool $pendingOnly = false)
    {
        if ($this->isSalesManagerRole($user)) {
            $execIds = $this->getScopedTeamUserIds($user, false);
            $query->where(function ($q) use ($user, $execIds) {
                $q->where('sales_manager_id', $user->id);
                if (!empty($execIds)) {
                    $q->orWhereIn('requested_by', $execIds)
                      ->orWhereHas('lead', fn ($lq) => $lq->whereIn('assigned_to', $execIds))
                      ->orWhereHas('deal', fn ($dq) => $dq->whereIn('sales_executive_id', $execIds));
                }
            });
            if ($pendingOnly) {
                $query->where('approval_stage', 'manager_pending');
            }
            return $query;
        }

        if ($this->isSalesExecutiveRole($user)) {
            $query->where('requested_by', $user->id);
            return $query;
        }

        // Super Admin pending queue only shows Level-2 items (approved by Manager or routed directly)
        if ($pendingOnly) {
            $query->where(function ($q) {
                $q->where('approval_stage', 'admin_pending')
                  ->orWhereNull('approval_stage');
            });
        }

        return $query;
    }

    /**
     * Get list of pending discount approvals for the current role's queue.
     * Endpoint: GET /api/discount-approvals/pending
     */
    public function pending(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);

            $query = DiscountApproval::with([
                'lead.brand',
                'lead.model',
                'lead.variant',
                'deal',
                'requestedByUser',
                'salesManager:id,name,role',
                'managerActionByUser:id,name,role',
                'actionByUser',
            ])->pending()->latest('id');

            $this->scopeApprovalsForUser($query, $user, true);

            if ($request->filled('lead_id')) {
                $query->where('lead_id', $request->lead_id);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('reason', 'like', "%{$search}%")
                      ->orWhereHas('deal', function ($dq) use ($search) {
                          $dq->where('deal_number', 'like', "%{$search}%");
                      })
                      ->orWhereHas('lead', function ($lq) use ($search) {
                          $lq->where('name', 'like', "%{$search}%")
                             ->orWhere('phone', 'like', "%{$search}%")
                             ->orWhere('model_variant', 'like', "%{$search}%");
                      })
                      ->orWhereHas('requestedByUser', function ($uq) use ($search) {
                          $uq->where('name', 'like', "%{$search}%");
                      });
                });
            }

            $perPageParam = $request->get('per_page');
            if ($perPageParam !== 'all' && ($request->filled('per_page') || $request->filled('page'))) {
                $perPage = (int) ($perPageParam ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->paginate($perPage);
                $formattedItems = collect($paginated->items())->map(fn ($approval) => $this->formatApprovalItem($approval));

                return response()->json([
                    'status' => true,
                    'data' => $formattedItems,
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

            $formatted = $query->get()->map(fn ($approval) => $this->formatApprovalItem($approval));

            return response()->json([
                'status' => true,
                'data' => $formatted,
            ]);
        } catch (\Throwable $e) {
            Log::error('DiscountApprovalController@pending error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching pending discount approvals.',
            ], 500);
        }
    }

    /**
     * List all discount approvals with filtering & pagination.
     * Endpoint: GET /api/discount-approvals
     */
    public function index(Request $request)
    {
        try {
            $user = $this->currentAuthUser($request);

            $query = DiscountApproval::with([
                'lead.brand',
                'lead.model',
                'lead.variant',
                'deal',
                'requestedByUser',
                'salesManager:id,name,role',
                'managerActionByUser:id,name,role',
                'actionByUser',
            ])->latest('id');

            $this->scopeApprovalsForUser($query, $user, false);

            if ($request->filled('status')) {
                $status = strtolower($request->status);
                if (in_array($status, ['pending', 'approved', 'rejected'])) {
                    $query->where('status', $status);
                }
            }

            if ($request->filled('approval_stage')) {
                $stage = strtolower($request->approval_stage);
                if (in_array($stage, ['manager_pending', 'admin_pending', 'approved', 'rejected'])) {
                    $query->where('approval_stage', $stage);
                }
            }

            if ($request->filled('lead_id')) {
                $query->where('lead_id', $request->lead_id);
            }

            if ($request->filled('requested_by')) {
                $query->where('requested_by', $request->requested_by);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('reason', 'like', "%{$search}%")
                      ->orWhereHas('deal', function ($dq) use ($search) {
                          $dq->where('deal_number', 'like', "%{$search}%");
                      })
                      ->orWhereHas('lead', function ($lq) use ($search) {
                          $lq->where('name', 'like', "%{$search}%")
                             ->orWhere('phone', 'like', "%{$search}%")
                             ->orWhere('model_variant', 'like', "%{$search}%");
                      })
                      ->orWhereHas('requestedByUser', function ($uq) use ($search) {
                          $uq->where('name', 'like', "%{$search}%");
                      });
                });
            }

            $perPage = (int) $request->get('per_page', 0);
            if ($perPage > 0 || $request->filled('page')) {
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->paginate($perPage);

                $formattedItems = collect($paginated->items())->map(fn ($item) => $this->formatApprovalItem($item));

                return response()->json([
                    'status' => true,
                    'message' => 'Discount approvals retrieved successfully',
                    'data' => $formattedItems,
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                    ],
                ]);
            }

            $formatted = $query->get()->map(fn ($approval) => $this->formatApprovalItem($approval));

            return response()->json([
                'status' => true,
                'message' => 'Discount approvals retrieved successfully',
                'data' => $formatted,
            ]);
        } catch (\Throwable $e) {
            Log::error('DiscountApprovalController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching discount approvals.',
            ], 500);
        }
    }

    /**
     * Get single discount approval details.
     * Endpoint: GET /api/discount-approvals/{id}
     */
    public function show($id)
    {
        try {
            $user = $this->currentAuthUser();
            $approval = DiscountApproval::with([
                'lead.brand',
                'lead.model',
                'lead.variant',
                'deal',
                'followUp',
                'requestedByUser',
                'salesManager:id,name,role',
                'managerActionByUser:id,name,role',
                'actionByUser',
            ])->find($id);

            if (!$approval) {
                return response()->json([
                    'status' => false,
                    'message' => 'Discount approval record not found.',
                ], 404);
            }

            if (
                ($this->isSalesManagerRole($user) && (int) $approval->sales_manager_id !== (int) $user->id && !$this->canAccessTeamRecord($user, $approval->requested_by, $approval->lead?->assigned_to, $approval->deal?->sales_executive_id))
                || ($this->isSalesExecutiveRole($user) && (int) $approval->requested_by !== (int) $user->id)
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to view this discount approval.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'data' => $this->formatApprovalItem($approval, true),
            ]);
        } catch (\Throwable $e) {
            Log::error('DiscountApprovalController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching discount approval details.',
            ], 500);
        }
    }

    /**
     * Approve or Reject a discount request (2-level workflow: Sales Manager -> Super Admin).
     * Endpoint: POST /api/discount-approvals/{id}/action
     */
    public function action(Request $request, $id)
    {
        try {
            $user = $this->currentAuthUser($request);

            // Only Super Admin and Sales Manager may approve/reject
            if ($user && !$this->isSuperAdminRole($user) && !$this->isSalesManagerRole($user)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized. Only Sales Manager or Super Admin can approve or reject discount requests.',
                ], 403);
            }

            $request->validate([
                'action' => 'required|string|in:approve,reject,approved,rejected',
                'remarks' => 'nullable|string|max:5000',
            ]);

            $action = strtolower(trim($request->action));
            $isApprove = in_array($action, ['approve', 'approved']);

            $approval = DiscountApproval::with(['lead', 'deal', 'requestedByUser'])->find($id);
            if (!$approval) {
                return response()->json([
                    'status' => false,
                    'message' => 'Discount approval request not found.',
                ], 404);
            }

            if ($approval->status !== 'pending') {
                return response()->json([
                    'status' => false,
                    'message' => "This discount request has already been {$approval->status}.",
                ], 422);
            }

            $lead = $approval->lead;
            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Associated lead record not found.',
                ], 404);
            }

            $userId = $user ? $user->id : (User::where('role', 'Super Admin')->first()?->id ?? User::first()?->id);
            $actorName = $user?->name ?? 'Manager / Admin';
            $remarks = $request->input('remarks');
            $isManagerActor = $this->isSalesManagerRole($user);

            // Level-1 Sales Manager validation
            if ($isManagerActor) {
                $isTeamTarget = ((int) $approval->sales_manager_id === (int) $user->id)
                    || $this->canAccessTeamRecord($user, $approval->requested_by, $lead->assigned_to, $approval->deal?->sales_executive_id);

                if (!$isTeamTarget || $approval->approval_stage !== 'manager_pending') {
                    return response()->json([
                        'status' => false,
                        'message' => 'This discount request is not awaiting your Sales Manager approval.',
                    ], 403);
                }
            } elseif (($approval->approval_stage ?? 'admin_pending') === 'manager_pending') {
                // Super Admin cannot bypass Level-1 while still pending manager review
                return response()->json([
                    'status' => false,
                    'message' => 'This discount request must be approved by the assigned Sales Manager before Admin approval.',
                ], 422);
            }

            $actionMessage = '';

            DB::transaction(function () use ($approval, $lead, $userId, $actorName, $remarks, $isApprove, $isManagerActor, &$actionMessage) {
                if ($isManagerActor) {
                    $approval->manager_action_by = $userId;
                    $approval->manager_action_at = now();
                    $approval->manager_remarks = $remarks;

                    if ($isApprove) {
                        // Level-1 Approve -> Advance to Super Admin queue; Deal stays discount_pending
                        $approval->approval_stage = 'admin_pending';
                        $approval->status = 'pending';
                        $approval->save();

                        $actionMessage = 'Discount approved at Manager level and forwarded to Super Admin for final approval.';
                        return;
                    }

                    // Level-1 Reject -> Immediately finalize as rejected and restore original deal price
                    $approval->approval_stage = 'rejected';
                    $approval->status = 'rejected';
                    $approval->action_by = $userId;
                    $approval->action_at = now();
                    $approval->remarks = $remarks;
                    $approval->save();

                    $this->applyRejectedDiscountToDealAndLead($approval, $lead, $userId, $actorName, 'Sales Manager');
                    $actionMessage = $approval->deal_id
                        ? 'Discount rejected by Sales Manager. Discount removed and original deal price restored.'
                        : 'Discount request has been rejected by Sales Manager.';
                    return;
                }

                // Level-2 Super Admin Final Approval / Rejection
                $approval->approval_stage = $isApprove ? 'approved' : 'rejected';
                $approval->status = $isApprove ? 'approved' : 'rejected';
                $approval->action_by = $userId;
                $approval->action_at = now();
                $approval->remarks = $remarks;
                $approval->save();

                if ($isApprove) {
                    $this->applyApprovedDiscountToDealAndLead($approval, $lead, $userId, $actorName, 'Super Admin');
                    $actionMessage = $approval->deal_id
                        ? 'Discount approved! Deal is now confirmed as Booking Done.'
                        : 'Discount request has been approved successfully.';
                } else {
                    $this->applyRejectedDiscountToDealAndLead($approval, $lead, $userId, $actorName, 'Super Admin');
                    $actionMessage = $approval->deal_id
                        ? 'Discount rejected. Discount removed and original deal price restored.'
                        : 'Discount request has been rejected.';
                }
            });

            $approval->refresh()->load(['lead', 'deal', 'requestedByUser', 'salesManager:id,name,role', 'managerActionByUser:id,name,role', 'actionByUser']);

            $notifier = app(NotificationService::class);
            $requesterId = $approval->requested_by ?? $approval->deal?->sales_executive_id ?? $lead->assigned_to;
            $dealLabel = $approval->deal?->deal_number ? "Deal #{$approval->deal->deal_number}" : "Inquiry #{$lead->id}";
            $discountDisplay = '₹' . number_format((float) $approval->discount_amount, 0);

            if ($isManagerActor) {
                if ($isApprove) {
                    $notifier->sendToRoles(
                        [UserRole::SUPER_ADMIN->value],
                        'Final Discount Approval Needed',
                        "{$dealLabel} discount ({$discountDisplay}) approved by Manager {$actorName}. Awaiting your final approval.",
                        'discount_admin_pending',
                        'discount_approval',
                        (int) $approval->id,
                        ['approval_id' => $approval->id, 'deal_id' => $approval->deal_id, 'lead_id' => $approval->lead_id],
                        $userId ? (int) $userId : null
                    );

                    if ($requesterId && (int) $requesterId !== (int) $userId) {
                        $notifier->sendToUser(
                            (int) $requesterId,
                            'Discount Approved by Manager',
                            "Your discount request ({$discountDisplay}) for {$dealLabel} was approved by {$actorName} and forwarded to Super Admin.",
                            'discount_manager_approved',
                            'discount_approval',
                            (int) $approval->id,
                            ['approval_id' => $approval->id, 'deal_id' => $approval->deal_id, 'lead_id' => $approval->lead_id]
                        );
                    }
                } elseif ($requesterId && (int) $requesterId !== (int) $userId) {
                    $notifier->sendToUser(
                        (int) $requesterId,
                        'Discount Rejected',
                        "Your discount request ({$discountDisplay}) for {$dealLabel} was rejected by {$actorName}." . ($remarks ? " Reason: {$remarks}" : ''),
                        'discount_rejected',
                        'discount_approval',
                        (int) $approval->id,
                        ['approval_id' => $approval->id, 'deal_id' => $approval->deal_id, 'lead_id' => $approval->lead_id]
                    );
                }
            } else {
                if ($requesterId && (int) $requesterId !== (int) $userId) {
                    if ($isApprove) {
                        $notifier->sendToUser(
                            (int) $requesterId,
                            'Discount Approved',
                            "Your discount request ({$discountDisplay}) for {$dealLabel} has been approved by {$actorName}.",
                            'discount_approved',
                            'discount_approval',
                            (int) $approval->id,
                            ['approval_id' => $approval->id, 'deal_id' => $approval->deal_id, 'lead_id' => $approval->lead_id]
                        );
                    } else {
                        $notifier->sendToUser(
                            (int) $requesterId,
                            'Discount Rejected',
                            "Your discount request ({$discountDisplay}) for {$dealLabel} was rejected by {$actorName}." . ($remarks ? " Reason: {$remarks}" : ''),
                            'discount_rejected',
                            'discount_approval',
                            (int) $approval->id,
                            ['approval_id' => $approval->id, 'deal_id' => $approval->deal_id, 'lead_id' => $approval->lead_id]
                        );
                    }
                }
            }

            return response()->json([
                'status' => true,
                'message' => $actionMessage,
                'data' => $this->formatApprovalItem($approval, true),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('DiscountApprovalController@action error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while processing the discount approval action.',
            ], 500);
        }
    }

    /**
     * Finalize deal financials & lead status when discount is approved by Super Admin.
     */
    private function applyApprovedDiscountToDealAndLead(DiscountApproval $approval, Lead $lead, ?int $userId, string $actorName, string $actorRoleLabel = 'Super Admin'): void
    {
        $deal = $approval->deal_id ? Deal::find($approval->deal_id) : null;

        if ($deal) {
            $accDisplay = Deal::formatAccessoriesDisplay($approval->accessories_discount ?? '0');
            $hasAccText = Deal::hasAccessoriesDiscount($approval->accessories_discount ?? '0');
            $accNoteSuffix = $hasAccText ? " (Accessories: {$accDisplay})" : "";

            $deal->discount_approval_status = 'approved';
            $deal->cash_discount = (float) ($approval->cash_discount ?? 0);
            $deal->accessories_discount = Deal::normalizeAccessoriesDiscount($approval->accessories_discount ?? '0');
            $deal->other_discount = (float) ($approval->other_discount ?? 0);
            $deal->discount_amount = (float) ($approval->discount_amount ?? 0);
            if (in_array($deal->deal_status, ['discount_pending', 'discount_rejected']) || empty($deal->deal_status)) {
                $deal->deal_status = 'booking_confirmed';
            }
            $deal->save();
            $deal->recalculateFinancials();

            if (!empty($deal->quotation_id)) {
                Quotation::where('id', $deal->quotation_id)->update(['status' => 'accepted']);
            }

            $bookingDoneStatus = LeadStatus::firstOrCreate(
                ['name' => 'Booking Done'],
                ['status' => 'Active']
            );

            $lead->update([
                'status_id' => $bookingDoneStatus->id,
                'status_name' => 'Booking Done',
                'discount_approval_status' => 'approved',
                'approved_discount' => (float) $approval->discount_amount,
            ]);

            \App\Models\LeadFollowUp::create([
                'lead_id' => $lead->id,
                'user_id' => $userId ?? $lead->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                'user_name' => $actorName,
                'follow_up_date' => now()->format('Y-m-d'),
                'follow_up_time' => now()->format('H:i:s'),
                'type' => 'Deal Converted',
                'notes' => "Discount approved by {$actorRoleLabel} ({$actorName}). Deal #{$deal->deal_number} confirmed as Booking Done.",
                'next_follow_up_date' => null,
                'status' => 'Booking Done',
            ]);
            return;
        }

        $leadStatus = LeadStatus::firstOrCreate(['name' => 'Follow-up'], ['status' => 'Active']);
        $lead->update([
            'status_id' => $leadStatus->id,
            'status_name' => 'Follow-up',
            'discount_approval_status' => 'approved',
            'approved_discount' => (float) $approval->discount_amount,
        ]);
    }

    /**
     * Remove discount & restore original deal price when rejected at Manager or Admin level.
     */
    private function applyRejectedDiscountToDealAndLead(DiscountApproval $approval, Lead $lead, ?int $userId, string $actorName, string $actorRoleLabel): void
    {
        $deal = $approval->deal_id ? Deal::find($approval->deal_id) : null;

        if ($deal) {
            $deal->discount_approval_status = 'rejected';
            $deal->cash_discount = 0.00;
            $deal->accessories_discount = '0';
            $deal->other_discount = 0.00;
            $deal->discount_amount = 0.00;
            if (in_array($deal->deal_status, ['discount_pending', 'discount_rejected']) || empty($deal->deal_status)) {
                $deal->deal_status = 'booking_confirmed';
            }
            $deal->save();
            $deal->recalculateFinancials();

            if (!empty($deal->quotation_id)) {
                Quotation::where('id', $deal->quotation_id)->update(['status' => 'accepted']);
            }

            $bookingDoneStatus = LeadStatus::firstOrCreate(
                ['name' => 'Booking Done'],
                ['status' => 'Active']
            );

            $lead->update([
                'status_id' => $bookingDoneStatus->id,
                'status_name' => 'Booking Done',
                'discount_approval_status' => 'rejected',
                'approved_discount' => 0.00,
            ]);

            \App\Models\LeadFollowUp::create([
                'lead_id' => $lead->id,
                'user_id' => $userId ?? $lead->assigned_to ?? \App\Models\User::first()?->id ?? 1,
                'user_name' => $actorName,
                'follow_up_date' => now()->format('Y-m-d'),
                'follow_up_time' => now()->format('H:i:s'),
                'type' => 'Deal Converted',
                'notes' => "Discount rejected by {$actorRoleLabel} ({$actorName}). Deal #{$deal->deal_number} confirmed as Booking Done without discount.",
                'next_follow_up_date' => null,
                'status' => 'Booking Done',
            ]);
            return;
        }

        $leadStatus = LeadStatus::firstOrCreate(['name' => 'Follow-up'], ['status' => 'Active']);
        $lead->update([
            'status_id' => $leadStatus->id,
            'status_name' => 'Follow-up',
            'discount_approval_status' => 'rejected',
            'approved_discount' => 0.00,
        ]);
    }

    /**
     * Format discount approval payload consistently across endpoints.
     */
    protected function formatApprovalItem(DiscountApproval $approval, bool $detailed = false): array
    {
        $lead = $approval->lead;
        $requestedBy = $approval->requestedByUser;
        $actionBy = $approval->actionByUser;
        $managerActionBy = $approval->managerActionByUser;

        $vehicleName = $lead?->model_variant;
        if ($lead && $lead->brand_name && !str_contains(strtolower($lead->model_variant ?? ''), strtolower($lead->brand_name))) {
            $vehicleName = trim("{$lead->brand_name} " . ($lead->model_variant ?? ''));
        }
        if (empty($vehicleName) && $lead) {
            $vehicleName = $lead->brand_name ?: 'Vehicle Requirement';
        }

        if ($requestedBy) {
            $requestedByName = $requestedBy->role ? "{$requestedBy->name} ({$requestedBy->role})" : $requestedBy->name;
        } elseif ($lead && !empty($lead->assigned_user_name)) {
            $requestedByName = $lead->assigned_user_name;
        } else {
            $requestedByName = 'Sales Executive';
        }

        $deal = $approval->deal;
        $item = [
            'id' => $approval->id,
            'lead_id' => $approval->lead_id,
            'deal_id' => $approval->deal_id,
            'deal_number' => $deal?->deal_number,
            'total_amount' => $deal ? (float) $deal->total_amount : null,
            'customer_name' => $deal?->customer_name ?? $lead?->name ?? 'N/A',
            'customer_phone' => $deal?->customer_phone ?? $lead?->phone ?? 'N/A',
            'vehicle_name' => $deal?->model_variant ?? $vehicleName ?? 'N/A',
            'requested_by_name' => $requestedByName,
            'sales_manager_id' => $approval->sales_manager_id,
            'sales_manager_name' => $approval->salesManager?->name,
            'approval_stage' => $approval->approval_stage ?? 'admin_pending',
            'manager_action_by' => $approval->manager_action_by,
            'manager_action_by_name' => $managerActionBy?->name,
            'manager_action_at' => $approval->manager_action_at ? $approval->manager_action_at->format('Y-m-d H:i:s') : null,
            'manager_remarks' => $approval->manager_remarks,
            'cash_discount' => (float) ($approval->cash_discount ?? 0),
            'accessories_discount' => Deal::normalizeAccessoriesDiscount($approval->accessories_discount ?? '0'),
            'other_discount' => (float) ($approval->other_discount ?? 0),
            'discount_amount' => (float) $approval->discount_amount,
            'proposed_price' => $approval->proposed_price !== null ? (float) $approval->proposed_price : null,
            'reason' => $approval->reason ?? '',
            'created_at' => $approval->created_at ? $approval->created_at->format('Y-m-d H:i:s') : null,
        ];

        if ($detailed || $approval->status !== 'pending') {
            $item['status'] = $approval->status;
            $item['remarks'] = $approval->remarks;
            $item['action_by'] = $approval->action_by;
            $item['action_by_name'] = $actionBy ? ($actionBy->role ? "{$actionBy->name} ({$actionBy->role})" : $actionBy->name) : null;
            $item['action_at'] = $approval->action_at ? $approval->action_at->format('Y-m-d H:i:s') : null;
            if ($lead) {
                $item['lead_status_name'] = $lead->status_name;
                $item['discount_approval_status'] = $lead->discount_approval_status;
                $item['approved_discount'] = (float) $lead->approved_discount;
            }
        }

        return $item;
    }
}
