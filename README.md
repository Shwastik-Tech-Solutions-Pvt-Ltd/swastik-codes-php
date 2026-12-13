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
`int` types, Laravel FormRequest rules, Symfony DTOs, and the class a method returns
(or `@return list<Product>`). The rest is in the next two sections.

## What each request takes

Declared fields first, then what the handler's code says (read from the file PHP
loaded it from, comments left out, nothing executed; `'infer_request' => false` turns
the reading off):

- **Laravel**: FormRequest `rules()`; inline `$request->validate([...])` and
  `Validator::make($request->all(), [...])` (string and array rules, `Rule::in()`,
  `new Enum(...)`, `File::image()`, `Password::min()`; closures are skipped); `$request->input('q')`,
  `->query()`, `->integer('page', 1)` (type and default), `->file('photo')`,
  `->header('X-Tenant-Id')`, `->has()`; `if (!$name) abort(400)` makes a field required.
  Rules `file`, `image`, `mimes` give `multipart/form-data` with binary fields.
- **Symfony**: `#[MapRequestPayload]` and `#[MapQueryString]` DTOs with their Validator
  constraints, `#[MapQueryParameter]`, `#[MapUploadedFile]`, `UploadedFile` arguments;
  `$request->query->getInt('limit', 20)`, `->getPayload()->get()`, `->headers->get()`, `->files->get()`.
- **Slim, PSR-15, plain**: `getQueryParams()['q']`, `getParsedBody()['name']`,
  `getUploadedFiles()['photo']`, `getHeaderLine('X-Tenant-Id')`, `$_GET`, `$_POST`, `$_FILES`.

Responses: the returned class, Eloquent models and `JsonResource` (`toArray()` fields typed from
`$casts`, `@property` docblocks and `(int)` casts; `ProductResource::collection()` wrapped in `data`),
and the statuses the code answers (`response()->json(..., 201)`, `abort(404)`, `findOrFail`,
`withStatus(201)`, `Response::HTTP_CREATED`; 422 after validation).

## Sign-in

Detected per route and added to the document as `security`: nothing here changes how
your app answers. `'detect_auth' => false` turns it off; a list adds your own names or
`/regex/` patterns (`'detect_auth' => ['mustBeStaff', '/^Check/']`).

- **Laravel**: `auth`, `auth:sanctum`, `auth:api` (Passport), `can:`, `abilities`, `scopes`,
  `jwt.auth`, `verified` → bearer; `auth.basic` → HTTP Basic. Aliases and middleware groups
  are resolved, `withoutMiddleware()` is honoured, `guest` keeps a route public. A middleware
  class named like sign-in (`RequireAuth`, `VerifyToken`...) or whose `handle()` reads the
  Authorization header, an `X-...-Key` header or aborts with 401/403 counts too.
- **Symfony**: `#[IsGranted]` (`PUBLIC_ACCESS` keeps it public), `access_control` rules, and
  the firewall in front of the route (`http_basic` → Basic, `access_token`/`jwt` → bearer, a
  custom authenticator reading an `X-...-Key` header → that API key, `security: false` → public).
- **Slim, PSR-15**: middleware on the app, a group or the route (class, object, closure
  or function), by name or by what its code reads.
- **Plain**: a `middleware` entry per route, or the handler's own code.

A key header gives an API key with that header, Basic gives HTTP Basic, the rest a bearer
token. Login, register and token routes stay public. `auth` (every route) turns detection off.

Limits: detection reads names and source text, so a guard hidden behind a name that says
nothing and code that reads no header is not found (add its name to `detect_auth`, or use
`#[Doc(auth: ...)]`). Only files PHP loaded from disk are read, up to 1 MB each.
Requests read through helper methods or services are not followed.

Other options: `title`, `version`, `description`, `auth` (every route: `bearer`,
`basic`, `apiKey:header:X-Api-Key`), `detect_auth`, `infer_request`, `csp` (false: no Content-Security-Policy header),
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
