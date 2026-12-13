<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Laravel;

use Illuminate\Http\Request;
use SwastikCodes\Docs;
use SwastikCodes\Docs\HttpFoundation;

/** Global middleware: answers the pages' requests, passes every other one on. */
final class ServeDocs
{
    public function __construct(private Docs $docs)
    {
    }

    public function handle(Request $request, \Closure $next): mixed
    {
        $r = HttpFoundation::handle($this->docs, $request);

        return $r === null ? $next($request) : HttpFoundation::toResponse($r);
    }
}
