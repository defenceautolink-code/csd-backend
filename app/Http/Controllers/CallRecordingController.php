<?php

namespace App\Http\Controllers;

use App\Models\CallRecording;
use App\Models\LeadFollowUp;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CallRecordingController extends Controller
{
    private const ALLOWED_EXTENSIONS = [
        'mp3', 'wav', 'm4a', 'aac', 'ogg', 'oga', 'opus',
        'amr', '3gp', '3gpp', 'webm', 'mp4', 'mpeg', 'mpga', 'flac', 'wma',
    ];

    private const MAX_FILE_BYTES = 52428800; // 50 MB

    private function normalizeRole(?User $user): string
    {
        if (!$user || !$user->role) {
            return '';
        }
        return strtolower(str_replace([' ', '-'], '_', trim((string) $user->role)));
    }

    private function isAdminOrManager(?User $user): bool
    {
        return in_array($this->normalizeRole($user), ['super_admin', 'admin', 'sales_manager', 'manager'], true);
    }

    private function resolveAuthUser(Request $request): ?User
    {
        return $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
    }

    /**
     * List call recordings (scoped to self for staff, all for Admin & Sales Manager).
     */
    public function index(Request $request)
    {
        try {
            $user = $this->resolveAuthUser($request);
            $selfMode = $request->boolean('self') || $request->boolean('my_only');
            $isManager = !$selfMode && $this->isAdminOrManager($user);

            $query = CallRecording::with([
                'user:id,name,email,phone,role',
                'lead:id,name,phone,model_variant',
                'followUp:id,lead_id,follow_up_date,follow_up_time,status,notes',
                'reviewer:id,name,role',
            ]);

            if (!$isManager && $user) {
                $query->where('user_id', $user->id);
            } else {
                $this->applyUserColumnScope($query, 'user_id', $user);
                if ($request->filled('user_id')) {
                    $query->where('user_id', $request->user_id);
                }
            }

            if ($isManager && $request->filled('role') && $request->role !== 'all') {
                $roleFilter = strtolower(str_replace([' ', '-'], '_', trim((string) $request->role)));
                $query->whereHas('user', function ($uq) use ($roleFilter) {
                    if ($roleFilter === 'sales_executive') {
                        $uq->whereIn('role', ['Sales Executive', 'sales_executive', 'Sales Rep', 'Sales Consultant']);
                    } elseif ($roleFilter === 'sales_manager') {
                        $uq->whereIn('role', ['Sales Manager', 'sales_manager', 'Manager', 'manager']);
                    } elseif (in_array($roleFilter, ['backoffice', 'receptionist'])) {
                        $uq->whereIn('role', ['Backoffice', 'backoffice', 'Receptionist', 'receptionist']);
                    } else {
                        $uq->where('role', 'like', '%' . str_replace('_', ' ', $roleFilter) . '%');
                    }
                });
            }

            if ($request->filled('date')) {
                $query->whereDate('recording_date', $request->date);
            } else {
                $from = $request->input('from_date') ?? $request->input('start_date');
                $to = $request->input('to_date') ?? $request->input('end_date');
                if ($from) {
                    $query->whereDate('recording_date', '>=', $from);
                }
                if ($to) {
                    $query->whereDate('recording_date', '<=', $to);
                }
            }

            if ($request->filled('review_status') && $request->review_status !== 'all') {
                $query->where('review_status', $request->review_status);
            }

            if ($request->filled('batch_id')) {
                $query->where('batch_id', $request->batch_id);
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('original_name', 'like', "%{$search}%")
                      ->orWhere('notes', 'like', "%{$search}%")
                      ->orWhere('phone_number', 'like', "%{$search}%")
                      ->orWhereHas('user', function ($uq) use ($search) {
                          $uq->where('name', 'like', "%{$search}%");
                      })
                      ->orWhereHas('lead', function ($lq) use ($search) {
                          $lq->withTrashed()->where(function ($sq) use ($search) {
                              $sq->where('name', 'like', "%{$search}%")
                                 ->orWhere('phone', 'like', "%{$search}%");
                          });
                      });
                });
            }

            $query->orderByDesc('recording_date')->orderByDesc('id');

            $isAll = $request->boolean('all') || $request->get('per_page') === 'all';
            if ($isAll) {
                $items = $query->get();
                return response()->json([
                    'status' => true,
                    'message' => 'Call recordings fetched successfully',
                    'data' => $items,
                    'pagination' => [
                        'current_page' => 1,
                        'last_page' => 1,
                        'per_page' => $items->count(),
                        'total' => $items->count(),
                    ],
                ]);
            }

            $perPage = max(1, (int) $request->get('per_page', 20));
            $paginated = $query->paginate($perPage);

            return response()->json([
                'status' => true,
                'message' => 'Call recordings fetched successfully',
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
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to fetch call recordings.',
            ], 500);
        }
    }

    /**
     * Daily summary comparing Follow-ups taken vs Call Recordings uploaded.
     */
    public function dailySummary(Request $request)
    {
        try {
            $user = $this->resolveAuthUser($request);
            $selfMode = $request->boolean('self') || $request->boolean('my_only');
            $isManager = !$selfMode && $this->isAdminOrManager($user);

            $singleDate = $request->input('date');
            $fromDate = $request->input('from_date') ?? $request->input('start_date');
            $toDate = $request->input('to_date') ?? $request->input('end_date');

            if ($singleDate) {
                $fromDate = $singleDate;
                $toDate = $singleDate;
            }

            $applyFollowUpDate = function ($q) use ($fromDate, $toDate) {
                if ($fromDate) {
                    $q->whereDate('follow_up_date', '>=', $fromDate);
                }
                if ($toDate) {
                    $q->whereDate('follow_up_date', '<=', $toDate);
                }
            };

            $applyRecordingDate = function ($q) use ($fromDate, $toDate) {
                if ($fromDate) {
                    $q->whereDate('recording_date', '>=', $fromDate);
                }
                if ($toDate) {
                    $q->whereDate('recording_date', '<=', $toDate);
                }
            };

            // Staff view (Sales Executive / Receptionist): return own KPIs + paginated date-wise summary
            if (!$isManager && $user) {
                $followUpsBase = LeadFollowUp::query()
                    ->where('user_id', $user->id)
                    ->where(function ($q) {
                        $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                    });
                $applyFollowUpDate($followUpsBase);

                $fuAgg = (clone $followUpsBase)
                    ->selectRaw('COUNT(*) as total_follow_ups, SUM(CASE WHEN (LOWER(COALESCE(type, "")) LIKE "%call%" OR LOWER(COALESCE(type, "")) LIKE "%telephonic%") THEN 1 ELSE 0 END) as call_follow_ups')
                    ->first();

                $totalFollowUps = (int) ($fuAgg->total_follow_ups ?? 0);
                $callFollowUps = (int) ($fuAgg->call_follow_ups ?? 0);

                $recQuery = CallRecording::where('user_id', $user->id);
                $applyRecordingDate($recQuery);
                $recAgg = (clone $recQuery)
                    ->selectRaw('COUNT(*) as uploaded_count, SUM(CASE WHEN review_status = "pending" THEN 1 ELSE 0 END) as pending_count, SUM(CASE WHEN review_status = "verified" THEN 1 ELSE 0 END) as verified_count, SUM(CASE WHEN review_status = "flagged" THEN 1 ELSE 0 END) as flagged_count')
                    ->first();

                $uploadedCount = (int) ($recAgg->uploaded_count ?? 0);

                // Per-date breakdown across follow-ups & recordings
                $fuByDate = (clone $followUpsBase)
                    ->selectRaw('DATE(follow_up_date) as day_date, COUNT(*) as total_follow_ups, SUM(CASE WHEN (LOWER(COALESCE(type, "")) LIKE "%call%" OR LOWER(COALESCE(type, "")) LIKE "%telephonic%") THEN 1 ELSE 0 END) as call_follow_ups')
                    ->groupByRaw('DATE(follow_up_date)')
                    ->get()
                    ->keyBy('day_date');

                $recByDate = (clone $recQuery)
                    ->selectRaw('DATE(recording_date) as day_date, COUNT(*) as recordings_uploaded, SUM(CASE WHEN review_status = "pending" THEN 1 ELSE 0 END) as pending_count, SUM(CASE WHEN review_status = "verified" THEN 1 ELSE 0 END) as verified_count, SUM(CASE WHEN review_status = "flagged" THEN 1 ELSE 0 END) as flagged_count')
                    ->groupByRaw('DATE(recording_date)')
                    ->get()
                    ->keyBy('day_date');

                $allDates = $fuByDate->keys()
                    ->merge($recByDate->keys())
                    ->filter()
                    ->unique()
                    ->sortDesc()
                    ->values();

                $perPage = max(1, min(50, (int) $request->input('per_page', 10)));
                $page = max(1, (int) $request->input('page', 1));
                $totalDays = $allDates->count();
                $lastPage = max(1, (int) ceil($totalDays / $perPage));
                $page = min($page, $lastPage);

                $pagedDates = $allDates->slice(($page - 1) * $perPage, $perPage)->values();

                $dailyRows = $pagedDates->map(function ($dayDate) use ($fuByDate, $recByDate) {
                    $fu = $fuByDate->get($dayDate);
                    $rec = $recByDate->get($dayDate);

                    $dayTotalFu = (int) ($fu->total_follow_ups ?? 0);
                    $dayCallFu = (int) ($fu->call_follow_ups ?? 0);
                    $dayUploaded = (int) ($rec->recordings_uploaded ?? 0);
                    $dayMissing = max(0, $dayCallFu - $dayUploaded);

                    $complianceStatus = 'no_calls';
                    if ($dayCallFu > 0 && $dayUploaded >= $dayCallFu) {
                        $complianceStatus = 'complete';
                    } elseif ($dayCallFu > 0 && $dayUploaded < $dayCallFu) {
                        $complianceStatus = 'missing';
                    } elseif ($dayUploaded > 0) {
                        $complianceStatus = 'uploaded';
                    }

                    return [
                        'date' => $dayDate,
                        'total_follow_ups' => $dayTotalFu,
                        'call_follow_ups' => $dayCallFu,
                        'recordings_uploaded' => $dayUploaded,
                        'missing_count' => $dayMissing,
                        'pending_count' => (int) ($rec->pending_count ?? 0),
                        'verified_count' => (int) ($rec->verified_count ?? 0),
                        'flagged_count' => (int) ($rec->flagged_count ?? 0),
                        'compliance_status' => $complianceStatus,
                    ];
                })->values();

                return response()->json([
                    'status' => true,
                    'date_range' => ['from' => $fromDate, 'to' => $toDate],
                    'summary' => [
                        'user_id' => $user->id,
                        'name' => $user->name,
                        'role' => $user->role,
                        'total_follow_ups' => $totalFollowUps,
                        'call_follow_ups' => $callFollowUps,
                        'recordings_uploaded' => $uploadedCount,
                        'pending_review' => (int) ($recAgg->pending_count ?? 0),
                        'verified_count' => (int) ($recAgg->verified_count ?? 0),
                        'flagged_count' => (int) ($recAgg->flagged_count ?? 0),
                        'missing_count' => max(0, $callFollowUps - $uploadedCount),
                    ],
                    'daily_rows' => $dailyRows,
                    'pagination' => [
                        'current_page' => $page,
                        'last_page' => $lastPage,
                        'per_page' => $perPage,
                        'total' => $totalDays,
                    ],
                ]);
            }

            // Admin / Sales Manager view: per-staff daily audit summary
            $staffUsersQuery = User::query()
                ->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereIn('role', [
                        'Sales Executive', 'sales_executive', 'Sales Rep', 'Sales Consultant',
                        'Sales Manager', 'sales_manager', 'Manager', 'manager',
                        'Backoffice', 'backoffice', 'Receptionist', 'receptionist',
                    ]);
                });

            $this->applyUserColumnScope($staffUsersQuery, 'id', $user);

            if ($request->filled('role') && $request->role !== 'all') {
                $roleFilter = strtolower(str_replace([' ', '-'], '_', trim((string) $request->role)));
                if ($roleFilter === 'sales_executive') {
                    $staffUsersQuery->whereIn('role', ['Sales Executive', 'sales_executive', 'Sales Rep', 'Sales Consultant']);
                } elseif ($roleFilter === 'sales_manager') {
                    $staffUsersQuery->whereIn('role', ['Sales Manager', 'sales_manager', 'Manager', 'manager']);
                } elseif (in_array($roleFilter, ['backoffice', 'receptionist'])) {
                    $staffUsersQuery->whereIn('role', ['Backoffice', 'backoffice', 'Receptionist', 'receptionist']);
                }
            }

            $staffOptions = (clone $staffUsersQuery)
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'email', 'phone']);

            if ($request->filled('user_id') && $request->user_id !== 'all') {
                $staffUsersQuery->where('id', $request->user_id);
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $staffUsersQuery->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            }

            $staffUsers = $staffUsersQuery->orderBy('name')->get(['id', 'name', 'role', 'email', 'phone', 'status']);
            $staffIds = $staffUsers->pluck('id')->all();

            // Aggregate follow-ups and recordings per (user_id, date)
            $fuGrouped = collect();
            $recGrouped = collect();

            if (!empty($staffIds)) {
                $fuQuery = LeadFollowUp::query()
                    ->whereIn('user_id', $staffIds)
                    ->where(function ($q) {
                        $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                    });
                $applyFollowUpDate($fuQuery);
                $fuGrouped = $fuQuery
                    ->selectRaw('user_id, DATE(follow_up_date) as day_date, COUNT(*) as total_follow_ups, SUM(CASE WHEN (LOWER(COALESCE(type, "")) LIKE "%call%" OR LOWER(COALESCE(type, "")) LIKE "%telephonic%") THEN 1 ELSE 0 END) as call_follow_ups')
                    ->groupByRaw('user_id, DATE(follow_up_date)')
                    ->get();

                $recQuery = CallRecording::query()->whereIn('user_id', $staffIds);
                $applyRecordingDate($recQuery);
                $recGrouped = $recQuery
                    ->selectRaw('user_id, DATE(recording_date) as day_date, COUNT(*) as recordings_uploaded, SUM(CASE WHEN review_status = "pending" THEN 1 ELSE 0 END) as pending_count, SUM(CASE WHEN review_status = "verified" THEN 1 ELSE 0 END) as verified_count, SUM(CASE WHEN review_status = "flagged" THEN 1 ELSE 0 END) as flagged_count')
                    ->groupByRaw('user_id, DATE(recording_date)')
                    ->get();
            }

            $fuByUser = $fuGrouped->groupBy('user_id')->map(fn ($items) => $items->keyBy('day_date'));
            $recByUser = $recGrouped->groupBy('user_id')->map(fn ($items) => $items->keyBy('day_date'));

            $isSingleDay = $fromDate && $toDate && $fromDate === $toDate;

            $buildRow = function ($staff, ?string $dayDate, $fu, $rec) {
                $totalFollowUps = (int) ($fu->total_follow_ups ?? 0);
                $callFollowUps = (int) ($fu->call_follow_ups ?? 0);
                $uploaded = (int) ($rec->recordings_uploaded ?? 0);
                $missing = max(0, $callFollowUps - $uploaded);

                $complianceStatus = 'no_calls';
                if ($callFollowUps > 0 && $uploaded >= $callFollowUps) {
                    $complianceStatus = 'complete';
                } elseif ($callFollowUps > 0 && $uploaded < $callFollowUps) {
                    $complianceStatus = 'missing';
                } elseif ($uploaded > 0) {
                    $complianceStatus = 'uploaded';
                }

                return [
                    'date' => $dayDate,
                    'user_id' => $staff->id,
                    'name' => $staff->name,
                    'role' => $staff->role,
                    'email' => $staff->email,
                    'phone' => $staff->phone,
                    'total_follow_ups' => $totalFollowUps,
                    'call_follow_ups' => $callFollowUps,
                    'recordings_uploaded' => $uploaded,
                    'missing_count' => $missing,
                    'pending_count' => (int) ($rec->pending_count ?? 0),
                    'verified_count' => (int) ($rec->verified_count ?? 0),
                    'flagged_count' => (int) ($rec->flagged_count ?? 0),
                    'compliance_status' => $complianceStatus,
                ];
            };

            $todayStr = Carbon::today()->toDateString();

            if ($isSingleDay) {
                $targetDates = collect([$fromDate]);
            } else {
                // Gather all active dates across all staff in this date range so every staff row has a real date
                $allFuDatesQuery = LeadFollowUp::query()
                    ->where(function ($q) {
                        $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                    });
                if ($this->isSalesManagerRole($user)) {
                    $allFuDatesQuery->whereIn('user_id', !empty($staffIds) ? $staffIds : [-1]);
                }
                $applyFollowUpDate($allFuDatesQuery);
                $allFuDates = $allFuDatesQuery
                    ->selectRaw('DISTINCT DATE(follow_up_date) as day_date')
                    ->pluck('day_date');

                $allRecDatesQuery = CallRecording::query();
                if ($this->isSalesManagerRole($user)) {
                    $allRecDatesQuery->whereIn('user_id', !empty($staffIds) ? $staffIds : [-1]);
                }
                $applyRecordingDate($allRecDatesQuery);
                $allRecDates = $allRecDatesQuery
                    ->selectRaw('DISTINCT DATE(recording_date) as day_date')
                    ->pluck('day_date');

                $targetDates = $allFuDates
                    ->merge($allRecDates)
                    ->merge($fuGrouped->pluck('day_date'))
                    ->merge($recGrouped->pluck('day_date'))
                    ->filter()
                    ->unique();

                if ((!$fromDate || $todayStr >= $fromDate) && (!$toDate || $todayStr <= $toDate)) {
                    $targetDates = $targetDates->push($todayStr)->unique();
                }

                if ($targetDates->isEmpty()) {
                    $targetDates = collect([$fromDate ?: ($toDate ?: $todayStr)]);
                }

                $targetDates = $targetDates->sortDesc()->values();
            }

            $rows = collect();
            foreach ($targetDates as $dayDate) {
                foreach ($staffUsers as $staff) {
                    $userFuMap = $fuByUser->get($staff->id, collect());
                    $userRecMap = $recByUser->get($staff->id, collect());

                    $rows->push($buildRow(
                        $staff,
                        $dayDate,
                        $userFuMap->get($dayDate),
                        $userRecMap->get($dayDate)
                    ));
                }
            }

            $rows = $rows->sort(function ($a, $b) {
                $dateA = $a['date'] ?? '';
                $dateB = $b['date'] ?? '';
                if ($dateA !== $dateB) {
                    return strcmp($dateB, $dateA); // newest dates first, empty dates last
                }
                $scoreA = ($a['recordings_uploaded'] * 100) + $a['call_follow_ups'];
                $scoreB = ($b['recordings_uploaded'] * 100) + $b['call_follow_ups'];
                if ($scoreA !== $scoreB) {
                    return $scoreB <=> $scoreA;
                }
                return strcasecmp((string) $a['name'], (string) $b['name']);
            })->values();

            // KPI cards always reflect All-Dates totals (unaffected by From/To Date filter)
            $allKpiFuGrouped = collect();
            $allKpiRecGrouped = collect();
            if (!empty($staffIds)) {
                $allKpiFuGrouped = LeadFollowUp::query()
                    ->whereIn('user_id', $staffIds)
                    ->where(function ($q) {
                        $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                    })
                    ->selectRaw('user_id, DATE(follow_up_date) as day_date, COUNT(*) as total_follow_ups, SUM(CASE WHEN (LOWER(COALESCE(type, "")) LIKE "%call%" OR LOWER(COALESCE(type, "")) LIKE "%telephonic%") THEN 1 ELSE 0 END) as call_follow_ups')
                    ->groupByRaw('user_id, DATE(follow_up_date)')
                    ->get();

                $allKpiRecGrouped = CallRecording::query()
                    ->whereIn('user_id', $staffIds)
                    ->selectRaw('user_id, DATE(recording_date) as day_date, COUNT(*) as recordings_uploaded, SUM(CASE WHEN review_status = "pending" THEN 1 ELSE 0 END) as pending_count, SUM(CASE WHEN review_status = "verified" THEN 1 ELSE 0 END) as verified_count, SUM(CASE WHEN review_status = "flagged" THEN 1 ELSE 0 END) as flagged_count')
                    ->groupByRaw('user_id, DATE(recording_date)')
                    ->get();
            }

            $kpiFuByKey = $allKpiFuGrouped->keyBy(fn ($r) => $r->user_id . '_' . $r->day_date);
            $kpiRecByKey = $allKpiRecGrouped->keyBy(fn ($r) => $r->user_id . '_' . $r->day_date);
            $allKpiKeys = $kpiFuByKey->keys()->merge($kpiRecByKey->keys())->unique();

            $kpiTotalMissing = 0;
            $kpiMissingStaffIds = [];
            foreach ($allKpiKeys as $key) {
                $fuItem = $kpiFuByKey->get($key);
                $recItem = $kpiRecByKey->get($key);
                $calls = (int) ($fuItem->call_follow_ups ?? 0);
                $recs = (int) ($recItem->recordings_uploaded ?? 0);
                if ($calls > $recs) {
                    $kpiTotalMissing += ($calls - $recs);
                    $uid = $fuItem->user_id ?? $recItem->user_id;
                    if ($uid) {
                        $kpiMissingStaffIds[$uid] = true;
                    }
                }
            }

            $kpis = [
                'total_staff' => $staffUsers->count(),
                'total_follow_ups' => (int) $allKpiFuGrouped->sum('total_follow_ups'),
                'total_call_follow_ups' => (int) $allKpiFuGrouped->sum('call_follow_ups'),
                'total_recordings' => (int) $allKpiRecGrouped->sum('recordings_uploaded'),
                'total_missing' => $kpiTotalMissing,
                'staff_with_missing' => count($kpiMissingStaffIds),
                'pending_review' => (int) $allKpiRecGrouped->sum('pending_count'),
                'verified_count' => (int) $allKpiRecGrouped->sum('verified_count'),
                'flagged_count' => (int) $allKpiRecGrouped->sum('flagged_count'),
            ];

            return response()->json([
                'status' => true,
                'date_range' => ['from' => $fromDate, 'to' => $toDate],
                'kpis' => $kpis,
                'staff_options' => $staffOptions,
                'data' => $rows,
            ]);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@dailySummary error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to fetch daily call recording summary.',
            ], 500);
        }
    }

    /**
     * Get a specific staff member's follow-ups and uploaded recordings for a date/range.
     */
    public function staffDetail(Request $request, $userId)
    {
        try {
            $authUser = $this->resolveAuthUser($request);
            if (
                (!$this->isAdminOrManager($authUser) && (int) $authUser?->id !== (int) $userId)
                || ($this->isSalesManagerRole($authUser) && !$this->canAccessTeamRecord($authUser, (int) $userId))
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized to view this staff detail.',
                ], 403);
            }

            $staff = User::find($userId, ['id', 'name', 'role', 'email', 'phone']);
            if (!$staff) {
                return response()->json([
                    'status' => false,
                    'message' => 'Staff user not found.',
                ], 404);
            }

            $singleDate = $request->input('date');
            $fromDate = $request->input('from_date') ?? $request->input('start_date') ?? $singleDate;
            $toDate = $request->input('to_date') ?? $request->input('end_date') ?? $singleDate;

            $fuQuery = LeadFollowUp::with(['lead:id,name,phone,model_variant'])
                ->where('user_id', $staff->id)
                ->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                });
            if ($fromDate) {
                $fuQuery->whereDate('follow_up_date', '>=', $fromDate);
            }
            if ($toDate) {
                $fuQuery->whereDate('follow_up_date', '<=', $toDate);
            }
            $followUps = $fuQuery->orderByDesc('id')->get();

            $recQuery = CallRecording::with(['lead:id,name,phone', 'followUp:id,lead_id,follow_up_date,follow_up_time,status,notes', 'reviewer:id,name,role'])
                ->where('user_id', $staff->id);
            if ($fromDate) {
                $recQuery->whereDate('recording_date', '>=', $fromDate);
            }
            if ($toDate) {
                $recQuery->whereDate('recording_date', '<=', $toDate);
            }
            $recordings = $recQuery->orderByDesc('id')->get();

            return response()->json([
                'status' => true,
                'staff' => $staff,
                'date_range' => ['from' => $fromDate, 'to' => $toDate],
                'follow_ups' => $followUps,
                'recordings' => $recordings,
            ]);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@staffDetail error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to load staff detail.',
            ], 500);
        }
    }

    /**
     * Store single or bulk call recordings (supports `file` or `files[]`).
     */
    public function store(Request $request)
    {
        try {
            $user = $this->resolveAuthUser($request);
            if (!$user) {
                return response()->json(['status' => false, 'message' => 'Unauthenticated.'], 401);
            }

            $request->validate([
                'recording_date' => 'nullable|date',
                'batch_id' => 'nullable|string|max:64',
                'lead_id' => 'nullable|exists:leads,id',
                'follow_up_id' => 'nullable|exists:lead_follow_ups,id',
                'call_time' => 'nullable|string|max:50',
                'phone_number' => 'nullable|string|max:30',
                'notes' => 'nullable|string|max:2000',
            ]);

            $uploadedFiles = [];
            if ($request->hasFile('files')) {
                $filesInput = $request->file('files');
                $uploadedFiles = is_array($filesInput) ? $filesInput : [$filesInput];
            } elseif ($request->hasFile('file')) {
                $uploadedFiles = [$request->file('file')];
            }

            if (empty($uploadedFiles)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please select at least one audio recording file to upload.',
                ], 422);
            }

            foreach ($uploadedFiles as $idx => $file) {
                if (!$file || !$file->isValid()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'One of the selected audio files failed to upload properly.',
                    ], 422);
                }

                $ext = strtolower($file->getClientOriginalExtension());
                if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                    return response()->json([
                        'status' => false,
                        'message' => "Unsupported file format (.{$ext}) for '{$file->getClientOriginalName()}'. Allowed: " . implode(', ', self::ALLOWED_EXTENSIONS),
                    ], 422);
                }

                if ($file->getSize() > self::MAX_FILE_BYTES) {
                    return response()->json([
                        'status' => false,
                        'message' => "File '{$file->getClientOriginalName()}' exceeds the 50MB limit.",
                    ], 422);
                }
            }

            $recordingDate = $request->filled('recording_date')
                ? Carbon::parse($request->recording_date)->toDateString()
                : Carbon::today()->toDateString();

            $batchId = $request->filled('batch_id')
                ? $request->batch_id
                : ('batch_' . $user->id . '_' . now()->format('YmdHis') . '_' . Str::random(5));

            $relativeDir = 'uploads/call-recordings/' . $recordingDate;
            $destinationPath = public_path($relativeDir);
            if (!File::isDirectory($destinationPath)) {
                File::makeDirectory($destinationPath, 0755, true, true);
            }

            $created = [];
            foreach ($uploadedFiles as $file) {
                $ext = strtolower($file->getClientOriginalExtension());
                $originalName = $file->getClientOriginalName();
                $mimeType = $file->getClientMimeType() ?: $file->getMimeType();
                $fileSize = (int) $file->getSize();

                $storedName = 'rec_' . $user->id . '_' . time() . '_' . Str::random(8) . '.' . $ext;
                $file->move($destinationPath, $storedName);
                $fullStoredPath = $destinationPath . DIRECTORY_SEPARATOR . $storedName;

                // Auto-detect 10-digit phone number from filename if not supplied explicitly
                $phoneNumber = $request->phone_number;
                if (!$phoneNumber && preg_match('/(?:\+91[\s-]?)?([6-9]\d{9})/', $originalName, $matches)) {
                    $phoneNumber = $matches[1];
                }

                try {
                    $recording = CallRecording::create([
                        'user_id' => $user->id,
                        'lead_id' => $request->lead_id ?: null,
                        'follow_up_id' => $request->follow_up_id ?: null,
                        'batch_id' => $batchId,
                        'recording_date' => $recordingDate,
                        'call_time' => $request->call_time,
                        'phone_number' => $phoneNumber,
                        'file_path' => '/' . $relativeDir . '/' . $storedName,
                        'original_name' => $originalName,
                        'mime_type' => $mimeType,
                        'file_size' => $fileSize,
                        'notes' => $request->notes,
                        'review_status' => 'pending',
                    ]);
                } catch (\Throwable $dbEx) {
                    if (File::exists($fullStoredPath)) {
                        File::delete($fullStoredPath);
                    }
                    throw $dbEx;
                }

                $recording->load(['user:id,name,role', 'lead:id,name,phone']);
                $created[] = $recording;
            }

            return response()->json([
                'status' => true,
                'message' => 'Call recording uploaded successfully!',
                'batch_id' => $batchId,
                'data' => $created,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to upload call recording(s).',
            ], 500);
        }
    }

    /**
     * Stream an audio recording securely (supports HTTP Range requests via response()->file).
     */
    public function stream(Request $request, $id)
    {
        try {
            $user = $this->resolveAuthUser($request);
            $recording = CallRecording::find($id);

            if (!$recording) {
                return response()->json(['status' => false, 'message' => 'Recording not found.'], 404);
            }

            if (
                (!$this->isAdminOrManager($user) && (int) $recording->user_id !== (int) $user?->id)
                || ($this->isSalesManagerRole($user) && !$this->canAccessTeamRecord($user, $recording->user_id))
            ) {
                return response()->json(['status' => false, 'message' => 'Unauthorized to access this recording.'], 403);
            }

            $relative = ltrim((string) $recording->file_path, '/');
            $fullPath = public_path($relative);
            if (!File::exists($fullPath)) {
                $altPath = storage_path('app/public/' . $relative);
                if (File::exists($altPath)) {
                    $fullPath = $altPath;
                } else {
                    return response()->json(['status' => false, 'message' => 'Audio file missing on server.'], 404);
                }
            }

            $mime = $recording->mime_type ?: File::mimeType($fullPath) ?: 'audio/mpeg';

            return response()->file($fullPath, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="' . addslashes($recording->original_name ?: basename($fullPath)) . '"',
            ]);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@stream error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Unable to stream audio recording.',
            ], 500);
        }
    }

    /**
     * Verify or Flag a call recording (Admin & Sales Manager only).
     */
    public function review(Request $request, $id)
    {
        try {
            $user = $this->resolveAuthUser($request);
            if (!$this->isAdminOrManager($user)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin or Sales Manager can verify or flag call recordings.',
                ], 403);
            }

            $recording = CallRecording::find($id);
            if (!$recording) {
                return response()->json(['status' => false, 'message' => 'Recording not found.'], 404);
            }

            if ($this->isSalesManagerRole($user) && !$this->canAccessTeamRecord($user, $recording->user_id)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized to review recordings outside your team.',
                ], 403);
            }

            $validated = $request->validate([
                'review_status' => 'required|in:pending,verified,flagged',
                'review_remark' => 'nullable|string|max:2000',
            ]);

            $recording->update([
                'review_status' => $validated['review_status'],
                'review_remark' => $validated['review_remark'] ?? null,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            $recording->load(['user:id,name,role', 'lead:id,name,phone', 'reviewer:id,name,role']);

            return response()->json([
                'status' => true,
                'message' => 'Call recording marked as ' . $validated['review_status'] . '.',
                'data' => $recording,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@review error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update review status.',
            ], 500);
        }
    }

    /**
     * Delete a call recording (owner if still pending, or Admin/Sales Manager).
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $this->resolveAuthUser($request);
            $recording = CallRecording::find($id);

            if (!$recording) {
                return response()->json(['status' => false, 'message' => 'Recording not found.'], 404);
            }

            $isManager = $this->isAdminOrManager($user);
            $isOwner = (int) $recording->user_id === (int) $user?->id;

            if (
                (!$isManager && !$isOwner)
                || ($this->isSalesManagerRole($user) && !$this->canAccessTeamRecord($user, $recording->user_id))
            ) {
                return response()->json(['status' => false, 'message' => 'Unauthorized to delete this recording.'], 403);
            }

            if (!$isManager && $recording->review_status === 'verified') {
                return response()->json([
                    'status' => false,
                    'message' => 'Verified recordings cannot be deleted.',
                ], 403);
            }

            $relative = ltrim((string) $recording->file_path, '/');
            $fullPath = public_path($relative);
            if (File::exists($fullPath)) {
                File::delete($fullPath);
            }

            $recording->delete();

            return response()->json([
                'status' => true,
                'message' => 'Call recording deleted successfully.',
            ]);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@destroy error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete call recording.',
            ], 500);
        }
    }

    /**
     * Delete all call recordings (and their audio files) older than 1 month
     * (recording_date strictly before today minus 1 month, e.g. < 2026-10-26 on 2026-11-26).
     * Supports dry_run=true to preview count before confirming deletion.
     */
    public function deleteOlderThanMonth(Request $request)
    {
        try {
            $user = $this->resolveAuthUser($request);
            if (!$this->isAdminOrManager($user)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin or Sales Manager can delete old call recordings.',
                ], 403);
            }

            $cutoffDate = Carbon::today()->subMonthNoOverflow()->toDateString();

            $query = CallRecording::query()->where(function ($q) use ($cutoffDate) {
                $q->whereDate('recording_date', '<', $cutoffDate)
                  ->orWhere(function ($sq) use ($cutoffDate) {
                      $sq->whereNull('recording_date')
                         ->whereDate('created_at', '<', $cutoffDate);
                  });
            });
            $this->applyUserColumnScope($query, 'user_id', $user);

            if ($request->boolean('dry_run')) {
                $count = (clone $query)->count();
                return response()->json([
                    'status' => true,
                    'cutoff_date' => $cutoffDate,
                    'count' => $count,
                ]);
            }

            $recordings = $query->get();
            $deletedCount = 0;

            foreach ($recordings as $recording) {
                $relative = ltrim((string) $recording->file_path, '/');
                if ($relative !== '') {
                    $fullPath = public_path($relative);
                    if (File::exists($fullPath)) {
                        File::delete($fullPath);
                    }
                    $altPath = storage_path('app/public/' . $relative);
                    if (File::exists($altPath)) {
                        File::delete($altPath);
                    }
                }
                $recording->forceDelete();
                $deletedCount++;
            }

            return response()->json([
                'status' => true,
                'cutoff_date' => $cutoffDate,
                'deleted_count' => $deletedCount,
                'message' => $deletedCount > 0
                    ? "Deleted {$deletedCount} call recording(s) recorded before {$cutoffDate}."
                    : "No call recordings found before {$cutoffDate}.",
            ]);
        } catch (\Throwable $e) {
            Log::error('CallRecordingController@deleteOlderThanMonth error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete old call recordings.',
            ], 500);
        }
    }
}
