<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Store administrative access and replay history without storing provider payloads //
        Schema::create('financial_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->constrained('users');
            $table->string('action', 24);
            $table->string('record_type', 24);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->dateTime('created_at');
            $table->index(['record_type', 'record_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_audits');
    }
};
