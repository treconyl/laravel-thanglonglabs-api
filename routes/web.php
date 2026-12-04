<?php

use App\Http\Controllers\PublicBuilderController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('login', function (Request $request) {
    return response()->json([
        'status' => false,
        'message' => 'Không có quyền truy cập',
    ], 401);
})->name('login');

Route::get('api/builder/{slug}', [PublicBuilderController::class, 'showBySlug']);
