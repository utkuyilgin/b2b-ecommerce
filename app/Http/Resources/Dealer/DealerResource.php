<?php

namespace App\Http\Resources\Dealer;

use App\Http\Resources\BaseResource;
use Illuminate\Http\Request;

class DealerResource extends BaseResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'tax_number'       => $this->tax_number,
            'credit_limit'     => $this->credit_limit,
            'used_credit'      => $this->used_credit,
            'available_credit' => $this->availableCredit(),
            'price_group'      => $this->price_group,
            'status'           => $this->status,
        ];
    }
}
