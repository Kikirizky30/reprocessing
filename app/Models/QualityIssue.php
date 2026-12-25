<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Satu kasus claim / QIR customer dengan origin problem Reprocessing. */
class QualityIssue extends Model
{
    use Auditable, SoftDeletes;

    public const STATUSES = ['QIR' => 'QIR', 'CLAIM' => 'Claim', 'DITOLAK' => 'Ditolak'];

    /** Info awal = komplain yang baru masuk (mis. pesan WhatsApp), belum ada data resmi QA. Tidak ikut dihitung di dashboard. */
    public const ALL_STATUSES = ['INFO' => 'Info awal'] + self::STATUSES;

    public const DEFECT_CATEGORIES = ['Visual', 'Dimensi', 'Welding', 'Packing', 'Qty', 'Gabungan', 'Lainnya'];

    /** Label kolom untuk pesan validasi & Log Aktivitas. */
    public const LABELS = [
        'claim_date' => 'Tanggal claim memo', 'ncr_date' => 'Tanggal NCR', 'claim_no' => 'No. claim', 'ncr_no' => 'No. NCR', 'status' => 'Status claim',
        'customer_name' => 'Customer', 'industry' => 'Industri', 'pic_qa' => 'PIC QA', 'spec' => 'Spec', 'od' => 'OD', 'thickness' => 't', 'length' => 'L',
        'batch_no' => 'No. batch', 'machine' => 'Mesin', 'total_delivery' => 'Total delivery (pcs)', 'delivery_kg' => 'Total delivery (kg)',
        'qty_claim' => 'Qty claim (pcs)', 'claim_kg' => 'Claim (kg)', 'qty_sorted' => 'Qty sortir', 'qty_reject' => 'Qty reject', 'qty_ng' => 'Qty NG aktual',
        'ng_kg' => 'NG (kg)', 'level' => 'Level', 'defect' => 'Defect', 'defect_detail' => 'Detail defect', 'defect_category' => 'Kategori defect',
        'category' => 'Kategori', 'finding' => 'Hasil pemeriksaan', 'disposition' => 'Disposisi', 'attachments' => 'Foto',
        'material_code' => 'Code mat', 'order_no' => 'No. order', 'production_date' => 'Tgl produksi', 'operator_name' => 'Operator', 'heat_no' => 'Heat no.',
        'mechanical_test' => 'Mechanical test', 'label_qty' => 'Qty di label (pcs)', 'label_no' => 'No. label (di bawah QR)',
    ];

    /** Isian dari label Customer Card di kemasan (spec & batch juga ada di label, tetapi kolomnya sama dengan Excel QA). */
    public const LABEL_FIELDS = ['material_code', 'order_no', 'production_date', 'operator_name', 'heat_no', 'mechanical_test', 'label_qty', 'label_no'];

    protected $guarded = [];

    protected $casts = [
        'claim_date' => 'date:Y-m-d', 'ncr_date' => 'date:Y-m-d', 'production_date' => 'date:Y-m-d', 'thickness' => 'float', 'length' => 'float',
        'delivery_kg' => 'float', 'claim_kg' => 'float', 'ng_kg' => 'float',
    ];

    /** Foto kasus (opsional, maks. 10). */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** Kasus resmi (QIR / Claim / Ditolak), tanpa info awal. */
    public function scopeOfficial(Builder $q): void
    {
        $q->where('status', '!=', 'INFO');
    }

    /** Untuk info awal: kasus resmi berukuran sama di sekitar tanggal itu, kemungkinan kasus yang sama. */
    public function possibleMatch(): ?self
    {
        if ($this->status !== 'INFO' || $this->od === null) {
            return null;
        }

        return self::official()->where('od', $this->od)->where('thickness', $this->thickness)->where('length', $this->length)
            ->whereBetween('claim_date', [$this->claim_date->copy()->subDays(7)->toDateString(), $this->claim_date->copy()->addDays(45)->toDateString()])
            ->orderBy('claim_date')->first();
    }

    public function auditType(): string
    {
        return 'quality_issue';
    }

    public function auditLabel(): string
    {
        return trim(($this->claim_no ? 'Claim '.$this->claim_no.' · ' : '').$this->customer_name.' · '.$this->defect);
    }

    protected function auditIgnored(): array
    {
        return ['id', 'updated_at', 'created_at', 'deleted_at', 'import_key', 'created_by'];
    }

    /** Ukuran siap tampil, mis. "31,8 × 6,3 × 294". */
    public function sizeText(): string
    {
        $n = fn ($v) => $v === null ? null : rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');

        return implode(' × ', array_filter([$this->od ? str_replace('.', ',', $this->od) : null, $n($this->thickness), $n($this->length)])) ?: '–';
    }

    public function statusChip(): string
    {
        return match ($this->status) {
            'CLAIM' => 'chip-crit', 'QIR' => 'chip-warn', 'INFO' => 'chip-info', default => 'chip-muted',
        };
    }

    /**
     * Identitas baris tanpa nomor urut. Baris kembar (claim, ukuran & qty sama persis) dibedakan dengan akhiran #1, #2, … oleh pemanggil.
     * Kunci disimpan sekali saat data dibuat, jadi mengedit data di website tidak membuat import berikutnya menambah baris baru.
     */
    public static function baseKey(array $row): string
    {
        $n = fn ($v) => $v === null || $v === '' ? '' : (string) round((float) $v, 2);

        return sha1(implode('|', [
            $row['claim_no'] ?? '' ?: ($row['claim_date'] ?? '').'~'.($row['customer_name'] ?? ''),
            $row['od'] ?? '', $n($row['thickness'] ?? null), $n($row['length'] ?? null), (int) ($row['qty_claim'] ?? 0),
        ]));
    }

    public static function nextKey(array $row): string
    {
        $base = self::baseKey($row);
        $n = 1;
        while (self::withTrashed()->where('import_key', "$base#$n")->exists()) {
            $n++;
        }

        return "$base#$n";
    }

    /** "EXPAND -501", "CUTP 509" -> "EXPAND-501", "CUTP-509"; "-" -> null. */
    public static function normalizeMachine(?string $v): ?string
    {
        $s = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $v)));
        $s = preg_replace('/^([A-Z&]+)[\s-]*(\d+)$/', '$1-$2', $s);

        return trim($s, '- ') === '' ? null : $s;
    }

    /**
     * Berat per batang (kg, 3 desimal), rumus sama dengan Excel QA: (OD - t) × t × 0,02466 × L.
     * Pipa kotak "20/40": OD setara = keliling ÷ π.
     */
    public static function pieceWeight(?string $od, ?float $t, ?float $l): ?float
    {
        $parts = array_map(fn ($p) => (float) str_replace(',', '.', $p), explode('/', (string) $od));
        $d = count($parts) === 2 ? array_sum($parts) * 2 / M_PI : $parts[0];
        if ($d <= 0 || ! $t || ! $l || $d <= $t) {
            return null;
        }

        return round(($d - $t) * $t * 0.02466 * $l / 1000, 3);
    }
}
