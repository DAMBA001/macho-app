<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('provider', 48);
            $table->string('environment', 16)->default('sandbox');
            $table->boolean('is_active')->default(true);
            $table->text('credentials')->nullable();
            $table->json('settings')->nullable();
            $table->uuid('callback_key')->unique();
            $table->timestampTz('last_verified_at')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'kind', 'provider']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 32);
            $table->string('status', 16)->default('pending');
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor')->default(0);
            $table->unsignedInteger('tax_rate_bps')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->bigInteger('paid_minor')->default(0);
            $table->boolean('renews_service')->default(false);
            $table->timestampTz('issued_at');
            $table->timestampTz('due_at');
            $table->timestampTz('period_start')->nullable();
            $table->timestampTz('period_end')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'number']);
            $table->index(['account_id', 'status', 'due_at']);
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('total_minor');
            $table->timestampsTz();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mikrotik_device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('reference')->unique();
            $table->string('provider', 48);
            $table->string('provider_reference', 128)->nullable();
            $table->string('receipt_number', 64)->nullable();
            $table->string('method', 24);
            $table->string('purpose', 24)->default('renewal');
            $table->string('channel', 24)->default('console');
            $table->string('status', 16)->default('pending');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('payer_phone', 32)->nullable();
            $table->string('payer_reference', 128)->nullable();
            $table->boolean('renews_service')->default(true);
            $table->string('checkout_url', 2048)->nullable();
            $table->json('metadata')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestampTz('reversed_at')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'provider', 'provider_reference'], 'payments_provider_reference_unique');
            $table->unique(['account_id', 'receipt_number']);
            $table->index(['account_id', 'status', 'created_at']);
            $table->index(['subscriber_id', 'created_at']);
            $table->index(['status', 'last_checked_at']);
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->json('payload')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['payment_id', 'created_at']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('ledger_entries')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 24);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('idempotency_key', 128);
            $table->string('description')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['account_id', 'idempotency_key']);
            $table->index(['account_id', 'occurred_at']);
            $table->index(['subscriber_id', 'occurred_at']);
        });

        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32);
            $table->bigInteger('next_value')->default(1);
            $table->unique(['account_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('number_sequences');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('integrations');
    }
};
