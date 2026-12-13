<?php

use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::get('/products', [ProductController::class, 'listProducts']);
Route::get('/products/{id}', [ProductController::class, 'getProduct'])->whereNumber('id');
Route::post('/products', [ProductController::class, 'createProduct']);
Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('auth');
Route::get('/internal', [ProductController::class, 'internalStats']);
Route::get('/health', fn () => 'ok');
