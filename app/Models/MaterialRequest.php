<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Permintaan bahan baku dari mesin ke warehouse. Selama status open, alarm di akun Warehouse terus berbunyi. */
class MaterialRequest extends Model
{
    use Auditable;

    public const STATUSES = ['open' => 'Menunggu', 'done' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    /** Digunakan untuk (pilihan di Bon Permintaan Pipa) */
    public const PURPOSES = ['cutting' => 'Potong Pipa', 'packing' => 'Marking & Packing', 'other' => 'Lain-lain'];

    /** Jumlah baris No. Batch di kertas bon */
    public const MAX_BATCHES = 8;

    protected $guarded = [];

    protected $casts = ['started_at' => 'datetime', 'closed_at' => 'datetime', 'qty' => 'integer', 'shift' => 'integer'];

    /** Warehouse yang dibagi per area hanya melihat panggilan mesin di gedungnya; role lain melihat semua. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($excluded = $user->excludedBuildings()) {
            $query->whereDoesntHave('machine', fn ($q) => $q->whereIn('building', $excluded));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return ! in_array($this->machine?->building, $user->excludedBuildings(), true);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MaterialRequestItem::class)->orderBy('id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by')->withTrashed();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function auditType(): string
    {
        return 'material_request';
    }

    public function auditLabel(): string
    {
        return 'Permintaan bahan '.$this->machine?->code.' · PRO '.$this->order_no.' · '.$this->qty.' batang';
    }

    /** @return array<string, mixed> data satu baris untuk layar karu & warehouse */
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'machine' => $this->machine?->code,
            'area' => implode(' · ', array_filter([$this->machine?->area?->name, $this->machine?->building])),
            'order_no' => $this->order_no,
            'customer' => $this->customer_name,
            'material_code' => $this->material_code,
            'spec' => $this->spec,
            'dimension' => $this->dimension,
            'qty' => $this->qty,
            'shift' => $this->shift,
            'purpose' => self::PURPOSES[$this->purpose] ?? $this->purpose,
            'items' => $this->items->map(fn ($i) => [
                'id' => $i->id, 'batch_no' => $i->batch_no, 'length_mm' => $i->length_mm, 'qty' => $i->qty, 'used' => $i->used_qty, 'left' => $i->leftQty(),
            ])->all(),
            'used' => $this->items->contains(fn ($i) => $i->used_qty !== null) ? $this->items->sum('used_qty') : null,
            'left' => $this->items->contains(fn ($i) => $i->used_qty !== null) ? $this->items->sum(fn ($i) => $i->leftQty()) : null,
            'note' => $this->note,
            'status' => $this->status,
            'status_label' => self::STATUSES[$this->status] ?? $this->status,
            'requester' => $this->requester?->name,
            'requested_at' => $this->created_at->format('d/m H:i'),
            'starter' => $this->starter?->name,
            'started_at' => $this->started_at?->format('d/m H:i'),
            'closer' => $this->closer?->name,
            'closed_at' => $this->closed_at?->format('d/m H:i'),
            'minutes' => (int) $this->created_at->diffInMinutes($this->closed_at ?? now(), true),
            'print_url' => route('material.print', $this),
            'start_url' => route('material.start', $this),
            'done_url' => route('material.done', $this),
            'cancel_url' => route('material.cancel', $this),
        ];
    }
}
