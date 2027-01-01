<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\CustomerToken;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Models\DiscountApproval;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\InstallmentInvoice;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\Quotation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DashboardController extends Controller
{
    /**
     * Get aggregate live statistics and metrics for Super Admin Dashboard
     */
    public function stats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $reqRoleNorm = strtolower(str_replace(' ', '_', (string) $request->get('role', '')));
            $userRoleNorm = $user ? strtolower(str_replace(' ', '_', $user->role ?? '')) : '';

            if ($request->filled('sales_executive_id') || in_array($userRoleNorm, ['sales_executive', 'sales_rep', 'sales_consultant'])) {
                return $this->salesExecutiveStats($request);
            }

            if (in_array($reqRoleNorm, ['receptionist', 'backoffice']) || in_array($userRoleNorm, ['receptionist', 'backoffice'])) {
                return $this->receptionistStats($request);
            }

            if ($request->get('role') === 'Accountant' || in_array($userRoleNorm, ['accountant', 'accounts'])) {
                return $this->accountantStats($request);
            }

            // Base queries (globally scoped for Super Admin; team-scoped for Sales Manager)
            $leadBase = Lead::query();
            $this->applyUserColumnScope($leadBase, 'assigned_to', $user);

            $quotationBase = Quotation::query();
            $this->applyUserOrLeadScope($quotationBase, $user, 'created_by');

            $dealBase = Deal::query();
            $this->applyUserOrLeadScope($dealBase, $user, ['sales_executive_id', 'created_by'], 'lead', false);

            // 1. KPI Cards
            $totalLeads = (clone $leadBase)->count();
            $workingLeads = $this->countWorkingLeads($leadBase);
            $newLeads = (clone $leadBase)->where(function ($q) {
                $q->where('status_name', 'like', '%New%')
                  ->orWhereNull('status_name')
                  ->orWhere('status_name', '');
            })->count();
            
            // Calculate lead growth percentage comparing this month vs last month
            $startThisMonth = Carbon::now()->startOfMonth();
            $startLastMonth = Carbon::now()->subMonth()->startOfMonth();
            $endLastMonth = Carbon::now()->subMonth()->endOfMonth();

            $leadsThisMonth = (clone $leadBase)->where('created_at', '>=', $startThisMonth)->count();
            $leadsLastMonth = (clone $leadBase)->whereBetween('created_at', [$startLastMonth, $endLastMonth])->count();
            $leadGrowth = $leadsLastMonth > 0 
                ? round((($leadsThisMonth - $leadsLastMonth) / $leadsLastMonth) * 100)
                : ($leadsThisMonth > 0 ? 100 : 0);

            // 2. Follow-Up Outcome Pipeline Stages (Each active customer counted by their LATEST follow-up outcome only)
            $followUpBase = LeadFollowUp::whereHas('lead')
                ->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                });
            $this->applyUserOrLeadScope($followUpBase, $user, 'user_id', 'lead', false);

            $pipelineCounts = $this->computeFollowUpPipeline($followUpBase);
            $countInterested = $pipelineCounts['interested'];
            $countQuotationReq = $pipelineCounts['quotation_requested'];
            $countDelivered = $pipelineCounts['delivered'];
            $countNegotiation = $pipelineCounts['negotiation'];
            $countNotReachable = $pipelineCounts['not_reachable'];
            $countLost = $pipelineCounts['lost'];
            $countDealWon = $pipelineCounts['deal_won'];

            // 1) Total Follow-Up: match exact Leads filter (?status=Follow-up) so dashboard count == filtered leads count
            $totalFollowUp = $this->countFollowUpLeads($leadBase);

            // 2) Total Quotation
            $totalQuotation = (clone $leadBase)->where(function ($q) {
                $q->where('status_name', 'like', '%Quotation%')
                  ->orWhere('status_name', 'like', '%Quote%');
            })->count();
            if ($totalQuotation === 0) {
                $totalQuotation = (clone $quotationBase)->count();
            }

            // 3) Today & This Month Bookings + Total Deal & Booking
            [$todayBookings, $monthBookings] = $this->computeBookingWindowCounts($dealBase);

            $totalDealBooking = (clone $leadBase)->where(function ($q) {
                $q->where('status_name', 'like', '%Deal%')
                  ->orWhere('status_name', 'like', '%Booking%')
                  ->orWhere('status_name', 'like', '%Won%');
            })->count();
            if ($totalDealBooking === 0) {
                $totalDealBooking = (clone $dealBase)->where('deal_status', '!=', 'cancelled')
                    ->where(function ($q) {
                        $q->whereNull('discount_approval_status')
                          ->orWhere('discount_approval_status', '!=', 'pending');
                    })
                    ->count();
            }

            // 4) Total Lost
            $totalLost = (clone $leadBase)->where(function ($q) {
                $q->where('status_name', 'like', '%Lost%');
            })->count();

            // 5) Total Drop
            $totalDrop = (clone $leadBase)->where(function ($q) {
                $q->where('status_name', 'like', '%Drop%');
            })->count();

            // Additional supporting metrics
            $activeQuotes = (clone $quotationBase)->whereNotIn('status', ['cancelled', 'rejected'])->count();
            $confirmedDeals = (clone $dealBase)->whereNotIn('deal_status', ['cancelled', 'draft'])
                ->where(function ($q) {
                    $q->whereNull('discount_approval_status')
                      ->orWhere('discount_approval_status', '!=', 'pending');
                })
                ->count();
            $pendingPayRaw = (float) (clone $dealBase)->where('deal_status', '!=', 'cancelled')
                ->where(function ($q) {
                    $q->whereNull('discount_approval_status')
                      ->orWhere('discount_approval_status', '!=', 'pending');
                })
                ->sum('balance_due');
            $pendingPayFormatted = $this->formatCurrencyLakhs($pendingPayRaw);
            $inProcessDeals = (clone $dealBase)->whereIn('deal_status', [
                'booking_confirmed', 'booked', 'in_process', 'allotted', 'pdi_pending', 'pdi_cleared', 'in_transit', 'ready_for_delivery'
            ])->count();
            $deliveriesCount = (clone $dealBase)->where('deal_status', 'delivered')->count();
            $grossValueRaw = (float) (clone $dealBase)->where('deal_status', '!=', 'cancelled')
                ->where(function ($q) {
                    $q->whereNull('discount_approval_status')
                      ->orWhere('discount_approval_status', '!=', 'pending');
                })
                ->sum('net_amount');
            $grossValueFormatted = $this->formatCurrencyLakhs($grossValueRaw);

            // Backward compatibility pipeline counts
            $pipelineLead = (clone $leadBase)->where(function ($q) {
                $q->whereNull('status_name')
                  ->orWhere('status_name', 'like', '%Lead%')
                  ->orWhere('status_name', 'like', '%New%');
            })->count();
            $pipelineFollowUp = $totalFollowUp;
            $pipelineQuotation = (clone $quotationBase)->count();
            $pipelineNegotiation = $countNegotiation;
            $pipelineBooking = $totalDealBooking;
            $pipelineDelivered = $deliveriesCount;

            // 3. Upcoming Deliveries (from active deals)
            $dealsQuery = (clone $dealBase)->where('deal_status', '!=', 'cancelled')
                ->where(function ($q) {
                    $q->whereNull('discount_approval_status')
                      ->orWhere('discount_approval_status', '!=', 'pending');
                })
                ->orderByRaw('CASE WHEN deal_status = "delivered" THEN 2 ELSE 1 END')
                ->latest('booking_date')
                ->limit(4)
                ->get();

            $upcomingDeliveries = $dealsQuery->map(function ($deal) {
                $rawDate = $deal->expected_delivery_date ?: $deal->booking_date;
                $dateFormatted = $rawDate ? Carbon::parse($rawDate)->format('d M') : 'Pending';
                $city = $deal->customer_city ?: 'Ahmedabad';

                $statusLabel = 'Booking Confirmed';
                $badgeBg = '#DCFCE7';
                $badgeColor = '#16A34A';

                $st = strtolower($deal->deal_status ?: '');
                if ($st === 'delivered') {
                    $statusLabel = 'Delivered';
                    $badgeBg = '#E0E7FF';
                    $badgeColor = '#4F46E5';
                } elseif (str_contains($st, 'pdi')) {
                    $statusLabel = 'PDI Pending';
                    $badgeBg = '#FEF3C7';
                    $badgeColor = '#D97706';
                } elseif (str_contains($st, 'transit')) {
                    $statusLabel = 'In Transit';
                    $badgeBg = '#E0E7FF';
                    $badgeColor = '#4F46E5';
                } elseif (str_contains($st, 'ready')) {
                    $statusLabel = 'Ready for Delivery';
                    $badgeBg = '#DCFCE7';
                    $badgeColor = '#16A34A';
                }

                return [
                    'id' => $deal->id,
                    'customer_name' => $deal->customer_name ?: 'Customer',
                    'detail' => "{$dateFormatted} • {$city}",
                    'vehicle' => $deal->model_variant ?: $deal->brand_name,
                    'status_label' => $statusLabel,
                    'badge_bg' => $badgeBg,
                    'badge_color' => $badgeColor,
                ];
            });

            // 4. Live Recent Activities (from activity_logs table)
            $activityQuery = ActivityLog::with(['user:id,name'])->latest('id');
            $this->applyUserColumnScope($activityQuery, 'user_id', $user);
            $recentActivities = $activityQuery
                ->limit(5)
                ->get()
                ->map(function ($log) {
                    $color = '#2563EB'; // Blue
                    $act = strtolower($log->action ?: '');
                    $mod = strtolower($log->module ?: '');

                    if ($act === 'delete') {
                        $color = '#DC2626'; // Red
                    } elseif ($mod === 'payment' || str_contains($log->detail, 'payment') || str_contains($log->detail, 'Deal')) {
                        $color = '#16A34A'; // Green
                    } elseif ($mod === 'quotation' || $act === 'export') {
                        $color = '#F59E0B'; // Amber
                    }

                    $userName = $log->user ? $log->user->name : 'System';
                    $text = $log->detail ?: "{$log->action} on {$log->module} by {$userName}";

                    return [
                        'id' => $log->id,
                        'text' => $text,
                        'time_ago' => $log->created_at ? $log->created_at->diffForHumans() : 'Just now',
                        'dot_color' => $color,
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Dashboard statistics retrieved successfully',
                'data' => [
                    'date_display' => Carbon::now()->format('d M Y'),
                    'kpis' => [
                        // The 6 core KPI metrics
                        'total_leads' => $totalLeads,
                        'working_leads' => $workingLeads,
                        'new_leads' => $newLeads,
                        'today_new_leads' => $this->countTodayNewLeads($leadBase),
                        'lead_growth' => ($leadGrowth >= 0 ? "↑ {$leadGrowth}%" : "↓ " . abs($leadGrowth) . "%"),
                        'total_follow_up' => $totalFollowUp,
                        'today_follow_up' => $this->countTodayFollowUps($followUpBase),
                        'in_follow_up' => $totalFollowUp,
                        'today_bookings' => $todayBookings,
                        'month_bookings' => $monthBookings,
                        'total_quotation' => $totalQuotation,
                        'total_deal_booking' => $totalDealBooking,
                        'total_lost' => $totalLost,
                        'total_drop' => $totalDrop,
                        'total_drop_lost' => $totalDrop + $totalLost,

                        // Additional metric references
                        'active_quotes' => $activeQuotes,
                        'confirmed' => $confirmedDeals,
                        'pending_pay' => $pendingPayFormatted,
                        'pending_pay_raw' => $pendingPayRaw,
                        'in_process' => $inProcessDeals,
                        'deliveries' => $deliveriesCount,
                        'gross_profit' => $grossValueFormatted,
                        'gross_profit_raw' => $grossValueRaw,
                    ],
                    'pipeline' => [
                        // Task 3: Screenshot 3 follow-up outcome statuses
                        'interested' => $countInterested,
                        'delivered' => $countDelivered,
                        'quotation_requested' => $countQuotationReq,
                        'negotiation' => $countNegotiation,
                        'not_reachable' => $countNotReachable,
                        'lost' => $countLost,
                        'deal_won' => $countDealWon,

                        // Legacy names
                        'lead' => $pipelineLead,
                        'follow_up' => $pipelineFollowUp,
                        'quotation' => $pipelineQuotation,
                        'booking' => $pipelineBooking,
                        'delivered' => $pipelineDelivered,
                    ],
                    'upcoming_deliveries' => $upcomingDeliveries,
                    'upcoming_follow_ups' => $this->computeUpcomingFollowUps($followUpBase),
                    'recent_activities' => $recentActivities,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DashboardController@stats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching dashboard statistics.',
            ], 500);
        }
    }

    /**
     * Get aggregate live statistics and metrics for Sales Executive Dashboard
     * Strictly scoped to the authenticated or targeted sales executive
     */
    public function salesExecutiveStats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $targetUserId = null;
            $targetUserName = null;

            if ($request->filled('sales_executive_id')) {
                $targetUserId = (int) $request->sales_executive_id;
            } elseif ($request->filled('user_id')) {
                $targetUserId = (int) $request->user_id;
            } elseif ($user && in_array(strtolower(str_replace(' ', '_', $user->role ?? '')), ['sales_executive', 'sales_rep', 'sales_consultant', 'sales'])) {
                $targetUserId = (int) $user->id;
                $targetUserName = $user->name;
            }

            if (!$targetUserId && $user) {
                // If requested by super admin / manager without param, default to first sales executive or auth user
                $firstExec = User::where('role', 'like', '%Sales%')->orWhere('role', 'like', '%Executive%')->first();
                $targetUserId = $firstExec ? (int) $firstExec->id : (int) $user->id;
            }

            if ($targetUserId && !$targetUserName) {
                $targetUser = User::find($targetUserId);
                $targetUserName = $targetUser ? $targetUser->name : null;
            }

            // 1. Leads Base Query (strict user ID match so recreated users start fresh)
            $leadQuery = Lead::where('assigned_to', $targetUserId);

            // 2. Follow-Up Base Query
            $followUpQuery = LeadFollowUp::whereHas('lead')
                ->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                })->where(function ($q) use ($targetUserId) {
                $q->where('user_id', $targetUserId)
                  ->orWhereHas('lead', function ($lq) use ($targetUserId) {
                      $lq->where('assigned_to', $targetUserId);
                  });
            });

            // 3. Quotation Base Query
            $quotationQuery = Quotation::where(function ($q) use ($targetUserId) {
                $q->where('created_by', $targetUserId)
                  ->orWhereHas('lead', function ($lq) use ($targetUserId) {
                      $lq->where('assigned_to', $targetUserId);
                  });
            });

            // 4. Deal Base Query
            $dealQuery = Deal::whereNotIn('deal_status', ['cancelled'])
                ->where(function ($q) use ($targetUserId) {
                    $q->where('sales_executive_id', $targetUserId)
                      ->orWhere('created_by', $targetUserId)
                      ->orWhereHas('lead', function ($lq) use ($targetUserId) {
                          $lq->where('assigned_to', $targetUserId);
                      });
                });

            // --- 5 CORE KPI METRICS ---
            // Total Leads
            $totalLeads = (clone $leadQuery)->count();
            $workingLeads = $this->countWorkingLeads($leadQuery);
            $newLeads = (clone $leadQuery)->where(function ($q) {
                $q->where('status_name', 'like', '%New%')
                  ->orWhereNull('status_name')
                  ->orWhere('status_name', '');
            })->count();

            // Lead Growth (%)
            $startThisMonth = Carbon::now()->startOfMonth();
            $startLastMonth = Carbon::now()->subMonth()->startOfMonth();
            $endLastMonth = Carbon::now()->subMonth()->endOfMonth();

            $leadsThisMonth = (clone $leadQuery)->where('created_at', '>=', $startThisMonth)->count();
            $leadsLastMonth = (clone $leadQuery)->whereBetween('created_at', [$startLastMonth, $endLastMonth])->count();
            $leadGrowth = $leadsLastMonth > 0
                ? round((($leadsThisMonth - $leadsLastMonth) / $leadsLastMonth) * 100)
                : ($leadsThisMonth > 0 ? 100 : 0);

            // --- MY SALES PIPELINE (6 Follow-Up Outcome Statuses - Latest follow-up per active customer only) ---
            $pipelineCounts = $this->computeFollowUpPipeline($followUpQuery);
            $countInterested = $pipelineCounts['interested'];
            $countQuotationReq = $pipelineCounts['quotation_requested'];
            $countDelivered = $pipelineCounts['delivered'];
            $countNegotiation = $pipelineCounts['negotiation'];
            $countNotReachable = $pipelineCounts['not_reachable'];
            $countLost = $pipelineCounts['lost'];
            $countDealWon = $pipelineCounts['deal_won'];

            // Total Follow-Up: match exact Leads filter (?status=Follow-up)
            $totalFollowUp = $this->countFollowUpLeads($leadQuery);

            // Total Quotation
            $totalQuotation = (clone $leadQuery)->where(function ($q) {
                $q->where('status_name', 'like', '%Quotation%')
                  ->orWhere('status_name', 'like', '%Quote%');
            })->count();
            if ($totalQuotation === 0) {
                $totalQuotation = (clone $quotationQuery)->count();
            }

            // Total Deal & Booking
            [$todayBookings, $monthBookings] = $this->computeBookingWindowCounts($dealQuery);

            $totalDealBooking = (clone $leadQuery)->where(function ($q) {
                $q->where('status_name', 'like', '%Deal%')
                  ->orWhere('status_name', 'like', '%Booking%')
                  ->orWhere('status_name', 'like', '%Won%');
            })->count();
            if ($totalDealBooking === 0) {
                $totalDealBooking = (clone $dealQuery)->count();
            }

            // Total Lost
            $totalLost = (clone $leadQuery)->where(function ($q) {
                $q->where('status_name', 'like', '%Lost%');
            })->count();

            // Total Drop
            $totalDrop = (clone $leadQuery)->where(function ($q) {
                $q->where('status_name', 'like', '%Drop%');
            })->count();

            // --- TODAY'S FOLLOW-UPS (Latest follow-up per lead only) ---
            $today = Carbon::today()->toDateString();
            $latestFollowUpIds = (clone $followUpQuery)
                ->selectRaw('MAX(id) as latest_id')
                ->groupBy(DB::raw('COALESCE(lead_id, id)'))
                ->pluck('latest_id');

            $todayFollowUpsRaw = $latestFollowUpIds->isEmpty()
                ? collect()
                : LeadFollowUp::with(['lead' => function ($lq) {
                        $lq->withTrashed();
                    }])
                    ->whereIn('id', $latestFollowUpIds)
                    ->whereDate('next_follow_up_date', $today)
                    ->orderBy('next_follow_up_time', 'asc')
                    ->orderBy('follow_up_time', 'asc')
                    ->latest('id')
                    ->limit(10)
                    ->get();

            $todayFollowups = $todayFollowUpsRaw->map(function ($fu) {
                $lead = $fu->lead;
                $leadName = $lead ? $lead->name : 'Customer';
                $leadModel = $lead ? ($lead->model_variant ?: $lead->brand_name ?: 'Vehicle Inquired') : 'Vehicle';
                $phone = $lead ? $lead->phone : '';
                $time = $fu->next_follow_up_time ?: $fu->follow_up_time ?: '10:00 AM';
                $lastContact = $fu->created_at ? $fu->created_at->diffForHumans() : 'Recently';

                return [
                    'id' => $fu->id,
                    'lead_id' => $fu->lead_id,
                    'name' => $leadName,
                    'model' => $leadModel,
                    'time' => $time,
                    'lastContact' => $lastContact,
                    'phone' => $phone,
                    'notes' => $fu->notes,
                    'status' => $fu->status,
                    'lead_status' => $lead?->status_name,
                ];
            });

            // --- RECENT QUOTATIONS (Last 3 Sent) ---
            $recentQuotations = (clone $quotationQuery)
                ->with(['lead' => function ($lq) {
                    $lq->withTrashed();
                }])
                ->latest('quotation_date')
                ->latest('id')
                ->limit(3)
                ->get()
                ->map(function ($q) {
                    $lead = $q->lead;
                    $model = $lead ? ($lead->model_variant ?: $lead->brand_name) : ($q->subject ?: 'Quotation');
                    $time = $q->created_at ? $q->created_at->diffForHumans() : ($q->quotation_date ? Carbon::parse($q->quotation_date)->format('d M') : 'Recent');

                    return [
                        'id' => $q->id,
                        'name' => $q->customer_name ?: ($lead ? $lead->name : 'Customer'),
                        'model' => $model,
                        'time' => $time,
                        'quotation_number' => $q->quotation_number,
                        'amount' => '₹' . number_format($q->grand_total ?: 0, 0),
                    ];
                });

            // --- RECENT FOLLOW-UPS (Last 3 from Follow-up Hub) ---
            $recentFollowups = (clone $followUpQuery)
                ->with(['lead' => function ($lq) {
                    $lq->withTrashed();
                }])
                ->latest('id')
                ->limit(3)
                ->get()
                ->map(function ($fu) {
                    $lead = $fu->lead;
                    $status = $fu->status ?: 'Pending';
                    $badgeClass = 'bg-primary-subtle text-primary';
                    $st = strtolower($status);
                    if (str_contains($st, 'interested')) {
                        $badgeClass = 'bg-primary-subtle text-primary';
                    } elseif (str_contains($st, 'lost')) {
                        $badgeClass = 'bg-danger-subtle text-danger';
                    } elseif (str_contains($st, 'won') || str_contains($st, 'deal')) {
                        $badgeClass = 'bg-success-subtle text-success';
                    } elseif (str_contains($st, 'quote') || str_contains($st, 'quotation')) {
                        $badgeClass = 'bg-info-subtle text-info';
                    } elseif (str_contains($st, 'negotiation')) {
                        $badgeClass = 'bg-warning-subtle text-warning';
                    }

                    return [
                        'id' => $fu->id,
                        'lead_id' => $fu->lead_id,
                        'name' => $lead ? $lead->name : 'Customer',
                        'model' => $lead ? ($lead->model_variant ?: $lead->brand_name ?: 'Car Inquiry') : 'Vehicle',
                        'status' => $status,
                        'badgeClass' => $badgeClass,
                        'time' => $fu->created_at ? $fu->created_at->diffForHumans() : 'Recent',
                    ];
                });

            // --- RECENT BOOKINGS (Last 3 Records from Deals) ---
            $recentBookings = (clone $dealQuery)
                ->latest('booking_date')
                ->latest('id')
                ->limit(3)
                ->get()
                ->map(function ($deal) {
                    $statusLabel = 'Conf';
                    $st = strtolower($deal->deal_status ?: '');
                    if ($st === 'delivered') {
                        $statusLabel = 'Delivered';
                    } elseif (str_contains($st, 'pdi')) {
                        $statusLabel = 'PDI';
                    } elseif (str_contains($st, 'transit')) {
                        $statusLabel = 'In Transit';
                    } elseif (str_contains($st, 'ready')) {
                        $statusLabel = 'Ready';
                    } elseif (str_contains($st, 'booked') || str_contains($st, 'confirm')) {
                        $statusLabel = 'Conf';
                    }

                    return [
                        'id' => $deal->id,
                        'name' => $deal->customer_name ?: 'Customer',
                        'model' => $deal->model_variant ?: $deal->brand_name ?: 'Vehicle',
                        'status' => $statusLabel,
                        'deal_number' => $deal->deal_number,
                        'amount' => '₹' . number_format($deal->net_amount ?: $deal->total_amount ?: 0, 0),
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Sales Executive dashboard statistics retrieved successfully',
                'data' => [
                    'date_display' => Carbon::now()->format('d M Y'),
                    'user_name' => $targetUserName,
                    'kpis' => [
                        'total_leads' => $totalLeads,
                        'working_leads' => $workingLeads,
                        'new_leads' => $newLeads,
                        'today_new_leads' => $this->countTodayNewLeads($leadQuery),
                        'lead_growth' => ($leadGrowth >= 0 ? "↑ {$leadGrowth}%" : "↓ " . abs($leadGrowth) . "%"),
                        'total_follow_up' => $totalFollowUp,
                        'today_follow_up' => $this->countTodayFollowUps($followUpQuery),
                        'today_bookings' => $todayBookings,
                        'month_bookings' => $monthBookings,
                        'total_quotation' => $totalQuotation,
                        'total_deal_booking' => $totalDealBooking,
                        'total_lost' => $totalLost,
                        'total_drop' => $totalDrop,
                        'total_drop_lost' => $totalDrop + $totalLost,
                    ],
                    'pipeline' => [
                        'interested' => $countInterested,
                        'delivered' => $countDelivered,
                        'quotation_requested' => $countQuotationReq,
                        'negotiation' => $countNegotiation,
                        'not_reachable' => $countNotReachable,
                        'lost' => $countLost,
                        'deal_won' => $countDealWon,
                    ],
                    'today_followups' => $todayFollowups,
                    'upcoming_follow_ups' => $this->computeUpcomingFollowUps($followUpQuery),
                    'recent_quotations' => $recentQuotations,
                    'recent_followups' => $recentFollowups,
                    'recent_bookings' => $recentBookings,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DashboardController@salesExecutiveStats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching sales executive dashboard statistics.',
            ], 500);
        }
    }

    /**
     * Get aggregate live statistics and metrics for Backoffice (formerly Receptionist) Dashboard
     */
    public function receptionistStats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            // 1. KPI Cards (5 Primary Metrics matching Super Admin Dashboard)
            $totalLeads = Lead::count();
            $workingLeads = $this->countWorkingLeads(Lead::query());
            $newLeads = Lead::where(function ($q) {
                $q->where('status_name', 'like', '%New%')
                  ->orWhereNull('status_name')
                  ->orWhere('status_name', '');
            })->count();

            // Calculate lead growth percentage comparing this month vs last month
            $startThisMonth = Carbon::now()->startOfMonth();
            $startLastMonth = Carbon::now()->subMonth()->startOfMonth();
            $endLastMonth = Carbon::now()->subMonth()->endOfMonth();

            $leadsThisMonth = Lead::where('created_at', '>=', $startThisMonth)->count();
            $leadsLastMonth = Lead::whereBetween('created_at', [$startLastMonth, $endLastMonth])->count();
            $leadGrowth = $leadsLastMonth > 0 
                ? round((($leadsThisMonth - $leadsLastMonth) / $leadsLastMonth) * 100)
                : ($leadsThisMonth > 0 ? 100 : 0);

            // 1) Total Follow-Up: match exact Leads filter (?status=Follow-up)
            $totalFollowUp = $this->countFollowUpLeads(Lead::query());

            // 2) Total Quotation
            $totalQuotation = Lead::where(function ($q) {
                $q->where('status_name', 'like', '%Quotation%')
                  ->orWhere('status_name', 'like', '%Quote%');
            })->count();
            if ($totalQuotation === 0) {
                $totalQuotation = Quotation::count();
            }

            // 3) Today & This Month Bookings + Total Deal & Booking
            [$todayBookings, $monthBookings] = $this->computeBookingWindowCounts(Deal::query());

            $totalDealBooking = Lead::where(function ($q) {
                $q->where('status_name', 'like', '%Deal%')
                  ->orWhere('status_name', 'like', '%Booking%')
                  ->orWhere('status_name', 'like', '%Won%');
            })->count();
            if ($totalDealBooking === 0) {
                $totalDealBooking = Deal::whereNotIn('deal_status', ['cancelled'])->count();
            }

            // 4) Total Lost
            $totalLost = Lead::where(function ($q) {
                $q->where('status_name', 'like', '%Lost%');
            })->count();

            // 5) Total Drop
            $totalDrop = Lead::where(function ($q) {
                $q->where('status_name', 'like', '%Drop%');
            })->count();

            // 2. Unassigned Leads (Leads created but not yet assigned to any Sales Executive)
            $unassignedLeads = Lead::where(function ($q) {
                $q->whereNull('assigned_to')
                  ->orWhere('assigned_to', 0)
                  ->orWhere('assigned_to', '')
                  ->orWhereNull('assigned_user_name')
                  ->orWhere('assigned_user_name', '');
            })
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(function ($lead) {
                $name = $lead->name ?: 'Customer';
                $words = preg_split('/\s+/', trim($name));
                $initials = '';
                if (count($words) >= 2) {
                    $initials = strtoupper(substr($words[0], 0, 1) . substr($words[1], 0, 1));
                } else {
                    $initials = strtoupper(substr($name, 0, min(2, strlen($name))));
                }

                return [
                    'id' => $lead->id,
                    'name' => $name,
                    'initials' => $initials ?: 'LD',
                    'vehicle' => $lead->model_variant ?: $lead->brand_name ?: 'Vehicle',
                    'source' => $lead->source_name ?: 'Web Form',
                    'phone' => $lead->phone,
                    'time' => $lead->created_at ? $lead->created_at->diffForHumans() : 'Recently',
                ];
            });

            // 3. Recent Inquiries (Latest leads created in system)
            $recentInquiries = Lead::latest('id')
                ->limit(6)
                ->get()
                ->map(function ($lead) {
                    $source = $lead->source_name ?: 'Direct';
                    $srcLower = strtolower($source);
                    $sourceIcon = 'bi-globe text-info';
                    if (str_contains($srcLower, 'whatsapp')) {
                        $sourceIcon = 'bi-whatsapp text-success';
                    } elseif (str_contains($srcLower, 'call') || str_contains($srcLower, 'phone')) {
                        $sourceIcon = 'bi-telephone text-primary';
                    } elseif (str_contains($srcLower, 'walk')) {
                        $sourceIcon = 'bi-shop text-warning';
                    }

                    $status = $lead->status_name ?: 'New';
                    $stLower = strtolower($status);
                    $badgeBg = '#F1F5F9';
                    $badgeColor = '#475569';
                    if (str_contains($stLower, 'new')) {
                        $badgeBg = '#F4F8E8';
                        $badgeColor = '#4D5D25';
                    } elseif (str_contains($stLower, 'follow') || str_contains($stLower, 'progress')) {
                        $badgeBg = '#FEF3C7';
                        $badgeColor = '#D97706';
                    } elseif (str_contains($stLower, 'deal') || str_contains($stLower, 'booking') || str_contains($stLower, 'won')) {
                        $badgeBg = '#DCFCE7';
                        $badgeColor = '#16A34A';
                    } elseif (str_contains($stLower, 'drop')) {
                        $badgeBg = '#FFF7ED';
                        $badgeColor = '#C2410C';
                    } elseif (str_contains($stLower, 'lost')) {
                        $badgeBg = '#FEE2E2';
                        $badgeColor = '#DC2626';
                    }

                    return [
                        'id' => $lead->id,
                        'contact' => $lead->name ?: 'Customer',
                        'phone' => $lead->phone,
                        'time' => $lead->created_at ? $lead->created_at->diffForHumans() : 'Recently',
                        'vehicle' => $lead->model_variant ?: $lead->brand_name ?: 'Vehicle',
                        'source' => $source,
                        'sourceIcon' => $sourceIcon,
                        'status' => strtoupper($status),
                        'statusBadge' => [
                            'bg' => $badgeBg,
                            'color' => $badgeColor,
                            'border' => '#E2E8F0',
                        ],
                    ];
                });

            // 4. Today's Follow-ups (Latest follow-up per lead only)
            $today = Carbon::today()->toDateString();
            $latestRecFollowUpIds = LeadFollowUp::where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                })
                ->selectRaw('MAX(id) as latest_id')
                ->groupBy(DB::raw('COALESCE(lead_id, id)'))
                ->pluck('latest_id');

            $todayFollowups = ($latestRecFollowUpIds->isEmpty()
                ? collect()
                : LeadFollowUp::with(['lead' => function ($lq) {
                        $lq->withTrashed();
                    }])
                    ->whereIn('id', $latestRecFollowUpIds)
                    ->whereDate('next_follow_up_date', $today)
                    ->orderBy('next_follow_up_time', 'asc')
                    ->orderBy('follow_up_time', 'asc')
                    ->latest('id')
                    ->limit(10)
                    ->get())
                ->map(function ($fu) {
                    $lead = $fu->lead;
                    $status = $fu->status ?: 'Pending';
                    $st = strtolower($status);
                    $type = (str_contains($st, 'won') || str_contains($st, 'completed') || str_contains($st, 'done')) ? 'done' : 'active';

                    return [
                        'id' => $fu->id,
                        'time' => $fu->next_follow_up_time ?: $fu->follow_up_time ?: '10:00 AM',
                        'name' => $lead ? $lead->name : 'Customer',
                        'vehicle' => $lead ? ($lead->model_variant ?: $lead->brand_name ?: 'Vehicle') : 'Vehicle',
                        'phone' => $lead ? $lead->phone : '',
                        'note' => $fu->notes ?: $status,
                        'status' => $status,
                        'type' => $type,
                    ];
                });

            // 5. Active Sales Executives List for quick assignment
            $executives = User::where(function ($q) {
                $q->where('role', 'like', '%Sales%')
                  ->orWhere('role', 'like', '%Executive%')
                  ->orWhere('role', 'like', '%Manager%');
            })
            ->where('status', 'Active')
            ->select('id', 'name', 'role')
            ->get();

            if ($executives->isEmpty()) {
                $executives = User::where('status', 'Active')->select('id', 'name', 'role')->get();
            }

            return response()->json([
                'status' => true,
                'message' => 'Backoffice dashboard statistics retrieved successfully',
                'data' => [
                    'date_display' => Carbon::now()->format('d M Y'),
                    'kpis' => [
                        'total_leads' => $totalLeads,
                        'working_leads' => $workingLeads,
                        'new_leads' => $newLeads,
                        'today_new_leads' => $this->countTodayNewLeads(Lead::query()),
                        'lead_growth' => ($leadGrowth >= 0 ? "↑ {$leadGrowth}%" : "↓ " . abs($leadGrowth) . "%"),
                        'total_follow_up' => $totalFollowUp,
                        'today_follow_up' => $this->countTodayFollowUps(LeadFollowUp::where(function ($q) { $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted'); })),
                        'today_bookings' => $todayBookings,
                        'month_bookings' => $monthBookings,
                        'total_quotation' => $totalQuotation,
                        'total_deal_booking' => $totalDealBooking,
                        'total_lost' => $totalLost,
                        'total_drop' => $totalDrop,
                        'total_drop_lost' => $totalDrop + $totalLost,
                    ],
                    'unassigned_leads' => $unassignedLeads,
                    'recent_inquiries' => $recentInquiries,
                    'today_followups' => $todayFollowups,
                    'executives' => $executives,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('DashboardController@receptionistStats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching backoffice dashboard statistics.',
            ], 500);
        }
    }

    /**
     * Dedicated Accountant Dashboard Statistics and Live Ledgers
     * Scoped to Financial Overview, Collections, Receivables, and Showroom Expenses
     */
    public function accountantStats(Request $request)
    {
        try {
            $today = Carbon::today()->toDateString();
            $startOfMonth = Carbon::now()->startOfMonth()->toDateString();
            $endOfMonth = Carbon::now()->endOfMonth()->toDateString();

            // 1. Receivables & Total Deal Revenue
            $dealsBase = Deal::whereNotIn('deal_status', ['cancelled']);
            $totalDealsValue = (float) (clone $dealsBase)->sum('net_amount');
            $totalReceivables = (float) (clone $dealsBase)->sum('balance_due');

            // 2. Collections (Customer Deal Payments)
            $paymentQuery = DealPayment::where(function ($q) {
                $q->whereNull('status')
                  ->orWhereNotIn('status', ['bounced', 'rejected', 'cancelled']);
            });

            $totalCollected = (float) (clone $paymentQuery)->sum('amount');
            $todayCollection = (float) (clone $paymentQuery)
                ->whereDate('payment_date', $today)
                ->sum('amount');
            $monthCollection = (float) (clone $paymentQuery)
                ->whereBetween('payment_date', [$startOfMonth, $endOfMonth])
                ->sum('amount');

            // 3. Operational Showroom Expenses
            $expenseQuery = Expense::where(function ($q) {
                $q->whereNull('status')
                  ->orWhere('status', '!=', 'rejected');
            });

            $totalExpenses = (float) (clone $expenseQuery)->sum('amount');
            $monthExpenses = (float) (clone $expenseQuery)
                ->whereBetween('expense_date', [$startOfMonth, $endOfMonth])
                ->sum('amount');
            $todayExpenses = (float) (clone $expenseQuery)
                ->whereDate('expense_date', $today)
                ->sum('amount');

            // 4. Net Operating Cash Flow
            $netCashFlow = $totalCollected - $totalExpenses;

            // 5. Active Tokens / Installment Invoices count
            $activeTokensCount = CustomerToken::where('status', '!=', 'Settled')->count();
            if ($activeTokensCount === 0) {
                $activeTokensCount = InstallmentInvoice::where('status', 'Active')->count();
            }

            // 6. Top Pending Customer Payments (Deals with highest balance_due > 0)
            $pendingCustomers = Deal::whereNotIn('deal_status', ['cancelled'])
                ->where('balance_due', '>', 0)
                ->orderByDesc('balance_due')
                ->limit(5)
                ->get([
                    'id', 'deal_number', 'customer_name', 'customer_phone',
                    'brand_name', 'model_variant', 'net_amount', 'total_paid', 'balance_due', 'deal_status', 'booking_date'
                ]);

            // 7. Recent Transactions Feed (Unified chronological passbook of Collections + Expenses)
            $recentPayments = DealPayment::with('deal:id,deal_number,customer_name')
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->limit(6)
                ->get()
                ->map(function ($p) {
                    $ts = $p->payment_date ? Carbon::parse($p->payment_date)->timestamp : Carbon::parse($p->created_at)->timestamp;
                    return [
                        'id' => 'PAY-' . $p->id,
                        'type' => 'income',
                        'date' => $p->payment_date ? Carbon::parse($p->payment_date)->format('d M, Y') : Carbon::parse($p->created_at)->format('d M, Y'),
                        'raw_date' => $ts,
                        'title' => $p->deal->customer_name ?? 'Customer Payment',
                        'party_type' => 'Customer',
                        'mode' => strtoupper(str_replace('_', ' ', $p->payment_mode ?? 'Bank')),
                        'ref' => $p->receipt_number ?? ($p->transaction_reference ?? 'REC-' . $p->id),
                        'amount' => (float) $p->amount,
                    ];
                });

            $recentExpenses = Expense::with('category:id,name')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'rejected');
                })
                ->orderByDesc('expense_date')
                ->orderByDesc('id')
                ->limit(6)
                ->get()
                ->map(function ($e) {
                    $ts = $e->expense_date ? Carbon::parse($e->expense_date)->timestamp : Carbon::parse($e->created_at)->timestamp;
                    return [
                        'id' => 'EXP-' . $e->id,
                        'type' => 'expense',
                        'date' => $e->expense_date ? Carbon::parse($e->expense_date)->format('d M, Y') : Carbon::parse($e->created_at)->format('d M, Y'),
                        'raw_date' => $ts,
                        'title' => $e->title ?? 'Expense',
                        'party_type' => $e->category->name ?? 'Showroom Expense',
                        'mode' => strtoupper(str_replace('_', ' ', $e->payment_method ?? 'Cash')),
                        'ref' => $e->reference_no ?? 'EXP-' . $e->id,
                        'amount' => (float) $e->amount,
                    ];
                });

            $recentTransactions = $recentPayments->concat($recentExpenses)
                ->sortByDesc('raw_date')
                ->values()
                ->take(8);

            // 8. Expense Breakdown by Category
            $expenseBreakdown = Expense::where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'rejected');
                })
                ->selectRaw('category_id, sum(amount) as total')
                ->groupBy('category_id')
                ->with('category:id,name')
                ->get()
                ->map(function ($item) {
                    return [
                        'category_id' => $item->category_id,
                        'category_name' => $item->category->name ?? 'General & Admin',
                        'total' => (float) $item->total,
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Accountant dashboard statistics retrieved successfully',
                'data' => [
                    'date_display' => Carbon::now()->format('d M Y'),
                    'kpis' => [
                        'total_receivables' => $totalReceivables,
                        'total_receivables_formatted' => $this->formatCurrencyLakhs($totalReceivables),
                        'total_collected' => $totalCollected,
                        'total_collected_formatted' => $this->formatCurrencyLakhs($totalCollected),
                        'today_collection' => $todayCollection,
                        'today_collection_formatted' => $this->formatCurrencyLakhs($todayCollection),
                        'month_collection' => $monthCollection,
                        'month_collection_formatted' => $this->formatCurrencyLakhs($monthCollection),
                        'total_expenses' => $totalExpenses,
                        'total_expenses_formatted' => $this->formatCurrencyLakhs($totalExpenses),
                        'month_expenses' => $monthExpenses,
                        'month_expenses_formatted' => $this->formatCurrencyLakhs($monthExpenses),
                        'today_expenses' => $todayExpenses,
                        'today_expenses_formatted' => $this->formatCurrencyLakhs($todayExpenses),
                        'net_cash_flow' => $netCashFlow,
                        'net_cash_flow_formatted' => $this->formatCurrencyLakhs($netCashFlow),
                        'total_deals_value' => $totalDealsValue,
                        'total_deals_value_formatted' => $this->formatCurrencyLakhs($totalDealsValue),
                        'active_tokens_count' => $activeTokensCount,
                    ],
                    'pending_customers' => $pendingCustomers,
                    'recent_transactions' => $recentTransactions,
                    'expense_breakdown' => $expenseBreakdown,
                ]
            ], 200);

        } catch (\Throwable $e) {
            Log::error('DashboardController@accountantStats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching accountant dashboard statistics.',
            ], 500);
        }
    }

    /**
     * Compute Today's Bookings and This Month's Bookings from a scoped Deal query
     */
    private function computeBookingWindowCounts($dealQuery): array
    {
        $todayStr = Carbon::today()->toDateString();
        $monthStartStr = Carbon::now()->startOfMonth()->toDateString();
        $monthEndStr = Carbon::now()->endOfMonth()->toDateString();

        $activeBase = (clone $dealQuery)->where('deal_status', '!=', 'cancelled');

        $todayBookings = (clone $activeBase)->where(function ($q) use ($todayStr) {
            $q->whereDate('booking_date', $todayStr)
              ->orWhere(function ($sq) use ($todayStr) {
                  $sq->whereNull('booking_date')->whereDate('created_at', $todayStr);
              });
        })->count();

        $monthBookings = (clone $activeBase)->where(function ($q) use ($monthStartStr, $monthEndStr) {
            $q->where(function ($dq) use ($monthStartStr, $monthEndStr) {
                $dq->whereDate('booking_date', '>=', $monthStartStr)
                   ->whereDate('booking_date', '<=', $monthEndStr);
            })->orWhere(function ($sq) use ($monthStartStr, $monthEndStr) {
                $sq->whereNull('booking_date')
                   ->whereDate('created_at', '>=', $monthStartStr)
                   ->whereDate('created_at', '<=', $monthEndStr);
            });
        })->count();

        return [$todayBookings, $monthBookings];
    }

    /**
     * Count active leads matching LeadController's `status=Follow-up` filter
     * so dashboard KPIs always match the redirected Leads Pipeline count.
     */
    private function countFollowUpLeads($leadQuery): int
    {
        return (clone $leadQuery)
            ->where(function ($q) {
                $q->where('status_name', 'like', '%Follow%')
                  ->orWhere('status_name', 'like', '%Discount%');
            })
            ->where('status_name', 'not like', '%Quote%')
            ->where('status_name', 'not like', '%Quotation%')
            ->where('status_name', 'not like', '%Deal%')
            ->where('status_name', 'not like', '%Booking%')
            ->where('status_name', 'not like', '%Drop%')
            ->where('status_name', 'not like', '%Lost%')
            ->count();
    }

    /**
     * Compute Follow-Up Outcome Pipeline counts (latest follow-up per active lead only).
     */
    private function computeFollowUpPipeline($followUpQuery): array
    {
        $latestIds = (clone $followUpQuery)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy(DB::raw('COALESCE(lead_id, id)'))
            ->pluck('latest_id');

        if ($latestIds->isEmpty()) {
            return [
                'interested' => 0,
                'delivered' => 0,
                'quotation_requested' => 0,
                'negotiation' => 0,
                'not_reachable' => 0,
                'lost' => 0,
                'deal_won' => 0,
            ];
        }

        $base = LeadFollowUp::whereIn('id', $latestIds);

        return [
            'interested' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Interested%')
                  ->orWhere('status', 'like', '%Call Back%');
            })->count(),
            'delivered' => (clone $base)->where('status', 'like', '%Delivered%')->count(),
            'quotation_requested' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Quotation%')
                  ->orWhere('status', 'like', '%Quote%');
            })->count(),
            'negotiation' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Negotiation%')
                  ->orWhere('status', 'like', '%Price%');
            })->count(),
            'not_reachable' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Not Reachable%')
                  ->orWhere('status', 'like', '%Busy%');
            })->count(),
            'lost' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Lost%')
                  ->orWhere('status', 'like', '%Drop%');
            })->count(),
            'deal_won' => (clone $base)->where(function ($q) {
                $q->where('status', 'like', '%Deal%')
                  ->orWhere('status', 'like', '%Booking%')
                  ->orWhere('status', 'like', '%Won%')
                  ->orWhere('status', 'like', '%Completed%');
            })->count(),
        ];
    }

    /**
     * Count active working leads (New, Follow-Up & Quoted; excludes Booking/Deal/Won/Delivered/Drop/Lost).
     */
    private function countWorkingLeads($leadQuery): int
    {
        return (clone $leadQuery)
            ->where(function ($q) {
                $q->whereNull('status_name')
                  ->orWhere('status_name', '')
                  ->orWhere(function ($sq) {
                      $sq->where('status_name', 'not like', '%Booking%')
                         ->where('status_name', 'not like', '%Deal%')
                         ->where('status_name', 'not like', '%Won%')
                         ->where('status_name', 'not like', '%Delivered%')
                         ->where('status_name', 'not like', '%Drop%')
                         ->where('status_name', 'not like', '%Lost%');
                  });
            })
            ->count();
    }

    /**
     * Count today's fresh inquiries (created today with New / empty status).
     */
    private function countTodayNewLeads($leadQuery): int
    {
        $today = Carbon::today()->toDateString();
        return (clone $leadQuery)
            ->whereDate('created_at', $today)
            ->where(function ($q) {
                $q->where('status_name', 'like', '%New%')
                  ->orWhereNull('status_name')
                  ->orWhere('status_name', '');
            })
            ->count();
    }

    /**
     * Get Upcoming Follow-Ups (Next 7 Days) from the latest follow-up per active lead.
     */
    private function computeUpcomingFollowUps($followUpQuery): array
    {
        $latestIds = (clone $followUpQuery)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy(DB::raw('COALESCE(lead_id, id)'))
            ->pluck('latest_id');

        if ($latestIds->isEmpty()) {
            return [];
        }

        $today = Carbon::today()->toDateString();
        $next7Days = Carbon::today()->addDays(7)->toDateString();

        return LeadFollowUp::with([
                'lead.assignedUser',
                'user',
            ])
            ->whereIn('id', $latestIds)
            ->whereDate('next_follow_up_date', '>', $today)
            ->whereDate('next_follow_up_date', '<=', $next7Days)
            ->where(function ($q) {
                $q->whereNull('status')
                  ->orWhere('status', '')
                  ->orWhere(function ($sq) {
                      $sq->where('status', 'not like', '%Won%')
                         ->where('status', 'not like', '%Booking%')
                         ->where('status', 'not like', '%Deal%')
                         ->where('status', 'not like', '%Lost%')
                         ->where('status', 'not like', '%Drop%')
                         ->where('status', 'not like', '%Delivered%')
                         ->where('status', 'not like', '%Completed%');
                  });
            })
            ->whereHas('lead', function ($lq) {
                $lq->where(function ($sq) {
                    $sq->whereNull('status_name')
                       ->orWhere('status_name', '')
                       ->orWhere(function ($ssq) {
                           $ssq->where('status_name', 'not like', '%Won%')
                               ->where('status_name', 'not like', '%Booking%')
                               ->where('status_name', 'not like', '%Deal%')
                               ->where('status_name', 'not like', '%Lost%')
                               ->where('status_name', 'not like', '%Drop%')
                               ->where('status_name', 'not like', '%Delivered%');
                       });
                });
            })
            ->orderBy('next_follow_up_date', 'asc')
            ->orderBy('next_follow_up_time', 'asc')
            ->get()
            ->map(function ($fu) {
                $lead = $fu->lead;
                return [
                    'id' => $fu->id,
                    'lead_id' => $fu->lead_id,
                    'customer_name' => $lead ? $lead->name : 'Customer',
                    'phone' => $lead ? ($lead->phone ?: '') : '',
                    'vehicle' => $lead ? ($lead->model_variant ?: $lead->model_name ?: $lead->brand_name ?: 'Vehicle') : 'Vehicle',
                    'next_follow_up_date' => $fu->next_follow_up_date
                        ? Carbon::parse($fu->next_follow_up_date)->toDateString()
                        : null,
                    'rep' => $lead?->assignedUser?->name
                        ?? $lead?->assigned_user_name
                        ?? $fu->user?->name
                        ?? 'Sales Representative',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Count today's logged follow-ups (matching FollowUpController date filter on follow_up_date).
     */
    private function countTodayFollowUps($followUpQuery): int
    {
        $today = Carbon::today()->toDateString();
        return (clone $followUpQuery)
            ->whereDate('follow_up_date', $today)
            ->count();
    }

    /**
     * Helper to format currency into Indian Rupees Lakhs / Crores
     */
    private function formatCurrencyLakhs($amount)
    {
        $amount = (float) $amount;
        $isNegative = $amount < 0;
        $abs = abs($amount);

        if ($abs >= 10000000) {
            $formatted = '₹' . number_format($abs / 10000000, 2) . ' Cr';
        } elseif ($abs >= 100000) {
            $formatted = '₹' . number_format($abs / 100000, 1) . 'L';
        } else {
            $formatted = '₹' . number_format($abs, 0);
        }

        return $isNegative ? '-' . $formatted : $formatted;
    }
}
