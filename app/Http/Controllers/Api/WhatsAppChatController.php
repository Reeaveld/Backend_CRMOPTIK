<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\Contracts\WhatsAppServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsAppChatController extends Controller
{
    private WhatsAppServiceInterface $whatsappService;

    public function __construct(WhatsAppServiceInterface $whatsappService)
    {
        $this->whatsappService = $whatsappService;
    }

    /**
     * GET /api/whatsapp/conversations
     * Mengambil daftar percakapan aktif untuk layar Live Chat Inbox.
     */
    public function listConversations()
    {
        $conversations = WhatsAppConversation::with('customer')
            ->orderBy('last_message_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $conversations,
        ]);
    }

    /**
     * GET /api/whatsapp/conversations/{id}/messages
     * Mengambil riwayat pesan dalam satu percakapan & mereset unread_count.
     */
    public function getMessages($id)
    {
        $conversation = WhatsAppConversation::with('customer')->find($id);
        if (!$conversation) {
            return response()->json(['success' => false, 'message' => 'Percakapan tidak ditemukan'], 404);
        }

        // Reset unread_count saat dibuka
        if ($conversation->unread_count > 0) {
            $conversation->update(['unread_count' => 0]);
        }

        $messages = $conversation->messages;

        return response()->json([
            'success'      => true,
            'conversation' => $conversation,
            'data'         => $messages,
        ]);
    }

    /**
     * POST /api/whatsapp/conversations/{id}/send
     * Mengirimkan balasan manual 1-on-1 dari kasir/admin ke WhatsApp pelanggan.
     */
    public function sendMessage(Request $request, $id)
    {
        $request->validate([
            'message' => 'required|string|min:1',
        ]);

        $conversation = WhatsAppConversation::find($id);
        if (!$conversation) {
            return response()->json(['success' => false, 'message' => 'Percakapan tidak ditemukan'], 404);
        }

        $messageText = trim($request->input('message'));
        $senderName  = auth()->user()?->name ?? 'Kasir Optik';

        // Kirim via WhatsApp Service (Meta Cloud API)
        $outcome = $this->whatsappService->sendWhatsAppMessage($conversation->phone_number, $messageText);

        if (!$outcome['success']) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengirim pesan: ' . ($outcome['reason'] ?? 'Error API'),
            ], 500);
        }

        // Simpan pesan keluar di database
        $msg = DB::transaction(function () use ($conversation, $messageText, $senderName, $outcome) {
            $message = WhatsAppMessage::create([
                'conversation_id' => $conversation->id,
                'wamid'           => $outcome['id'] ?? null,
                'direction'       => 'outbound',
                'sender_name'     => $senderName,
                'message_body'    => $messageText,
                'status'          => $outcome['status'] ?? 'sent',
            ]);

            $conversation->update([
                'last_message'    => $messageText,
                'last_message_at' => now(),
            ]);

            return $message;
        });

        Log::info('[WhatsApp Chat] Balasan manual berhasil dikirim.', [
            'conversation_id' => $conversation->id,
            'to'              => $conversation->phone_number,
            'sender'          => $senderName,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pesan berhasil dikirim',
            'data'    => $msg,
        ]);
    }
}
