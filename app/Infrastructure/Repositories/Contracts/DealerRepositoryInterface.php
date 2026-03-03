<?php

namespace App\Infrastructure\Repositories\Contracts;

use App\Domain\Dealer\Models\Dealer;

interface DealerRepositoryInterface
{
    public function findOrFail(int $id): Dealer;
    public function findByTaxNumber(string $taxNumber): ?Dealer;
    public function create(array $data): Dealer;
    public function update(Dealer $dealer, array $data): bool;
    public function all(): \Illuminate\Database\Eloquent\Collection;
}
