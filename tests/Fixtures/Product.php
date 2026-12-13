<?php

declare(strict_types=1);

namespace SwastikCodes\Tests\Fixtures;

enum Status: string
{
    case Draft = 'draft';
    case Live = 'live';
}

final class Product
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public int $id,
        /** The name shown in the shop. */
        public string $name,
        public float $price,
        public Status $status = Status::Draft,
        public array $labels = [],
        public ?\DateTimeImmutable $createdAt = null,
    ) {
    }
}

final class ProductInput
{
    public string $name;
    public ?float $price = null;
    /** @var Product[] */
    public array $related = [];
}
