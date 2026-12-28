<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voucher_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->unsignedInteger('quantity');
            $table->bigInteger('unit_price_minor');
            $table->char('currency', 3);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('voucher_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 32);
            $table->string('status', 16)->default('unused');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('redeemed_at')->nullable();
            $table->string('redeemed_mac', 17)->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'code']);
            $table->index(['account_id', 'status']);
        });

        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('event', 48);
            $table->string('channel', 16)->default('sms');
            $table->boolean('is_enabled')->default(true);
            $table->string('subject')->nullable();
            $table->text('body');
            $table->timestampsTz();
            $table->unique(['account_id', 'event', 'channel']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 16)->default('sms');
            $table->string('event', 48)->nullable();
            $table->string('recipient');
            $table->string('subject')->nullable();
            $table->text('body');
            $table->string('status', 16)->default('queued');
            $table->string('provider_reference', 128)->nullable();
            $table->string('dedupe_key', 128)->nullable();
            $table->unsignedSmallInteger('segments')->default(1);
            $table->bigInteger('cost_minor')->nullable();
            $table->string('error')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'dedupe_key']);
            $table->index(['account_id', 'status', 'created_at']);
            $table->index(['subscriber_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('voucher_batches');
    }
};
