<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AppModule;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\ParentProfile;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserManagementController extends Controller
{
    public function index(Request $request): Response
    {
        $schoolId = auth()->user()->school_id;
        $isSuperAdmin = auth()->user()->isSuperAdmin();

        $query = User::with($isSuperAdmin ? ['roles', 'school:id,name'] : ['roles'])
            ->when(! $isSuperAdmin, fn ($q) => $q->where('school_id', $schoolId))
            ->when($request->search, function ($q, $search) {
                $q->where(function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when($request->role, fn ($q, $role) => $q->role($role))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        $roles = Role::query()->bukanPeranStaf()->where('name', '!=', UserRole::StafGeneral->value)->orderBy('name')->get(['id', 'name']);

        return Inertia::render('admin/users/index', [
            'users' => $query,
            'roles' => $roles,
            'filters' => [
                'search' => $request->search ?? '',
                'role' => $request->role ?? '',
            ],
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/users/create', [
            'roles' => $this->assignableRoles(),
            'schools' => $this->pilihanSekolah(),
            'currentSchoolId' => auth()->user()->school_id,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'regex:/^[^\\r\\n]*$/', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'phone' => ['nullable', 'string', 'max:20'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
            'role' => ['required', 'string', Rule::in($this->assignableRoles()->pluck('name'))],
            'school_id' => $this->aturanSekolah($request),
            'extra_permissions' => ['array'],
            'extra_permissions.*' => [Rule::in($this->grantablePermissions())],
        ], [
            'name.required' => 'Nama wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.unique' => 'Email sudah digunakan.',
            'password.required' => 'Password wajib diisi.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
            'role.required' => 'Role wajib dipilih.',
            ...self::PESAN_SEKOLAH,
        ]);

        $akunTerhapus = User::onlyTrashed()->where('email', $validated['email'])->first();

        if ($akunTerhapus && ($alasan = $this->alasanTidakBisaDihidupkan($akunTerhapus))) {
            throw ValidationException::withMessages(['email' => $alasan]);
        }

        $schoolId = $this->sekolahDariForm($validated) ?? auth()->user()->school_id;

        DB::transaction(function () use ($validated, $akunTerhapus, $schoolId): void {
            // Indeks unik email di DB ikut menghitung baris yang sudah dihapus,
            // jadi akun lama dihidupkan kembali, bukan dibuat baris baru.
            $user = $akunTerhapus ?? new User;
            $akunTerhapus?->restore();

            $user->fill([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
                'must_change_password' => true,
                'email_verified_at' => now(),
                'school_id' => $schoolId,
                'is_active' => true,
            ]);
            $user->remember_token = null;
            $user->save();

            $user->syncRoles([$validated['role']]);
            $user->syncPermissions($validated['extra_permissions'] ?? []);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $akunTerhapus
            ? 'Akun lama dengan email ini diaktifkan kembali dengan data baru.'
            : 'Pengguna berhasil ditambahkan.']);

        return to_route('admin.users.index');
    }

    public function edit(User $user): Response
    {
        $isSuperAdmin = auth()->user()->isSuperAdmin();
        abort_unless($isSuperAdmin || $user->school_id === auth()->user()->school_id, 403);

        return Inertia::render('admin/users/edit', [
            'editUser' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'is_active' => $user->is_active,
                'school_id' => $user->school_id,
                'role' => $user->roles->first()?->name ?? '',
                'extra_permissions' => $user->getDirectPermissions()->pluck('name'),
            ],
            'roles' => $this->assignableRoles(),
            'modules' => $this->modulePayload(),
            'schools' => $this->pilihanSekolah(),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $isSuperAdmin = auth()->user()->isSuperAdmin();
        abort_unless($isSuperAdmin || $user->school_id === auth()->user()->school_id, 403);

        // Penjaga "satu sekolah" di atas ikut meloloskan akun sendiri, sehingga
        // seorang admin bisa menaikkan haknya sendiri lewat extra_permissions.
        abort_if(
            ! $isSuperAdmin && $user->is($request->user()),
            403,
            'Tidak bisa mengubah role atau hak akses akun sendiri.',
        );

        abort_if(! $isSuperAdmin && $user->isSuperAdmin(), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'regex:/^[^\\r\\n]*$/', Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')],
            'phone' => ['nullable', 'string', 'max:20'],
            'password' => ['nullable', 'string', Password::min(8), 'confirmed'],
            'role' => ['required', 'string', Rule::in($this->assignableRoles()->pluck('name'))],
            'school_id' => $this->aturanSekolah($request, wajib: false),
            'is_active' => ['sometimes', 'boolean'],
            'extra_permissions' => ['array'],
            'extra_permissions.*' => [Rule::in($this->grantablePermissions())],
        ], [
            'email.unique' => 'Email sudah digunakan.',
            ...self::PESAN_SEKOLAH,
        ]);

        if (User::onlyTrashed()->where('email', $validated['email'])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Email ini milik akun yang sudah dihapus. Pakai email lain, atau buat akun baru dengan email itu untuk mengaktifkannya kembali.',
            ]);
        }

        $sekolahLama = $user->school_id;
        $sekolahBaru = $this->sekolahDariForm($validated) ?? $sekolahLama;
        $pindahSekolah = $sekolahBaru !== $sekolahLama;

        if ($pindahSekolah && ($alasan = $this->alasanTidakBisaPindah($user))) {
            throw ValidationException::withMessages(['school_id' => $alasan]);
        }

        $waliKelasDilepas = DB::transaction(function () use ($user, $validated, $sekolahBaru, $sekolahLama, $pindahSekolah): int {
            $user->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'school_id' => $sekolahBaru,
            ]);

            // Kelas di sekolah lama tidak boleh tetap menunjuk wali kelas yang
            // sudah menjadi akun sekolah lain.
            return $pindahSekolah && $sekolahLama
                ? Classroom::withoutGlobalScope('school')
                    ->where('school_id', $sekolahLama)
                    ->where('homeroom_teacher_id', $user->id)
                    ->update(['homeroom_teacher_id' => null])
                : 0;
        });

        if ($request->filled('password')) {
            $user->forceFill([
                'password' => Hash::make($validated['password']),
                'must_change_password' => true,
                'remember_token' => null,
            ])->save();
        }

        $user->syncRoles([$validated['role']]);

        // Akses tambahan di luar role - inilah bagian "custom per pengguna".
        $user->syncPermissions($validated['extra_permissions'] ?? []);

        $pesan = match (true) {
            ! $pindahSekolah => 'Pengguna berhasil diperbarui.',
            $waliKelasDilepas > 0 => "Pengguna dipindahkan ke sekolah baru. {$waliKelasDilepas} kelas di sekolah lama kini tanpa wali kelas.",
            default => 'Pengguna dipindahkan ke sekolah baru.',
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => $pesan]);

        return to_route('admin.users.index');
    }

    public function destroy(User $user): RedirectResponse
    {
        $isSuperAdmin = auth()->user()->isSuperAdmin();
        abort_unless($isSuperAdmin || $user->school_id === auth()->user()->school_id, 403);

        if ($user->id === auth()->id()) {
            return back()->withErrors(['delete' => 'Tidak bisa menghapus akun sendiri.']);
        }

        $user->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pengguna berhasil dihapus.']);

        return to_route('admin.users.index');
    }

    private const PESAN_SEKOLAH = [
        'school_id.required' => 'Sekolah wajib dipilih.',
        'school_id.exists' => 'Sekolah tidak ditemukan. Muat ulang halaman lalu pilih lagi.',
    ];

    /**
     * Hanya super admin yang boleh menentukan sekolah akun; kiriman dari
     * pengguna lain tidak pernah dipakai (lihat sekolahDariForm).
     *
     * @return array<int, mixed>
     */
    private function aturanSekolah(Request $request, bool $wajib = true): array
    {
        if (! auth()->user()->isSuperAdmin()) {
            return ['nullable'];
        }

        // Saat mengedit, sekolah yang tidak dikirim berarti "tetap di sekolah sekarang".
        return [
            Rule::requiredIf($wajib && $request->input('role') !== UserRole::SuperAdmin->value),
            'nullable',
            Rule::exists('schools', 'id')->whereNull('deleted_at'),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function sekolahDariForm(array $validated): ?string
    {
        if (! auth()->user()->isSuperAdmin()) {
            return null;
        }

        return filled($validated['school_id'] ?? null) ? (string) $validated['school_id'] : null;
    }

    /**
     * @return Collection<int, School>
     */
    private function pilihanSekolah(): Collection
    {
        return auth()->user()->isSuperAdmin()
            ? School::query()->orderBy('name')->get(['id', 'name'])
            : collect();
    }

    private function alasanTidakBisaDihidupkan(User $akunTerhapus): ?string
    {
        // Admin sekolah tidak boleh mengambil alih akun bekas sekolah lain.
        if (! auth()->user()->isSuperAdmin() && $akunTerhapus->school_id !== auth()->user()->school_id) {
            return 'Email sudah digunakan.';
        }

        if ($akunTerhapus->penyelenggara_id || $this->punyaProfilOrangTua($akunTerhapus)) {
            return 'Email ini milik akun orang tua atau penyelenggara yang sudah dihapus, jadi tidak bisa dipakai untuk akun baru. Pakai email lain.';
        }

        return null;
    }

    private function alasanTidakBisaPindah(User $user): ?string
    {
        if ($user->is(auth()->user())) {
            return 'Tidak bisa memindahkan akun sendiri ke sekolah lain.';
        }

        if ($this->punyaProfilOrangTua($user)) {
            return 'Akun orang tua terikat pada data anak di sekolahnya, jadi tidak bisa dipindahkan. Buat akun baru di sekolah tujuan.';
        }

        return null;
    }

    private function punyaProfilOrangTua(User $user): bool
    {
        return ParentProfile::withoutGlobalScopes()->where('user_id', $user->id)->exists();
    }

    /**
     * Permission yang boleh diberikan oleh user yang sedang login.
     *
     * Non-super-admin tidak boleh menyentuh modul grup "Sistem" (sekolah, role,
     * gateway, impersonate, kartu bebas) dan tidak boleh memberikan hak yang
     * dirinya sendiri tidak punya.
     *
     * @return array<int, string>
     */
    private function grantablePermissions(): array
    {
        if (auth()->user()->isSuperAdmin()) {
            return AppModule::permissions();
        }

        $owned = auth()->user()->getAllPermissions()->pluck('name');

        return collect(AppModule::cases())
            ->reject(fn (AppModule $module) => $module->group() === 'Sistem')
            ->map(fn (AppModule $module) => $module->permission())
            ->intersect($owned)
            ->values()
            ->all();
    }

    /**
     * Role yang boleh diberikan oleh user yang sedang login. Hanya SUPER_ADMIN
     * yang boleh mengangkat SUPER_ADMIN lain; role custom ikut terdaftar.
     *
     * @return Collection<int, Role>
     */
    private function assignableRoles()
    {
        // Peran penyelenggara hanya lahir lewat undangan penyelenggara (spec 001):
        // akun sekolah yang diberi peran itu akan jadi akun dua tenant.
        return Role::query()
            ->bukanPeranStaf()
            ->whereNotIn('name', [...array_map(fn (UserRole $r) => $r->value, UserRole::penyelenggaraRoles()), UserRole::StafGeneral->value])
            ->when(
                ! auth()->user()->isSuperAdmin(),
                fn ($q) => $q->where('name', '!=', UserRole::SuperAdmin->value),
            )
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * @return array<int, array{group: string, modules: array<int, array{permission: string, label: string}>}>
     */
    private function modulePayload(): array
    {
        $grantable = $this->grantablePermissions();

        return collect(AppModule::cases())
            ->filter(fn (AppModule $module) => in_array($module->permission(), $grantable, true))
            ->groupBy(fn (AppModule $module) => $module->group())
            ->map(fn ($modules, $group) => [
                'group' => $group,
                'modules' => $modules
                    ->map(fn (AppModule $module) => [
                        'permission' => $module->permission(),
                        'label' => $module->label(),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }
}
