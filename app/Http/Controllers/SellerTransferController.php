<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\StoreSellerTransferRequest;
use App\Http\Resources\SellerTransferResource;
use App\Models\Payout;
use App\Models\Seller;
use App\Services\SellerTransfers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SellerTransferController extends Controller
{
    public function balance(Seller $seller, SellerTransfers $transfers): JsonResponse
    {
        // Return the available balance along with any current transfer hold //
        return response()->json(['data' => [
            'balances' => $transfers->balances($seller),
            'transfers_paused' => $seller->transfersPaused(),
        ]]);
    }

    public function index(ListOrdersRequest $request, Seller $seller): AnonymousResourceCollection
    {
        return SellerTransferResource::collection($this->transfers($seller)->orderByDesc('id')
            ->paginate((int) $request->validated('per_page', 20))->appends($request->validated()));
    }

    public function show(Seller $seller, int $transfer): SellerTransferResource
    {
        return new SellerTransferResource($this->transfers($seller)->findOrFail($transfer));
    }

    public function store(StoreSellerTransferRequest $request, Seller $seller, SellerTransfers $transfers): JsonResponse
    {
        // Normalize the currency before reserving funds for the payout //
        $payout = $transfers->request($seller, (int) $request->validated('amount_minor'), strtoupper($request->validated('currency')));

        return (new SellerTransferResource($payout))->response()->setStatusCode(202);
    }

    private function transfers(Seller $seller): Builder
    {
        // Share the seller and Stripe scope between the list and detail routes //
        return Payout::where('seller_id', $seller->id)->where('provider', Payout::PROVIDER);
    }
}
