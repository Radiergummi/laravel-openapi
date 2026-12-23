<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// An application may declare routes here; the framework includes this file from the same class
// that declares the health route.
Route::get('/channel-closure', static fn(): array => []);
