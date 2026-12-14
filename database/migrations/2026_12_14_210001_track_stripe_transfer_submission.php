<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dateTime('submission_started_at')->nullable();
            $table->index(['provider', 'status', 'submission_started_at'], 'payouts_pending_submission_index');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropIndex('payouts_pending_submission_index');
            $table->dropColumn('submission_started_at');
        });
    }
};
