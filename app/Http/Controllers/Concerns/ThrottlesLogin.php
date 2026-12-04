<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Password-guessing guard: 5 attempts per minute per submitted login + IP. A correct password clears it.
 */
trait ThrottlesLogin
{
    private function loginThrottleKey(Request $request, string $login): string
    {
        return 'login:'.sha1(mb_strtolower($login).'|'.$request->ip());
    }

    /** Counts this attempt (atomically, before the password check) and returns the 429 once over the limit. */
    private function throttledLogin(string $key): ?JsonResponse
    {
        if (RateLimiter::hit($key) <= 5) {
            return null;
        }

        $seconds = max(1, RateLimiter::availableIn($key));

        return response()->json([
            'status' => false,
            'code' => 'rate_limited',
            'message' => "Bạn đã thử đăng nhập quá nhiều lần. Vui lòng thử lại sau {$seconds} giây.",
            'result' => ['retry_after' => $seconds],
        ], 429);
    }
}
