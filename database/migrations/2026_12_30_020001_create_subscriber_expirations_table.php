<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriber_expirations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('expired_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['subscriber_id', 'expired_at']);
            $table->index(['account_id', 'expired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriber_expirations');
    }
};
