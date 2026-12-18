<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Saat user belum login, arahkan ke halaman login Portal SSO
     * (bukan ke halaman login lokal aplikasi ini), dengan membawa
     * kode aplikasi ini supaya Portal tahu harus redirect balik
     * ke mana setelah user berhasil login.
     */
    protected function redirectTo(Request $request): ?string
    {
        if ($request->expectsJson()) {
            return null;
        }

        $portalUrl = rtrim(env('SSO_PORTAL_URL', ''), '/');
        $appCode = env('SSO_APP_CODE');

        if ($portalUrl && $appCode) {
            return $portalUrl . '/login?app=' . urlencode($appCode);
        }

        // fallback jika env belum lengkap, biar tidak error 500
        return route('login');
    }
}
