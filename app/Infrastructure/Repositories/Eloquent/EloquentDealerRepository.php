<?php

namespace App\Infrastructure\Repositories\Eloquent;

use App\Domain\Dealer\Models\Dealer;
use App\Infrastructure\Repositories\Contracts\DealerRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class EloquentDealerRepository implements DealerRepositoryInterface
{
    public function findOrFail(int $id): Dealer
    {
        return Dealer::findOrFail($id);
    }

    public function findByTaxNumber(string $taxNumber): ?Dealer
    {
        return Dealer::where('tax_number', $taxNumber)->first();
    }

    public function create(array $data): Dealer
    {
        return Dealer::create($data);
    }

    public function update(Dealer $dealer, array $data): bool
    {
        return $dealer->update($data);
    }

    public function all(): Collection
    {
        return Dealer::all();
    }
}
