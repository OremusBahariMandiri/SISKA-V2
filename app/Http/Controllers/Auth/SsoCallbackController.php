<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SsoCallbackController extends Controller
{
    /**
     * Menerima redirect dari Portal SSO (Oremus SSO), memverifikasi
     * tanda tangan (HMAC) payload, lalu login-kan user secara otomatis
     * tanpa perlu mengisi NRK/password lagi di aplikasi ini.
     *
     * Catatan: halaman login lokal aplikasi ini sudah dinonaktifkan
     * (selalu redirect ke Portal), jadi kalau ada error di sini kita
     * tidak bisa lagi redirect ke route('login') untuk menampilkan
     * pesan error (karena itu akan langsung melempar keluar lagi tanpa
     * sempat menampilkan apapun). Makanya error ditampilkan langsung
     * di sini dengan abort().
     */
    public function callback(Request $request)
    {
        $data = $request->query('data');
        $signature = $request->query('sig');

        if (! $data || ! $signature) {
            abort(400, 'Permintaan SSO tidak valid (parameter tidak lengkap).');
        }

        $secret = (string) env('SSO_SECRET');

        if (! $secret) {
            Log::error('SSO_SECRET belum diset di .env aplikasi ini.');
            abort(500, 'Konfigurasi SSO aplikasi ini belum lengkap. Hubungi administrator.');
        }

        // 1. Verifikasi tanda tangan — pastikan payload benar-benar berasal
        //    dari Portal SSO dan tidak diubah di tengah jalan.
        $expectedSignature = hash_hmac('sha256', $data, $secret);

        if (! hash_equals($expectedSignature, (string) $signature)) {
            Log::warning('SSO callback: signature tidak valid.', ['ip' => $request->ip()]);
            abort(403, 'Tanda tangan SSO tidak valid.');
        }

        // 2. Decode payload
        $payload = json_decode(base64_decode($data), true);

        if (! is_array($payload) || empty($payload['nrk']) || empty($payload['exp']) || empty($payload['jti'])) {
            abort(400, 'Payload SSO tidak lengkap.');
        }

        // 3. Cek kedaluwarsa (payload hanya berlaku ~2 menit dari Portal)
        if (now()->timestamp > $payload['exp']) {
            abort(419, 'Link SSO sudah kedaluwarsa, silakan buka aplikasi lagi dari Portal.');
        }

        // 4. Cegah replay attack — jti (nonce) hanya boleh dipakai sekali
        $cacheKey = 'sso_jti_' . $payload['jti'];
        if (Cache::has($cacheKey)) {
            Log::warning('SSO callback: percobaan replay terdeteksi.', ['jti' => $payload['jti']]);
            abort(409, 'Link SSO ini sudah pernah dipakai. Silakan buka aplikasi lagi dari Portal.');
        }
        Cache::put($cacheKey, true, now()->addMinutes(5));

        // 5. Cari user berdasarkan NRK (kolom nik_kry di tabel 001_dm_users)
        $user = User::where('nik_kry', $payload['nrk'])->first();

        if (! $user) {
            Log::warning('SSO callback: NRK tidak ditemukan di SISKA-V2.', ['nrk' => $payload['nrk']]);
            abort(403, 'NRK Anda belum terdaftar di aplikasi ini.');
        }

        // 6. Login-kan user, tanpa perlu password
        Auth::login($user, false);
        $request->session()->regenerate();

        return redirect()->intended('/home');
    }
}
