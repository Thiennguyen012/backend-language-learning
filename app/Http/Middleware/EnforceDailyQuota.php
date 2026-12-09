<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hạn mức theo ngày cho từng người dùng (cơ chế 5).
 *
 * Dùng: ->middleware('quota:pronunciation'). Hạn mức lấy từ config/quota.php.
 * Chỉ tính lượt khi request thành công và không phải request gửi lại (idempotent replay),
 * để việc gửi lại do lỗi mạng không làm người dùng mất lượt.
 */
class EnforceDailyQuota
{
    public function handle(Request $request, Closure $next, string $type): Response
    {
        $limit = (int) config("quota.daily.{$type}", 0);
        $user = $request->user();

        if ($limit <= 0 || ! $user) {
            return $next($request);
        }

        $key = "quota:{$type}:{$user->getAuthIdentifier()}:".now()->toDateString();
        $resetAt = now()->endOfDay();
        $retryAfter = (int) ceil(now()->diffInSeconds($resetAt, true));
        $used = (int) Cache::get($key, 0);

        if ($used >= $limit) {
            return response()->json([
                'status_code' => Response::HTTP_TOO_MANY_REQUESTS,
                'message' => 'Daily quota exceeded.',
                'data' => [
                    'quota' => $type,
                    'limit' => $limit,
                    'used' => $used,
                    'reset_at' => $resetAt->toIso8601String(),
                ],
            ], Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => $retryAfter,
                'X-Quota-Limit' => $limit,
                'X-Quota-Remaining' => 0,
            ]);
        }

        $response = $next($request);

        if ($response->isSuccessful() && $response->headers->get('X-Idempotent-Replay') !== 'true') {
            Cache::add($key, 0, $retryAfter + 60);
            $used = (int) Cache::increment($key);
        }

        $response->headers->set('X-Quota-Limit', (string) $limit);
        $response->headers->set('X-Quota-Remaining', (string) max(0, $limit - $used));

        return $response;
    }
}
