<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu baris No. Batch di Bon Permintaan Pipa. */
class MaterialRequestItem extends Model
{
    protected $guarded = [];

    protected $casts = ['length_mm' => 'integer', 'qty' => 'integer', 'used_qty' => 'integer'];

    /** Sisa yang dikembalikan ke warehouse; null selama Pakai belum diisi. */
    public function leftQty(): ?int
    {
        return $this->used_qty === null ? null : $this->qty - $this->used_qty;
    }
}
