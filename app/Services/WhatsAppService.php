<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    public function isEnabled(): bool
    {
        return $this->isConfigured();
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.whatsapp.api_key', '')) !== ''
            && trim((string) config('services.whatsapp.phone_number_id', '')) !== '';
    }

    /**
     * Normalize Indian/international phone numbers to Pinbot/WhatsApp format (e.g. 919876543210).
     */
    public function normalizePhone(?string $phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (!$digits) {
            return null;
        }

        // Strip international 00 prefix if entered
        if (str_starts_with($digits, '00') && strlen($digits) > 10) {
            $digits = substr($digits, 2);
        }

        // 11-digit local number with leading 0 (e.g. 09876543210 -> 919876543210)
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '91' . substr($digits, 1);
        }

        // Standard 10-digit Indian mobile number
        if (strlen($digits) === 10) {
            return '91' . $digits;
        }

        // Already includes country code (e.g. 91XXXXXXXXXX or valid E.164 digits >= 11)
        if (strlen($digits) >= 11 && strlen($digits) <= 15) {
            return $digits;
        }

        return null;
    }

    /**
     * Send an approved WhatsApp Text Template Message via HSP / Pinbot v3 API.
     */
    public function sendTemplateMessage(
        string $phone,
        string $templateName,
        array $bodyParams = [],
        ?string $languageCode = null,
        ?string $templateId = null
    ): array {
        $baseUrl = rtrim((string) config('services.whatsapp.api_url', 'https://partnersv1.pinbot.ai/v3'), '/');
        $phoneNumberId = trim((string) config('services.whatsapp.phone_number_id', ''));
        $apiKey = trim((string) config('services.whatsapp.api_key', ''));

        if ($phoneNumberId === '' || $apiKey === '') {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Missing WHATSAPP_PHONE_NUMBER_ID or WHATSAPP_API_KEY in .env.',
            ];
        }

        $to = $this->normalizePhone($phone);
        if (!$to) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => "Invalid recipient phone number: {$phone}",
            ];
        }

        $lang = trim((string) ($languageCode ?: 'en'));

        $parameters = array_map(static function ($value) {
            return [
                'type' => 'text',
                'text' => (string) $value,
            ];
        }, array_values($bodyParams));

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'language' => [
                    'code' => $lang,
                ],
                'name' => $templateName,
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => $parameters,
                    ],
                ],
            ],
        ];

        $url = "{$baseUrl}/{$phoneNumberId}/messages";

        try {
            $httpOptions = [];
            if (empty(ini_get('curl.cainfo')) && empty(ini_get('openssl.cafile'))) {
                $localCaBundle = storage_path('certs/cacert.pem');
                if (file_exists($localCaBundle)) {
                    $httpOptions['verify'] = $localCaBundle;
                }
            }

            $response = Http::timeout(20)
                ->withOptions($httpOptions)
                ->withHeaders([
                    'apikey' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->acceptJson()
                ->post($url, $payload);

            $data = $response->json();

            if ($response->successful() && !empty($data['messages'][0]['id'])) {
                return [
                    'success' => true,
                    'to' => $to,
                    'template_id' => $templateId,
                    'template_name' => $templateName,
                    'message_id' => $data['messages'][0]['id'],
                    'response' => $data,
                ];
            }

            $errMsg = $data['error']['message']
                ?? $data['message']
                ?? $response->body()
                ?? ('HTTP ' . $response->status());

            Log::error('WhatsAppService template send failed', [
                'to' => $to,
                'template_id' => $templateId,
                'template' => $templateName,
                'status' => $response->status(),
                'response' => $data ?: $response->body(),
            ]);

            return [
                'success' => false,
                'to' => $to,
                'status' => $response->status(),
                'message' => is_string($errMsg) ? $errMsg : json_encode($errMsg),
            ];
        } catch (\Throwable $e) {
            Log::error('WhatsAppService exception: ' . $e->getMessage(), [
                'to' => $to,
                'template' => $templateName,
            ]);

            return [
                'success' => false,
                'to' => $to,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function sendBirthdayWish(string $phone, string $customerName): array
    {
        $tpl = config('services.whatsapp.templates.birthday', []);
        $name = trim($customerName) !== '' ? trim($customerName) : 'Valued Customer';

        return $this->sendTemplateMessage(
            $phone,
            (string) ($tpl['name'] ?? 'brithtemp'),
            [$name],
            (string) ($tpl['language'] ?? 'en'),
            (string) ($tpl['id'] ?? '39151032')
        );
    }

    public function sendAnniversaryWish(string $phone, string $customerName): array
    {
        $tpl = config('services.whatsapp.templates.anniversary', []);
        $name = trim($customerName) !== '' ? trim($customerName) : 'Valued Customer';

        return $this->sendTemplateMessage(
            $phone,
            (string) ($tpl['name'] ?? 'annitem'),
            [$name],
            (string) ($tpl['language'] ?? 'en'),
            (string) ($tpl['id'] ?? '39151033')
        );
    }
}
