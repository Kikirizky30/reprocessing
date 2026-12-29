<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, Notifiable, SoftDeletes;

    public const ROLES = [
        'master' => 'Admin Master',
        'administrator' => 'Admin',
        'karu' => 'Karu (Kepala Regu)',
        'produksi' => 'Supervisor',
        'warehouse' => 'Warehouse',
        'viewer' => 'Viewer',
    ];

    /** Pembagian akun Warehouse, sama dengan isian Gedung di Master Mesin. */
    public const BUILDINGS = ['Gd Eksisting' => 'Area Eksisting', 'Gd Ekspansi' => 'Area Ekspansi'];

    /** Warna tema yang bisa dipilih tiap akun: kunci => [nama, warna titik]. "merah" = tampilan dasar tanpa data-color; warna lain diatur di app.css (html[data-color]). */
    public const THEMES = [
        'merah' => ['Merah SPINDO', '#ec1c24'],
        'biru' => ['Biru (bawaan)', '#2563eb'],
        'hijau' => ['Hijau', '#3fae8a'],
        'oranye' => ['Oranye', '#f28c38'],
        'abu' => ['Abu-abu', '#94a3b8'],
        'army' => ['Ungu army', '#80679b'],
    ];

    /** Dipakai akun yang belum memilih warna sendiri. */
    public const DEFAULT_THEME = 'biru';

    protected $fillable = ['name', 'username', 'email', 'password', 'role', 'area_id', 'building', 'is_substitute', 'employee_id', 'is_active', 'must_change_password', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'is_substitute' => 'boolean',
        ];
    }

    public function themeColor(): string
    {
        return isset(self::THEMES[$this->theme_color ?? '']) ? $this->theme_color : self::DEFAULT_THEME;
    }

    /** Link foto profil, null bila belum ada. ?v= berganti tiap foto diganti supaya browser tidak menampilkan foto lama. */
    public function photoUrl(): ?string
    {
        return $this->photo_path ? route('profile.photo.show', [$this, 'v' => substr(md5($this->photo_path), 0, 10)]) : null;
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** Area tugas utama karu: hanya info & isian awal area di form; karu tetap bisa input di semua area. */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** Gedung yang bukan bagian akun Warehouse ini. Mesin tanpa gedung / gedung lain tetap masuk ke semua Warehouse supaya tidak ada panggilan yang hilang. */
    public function excludedBuildings(): array
    {
        return $this->role === 'warehouse' && isset(self::BUILDINGS[$this->building ?? ''])
            ? array_values(array_diff(array_keys(self::BUILDINGS), [$this->building])) : [];
    }

    public function isSubstitute(): bool
    {
        return $this->role === 'karu' && $this->is_substitute;
    }

    /** Karu tetap yang bisa dipilih di isian "Menggantikan" (selain karu yang sedang mengisi). */
    public static function replaceableKarus(?int $exceptUserId = null): Collection
    {
        return self::where('role', 'karu')->where('is_substitute', false)
            ->when($exceptUserId, fn ($q) => $q->whereKeyNot($exceptUserId))
            ->orderBy('name')->get(['id', 'name', 'area_id']);
    }

    /**
     * Admin Master selalu lolos; Admin & Supervisor lolos kecuali yang khusus Admin Master (hasRole('master')).
     * Warehouse ikut lolos di semua yang boleh dilihat Viewer (lihat & export), selain tugasnya sendiri.
     */
    public function hasRole(string ...$roles): bool
    {
        return $this->isMaster() || ($this->isAdmin() && $roles !== ['master']) || in_array($this->role, $roles, true)
            || ($this->isObserver() && in_array('viewer', $roles, true));
    }

    /** Viewer & Warehouse: melihat semua menu dan export, tanpa bisa mengubah data (Warehouse tetap bisa menekan Mulai & mengatur notifikasinya). */
    public function isObserver(): bool
    {
        return in_array($this->role, ['viewer', 'warehouse'], true);
    }

    /** Khusus Admin Master: Unduh Foto dan mengatur akun Admin Master. */
    public function isMaster(): bool
    {
        return $this->role === 'master';
    }

    /** Admin Master, Admin, atau Supervisor: aksesnya sama, kecuali yang khusus Admin Master (isMaster). */
    public function isAdmin(): bool
    {
        return in_array($this->role, ['master', 'administrator', 'produksi'], true);
    }

    /** Boleh mengubah karyawan / akun ini? Akun Admin Master hanya bisa diubah Admin Master, supaya Admin / Supervisor tidak bisa mengambil alih. */
    public function canManage(?self $target): bool
    {
        return $this->isMaster() || ($this->isAdmin() && ! $target?->isMaster());
    }

    /** @return array<string, string> role yang boleh diberikan akun ini ke akun lain */
    public function assignableRoles(): array
    {
        return $this->isMaster() ? self::ROLES : array_diff_key(self::ROLES, ['master' => true]);
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? (string) $this->role;
    }

    public function homeRoute(): string
    {
        return ['karu' => 'forms.production.index', 'warehouse' => 'material.index'][$this->role] ?? 'dashboard';
    }

    public function auditLabel(): string
    {
        return $this->name.' ('.$this->username.')';
    }
}
