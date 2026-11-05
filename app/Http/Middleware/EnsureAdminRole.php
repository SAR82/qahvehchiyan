<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * محدود کردن مسیرهای ادمین به نقش‌های مشخص: ->middleware('admin.role:super_admin')
 * (guard ادمین؛ نقش‌ها: super_admin و support)
 */
class EnsureAdminRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $admin = $request->user('admin');

        if (! $admin || ! in_array($admin->role, $roles, true)) {
            return response()->json([
                'message' => 'این عملیات فقط برای مدیر ارشد مجاز است.',
            ], 403);
        }

        return $next($request);
    }
}