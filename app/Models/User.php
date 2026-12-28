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
        'oranye' => ['Oranye (bawaan)', '#f28c38'],
        'hijau' => ['Hijau', '#3fae8a'],
        'biru' => ['Biru', '#2563eb'],
        'abu' => ['Abu-abu', '#94a3b8'],
        'army' => ['Ungu army', '#80679b'],
    ];

    /** Dipakai akun yang belum memilih warna sendiri. */
    public const DEFAULT_THEME = 'oranye';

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

    /** Admin Master selalu lolos. */
    public function hasRole(string ...$roles): bool
    {
        return $this->role === 'master' || in_array($this->role, $roles, true);
    }

    public function isMaster(): bool
    {
        return $this->role === 'master';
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
