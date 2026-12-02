<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminSessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->group(function () {
    Route::get('/login', [AdminSessionController::class, 'show']);
    Route::post('/login', [AdminSessionController::class, 'store'])->middleware('throttle:30,1');

    Route::middleware('auth:admin')->group(function () {
        Route::get('/', [AdminController::class, 'show']);
        Route::post('/logout', [AdminSessionController::class, 'destroy']);

        Route::prefix('api')->group(function () {
            Route::get('/users', [AdminController::class, 'users']);
            Route::post('/users', [AdminController::class, 'createUser']);
            Route::patch('/users/{user}', [AdminController::class, 'updateUser'])->whereNumber('user');
            Route::post('/users/import', [AdminController::class, 'import'])->middleware('throttle:10,1');
            Route::get('/users/template', [AdminController::class, 'template']);
            Route::get('/shares', [AdminController::class, 'shares']);
            Route::post('/shares/{share}/revoke', [AdminController::class, 'revoke'])->whereUuid('share');
            Route::get('/activities', [AdminController::class, 'activities']);
        });
    });
});
