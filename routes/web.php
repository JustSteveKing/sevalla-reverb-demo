<?php

use App\Events\TestBroadcast;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/broadcast-test', function () {
    TestBroadcast::dispatch('Hello from Reverb at ' . now()->toDateTimeString());

    return response()->json(['status' => 'Event dispatched']);
});