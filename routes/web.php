<?php

use App\Http\Controllers\Feed\ShowFeedController;
use Illuminate\Support\Facades\Route;

Route::get('/feeds/{token}', ShowFeedController::class)->where('token', '[a-f0-9]{64}');

Route::get('/', function () {
    return view('welcome');
});
