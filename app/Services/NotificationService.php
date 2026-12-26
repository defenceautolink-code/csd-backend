<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\User;
use App\Models\UserDeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /**
     * Save an in-app notification and send an FCM push to a single user's devices.
     */
    public function sendToUser(
        int $userId,
        string $title,
        string $body,
        string $type,
        string $module,
        ?int $referenceId = null,
        array $data = []
    ): ?AppNotification {
        try {
            $notification = AppNotification::create([
                'user_id' => $userId,
                'title' => $title,
                'body' => $body,
                'type' => $type,
                'module' => $module,
                'reference_id' => $referenceId,
                'data' => $data,
                'is_read' => false,
            ]);

            $tokens = UserDeviceToken::where('user_id', $userId)
                ->pluck('fcm_token')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (!empty($tokens)) {
                $payloadData = $this->normalizeDataPayload(array_merge($data, [
                    'notification_id' => $notification->id,
                    'type' => $type,
                    'module' => $module,
                    'reference_id' => $referenceId ?? '',
                ]));

                $this->dispatchFcmToTokens($tokens, $title, $body, $payloadData);
            }

            return $notification;
        } catch (\Throwable $e) {
            Log::warning('NotificationService::sendToUser failed', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Send notification to multiple user IDs.
     */
    public function sendToUsers(
        array $userIds,
        string $title,
        string $body,
        string $type,
        string $module,
        ?int $referenceId = null,
        array $data = [],
        ?int $excludeUserId = null
    ): void {
        $ids = collect($userIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->when($excludeUserId !== null, fn ($c) => $c->reject(fn ($id) => $id === $excludeUserId))
            ->values();

        foreach ($ids as $userId) {
            $this->sendToUser($userId, $title, $body, $type, $module, $referenceId, $data);
        }
    }

    /**
     * Send notification to all users matching any of the given roles.
     */
    public function sendToRoles(
        array $roles,
        string $title,
        string $body,
        string $type,
        string $module,
        ?int $referenceId = null,
        array $data = [],
        ?int $excludeUserId = null
    ): void {
        try {
            $userIds = User::whereIn('role', $roles)
                ->pluck('id')
                ->all();

            $this->sendToUsers($userIds, $title, $body, $type, $module, $referenceId, $data, $excludeUserId);
        } catch (\Throwable $e) {
            Log::warning('NotificationService::sendToRoles failed', [
                'roles' => $roles,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Dispatch FCM HTTP v1 messages to the provided device tokens.
     */
    private function dispatchFcmToTokens(array $tokens, string $title, string $body, array $data): void
    {
        $credentials = $this->loadCredentials();
        if (!$credentials || empty($credentials['project_id'])) {
            return;
        }

        $accessToken = $this->getAccessToken($credentials);
        if (!$accessToken) {
            return;
        }

        $url = sprintf(
            'https://fcm.googleapis.com/v1/projects/%s/messages:send',
            $credentials['project_id']
        );

        foreach ($tokens as $token) {
            try {
                $response = Http::withToken($accessToken)
                    ->when(app()->isLocal(), fn ($http) => $http->withoutVerifying())
                    ->timeout(8)
                    ->post($url, [
                        'message' => [
                            'token' => $token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $data,
                            'android' => [
                                'priority' => 'high',
                                'notification' => [
                                    'sound' => 'default',
                                    'channel_id' => 'csd_high_importance',
                                ],
                            ],
                            'apns' => [
                                'payload' => [
                                    'aps' => [
                                        'sound' => 'default',
                                    ],
                                ],
                            ],
                        ],
                    ]);

                if ($response->successful()) {
                    UserDeviceToken::where('fcm_token', $token)->update([
                        'last_used_at' => now(),
                    ]);
                    continue;
                }

                $status = $response->status();
                $errorBody = $response->json();
                $errorCode = $errorBody['error']['details'][0]['errorCode']
                    ?? $errorBody['error']['status']
                    ?? null;

                // Clean up unregistered or permanently invalid tokens
                if ($status === 404 || in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND'], true)) {
                    UserDeviceToken::where('fcm_token', $token)->delete();
                } else {
                    Log::warning('FCM send failed', [
                        'status' => $status,
                        'error' => $errorBody['error']['message'] ?? $response->body(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('FCM HTTP request exception', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * FCM data payload values must all be strings.
     */
    private function normalizeDataPayload(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $normalized[(string) $key] = json_encode($value);
            } elseif (is_bool($value)) {
                $normalized[(string) $key] = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $normalized[(string) $key] = '';
            } else {
                $normalized[(string) $key] = (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * Load Firebase service account JSON credentials.
     */
    private function loadCredentials(): ?array
    {
        $path = config('services.firebase.credentials');
        if (!$path) {
            return null;
        }

        if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
            $path = base_path($path);
        }

        if (!is_file($path) || !is_readable($path)) {
            Log::warning('Firebase credentials file not found or unreadable', ['path' => $path]);
            return null;
        }

        $decoded = json_decode(file_get_contents($path), true);
        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            Log::warning('Invalid Firebase credentials JSON structure');
            return null;
        }

        return $decoded;
    }

    /**
     * Mint and cache a Google OAuth2 access token using the service account JWT.
     */
    private function getAccessToken(array $credentials): ?string
    {
        return Cache::remember('fcm_oauth_access_token', 3300, function () use ($credentials) {
            $now = time();
            $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claimSet = $this->base64UrlEncode(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::FCM_SCOPE,
                'aud' => self::GOOGLE_TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signingInput = $header . '.' . $claimSet;
            $signature = '';
            $signed = openssl_sign($signingInput, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);

            if (!$signed) {
                Log::warning('Failed to sign Firebase OAuth JWT');
                return null;
            }

            $jwt = $signingInput . '.' . $this->base64UrlEncode($signature);

            $response = Http::asForm()
                ->when(app()->isLocal(), fn ($http) => $http->withoutVerifying())
                ->timeout(8)
                ->post(self::GOOGLE_TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (!$response->successful()) {
                Log::warning('Failed to exchange Firebase JWT for OAuth token', [
                    'status' => $response->status(),
                ]);
                return null;
            }

            return $response->json('access_token');
        });
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
