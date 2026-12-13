<?php

namespace App\Dto;

final class Product
{
    public function __construct(
        public int $id,
        public string $name,
        public float $price,
    ) {
    }
}
