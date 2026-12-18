<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    /**
     * Halaman login lokal dinonaktifkan — aplikasi ini sekarang full SSO
     * lewat Portal Oremus Group. Siapapun yang mampir ke /login langsung
     * dilempar ke halaman login Portal.
     */
    public function showLoginForm()
    {
        return redirect()->away($this->portalLoginUrl());
    }

    /**
     * Jaga-jaga kalau ada yang masih submit form lama / bookmark lama
     * yang POST ke /login — tetap lempar ke Portal, jangan proses
     * login manual lagi.
     */
    public function login(Request $request)
    {
        return redirect()->away($this->portalLoginUrl());
    }

    /**
     * Destroy an authenticated session.
     */
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->away($this->portalLoginUrl());
    }

    private function portalLoginUrl(): string
    {
        $portalUrl = rtrim(env('SSO_PORTAL_URL', ''), '/');
        $appCode = env('SSO_APP_CODE');

        if ($portalUrl && $appCode) {
            return $portalUrl . '/login?app=' . urlencode($appCode);
        }

        // fallback kalau env belum lengkap, biar tidak error 500
        return '/login';
    }
}
