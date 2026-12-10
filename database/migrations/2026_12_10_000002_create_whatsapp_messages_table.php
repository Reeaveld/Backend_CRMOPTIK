<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->string('wamid')->nullable()->index();
            $table->enum('direction', ['inbound', 'outbound'])->default('inbound');
            $table->string('sender_name')->nullable();
            $table->text('message_body');
            $table->string('status', 20)->default('received'); // received, sent, delivered, read, failed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
