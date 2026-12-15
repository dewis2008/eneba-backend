<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FinancialRecord;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListFinancialRecordsRequest;
use App\Http\Resources\FinancialRecordResource;
use App\Models\Payment;
use App\Services\FinancialAudit;
use App\Services\ReplayFinancialEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class FinancialController extends Controller
{
    public function index(ListFinancialRecordsRequest $request, FinancialRecord $record, FinancialAudit $audit): AnonymousResourceCollection
    {
        // Build the administrative view from the requested record type and its allowed filters //
        $query = $record->query();
        if ($request->validated('payment_id') !== null) {
            $query->where('payment_id', $request->validated('payment_id'));
        }

        // Keep pagination stable and audit access to the financial list //
        $records = $query->orderByDesc('id')->paginate((int) $request->validated('per_page', 20))->appends($request->validated());
        $audit->record($request->user(), 'list', $record);

        return FinancialRecordResource::collection($records);
    }

    public function show(Request $request, FinancialRecord $record, int $id, FinancialAudit $audit): FinancialRecordResource
    {
        // Record the read only after locating the requested financial record //
        $row = $record->query()->where('id', $id)->first();
        abort_if($row === null, 404);
        $audit->record($request->user(), 'view', $record, $id);

        return new FinancialRecordResource($row);
    }

    public function ledger(ListFinancialRecordsRequest $request, Payment $payment, FinancialAudit $audit): AnonymousResourceCollection
    {
        // Trace ledger entries through the order's confirming payment //
        $entries = DB::table('seller_ledger_entries')
            ->whereIn('seller_order_id', DB::table('seller_orders')->select('seller_orders.id')
                ->join('orders', 'orders.id', '=', 'seller_orders.order_id')
                ->where('orders.confirmed_payment_id', $payment->id))
            ->orderBy('id')->paginate((int) $request->validated('per_page', 20))->appends($request->validated());
        $audit->record($request->user(), 'view_ledger', FinancialRecord::Payments, $payment->id);

        return FinancialRecordResource::collection($entries);
    }

    public function replay(Request $request, int $event, ReplayFinancialEvent $replay): JsonResponse
    {
        // Accept a stored event for queue processing and return its local ID //
        $replay->handle($event, $request->user());

        return response()->json(['data' => ['event_id' => $event]], 202);
    }
}
