<?php

namespace App\DTOs\Product;

readonly class ProductFilterDTO
{
    public function __construct(
        public ?int    $categoryId = null,
        public ?string $status     = 'active',
        public ?string $search     = null,
        public ?float  $minPrice   = null,
        public ?float  $maxPrice   = null,
        public int     $perPage    = 15,
        public string  $sortBy     = 'created_at',
        public string  $sortDir    = 'desc',
    ) {}
}
