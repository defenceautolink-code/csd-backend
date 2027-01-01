<?php

namespace App\Http\Controllers;

use App\Models\AppMaintenanceSetting;
use App\Models\AppVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AppVersionController extends Controller
{
    private function formatPublicPayload(?AppVersion $version): array
    {
        return [
            'latest_version' => $version?->latest_version ?? AppVersion::DEFAULT_VERSION,
            'force_update' => $version ? (bool) $version->force_update : AppVersion::DEFAULT_FORCE_UPDATE,
            'store_url' => $version?->store_url ?? AppVersion::DEFAULT_STORE_URL,
            'message' => ($version && !empty($version->message))
                ? $version->message
                : AppVersion::DEFAULT_MESSAGE,
        ];
    }

    private function formatAdminItem(AppVersion $version): array
    {
        return [
            'id' => $version->id,
            'latest_version' => $version->latest_version,
            'force_update' => (bool) $version->force_update,
            'store_url' => $version->store_url,
            'message' => $version->message,
            'created_by' => $version->created_by,
            'created_by_name' => $version->creator?->name,
            'created_at' => $version->created_at?->toIso8601String(),
            'updated_at' => $version->updated_at?->toIso8601String(),
        ];
    }

    private function ensureSuperAdmin(Request $request)
    {
        $user = $this->currentAuthUser($request);
        if (!$this->isSuperAdminRole($user)) {
            return [null, response()->json([
                'status' => false,
                'message' => 'Only Super Admin can manage mobile app versions.',
            ], 403)];
        }
        return [$user, null];
    }

    /**
     * Public GET /api/app-version
     * Returns the latest created mobile app version configuration for startup check.
     */
    public function publicLatest()
    {
        try {
            $latest = AppVersion::latest('id')->first();

            return response()->json([
                'status' => true,
                'data' => $this->formatPublicPayload($latest),
            ]);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@publicLatest error: ' . $e->getMessage());
            return response()->json([
                'status' => true,
                'data' => $this->formatPublicPayload(null),
            ]);
        }
    }

    /**
     * Admin GET /api/admin/app-version
     * Returns paginated version list (with search) plus `current` (the active latest version).
     */
    public function index(Request $request)
    {
        try {
            [, $forbidden] = $this->ensureSuperAdmin($request);
            if ($forbidden) return $forbidden;

            $query = AppVersion::with('creator:id,name')->latest('id');

            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('latest_version', 'like', "%{$search}%")
                      ->orWhere('message', 'like', "%{$search}%")
                      ->orWhere('store_url', 'like', "%{$search}%");
                });
            }

            if ($request->filled('force_update') && $request->input('force_update') !== 'all') {
                $forceFlag = filter_var($request->input('force_update'), FILTER_VALIDATE_BOOLEAN);
                $query->where('force_update', $forceFlag);
            }

            $perPage = max(1, min(100, (int) $request->input('per_page', 10)));
            $paginated = $query->paginate($perPage);
            $latest = AppVersion::with('creator:id,name')->latest('id')->first();

            return response()->json([
                'status' => true,
                'message' => 'App versions fetched successfully',
                'maintenance' => AppMaintenanceSetting::currentStatus(),
                'current' => $latest ? $this->formatAdminItem($latest) : array_merge($this->formatPublicPayload(null), ['id' => null]),
                'data' => collect($paginated->items())->map(fn ($v) => $this->formatAdminItem($v))->values(),
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@index error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to fetch app versions.',
            ], 500);
        }
    }

    /**
     * Admin POST /api/admin/app-version
     * Creates a new version record (latest created automatically becomes active in GET /api/app-version).
     */
    public function store(Request $request)
    {
        try {
            [$user, $forbidden] = $this->ensureSuperAdmin($request);
            if ($forbidden) return $forbidden;

            $validated = $request->validate([
                'latest_version' => 'required|string|max:50',
                'force_update' => 'nullable|boolean',
                'store_url' => 'nullable|url|max:500',
                'message' => 'nullable|string|max:500',
            ]);

            $cleanVersion = ltrim(trim($validated['latest_version']), 'vV');
            if ($cleanVersion === '') {
                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid version number.',
                ], 422);
            }

            $duplicateExists = AppVersion::whereRaw('LOWER(latest_version) = ?', [strtolower($cleanVersion)])->exists();
            if ($duplicateExists) {
                return response()->json([
                    'status' => false,
                    'message' => "Version v{$cleanVersion} already exists. Please enter a different version.",
                ], 422);
            }

            $version = AppVersion::create([
                'latest_version' => $cleanVersion,
                'force_update' => array_key_exists('force_update', $validated)
                    ? (bool) $validated['force_update']
                    : true,
                'store_url' => !empty(trim((string) ($validated['store_url'] ?? '')))
                    ? trim((string) $validated['store_url'])
                    : AppVersion::DEFAULT_STORE_URL,
                'message' => !empty(trim((string) ($validated['message'] ?? '')))
                    ? trim((string) $validated['message'])
                    : null,
                'created_by' => $user?->id,
            ]);

            $version->load('creator:id,name');

            return response()->json([
                'status' => true,
                'message' => 'App version created and set as active!',
                'data' => $this->formatAdminItem($version),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@store error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to create app version.',
            ], 500);
        }
    }

    /**
     * Admin PUT /api/admin/app-version (latest) or PUT /api/admin/app-version/{id}
     */
    public function update(Request $request, $id = null)
    {
        try {
            [$user, $forbidden] = $this->ensureSuperAdmin($request);
            if ($forbidden) return $forbidden;

            $validated = $request->validate([
                'latest_version' => 'required|string|max:50',
                'force_update' => 'nullable|boolean',
                'store_url' => 'nullable|url|max:500',
                'message' => 'nullable|string|max:500',
            ]);

            $cleanVersion = ltrim(trim($validated['latest_version']), 'vV');
            if ($cleanVersion === '') {
                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid version number.',
                ], 422);
            }

            $version = $id ? AppVersion::find($id) : AppVersion::latest('id')->first();

            if (!$version) {
                if ($id) {
                    return response()->json([
                        'status' => false,
                        'message' => 'App version not found.',
                    ], 404);
                }
                $version = AppVersion::create([
                    'latest_version' => $cleanVersion,
                    'force_update' => array_key_exists('force_update', $validated)
                        ? (bool) $validated['force_update']
                        : true,
                    'store_url' => !empty(trim((string) ($validated['store_url'] ?? '')))
                        ? trim((string) $validated['store_url'])
                        : AppVersion::DEFAULT_STORE_URL,
                    'message' => !empty(trim((string) ($validated['message'] ?? '')))
                        ? trim((string) $validated['message'])
                        : null,
                    'created_by' => $user?->id,
                ]);
            } else {
                $duplicateExists = AppVersion::where('id', '!=', $version->id)
                    ->whereRaw('LOWER(latest_version) = ?', [strtolower($cleanVersion)])
                    ->exists();
                if ($duplicateExists) {
                    return response()->json([
                        'status' => false,
                        'message' => "Version v{$cleanVersion} already exists. Please enter a different version.",
                    ], 422);
                }

                $version->update([
                    'latest_version' => $cleanVersion,
                    'force_update' => array_key_exists('force_update', $validated)
                        ? (bool) $validated['force_update']
                        : (bool) $version->force_update,
                    'store_url' => !empty(trim((string) ($validated['store_url'] ?? '')))
                        ? trim((string) $validated['store_url'])
                        : ($version->store_url ?: AppVersion::DEFAULT_STORE_URL),
                    'message' => !empty(trim((string) ($validated['message'] ?? '')))
                        ? trim((string) $validated['message'])
                        : null,
                ]);
            }

            $version->load('creator:id,name');

            return response()->json([
                'status' => true,
                'message' => 'App version updated successfully!',
                'data' => $this->formatAdminItem($version),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@update error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to update app version.',
            ], 500);
        }
    }

    /**
     * Admin DELETE /api/admin/app-version/{id}
     */
    public function destroy(Request $request, $id)
    {
        try {
            [, $forbidden] = $this->ensureSuperAdmin($request);
            if ($forbidden) return $forbidden;

            $version = AppVersion::find($id);
            if (!$version) {
                return response()->json([
                    'status' => false,
                    'message' => 'App version not found.',
                ], 404);
            }

            $version->delete();

            return response()->json([
                'status' => true,
                'message' => 'App version deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@destroy error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to delete app version.',
            ], 500);
        }
    }

    /**
     * GET /api/app-maintenance & GET /api/admin/app-version/maintenance
     * Returns boolean maintenance status (true when ON, false when OFF).
     */
    public function getMaintenance()
    {
        try {
            $enabled = AppMaintenanceSetting::currentStatus();

            return response()->json([
                'status' => true,
                'maintenance' => $enabled,
                'data' => [
                    'maintenance' => $enabled,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@getMaintenance error: ' . $e->getMessage());
            return response()->json([
                'status' => true,
                'maintenance' => false,
                'data' => [
                    'maintenance' => false,
                ],
            ]);
        }
    }

    /**
     * POST /api/admin/app-version/maintenance
     * Updates maintenance switch status (true = ON, false = OFF).
     */
    public function updateMaintenance(Request $request)
    {
        try {
            [$user, $forbidden] = $this->ensureSuperAdmin($request);
            if ($forbidden) return $forbidden;

            $validated = $request->validate([
                'maintenance' => 'required_without:is_maintenance|boolean',
                'is_maintenance' => 'required_without:maintenance|boolean',
            ]);

            $enabled = array_key_exists('maintenance', $validated)
                ? (bool) $validated['maintenance']
                : (bool) $validated['is_maintenance'];

            $setting = AppMaintenanceSetting::query()->latest('id')->first();
            if ($setting) {
                $setting->update([
                    'is_maintenance' => $enabled,
                    'updated_by' => $user?->id,
                ]);
            } else {
                $setting = AppMaintenanceSetting::create([
                    'is_maintenance' => $enabled,
                    'updated_by' => $user?->id,
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => $enabled ? 'Maintenance mode turned ON.' : 'Maintenance mode turned OFF.',
                'maintenance' => (bool) $setting->is_maintenance,
                'data' => [
                    'maintenance' => (bool) $setting->is_maintenance,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AppVersionController@updateMaintenance error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to update maintenance status.',
            ], 500);
        }
    }
}
