<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jalankan request sebagai tamu, apa pun akun yang sedang login di peramban.
 *
 * Halaman scan publik sudah tahu sekolah atau programnya dari token di URL.
 * Kalau peramban perangkat scan kebetulan login (atau menyimpan cookie "ingat
 * saya"), `SetCurrentSchool` dan global scope `school` mengunci pencarian ke
 * sekolah akun itu, sehingga semua kartu sekolah pemilik halaman ditolak
 * "tidak dikenali"; akun yang wajib ganti sandi bahkan membuat scan dialihkan.
 * Itu yang terjadi di gerbang yang dibuka dari Chrome milik operator.
 *
 * Guard bawaan diganti ke `tanpa-akun`, yang selalu mengembalikan null. Sesi
 * login tidak disentuh: membuka halaman lain di tab sebelah tetap login.
 */
class TanpaAkun
{
    public function handle(Request $request, Closure $next): Response
    {
        $guardAsal = Auth::getDefaultDriver();
        Auth::shouldUse('tanpa-akun');

        // Dikembalikan setelahnya supaya guard tamu tidak terbawa ke request
        // lain yang dilayani proses yang sama (tes, worker berumur panjang).
        try {
            return $next($request);
        } finally {
            Auth::shouldUse($guardAsal);
        }
    }
}
