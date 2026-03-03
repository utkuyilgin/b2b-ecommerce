<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Dealer\DealerResource;
use App\Infrastructure\Repositories\Contracts\DealerRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DealerController extends BaseApiController
{
    public function __construct(
        private readonly DealerRepositoryInterface $dealers,
        private readonly OrderRepositoryInterface  $orders,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $user   = $request->user();
        $dealer = $this->dealers->findOrFail($user->dealer_id);

        $recentOrders = $this->orders->paginateForDealer($user->dealer_id, 5);

        return $this->success([
            'dealer'        => new DealerResource($dealer),
            'recent_orders' => $recentOrders->items(),
            'order_counts'  => [
                'total'     => $recentOrders->total(),
            ],
        ]);
    }

    public function credit(Request $request): JsonResponse
    {
        $dealer = $this->dealers->findOrFail($request->user()->dealer_id);

        return $this->success([
            'credit_limit'     => $dealer->credit_limit,
            'used_credit'      => $dealer->used_credit,
            'available_credit' => $dealer->availableCredit(),
            'price_group'      => $dealer->price_group,
        ]);
    }
}
