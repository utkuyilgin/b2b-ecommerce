<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Application\Commands\Order\CreateOrderHandler;
use App\DTOs\Order\CreateOrderDTO;
use App\DTOs\Order\OrderItemDTO;
use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Http\Resources\Order\OrderResource;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class OrderController extends BaseApiController
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly CreateOrderHandler       $createHandler,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isDealer()) {
            $paginator = $this->orders->paginateForDealer($user->dealer_id);
        } else {
            $paginator = $this->orders->paginateAll($request->only(['status', 'dealer_id']));
        }

        return $this->paginated($paginator, OrderResource::class);
    }

    public function show(int $id): JsonResponse
    {
        $order = $this->orders->findOrFail($id);

        // Dealer sadece kendi siparişini görebilir
        if (request()->user()->isDealer() && $order->dealer_id !== request()->user()->dealer_id) {
            return $this->error('Bu siparişe erişim yetkiniz yok.', 403, [], 'FORBIDDEN');
        }

        return $this->success(new OrderResource($order));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items'            => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'notes'            => 'nullable|string|max:1000',
            'currency'         => 'sometimes|string|size:3',
        ]);

        $user = $request->user();

        $dto = new CreateOrderDTO(
            dealerId:  $user->dealer_id,
            createdBy: $user->id,
            items:     array_map(
                fn($item) => new OrderItemDTO(
                    productId: $item['product_id'],
                    quantity:  $item['quantity'],
                    unitPrice: 0, // ApplyDealerDiscount pipeline'ı dolduracak
                ),
                $validated['items']
            ),
            currency: $validated['currency'] ?? 'TRY',
            notes:    $validated['notes'] ?? null,
        );

        try {
            $order = $this->createHandler->handle(new CreateOrderCommand($dto));
            return $this->created(new OrderResource($order->load(['items.product', 'dealer'])));
        } catch (CreditLimitExceededException $e) {
            return $this->error($e->getMessage(), 422, [
                'available_credit' => $e->available,
                'required_credit'  => $e->required,
            ], 'CREDIT_LIMIT_EXCEEDED');
        } catch (InsufficientStockException $e) {
            return $this->error($e->getMessage(), 422, [
                'product_id' => $e->productId,
                'available'  => $e->available,
                'required'   => $e->required,
            ], 'INSUFFICIENT_STOCK');
        }
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'note'   => 'nullable|string|max:500',
        ]);

        $order = $this->orders->findOrFail($id);

        try {
            $order->stateMachine()->transitionTo(
                $validated['status'],
                $request->user()->id,
                $validated['note'] ?? null,
            );
        } catch (InvalidOrderTransitionException $e) {
            return $this->error($e->getMessage(), 422, [], 'INVALID_TRANSITION');
        }

        return $this->success(new OrderResource($order->fresh()));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $order = $this->orders->findOrFail($id);

        // Dealer sadece kendi siparişini iptal edebilir
        if ($request->user()->isDealer() && $order->dealer_id !== $request->user()->dealer_id) {
            return $this->error('Bu siparişe erişim yetkiniz yok.', 403, [], 'FORBIDDEN');
        }

        try {
            $order->stateMachine()->transitionTo('cancelled', $request->user()->id, 'Kullanıcı tarafından iptal edildi.');
        } catch (InvalidOrderTransitionException $e) {
            return $this->error($e->getMessage(), 422, [], 'INVALID_TRANSITION');
        }

        return $this->success(new OrderResource($order->fresh()));
    }
}
