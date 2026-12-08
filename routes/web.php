<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// No web homepage: this application is an API backend. Every web URL,
// including /, renders the branded 404 page (resources/views/errors/404.blade.php).
// The API landing page is GET /api (routes/api.php).
