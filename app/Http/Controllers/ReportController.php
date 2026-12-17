<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Models\Expense;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Quotation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Dealership Analytics & Performance Reports (Full Dashboard API)
     * Returns comprehensive metrics for KPI cards, Conversion Funnel,
     * Lead Source Attribution, and Sales Executive Leaderboard.
     */
    public function dealershipAnalytics(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            // 1. Resolve Time Filtering & Date Boundaries
            $dateParams = $this->resolveDateBoundaries($request);
            $startDate = $dateParams['start_date'];
            $endDate = $dateParams['end_date'];
            $periodLabel = $dateParams['period_label'];

            // Resolve Previous Period Date Boundaries for Comparison (e.g. vs last quarter)
            $prevDateParams = $this->resolvePreviousPeriodBoundaries($startDate, $endDate);
            $prevStartDate = $prevDateParams['start_date'];
            $prevEndDate = $prevDateParams['end_date'];

            // 2. Base Scoped Queries
            $leadQuery = Lead::query();
            $dealQuery = Deal::query();

            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);
            $this->applyUserOrLeadScope($dealQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);
            $followUpQuery = LeadFollowUp::query();

            // Role Scoping for Sales Executive & Sales Manager team
            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);
            $this->applyUserOrLeadScope($dealQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);
            $this->applyUserColumnScope($followUpQuery, 'user_id', $user);

            // Additional Optional Filters
            if ($request->filled('brand_id')) {
                $leadQuery->where('brand_id', $request->brand_id);
                $dealQuery->where('brand_id', $request->brand_id);
            }
            if ($request->filled('sales_executive_id')) {
                $leadQuery->where('assigned_to', $request->sales_executive_id);
                $dealQuery->where('sales_executive_id', $request->sales_executive_id);
            }
            if ($request->filled('vehicle_segment')) {
                $leadQuery->where('vehicle_segment', $request->vehicle_segment);
                $dealQuery->where('vehicle_segment', $request->vehicle_segment);
            }

            // Apply Date Range Filters
            if ($startDate) {
                $leadQuery->whereDate('created_at', '>=', $startDate);
                $dealQuery->whereDate('booking_date', '>=', $startDate);
                $followUpQuery->whereDate('follow_up_date', '>=', $startDate);
            }
            if ($endDate) {
                $leadQuery->whereDate('created_at', '<=', $endDate);
                $dealQuery->whereDate('booking_date', '<=', $endDate);
                $followUpQuery->whereDate('follow_up_date', '<=', $endDate);
            }

            // SECTION 1: KPI SUMMARY CARDS
            $kpiSummary = $this->calculateKpiSummary(
                $dealQuery,
                $leadQuery,
                $prevStartDate,
                $prevEndDate,
                $startDate,
                $endDate,
                $user
            );

            // SECTION 2: SALES CONVERSION FUNNEL
            $salesFunnel = $this->calculateConversionFunnel($leadQuery, $followUpQuery);

            // SECTION 3: LEAD SOURCE ATTRIBUTION
            $sourceAttribution = $this->calculateSourceAttribution($leadQuery, $startDate, $endDate, $user);

            // SECTION 4: SALES EXECUTIVE PERFORMANCE LEADERBOARD
            $executiveLeaderboard = $this->calculateExecutiveLeaderboard($startDate, $endDate, $request->input('role'), $user);

            return response()->json([
                'status' => true,
                'message' => 'Dealership Analytics & Performance Reports retrieved successfully',
                'data' => [
                    'time_filter' => [
                        'selected_period' => $request->input('period') ?? $request->input('time_range') ?? 'current_quarter',
                        'period_label' => $periodLabel,
                        'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
                        'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
                    ],
                    'kpi_summary' => $kpiSummary,
                    'sales_conversion_funnel' => $salesFunnel,
                    'lead_source_attribution' => $sourceAttribution,
                    'sales_executive_leaderboard' => $executiveLeaderboard,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@dealershipAnalytics error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching analytics.',
            ], 500);
        }
    }

    /**
     * KPI Summary Endpoint
     */
    public function kpiSummary(Request $request)
    {
        try {
            $dateParams = $this->resolveDateBoundaries($request);
            $startDate = $dateParams['start_date'];
            $endDate = $dateParams['end_date'];

            $prevDateParams = $this->resolvePreviousPeriodBoundaries($startDate, $endDate);
            $prevStartDate = $prevDateParams['start_date'];
            $prevEndDate = $prevDateParams['end_date'];

            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $leadQuery = Lead::query();
            $dealQuery = Deal::query();

            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);
            $this->applyUserOrLeadScope($dealQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);

            if ($startDate) {
                $leadQuery->whereDate('created_at', '>=', $startDate);
                $dealQuery->whereDate('booking_date', '>=', $startDate);
            }
            if ($endDate) {
                $leadQuery->whereDate('created_at', '<=', $endDate);
                $dealQuery->whereDate('booking_date', '<=', $endDate);
            }

            $kpis = $this->calculateKpiSummary($dealQuery, $leadQuery, $prevStartDate, $prevEndDate, $startDate, $endDate, $user);

            return response()->json([
                'status' => true,
                'message' => 'KPI summary retrieved successfully',
                'data' => $kpis,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@kpiSummary error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching KPI summary.',
            ], 500);
        }
    }

    /**
     * Conversion Funnel Endpoint
     */
    public function conversionFunnel(Request $request)
    {
        try {
            $dateParams = $this->resolveDateBoundaries($request);
            $startDate = $dateParams['start_date'];
            $endDate = $dateParams['end_date'];

            $user = $this->currentAuthUser($request);
            $leadQuery = Lead::query();
            $followUpQuery = LeadFollowUp::query();

            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);
            $this->applyUserColumnScope($followUpQuery, 'user_id', $user);

            if ($startDate) {
                $leadQuery->whereDate('created_at', '>=', $startDate);
                $followUpQuery->whereDate('follow_up_date', '>=', $startDate);
            }
            if ($endDate) {
                $leadQuery->whereDate('created_at', '<=', $endDate);
                $followUpQuery->whereDate('follow_up_date', '<=', $endDate);
            }

            $funnel = $this->calculateConversionFunnel($leadQuery, $followUpQuery);

            return response()->json([
                'status' => true,
                'message' => 'Sales conversion funnel retrieved successfully',
                'data' => $funnel,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@conversionFunnel error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching conversion funnel.',
            ], 500);
        }
    }

    /**
     * Lead Source Attribution Endpoint
     */
    public function leadSourceAttribution(Request $request)
    {
        try {
            $dateParams = $this->resolveDateBoundaries($request);
            $startDate = $dateParams['start_date'];
            $endDate = $dateParams['end_date'];

            $user = $this->currentAuthUser($request);
            $leadQuery = Lead::query();
            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);
            if ($startDate) {
                $leadQuery->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $leadQuery->whereDate('created_at', '<=', $endDate);
            }

            $sources = $this->calculateSourceAttribution($leadQuery, $startDate, $endDate, $user);

            return response()->json([
                'status' => true,
                'message' => 'Lead source attribution retrieved successfully',
                'data' => $sources,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@leadSourceAttribution error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching lead source attribution.',
            ], 500);
        }
    }

    /**
     * Sales Executive Leaderboard Endpoint
     */
    public function executiveLeaderboard(Request $request)
    {
        try {
            $dateParams = $this->resolveDateBoundaries($request);
            $startDate = $dateParams['start_date'];
            $endDate = $dateParams['end_date'];

            $user = $this->currentAuthUser($request);
            $leaderboard = $this->calculateExecutiveLeaderboard($startDate, $endDate, $request->input('role'), $user);

            return response()->json([
                'status' => true,
                'message' => 'Sales executive leaderboard retrieved successfully',
                'data' => $leaderboard,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@executiveLeaderboard error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching leaderboard.',
            ], 500);
        }
    }

    /**
     * Export Report Data Endpoint
     */
    public function exportReportData(Request $request)
    {
        try {
            $response = $this->dealershipAnalytics($request)->getData(true);

            return response()->json([
                'status' => true,
                'message' => 'Export data payload prepared successfully',
                'export_filename' => 'dealership_analytics_report_' . date('Y_m_d') . '.json',
                'generated_at' => now()->toIso8601String(),
                'report' => $response['data'] ?? [],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ReportController@exportReportData error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while preparing export data.',
            ], 500);
        }
    }

    // =========================================================================
    // PRIVATE CALCULATOR HELPER METHODS
    // =========================================================================

    /**
     * Calculate KPI Summary Cards
     */
    private function calculateKpiSummary($dealQuery, $leadQuery, $prevStartDate, $prevEndDate, $startDate, $endDate, $user)
    {
        $validDealQuery = (clone $dealQuery)->where('deal_status', '!=', 'cancelled');

        $currentRevenue = (float) (clone $validDealQuery)->sum('net_amount');
        $currentDealsCount = (clone $validDealQuery)->count();
        $totalLeadsCount = (clone $leadQuery)->count();

        // Calculate Previous Period Metrics for Comparison
        $prevDealQuery = Deal::query()->where('deal_status', '!=', 'cancelled');
        $prevLeadQuery = Lead::query();

        $this->applyUserOrLeadScope($prevDealQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);
        $this->applyUserColumnScope($prevLeadQuery, 'assigned_to', $user);

        if ($prevStartDate && $prevEndDate) {
            $prevDealQuery->whereDate('booking_date', '>=', $prevStartDate)->whereDate('booking_date', '<=', $prevEndDate);
            $prevLeadQuery->whereDate('created_at', '>=', $prevStartDate)->whereDate('created_at', '<=', $prevEndDate);
        }

        $prevRevenue = (float) $prevDealQuery->sum('net_amount');
        $prevLeads = $prevLeadQuery->count();
        $prevDeals = $prevDealQuery->count();

        $revenueAmount = $currentRevenue;
        $revenueGrowth = $prevRevenue > 0
            ? round((($currentRevenue - $prevRevenue) / $prevRevenue) * 100, 1)
            : 0.0;
        $revenueGrowthLabel = ($revenueGrowth >= 0 ? "+{$revenueGrowth}%" : "{$revenueGrowth}%") . " vs last period";

        $totalExpenses = (float) Expense::query()->sum('amount');
        $grossMarginAmount = $revenueAmount > 0
            ? ($totalExpenses > 0 ? max(0, $revenueAmount - $totalExpenses) : round($revenueAmount * 0.118, 2))
            : 0.0;
        $grossMarginPercent = $revenueAmount > 0 ? round(($grossMarginAmount / $revenueAmount) * 100, 1) : 0.0;

        $conversionRate = $totalLeadsCount > 0 ? round(($currentDealsCount / $totalLeadsCount) * 100, 1) : 0.0;
        $prevConversionRate = ($prevLeads > 0 && $prevDeals > 0) ? round(($prevDeals / $prevLeads) * 100, 1) : 0.0;
        $conversionGrowth = round($conversionRate - $prevConversionRate, 1);
        $conversionGrowthLabel = ($conversionGrowth >= 0 ? "+{$conversionGrowth}%" : "{$conversionGrowth}%") . " higher closing rate";

        $avgTicketSize = $currentDealsCount > 0 ? round($revenueAmount / $currentDealsCount, 2) : 0.0;
        $ticketDriverLabel = $currentDealsCount > 0 ? "Active deals driven" : "No deals closed yet";

        return [
            'total_vehicle_sales_revenue' => [
                'amount' => $revenueAmount,
                'formatted_amount' => $this->formatCurrencyInr($revenueAmount),
                'comparison_percentage' => $revenueGrowth,
                'comparison_label' => $revenueGrowthLabel,
                'trend' => $revenueGrowth >= 0 ? 'up' : 'down',
            ],
            'dealership_gross_margin' => [
                'amount' => $grossMarginAmount,
                'formatted_amount' => $this->formatCurrencyInr($grossMarginAmount),
                'margin_percentage' => $grossMarginPercent,
                'margin_label' => "{$grossMarginPercent}% Average Margin",
            ],
            'pipeline_conversion_rate' => [
                'rate_percentage' => $conversionRate,
                'formatted_rate' => "{$conversionRate}%",
                'comparison_percentage' => $conversionGrowth,
                'comparison_label' => $conversionGrowthLabel,
                'trend' => $conversionGrowth >= 0 ? 'up' : 'down',
            ],
            'average_deal_ticket_size' => [
                'amount' => $avgTicketSize,
                'formatted_amount' => $this->formatCurrencyInr($avgTicketSize),
                'driver_label' => $ticketDriverLabel,
            ],
        ];
    }

    /**
     * Calculate Sales Conversion Funnel Stages
     */
        private function calculateConversionFunnel($leadQuery, $followUpQuery)
    {
        $totalInquiries = (clone $leadQuery)->count();
        $contactedLeads = (clone $leadQuery)->where(function ($q) {
            $q->whereNotIn('status_name', ['New', 'Cancelled'])
              ->orWhereHas('followUps');
        })->count();

        $quotationsSent = (clone $leadQuery)->whereHas('quotations')->count();
        $closedDeliveries = (clone $leadQuery)->where(function ($q) {
            $q->where('status_name', 'like', '%Won%')
              ->orWhereHas('deals', function ($dq) {
                  $dq->where('deal_status', '!=', 'cancelled');
              });
        })->count();

        $base = max(1, $totalInquiries);

        return [
            [
                'stage_number' => 1,
                'label' => '1. Total Inquiries Captured',
                'count' => $totalInquiries,
                'unit_label' => 'Inquiries',
                'percentage' => $totalInquiries > 0 ? 100.0 : 0.0,
            ],
            [
                'stage_number' => 2,
                'label' => '2. Contacted & Validated',
                'count' => $contactedLeads,
                'unit_label' => 'Leads',
                'percentage' => round(($contactedLeads / $base) * 100, 1),
            ],
            [
                'stage_number' => 3,
                'label' => '3. Official Quotations Sent',
                'count' => $quotationsSent,
                'unit_label' => 'Quotes',
                'percentage' => round(($quotationsSent / $base) * 100, 1),
            ],
            [
                'stage_number' => 4,
                'label' => '4. Final Closed Deliveries (Won)',
                'count' => $closedDeliveries,
                'unit_label' => 'Bookings',
                'percentage' => round(($closedDeliveries / $base) * 100, 1),
            ],
        ];
    }

    /**
     * Calculate Lead Source Attribution
     */
    private function calculateSourceAttribution($leadQuery, $startDate, $endDate, $user = null)
    {
        $dbSources = LeadSource::where('status', 'Active')->get();
        $sourceAttributions = [];

        foreach ($dbSources as $source) {
            $lq = (clone $leadQuery)->where(function ($q) use ($source) {
                $q->where('source_id', $source->id)
                  ->orWhere('source_name', 'like', '%' . $source->title . '%');
            });

            $totalLeads = $lq->count();

            $wonDealsQuery = Deal::where('deal_status', '!=', 'cancelled')
                ->whereHas('lead', function ($lqSub) use ($source) {
                    $lqSub->where('source_id', $source->id)
                          ->orWhere('source_name', 'like', '%' . $source->title . '%');
                });
            $this->applyUserOrLeadScope($wonDealsQuery, $user, ['sales_executive_id', 'created_by'], 'lead', false);

            if ($startDate) {
                $wonDealsQuery->whereDate('booking_date', '>=', $startDate);
            }
            if ($endDate) {
                $wonDealsQuery->whereDate('booking_date', '<=', $endDate);
            }

            $wonDeals = $wonDealsQuery->count();
            $revenue = (float) $wonDealsQuery->sum('net_amount');
            $conversion = $totalLeads > 0 ? round(($wonDeals / $totalLeads) * 100, 2) : 0.0;

            if ($totalLeads > 0 || $wonDeals > 0) {
                $sourceAttributions[] = [
                    'source_id' => $source->id,
                    'acquisition_channel' => $source->title,
                    'total_leads' => $totalLeads,
                    'won_deals' => $wonDeals,
                    'conversion_rate' => $conversion,
                    'formatted_conversion' => "{$conversion}%",
                    'revenue' => $revenue,
                    'formatted_revenue' => $this->formatCurrencyInr($revenue),
                ];
            }
        }

        return $sourceAttributions;
    }

    /**
     * Calculate Sales Executive Performance Leaderboard
     */
        private function calculateExecutiveLeaderboard($startDate, $endDate, $roleFilter = null, $user = null)
    {
        $query = User::where('status', 'Active');
        $this->applyUserColumnScope($query, 'id', $user);

        if ($roleFilter) {
            $normalizedRole = strtolower(str_replace(['_', '-'], ' ', trim($roleFilter)));
            if ($normalizedRole === 'sales executive' || $normalizedRole === 'sales') {
                $query->where('role', 'Sales Executive');
            } elseif ($normalizedRole === 'sales manager' || $normalizedRole === 'manager') {
                $query->where('role', 'Sales Manager');
            } elseif ($normalizedRole === 'super admin' || $normalizedRole === 'admin') {
                $query->where('role', 'Super Admin');
            } elseif ($normalizedRole === 'all') {
                $query->whereIn('role', ['Sales Executive', 'Sales Manager', 'Super Admin']);
            } else {
                $query->where('role', 'like', '%' . $roleFilter . '%');
            }
        } else {
            // Default: Sales team only (excludes Super Admin unless specifically requested)
            $query->whereIn('role', ['Sales Executive', 'Sales Manager']);
        }

        $salesReps = $query->get();

        $leaderboard = [];

        foreach ($salesReps as $rep) {
            $lq = Lead::where('assigned_to', $rep->id);
            $dq = Deal::where('sales_executive_id', $rep->id)->where('deal_status', '!=', 'cancelled');
            $fqPending = LeadFollowUp::where('user_id', $rep->id)
                ->where(function ($q) {
                    $q->where('status', 'Pending')
                      ->orWhere('status', 'like', '%pending%')
                      ->orWhere('status', 'like', '%call back%')
                      ->orWhere(function ($sq) {
                          $sq->whereNull('status')->orWhere('status', '!=', 'Completed');
                      });
                });

            if ($startDate) {
                $lq->whereDate('created_at', '>=', $startDate);
                $dq->whereDate('booking_date', '>=', $startDate);
                $fqPending->whereDate('follow_up_date', '>=', $startDate);
            }
            if ($endDate) {
                $lq->whereDate('created_at', '<=', $endDate);
                $dq->whereDate('booking_date', '<=', $endDate);
                $fqPending->whereDate('follow_up_date', '<=', $endDate);
            }

            $leadsAssigned = $lq->count();
            $dealsClosed = $dq->count();
            $pendingFollowups = $fqPending->count();
            $salesVolume = (float) $dq->sum('net_amount');

            // Default target calculation (e.g. 25 deals target)
            $targetDeals = 25;
            $targetAchieved = min(100.0, round(($dealsClosed / $targetDeals) * 100, 1));

            $performance = 'On Track';
            if ($targetAchieved >= 90) {
                $performance = 'Outstanding';
            } elseif ($targetAchieved < 50) {
                $performance = 'Needs Attention';
            }

            $leaderboard[] = [
                'user_id' => $rep->id,
                'rep_name' => $rep->name,
                'designation' => $rep->role === 'Sales Executive' ? 'Senior Sales Consultant' : $rep->role,
                'profile_photo' => $rep->profile_photo ? url($rep->profile_photo) : null,
                'branch' => 'Main Showroom (Delhi)',
                'leads_assigned' => $leadsAssigned,
                'pending_followups' => $pendingFollowups,
                'deals_closed' => $dealsClosed,
                'deals_closed_label' => "{$dealsClosed} Units",
                'target_achieved_percentage' => $targetAchieved,
                'total_sales_volume' => $salesVolume,
                'formatted_sales_volume' => $this->formatCurrencyInr($salesVolume),
                'performance_status' => $performance,
            ];
        }

        // Sort descending by total sales volume / deals closed
        usort($leaderboard, function ($a, $b) {
            return $b['total_sales_volume'] <=> $a['total_sales_volume'];
        });

        // Assign Rank numbers
        $rank = 1;
        foreach ($leaderboard as &$item) {
            $item['rank'] = $rank++;
        }

        return $leaderboard;
    }

    /**
     * Resolve Date Boundaries based on period presets or explicit start/end dates
     */
    private function resolveDateBoundaries(Request $request): array
    {
        $startDateStr = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
        $endDateStr = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
        $period = strtolower($request->input('period') ?? $request->input('time_range') ?? $request->input('quarter') ?? 'current_quarter');

        if ($startDateStr || $endDateStr) {
            $startDate = $startDateStr ? Carbon::parse($startDateStr)->startOfDay() : null;
            $endDate = $endDateStr ? Carbon::parse($endDateStr)->endOfDay() : null;
            $label = 'Custom Date Range';
        } else {
            $now = Carbon::now();
            switch ($period) {
                case 'q1':
                    $startDate = Carbon::create($now->year, 4, 1)->startOfDay();
                    $endDate = Carbon::create($now->year, 6, 30)->endOfDay();
                    $label = 'Financial Quarter 1 (Q1)';
                    break;
                case 'q2':
                case 'current_quarter':
                case 'quarter_2':
                    $startDate = Carbon::create($now->year, 7, 1)->startOfDay();
                    $endDate = Carbon::create($now->year, 9, 30)->endOfDay();
                    $label = 'Current Financial Quarter (Q2)';
                    break;
                case 'q3':
                    $startDate = Carbon::create($now->year, 10, 1)->startOfDay();
                    $endDate = Carbon::create($now->year, 12, 31)->endOfDay();
                    $label = 'Financial Quarter 3 (Q3)';
                    break;
                case 'q4':
                    $startDate = Carbon::create($now->year + 1, 1, 1)->startOfDay();
                    $endDate = Carbon::create($now->year + 1, 3, 31)->endOfDay();
                    $label = 'Financial Quarter 4 (Q4)';
                    break;
                case 'current_month':
                    $startDate = $now->copy()->startOfMonth();
                    $endDate = $now->copy()->endOfMonth();
                    $label = 'Current Month';
                    break;
                case 'last_month':
                    $startDate = $now->copy()->subMonth()->startOfMonth();
                    $endDate = $now->copy()->subMonth()->endOfMonth();
                    $label = 'Last Month';
                    break;
                case 'current_year':
                    $startDate = $now->copy()->startOfYear();
                    $endDate = $now->copy()->endOfYear();
                    $label = 'Current Financial Year';
                    break;
                case 'all_time':
                default:
                    $startDate = null;
                    $endDate = null;
                    $label = 'All Time';
                    break;
            }
        }

        return [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'period_label' => $label,
        ];
    }

    /**
     * Resolve Previous Period Date Boundaries for comparative calculations
     */
    private function resolvePreviousPeriodBoundaries($startDate, $endDate): array
    {
        if (!$startDate || !$endDate) {
            return [
                'start_date' => null,
                'end_date' => null,
            ];
        }

        $daysDiff = $startDate->diffInDays($endDate) + 1;

        return [
            'start_date' => $startDate->copy()->subDays($daysDiff)->startOfDay(),
            'end_date' => $startDate->copy()->subDay()->endOfDay(),
        ];
    }

    /**
     * Format numerical amount to Indian Rupee notation (Cr, Lakhs, or ₹ Standard)
     */
    private function formatCurrencyInr(float $amount): string
    {
        if ($amount >= 10000000) { // 1 Crore = 10,000,000
            $cr = round($amount / 10000000, 2);
            return "₹" . number_format($cr, 2) . " Cr";
        } elseif ($amount >= 100000) { // 1 Lakh = 100,000
            $lakhs = round($amount / 100000, 2);
            return "₹" . number_format($lakhs, 2) . " Lakhs";
        } else {
            return "₹" . number_format($amount, 2);
        }
    }
}
