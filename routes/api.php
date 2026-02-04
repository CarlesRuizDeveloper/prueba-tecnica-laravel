<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;

Route::get('/categories/{category}/products', [ProductController::class, 'getByCategory']);
Route::get('/products/{product}', [ProductController::class, 'getById']);


