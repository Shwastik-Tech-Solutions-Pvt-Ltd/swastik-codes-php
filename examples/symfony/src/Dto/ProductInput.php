<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class ProductInput
{
    public function __construct(
        #[Assert\NotBlank, Assert\Length(max: 120)]
        public string $name,
        #[Assert\PositiveOrZero]
        public float $price,
        #[Assert\Choice(choices: ['draft', 'live'])]
        public string $status = 'draft',
    ) {
    }
}
