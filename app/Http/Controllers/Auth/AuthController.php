<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\ActivityLog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Mail\ResetPasswordMail;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        try {
            $request->validate([
                'email' => ['required', 'email'],
                'password' => ['required'],
            ]);

            $user = User::where('email', $request->email)->first()
                ?? User::onlyTrashed()->where('email', $request->email)->latest('id')->first();

            if (!$user || !Hash::check($request->password, $user->password)) {
                throw ValidationException::withMessages([
                    'email' => ['The provided credentials are incorrect.'],
                ]);
            }

            // User must be Active to login
            if (strtolower($user->status ?? '') === 'deleted' || $user->trashed()) {
                throw ValidationException::withMessages([
                    'email' => ['Your account has been deleted. Please contact your system administrator.'],
                ]);
            }

            if (strtolower($user->status ?? '') !== 'active') {
                throw ValidationException::withMessages([
                    'email' => ['Your account is inactive. Please contact your administrator.'],
                ]);
            }

            $token = $user->createToken('api-token')->plainTextToken;

            // Record login log
            ActivityLog::record([
                'user_id' => $user->id,
                'module' => 'Authentication',
                'action' => 'login',
                'detail' => 'login of user - ' . ($user->name ?? $user->email),
                'ip_address' => ActivityLog::getClientIpv4($request),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Login successful',
                'data' => [
                    'user' => $user,
                    'token' => $token,
                    'token_type' => 'Bearer',
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AuthController@login error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred during authentication.',
            ], 500);
        }
    }

    /**
     * Authenticated user logout
     */
    public function logout(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            if ($user) {
                ActivityLog::record([
                    'user_id' => $user->id,
                    'module' => 'Authentication',
                    'action' => 'logout',
                    'detail' => 'logout of user - ' . ($user->name ?? $user->email),
                    'ip_address' => ActivityLog::getClientIpv4($request),
                ]);

                if (method_exists($user, 'currentAccessToken') && $user->currentAccessToken()) {
                    $user->currentAccessToken()->delete();
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Logged out successfully',
            ]);
        } catch (\Throwable $e) {
            Log::error('AuthController@logout error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Error during logout',
            ], 500);
        }
    }

    /**
     * Get authenticated user profile details
     */
    public function profile(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            if (!$user && ($request->filled('user_id') || $request->filled('id'))) {
                $user = User::find($request->input('user_id') ?? $request->input('id'));
            }

            if (!$user || strtolower($user->status ?? '') === 'deleted' || $user->trashed() || strtolower($user->status ?? '') !== 'active') {
                if ($user && method_exists($user, 'tokens')) {
                    $user->tokens()->delete();
                }
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated or user account is deactivated/deleted.',
                ], 401);
            }

            return response()->json([
                'status' => true,
                'message' => 'User profile retrieved successfully',
                'data' => $user,
            ]);
        } catch (\Throwable $e) {
            Log::error('AuthController@profile error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching user profile.',
            ], 500);
        }
    }

    /**
     * Update Profile (Email & Phone Only)
     */
    public function updateProfile(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            if (!$user && ($request->filled('user_id') || $request->filled('id'))) {
                $user = User::find($request->input('user_id') ?? $request->input('id'));
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated or user not found',
                ], 401);
            }

            $validated = $request->validate([
                'email' => ['required', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($user->id)],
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
            Log::error('AuthController@updateProfile error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating profile.',
            ], 500);
        }
    }

    /**
     * Change Password
     */
    public function changePassword(Request $request)
    {
        try {
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();

            if (!$user && ($request->filled('user_id') || $request->filled('id'))) {
                $user = User::find($request->input('user_id') ?? $request->input('id'));
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated or user not found',
                ], 401);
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
            Log::error('AuthController@changePassword error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while changing password.',
            ], 500);
        }
    }

    /**
     * Send 6-Digit Password Reset OTP to Email (5-minute validity)
     */
    public function forgotPassword(Request $request)
    {
        try {
            $request->validate([
                'email' => ['required', 'email'],
            ]);

            $email = trim((string) $request->email);
            $user = User::where('email', $email)->first();

            if (!$user || strtolower($user->status ?? '') === 'deleted' || $user->trashed()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No active account found with this email address.',
                    'errors' => [
                        'email' => ['No active account found with this email address.'],
                    ],
                ], 404);
            }

            if (strtolower($user->status ?? '') !== 'active') {
                return response()->json([
                    'status' => false,
                    'message' => 'Your account is inactive. Please contact your administrator.',
                ], 403);
            }

            // Generate 6-digit OTP and store hashed value
            $otp = (string) random_int(100000, 999999);
            $hashedOtp = Hash::make($otp);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => $hashedOtp,
                    'created_at' => Carbon::now(),
                ]
            );

            Mail::to($user->email)->send(new ResetPasswordMail($user, $otp, 5));

            return response()->json([
                'status' => true,
                'message' => 'A 6-digit verification OTP has been sent to your email.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AuthController@forgotPassword error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => 'Failed to send verification OTP. ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verify 6-Digit Email OTP and Issue Short-Lived Password Reset Token
     */
    public function verifyOtp(Request $request)
    {
        try {
            $request->validate([
                'email' => ['required', 'email'],
                'otp' => ['required', 'digits:6'],
            ]);

            $email = trim((string) $request->email);
            $record = DB::table('password_reset_tokens')->where('email', $email)->first();

            if (!$record) {
                return response()->json([
                    'status' => false,
                    'message' => 'No active OTP request found. Please request a new OTP.',
                ], 422);
            }

            $createdAt = Carbon::parse($record->created_at);
            if ($createdAt->copy()->addMinutes(5)->isPast()) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return response()->json([
                    'status' => false,
                    'message' => 'The OTP has expired (valid for 5 minutes). Please request a new OTP.',
                ], 422);
            }

            if (!Hash::check((string) $request->otp, $record->token)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP. Please check the 6-digit code sent to your email.',
                    'errors' => [
                        'otp' => ['Invalid OTP code.'],
                    ],
                ], 422);
            }

            // Issue a one-time reset token for step 3 (New Password + Confirm Password)
            $resetToken = Str::random(64);
            DB::table('password_reset_tokens')->where('email', $email)->update([
                'token' => Hash::make($resetToken),
                'created_at' => Carbon::now(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'OTP verified successfully! Please enter your new password.',
                'data' => [
                    'reset_token' => $resetToken,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AuthController@verifyOtp error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to verify OTP.',
            ], 500);
        }
    }

    /**
     * Reset Password with Verified Reset Token (Strict 5-minute validity)
     */
    public function resetPassword(Request $request)
    {
        try {
            $request->validate([
                'email' => ['required', 'email'],
                'token' => ['required', 'string'],
                'password' => ['required', 'string', 'min:6', 'confirmed'],
            ]);

            $email = trim((string) $request->email);
            $record = DB::table('password_reset_tokens')->where('email', $email)->first();

            if (!$record || !Hash::check($request->token, $record->token)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid or expired reset session. Please verify OTP again.',
                    'errors' => [
                        'token' => ['Reset session is invalid or has already been used.'],
                    ],
                ], 422);
            }

            // Check 5-minute validity window
            $createdAt = Carbon::parse($record->created_at);
            if ($createdAt->copy()->addMinutes(5)->isPast()) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return response()->json([
                    'status' => false,
                    'message' => 'Your reset session has expired. Please request a new OTP.',
                    'errors' => [
                        'token' => ['Reset session expired. Please request a new OTP.'],
                    ],
                ], 422);
            }

            $user = User::where('email', $email)->first();
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.',
                ], 404);
            }

            $user->password = Hash::make($request->password);
            $user->save();

            // Invalidate reset token & clear older sessions
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Password updated successfully! You can now sign in with your new password.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AuthController@resetPassword error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while resetting password.',
            ], 500);
        }
    }
}
