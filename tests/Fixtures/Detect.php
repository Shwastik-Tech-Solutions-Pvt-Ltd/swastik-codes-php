<?php

declare(strict_types=1);

// Example Store app code used by DetectTest: controllers, middleware and models
// written the way apps write them. Read by reflection and from this file's text.

namespace SwastikCodes\Tests\Fixtures\Detect;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}

/**
 * @property string $name
 * @property float $price
 * @property \DateTimeImmutable $released_at
 */
class Product extends Model
{
    protected $fillable = ['name', 'price', 'sku'];
    protected $hidden = ['cost'];
    protected $casts = ['price' => 'float', 'in_stock' => 'boolean', 'status' => OrderStatus::class];
}

/** @mixin Product */
class ProductResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'price' => $this->price,
            'stock' => (int) $this->stock,
            'released' => $this->released_at->toIso8601String(),
            'links' => ['self' => '/products/1'],
        ];
    }
}

final class ProductController
{
    public function index(Request $request)
    {
        $page = $request->integer('page', 1);
        $q = $request->query('q');
        $tenant = $request->header('X-Tenant-Id');

        return ProductResource::collection(Product::all());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'price' => ['required', 'numeric', 'min:0'],
            'status' => ['required', new Enum(OrderStatus::class)],
            'colour' => ['nullable', Rule::in(['red', 'blue'])],
            'photo' => 'nullable|image|max:2048',
            'tags.*' => 'string',
        ]);

        return response()->json(new ProductResource(new Product($data)), 201);
    }

    public function show(int $id): ProductResource
    {
        return new ProductResource(Product::findOrFail($id));
    }

    public function update(Request $request, int $id)
    {
        $name = $request->input('name');
        if (!$name) {
            abort(400, 'name is required');
        }
        $avatar = $request->file('avatar');

        return response()->noContent();
    }

    public function destroy(int $id)
    {
        return response()->noContent();
    }

    public function login(Request $request)
    {
        $token = $request->bearerToken();

        return ['token' => 'example'];
    }
}

final class SymfonyProductController
{
    public function list(SymfonyRequest $request): JsonResponse
    {
        $limit = $request->query->getInt('limit', 20);
        $store = $request->headers->get('X-Store-Id');

        return new JsonResponse([]);
    }

    #[IsGranted('ROLE_USER')]
    public function create(SymfonyRequest $request): JsonResponse
    {
        $name = $request->getPayload()->get('name');
        $file = $request->files->get('image');

        return new JsonResponse(['name' => $name], Response::HTTP_CREATED);
    }

    #[IsGranted('PUBLIC_ACCESS')]
    public function ping(): Response
    {
        return new Response('ok');
    }

    public function admin(): Response
    {
        return new Response('ok');
    }
}

final class Psr7ProductController
{
    public function search(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $sort = $request->getQueryParams()['sort'] ?? 'name';

        return $response;
    }

    public function upload(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $title = $request->getParsedBody()['title'] ?? '';
        $doc = $request->getUploadedFiles()['document'] ?? null;

        return $response->withStatus(201);
    }

    public function me(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $response;
    }
}

/** Reads an X-Api-Key header: an API key, whatever its name. */
final class CheckPartner
{
    public function handle(Request $request, \Closure $next): mixed
    {
        if ($request->header('X-Api-Key') !== 'example') {
            abort(401);
        }

        return $next($request);
    }
}

/** Named like sign-in. */
final class EnsureUserIsSubscribed
{
    public function handle(Request $request, \Closure $next): mixed
    {
        return $next($request);
    }
}

/** Turns requests away with 403: a guard. */
final class OnlyStaff
{
    public function handle(Request $request, \Closure $next): mixed
    {
        if (!$request->user()?->is_staff) {
            abort(403);
        }

        return $next($request);
    }
}

final class AddRequestId
{
    public function handle(Request $request, \Closure $next): mixed
    {
        return $next($request);
    }
}

/** PSR-15 middleware reading the Authorization header. */
final class TokenMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');

        return $handler->handle($request);
    }
}

/** A Symfony custom authenticator reading an API key header. */
final class ApiKeyAuthenticator
{
    public function supports(SymfonyRequest $request): ?bool
    {
        return $request->headers->has('X-API-KEY');
    }
}

function requireAuth(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
{
    return $handler->handle($request);
}

function listOrders(): array
{
    $status = $_GET['status'] ?? 'pending';
    $key = $_SERVER['HTTP_X_API_KEY'] ?? '';

    return [];
}
