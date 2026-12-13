<?php

// Swastik Codes Docs (swastik-codes/docs): API documentation at {prefix}/docs and a
// request collection at {prefix}/collection, built from your routes.
// The look of the pages (palette, pages, links, groups) lives in swastik-codes.json.

return [
    // false turns the pages off (for example in production: SWASTIK_CODES_ENABLED=false).
    'enabled' => env('SWASTIK_CODES_ENABLED', true),

    // Where the pages live: '/swc' gives /swc/docs; '/' gives /docs.
    'prefix' => env('SWASTIK_CODES_PREFIX', '/swc'),

    // Your own OpenAPI document instead of the one built from your routes:
    // a JSON file (read again when it changes) ...
    'spec_file' => null,
    // ... or directories for zircote/swagger-php to scan for #[OA\...] attributes.
    // (An l5-swagger document in storage/api-docs is used without any setting.)
    'scan' => null,

    // swastik-codes.json: null reads it from the project root when it is there; false: none.
    'config' => null,

    // info for the document built from your routes (default title: APP_NAME).
    'title' => env('SWASTIK_CODES_TITLE'),
    'version' => null,
    'description' => null,

    // Sign-in for every route: 'bearer', 'basic' or 'apiKey:header:X-Api-Key' (turns detection off).
    // Left out, routes behind auth / auth:sanctum / auth.basic middleware get it on their own.
    'auth' => null,

    // Find the sign-in in front of each route (auth, auth:sanctum, can:, jwt.auth, middleware
    // named like sign-in or reading the Authorization / an X-...-Key header): true, false, or a
    // list of extra middleware aliases, class names or '/regex/' patterns.
    'detect_auth' => true,

    // Read each controller method for the fields it reads ($request->input('q'), ->file('photo')),
    // inline $request->validate([...]) rules and the statuses it answers. false turns it off.
    'infer_request' => true,

    // What the code cannot tell, by "METHOD /path" (or #[Doc(...)] on the controller method):
    // 'POST /products' => ['summary' => 'Create a product', 'body' => App\Data\ProductInput::class, 'responses' => [201 => App\Data\Product::class]],
    // 'GET /internal'  => ['hidden' => true],
    'operations' => [],

    // false leaves out the Content-Security-Policy header on the pages.
    'csp' => true,
];
