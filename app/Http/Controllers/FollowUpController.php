<?php

namespace App\Http\Controllers;

use App\Models\DiscountApproval;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FollowUpController extends Controller
{
    /**
     * Get list of all follow-ups managed by role with advanced filters & KPIs
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = LeadFollowUp::with([
                'user:id,name,email,phone,role',
                'lead' => function ($lq) {
                    $lq->withTrashed();
                },
            ]);

            // Trash / Deleted Records Filter
            $isTrashView = $request->get('status') === 'deleted' || $request->boolean('trash') || $request->get('filter') === 'deleted';
            if ($isTrashView) {
                $query->withTrashed()->where(function ($q) {
                    $q->where('record_status', 'deleted')
                      ->orWhereNotNull('deleted_at')
                      ->orWhereHas('lead', function ($lq) {
                          $lq->onlyTrashed()->orWhere('record_status', 'deleted');
                      });
                });
            } else {
                $query->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                })->where(function ($q) {
                    $q->whereNull('lead_id')
                      ->orWhereHas('lead', function ($lq) {
                          $lq->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                      });
                });
            }

            // Role-based Access Control (Sales Executive: self; Sales Manager: team)
            $this->applyUserOrLeadScope($query, $user, 'user_id');

            // Filter by Lead ID
            if ($request->filled('lead_id')) {
                $query->where('lead_id', $request->lead_id);
            }

            // Filter by Sales Executive User ID
            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            // Filter by Interaction Type
            if ($request->filled('type')) {
                $query->where('type', $request->type);
            }

            // Handle Pagination or Full List & Grouping flag
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1;
            $shouldGroup = !$isTrashView && !$request->filled('lead_id') && ($request->get('grouped') !== 'false' && !$request->boolean('raw'));

            // Filter by Outcome Status for non-grouped queries (history modal / raw list)
            if (!$shouldGroup) {
                if ($request->filled('outcome') && $request->outcome !== 'all' && $request->outcome !== '') {
                    $outcomeVal = $request->outcome;
                    $query->where(function ($q) use ($outcomeVal) {
                        if (stripos($outcomeVal, 'Deal') !== false || stripos($outcomeVal, 'Won') !== false || stripos($outcomeVal, 'Booking') !== false) {
                            $q->where('status', 'like', '%Deal%')
                              ->orWhere('status', 'like', '%Won%')
                              ->orWhere('status', 'like', '%Booking%')
                              ->orWhere('status', 'Completed');
                        } elseif (stripos($outcomeVal, 'Delivered') !== false) {
                            $q->where('status', 'like', '%Delivered%');
                        } elseif (stripos($outcomeVal, 'Quotation Sent') !== false || stripos($outcomeVal, 'Quotation Send') !== false) {
                            $q->where('status', 'like', '%Quotation Sent%')
                              ->orWhere('status', 'like', '%Quotation Send%');
                        } elseif (stripos($outcomeVal, 'Quotation') !== false || stripos($outcomeVal, 'Quote') !== false) {
                            $q->where('status', 'like', '%Quotation Requested%')
                              ->orWhere('status', 'like', '%Quote%');
                        } elseif (stripos($outcomeVal, 'Interested') !== false || stripos($outcomeVal, 'Call Back') !== false) {
                            $q->where('status', 'like', '%Interested%')
                              ->orWhere('status', 'like', '%Call Back%');
                        } elseif (stripos($outcomeVal, 'Negotiation') !== false || stripos($outcomeVal, 'Price') !== false) {
                            $q->where('status', 'like', '%Negotiation%')
                              ->orWhere('status', 'like', '%Price%');
                        } elseif (stripos($outcomeVal, 'Reachable') !== false || stripos($outcomeVal, 'Busy') !== false) {
                            $q->where('status', 'like', '%Not Reachable%')
                              ->orWhere('status', 'like', '%Busy%');
                        } elseif (stripos($outcomeVal, 'Lost') !== false) {
                            $q->where('status', 'like', '%Lost%');
                        } else {
                            $q->where('status', $outcomeVal);
                        }
                    });
                } elseif ($request->filled('status') && $request->status !== 'deleted' && $request->status !== 'all') {
                    $query->where('status', $request->status);
                }
            }

            // Date Range on follow_up_date
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('date_from') ?? $request->input('from_date');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('date_to') ?? $request->input('to_date');
            $singleDate = $request->input('date');

            if (!empty($singleDate)) {
                $query->whereDate('follow_up_date', $singleDate);
            } else {
                if (!empty($startDate)) {
                    $query->whereDate('follow_up_date', '>=', $startDate);
                }
                if (!empty($endDate)) {
                    $query->whereDate('follow_up_date', '<=', $endDate);
                }
            }

            // Handle Pagination or Full List & Grouping flag
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1;
            $shouldGroup = !$isTrashView && !$request->filled('lead_id') && ($request->get('grouped') !== 'false' && !$request->boolean('raw'));

            // KPI statistics calculation (scoped to user/role & date range, before search and tab filters)
            $today = Carbon::today()->toDateString();
            $kpiBaseQuery = clone $query;

            if ($shouldGroup) {
                $groupExpr = DB::raw('COALESCE(lead_id, id)');
                $allGroupedLatest = (clone $kpiBaseQuery)
                    ->selectRaw('MAX(id) as latest_id')
                    ->groupBy($groupExpr)
                    ->pluck('latest_id');

                $latestItemsQuery = LeadFollowUp::query();
                if ($isTrashView) {
                    $latestItemsQuery->withTrashed();
                }
                $allLatestItems = $allGroupedLatest->isNotEmpty()
                    ? $latestItemsQuery->with(['lead' => function ($lq) {
                        $lq->withTrashed()->select('id', 'status_name');
                    }])->whereIn('id', $allGroupedLatest)->get(['id', 'lead_id', 'next_follow_up_date', 'status', 'notes'])
                    : collect();

                $totalCount = $allLatestItems->count();

                $outcomeCounts = [
                    'total' => $totalCount,
                    'interested' => 0,
                    'quotation_requested' => 0,
                    'quotation_sent' => 0,
                    'negotiation' => 0,
                    'not_reachable' => 0,
                    'deal_won' => 0,
                    'lost' => 0,
                ];

                foreach ($allLatestItems as $item) {
                    $st = $item->status ?? '';
                    if (stripos($st, 'Deal') !== false || stripos($st, 'Won') !== false || stripos($st, 'Booking') !== false) {
                        $outcomeCounts['deal_won']++;
                    } elseif (stripos($st, 'Delivered') !== false) {
                        $outcomeCounts['quotation_requested']++;
                    } elseif (stripos($st, 'Quotation Sent') !== false || stripos($st, 'Quotation Send') !== false) {
                        $outcomeCounts['quotation_sent']++;
                    } elseif (stripos($st, 'Quotation') !== false || stripos($st, 'Quote') !== false) {
                        $outcomeCounts['quotation_requested']++;
                    } elseif (stripos($st, 'Interested') !== false || stripos($st, 'Call Back') !== false) {
                        $outcomeCounts['interested']++;
                    } elseif (stripos($st, 'Negotiation') !== false || stripos($st, 'Price') !== false) {
                        $outcomeCounts['negotiation']++;
                    } elseif (stripos($st, 'Reachable') !== false || stripos($st, 'Busy') !== false) {
                        $outcomeCounts['not_reachable']++;
                    } elseif (stripos($st, 'Lost') !== false) {
                        $outcomeCounts['lost']++;
                    }
                }

                $isClosedStatus = function ($status, $leadStatus = null) {
                    $check = function ($val) {
                        $s = strtolower(trim((string) $val));
                        return str_contains($s, 'won')
                            || str_contains($s, 'lost')
                            || str_contains($s, 'completed')
                            || str_contains($s, 'closed')
                            || str_contains($s, 'booking')
                            || str_contains($s, 'delivered');
                    };
                    return $check($status) || $check($leadStatus);
                };

                $overdueIds = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                    return !$isClosedStatus($item->status, $item->lead?->status_name)
                        && !empty($item->next_follow_up_date)
                        && $item->next_follow_up_date < $today;
                })->pluck('id')->all();

                $dueTodayIds = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                    return !$isClosedStatus($item->status, $item->lead?->status_name)
                        && !empty($item->next_follow_up_date)
                        && $item->next_follow_up_date === $today;
                })->pluck('id')->all();

                $upcomingIds = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                    $next7Days = Carbon::today()->addDays(7)->toDateString();
                    return !$isClosedStatus($item->status, $item->lead?->status_name)
                        && !empty($item->next_follow_up_date)
                        && $item->next_follow_up_date > $today
                        && $item->next_follow_up_date <= $next7Days;
                })->pluck('id')->all();

                $overdueCount = count($overdueIds);
                $dueTodayCount = count($dueTodayIds);
                $upcomingCount = count($upcomingIds);
            } else {
                $overdueCount = (clone $kpiBaseQuery)->whereDate('next_follow_up_date', '<', $today)
                    ->whereNotIn('status', ['Won', 'Lost', 'Completed', 'Closed'])->count();
                $dueTodayCount = (clone $kpiBaseQuery)->whereDate('next_follow_up_date', $today)->count();
                $upcomingCount = (clone $kpiBaseQuery)->whereDate('next_follow_up_date', '>', $today)
                    ->whereDate('next_follow_up_date', '<=', Carbon::today()->addDays(7)->toDateString())->count();
                $totalCount = (clone $kpiBaseQuery)->count();

                $outcomeCounts = [
                    'total' => $totalCount,
                    'interested' => 0,
                    'quotation_requested' => 0,
                    'quotation_sent' => 0,
                    'negotiation' => 0,
                    'not_reachable' => 0,
                    'deal_won' => 0,
                    'lost' => 0,
                ];
            }

            // Search filter
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('notes', 'like', '%' . $search . '%')
                      ->orWhere('type', 'like', '%' . $search . '%')
                      ->orWhere('status', 'like', '%' . $search . '%')
                      ->orWhereHas('lead', function ($lq) use ($search) {
                          $lq->withTrashed()->where(function ($sq) use ($search) {
                              $sq->where('name', 'like', '%' . $search . '%')
                                 ->orWhere('phone', 'like', '%' . $search . '%')
                                 ->orWhere('email', 'like', '%' . $search . '%')
                                 ->orWhere('model_variant', 'like', '%' . $search . '%');
                          });
                      })
                      ->orWhereHas('user', function ($uq) use ($search) {
                          $uq->where('name', 'like', '%' . $search . '%');
                      });
                });
            }

            // Tab / Due Schedule Filter (Applies to the paginated list, only when NOT trash view)
            if (!$isTrashView) {
                $tab = strtolower($request->input('tab', $request->input('due_filter', 'all')));
                if ($shouldGroup) {
                    if ($tab === 'today') {
                        $query->whereIn('id', $dueTodayIds);
                    } elseif ($tab === 'overdue') {
                        $query->whereIn('id', $overdueIds);
                    } elseif ($tab === 'upcoming') {
                        $query->whereIn('id', $upcomingIds);
                    }
                } else {
                    if ($tab === 'today') {
                        $query->whereDate('next_follow_up_date', $today);
                    } elseif ($tab === 'overdue') {
                        $query->whereDate('next_follow_up_date', '<', $today)
                              ->whereNotIn('status', ['Won', 'Lost', 'Completed', 'Closed']);
                    } elseif ($tab === 'upcoming') {
                        $query->whereDate('next_follow_up_date', '>', $today)
                              ->whereDate('next_follow_up_date', '<=', Carbon::today()->addDays(7)->toDateString());
                    }
                }
            }

            if ($shouldGroup) {
                // Group by lead/customer: 1 Customer = 1 Row with their latest follow-up and total follow-up count
                $groupExpr = DB::raw('COALESCE(lead_id, id)');

                $groupedRows = (clone $query)
                    ->selectRaw('MAX(id) as latest_id, COUNT(*) as total_calls')
                    ->groupBy($groupExpr)
                    ->get();

                $groupedStats = [];
                foreach ($groupedRows as $grow) {
                    $groupedStats[$grow->latest_id] = (int) $grow->total_calls;
                }

                $latestIds = array_keys($groupedStats);

                // Filter by Outcome Status
                if (!$isTrashView && !empty($latestIds)) {
                    if ($request->filled('outcome') && $request->outcome !== 'all' && $request->outcome !== '') {
                        $outcomeVal = $request->outcome;
                        $matchingLatestIds = LeadFollowUp::whereIn('id', $latestIds)
                            ->where(function ($q) use ($outcomeVal) {
                                if (stripos($outcomeVal, 'Deal') !== false || stripos($outcomeVal, 'Won') !== false || stripos($outcomeVal, 'Booking') !== false) {
                                    $q->where('status', 'like', '%Deal%')
                                      ->orWhere('status', 'like', '%Won%')
                                      ->orWhere('status', 'like', '%Booking%')
                                      ->orWhere('status', 'Completed');
                                } elseif (stripos($outcomeVal, 'Quotation Sent') !== false || stripos($outcomeVal, 'Quotation Send') !== false) {
                                    $q->where('status', 'like', '%Quotation Sent%')
                                      ->orWhere('status', 'like', '%Quotation Send%');
                                } elseif (stripos($outcomeVal, 'Delivered') !== false) {
                                    $q->where('status', 'like', '%Delivered%');
                                } elseif (stripos($outcomeVal, 'Quotation') !== false || stripos($outcomeVal, 'Quote') !== false) {
                                    $q->where('status', 'like', '%Quotation Requested%')
                                      ->orWhere('status', 'like', '%Quote%');
                                } elseif (stripos($outcomeVal, 'Interested') !== false || stripos($outcomeVal, 'Call Back') !== false) {
                                    $q->where('status', 'like', '%Interested%')
                                      ->orWhere('status', 'like', '%Call Back%');
                                } elseif (stripos($outcomeVal, 'Negotiation') !== false || stripos($outcomeVal, 'Price') !== false) {
                                    $q->where('status', 'like', '%Negotiation%')
                                      ->orWhere('status', 'like', '%Price%');
                                } elseif (stripos($outcomeVal, 'Reachable') !== false || stripos($outcomeVal, 'Busy') !== false) {
                                    $q->where('status', 'like', '%Not Reachable%')
                                      ->orWhere('status', 'like', '%Busy%');
                                } elseif (stripos($outcomeVal, 'Lost') !== false) {
                                    $q->where('status', 'like', '%Lost%');
                                } else {
                                    $q->where('status', $outcomeVal);
                                }
                            })
                            ->pluck('id')
                            ->toArray();

                        $latestIds = array_values(array_intersect($latestIds, $matchingLatestIds));
                    }
                }

                rsort($latestIds);
                $totalCustomers = count($latestIds);

                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 10);
                $perPage = $perPage > 0 ? $perPage : 10;
                $page = (int) ($request->get('page') ?? 1);
                $page = $page > 0 ? $page : 1;

                if ($isAll) {
                    $pageIds = $latestIds;
                } else {
                    $pageIds = array_slice($latestIds, ($page - 1) * $perPage, $perPage);
                }

                $records = [];
                if (!empty($pageIds)) {
                    $itemQuery = LeadFollowUp::with([
                        'user:id,name,email,phone,role',
                        'lead' => function ($lq) {
                            $lq->withTrashed();
                        },
                    ]);
                    if ($isTrashView) {
                        $itemQuery->withTrashed();
                    }
                    $items = $itemQuery->whereIn('id', $pageIds)->get()->keyBy('id');

                    // Preserve sorted order (latest interaction first)
                    foreach ($pageIds as $pid) {
                        if (isset($items[$pid])) {
                            $record = $items[$pid];
                            if ($record->status === 'Quotation Requested' && stripos($record->notes ?? '', 'Quotation Sent') !== false) {
                                $record->status = 'Quotation Sent';
                                LeadFollowUp::where('id', $record->id)->update(['status' => 'Quotation Sent']);
                            }
                            $record->follow_ups_count = (int) ($groupedStats[$pid] ?? 1);
                            $records[] = $record;
                        }
                    }
                }

                $lastPage = $isAll ? 1 : (int) ceil($totalCustomers / $perPage);
                $from = $totalCustomers > 0 ? (($page - 1) * $perPage + 1) : null;
                $to = $totalCustomers > 0 ? min($page * $perPage, $totalCustomers) : null;

                return response()->json([
                    'status' => true,
                    'message' => 'Follow-ups retrieved successfully',
                    'kpis' => array_merge($outcomeCounts, [
                        'overdue' => $overdueCount,
                        'due_today' => $dueTodayCount,
                        'upcoming' => $upcomingCount,
                        'total' => $totalCount,
                    ]),
                    'data' => $records,
                    'pagination' => [
                        'current_page' => $page,
                        'last_page' => max(1, $lastPage),
                        'per_page' => $isAll ? $totalCustomers : $perPage,
                        'total' => $totalCustomers,
                        'from' => $from,
                        'to' => $to,
                    ],
                ]);
            }

            if (!$isAll) {
                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->latest('id')->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Follow-ups retrieved successfully',
                    'kpis' => array_merge($outcomeCounts, [
                        'overdue' => $overdueCount,
                        'due_today' => $dueTodayCount,
                        'upcoming' => $upcomingCount,
                        'total' => $totalCount,
                    ]),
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

            $followUps = $query->latest('id')->get();

            return response()->json([
                'status' => true,
                'message' => 'Follow-ups retrieved successfully',
                'kpis' => array_merge($outcomeCounts, [
                    'overdue' => $overdueCount,
                    'due_today' => $dueTodayCount,
                    'upcoming' => $upcomingCount,
                    'total' => $totalCount,
                ]),
                'data' => $followUps,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => count($followUps),
                    'total' => count($followUps),
                    'from' => count($followUps) > 0 ? 1 : null,
                    'to' => count($followUps),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching follow-ups.',
            ], 500);
        }
    }

    /**
     * Log / Create a new follow-up
     */
    public function store(Request $request, $leadId = null)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $targetLeadId = $leadId ?: $request->input('lead_id');

            if (!$targetLeadId) {
                return response()->json([
                    'status' => false,
                    'message' => 'The lead_id field is required.',
                ], 422);
            }

            $leadQuery = Lead::where('id', $targetLeadId);

            // Security check for Sales Executive & Sales Manager team
            $this->applyUserColumnScope($leadQuery, 'assigned_to', $user);

            $lead = $leadQuery->first();

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found or you do not have permission to add a follow-up to this lead.',
                ], 404);
            }

            $request->validate([
                'follow_up_date' => 'nullable|date',
                'follow_up_time' => 'nullable|string|max:50',
                'type' => 'nullable|string|max:100',
                'notes' => 'required|string|max:5000',
                'next_follow_up_date' => 'nullable|date',
                'next_follow_up_time' => 'nullable|string|max:50',
                'status' => 'required|string|max:100',
                'lead_status_id' => 'nullable',
                'lead_status_name' => 'nullable|string|max:100',
                'is_discount_requested' => 'nullable',
                'discount_amount' => 'nullable|numeric|min:0',
                'proposed_price' => 'nullable|numeric|min:0',
                'reason' => 'nullable|string|max:5000',
            ]);

            $followUpDateStr = $request->filled('follow_up_date') ? date('Y-m-d', strtotime($request->follow_up_date)) : Carbon::today()->toDateString();
            if ($request->filled('next_follow_up_date')) {
                $nextDateStr = date('Y-m-d', strtotime($request->next_follow_up_date));
                $minAllowedNextDate = max($followUpDateStr, Carbon::today()->toDateString());
                if ($nextDateStr < $minAllowedNextDate) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Next follow-up date cannot be earlier than follow-up date or today.',
                    ], 422);
                }
            }

            $userId = $user ? $user->id : ($lead->assigned_to ?? User::first()?->id);

            // Check if a special discount is being requested
            $isDiscountRequested = filter_var($request->input('is_discount_requested'), FILTER_VALIDATE_BOOLEAN);
            $discountAmount = $request->filled('discount_amount') ? (float) $request->input('discount_amount') : 0.0;
            $proposedPrice = $request->filled('proposed_price') ? (float) $request->input('proposed_price') : null;
            $reason = $request->input('reason') ?: $request->input('notes');

            $outcomeStr = trim($request->status ?? $request->outcome ?? 'Interested / Call Back');
            if (in_array($outcomeStr, ['Deal Won', 'Deal Won / Booking', 'Deal & Booking'], true)) {
                $outcomeStr = 'Booking Done';
            } elseif ($outcomeStr === 'Sent' || stripos($outcomeStr, 'Quotation Sent') !== false || stripos($outcomeStr, 'Quotation Send') !== false) {
                $outcomeStr = 'Quotation Sent';
            }

            $followUpData = [
                'lead_id' => $lead->id,
                'user_id' => $userId,
                'follow_up_date' => $request->filled('follow_up_date') ? date('Y-m-d', strtotime($request->follow_up_date)) : Carbon::today()->toDateString(),
                'follow_up_time' => $request->filled('follow_up_time') ? $request->follow_up_time : Carbon::now()->format('h:i A'),
                'notes' => $request->notes,
                'next_follow_up_date' => $request->filled('next_follow_up_date') ? date('Y-m-d', strtotime($request->next_follow_up_date)) : null,
                'next_follow_up_time' => $request->next_follow_up_time,
                'status' => $outcomeStr,
                'is_discount_requested' => false,
                'discount_amount' => null,
                'proposed_price' => null,
            ];
            if ($request->filled('type')) {
                $followUpData['type'] = $request->type;
            }

            $followUp = LeadFollowUp::create($followUpData);

            // Automatically transition lead status
            if ($lead) {
                if (stripos($outcomeStr, 'Deal Won') !== false || stripos($outcomeStr, 'Booking') !== false) {
                    $targetLeadStatus = 'Booking Done';
                } elseif (stripos($outcomeStr, 'Delivered') !== false) {
                    $targetLeadStatus = 'Delivered';
                } elseif (stripos($outcomeStr, 'Drop') !== false) {
                    $targetLeadStatus = 'Drop';
                } elseif (stripos($outcomeStr, 'Lost') !== false) {
                    $targetLeadStatus = 'Lost';
                } elseif (stripos($outcomeStr, 'Quotation Sent') !== false || stripos($outcomeStr, 'Quotation Send') !== false) {
                    $targetLeadStatus = 'Quotation Sent';
                } else {
                    $targetLeadStatus = $request->lead_status_name ?: 'Follow-up';
                }

                $lead->update([
                    'status_name' => $targetLeadStatus,
                ]);
            }

            $followUp->load(['user', 'lead', 'discountApproval']);

            return response()->json([
                'status' => true,
                'message' => 'Follow-up recorded successfully!',
                'data' => $followUp,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while logging follow-up.',
            ], 500);
        }
    }

    /**
     * Display a specific follow-up details
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $followUp = LeadFollowUp::with(['user', 'lead'])->find($id);

            if (!$followUp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Follow-up record not found.',
                ], 404);
            }

            // Security check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $followUp->user_id, $followUp->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to view this follow-up record.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'message' => 'Follow-up details retrieved successfully',
                'data' => $followUp,
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching follow-up details.',
            ], 500);
        }
    }

    /**
     * Update a follow-up record
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $followUp = LeadFollowUp::find($id);

            if (!$followUp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Follow-up record not found.',
                ], 404);
            }

            // Security check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $followUp->user_id, $followUp->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to update this follow-up record.',
                ], 403);
            }

            $request->validate([
                'follow_up_date' => 'sometimes|required|date',
                'follow_up_time' => 'nullable|string|max:50',
                'type' => 'sometimes|required|string|max:100',
                'notes' => 'nullable|string|max:5000',
                'next_follow_up_date' => 'nullable|date',
                'next_follow_up_time' => 'nullable|string|max:50',
                'status' => 'sometimes|required|string|max:50',
                'lead_status_id' => 'nullable|exists:lead_statuses,id',
                'lead_status_name' => 'nullable|string|max:100',
            ]);

            $updateData = [];
            if ($request->has('follow_up_date')) $updateData['follow_up_date'] = date('Y-m-d', strtotime($request->follow_up_date));
            if ($request->has('follow_up_time')) $updateData['follow_up_time'] = $request->follow_up_time;
            if ($request->has('type')) $updateData['type'] = $request->type;
            if ($request->has('notes')) $updateData['notes'] = $request->notes;
            if ($request->has('next_follow_up_date')) $updateData['next_follow_up_date'] = $request->filled('next_follow_up_date') ? date('Y-m-d', strtotime($request->next_follow_up_date)) : null;
            if ($request->has('next_follow_up_time')) $updateData['next_follow_up_time'] = $request->next_follow_up_time;
            if ($request->has('status')) {
                $stVal = trim($request->status);
                $updateData['status'] = in_array($stVal, ['Deal Won', 'Deal Won / Booking', 'Deal & Booking'], true) ? 'Booking Done' : $stVal;
            }

            $followUp->update($updateData);

            // If lead status updated
            if ($followUp->lead && ($request->filled('lead_status_id') || $request->filled('lead_status_name'))) {
                $statusName = $request->lead_status_name;
                $statusId = $request->lead_status_id;

                if ($statusId && !$statusName) {
                    $st = LeadStatus::find($statusId);
                    $statusName = $st ? $st->name : null;
                } elseif ($statusName && !$statusId) {
                    $st = LeadStatus::where('name', $statusName)->first();
                    $statusId = $st ? $st->id : null;
                }

                if ($statusName || $statusId) {
                    $followUp->lead->update([
                        'status_id' => $statusId ?: $followUp->lead->status_id,
                        'status_name' => $statusName ?: $followUp->lead->status_name,
                    ]);
                }
            }

            $followUp->load(['user', 'lead']);

            return response()->json([
                'status' => true,
                'message' => 'Follow-up updated successfully!',
                'data' => $followUp,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating follow-up.',
            ], 500);
        }
    }

    /**
     * Delete a follow-up record
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $followUp = LeadFollowUp::find($id);

            if (!$followUp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Follow-up record not found.',
                ], 404);
            }

            // Security check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $followUp->user_id, $followUp->lead?->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to delete this follow-up record.',
                ], 403);
            }

            $followUp->update(['record_status' => 'deleted']);
            $followUp->delete();

            return response()->json([
                'status' => true,
                'message' => 'Follow-up deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting follow-up.',
            ], 500);
        }
    }

    /**
     * Get follow-up history for a specific lead
     */
    public function getByLead(Request $request, $leadId)
    {
        try {
            $request->merge(['lead_id' => $leadId]);
            return $this->index($request);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@getByLead error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching lead follow-ups.',
            ], 500);
        }
    }

    /**
     * Get Follow-up KPI statistics from database
     */
    public function stats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = LeadFollowUp::query()
                ->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                })
                ->where(function ($q) {
                    $q->whereNull('lead_id')
                      ->orWhereHas('lead', function ($lq) {
                          $lq->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                      });
                });

            // Role-based Access Control (Sales Executive: self; Sales Manager: team)
            $this->applyUserOrLeadScope($query, $user, 'user_id', 'lead', false);

            // Date Range on follow_up_date
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date');
            if (!empty($startDate)) {
                $query->whereDate('follow_up_date', '>=', $startDate);
            }
            if (!empty($endDate)) {
                $query->whereDate('follow_up_date', '<=', $endDate);
            }

            $today = Carbon::today()->toDateString();
            $groupExpr = DB::raw('COALESCE(lead_id, id)');
            $latestFollowUpIds = (clone $query)
                ->selectRaw('MAX(id) as latest_id')
                ->groupBy($groupExpr)
                ->pluck('latest_id');

            $allLatestItems = $latestFollowUpIds->isNotEmpty()
                ? LeadFollowUp::with('lead:id,status_name')->whereIn('id', $latestFollowUpIds)->get(['id', 'lead_id', 'status', 'notes', 'next_follow_up_date'])
                : collect();

            $totalCount = $allLatestItems->count();

            $outcomeCounts = [
                'total' => $totalCount,
                'interested' => 0,
                'quotation_requested' => 0,
                'quotation_sent' => 0,
                'negotiation' => 0,
                'not_reachable' => 0,
                'deal_won' => 0,
                'lost' => 0,
            ];

            foreach ($allLatestItems as $item) {
                $st = $item->status ?? '';
                if (stripos($st, 'Deal') !== false || stripos($st, 'Won') !== false || stripos($st, 'Booking') !== false) {
                    $outcomeCounts['deal_won']++;
                } elseif (stripos($st, 'Delivered') !== false) {
                    $outcomeCounts['quotation_requested']++;
                } elseif (stripos($st, 'Quotation Sent') !== false || stripos($st, 'Quotation Send') !== false) {
                    $outcomeCounts['quotation_sent']++;
                } elseif (stripos($st, 'Quotation') !== false || stripos($st, 'Quote') !== false) {
                    $outcomeCounts['quotation_requested']++;
                } elseif (stripos($st, 'Interested') !== false || stripos($st, 'Call Back') !== false) {
                    $outcomeCounts['interested']++;
                } elseif (stripos($st, 'Negotiation') !== false || stripos($st, 'Price') !== false) {
                    $outcomeCounts['negotiation']++;
                } elseif (stripos($st, 'Reachable') !== false || stripos($st, 'Busy') !== false) {
                    $outcomeCounts['not_reachable']++;
                } elseif (stripos($st, 'Lost') !== false) {
                    $outcomeCounts['lost']++;
                }
            }

            $isClosedStatus = function ($status, $leadStatus = null) {
                $check = function ($val) {
                    $s = strtolower(trim((string) $val));
                    return str_contains($s, 'won')
                        || str_contains($s, 'lost')
                        || str_contains($s, 'completed')
                        || str_contains($s, 'closed')
                        || str_contains($s, 'booking')
                        || str_contains($s, 'delivered');
                };
                return $check($status) || $check($leadStatus);
            };

            $overdueCount = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                return !$isClosedStatus($item->status, $item->lead?->status_name)
                    && !empty($item->next_follow_up_date)
                    && $item->next_follow_up_date < $today;
            })->count();

            $dueTodayCount = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                return !$isClosedStatus($item->status, $item->lead?->status_name)
                    && !empty($item->next_follow_up_date)
                    && $item->next_follow_up_date === $today;
            })->count();

            $upcomingCount = $allLatestItems->filter(function ($item) use ($today, $isClosedStatus) {
                $next7Days = Carbon::today()->addDays(7)->toDateString();
                return !$isClosedStatus($item->status, $item->lead?->status_name)
                    && !empty($item->next_follow_up_date)
                    && $item->next_follow_up_date > $today
                    && $item->next_follow_up_date <= $next7Days;
            })->count();

            return response()->json([
                'status' => true,
                'message' => 'Follow-up stats retrieved successfully',
                'data' => array_merge($outcomeCounts, [
                    'overdue' => $overdueCount,
                    'due_today' => $dueTodayCount,
                    'upcoming' => $upcomingCount,
                    'total' => $totalCount,
                ]),
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@stats error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch follow-up stats: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Restore a soft-deleted follow-up interaction
     */
    public function restore($id)
    {
        try {
            $followUp = LeadFollowUp::withTrashed()->where('id', $id)->first();
            if (!$followUp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deleted follow-up interaction not found.',
                ], 404);
            }

            $followUp->update(['record_status' => 'active']);
            $followUp->restore();

            return response()->json([
                'status' => true,
                'message' => 'Follow-up interaction restored successfully',
                'data' => $followUp,
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@restore error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while restoring follow-up.',
            ], 500);
        }
    }

    /**
     * Permanently Delete (Hard Delete) a follow-up interaction
     */
    public function forceDelete($id)
    {
        try {
            $followUp = LeadFollowUp::withTrashed()->find($id);

            if (!$followUp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Follow-up interaction record not found.',
                ], 404);
            }

            $followUp->forceDelete();

            return response()->json([
                'status' => true,
                'message' => 'Follow-up interaction permanently deleted.',
            ]);
        } catch (\Throwable $e) {
            Log::error('FollowUpController@forceDelete error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while permanently deleting follow-up.',
            ], 500);
        }
    }
}

