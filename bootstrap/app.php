<?php

use App\Http\Middleware\AuthenticateStudioToken;
use App\Http\Middleware\EnsureAksesGeneral;
use App\Http\Middleware\EnsureBukanPenyelenggara;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureGenerateMassalAktif;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePenyelenggaraFeatureEnabled;
use App\Http\Middleware\EnsurePenyelenggaraUser;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MarkKartuBebasLegacy;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCurrentPenyelenggara;
use App\Http\Middleware\SetCurrentSchool;
use App\Http\Middleware\TanpaAkun;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'password.ganti' => EnsurePasswordChanged::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'super-admin' => EnsureSuperAdmin::class,
            'general' => EnsureAksesGeneral::class,
            'feature' => EnsureFeatureEnabled::class,
            'generate-massal' => EnsureGenerateMassalAktif::class,
            'penyelenggara' => EnsurePenyelenggaraUser::class,
            'bukan-penyelenggara' => EnsureBukanPenyelenggara::class,
            'fitur-penyelenggara' => EnsurePenyelenggaraFeatureEnabled::class,
            'konteks-penyelenggara' => SetCurrentPenyelenggara::class,
            'tanpa-akun' => TanpaAkun::class,
            'kartu-bebas-legacy' => MarkKartuBebasLegacy::class,
            'studio-token' => AuthenticateStudioToken::class,
        ]);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            SecurityHeaders::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetCurrentSchool::class,
            EnsurePasswordChanged::class,
        ]);

        // Konteks sekolah HARUS ditetapkan sebelum route model binding.
        //
        // Middleware yang ditambahkan lewat `web(append:)` mendarat di belakang
        // `SubstituteBindings`, sedangkan binding memakai global scope `school`
        // yang membaca konteks tenant. Tanpa pengurutan ini, binding menilai
        // memakai konteks request SEBELUMNYA: daftar tampil benar (dirender di
        // controller, setelah middleware jalan) tetapi tautan di dalamnya 404
        // (di-bind pada request berikutnya, sebelum middleware jalan).
        // `tanpa-akun` harus berjalan sebelum apa pun yang membaca akun login
        // (StartSession, HandleInertiaRequests, SetCurrentSchool, dst.).
        $middleware->prependToPriorityList(StartSession::class, TanpaAkun::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetCurrentSchool::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetCurrentPenyelenggara::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $exception) {
            // Binding yang gagal terlihat sama saja dengan URL ngawur: dua-duanya
            // 404 telanjang. Dicatat supaya laporan "404 lagi" berikutnya bisa
            // dibuktikan dari log, bukan ditebak. Sengaja di sini dan bukan lewat
            // report(): ModelNotFoundException ada di daftar dontReport bawaan.
            if ($exception instanceof HttpExceptionInterface
                && $exception->getStatusCode() === 404
                && ($missing = $exception->getPrevious()) instanceof ModelNotFoundException) {
                Log::warning('Route model binding tidak menemukan record', [
                    'model' => $missing->getModel(),
                    'ids' => $missing->getIds(),
                    'url' => request()->fullUrl(),
                    'user_id' => auth()->id(),
                    'current_school_id' => app()->bound('currentSchool') ? app('currentSchool')?->id : null,
                ]);
            }

            /*
                Gerbang tidak pernah dibalas halaman React.

                Rute gerbang sengaja dibuat Blade polos karena yang membukanya
                box Android TV ber-Chrome tua - halaman yang bundelnya saja
                tidak sanggup ia jalankan. Tanpa cabang ini, satu salah ketik
                kode `/g/` justru mengirimkan bundel React ke perangkat itu:
                halaman yang dirancang seringan mungkin, gagalnya paling berat.
            */
            if ($exception instanceof HttpExceptionInterface
                && (request()->is('g/*') || request()->is('scan/*/ringan'))) {
                return response(
                    'Halaman absensi tidak dikenali. Periksa kembali alamatnya.',
                    $exception->getStatusCode(),
                    ['Content-Type' => 'text/plain; charset=UTF-8'],
                );
            }

            if ($exception instanceof HttpExceptionInterface) {
                $status = $exception->getStatusCode();
                $page = match ($status) {
                    403 => 'errors/403',
                    404 => 'errors/404',
                    500, 503 => 'errors/500',
                    default => null,
                };

                if ($page && request()->header('X-Inertia')) {
                    return inertia($page, ['status' => $status])
                        ->toResponse(request())
                        ->setStatusCode($status);
                }

                if ($page) {
                    try {
                        return inertia($page, ['status' => $status])
                            ->toResponse(request())
                            ->setStatusCode($status);
                    } catch (Throwable) {
                        return $response;
                    }
                }
            }

            return $response;
        });
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Purge stale photo-preview temp files hourly.
        $schedule->command('temp:clean')->hourly();

        // Absensi multi-kategori (spec 003): sesi mendatang mengikuti polanya.
        $schedule->command('penyelenggara:sesi-sinkron')->dailyAt('00:30')->withoutOverlapping(30);
        // Spec 004: peserta tanpa catatan setelah jendela datang tutup → Alpa.
        $schedule->command('penyelenggara:tandai-alpa')->hourly()->withoutOverlapping(30);

        // Close attendance rows that checked in but never checked out. Runs
        // hourly because each school sets its own check_out_end.
        $schedule->command('attendance:auto-checkout')->hourly()->withoutOverlapping();

        // Peringatan terlambat / tidak hadir ke orang tua lewat WhatsApp.
        // Hourly dengan alasan yang sama seperti alpa sholat: jam masuk diatur
        // per sekolah, jadi satu jam tetap pasti salah untuk sebagian tenant.
        $schedule->command('attendance:notify-absence')->hourly()->withoutOverlapping();

        // Poin pelanggaran otomatis (terlambat / tidak hadir) untuk sekolah
        // yang menyalakan fiturnya. Jendela waktu sama dengan sapuan di atas.
        $schedule->command('poin:sapu')->hourly()->withoutOverlapping();

        // Peringatan alpa sholat. Hourly, bukan dailyAt(), karena jendela
        // sholat diatur per sekolah - satu jam tetap pasti salah untuk
        // sebagian tenant. Command sendiri yang memutuskan apakah jendela hari
        // ini sudah benar-benar tutup.
        $schedule->command('prayer:notify-absence')->hourly()->withoutOverlapping();

        // PDF lembar pas foto hanya alat cetak - dibuang setelah seminggu supaya
        // tidak menumpuk di disk.
        $schedule->command('photo-sheets:prune')->dailyAt('02:30');

        // Halaman dan ZIP album sekali unduh; dibuat ulang tiap kali diminta.
        $schedule->command('albums:prune')->dailyAt('02:40');

        // Salinan lokal kartu & lembar pas foto yang versi terbarunya sudah di
        // Drive. Dulu hanya manual, sehingga disk produksi menumpuk belasan GB.
        $schedule->command('berkas:pindah-ke-drive --latest-only --jalankan')
            ->dailyAt('03:00')
            ->withoutOverlapping(120);
    })->create();
