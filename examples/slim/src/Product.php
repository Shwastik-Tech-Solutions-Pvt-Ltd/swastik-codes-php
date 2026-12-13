<?php

declare(strict_types=1);

namespace Example\Store;

final class Product
{
    public function __construct(
        public int $id,
        public string $name,
        public float $price,
    ) {
    }
}
