<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends BaseApiController
{
    public function sales(Request $request): JsonResponse
    {
        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to   = $request->input('to',   now()->toDateString());

        $stats = Order::whereBetween('created_at', [$from, $to])
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw('
                COUNT(*) as total_orders,
                SUM(total_amount) as total_revenue,
                AVG(total_amount) as avg_order_value,
                status,
                COUNT(*) as count
            ')
            ->groupBy('status')
            ->get();

        $byDay = Order::whereBetween('created_at', [$from, $to])
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as orders, SUM(total_amount) as revenue')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return $this->success([
            'period'    => ['from' => $from, 'to' => $to],
            'by_status' => $stats,
            'by_day'    => $byDay,
        ]);
    }

    public function dealers(Request $request): JsonResponse
    {
        $dealers = Dealer::withCount('orders')
            ->withSum('orders', 'total_amount')
            ->active()
            ->orderByDesc('orders_sum_total_amount')
            ->paginate(20);

        return response()->json([
            'data' => $dealers->map(fn($d) => [
                'id'               => $d->id,
                'name'             => $d->name,
                'price_group'      => $d->price_group,
                'credit_limit'     => $d->credit_limit,
                'available_credit' => $d->availableCredit(),
                'total_orders'     => $d->orders_count,
                'total_revenue'    => $d->orders_sum_total_amount ?? 0,
            ]),
            'meta' => [
                'total'          => $dealers->total(),
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
            ],
        ]);
    }
}
