<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Attribute;

/**
 * Describes a route where the code cannot. Put it on a controller method, an
 * invokable controller class, or a closure. It does nothing at request time.
 *
 *     #[Doc(summary: 'Create a product', body: ProductInput::class, responses: [201 => Product::class])]
 *     public function store(Request $request) { ... }
 *
 *     #[Doc(hidden: true)]
 *     public function internalStats() { ... }
 *
 * `body` and the `responses` values are a class name (its public properties become
 * the schema), `[Product::class]` or `'Product[]'` for a list, or an example value
 * (`['name' => 'Mug', 'price' => 4.5]`). A response may also be
 * `['description' => 'Created', 'body' => ...]`.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION | \Attribute::TARGET_CLASS)]
final class Doc
{
    /**
     * @param array<string, mixed>|null $query   query parameters: name → example value, or ['type' => ..., 'required' => ..., 'description' => ...]
     * @param array<string, mixed>|null $headers header parameters, the same way
     * @param array<string, mixed>|null $params  path parameters, the same way
     * @param array<int|string, mixed>|null $responses status code → class name, list, example or ['description' => ..., 'body' => ...]
     * @param string|false|null $auth 'bearer', 'basic', 'apiKey:header:X-Api-Key', or false / 'none' for a public route
     */
    public function __construct(
        public ?string $summary = null,
        public ?string $description = null,
        public ?string $tag = null,
        public ?bool $deprecated = null,
        public bool $hidden = false,
        public ?array $query = null,
        public ?array $headers = null,
        public ?array $params = null,
        public mixed $body = null,
        public ?string $bodyType = null,
        public ?array $responses = null,
        public string|false|null $auth = null,
    ) {
    }

    /** @return array<string, mixed> the non-empty fields, as describe() takes them */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn ($v) => $v !== null);
    }
}
