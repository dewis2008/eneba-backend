<?php

namespace App\Services;

use App\Enums\FinancialRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class FinancialAudit
{
    public function record(User $actor, string $action, FinancialRecord $record, ?int $id = null): void
    {
        // Record who accessed or replayed a financial record and its local identifier //
        DB::table('financial_audits')->insert([
            'actor_user_id' => $actor->id,
            'action' => $action,
            'record_type' => $record->value,
            'record_id' => $id,
            'created_at' => now(),
        ]);
    }
}
