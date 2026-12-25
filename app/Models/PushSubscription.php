<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu browser / HP yang menerima notifikasi walaupun website tidak dibuka. */
class PushSubscription extends Model
{
    protected $guarded = [];

    protected $hidden = ['endpoint', 'p256dh', 'auth'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Hanya akun Warehouse yang masih aktif (role diganti / akun nonaktif: tidak dikirimi lagi). */
    public function scopeForWarehouse(Builder $query): void
    {
        $query->whereHas('user', fn ($q) => $q->where('role', 'warehouse')->where('is_active', true));
    }
}
