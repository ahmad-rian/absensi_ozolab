<?php

use App\Models\Classroom;
use App\Models\ParentProfile;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

function dataAkunBaru(array $timpa = []): array
{
    return [
        'name' => 'Operator Baru',
        'email' => 'operator@contoh.test',
        'phone' => '081200000000',
        'password' => 'SandiBaru123!',
        'password_confirmation' => 'SandiBaru123!',
        'role' => 'ADMIN',
        ...$timpa,
    ];
}

beforeEach(function () {
    $this->superAdmin = createSuperAdminUser();
    $this->sekolahA = School::factory()->create();
    $this->sekolahB = School::factory()->create();
});

test('super admin membuat akun untuk sekolah yang dipilih, bukan sekolah aktif', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => $this->sekolahB->id]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.users.index'));

    $akun = User::where('email', 'operator@contoh.test')->sole();

    expect($akun->school_id)->toBe($this->sekolahB->id)
        ->and($akun->hasRole('ADMIN'))->toBeTrue();
});

test('super admin wajib memilih sekolah untuk akun non super admin', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => '']))
        ->assertSessionHasErrors('school_id');

    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => 'tidak-ada']))
        ->assertSessionHasErrors('school_id');

    expect(User::where('email', 'operator@contoh.test')->exists())->toBeFalse();
});

test('akun salah sekolah yang dihapus bisa dibuat lagi dengan email sama di sekolah lain', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => $this->sekolahA->id]))
        ->assertSessionHasNoErrors();

    $akunLama = User::where('email', 'operator@contoh.test')->sole();

    $this->delete(route('admin.users.destroy', $akunLama))->assertSessionHasNoErrors();
    expect(User::where('email', 'operator@contoh.test')->exists())->toBeFalse();

    $this->post(route('admin.users.store'), dataAkunBaru([
        'name' => 'Operator Sekolah B',
        'password' => 'SandiLain456!',
        'password_confirmation' => 'SandiLain456!',
        'role' => 'GURU',
        'school_id' => $this->sekolahB->id,
    ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));

    $akun = User::withTrashed()->where('email', 'operator@contoh.test')->sole();

    expect($akun->id)->toBe($akunLama->id)
        ->and($akun->trashed())->toBeFalse()
        ->and($akun->school_id)->toBe($this->sekolahB->id)
        ->and($akun->name)->toBe('Operator Sekolah B')
        ->and($akun->is_active)->toBeTrue()
        ->and($akun->must_change_password)->toBeTrue()
        ->and(Hash::check('SandiLain456!', $akun->password))->toBeTrue()
        ->and($akun->getRoleNames()->all())->toBe(['GURU']);
});

test('email akun yang masih aktif tetap ditolak', function () {
    User::factory()->create(['email' => 'operator@contoh.test', 'school_id' => $this->sekolahA->id]);

    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => $this->sekolahB->id]))
        ->assertSessionHasErrors(['email' => 'Email sudah digunakan.']);
});

test('admin sekolah tidak bisa menentukan sekolah lain dan tidak bisa mengambil akun terhapus sekolah lain', function () {
    $admin = createAdminUser();
    $bekasSekolahLain = User::factory()->create(['email' => 'bekas@contoh.test', 'school_id' => $this->sekolahA->id]);
    $bekasSekolahLain->delete();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), dataAkunBaru(['school_id' => $this->sekolahB->id]))
        ->assertSessionHasNoErrors();

    expect(User::where('email', 'operator@contoh.test')->sole()->school_id)->toBe($admin->school_id);

    $this->post(route('admin.users.store'), dataAkunBaru(['email' => 'bekas@contoh.test']))
        ->assertSessionHasErrors(['email' => 'Email sudah digunakan.']);

    expect($bekasSekolahLain->fresh()->trashed())->toBeTrue();
});

test('admin sekolah bisa mengaktifkan kembali akun terhapus milik sekolahnya', function () {
    $admin = createAdminUser();
    $bekas = User::factory()->create(['email' => 'bekas@contoh.test', 'school_id' => $admin->school_id]);
    $bekas->delete();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), dataAkunBaru(['email' => 'bekas@contoh.test', 'role' => 'GURU']))
        ->assertSessionHasNoErrors();

    expect($bekas->fresh()->trashed())->toBeFalse()
        ->and($bekas->fresh()->school_id)->toBe($admin->school_id);
});

test('akun orang tua yang sudah dihapus tidak dihidupkan lewat form pengguna', function () {
    $ortu = User::factory()->create(['email' => 'ortu@contoh.test', 'school_id' => $this->sekolahA->id]);
    ParentProfile::factory()->create(['user_id' => $ortu->id, 'school_id' => $this->sekolahA->id]);
    $ortu->delete();

    $this->actingAs($this->superAdmin)
        ->post(route('admin.users.store'), dataAkunBaru(['email' => 'ortu@contoh.test', 'school_id' => $this->sekolahB->id]))
        ->assertSessionHasErrors('email');

    expect($ortu->fresh()->trashed())->toBeTrue();
});

test('super admin memindahkan akun ke sekolah lain dan wali kelas lama dilepas', function () {
    $guru = User::factory()->create(['school_id' => $this->sekolahA->id]);
    $guru->assignRole('GURU');
    $kelas = Classroom::factory()->create(['school_id' => $this->sekolahA->id, 'homeroom_teacher_id' => $guru->id]);

    $this->actingAs($this->superAdmin)
        ->put(route('admin.users.update', $guru), [
            'name' => $guru->name, 'email' => $guru->email, 'role' => 'ADMIN', 'school_id' => $this->sekolahB->id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.users.index'));

    expect($guru->fresh()->school_id)->toBe($this->sekolahB->id)
        ->and($guru->fresh()->hasRole('ADMIN'))->toBeTrue()
        ->and(Classroom::withoutGlobalScopes()->find($kelas->id)->homeroom_teacher_id)->toBeNull();
});

test('akun orang tua tidak bisa dipindahkan ke sekolah lain', function () {
    $ortu = User::factory()->create(['school_id' => $this->sekolahA->id]);
    $ortu->assignRole('ORANG_TUA');
    ParentProfile::factory()->create(['user_id' => $ortu->id, 'school_id' => $this->sekolahA->id]);

    $this->actingAs($this->superAdmin)
        ->put(route('admin.users.update', $ortu), [
            'name' => $ortu->name, 'email' => $ortu->email, 'role' => 'ORANG_TUA', 'school_id' => $this->sekolahB->id,
        ])
        ->assertSessionHasErrors('school_id');

    expect($ortu->fresh()->school_id)->toBe($this->sekolahA->id);
});

test('admin sekolah tidak bisa memindahkan akun ke sekolah lain', function () {
    $admin = createAdminUser();
    $guru = User::factory()->create(['school_id' => $admin->school_id]);
    $guru->assignRole('GURU');

    $this->actingAs($admin)
        ->put(route('admin.users.update', $guru), [
            'name' => 'Nama Baru', 'email' => $guru->email, 'role' => 'GURU', 'school_id' => $this->sekolahB->id,
        ])
        ->assertSessionHasNoErrors();

    expect($guru->fresh()->school_id)->toBe($admin->school_id)
        ->and($guru->fresh()->name)->toBe('Nama Baru');
});

test('mengganti email ke milik akun terhapus ditolak dengan penjelasan', function () {
    $bekas = User::factory()->create(['email' => 'bekas@contoh.test', 'school_id' => $this->sekolahA->id]);
    $bekas->delete();
    $guru = User::factory()->create(['school_id' => $this->sekolahA->id]);
    $guru->assignRole('GURU');

    $this->actingAs($this->superAdmin)
        ->put(route('admin.users.update', $guru), [
            'name' => $guru->name, 'email' => 'bekas@contoh.test', 'role' => 'GURU', 'school_id' => $this->sekolahA->id,
        ])
        ->assertSessionHasErrors('email');

    expect($guru->fresh()->email)->not->toBe('bekas@contoh.test');
});

test('daftar pengguna super admin memuat nama sekolah, form memuat pilihan sekolah', function () {
    User::factory()->create(['name' => 'Aaa Operator', 'school_id' => $this->sekolahA->id]);

    $this->actingAs($this->superAdmin)
        ->get(route('admin.users.index', ['search' => 'Aaa Operator']))
        ->assertInertia(fn ($page) => $page->where('users.data.0.school.name', $this->sekolahA->name));

    $this->get(route('admin.users.create'))
        ->assertInertia(fn ($page) => $page->has('schools', School::count())->where('currentSchoolId', $this->superAdmin->school_id));

    $this->actingAs(createAdminUser())
        ->get(route('admin.users.create'))
        ->assertInertia(fn ($page) => $page->has('schools', 0));
});
