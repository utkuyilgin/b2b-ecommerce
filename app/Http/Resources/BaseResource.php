<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class BaseResource extends JsonResource
{
    public function with(Request $request): array
    {
        return [
            'meta' => [
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'timestamp'      => now()->toIso8601String(),
            ],
        ];
    }
}
