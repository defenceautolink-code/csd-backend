<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\CustomerToken;
use App\Models\Deal;
use App\Models\DealPayment;
use App\Models\DiscountApproval;
use App\Models\InstallmentInvoice;
use App\Models\Insurance;
use App\Models\Lead;
use App\Models\LeadAssignmentHistory;
use App\Models\LeadFollowUp;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Quotation;
use App\Models\User;
use App\Models\WishSetting;
use App\Models\ActivityLog;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeadController extends Controller
{
    /**
     * Ensure budget column exists in leads table gracefully
     */
    protected static function ensureBudgetColumn()
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('leads', 'budget')) {
                \Illuminate\Support\Facades\Schema::table('leads', function ($table) {
                    $table->decimal('budget', 15, 2)->nullable()->after('priority');
                });
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Auto-add budget column notice: ' . $e->getMessage());
        }
    }
    /**
     * Get list of all leads with associated relationships & filters
     * Supports backend role-based access control for authenticated user
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = Lead::with([
                'brand',
                'model',
                'variant',
                'source',
                'status',
                'assignedUser',
                'latestAssignment.assignedByUser',
                'latestAssignment.assignedToUser',
            ]);

            // Trash / Deleted Records Filter
            $isTrashView = $request->get('status') === 'deleted' || $request->boolean('trash') || $request->get('filter') === 'deleted';
            if ($isTrashView) {
                $query->withTrashed()->where(function ($q) {
                    $q->where('record_status', 'deleted')->orWhereNotNull('deleted_at');
                });
            } else {
                $query->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                });
            }

            // Backend Role-Based Lead Access:
            // Sales Executive receives only their assigned leads; Sales Manager receives only their team's leads
            $this->applyUserColumnScope($query, 'assigned_to', $user);

            // Search across customer name, phone, email, model/variant, city, brand
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%' . $search . '%')
                      ->orWhere('phone', 'like', '%' . $search . '%')
                      ->orWhere('email', 'like', '%' . $search . '%')
                      ->orWhere('model_variant', 'like', '%' . $search . '%')
                      ->orWhere('city', 'like', '%' . $search . '%')
                      ->orWhere('posting', 'like', '%' . $search . '%')
                      ->orWhere('brand_name', 'like', '%' . $search . '%');
                });
            }

            // Filter by Posting
            if ($request->filled('posting')) {
                $query->where('posting', 'like', '%' . $request->posting . '%');
            }

            // Filter by Priority (Hot / Warm / Cold)
            if ($request->filled('priority')) {
                $query->where('priority', ucfirst(strtolower($request->priority)));
            }

            // Filter by Vehicle Segment (2 Wheeler / 4 Wheeler)
            if ($request->filled('vehicle_segment')) {
                $query->where('vehicle_segment', $request->vehicle_segment);
            }

            // Filter by Status Name or Status ID
            if ($request->filled('status') && $request->status !== 'deleted') {
                $statusReq = trim($request->status);
                if (strcasecmp($statusReq, 'working') === 0) {
                    $query->where(function ($q) {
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
                    });
                } elseif (stripos($statusReq, 'follow') !== false) {
                    $query->where(function ($q) {
                        $q->where('status_name', 'like', '%Follow%')
                          ->orWhere('status_name', 'like', '%Discount%');
                    })
                    ->where('status_name', 'not like', '%Quote%')
                    ->where('status_name', 'not like', '%Quotation%')
                    ->where('status_name', 'not like', '%Deal%')
                    ->where('status_name', 'not like', '%Booking%')
                    ->where('status_name', 'not like', '%Drop%')
                    ->where('status_name', 'not like', '%Lost%');
                } elseif (stripos($statusReq, 'quote') !== false) {
                    $query->where(function ($q) {
                        $q->where('status_name', 'like', '%Quote%')
                          ->orWhere('status_name', 'like', '%Quotation%');
                    });
                } elseif (stripos($statusReq, 'deal') !== false || stripos($statusReq, 'booking') !== false) {
                    $query->where(function ($q) {
                        $q->where('status_name', 'like', '%Deal%')
                          ->orWhere('status_name', 'like', '%Booking%')
                          ->orWhere('status_name', 'like', '%Won%');
                    });
                } elseif (stripos($statusReq, 'drop') !== false) {
                    $query->where('status_name', 'like', '%Drop%');
                } elseif (stripos($statusReq, 'lost') !== false) {
                    $query->where('status_name', 'like', '%Lost%');
                } elseif (stripos($statusReq, 'new') !== false) {
                    $query->where('status_name', 'New');
                } else {
                    $query->where('status_name', $statusReq);
                }
            }
            if ($request->filled('status_id')) {
                $query->where('status_id', $request->status_id);
            }

            // Filter by Discount Approval Status (none / pending / approved / rejected)
            if ($request->filled('discount_approval_status')) {
                $query->where('discount_approval_status', strtolower($request->discount_approval_status));
            }

            // Filter by Brand
            if ($request->filled('brand_id')) {
                $query->where('brand_id', $request->brand_id);
            }

            // Filter by Model
            if ($request->filled('model_id')) {
                $query->where('model_id', $request->model_id);
            }

            // Filter by Variant
            if ($request->filled('variant_id')) {
                $query->where('variant_id', $request->variant_id);
            }

            // Filter by Source
            if ($request->filled('source_id')) {
                $query->where('source_id', $request->source_id);
            }

            // Filter by Assigned User (Admin/Manager filter)
            if ($request->filled('assigned_to')) {
                $query->where('assigned_to', $request->assigned_to);
            }

            // Filter by Missing Birthday / Anniversary
            if ($request->filled('date_status') || $request->filled('dates_filter')) {
                $dateFilter = $request->input('date_status') ?? $request->input('dates_filter');
                if ($dateFilter === 'missing_birth_date' || $dateFilter === 'no_birth_date') {
                    $query->where(function ($q) {
                        $q->whereNull('birth_date')->orWhere('birth_date', '');
                    });
                } elseif ($dateFilter === 'missing_anniversary_date' || $dateFilter === 'no_anniversary_date') {
                    $query->where(function ($q) {
                        $q->whereNull('anniversary_date')->orWhere('anniversary_date', '');
                    });
                } elseif ($dateFilter === 'missing_both' || $dateFilter === 'no_both_dates') {
                    $query->where(function ($q) {
                        $q->where(function ($q1) {
                            $q1->whereNull('birth_date')->orWhere('birth_date', '');
                        })->where(function ($q2) {
                            $q2->whereNull('anniversary_date')->orWhere('anniversary_date', '');
                        });
                    });
                } elseif ($dateFilter === 'has_both') {
                    $query->whereNotNull('birth_date')
                          ->where('birth_date', '!=', '')
                          ->whereNotNull('anniversary_date')
                          ->where('anniversary_date', '!=', '');
                }
            }

            // Date Range & Single Date Filters (start_date, end_date, startDate, endDate, from_date, to_date, date)
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
            $singleDate = $request->input('date');

            $dateField = $request->input('date_field', 'created_at');
            if (!in_array($dateField, ['created_at', 'updated_at', 'birth_date', 'anniversary_date'])) {
                $dateField = 'created_at';
            }

            if (!empty($singleDate)) {
                $query->whereDate($dateField, $singleDate);
            } else {
                if (!empty($startDate)) {
                    $query->whereDate($dateField, '>=', $startDate);
                }
                if (!empty($endDate)) {
                    $query->whereDate($dateField, '<=', $endDate);
                }
            }

            // Handle Pagination or Full List
            $perPage = (int) $request->get('per_page', 0);
            if ($perPage > 0 || $request->filled('page')) {
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->latest()->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Leads retrieved successfully',
                    'data' => $paginated->items(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                    ],
                ]);
            }

            $leads = $query->latest()->get();

            return response()->json([
                'status' => true,
                'message' => 'Leads retrieved successfully',
                'data' => $leads,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => count($leads),
                    'total' => count($leads),
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching leads.',
            ], 500);
        }
    }

    /**
     * Create a new customer lead
     */
    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                'phone' => 'required|string|max:20',
                'email' => 'nullable|email|max:255',
                'city' => 'nullable|string|max:100',
                'state' => 'nullable|string|max:100',
                'posting' => 'nullable|string|max:255',
                'birth_date' => 'nullable|date|before_or_equal:today',
                'anniversary_date' => 'nullable|date|before_or_equal:today',
                'vehicle_segment' => 'nullable|string',
                'brand_id' => 'nullable',
                'brand_name' => 'nullable|string|max:255',
                'model_id' => 'nullable',
                'variant_id' => 'nullable',
                'model_variant' => 'nullable|string|max:255',
                'priority' => 'nullable|string',
                'budget' => 'nullable|numeric',
                'purchase_timeline' => 'nullable|string|max:100',
                'source_id' => 'nullable',
                'source_name' => 'nullable|string|max:100',
                'status_id' => 'nullable',
                'status_name' => 'nullable|string|max:100',
                'assigned_to' => 'nullable',
                'assigned_user_name' => 'nullable|string|max:100',
            ]);

            // Block creating a lead if the same mobile number or email already exists in Trash
            $rawPhone = (string) $request->phone;
            $phoneDigits = preg_replace('/\D+/', '', $rawPhone);
            $last10Phone = strlen($phoneDigits) > 10 ? substr($phoneDigits, -10) : $phoneDigits;

            if (!preg_match('/^[6-9]\d{9}$/', $last10Phone)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid 10-digit mobile number starting with 6, 7, 8, or 9.',
                ], 422);
            }

            if ($last10Phone !== '') {
                $trashedByPhone = Lead::withTrashed()
                    ->where(function ($q) {
                        $q->whereNotNull('deleted_at')->orWhere('record_status', 'deleted');
                    })
                    ->where(function ($q) use ($last10Phone, $rawPhone) {
                        $q->where('phone', $last10Phone)
                          ->orWhere('phone', trim($rawPhone))
                          ->orWhere('phone', 'like', '%' . $last10Phone);
                    })
                    ->first();

                if ($trashedByPhone) {
                    return response()->json([
                        'status' => false,
                        'in_trash' => true,
                        'message' => 'This mobile number is already registered in a deleted lead in Trash. Please restore it or permanently delete it from Trash before adding this number again.',
                    ], 422);
                }
            }

            if ($request->filled('email')) {
                $normalizedEmail = strtolower(trim((string) $request->email));
                $trashedByEmail = Lead::withTrashed()
                    ->where(function ($q) {
                        $q->whereNotNull('deleted_at')->orWhere('record_status', 'deleted');
                    })
                    ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->first();

                if ($trashedByEmail) {
                    return response()->json([
                        'status' => false,
                        'in_trash' => true,
                        'message' => 'This email address is already registered in a deleted lead in Trash. Please restore it or permanently delete it from Trash before adding this email again.',
                    ], 422);
                }
            }

            // Auto-fill brand
            $brandId = $request->filled('brand_id') && is_numeric($request->brand_id) ? (int) $request->brand_id : null;
            $brandName = $request->brand_name;
            if ($brandId && !$brandName) {
                $brand = Brand::find($brandId);
                $brandName = $brand ? $brand->name : null;
            } elseif (!$brandId && $brandName) {
                $brand = Brand::where('name', $brandName)->first();
                $brandId = $brand ? $brand->id : null;
            }

            // Auto-fill Model & Variant
            $modelId = $request->filled('model_id') && is_numeric($request->model_id) ? (int) $request->model_id : null;
            $variantId = $request->filled('variant_id') && is_numeric($request->variant_id) ? (int) $request->variant_id : null;

            $modelObj = $modelId ? \App\Models\VehicleModel::find($modelId) : null;
            $variantObj = $variantId ? \App\Models\VehicleVariant::find($variantId) : null;

            if ($variantObj && !$modelId && $variantObj->model_id) {
                $modelId = $variantObj->model_id;
                $modelObj = $variantObj->model ?? \App\Models\VehicleModel::find($modelId);
            }

            if ($modelObj && !$brandId && $modelObj->brand_id) {
                $brandId = $modelObj->brand_id;
                $brandName = $brandName ?: ($modelObj->brand?->name ?? Brand::find($brandId)?->name);
            }

            // Auto-populate model_variant string if not explicitly passed
            $modelVariant = $request->input('model_variant');
            if (empty($modelVariant)) {
                if ($modelObj && $variantObj) {
                    $modelVariant = trim($modelObj->name . ' ' . $variantObj->name);
                } elseif ($variantObj) {
                    $modelVariant = $variantObj->name;
                } elseif ($modelObj) {
                    $modelVariant = $modelObj->name;
                } else {
                    $modelVariant = 'Vehicle Requirement';
                }
            }

            // Auto-fill source
            $sourceId = $request->filled('source_id') && is_numeric($request->source_id) ? (int) $request->source_id : null;
            $sourceName = $request->source_name;
            if ($sourceId && !$sourceName) {
                $source = LeadSource::find($sourceId);
                $sourceName = $source ? $source->title : null;
            } elseif (!$sourceId && $sourceName) {
                $source = LeadSource::where('title', $sourceName)->first();
                $sourceId = $source ? $source->id : null;
            }

            // Auto-fill status: Default to static 'New'
            $statusName = $request->status_name ?: ($request->status ?: 'New');
            if (is_numeric($statusName) && $request->filled('status_id')) {
                $statusObj = LeadStatus::find($statusName);
                $statusName = $statusObj ? $statusObj->name : 'New';
            }
            $statusId = null;

            // Vehicle segment normalization
            $segment = $request->filled('vehicle_segment') ? $request->vehicle_segment : ($modelObj->vehicle_segment ?? '4 Wheeler');
            if (stripos($segment, '2') !== false) {
                $segment = '2 Wheeler';
            } else {
                $segment = '4 Wheeler';
            }

            // Priority normalization
            $priority = 'Hot';
            if ($request->filled('priority')) {
                $p = ucfirst(strtolower($request->priority));
                if (in_array($p, ['Hot', 'Warm', 'Cold'])) {
                    $priority = $p;
                }
            }

            // Safe Date Parsing
            $birthDate = $request->filled('birth_date') ? date('Y-m-d', strtotime($request->birth_date)) : null;
            $anniversaryDate = $request->filled('anniversary_date') ? date('Y-m-d', strtotime($request->anniversary_date)) : null;

            $authUser = $this->currentAuthUser($request);
            if ($authUser && $this->isSalesExecutiveRole($authUser)) {
                $assignedToId = (int) $authUser->id;
                $assignedUserName = $authUser->name;
            } else {
                [$assignedToId, $assignedUserName] = $this->resolveAssignToUser($request->assigned_to, $request->assigned_user_name);
            }
            $assignById = $this->resolveAssignByUserId($request->assign_by);

            self::ensureBudgetColumn();
            $hasBudget = \Illuminate\Support\Facades\Schema::hasColumn('leads', 'budget');

            $lead = \Illuminate\Support\Facades\DB::transaction(function () use (
                $request, $brandId, $brandName, $modelId, $variantId, $modelVariant, $sourceId, $sourceName, $statusId, $statusName,
                $segment, $priority, $birthDate, $anniversaryDate, $assignedToId, $assignedUserName, $assignById, $hasBudget
            ) {
                $createPayload = [
                    'name' => $request->name,
                    'email' => $request->filled('email') ? $request->email : null,
                    'phone' => $request->phone,
                    'city' => $request->filled('city') ? $request->city : null,
                    'state' => $request->filled('state') ? $request->state : null,
                    'posting' => $request->filled('posting') ? $request->posting : null,
                    'birth_date' => $birthDate,
                    'anniversary_date' => $anniversaryDate,
                    'vehicle_segment' => $segment,
                    'brand_id' => $brandId,
                    'brand_name' => $brandName,
                    'model_id' => $modelId,
                    'variant_id' => $variantId,
                    'model_variant' => $modelVariant,
                    'priority' => $priority,
                    'purchase_timeline' => $request->filled('purchase_timeline') ? $request->purchase_timeline : null,
                    'source_id' => $sourceId,
                    'source_name' => $sourceName,
                    'status_id' => $statusId,
                    'status_name' => $statusName,
                    'assigned_to' => $assignedToId,
                    'assigned_user_name' => $assignedUserName,
                ];

                if ($hasBudget) {
                    $createPayload['budget'] = $request->filled('budget') ? (float) $request->budget : null;
                }

                $lead = Lead::create($createPayload);

                // Automatically log initial assignment history with resolved user IDs
                if ($assignedToId) {
                    LeadAssignmentHistory::create([
                        'lead_id' => $lead->id,
                        'assign_to' => $assignedToId,
                        'assign_by' => $assignById,
                        'remarks' => $request->remarks ?: 'Initial lead creation assignment',
                    ]);
                }

                return $lead;
            });

            $lead->load([
                'brand',
                'model',
                'variant',
                'source',
                'status',
                'assignedUser',
                'latestAssignment.assignedByUser',
                'latestAssignment.assignedToUser',
            ]);

            if ($assignedToId && (int) $assignedToId !== (int) ($request->user('sanctum')?->id ?? 0)) {
                app(NotificationService::class)->sendToUser(
                    (int) $assignedToId,
                    'New Inquiry Assigned',
                    "Inquiry #{$lead->id} ({$lead->name}) has been assigned to you.",
                    'lead_assigned',
                    'lead',
                    (int) $lead->id,
                    ['lead_id' => $lead->id, 'customer_name' => $lead->name]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Lead created successfully!',
                'data' => $lead,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while creating lead.',
            ], 500);
        }
    }

    /**
     * Get a single customer lead
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $lead = Lead::with([
                'brand',
                'model',
                'variant',
                'source',
                'status',
                'assignedUser',
                'latestAssignment.assignedByUser',
                'latestAssignment.assignedToUser',
                'followUps.user',
                'assignmentHistories.assignedByUser',
                'insurances.renewalHistories',
                'deals.insurances.renewalHistories',
                'deals.payments',
                'latestDeal.insurances.renewalHistories',
                'latestDeal.payments',
                'payments',
            ])->find($id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found',
                ], 404);
            }

            // Scope check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to access this lead.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'message' => 'Lead details',
                'data' => $lead,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching lead details.',
            ], 500);
        }
    }

    /**
     * Update an existing customer lead
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $user = $this->currentAuthUser();
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to delete this lead.',
                ], 403);
            }

            // Scope check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to update this lead.',
                ], 403);
            }

            $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'phone' => 'sometimes|required|string|max:20',
                'email' => 'nullable|email|max:255',
                'city' => 'nullable|string|max:100',
                'state' => 'nullable|string|max:100',
                'posting' => 'nullable|string|max:255',
                'birth_date' => 'nullable|date|before_or_equal:today',
                'anniversary_date' => 'nullable|date|before_or_equal:today',
                'vehicle_segment' => 'sometimes|required|string|in:2 Wheeler,4 Wheeler,2 wheeler,4 wheeler',
                'brand_id' => 'nullable|exists:brands,id',
                'brand_name' => 'nullable|string|max:255',
                'model_id' => 'nullable',
                'variant_id' => 'nullable',
                'model_variant' => 'sometimes|nullable|string|max:255',
                'priority' => 'sometimes|required|string|in:Hot,Warm,Cold,hot,warm,cold',
                'budget' => 'nullable|numeric',
                'purchase_timeline' => 'nullable|string|max:100',
                'source_id' => 'nullable|exists:lead_sources,id',
                'source_name' => 'nullable|string|max:100',
                'status_id' => 'nullable',
                'status_name' => 'nullable|string|max:100',
                'assigned_to' => 'nullable',
                'assigned_user_name' => 'nullable|string|max:100',
            ]);

            // Block creating a lead if the same mobile number or email already exists in Trash
            $rawPhone = (string) $request->phone;
            $phoneDigits = preg_replace('/\D+/', '', $rawPhone);
            $last10Phone = strlen($phoneDigits) > 10 ? substr($phoneDigits, -10) : $phoneDigits;

            if (!preg_match('/^[6-9]\d{9}$/', $last10Phone)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid 10-digit mobile number starting with 6, 7, 8, or 9.',
                ], 422);
            }

            if ($last10Phone !== '') {
                $trashedByPhone = Lead::withTrashed()
                    ->where(function ($q) {
                        $q->whereNotNull('deleted_at')->orWhere('record_status', 'deleted');
                    })
                    ->where(function ($q) use ($last10Phone, $rawPhone) {
                        $q->where('phone', $last10Phone)
                          ->orWhere('phone', trim($rawPhone))
                          ->orWhere('phone', 'like', '%' . $last10Phone);
                    })
                    ->first();

                if ($trashedByPhone) {
                    return response()->json([
                        'status' => false,
                        'in_trash' => true,
                        'message' => 'This mobile number is already registered in a deleted lead in Trash. Please restore it or permanently delete it from Trash before adding this number again.',
                    ], 422);
                }
            }

            if ($request->filled('email')) {
                $normalizedEmail = strtolower(trim((string) $request->email));
                $trashedByEmail = Lead::withTrashed()
                    ->where(function ($q) {
                        $q->whereNotNull('deleted_at')->orWhere('record_status', 'deleted');
                    })
                    ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->first();

                if ($trashedByEmail) {
                    return response()->json([
                        'status' => false,
                        'in_trash' => true,
                        'message' => 'This email address is already registered in a deleted lead in Trash. Please restore it or permanently delete it from Trash before adding this email again.',
                    ], 422);
                }
            }

            // Auto-fill brand name if brand_id provided
            $brandName = $request->has('brand_name') ? $request->brand_name : $lead->brand_name;
            if ($request->filled('brand_id')) {
                $brand = Brand::find($request->brand_id);
                $brandName = $brand ? $brand->name : $brandName;
            }

            // Auto-fill source name if source_id provided
            $sourceName = $request->has('source_name') ? $request->source_name : $lead->source_name;
            if ($request->filled('source_id')) {
                $source = LeadSource::find($request->source_id);
                $sourceName = $source ? $source->title : $sourceName;
            }

            // Auto-fill status name (never allow null into NOT NULL status_name column)
            $statusNameInput = $request->input('status_name', $request->input('status'));
            $statusName = (is_string($statusNameInput) && trim($statusNameInput) !== '')
                ? trim($statusNameInput)
                : ($lead->status_name ?: 'New');
            if ($request->filled('status_id') && is_numeric($request->status_id)) {
                $status = LeadStatus::find($request->status_id);
                $statusName = $status ? $status->name : $statusName;
            } elseif ($request->filled('status_id') && !is_numeric($request->status_id)) {
                $statusName = $request->status_id;
            }

            $assignedToInput = $request->has('assigned_to') ? $request->assigned_to : $lead->assigned_to;
            $assignedUserNameInput = $request->has('assigned_user_name') ? $request->assigned_user_name : $lead->assigned_user_name;

            [$assignedToId, $assignedUserName] = $this->resolveAssignToUser($assignedToInput, $assignedUserNameInput);
            $assignById = $this->resolveAssignByUserId($request->assign_by);

            $isReassigned = ($assignedToId && $lead->assigned_to != $assignedToId) ||
                            ($assignedUserName && $lead->assigned_user_name !== $assignedUserName);

            $updateData = [
                'brand_name' => $brandName,
                'source_name' => $sourceName,
                'status_name' => $statusName,
                'assigned_to' => $assignedToId,
                'assigned_user_name' => $assignedUserName,
            ];

            if ($request->has('name')) $updateData['name'] = $request->name;
            if ($request->has('email')) $updateData['email'] = $request->email;
            if ($request->has('phone')) $updateData['phone'] = $request->phone;
            if ($request->has('city')) $updateData['city'] = $request->city;
            if ($request->has('state')) $updateData['state'] = $request->state;
            if ($request->has('posting')) $updateData['posting'] = $request->posting;
            if ($request->has('birth_date')) $updateData['birth_date'] = $request->birth_date;
            if ($request->has('anniversary_date')) $updateData['anniversary_date'] = $request->anniversary_date;
            if ($request->has('vehicle_segment')) $updateData['vehicle_segment'] = $request->vehicle_segment;
            if ($request->has('brand_id')) $updateData['brand_id'] = $request->brand_id;
            if ($request->has('model_id')) $updateData['model_id'] = $request->filled('model_id') ? $request->model_id : null;
            if ($request->has('variant_id')) $updateData['variant_id'] = $request->filled('variant_id') ? $request->variant_id : null;
            if ($request->filled('model_variant')) $updateData['model_variant'] = trim((string) $request->model_variant);
            if ($request->has('priority')) $updateData['priority'] = ucfirst(strtolower($request->priority));
            self::ensureBudgetColumn();
            $hasBudget = \Illuminate\Support\Facades\Schema::hasColumn('leads', 'budget');
            if ($request->has('budget') && $hasBudget) $updateData['budget'] = $request->filled('budget') ? (float) $request->budget : null;
            if ($request->has('purchase_timeline')) $updateData['purchase_timeline'] = $request->purchase_timeline;
            if ($request->has('source_id')) $updateData['source_id'] = $request->source_id;
            if ($request->has('status_id')) $updateData['status_id'] = $request->status_id;

            $lead->update($updateData);

            // If assignment changed, log to assignment history
            if ($isReassigned && $assignedToId) {
                LeadAssignmentHistory::create([
                    'lead_id' => $lead->id,
                    'assign_to' => $assignedToId,
                    'assign_by' => $assignById,
                    'remarks' => $request->assignment_remarks ?: $request->remarks ?: 'Lead executive reassignment',
                ]);
            }

            $lead->load([
                'brand',
                'model',
                'variant',
                'source',
                'status',
                'assignedUser',
                'latestAssignment.assignedByUser',
                'latestAssignment.assignedToUser',
            ]);

            if ($isReassigned && $assignedToId && (int) $assignedToId !== (int) ($request->user('sanctum')?->id ?? 0)) {
                app(NotificationService::class)->sendToUser(
                    (int) $assignedToId,
                    'Inquiry Assigned to You',
                    "Inquiry #{$lead->id} ({$lead->name}) has been assigned to you.",
                    'lead_assigned',
                    'lead',
                    (int) $lead->id,
                    ['lead_id' => $lead->id, 'customer_name' => $lead->name]
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Lead updated successfully!',
                'data' => $lead,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating lead.',
            ], 500);
        }
    }

    /**
     * Quick inline update for Birth Date and Anniversary Date
     */
    public function updateDates(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $user = $this->currentAuthUser();
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to delete this lead.',
                ], 403);
            }

            // Scope check for Sales Executive & Sales Manager team
            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to update this lead.',
                ], 403);
            }

            $updateData = [];
            if ($request->has('birth_date')) {
                $val = $request->input('birth_date');
                $updateData['birth_date'] = (!empty($val) && $val !== 'null' && $val !== 'undefined') ? date('Y-m-d', strtotime($val)) : null;
            }
            if ($request->has('anniversary_date')) {
                $val = $request->input('anniversary_date');
                $updateData['anniversary_date'] = (!empty($val) && $val !== 'null' && $val !== 'undefined') ? date('Y-m-d', strtotime($val)) : null;
            }

            $lead->update($updateData);

            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'Leads',
                'action' => 'edit',
                'detail' => "Updated dates for Lead #{$lead->id} ({$lead->name}): Birth Date: " . ($lead->birth_date ?? 'Not set') . ", Anniversary Date: " . ($lead->anniversary_date ?? 'Not set'),
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Lead dates updated successfully',
                'data' => $lead->fresh(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@updateDates error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update lead dates: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cascade soft-delete follow-ups, quotations, deals, and insurances when moving a lead to Trash.
     */
    private function cascadeSoftDeleteLeadChildren(int $leadId): void
    {
        LeadFollowUp::where('lead_id', $leadId)->update(['record_status' => 'deleted']);
        LeadFollowUp::where('lead_id', $leadId)->delete();

        Quotation::where('lead_id', $leadId)->update(['record_status' => 'deleted']);
        Quotation::where('lead_id', $leadId)->delete();

        $dealIds = Deal::where('lead_id', $leadId)->pluck('id')->all();
        if (!empty($dealIds)) {
            Deal::whereIn('id', $dealIds)->delete();
        }

        Insurance::where(function ($q) use ($leadId, $dealIds) {
            $q->where('lead_id', $leadId)
              ->orWhere('customer_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
        })->delete();
    }

    /**
     * Cascade restore follow-ups, quotations, deals, and non-cancelled insurances when restoring a lead.
     */
    private function cascadeRestoreLeadChildren(int $leadId): void
    {
        LeadFollowUp::withTrashed()->where('lead_id', $leadId)->update(['record_status' => 'active']);
        LeadFollowUp::withTrashed()->where('lead_id', $leadId)->restore();

        Quotation::withTrashed()->where('lead_id', $leadId)->update(['record_status' => 'active']);
        Quotation::withTrashed()->where('lead_id', $leadId)->restore();

        Deal::withTrashed()->where('lead_id', $leadId)->restore();

        $nonCancelledDealIds = Deal::where('lead_id', $leadId)
            ->where(function ($q) {
                $q->whereNull('deal_status')
                  ->orWhereRaw("LOWER(deal_status) != 'cancelled'");
            })
            ->pluck('id')
            ->all();

        $cancelledDealIds = Deal::withTrashed()
            ->where('lead_id', $leadId)
            ->whereRaw("LOWER(deal_status) = 'cancelled'")
            ->pluck('id')
            ->all();

        $insQuery = Insurance::onlyTrashed()->where(function ($q) use ($leadId, $nonCancelledDealIds) {
            $q->where('lead_id', $leadId)
              ->orWhere('customer_id', $leadId);
            if (!empty($nonCancelledDealIds)) {
                $q->orWhereIn('deal_id', $nonCancelledDealIds);
            }
        });

        if (!empty($cancelledDealIds)) {
            $insQuery->where(function ($q) use ($cancelledDealIds) {
                $q->whereNull('deal_id')
                  ->orWhereNotIn('deal_id', $cancelledDealIds);
            });
        }

        $insQuery->restore();
    }

    /**
     * Permanently delete all child records linked to a lead (insurances, deals, payments, tokens, quotations, follow-ups).
     */
    private function cascadeForceDeleteLeadChildren(int $leadId): void
    {
        $dealIds = Deal::withTrashed()->where('lead_id', $leadId)->pluck('id')->all();
        $followUpIds = LeadFollowUp::withTrashed()->where('lead_id', $leadId)->pluck('id')->all();

        $insurances = Insurance::withTrashed()->where(function ($q) use ($leadId, $dealIds) {
            $q->where('lead_id', $leadId)
              ->orWhere('customer_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
        })->get();

        foreach ($insurances as $ins) {
            $ins->renewalHistories()->delete();
            $ins->forceDelete();
        }

        InstallmentInvoice::where(function ($q) use ($leadId, $dealIds) {
            $q->where('lead_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
        })->delete();

        CustomerToken::where(function ($q) use ($leadId, $dealIds) {
            $q->where('lead_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
        })->delete();

        DealPayment::where(function ($q) use ($leadId, $dealIds) {
            $q->where('lead_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
        })->delete();

        DiscountApproval::where(function ($q) use ($leadId, $dealIds, $followUpIds) {
            $q->where('lead_id', $leadId);
            if (!empty($dealIds)) {
                $q->orWhereIn('deal_id', $dealIds);
            }
            if (!empty($followUpIds)) {
                $q->orWhereIn('follow_up_id', $followUpIds);
            }
        })->delete();

        Deal::withTrashed()->where('lead_id', $leadId)->forceDelete();
        LeadFollowUp::withTrashed()->where('lead_id', $leadId)->forceDelete();
        Quotation::withTrashed()->where('lead_id', $leadId)->forceDelete();
        LeadAssignmentHistory::where('lead_id', $leadId)->delete();
    }

    /**
     * Delete a customer lead
     */
    public function destroy($id)
    {
        try {
            $user = $this->currentAuthUser();
            $lead = Lead::find($id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to delete this lead.',
                ], 403);
            }

            DB::transaction(function () use ($lead) {
                $lead->update(['record_status' => 'deleted']);
                $lead->delete();
                $this->cascadeSoftDeleteLeadChildren($lead->id);
            });

            return response()->json([
                'status' => true,
                'message' => 'Lead and linked records moved to Trash successfully!',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting lead.',
            ], 500);
        }
    }

    /**
     * Restore a soft-deleted customer lead
     */
    public function restore($id)
    {
        try {
            $user = $this->currentAuthUser();
            $lead = Lead::withTrashed()->where('id', $id)->first();

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deleted lead not found',
                ], 404);
            }

            if (!$this->canAccessTeamRecord($user, $lead->assigned_to)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You do not have permission to restore this lead.',
                ], 403);
            }

            DB::transaction(function () use ($lead) {
                $lead->update(['record_status' => 'active']);
                $lead->restore();
                $this->cascadeRestoreLeadChildren($lead->id);
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer lead and associated follow-ups, quotations, deals & insurance restored successfully',
                'data' => $lead,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@restore error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while restoring lead.',
            ], 500);
        }
    }

    /**
     * Bulk Restore multiple customer leads
     */
    public function bulkRestore(Request $request)
    {
        try {
            $ids = $request->input('ids', $request->input('lead_ids', []));
            if (empty($ids) || !is_array($ids)) {
                return response()->json(['status' => false, 'message' => 'No lead IDs provided.'], 422);
            }

            DB::transaction(function () use ($ids) {
                foreach ($ids as $id) {
                    $lead = Lead::withTrashed()->where('id', $id)->first();
                    if ($lead) {
                        $lead->update(['record_status' => 'active']);
                        $lead->restore();
                        $this->cascadeRestoreLeadChildren($lead->id);
                    }
                }
            });

            return response()->json([
                'status' => true,
                'message' => count($ids) . ' leads and associated records restored successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while bulk restoring leads.',
            ], 500);
        }
    }

    /**
     * Permanently Delete (Hard Delete) a customer lead
     */
    public function forceDelete($id)
    {
        try {
            $lead = Lead::withTrashed()->find($id);

            if (!$lead) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lead record not found.',
                ], 404);
            }

            DB::transaction(function () use ($lead) {
                $this->cascadeForceDeleteLeadChildren($lead->id);
                $lead->forceDelete();
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer lead and all connected records permanently deleted.',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@forceDelete error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while permanently deleting lead.',
            ], 500);
        }
    }

    /**
     * Bulk Delete multiple customer leads
     */
    public function bulkDelete(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required_without:lead_ids|array',
                'ids.*' => 'integer',
                'lead_ids' => 'required_without:ids|array',
                'lead_ids.*' => 'integer',
            ]);

            $ids = $request->input('ids', $request->input('lead_ids', []));
            $count = 0;
            if (!empty($ids) && is_array($ids)) {
                DB::transaction(function () use ($ids, &$count) {
                    foreach ($ids as $id) {
                        $lead = Lead::find($id);
                        if ($lead) {
                            $lead->update(['record_status' => 'deleted']);
                            $lead->delete();
                            $this->cascadeSoftDeleteLeadChildren($lead->id);
                            $count++;
                        }
                    }
                });
            }

            return response()->json([
                'status' => true,
                'message' => 'Leads and linked records moved to Trash successfully!',
                'deleted_count' => $count,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@bulkDelete error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting leads.',
            ], 500);
        }
    }

    /**
     * Bulk Update Status for multiple leads
     */
    public function bulkStatus(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required_without:lead_ids|array',
                'ids.*' => 'integer',
                'lead_ids' => 'required_without:ids|array',
                'lead_ids.*' => 'integer',
                'status_id' => 'nullable|exists:lead_statuses,id',
                'status_name' => 'nullable|string|max:100',
            ]);

            $ids = $request->input('ids', $request->input('lead_ids', []));
            $statusName = $request->status_name;
            $statusId = $request->status_id;

            if ($statusId && !$statusName) {
                $status = LeadStatus::find($statusId);
                $statusName = $status ? $status->name : 'New';
            } elseif ($statusName && !$statusId) {
                $status = LeadStatus::where('name', $statusName)->first();
                $statusId = $status ? $status->id : null;
            }

            $count = Lead::whereIn('id', $ids)->update([
                'status_id' => $statusId,
                'status_name' => $statusName ?: 'New',
            ]);

            return response()->json([
                'status' => true,
                'message' => "Updated status for {$count} selected leads to '{$statusName}'.",
                'updated_count' => $count,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@bulkStatus error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating lead status.',
            ], 500);
        }
    }

    /**
     * Bulk Update Priority for multiple leads
     */
    public function bulkPriority(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required_without:lead_ids|array',
                'ids.*' => 'integer',
                'lead_ids' => 'required_without:ids|array',
                'lead_ids.*' => 'integer',
                'priority' => 'required|string|in:Hot,Warm,Cold,hot,warm,cold',
            ]);

            $ids = $request->input('ids', $request->input('lead_ids', []));
            $priority = ucfirst(strtolower($request->priority));
            $count = Lead::whereIn('id', $ids)->update([
                'priority' => $priority,
            ]);

            return response()->json([
                'status' => true,
                'message' => "Updated priority for {$count} selected leads to '{$priority}'.",
                'updated_count' => $count,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@bulkPriority error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating lead priority.',
            ], 500);
        }
    }

    /**
     * Bulk Assign Executive for multiple leads
     */
    public function bulkAssign(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required_without:lead_ids|array',
                'ids.*' => 'integer',
                'lead_ids' => 'required_without:ids|array',
                'lead_ids.*' => 'integer',
                'assigned_to' => 'nullable',
                'assigned_user_name' => 'nullable|string|max:255',
                'assign_by' => 'nullable',
                'remarks' => 'nullable|string|max:1000',
            ]);

            $authUser = $this->currentAuthUser($request);
            $ids = $request->input('ids', $request->input('lead_ids', []));

            [$assignedToId, $assignedUserName] = $this->resolveAssignToUser($request->assigned_to, $request->assigned_user_name);
            if ($this->isSalesManagerRole($authUser) && $assignedToId && !$this->canAccessTeamRecord($authUser, $assignedToId)) {
                return response()->json([
                    'status' => false,
                    'message' => 'You can only assign leads to Sales Executives in your own team.',
                ], 403);
            }
            $assignById = $this->resolveAssignByUserId($request->assign_by);

            $assignQuery = Lead::whereIn('id', $ids);
            $this->applyUserColumnScope($assignQuery, 'assigned_to', $authUser);
            $count = $assignQuery->update([
                'assigned_to' => $assignedToId,
                'assigned_user_name' => $assignedUserName,
            ]);

            // Bulk record assignment history
            $historyData = [];
            $now = now();

            foreach ($ids as $leadId) {
                $historyData[] = [
                    'lead_id' => $leadId,
                    'assign_to' => $assignedToId,
                    'assign_by' => $assignById,
                    'remarks' => $request->remarks ?: 'Bulk lead executive assignment',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($historyData)) {
                LeadAssignmentHistory::insert($historyData);
            }

            if ($assignedToId && $count > 0 && (int) $assignedToId !== (int) ($authUser?->id ?? 0)) {
                app(NotificationService::class)->sendToUser(
                    (int) $assignedToId,
                    'Inquiries Assigned',
                    "{$count} inquiry(s) have been assigned to you.",
                    'lead_assigned',
                    'lead',
                    !empty($ids) ? (int) $ids[0] : null,
                    ['count' => $count, 'lead_ids' => $ids]
                );
            }

            return response()->json([
                'status' => true,
                'message' => "Assigned {$count} selected leads to '{$assignedUserName}'.",
                'updated_count' => $count,
                'assigned_to' => $assignedToId,
                'assign_by' => $assignById,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@bulkAssign error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while assigning leads.',
            ], 500);
        }
    }

    /**
     * Bulk Import Customer Leads from CSV file upload or JSON payload
     */
    public function bulkImport(Request $request)
    {
        try {
            $request->validate([
                'file' => 'nullable|file|mimes:csv,txt,text,plain|max:10240',
                'leads' => 'nullable|array',
                'duplicate_action' => 'nullable|string|in:skip,update,allow',
                'default_assigned_to' => 'nullable',
                'default_status' => 'nullable|string',
                'default_priority' => 'nullable|string',
                'default_vehicle_segment' => 'nullable|string',
                'default_source' => 'nullable|string',
            ]);

            $duplicateAction = $request->input('duplicate_action', 'skip');
            $rawRows = [];

            // 1. Process from uploaded CSV File
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $path = $file->getRealPath();
                $handle = fopen($path, 'r');

                if ($handle === false) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Failed to open uploaded CSV file.',
                    ], 422);
                }

                // Detect and strip UTF-8 BOM if present
                $bom = fread($handle, 3);
                if ($bom !== "\xEF\xBB\xBF") {
                    rewind($handle);
                }

                // Read header row
                $header = fgetcsv($handle);
                if (!$header || empty(array_filter($header))) {
                    fclose($handle);
                    return response()->json([
                        'status' => false,
                        'message' => 'The uploaded file is empty or has an invalid header row.',
                    ], 422);
                }

                // Normalize header columns
                $normalizedHeader = array_map(function ($col) {
                    $cleaned = strtolower(trim(preg_replace('/[^a-zA-Z0-9_]/', '_', $col)));
                    $cleaned = preg_replace('/_+/', '_', $cleaned);

                    $map = [
                        'customer_name' => 'name',
                        'customer' => 'name',
                        'full_name' => 'name',
                        'mobile' => 'phone',
                        'mobile_number' => 'phone',
                        'phone_number' => 'phone',
                        'contact' => 'phone',
                        'contact_number' => 'phone',
                        'email_address' => 'email',
                        'mail' => 'email',
                        'segment' => 'vehicle_segment',
                        'type' => 'vehicle_segment',
                        'model_id' => 'model_id',
                        'variant_id' => 'variant_id',
                        'model' => 'model_variant',
                        'variant' => 'model_variant',
                        'vehicle' => 'model_variant',
                        'vehicle_model' => 'model_variant',
                        'car_model' => 'model_variant',
                        'lead_source' => 'source_name',
                        'source' => 'source_name',
                        'lead_status' => 'status_name',
                        'status' => 'status_name',
                        'assigned_to' => 'assigned_to',
                        'assigned_user' => 'assigned_user_name',
                        'executive' => 'assigned_user_name',
                        'sales_executive' => 'assigned_user_name',
                        'sales_rep' => 'assigned_user_name',
                        'dob' => 'birth_date',
                        'date_of_birth' => 'birth_date',
                        'anniversary' => 'anniversary_date',
                        'timeline' => 'purchase_timeline',
                        'posting' => 'posting',
                        'posting_place' => 'posting',
                        'posting_location' => 'posting',
                        'place_of_posting' => 'posting',
                    ];

                    return $map[$cleaned] ?? $cleaned;
                }, $header);

                while (($row = fgetcsv($handle)) !== false) {
                    if (empty(array_filter($row))) continue;
                    $rowAssoc = [];
                    foreach ($normalizedHeader as $idx => $key) {
                        $rowAssoc[$key] = isset($row[$idx]) ? trim($row[$idx]) : null;
                    }
                    $rawRows[] = $rowAssoc;
                }
                fclose($handle);
            } elseif ($request->filled('leads') || $request->filled('data')) {
                $rawRows = $request->input('leads', $request->input('data', []));
            } elseif (is_array($request->all()) && !empty($request->all()) && isset($request->all()[0])) {
                $rawRows = $request->all();
            }

            if (empty($rawRows)) {
                return response()->json([
                    'status' => false,
                    'message' => 'No valid lead records found in the payload or file. Please provide a CSV file or a "leads" array.',
                ], 422);
            }

            // Preload Master Data for fast in-memory lookup
            $brands = Brand::all();
            $sources = LeadSource::all();
            $statuses = LeadStatus::all();

            // Default fallbacks
            $defaultAssignee = $request->default_assigned_to;
            $currentAssignById = $this->resolveAssignByUserId();

            $defaultStatus = $request->input('default_status', 'New');
            $defaultPriority = ucfirst(strtolower($request->input('default_priority', 'Hot')));
            $defaultSegment = $request->input('default_vehicle_segment', '4 Wheeler');
            $defaultSource = $request->input('default_source', 'Bulk CSV Import');

            $importedLeads = [];
            $updatedLeads = [];
            $skippedCount = 0;
            $errors = [];

            \Illuminate\Support\Facades\DB::beginTransaction();

            try {
                foreach ($rawRows as $index => $row) {
                    $rowNum = $index + 2;

                    $name = $row['name'] ?? $row['customer_name'] ?? null;
                    $phone = $row['phone'] ?? $row['mobile'] ?? null;
                    $modelVariant = $row['model_variant'] ?? $row['model'] ?? $row['variant'] ?? null;

                    if (empty($name) || empty($phone)) {
                        $errors[] = [
                            'row' => $rowNum,
                            'name' => $name,
                            'phone' => $phone,
                            'error' => 'Customer Name and Phone number are required.',
                        ];
                        continue;
                    }

                    // Check for existing lead by phone or email
                    $existingLead = null;
                    if ($duplicateAction !== 'allow') {
                        $existingLead = Lead::where('phone', $phone)
                            ->orWhere(function ($q) use ($row) {
                                if (!empty($row['email'])) {
                                    $q->where('email', $row['email']);
                                }
                            })
                            ->first();
                    }

                    if ($existingLead && $duplicateAction === 'skip') {
                        $skippedCount++;
                        continue;
                    }

                    // Clean & Parse dates
                    $birthDate = null;
                    if (!empty($row['birth_date'])) {
                        $time = strtotime(str_replace('/', '-', $row['birth_date']));
                        $birthDate = $time ? date('Y-m-d', $time) : null;
                    }

                    $anniversaryDate = null;
                    if (!empty($row['anniversary_date'])) {
                        $time = strtotime(str_replace('/', '-', $row['anniversary_date']));
                        $anniversaryDate = $time ? date('Y-m-d', $time) : null;
                    }

                    // Segment
                    $rawSegment = $row['vehicle_segment'] ?? $defaultSegment;
                    $segment = (stripos($rawSegment, '2') !== false) ? '2 Wheeler' : '4 Wheeler';

                    // Priority
                    $rawPriority = $row['priority'] ?? $defaultPriority;
                    $priority = in_array(ucfirst(strtolower($rawPriority)), ['Hot', 'Warm', 'Cold'])
                        ? ucfirst(strtolower($rawPriority))
                        : 'Hot';

                    // Brand
                    $brandId = !empty($row['brand_id']) && is_numeric($row['brand_id']) ? (int) $row['brand_id'] : null;
                    $brandName = $row['brand_name'] ?? $row['brand'] ?? null;
                    if (!$brandId && $brandName) {
                        $matchedBrand = $brands->first(fn($b) => strcasecmp($b->name, $brandName) === 0 || stripos($b->name, $brandName) !== false);
                        $brandId = $matchedBrand?->id;
                        $brandName = $matchedBrand ? $matchedBrand->name : $brandName;
                    } elseif ($brandId && !$brandName) {
                        $matchedBrand = $brands->firstWhere('id', $brandId);
                        $brandName = $matchedBrand?->name;
                    }

                    // Source
                    $sourceId = !empty($row['source_id']) && is_numeric($row['source_id']) ? (int) $row['source_id'] : null;
                    $sourceName = $row['source_name'] ?? $row['source'] ?? $defaultSource;
                    if (!$sourceId && $sourceName) {
                        $matchedSource = $sources->first(fn($s) => strcasecmp($s->title, $sourceName) === 0);
                        $sourceId = $matchedSource?->id;
                        $sourceName = $matchedSource ? $matchedSource->title : $sourceName;
                    } elseif ($sourceId && !$sourceName) {
                        $matchedSource = $sources->firstWhere('id', $sourceId);
                        $sourceName = $matchedSource?->title;
                    }

                    // Status
                    $statusId = !empty($row['status_id']) && is_numeric($row['status_id']) ? (int) $row['status_id'] : null;
                    $statusName = $row['status_name'] ?? $row['status'] ?? $defaultStatus;
                    if (!$statusId && $statusName) {
                        $matchedStatus = $statuses->first(fn($st) => strcasecmp($st->name, $statusName) === 0);
                        $statusId = $matchedStatus?->id;
                        $statusName = $matchedStatus ? $matchedStatus->name : $statusName;
                    } elseif ($statusId && !$statusName) {
                        $matchedStatus = $statuses->firstWhere('id', $statusId);
                        $statusName = $matchedStatus?->name;
                    }

                    // Assignment
                    $assignedToInput = $row['assigned_to'] ?? $row['assigned_user_name'] ?? $row['executive'] ?? $defaultAssignee;
                    [$assignedToId, $assignedUserName] = $this->resolveAssignToUser($assignedToInput);

                    $leadData = [
                        'name' => $name,
                        'email' => !empty($row['email']) ? $row['email'] : null,
                        'phone' => $phone,
                        'city' => !empty($row['city']) ? $row['city'] : null,
                        'state' => !empty($row['state']) ? $row['state'] : null,
                        'posting' => !empty($row['posting']) ? $row['posting'] : null,
                        'birth_date' => $birthDate,
                        'anniversary_date' => $anniversaryDate,
                        'vehicle_segment' => $segment,
                        'brand_id' => $brandId,
                        'brand_name' => $brandName,
                        'model_id' => !empty($row['model_id']) && is_numeric($row['model_id']) ? (int) $row['model_id'] : null,
                        'variant_id' => !empty($row['variant_id']) && is_numeric($row['variant_id']) ? (int) $row['variant_id'] : null,
                        'model_variant' => $modelVariant ?: 'Inquiry Model',
                        'priority' => $priority,
                    'budget' => $request->filled('budget') ? (float) $request->budget : null,
                        'purchase_timeline' => !empty($row['purchase_timeline']) ? $row['purchase_timeline'] : null,
                        'source_id' => $sourceId,
                        'source_name' => $sourceName,
                        'status_id' => $statusId,
                        'status_name' => $statusName ?: 'New',
                        'assigned_to' => $assignedToId,
                        'assigned_user_name' => $assignedUserName,
                    ];

                    if ($existingLead && $duplicateAction === 'update') {
                        $existingLead->update($leadData);
                        $updatedLeads[] = $existingLead->id;
                    } else {
                        $lead = Lead::create($leadData);
                        $importedLeads[] = $lead->id;

                        // Log initial assignment history
                        if ($assignedToId) {
                            LeadAssignmentHistory::create([
                                'lead_id' => $lead->id,
                                'assign_to' => $assignedToId,
                                'assign_by' => $currentAssignById,
                                'remarks' => !empty($row['remarks']) ? $row['remarks'] : 'Bulk imported lead initial assignment',
                            ]);
                        }
                    }
                }

                \Illuminate\Support\Facades\DB::commit();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\DB::rollBack();
                return response()->json([
                    'status' => false,
                    'message' => 'Bulk import failed due to an error: ' . $e->getMessage(),
                ], 500);
            }

            return response()->json([
                'status' => true,
                'message' => "Bulk import completed. " . count($importedLeads) . " imported, " . count($updatedLeads) . " updated, {$skippedCount} skipped, " . count($errors) . " failed.",
                'summary' => [
                    'total_rows' => count($rawRows),
                    'imported_count' => count($importedLeads),
                    'updated_count' => count($updatedLeads),
                    'skipped_count' => $skippedCount,
                    'failed_count' => count($errors),
                ],
                'imported_ids' => $importedLeads,
                'updated_ids' => $updatedLeads,
                'errors' => $errors,
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@bulkImport error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while importing leads.',
            ], 500);
        }
    }

    /**
     * Helper to resolve valid assign_to user ID and name
     */
    protected function resolveAssignToUser($assignedTo = null, $assignedUserName = null)
    {
        $userId = null;
        $userName = $assignedUserName;

        if ($assignedTo && is_numeric($assignedTo)) {
            $user = User::find($assignedTo);
            if ($user) {
                $userId = $user->id;
                $userName = $userName ?: ($user->role ? "{$user->name} ({$user->role})" : $user->name);
            }
        }

        if (!$userId && $userName) {
            $nameQuery = trim(preg_replace('/\(.*?\)/', '', $userName));
            $user = User::where('name', 'like', "%{$nameQuery}%")->first();
            if ($user) {
                $userId = $user->id;
            }
        }

        if (!$userId && $assignedTo && is_string($assignedTo) && !is_numeric($assignedTo)) {
            $nameQuery = trim(preg_replace('/\(.*?\)/', '', $assignedTo));
            $user = User::where('name', 'like', "%{$nameQuery}%")->first();
            if ($user) {
                $userId = $user->id;
                $userName = $userName ?: ($user->role ? "{$user->name} ({$user->role})" : $user->name);
            }
        }

        if (!$userId && !$userName) {
            $authUser = request()->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            if ($authUser) {
                $userId = $authUser->id;
                $userName = $authUser->role ? "{$authUser->name} ({$authUser->role})" : $authUser->name;
            } else {
                $user = User::where('status', 'Active')->first() ?? User::first();
                if ($user) {
                    $userId = $user->id;
                    $userName = $user->role ? "{$user->name} ({$user->role})" : $user->name;
                }
            }
        }

        return [$userId, $userName];
    }

    /**
     * Helper to resolve valid assign_by user ID
     */
    protected function resolveAssignByUserId($assignBy = null)
    {
        if ($assignBy && is_numeric($assignBy)) {
            $user = User::find($assignBy);
            if ($user) {
                return $user->id;
            }
        } elseif ($assignBy && is_string($assignBy)) {
            $nameQuery = trim(preg_replace('/\(.*?\)/', '', $assignBy));
            $user = User::where('name', 'like', "%{$nameQuery}%")->first();
            if ($user) {
                return $user->id;
            }
        }

        $authUser = request()->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
        if ($authUser) {
            return $authUser->id;
        }

        return User::where('role', 'Super Admin')->first()?->id ?? User::where('status', 'Active')->first()?->id ?? User::first()?->id;
    }

    /**
     * Check whether the authenticated user has Admin / Super Admin role.
     */
    protected function isAdminUser($user): bool
    {
        if (!$user || empty($user->role)) {
            return false;
        }
        $normalized = strtolower(str_replace([' ', '-'], '_', trim((string) $user->role)));
        return in_array($normalized, ['super_admin', 'admin'], true);
    }

    /**
     * Get automated Birthday & Anniversary WhatsApp toggle settings (Admin only).
     */
    public function getWishSettings(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            if (!$this->isAdminUser($user)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin can view automated wish settings.',
                ], 403);
            }

            return response()->json([
                'status' => true,
                'message' => 'Wish settings retrieved successfully.',
                'data' => WishSetting::currentSettings(),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to fetch wish settings.',
            ], 500);
        }
    }

    /**
     * Update automated Birthday & Anniversary WhatsApp toggle settings (Admin only).
     */
    public function updateWishSettings(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            if (!$this->isAdminUser($user)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only Admin can update automated wish settings.',
                ], 403);
            }

            $request->validate([
                'birthday_enabled' => 'sometimes|boolean',
                'anniversary_enabled' => 'sometimes|boolean',
            ]);

            if (!$request->has('birthday_enabled') && !$request->has('anniversary_enabled')) {
                return response()->json([
                    'status' => false,
                    'message' => 'At least one toggle setting is required.',
                ], 422);
            }

            $current = WishSetting::currentSettings();
            $birthdayEnabled = $request->has('birthday_enabled')
                ? $request->boolean('birthday_enabled')
                : $current['birthday_enabled'];
            $anniversaryEnabled = $request->has('anniversary_enabled')
                ? $request->boolean('anniversary_enabled')
                : $current['anniversary_enabled'];

            $setting = WishSetting::query()->latest('id')->first();
            if ($setting) {
                $setting->update([
                    'birthday_enabled' => $birthdayEnabled,
                    'anniversary_enabled' => $anniversaryEnabled,
                    'updated_by' => $user?->id,
                ]);
            } else {
                $setting = WishSetting::create([
                    'birthday_enabled' => $birthdayEnabled,
                    'anniversary_enabled' => $anniversaryEnabled,
                    'updated_by' => $user?->id,
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Wish automation settings updated successfully.',
                'data' => [
                    'birthday_enabled' => (bool) $setting->birthday_enabled,
                    'anniversary_enabled' => (bool) $setting->anniversary_enabled,
                    'updated_at' => $setting->updated_at,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid toggle value.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to update wish settings.',
            ], 500);
        }
    }

    /**
     * Trigger Birthday & Anniversary Greetings dispatch on-demand via API
     */
    public function sendGreetingsNow(Request $request)
    {
        $dryRun = $request->boolean('dry_run', false);
        $force = $request->boolean('force', false);

        $params = [];
        if ($dryRun) $params['--dry-run'] = true;
        if ($force) $params['--force'] = true;

        try {
            \Illuminate\Support\Facades\Artisan::call('leads:send-wishes', $params);
            $output = \Illuminate\Support\Facades\Artisan::output();

            return response()->json([
                'status' => true,
                'message' => 'Greetings automation executed successfully.',
                'dry_run' => $dryRun,
                'force' => $force,
                'output' => $output,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to execute greetings automation: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if a mobile number already exists in active leads before creating a duplicate lead.
     */
    public function checkPhone(Request $request)
    {
        try {
            $rawPhone = (string) $request->query('phone', '');
            $digits = preg_replace('/\D+/', '', $rawPhone);
            $last10 = strlen($digits) > 10 ? substr($digits, -10) : $digits;

            if (strlen($last10) < 10) {
                return response()->json([
                    'status' => true,
                    'exists' => false,
                    'data' => null,
                ]);
            }

            $existing = Lead::with(['brand', 'model', 'variant', 'assignedUser'])
                ->where(function ($q) {
                    $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
                })
                ->where(function ($q) use ($last10, $rawPhone) {
                    $q->where('phone', $last10)
                      ->orWhere('phone', trim($rawPhone))
                      ->orWhere('phone', 'like', '%' . $last10);
                })
                ->latest('id')
                ->first();

            $inTrash = false;
            if (!$existing) {
                $existing = Lead::withTrashed()
                    ->with(['brand', 'model', 'variant', 'assignedUser'])
                    ->where(function ($q) {
                        $q->whereNotNull('deleted_at')->orWhere('record_status', 'deleted');
                    })
                    ->where(function ($q) use ($last10, $rawPhone) {
                        $q->where('phone', $last10)
                          ->orWhere('phone', trim($rawPhone))
                          ->orWhere('phone', 'like', '%' . $last10);
                    })
                    ->latest('id')
                    ->first();
                if ($existing) {
                    $inTrash = true;
                }
            }

            if (!$existing) {
                return response()->json([
                    'status' => true,
                    'exists' => false,
                    'in_trash' => false,
                    'data' => null,
                ]);
            }

            $modelName = $existing->model?->name ?: ($existing->brand_name ?: ($existing->brand?->name ?: ''));
            $variantName = $existing->variant?->name ?: ($existing->model_variant ?: '');
            $assignedToName = $existing->assignedUser?->name ?: ($existing->assigned_user_name ?: 'Unassigned');

            return response()->json([
                'status' => true,
                'exists' => true,
                'in_trash' => $inTrash,
                'data' => [
                    'id' => $existing->id,
                    'name' => $existing->name,
                    'phone' => $existing->phone,
                    'email' => $existing->email,
                    'in_trash' => $inTrash,
                    'brand_name' => $existing->brand_name ?: ($existing->brand?->name ?: ''),
                    'model_name' => $modelName,
                    'variant_name' => $variantName,
                    'model_variant' => $existing->model_variant ?: trim($modelName . ' ' . $variantName),
                    'assigned_to' => $existing->assigned_to,
                    'assigned_to_name' => $assignedToName,
                    'status_name' => $existing->status_name ?: 'New',
                    'created_at' => $existing->created_at ? $existing->created_at->toDateTimeString() : null,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@checkPhone error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'exists' => false,
                'message' => 'Failed to check duplicate phone number.',
            ], 500);
        }
    }

    /**
     * Dedicated KPI Stats API for Lead Pipeline Cards
     * Excludes converted / 'Booking Done' leads so that pipeline stats reflect active leads only
     */
    public function stats(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            $query = Lead::query();

            // 1. Exclude converted / "Booking Done" / "Deal Won" leads
            $query->where(function ($q) {
                $q->whereNull('status_name')
                  ->orWhere(function ($sq) {
                      $sq->where('status_name', 'not like', '%Deal Won%')
                         ->where('status_name', 'not like', '%Booking Done%')
                         ->where('status_name', 'not like', '%Won%')
                         ->where('status_name', 'not like', '%Converted%');
                  });
            });

            // 2. Also exclude any leads that already have a record in deals table
            try {
                $convertedLeadIds = Deal::pluck('lead_id')->filter()->unique()->toArray();
                if (!empty($convertedLeadIds)) {
                    $query->whereNotIn('id', $convertedLeadIds);
                }
            } catch (\Throwable $dealErr) {
                // Ignore if deals table is not yet migrated or empty
            }

            // 3. Role-Based Access: Sales Executive receives only their assigned leads; Sales Manager receives team leads
            $this->applyUserColumnScope($query, 'assigned_to', $user);

            // 4. Optional Date Range Filtering
            $startDate = $request->input('start_date') ?? $request->input('startDate') ?? $request->input('from_date') ?? $request->input('date_from');
            $endDate = $request->input('end_date') ?? $request->input('endDate') ?? $request->input('to_date') ?? $request->input('date_to');
            if (!empty($startDate)) {
                $query->whereDate('created_at', '>=', $startDate);
            }
            if (!empty($endDate)) {
                $query->whereDate('created_at', '<=', $endDate);
            }

            // 5. Compute Metrics for Cards
            $totalActive = (clone $query)->count();

            $hotInquiries = (clone $query)
                ->whereRaw('LOWER(priority) = ?', ['hot'])
                ->count();

            $fourWheeler = (clone $query)
                ->where(function ($q) {
                    $q->where('vehicle_segment', 'like', '%4%')
                      ->orWhere('vehicle_segment', '4 Wheeler');
                })
                ->count();

            $twoWheeler = (clone $query)
                ->where(function ($q) {
                    $q->where('vehicle_segment', 'like', '%2%')
                      ->orWhere('vehicle_segment', '2 Wheeler');
                })
                ->count();

            // Overall Total Leads count (for reference)
            $allLeadsQuery = Lead::query();
            $this->applyUserColumnScope($allLeadsQuery, 'assigned_to', $user);
            $totalLeads = $allLeadsQuery->count();
            $workingLeads = (clone $allLeadsQuery)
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

            return response()->json([
                'status' => true,
                'message' => 'Pipeline card stats retrieved successfully',
                'data' => [
                    'total_active_pipeline' => $totalActive,
                    'working_leads' => $workingLeads,
                    'hot_inquiries' => $hotInquiries,
                    'four_wheeler_inquiries' => $fourWheeler,
                    'two_wheeler_inquiries' => $twoWheeler,
                    'total_leads' => $totalLeads,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('LeadController@stats error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching lead stats.',
            ], 500);
        }
    }

    /**
     * Log lead export activity from frontend
     */
    public function logExport(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $count = (int) $request->input('count', 0);
            $type = $request->input('type', 'all');
            $detail = $type === 'selected' 
                ? "export of lead - {$count} selected leads" 
                : "export of lead - all leads ({$count} records)";

            ActivityLog::record([
                'user_id' => $user?->id,
                'module' => 'Lead',
                'action' => 'export',
                'detail' => $detail,
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            return response()->json(['status' => true]);
        } catch (\Throwable $e) {
            return response()->json(['status' => false], 500);
        }
    }
}
