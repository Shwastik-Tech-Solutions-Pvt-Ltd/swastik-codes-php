<?php

declare(strict_types=1);

namespace Example\Store;

final class ProductInput
{
    public string $name;
    public float $price;
    public ?string $description = null;
}
