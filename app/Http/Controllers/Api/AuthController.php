<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
        /**
     * Login user and create token with Redis caching
     */
    public function login(LoginRequest $request): JsonResponse
    {
        // Rate limiting key based on IP and email
        $rateLimitKey = 'login:' . $request->ip() . ':' . $request->email;
        
        // Check rate limit (5 attempts per minute)
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            
            throw ValidationException::withMessages([
                'email' => ["Too many login attempts. Please try again in {$seconds} seconds."],
            ]);
        }

        // Find user by email
        $user = User::where('email', $request->email)->first();

        // Validate credentials
        if (!$user || !Hash::check($request->password, $user->password)) {
            // Increment rate limiter on failed attempt
            RateLimiter::hit($rateLimitKey, 60);
            
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // Check if user is active (if you have status field)
        if (isset($user->status) && $user->status !== 'active') {
            throw ValidationException::withMessages([
                'email' => ['Your account has been deactivated. Please contact support.'],
            ]);
        }

        // Clear rate limiter on successful login
        RateLimiter::clear($rateLimitKey);

        // Revoke all previous tokens (optional - enforces single session)
        // $user->tokens()->delete();

        // Create new token with expiration (24 hours)
        $token = $user->createToken(
            'auth_token',
            ['*'],
            now()->addHours(24)
        )->plainTextToken;

        // Cache user data in Redis (TTL: 1 hour)
        $this->cacheUserData($user);

        // Update last login timestamp
        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        // Log successful login (optional, for security audit)
        activity()
            ->causedBy($user)
            ->withProperties(['ip' => $request->ip()])
            ->log('User logged in');

        return response()->json([
            'message' => 'Login successful',
            'user' => $this->formatUserResponse($user),
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => 86400, // 24 hours in seconds
        ], 200);
    }
    /**
     * Logout user (revoke current token and clear cache)
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        // Delete current access token
        $request->user()->currentAccessToken()->delete();

        // Clear user cache
        $this->clearUserCache($user->id);

        // Log logout (optional)
        activity()
            ->causedBy($user)
            ->log('User logged out');

        return response()->json([
            'message' => 'Logged out successfully',
        ], 200);
    }

    /**
     * Logout from all devices (revoke all tokens)
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();

        // Delete all user tokens
        $user->tokens()->delete();

        // Clear user cache
        $this->clearUserCache($user->id);

        return response()->json([
            'message' => 'Logged out from all devices successfully',
        ], 200);
    }

    /**
     * Get authenticated user (from cache if available)
     */
    public function user(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        // Try to get from cache first
        $user = $this->getCachedUser($userId);

        if (!$user) {
            // If not in cache, get from database and cache it
            $user = User::find($userId);
            $this->cacheUserData($user);
        }

        return response()->json([
            'user' => $this->formatUserResponse($user),
            'cached' => Cache::has($this->getUserCacheKey($userId)),
        ], 200);
    }

    /**
     * Refresh token (extend session)
     */
    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();

        // Delete current token
        $request->user()->currentAccessToken()->delete();

        // Create new token
        $token = $user->createToken(
            'auth_token',
            ['*'],
            now()->addHours(24)
        )->plainTextToken;

        // Refresh cache
        $this->cacheUserData($user);

        return response()->json([
            'message' => 'Token refreshed successfully',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => 86400,
        ], 200);
    }

    /**
     * Cache user data in Redis
     */
    private function cacheUserData(User $user): void
    {
        $cacheKey = $this->getUserCacheKey($user->id);
        
        // Cache for 1 hour (3600 seconds)
        Cache::put($cacheKey, [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ?? 'user',
            'status' => $user->status ?? 'active',
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ], 3600);
    }

    /**
     * Get cached user data
     */
    private function getCachedUser(int $userId): ?array
    {
        return Cache::get($this->getUserCacheKey($userId));
    }

    /**
     * Clear user cache
     */
    private function clearUserCache(int $userId): void
    {
        Cache::forget($this->getUserCacheKey($userId));
    }

    /**
     * Generate cache key for user
     */
    private function getUserCacheKey(int $userId): string
    {
        return "user:{$userId}";
    }

    /**
     * Format user response (remove sensitive data)
     */
    private function formatUserResponse($user): array
    {
        if (is_array($user)) {
            return $user;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ?? 'user',
            'status' => $user->status ?? 'active',
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
            'last_login_at' => $user->last_login_at?->toIso8601String() ?? null,
        ];
    }
}
