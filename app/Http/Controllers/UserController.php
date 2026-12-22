<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * Reusable validation rules for assigning an active Sales Manager to a Sales Executive
     */
    private function salesManagerAssignmentRules(string $role, ?int $ignoreUserId = null): array
    {
        if (strtolower(trim($role)) !== strtolower(UserRole::SALES_EXECUTIVE->value)) {
            return ['nullable'];
        }

        return [
            'required',
            'integer',
            Rule::exists('users', 'id')->where(function ($query) use ($ignoreUserId) {
                $query->whereIn('role', ['Sales Manager', 'sales_manager', 'Manager', 'manager'])
                    ->whereNull('deleted_at')
                    ->where(function ($sq) {
                        $sq->whereNull('status')->orWhere('status', '!=', 'deleted');
                    });
                if ($ignoreUserId) {
                    $query->where('id', '!=', $ignoreUserId);
                }
            }),
        ];
    }

    /**
     * Get active Super Admins / Admins for "Received By" cash payment dropdowns
     */
    public function superAdmins()
    {
        $admins = User::whereIn('role', ['Super Admin', 'super_admin', 'Admin', 'admin'])
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'deleted');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        return response()->json([
            'status' => true,
            'data' => $admins,
        ]);
    }

    /**
     * Get list of all users
     */
    public function index(Request $request)
    {
        try {
            $authUser = $this->currentAuthUser($request);
            $query = User::with('salesManager:id,name,email,role');

            // Team scoping: Sales Manager sees only their team (assigned Sales Executives + self)
            if ($this->isSalesManagerRole($authUser)) {
                $teamIds = $this->getScopedTeamUserIds($authUser, true);
                $query->whereIn('id', !empty($teamIds) ? $teamIds : [-1]);
            }

            if ($request->filled('sales_manager_id')) {
                $query->where('sales_manager_id', (int) $request->sales_manager_id);
            }

            // Search by name, email, phone
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%' . $search . '%')
                      ->orWhere('email', 'like', '%' . $search . '%')
                      ->orWhere('phone', 'like', '%' . $search . '%');
                });
            }

            // Filter by role
            if ($request->filled('role')) {
                $roleVal = trim((string) $request->role);
                if (in_array(strtolower($roleVal), ['backoffice', 'receptionist'])) {
                    $query->whereIn('role', ['Backoffice', 'Receptionist', 'backoffice', 'receptionist']);
                } else {
                    $query->where('role', $roleVal);
                }
            }

            // Trash / Deleted Records Filter
            $isTrashView = $request->get('status') === 'deleted' || $request->boolean('trash') || $request->get('filter') === 'deleted';
            if ($isTrashView) {
                $query->withTrashed()->where(function ($q) {
                    $q->where('status', 'deleted')->orWhereNotNull('deleted_at');
                });
            } else {
                $query->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'deleted');
                });
                // Filter by status (Active / Inactive)
                if ($request->filled('status')) {
                    $query->where('status', $request->status);
                }
            }

            // Handle Pagination or Full List
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1 || $request->get('paginate') === 'false';

            if (!$isAll) {
                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->latest()->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Users retrieved successfully',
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

            $users = $query->latest()->get();

            return response()->json([
                'status' => true,
                'message' => 'Users retrieved successfully',
                'data' => $users,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => count($users),
                    'total' => count($users),
                    'from' => count($users) > 0 ? 1 : null,
                    'to' => count($users),
                ],
                'total' => $users->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching users.',
            ], 500);
        }
    }

    /**
     * Create a new user
     */
    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')],
                'password' => 'required|string|min:6',
                'phone' => ['required', 'string', 'regex:/^[0-9]{10}$/'],
                'role' => ['required', Rule::in(UserRole::values())],
                'sales_manager_id' => $this->salesManagerAssignmentRules((string) $request->input('role', '')),
                'profile_photo' => 'nullable|file|image|max:2048',
                'status' => 'nullable|string|in:Active,Inactive,active,inactive',
            ], [
                'phone.regex' => 'Contact number must be exactly 10 digits.',
                'sales_manager_id.required' => 'Please select a Sales Manager for this Sales Executive.',
                'sales_manager_id.exists' => 'Selected user must be an active Sales Manager.',
            ]);

            // Release email held by any previously soft-deleted user so a fresh user gets a new ID and starts clean
            $trashedDuplicates = User::onlyTrashed()->where('email', $request->email)->get();
            foreach ($trashedDuplicates as $trashedUser) {
                $archivedEmail = substr('deleted_' . $trashedUser->id . '_' . $trashedUser->email, 0, 255);
                $trashedUser->updateQuietly(['email' => $archivedEmail]);
            }

            // Process Profile Photo upload if provided
            $photoPath = null;
            if ($request->hasFile('profile_photo')) {
                $file = $request->file('profile_photo');
                $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
                $file->move(public_path('uploads/users'), $filename);
                $photoPath = '/uploads/users/' . $filename;
            }

            $isExecutive = $request->role === UserRole::SALES_EXECUTIVE->value;
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'profile_photo' => $photoPath,
                'role' => $request->role,
                'sales_manager_id' => $isExecutive ? (int) $request->sales_manager_id : null,
                'status' => $request->filled('status') ? ucfirst(strtolower($request->status)) : 'Active',
            ]);

            $user->load('salesManager:id,name,email,role');

            return response()->json([
                'status' => true,
                'message' => 'User created successfully!',
                'data' => $user,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('UserController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while creating user.',
            ], 500);
        }
    }

    /**
     * Get a single user
     */
    public function show($id)
    {
        try {
            $user = User::with('salesManager:id,name,email,role')->find($id);

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'User details',
                'data' => $user,
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching user details.',
            ], 500);
        }
    }

    /**
     * Update an existing user
     */
    public function update(Request $request, $id)
    {
        try {
            $user = User::with('salesManager:id,name,email,role')->find($id);

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found',
                ], 404);
            }

            $effectiveRole = $request->filled('role') ? (string) $request->role : (string) $user->role;

            $request->validate([
                'name' => 'sometimes|string|max:255',
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'phone' => ['required', 'string', 'regex:/^[0-9]{10}$/'],
                'role' => ['sometimes', Rule::in(UserRole::values())],
                'sales_manager_id' => $this->salesManagerAssignmentRules($effectiveRole, (int) $user->id),
                'profile_photo' => 'nullable|file|image|max:2048',
                'status' => 'nullable|string|in:Active,Inactive,active,inactive',
            ], [
                'phone.regex' => 'Contact number must be exactly 10 digits.',
                'sales_manager_id.required' => 'Please select a Sales Manager for this Sales Executive.',
                'sales_manager_id.exists' => 'Selected user must be an active Sales Manager.',
            ]);

            // Process Profile Photo
            $photoPath = $user->profile_photo;
            if ($request->hasFile('profile_photo')) {
                if ($user->profile_photo && file_exists(public_path($user->profile_photo))) {
                    @unlink(public_path($user->profile_photo));
                }
                $file = $request->file('profile_photo');
                $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
                $file->move(public_path('uploads/users'), $filename);
                $photoPath = '/uploads/users/' . $filename;
            }

            $updateData = [
                'email' => $request->email,
                'phone' => $request->phone,
            ];

            if ($request->filled('name')) {
                $updateData['name'] = $request->name;
            }
            if ($request->filled('role')) {
                $updateData['role'] = $request->role;
            }
            $updateData['sales_manager_id'] = ($effectiveRole === UserRole::SALES_EXECUTIVE->value && $request->filled('sales_manager_id'))
                ? (int) $request->sales_manager_id
                : null;
            if ($request->filled('status')) {
                $statusFormatted = ucfirst(strtolower($request->status));
                $updateData['status'] = $statusFormatted;
                if ($statusFormatted === 'Inactive' || $statusFormatted === 'Disabled' || $statusFormatted === 'Blocked') {
                    if (method_exists($user, 'tokens')) {
                        $user->tokens()->delete();
                    }
                    \Illuminate\Support\Facades\DB::table('personal_access_tokens')
                        ->where('tokenable_type', get_class($user))
                        ->where('tokenable_id', $user->id)
                        ->delete();
                }
            }
            if ($photoPath) {
                $updateData['profile_photo'] = $photoPath;
            }

            // Update password if provided
            if ($request->filled('password')) {
                $updateData['password'] = Hash::make($request->password);
            }

            $user->update($updateData);
            $user->refresh()->load('salesManager:id,name,email,role');

            return response()->json([
                'status' => true,
                'message' => 'User updated successfully!',
                'data' => $user,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('UserController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating user.',
            ], 500);
        }
    }

    /**
     * Delete a user
     */
    public function destroy($id)
    {
        try {
            $user = User::with('salesManager:id,name,email,role')->find($id);

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found',
                ], 404);
            }

            if ($user->role === 'Super Admin') {
                return response()->json([
                    'status' => false,
                    'message' => 'Super Admin accounts cannot be deleted.',
                ], 403);
            }

            if ($user->profile_photo && file_exists(public_path($user->profile_photo))) {
                @unlink(public_path($user->profile_photo));
            }

            // Immediately revoke and delete all personal access tokens for this user
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }
            \Illuminate\Support\Facades\DB::table('personal_access_tokens')
                ->where('tokenable_type', get_class($user))
                ->where('tokenable_id', $user->id)
                ->delete();

            // Detach any team executives if a Sales Manager is removed so they don't reference a deleted manager
            User::where('sales_manager_id', $user->id)->update(['sales_manager_id' => null]);

            $user->update(['status' => 'deleted']);
            $user->delete();

            return response()->json([
                'status' => true,
                'message' => 'User deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting user.',
            ], 500);
        }
    }

    /**
     * Restore a soft-deleted user
     */
    public function restore($id)
    {
        try {
            $user = User::withTrashed()->where('id', $id)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Deleted user not found',
                ], 404);
            }

            $restoreEmail = $user->email;
            $prefix = 'deleted_' . $user->id . '_';
            if (str_starts_with($restoreEmail, $prefix)) {
                $originalEmail = substr($restoreEmail, strlen($prefix));
                if (User::where('email', $originalEmail)->exists()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Cannot restore user because this email is already in use by another account.',
                    ], 422);
                }
                $restoreEmail = $originalEmail;
            } elseif (User::where('email', $restoreEmail)->where('id', '!=', $user->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cannot restore user because this email is already in use by another account.',
                ], 422);
            }

            $user->update(['status' => 'Active', 'email' => $restoreEmail]);
            $user->restore();

            return response()->json([
                'status' => true,
                'message' => 'User restored successfully!',
                'data' => $user,
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@restore error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while restoring user.',
            ], 500);
        }
    }

    /**
     * Update Profile (Email & Phone Only)
     */
    public function updateProfile(Request $request, $id = null)
    {
        try {
            $user = null;
            if (!empty($id)) {
                $user = User::with('salesManager:id,name,email,role')->find($id);
            }
            if (!$user) {
                $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            }
            if (!$user && ($request->filled('user_id') || $request->filled('id'))) {
                $user = User::find($request->input('user_id') ?? $request->input('id'));
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found or unauthenticated',
                ], 404);
            }

            $validated = $request->validate([
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'phone' => ['required', 'string', 'max:20'],
            ]);

            $user->email = $validated['email'];
            $user->phone = $validated['phone'];
            $user->save();

            return response()->json([
                'status' => true,
                'message' => 'Profile updated successfully!',
                'data' => $user->fresh(),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('UserController@updateProfile error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating profile.',
            ], 500);
        }
    }

    /**
     * Change Password
     */
    public function changePassword(Request $request, $id = null)
    {
        try {
            $user = null;
            if (!empty($id)) {
                $user = User::with('salesManager:id,name,email,role')->find($id);
            }
            if (!$user) {
                $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            }
            if (!$user && ($request->filled('user_id') || $request->filled('id'))) {
                $user = User::find($request->input('user_id') ?? $request->input('id'));
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found or unauthenticated',
                ], 404);
            }

            $request->validate([
                'current_password' => ['required', 'string'],
                'new_password' => ['required', 'string', 'min:6', 'confirmed'],
            ]);

            // Verify current password using Hash::check
            if (!Hash::check($request->current_password, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Current password is incorrect',
                    'errors' => [
                        'current_password' => ['Current password is incorrect'],
                    ],
                ], 422);
            }

            // Hash new password and save in database
            $user->password = Hash::make($request->new_password);
            $user->save();

            return response()->json([
                'status' => true,
                'message' => 'Password changed successfully!',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('UserController@changePassword error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while changing password.',
            ], 500);
        }
    }

    /**
     * Get User & Team KPI statistics from database
     */
    public function stats(Request $request)
    {
        try {
            $authUser = $this->currentAuthUser($request);
            $baseQuery = User::query();
            if ($this->isSalesManagerRole($authUser)) {
                $teamIds = $this->getScopedTeamUserIds($authUser, true);
                $baseQuery->whereIn('id', !empty($teamIds) ? $teamIds : [-1]);
            }

            $totalUsers = (clone $baseQuery)->count();
            $superAdmins = (clone $baseQuery)->where(function ($q) {
                $q->where('role', 'Super Admin')
                  ->orWhere('role', 'admin');
            })->count();
            $salesTeam = (clone $baseQuery)->where(function ($q) {
                $q->whereIn('role', ['Sales Executive', 'Sales Manager'])
                  ->orWhere('role', 'like', '%sales%');
            })->count();
            $registeredCustomers = (clone $baseQuery)->where('role', 'Customer')->count();
            $activeUsers = (clone $baseQuery)->where('status', 'Active')->count();

            return response()->json([
                'status' => true,
                'message' => 'User stats retrieved successfully',
                'data' => [
                    'total_users' => $totalUsers,
                    'super_admins' => $superAdmins,
                    'sales_team' => $salesTeam,
                    'registered_customers' => $registeredCustomers,
                    'active_users' => $activeUsers,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@stats error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch user stats: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Permanently Delete (Hard Delete) a user account
     */
    public function forceDelete($id)
    {
        try {
            $user = User::withTrashed()->find($id);

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User account not found.',
                ], 404);
            }

            if ($user->role === 'Super Admin') {
                return response()->json([
                    'status' => false,
                    'message' => 'Super Admin accounts cannot be permanently deleted.',
                ], 403);
            }

            if ($user->profile_photo && file_exists(public_path($user->profile_photo))) {
                @unlink(public_path($user->profile_photo));
            }

            // Revoke tokens
            \Illuminate\Support\Facades\DB::table('personal_access_tokens')
                ->where('tokenable_type', get_class($user))
                ->where('tokenable_id', $user->id)
                ->delete();

            $user->forceDelete();

            return response()->json([
                'status' => true,
                'message' => 'User permanently deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('UserController@forceDelete error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while permanently deleting user.',
            ], 500);
        }
    }
}
