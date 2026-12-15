<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FollowUpSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook "Update Message Status" dari Fonnte.
 *
 * Dokumentasi resmi (docs.fonnte.com/webhook-update-message-status) menyebut payload:
 *   device, id, stateid, status, state
 * Fonnte tidak mendokumentasikan tanda tangan (signature), sehingga endpoint ini
 * dilindungi rahasia bersama (FONNTE_WEBHOOK_SECRET) via query `secret` atau header
 * `X-Webhook-Secret`. Tanpa rahasia terkonfigurasi, endpoint menolak semua permintaan.
 *
 * BELUM-DIVERIFIKASI terhadap webhook live: nilai pasti `state` (diasumsikan
 * "delivered"/"read" untuk penanda tersampaikan).
 */
class WebhookController extends Controller
{
    /** Status dari Fonnte yang berarti pesan tidak akan sampai. */
    private const FAILURE_STATUSES = ['invalid', 'failed', 'expired', 'url unreachable'];

    /** Nilai `state` yang kita anggap sebagai tersampaikan ke perangkat penerima. */
    private const DELIVERED_STATES = ['delivered', 'read'];

    public function fonnteStatus(Request $request)
    {
        $secret = (string) config('services.fonnte.webhook_secret', '');
        if ($secret === '') {
            return response()->json(['success' => false, 'message' => 'Webhook belum diaktifkan.'], 503);
        }

        $provided = (string) ($request->header('X-Webhook-Secret') ?? $request->query('secret', ''));
        if (!hash_equals($secret, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $id = $request->input('id');
        $stateId = $request->input('stateid');
        $status = $request->input('status');
        $state = $request->input('state');

        if (is_array($id)) {
            $id = $id[0] ?? null;
        }

        $schedule = null;
        if ($id !== null && $id !== '') {
            $schedule = FollowUpSchedule::where('provider_message_id', (string) $id)->first();
        } elseif ($stateId !== null && $stateId !== '') {
            // Pembaruan state saja (tanpa id): cocokkan lewat stateid yang tersimpan sebelumnya
            $schedule = FollowUpSchedule::where('provider_stateid', (string) $stateId)->first();
        }

        if (!$schedule) {
            // Respons 200 agar Fonnte tidak mengulang; pesan di luar sistem ini diabaikan.
            return response()->json(['success' => true, 'matched' => false]);
        }

        $updates = [];

        if ($status !== null && $status !== '') {
            $updates['provider_status'] = strtolower((string) $status);
        }
        if ($state !== null && $state !== '') {
            $updates['provider_state'] = strtolower((string) $state);
        }
        if ($stateId !== null && $stateId !== '') {
            $updates['provider_stateid'] = (string) $stateId;
        }

        if (isset($updates['provider_state'])
            && in_array($updates['provider_state'], self::DELIVERED_STATES, true)
            && $schedule->delivered_at === null) {
            $updates['delivered_at'] = now();
        }

        // Antrean ternyata gagal diproses provider => jangan biarkan berstatus 'sent'
        if (isset($updates['provider_status'])
            && in_array($updates['provider_status'], self::FAILURE_STATUSES, true)
            && $schedule->status === FollowUpSchedule::STATUS_SENT) {
            $updates['status'] = FollowUpSchedule::STATUS_FAILED;
            $updates['notes'] = 'Fonnte melaporkan status: ' . $updates['provider_status'] . '.';
        }

        $schedule->update($updates);

        Log::info('[Fonnte Webhook] Status pesan diperbarui.', [
            'schedule_id' => $schedule->id,
            'status'      => $updates['provider_status'] ?? null,
            'state'       => $updates['provider_state'] ?? null,
        ]);

        return response()->json(['success' => true, 'matched' => true]);
    }

    /**
     * Verification Challenge Handler untuk Meta WhatsApp Webhook (GET).
     */
    public function metaVerify(Request $request)
    {
        $verifyToken = config('services.meta.verify_token', env('META_WA_VERIFY_TOKEN', 'optikcrm_secret_token'));
        $mode        = $request->query('hub_mode');
        $token       = $request->query('hub_verify_token');
        $challenge   = $request->query('hub_challenge');

        if ($mode === 'subscribe' && $token === $verifyToken) {
            Log::info('[Meta Webhook] Verification Challenge Lulus.');
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::warning('[Meta Webhook] Verification Challenge Gagal Token.');
        return response()->json(['message' => 'Forbidden'], 403);
    }

    /**
     * Webhook Event Listener untuk Meta WhatsApp Cloud API (POST).
     * Menerima pesan masuk & pembaruan status pesan (delivered, read).
     */
    public function metaEvent(Request $request)
    {
        try {
            $body = $request->all();

            // 1. Memproses Pesan Masuk (Inbound Messages)
            $entry = $body['entry'][0] ?? null;
            $change = $entry['changes'][0]['value'] ?? null;

            if ($change && isset($change['messages'][0])) {
                $msgData     = $change['messages'][0];
                $phone       = (string) ($msgData['from'] ?? '');
                $wamid       = (string) ($msgData['id'] ?? '');
                $senderName  = (string) ($change['contacts'][0]['profile']['name'] ?? 'Pelanggan');
                $messageText = (string) ($msgData['text']['body'] ?? ($msgData['type'] ?? 'Pesan Media/Lampiran'));

                if (!empty($phone)) {
                    $this->processIncomingMessage($phone, $senderName, $messageText, $wamid);
                }
            }

            // 2. Memproses Pembaruan Status Pesan (Statuses)
            if ($change && isset($change['statuses'][0])) {
                $statusData = $change['statuses'][0];
                $wamid      = (string) ($statusData['id'] ?? '');
                $status     = (string) ($statusData['status'] ?? '');

                if (!empty($wamid) && !empty($status)) {
                    \App\Models\WhatsAppMessage::where('wamid', $wamid)->update(['status' => $status]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[Meta Webhook Event Error] ' . $e->getMessage(), [
                'exception' => $e->getTraceAsString(),
            ]);
        }

        return response()->json(['status' => 'EVENT_RECEIVED'], 200);
    }

    /**
     * Menyimpan pesan masuk dan meng-update percakapan di database.
     */
    private function processIncomingMessage(string $phone, string $senderName, string $messageText, ?string $wamid)
    {
        $normalizedPhone = preg_replace('/[^0-9]/', '', $phone);

        // Cari customer di DB jika ada
        $customer = \App\Models\Customer::where('no_hp', 'LIKE', "%{$normalizedPhone}%")
            ->orWhere('no_hp', 'LIKE', "%" . substr($normalizedPhone, 2) . "%")
            ->first();

        // Cari atau buat percakapan
        $conversation = \App\Models\WhatsAppConversation::firstOrCreate(
            ['phone_number' => $normalizedPhone],
            [
                'customer_id'     => $customer?->id,
                'customer_name'   => $customer?->nama ?? $senderName,
                'unread_count'    => 0,
                'last_message'    => $messageText,
                'last_message_at' => now(),
                'status'          => 'active',
            ]
        );

        // Update percakapan
        $conversation->update([
            'customer_id'     => $customer?->id ?? $conversation->customer_id,
            'customer_name'   => $customer?->nama ?? ($conversation->customer_name ?: $senderName),
            'unread_count'    => $conversation->unread_count + 1,
            'last_message'    => $messageText,
            'last_message_at' => now(),
        ]);

        // Simpan baris pesan masuk
        \App\Models\WhatsAppMessage::create([
            'conversation_id' => $conversation->id,
            'wamid'           => $wamid,
            'direction'       => 'inbound',
            'sender_name'     => $senderName,
            'message_body'    => $messageText,
            'status'          => 'received',
        ]);

        Log::info('[Meta Webhook] Pesan masuk berhasil disimpan ke Live Chat Inbox.', [
            'conversation_id' => $conversation->id,
            'phone'           => $normalizedPhone,
            'from'            => $senderName,
        ]);
    }
}
