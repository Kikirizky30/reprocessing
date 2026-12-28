<?php

namespace App\Services\Export;

use App\Models\Attachment;
use App\Models\EvaluationCheck;
use App\Models\PackingCheck;
use App\Models\PackingVerificationItem;
use App\Models\ProductionFormItem;
use App\Models\ProductionFormProblem;
use App\Models\QualityIssue;
use App\Models\RepairReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Unduh foto form dalam satu ZIP dengan judul di nama filenya, mis.
 * "2026-12-16/Form Rekapan/2026-12-16_Shift-2_CUTP-509_PRO-5000_Foto-Produksi_Budi_1.jpg".
 * File asli di server tidak diganti namanya (dipanggil lewat attachments.path).
 */
class PhotoExport
{
    /** Rentang tanggal terpanjang dalam sekali unduh. */
    public const MAX_DAYS = 31;

    /** Jenis form => nama folder di ZIP. */
    public const TYPES = [
        'rekapan' => 'Form Rekapan',
        'supervisor' => 'Daily Supervisor',
        'packing' => 'Packing',
        'verifikasi' => 'Verifikasi Packing',
        'repair' => 'Repair',
        'quality' => 'Quality Issue',
    ];

    /** attachable_type => jenis form. */
    private const MORPHS = [
        'production_item' => 'rekapan',
        'production_problem' => 'rekapan',
        'evaluation_check' => 'supervisor',
        'packing_check' => 'packing',
        'packing_verification_item' => 'verifikasi',
        'repair_report' => 'repair',
        'quality_issue' => 'quality',
    ];

    /**
     * Foto milik form pada rentang tanggal itu (tanggal form, bukan tanggal unggah). Form yang sudah dihapus tidak ikut.
     *
     * @return Collection<int, Attachment>
     */
    public function photos(string $from, string $to): Collection
    {
        $period = fn (Builder $q, string $column = 'form_date') => $q->whereDate($column, '>=', $from)->whereDate($column, '<=', $to);
        $parents = [
            'production_item' => fn () => ProductionFormItem::whereHas('form', $period),
            'production_problem' => fn () => ProductionFormProblem::whereHas('item.form', $period),
            'evaluation_check' => fn () => EvaluationCheck::whereHas('form', $period),
            'packing_check' => fn () => PackingCheck::whereHas('form', $period),
            'packing_verification_item' => fn () => PackingVerificationItem::whereHas('form', $period),
            'repair_report' => fn () => $period(RepairReport::query()),
            'quality_issue' => fn () => $period(QualityIssue::query(), 'claim_date'),
        ];

        return Attachment::query()
            ->where(function (Builder $q) use ($parents) {
                foreach ($parents as $morph => $parent) {
                    $q->orWhere(fn (Builder $w) => $w->where('attachable_type', $morph)->whereIn('attachable_id', $parent()->select('id')));
                }
            })
            ->with(['attachable' => fn (MorphTo $m) => $m->morphWith([
                ProductionFormItem::class => ['form.user', 'machine'],
                ProductionFormProblem::class => ['item.form.user', 'item.machine', 'option'],
                EvaluationCheck::class => ['form.user', 'machine'],
                PackingCheck::class => ['form.user'],
                PackingVerificationItem::class => ['form.user', 'form.machine'],
                RepairReport::class => ['user', 'machine'],
            ])])
            ->orderBy('id')->get();
    }

    /** Jenis form dari satu foto (kunci TYPES). Form Packing jenis repair masuk folder Repair. */
    public function type(Attachment $a): string
    {
        $type = self::MORPHS[$a->attachable_type];

        return $type === 'packing' && $a->attachable->form?->isRepair() ? 'repair' : $type;
    }

    /** Judul foto tanpa nomor & ekstensi; null bila foto belum menempel di form. */
    public function title(Attachment $a): ?string
    {
        $p = $a->attachable;
        $form = $this->form($p);
        if (! $p || ! $form) {
            return null;
        }
        $pro = fn (?string $no) => $no ? 'PRO '.$no : null;
        $time = fn (?string $t) => $t ? 'Jam '.str_replace(':', '.', substr($t, 0, 5)) : null;
        $visual = $a->purpose === Attachment::VISUAL_PIPE;

        $parts = match (true) {
            $p instanceof ProductionFormItem => [$p->machine?->code, $pro($p->order_no), 'Foto Produksi'],
            $p instanceof ProductionFormProblem => [$p->item->machine?->code, $pro($p->item->order_no), 'Downtime '.($p->option?->label ?: $p->other_text)],
            $p instanceof EvaluationCheck => [$p->machine?->code, $time($p->check_time), $visual ? 'Visual Pipa' : 'Evidence Pengecekan'],
            $p instanceof PackingCheck => [$form->areaLabel(), $time($p->check_time), $pro($p->order_no), $form->kindLabel().($visual ? ' Visual Pipa' : ' Evidence')],
            $p instanceof PackingVerificationItem => [$form->machine?->code, $pro($p->order_no), $p->box_no ? 'Box '.$p->box_no : null, 'Foto Box'],
            $p instanceof RepairReport => [$p->machine?->code, 'Laporan '.$p->jobTypeText()],
            $p instanceof QualityIssue => [$p->customer_name, $p->claim_no ? 'Claim '.$p->claim_no : null, $p->defect],
        };

        $shift = $p instanceof QualityIssue ? null : 'Shift '.$form->shift;
        $name = $p instanceof QualityIssue ? null : $form->user?->name;

        return collect([$this->date($form), $shift, ...$parts, $name])
            ->map(fn ($v) => $this->clean((string) $v))->filter()->implode('_');
    }

    /** Nama file satu foto, mis. untuk "Simpan gambar" di browser. */
    public function fileName(Attachment $a): ?string
    {
        $title = $this->title($a);

        return $title ? $title.'.'.$this->extension($a) : null;
    }

    /**
     * Nama file di dalam ZIP per foto. Judul yang sama diberi nomor urut 1, 2, 3, ...
     *
     * @param  Collection<int, Attachment>  $photos
     * @return array<int, string> [attachment id => path di ZIP]
     */
    public function names(Collection $photos): array
    {
        $seen = $out = [];
        foreach ($photos as $a) {
            if (! $title = $this->title($a)) {
                continue;
            }
            $base = $this->date($this->form($a->attachable)).'/'.self::TYPES[$this->type($a)].'/'.$title;
            // Windows tidak membedakan huruf besar / kecil pada nama file
            $n = $seen[mb_strtolower($base)] = ($seen[mb_strtolower($base)] ?? 0) + 1;
            $out[$a->id] = $base.'_'.$n.'.'.$this->extension($a);
        }

        return $out;
    }

    /**
     * Kirim ZIP langsung ke output, satu foto demi satu foto (tidak menumpuk di memori / disk server).
     *
     * @param  Collection<int, Attachment>  $photos
     */
    public function stream(Collection $photos): void
    {
        $names = $this->names($photos);
        // JPG sudah terkompres, jadi cukup disimpan apa adanya supaya cepat
        $zip = new ZipStream(defaultCompressionMethod: CompressionMethod::STORE, defaultEnableZeroHeader: false, sendHttpHeaders: false);
        $missing = [];
        foreach ($photos as $a) {
            if (! isset($names[$a->id])) {
                continue;
            }
            $data = $a->storedOn()?->get($a->path);
            if ($data === null) {
                $missing[] = $names[$a->id];

                continue;
            }
            $zip->addFile(fileName: $names[$a->id], data: $data, lastModificationDateTime: $a->created_at);
        }
        if ($missing) {
            $zip->addFile('FOTO TIDAK DITEMUKAN.txt', "File foto berikut tercatat di form, tetapi filenya tidak ada di server:\r\n\r\n".implode("\r\n", $missing)."\r\n");
        }
        $zip->finish();
    }

    private function form(?Model $parent): ?Model
    {
        return match (true) {
            $parent === null => null,
            $parent instanceof RepairReport, $parent instanceof QualityIssue => $parent,
            $parent instanceof ProductionFormProblem => $parent->item?->form,
            default => $parent->form,
        };
    }

    private function date(Model $form): ?string
    {
        return ($form instanceof QualityIssue ? $form->claim_date : $form->form_date)?->format('Y-m-d');
    }

    /** Aman untuk nama file di Windows: huruf, angka, titik; selain itu jadi tanda hubung. */
    private function clean(string $text): string
    {
        return trim(Str::limit(trim(preg_replace('/[^A-Za-z0-9.]+/', '-', Str::ascii($text)), '-.'), 40, ''), '-.');
    }

    private function extension(Attachment $a): string
    {
        return strtolower(pathinfo((string) $a->path, PATHINFO_EXTENSION)) ?: 'jpg';
    }
}
