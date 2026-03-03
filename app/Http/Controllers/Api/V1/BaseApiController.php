<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;

abstract class BaseApiController extends Controller
{
    protected function success(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'meta' => [
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'timestamp'      => now()->toIso8601String(),
            ],
        ], $status);
    }

    protected function paginated(LengthAwarePaginator $paginator, string $resource): JsonResponse
    {
        return response()->json([
            'data' => $resource::collection($paginator),
            'meta' => [
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'timestamp'      => now()->toIso8601String(),
                'pagination'     => [
                    'total'        => $paginator->total(),
                    'per_page'     => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page'    => $paginator->lastPage(),
                ],
            ],
        ]);
    }

    protected function created(mixed $data): JsonResponse
    {
        return $this->success($data, 201);
    }

    protected function noContent(): JsonResponse
    {
        return response()->json(null, 204);
    }

    protected function error(string $message, int $status, array $errors = [], ?string $code = null): JsonResponse
    {
        return response()->json([
            'error' => [
                'code'    => $code ?? 'ERROR',
                'message' => $message,
                'details' => $errors,
            ],
            'meta' => [
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'timestamp'      => now()->toIso8601String(),
            ],
        ], $status);
    }
}
