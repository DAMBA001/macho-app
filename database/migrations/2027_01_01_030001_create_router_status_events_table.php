<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('router_status_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mikrotik_device_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->string('setup_key', 64)->nullable();
            $table->text('reason')->nullable();
            $table->string('alert_status', 16)->default('none');
            $table->timestampTz('alerted_at')->nullable();
            $table->json('alert_result')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
            $table->index(['mikrotik_device_id', 'id']);
            $table->index(['account_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('router_status_events');
    }
};
