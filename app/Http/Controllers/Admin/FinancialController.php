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
        $query = $record->query();
        if ($request->validated('payment_id') !== null) {
            $query->where('payment_id', $request->validated('payment_id'));
        }

        $records = $query->orderByDesc('id')->paginate((int) $request->validated('per_page', 20))->appends($request->validated());
        $audit->record($request->user(), 'list', $record);

        return FinancialRecordResource::collection($records);
    }

    public function show(Request $request, FinancialRecord $record, int $id, FinancialAudit $audit): FinancialRecordResource
    {
        $row = $record->query()->where('id', $id)->first();
        abort_if($row === null, 404);
        $audit->record($request->user(), 'view', $record, $id);

        return new FinancialRecordResource($row);
    }

    public function ledger(ListFinancialRecordsRequest $request, Payment $payment, FinancialAudit $audit): AnonymousResourceCollection
    {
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
        $replay->handle($event, $request->user());

        return response()->json(['data' => ['event_id' => $event]], 202);
    }
}
