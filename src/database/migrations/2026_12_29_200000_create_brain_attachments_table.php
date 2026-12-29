<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brain_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Both stay empty until the file is sent with a message
            $table->foreignId('ai_conversation_id')->nullable()->constrained('ai_conversations')->cascadeOnDelete();
            $table->foreignId('ai_conversation_message_id')->nullable()
                ->constrained('ai_conversation_messages')->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('kind', 10);
            $table->string('original_name', 255); // a label only, never a path
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->unsignedInteger('pages_read')->nullable();
            $table->unsignedInteger('pages_rendered')->nullable();
            $table->string('directory', 255);
            $table->timestamps();

            $table->index(['user_id', 'ai_conversation_message_id']);
            $table->index('ai_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brain_attachments');
    }
};
