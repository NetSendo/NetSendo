<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-to-one email threads with a person: what was written to them from
 * NetSendo and what they answered. Outbound mail itself travels as an
 * individual message (messages.is_individual) with a queue entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('direct_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('crm_contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->string('subject', 255);
            $table->timestamp('last_outbound_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'subscriber_id']);
        });

        Schema::create('direct_thread_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('direct_thread_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10); // outbound | inbound
            $table->string('send_mode', 10)->nullable();
            $table->string('status', 12); // queued, sent, failed, blocked, received
            $table->string('error', 500)->nullable();
            $table->foreignId('mailbox_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rfc_message_id', 255)->nullable()->index(); // without <>
            $table->string('in_reply_to', 255)->nullable();
            $table->string('subject', 255)->nullable();
            $table->longText('body')->nullable(); // inbound only
            $table->longText('body_full')->nullable(); // with the quote, when body leaves something out
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('direct_thread_messages');
        Schema::dropIfExists('direct_threads');
    }
};
