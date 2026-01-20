<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/status', function () {
    return response()->json(['status' => 'API is running']);
});

// Add route to test Redis connection
Route::get('/test-redis', function () {
    try {
        // Test 1: Cache
        Cache::put('test_key', 'Redis is working!', 60);
        $value = Cache::get('test_key');
        
        // Test 2: Direct Redis connection
        Redis::set('direct_test', 'Direct connection works!');
        $directValue = Redis::get('direct_test');
        
        // Test 3: Check Redis info
        $ping = Redis::ping();
        
        return response()->json([
            'status' => 'success',
            'cache_test' => $value,
            'direct_test' => $directValue,
            'ping' => $ping,
            'message' => 'Redis is working correctly!'
        ]);
        
    } catch (\Exception $e) {
        return response()->json([
            'status' => 'error',
            'message' => $e->getMessage()
        ], 500);
    }
});
