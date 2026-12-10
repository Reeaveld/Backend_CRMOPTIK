<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppLiveChatTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_meta_webhook_verification_challenge_success(): void
    {
        $response = $this->get('/api/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=optikcrm_secret_token&hub_challenge=12345678');

        $response->assertStatus(200);
        $this->assertSame('12345678', $response->getContent());
    }

    public function test_meta_webhook_verification_challenge_invalid_token(): void
    {
        $response = $this->get('/api/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=wrong_token&hub_challenge=12345678');

        $response->assertStatus(403);
    }

    public function test_meta_webhook_event_stores_incoming_message(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '12345',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => ['display_phone_number' => '12345', 'phone_number_id' => '67890'],
                                'contacts' => [
                                    ['profile' => ['name' => 'Budi Santoso'], 'wa_id' => '6281234567890']
                                ],
                                'messages' => [
                                    [
                                        'from' => '6281234567890',
                                        'id' => 'wamid.HBgL123456',
                                        'timestamp' => '1700000000',
                                        'text' => ['body' => 'Halo Optik RS Cengkareng, kacamata saya sudah siap?'],
                                        'type' => 'text'
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $response = $this->postJson('/api/webhook/whatsapp', $payload);

        $response->assertStatus(200);
        $this->assertDatabaseHas('whatsapp_conversations', [
            'phone_number' => '6281234567890',
            'unread_count' => 1,
            'last_message' => 'Halo Optik RS Cengkareng, kacamata saya sudah siap?',
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'wamid' => 'wamid.HBgL123456',
            'direction' => 'inbound',
            'message_body' => 'Halo Optik RS Cengkareng, kacamata saya sudah siap?',
        ]);
    }

    public function test_authenticated_user_can_list_conversations_and_messages(): void
    {
        $conv = WhatsAppConversation::create([
            'phone_number' => '6281234567890',
            'customer_name' => 'Budi Santoso',
            'unread_count' => 1,
            'last_message' => 'Halo Optik',
            'last_message_at' => now(),
        ]);

        WhatsAppMessage::create([
            'conversation_id' => $conv->id,
            'wamid' => 'wamid.111',
            'direction' => 'inbound',
            'sender_name' => 'Budi Santoso',
            'message_body' => 'Halo Optik',
            'status' => 'received',
        ]);

        $responseList = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/whatsapp/conversations');

        $responseList->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.phone_number', '6281234567890');

        $responseDetail = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/whatsapp/conversations/{$conv->id}/messages");

        $responseDetail->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.message_body', 'Halo Optik');

        // Unread count should be reset to 0
        $conv->refresh();
        $this->assertSame(0, $conv->unread_count);
    }
}
