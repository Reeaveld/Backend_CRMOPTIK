<?php

namespace App\Services;

use App\Services\Contracts\WhatsAppServiceInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Implementasi Official WhatsApp Business API menggunakan Meta Cloud API.
 *
 * Endpoint Resmi Meta Graph API:
 *   POST https://graph.facebook.com/{version}/{phone_number_id}/messages
 *
 * Mode operasi dikontrol oleh env variable META_WA_MODE / WHATSAPP_DRIVER:
 *   - 'dry_run': Pesan di-log ke storage/logs, TIDAK ada HTTP call ke Meta.
 *   - 'live': Pesan dikirim sungguhan ke Meta Cloud API.
 */
class WhatsAppCloudApiService implements WhatsAppServiceInterface
{
    private string $mode;
    private string $token;
    private string $phoneNumberId;
    private string $apiVersion;
    private string $apiUrl;

    public function __construct()
    {
        $this->mode          = config('services.meta.mode', env('META_WA_MODE', 'live'));
        $this->token         = config('services.meta.token', env('META_WA_TOKEN', ''));
        $this->phoneNumberId = config('services.meta.phone_number_id', env('META_PHONE_NUMBER_ID', '1535204779672931'));
        $this->apiVersion    = config('services.meta.api_version', env('META_WA_API_VERSION', 'v19.0'));
        $this->apiUrl        = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
    }

    /**
     * {@inheritDoc}
     */
    public function sendMessage(string $phone, string $message, ?int $scheduleTimestamp = null): bool
    {
        $result = $this->sendWhatsAppMessage($phone, $message, $scheduleTimestamp);
        return $result['success'];
    }

    /**
     * {@inheritDoc}
     */
    public function sendWhatsAppMessage(string $phone, string $message, ?int $scheduleTimestamp = null): array
    {
        $normalizedPhone = $this->normalizePhone($phone);

        if (empty($normalizedPhone)) {
            Log::warning('[Meta WA API] Nomor HP kosong atau tidak valid, pesan dibatalkan.', [
                'original_phone' => $phone,
            ]);
            return [
                'success' => false,
                'id'      => null,
                'process' => null,
                'status'  => 'failed',
                'reason'  => 'Nomor HP kosong atau tidak valid.',
            ];
        }

        // ─── DRY RUN MODE ───────────────────────────────────────────
        if ($this->mode === 'dry_run') {
            $simulatedId = 'wamid.dry_run_' . bin2hex(random_bytes(10));
            Log::info('[Meta WA Dry-Run] Pesan TIDAK dikirim ke Meta (mode dry_run).', [
                'to'           => $normalizedPhone,
                'message'      => $message,
                'simulated_id' => $simulatedId,
            ]);
            return [
                'success' => true,
                'id'      => $simulatedId,
                'process' => 'dry_run',
                'status'  => 'sent',
                'reason'  => null,
            ];
        }

        // ─── LIVE MODE ──────────────────────────────────────────────
        if (empty($this->token) || empty($this->phoneNumberId)) {
            Log::error('[Meta WA API] Token atau Phone Number ID tidak dikonfigurasi di .env');
            return [
                'success' => false,
                'id'      => null,
                'process' => null,
                'status'  => 'failed',
                'reason'  => 'META_WA_TOKEN atau META_PHONE_NUMBER_ID belum dikonfigurasi.',
            ];
        }

        // Tentukan apakah pesan menggunakan Template HSM Meta atau Text Biasa
        $templateName = $this->determineTemplateName($message);

        if ($templateName !== null) {
            $customerName = $this->extractCustomerName($message);
            $lang = config('services.meta.template_language', env('META_TEMPLATE_LANG', 'en_US'));

            if ($templateName === 'template1') {
                return $this->sendTemplateMessage(
                    $normalizedPhone,
                    'template1',
                    [$customerName, 'Optik RS Cengkareng', 'support@crmoptik.com'],
                    $lang
                );
            }

            return $this->sendTemplateMessage($normalizedPhone, $templateName, [$customerName], $lang);
        }

        // Kirim sebagai Text Message biasa
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $normalizedPhone,
            'type'              => 'text',
            'text'              => [
                'preview_url' => false,
                'body'        => $message,
            ],
        ];

        return $this->executeHttpPayload($payload, $normalizedPhone);
    }

    /**
     * Mengirim pesan berbasis Template Resmi Meta (HSM).
     */
    public function sendTemplateMessage(string $phone, string $templateName, array $parameters = [], string $languageCode = 'id'): array
    {
        $normalizedPhone = $this->normalizePhone($phone);

        $params = array_map(function ($val) {
            return [
                'type' => 'text',
                'text' => (string) $val,
            ];
        }, $parameters);

        $components = [];
        if (!empty($params)) {
            $components[] = [
                'type'       => 'body',
                'parameters' => $params,
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to'                => $normalizedPhone,
            'type'              => 'template',
            'template'          => [
                'name'     => $templateName,
                'language' => [
                    'code' => $languageCode,
                ],
            ],
        ];

        if (!empty($components)) {
            $payload['template']['components'] = $components;
        }

        return $this->executeHttpPayload($payload, $normalizedPhone);
    }

    /**
     * Eksekusi HTTP Call ke Meta Graph API.
     */
    private function executeHttpPayload(array $payload, string $normalizedPhone): array
    {
        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->retry(3, 200, function (\Exception $exception) {
                    return $exception instanceof \Illuminate\Http\Client\ConnectionException;
                })
                ->timeout(15)
                ->post($this->apiUrl, $payload);

            if ($response->successful()) {
                $body = $response->json();
                $messageId = $body['messages'][0]['id'] ?? null;

                Log::info('[Meta WA API Live] Pesan diterima Meta Cloud API.', [
                    'to'     => $normalizedPhone,
                    'wamid'  => $messageId,
                    'status' => 'sent',
                ]);

                return [
                    'success' => true,
                    'id'      => $messageId ? (string) $messageId : null,
                    'process' => 'accepted',
                    'status'  => 'sent',
                    'reason'  => null,
                ];
            }

            $errorBody = $response->json()['error']['message'] ?? $response->body();
            Log::error('[Meta WA API Live] Error dari Meta Graph API.', [
                'to'          => $normalizedPhone,
                'http_status' => $response->status(),
                'error'       => $errorBody,
            ]);

            return [
                'success' => false,
                'id'      => null,
                'process' => null,
                'status'  => 'failed',
                'reason'  => 'Meta API Error: ' . $errorBody,
            ];

        } catch (\Exception $e) {
            Log::error('[Meta WA API Live] Exception saat mengirim ke Meta Cloud API.', [
                'to'    => $normalizedPhone,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'id'      => null,
                'process' => null,
                'status'  => 'failed',
                'reason'  => 'Exception: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Menentukan nama template Meta yang sesuai berdasarkan teks pesan CRM.
     */
    private function determineTemplateName(string $message): ?string
    {
        if (str_contains($message, 'H+3') || str_contains($message, 'kenyamanan pemakaian') || str_contains($message, 'kacamata baru')) {
            return env('META_TEMPLATE_H3', 'optik_followup_test');
        }

        if (str_contains($message, 'H+330') || str_contains($message, 'pemeriksaan visus') || str_contains($message, 'BPJS')) {
            return env('META_TEMPLATE_H330', 'optik_followup_test');
        }

        return env('META_TEMPLATE_DEFAULT', 'optik_followup_test');
    }

    /**
     * Ekstraksi nama pelanggan dari template pesan standar CRM.
     */
    private function extractCustomerName(string $message): string
    {
        if (preg_match('/Halo\s+([^,!\n]+)/i', $message, $matches)) {
            return trim($matches[1]);
        }
        return 'Pelanggan';
    }

    /**
     * Normalisasi nomor HP Indonesia ke format internasional tanpa + (misal 6281234567890).
     */
    public function normalizePhone(string $phone): string
    {
        $cleaned = preg_replace('/[^0-9+]/', '', $phone);
        $cleaned = ltrim($cleaned, '+');

        if (str_starts_with($cleaned, '0')) {
            $cleaned = '62' . substr($cleaned, 1);
        }

        if (preg_match('/^628[0-9]{7,12}$/', $cleaned)) {
            return $cleaned;
        }

        return '';
    }
}
