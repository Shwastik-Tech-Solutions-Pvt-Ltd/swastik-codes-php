# Swastik Codes Docs for PHP

API documentation at `/swc/docs` and a request collection at `/swc/collection`,
served by your own PHP app. With no OpenAPI document it reads your routes and
builds one; with swagger-php, l5-swagger, NelmioApiDocBundle or a file it uses yours.

PHP 8.1 or newer. No dependencies: the framework integrations use the framework
you already have.

| Framework | Versions tested | Routes read from |
| --- | --- | --- |
| Laravel | 12, 13 | the router: controller names, FormRequest rules, typed parameters, `auth` middleware |
| Symfony | 6.4, 7.4 (HttpFoundation 8.x) | the RouteCollection: controllers, `#[MapRequestPayload]` / `#[MapQueryString]` DTOs, requirements, `#[IsGranted]` |
| Slim | 4 | the RouteCollector |
| Any PSR-15 stack | | `routes` option, or your document |
| Plain PHP | | `routes` option, or your document |

```bash
composer require swastik-codes/docs
```

## Quick start

**Laravel**: nothing to write. The service provider is discovered; open `/swc/docs`.

```bash
composer require swastik-codes/docs
php artisan serve                 # http://127.0.0.1:8000/swc/docs
```

**Symfony**: register the bundle in `config/bundles.php`:

```php
SwastikCodes\Docs\Symfony\SwastikCodesBundle::class => ['all' => true],
```

**Slim 4**:

```php
$app = AppFactory::create();
$app->get('/products/{id}', [ProductController::class, 'getProduct']);
SwastikCodes\Docs\Slim\SwastikCodes::mount($app);   // routes added later are listed too
```

**PSR-15** (Mezzio, Laminas, any PSR-7/17 stack):

```php
$app->pipe(new SwastikCodes\Docs\Psr15\SwastikCodesMiddleware(
    ['spec_file' => __DIR__ . '/openapi.json'],      // or 'routes' => [...]
    $responseFactory,                                // any PSR-17 ResponseFactoryInterface
));
```

**Plain PHP**, at the top of `index.php`:

```php
if (SwastikCodes\Docs::serve(['routes' => [
    ['GET', '/products', 'listProducts'],            // a handler: function name, [Class::class, 'method'], 'Class::method', closure
    ['GET', '/products/{id}', [ProductController::class, 'getProduct']],
]])) {
    return;
}
```

## Changing the prefix

`/swc` by default; `/` serves `/docs`, `/collection`, `/openapi.json`.

| | |
| --- | --- |
| Laravel | `SWASTIK_CODES_PREFIX=/api-docs`, or `prefix` in `config/swastik-codes.php` (`php artisan vendor:publish --tag=swastik-codes-config`) |
| Symfony | `swastik_codes: { prefix: /api-docs }` in `config/packages/swastik_codes.yaml` |
| Slim, PSR-15, plain | `'prefix' => '/api-docs'` |

## Your own OpenAPI document

Used as it is, with `swastik-codes.json` applied.

- **l5-swagger** (Laravel): the generated `storage/api-docs/api-docs.json` is used on its own.
- **NelmioApiDocBundle** (Symfony): its `default` area is used on its own (`use_nelmio: false` turns that off).
- **swagger-php**: `'scan' => [__DIR__ . '/src']` (Laravel and Symfony config: `scan`).
- **A file**: `'spec_file' => 'openapi.json'`, read again when it changes. `openapi.json` in
  the project root is used when no routes are found.
- **A value**: `'spec' => $array`, a JSON string, an object with `toJson()`, or a closure returning one.

## swastik-codes.json

`swastik-codes.json` in the project root is read (again when it changes) and merged
into the document: title, servers, tags and groups, hidden operations, extra pages,
links, code languages and a built-in palette. The same file the npm, pip and Go
packages read; `schema.json` in this package gives your editor autocomplete.

```json
{
  "$schema": "vendor/swastik-codes/docs/schema.json",
  "title": "Example Store API",
  "theme": { "palette": "ocean", "mode": "dark" },
  "hide": ["/internal/*"],
  "operations": { "GET /products": { "summary": "List the products" } }
}
```

The Swastik Codes logo, credit and "Run in Swastik Codes" button are part of the
pages: keys that try to change them (`logo`, `branding`, `footer`, ...) are ignored
with a warning. Colours come from the built-in palettes only.

## Describing what the code cannot tell

`#[Doc]` on a controller method, an invokable class or a closure:

```php
use SwastikCodes\Docs\Attribute\Doc;

#[Doc(summary: 'Create a product', body: ProductInput::class, responses: [201 => Product::class, 422 => ['description' => 'Invalid']])]
public function store(Request $request) { ... }

#[Doc(hidden: true)]                    // not listed
public function internalStats() { ... }

#[Doc(query: ['page' => 1, 'q' => ['type' => 'string', 'required' => true]], auth: 'bearer')]
public function search() { ... }
```

`body` and `responses` take a class (its public and promoted properties, with their
types, `@var` docblocks and Symfony Validator constraints, become the schema),
`[Product::class]` or `'Product[]'` for a list, or an example value. Or the same keys
by route in the `operations` option: `'POST /products' => ['body' => ProductInput::class]`.

Read without help: the handler's name as the summary (`listProducts` → "List
products"; Laravel's `index`/`show`/`store`/`update`/`destroy` → "List products",
"Get product", ...), the first path segment as the tag, path parameters and their
`int` types, Laravel FormRequest rules, Symfony DTOs, the class a method returns
(or `@return list<Product>`), and `auth` / `auth.basic` / `#[IsGranted]` sign-in.
Not read: `$request->validate([...])` inside a method body (use a FormRequest or `#[Doc]`).

Other options: `title`, `version`, `description`, `auth` (every route: `bearer`,
`basic`, `apiKey:header:X-Api-Key`), `csp` (false: no Content-Security-Policy header),
`config` (a path, an array, or false).

## Develop

Toolchains in Docker (from `packages/docs/php`):

```bash
docker run --rm -v swc-composer:/tmp/cache -e COMPOSER_CACHE_DIR=/tmp/cache -v $PWD:/app -w /app composer:2 update
docker run --rm -v $PWD:/app -w /app php:8.4-cli php vendor/bin/phpunit
# HTTP behaviour shared with every package: run an example (examples/*), then
node ../test/http.test.mjs http://127.0.0.1:8431 --op "GET /products/{id}" --absent "GET /internal"
```

`tests/data/fixtures*.json` are copies of `packages/docs/test/fixtures*.json`: the
merge must give the npm package's output byte for byte. UI files in `assets/` come
from `node packages/docs/ui/build.mjs`: never edit them.
