<?php

namespace App\Data;

class Product implements \JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public float $price,
    ) {
    }

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
