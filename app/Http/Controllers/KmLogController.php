<?php

namespace App\Http\Controllers;

use App\Models\KmLog;
use Illuminate\Http\Request;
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

            $query = KmLog::with(['user:id,name,role']);

            if ($this->isSalesExecutiveRole($role)) {
                $query->where('user_id', $user->id);
            } elseif ($request->filled('user_id') && strtolower((string) $request->user_id) !== 'all') {
                $query->where('user_id', (int) $request->user_id);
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
                        ->orWhere('km', 'like', "%{$search}%");
                });
            }

            $ordered = $query->orderByDesc('date')->orderByDesc('id');

            $perPage = (int) $request->get('per_page', 0);
            if ($perPage > 0 || $request->filled('page')) {
                $perPage = $perPage > 0 ? $perPage : 25;
                $paginated = $ordered->paginate($perPage);
                $items = collect($paginated->items())->map(fn ($item) => $this->formatLog($item))->values();

                return response()->json([
                    'status' => true,
                    'message' => 'KM travel logs retrieved successfully',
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
                'data' => $logs,
                'total' => $logs->count(),
                'total_km' => round((float) $logs->sum('km'), 1),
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
     * Store a new KM entry (Restricted strictly to Sales Executives).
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

            $log = KmLog::create([
                'user_id' => $user->id,
                'user_name' => $user->name,
                'date' => $validated['date'],
                'km' => round((float) $validated['km'], 1),
                'remark' => trim($validated['remark']),
            ]);

            $log->load(['user:id,name,role']);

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

            $log = KmLog::with(['user:id,name,role'])->find($id);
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
     * Update an existing KM log entry (Super Admin or owning Sales Executive).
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

            $validated = $request->validate([
                'date' => 'sometimes|required|date',
                'km' => 'sometimes|required|numeric|min:0.1|max:999999.9',
                'remark' => 'sometimes|required|string|max:1000',
            ]);

            if (array_key_exists('km', $validated)) {
                $validated['km'] = round((float) $validated['km'], 1);
            }
            if (array_key_exists('remark', $validated)) {
                $validated['remark'] = trim($validated['remark']);
            }

            $log->update($validated);
            $log->load(['user:id,name,role']);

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
     * Delete a KM log entry (Super Admin or owning Sales Executive).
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
            'remark' => $log->remark,
            'created_at' => $log->created_at?->toIso8601String(),
            'updated_at' => $log->updated_at?->toIso8601String(),
        ];
    }
}
