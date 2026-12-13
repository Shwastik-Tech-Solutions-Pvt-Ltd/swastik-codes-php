<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Psr15;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SwastikCodes\Docs;

/**
 * PSR-15 middleware: answers the pages' requests and passes every other one on.
 * Works with any PSR-7/PSR-17 implementation (Slim, Mezzio, Laminas, Nyholm, Guzzle).
 *
 *     $app->pipe(new SwastikCodesMiddleware(['spec_file' => 'openapi.json'], $responseFactory));
 */
final class SwastikCodesMiddleware implements MiddlewareInterface
{
    private Docs $docs;

    /** @param Docs|array<string, mixed> $docs the pages, or their options */
    public function __construct(
        Docs|array $docs,
        private ResponseFactoryInterface $responses,
        private ?StreamFactoryInterface $streams = null,
        private string $basePath = '',
    ) {
        $this->docs = $docs instanceof Docs ? $docs : new Docs($docs);
        $this->basePath = rtrim($basePath, '/');
    }

    public function docs(): Docs
    {
        return $this->docs;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $url = $path;
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath)) {
            $path = substr($path, strlen($this->basePath)) ?: '/';
        }
        $r = $this->docs->handle($request->getMethod(), rawurldecode($path), $request->getHeaders(), $url);
        if ($r === null) {
            return $handler->handle($request);
        }

        return self::toPsr($r, $this->responses, $this->streams);
    }

    public static function toPsr(Docs\Response $r, ResponseFactoryInterface $responses, ?StreamFactoryInterface $streams = null): ResponseInterface
    {
        $res = $responses->createResponse($r->status);
        foreach ($r->headers as $k => $v) {
            $res = $res->withHeader(Docs\Response::headerCase($k), $v);
        }
        if ($r->body !== null) {
            if ($streams !== null) {
                $res = $res->withBody($streams->createStream($r->body));
            } else {
                $res->getBody()->write($r->body);
            }
        }

        return $res;
    }
}
