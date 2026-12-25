<?php

namespace App\Services;

use App\Models\QualityIssue;
use Illuminate\Support\Collection;

/**
 * Angka Dashboard › Quality Issue: satu tahun dibanding tahun sebelumnya.
 * Info awal (belum ada data resmi QA) tidak dihitung.
 * Satu kasus = satu baris data claim (sama dengan "Frekuensi" di Excel); bulan mengikuti tanggal claim memo diterima QA.
 */
class QualityIssueStats
{
    private const FIELDS = ['id', 'claim_date', 'status', 'customer_name', 'machine', 'defect', 'defect_category', 'total_delivery', 'qty_claim', 'claim_kg'];

    /** @return array{year: int, month: ?int, status: ?string} */
    public function filters(array $input): array
    {
        $years = $this->years();
        $year = (int) ($input['year'] ?? 0);
        $month = (int) ($input['month'] ?? 0);
        $status = strtoupper((string) (is_string($input['status'] ?? null) ? $input['status'] : ''));

        return [
            'year' => in_array($year, $years, true) ? $year : $years[0],
            'month' => $month >= 1 && $month <= 12 ? $month : null,
            'status' => isset(QualityIssue::STATUSES[$status]) ? $status : null,
        ];
    }

    /** @return list<int> tahun yang punya data, terbaru dulu */
    public function years(bool $withInfo = false): array
    {
        $q = $withInfo ? QualityIssue::query() : QualityIssue::official();
        $min = (clone $q)->min('claim_date');
        $max = $q->max('claim_date');

        return $min ? range((int) substr($max, 0, 4), (int) substr($min, 0, 4)) : [(int) now()->year];
    }

    public function build(array $f): array
    {
        $year = $f['year'];
        $rows = QualityIssue::official()
            ->whereBetween('claim_date', [($year - 1).'-01-01', $year.'-12-31'])
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->get(self::FIELDS)
            ->groupBy(fn ($r) => $r->claim_date->year);
        $cur = $rows->get($year, collect());
        $prev = $rows->get($year - 1, collect());

        // Tahun berjalan belum lengkap: tahun lalu dibandingkan sampai bulan yang sama saja
        $through = $f['month'] ?? ($cur->max(fn ($r) => $r->claim_date->month) ?? 12);
        // Bulan sebelum data pertama = belum ada data, bukan nol kasus
        $start = (string) QualityIssue::official()->min('claim_date');
        $from = (int) substr($start, 0, 4) === $year ? (int) substr($start, 5, 2) : 1;
        $inScope = fn ($r) => $f['month'] ? $r->claim_date->month === $f['month'] : $r->claim_date->month <= $through;
        $curScope = $cur->filter($inScope);
        $prevScope = $prev->filter($inScope);

        return [
            'year' => $year,
            'month' => $f['month'],
            'from' => min($from, $through),
            'through' => $through,
            'has_prev' => $start !== '' && substr($start, 0, 7) <= sprintf('%d-%02d', $year - 1, $through),
            'total' => $this->totals($curScope),
            'prev' => $this->totals($prevScope),
            'monthly' => [
                'current' => $this->monthly($cur, $from, $f['month'] ? 12 : $through),
                'previous' => $this->monthly($prev, 1, 12),
            ],
            'defects' => $this->pareto($curScope, 'defect', 10),
            'defect_compare' => $this->compare($curScope, $prevScope),
            'customers' => $this->pareto($curScope, 'customer_name', 10),
            'machines' => $this->pareto($curScope->filter(fn ($r) => $r->machine !== null), 'machine', 10),
            'no_machine' => $curScope->whereNull('machine')->count(),
            'categories' => $this->pareto($curScope, 'defect_category', 7),
        ];
    }

    private function totals(Collection $rows): array
    {
        // rasio hanya dari kasus yang total delivery-nya diisi, supaya penyebutnya benar
        $delivered = $rows->filter(fn ($r) => $r->total_delivery > 0);

        return [
            'cases' => $rows->count(),
            'qir' => $rows->where('status', 'QIR')->count(),
            'claim' => $rows->where('status', 'CLAIM')->count(),
            'rejected' => $rows->where('status', 'DITOLAK')->count(),
            'qty' => (int) $rows->sum('qty_claim'),
            'kg' => round((float) $rows->sum('claim_kg'), 1),
            'ratio' => $delivered->isEmpty() ? null : round($delivered->sum('qty_claim') / $delivered->sum('total_delivery') * 100, 2),
            'ratio_cases' => $delivered->count(),
        ];
    }

    /** @return list<array{month: int, cases: ?int, qty: ?int}> bulan di luar $from–$through = null (belum ada data, bukan nol) */
    private function monthly(Collection $rows, int $from, int $through): array
    {
        $by = $rows->groupBy(fn ($r) => $r->claim_date->month);

        return array_map(fn ($m) => [
            'month' => $m,
            'cases' => $m < $from || $m > $through ? null : $by->get($m, collect())->count(),
            'qty' => $m < $from || $m > $through ? null : (int) $by->get($m, collect())->sum('qty_claim'),
        ], range(1, 12));
    }

    /** @return list<array{name: string, cases: int, qty: int, share: float, cumulative: float}> */
    private function pareto(Collection $rows, string $field, int $limit): array
    {
        $total = max(1, $rows->count());
        $running = 0;

        return $rows->groupBy(fn ($r) => $r->$field ?? 'Belum diisi')
            ->map(fn ($g, $name) => ['name' => (string) $name, 'cases' => $g->count(), 'qty' => (int) $g->sum('qty_claim')])
            ->sortBy([['cases', 'desc'], ['qty', 'desc'], ['name', 'asc']])
            ->take($limit)->values()
            ->map(function ($r) use ($total, &$running) {
                $running += $r['cases'];

                return $r + ['share' => round($r['cases'] / $total * 100, 1), 'cumulative' => round($running / $total * 100, 1)];
            })->all();
    }

    /** @return list<array{name: string, current: int, previous: int}> 8 defect terbanyak dari gabungan dua tahun */
    private function compare(Collection $cur, Collection $prev): array
    {
        $a = $cur->countBy('defect');
        $b = $prev->countBy('defect');

        return $a->keys()->merge($b->keys())->unique()
            ->map(fn ($name) => ['name' => (string) $name, 'current' => $a->get($name, 0), 'previous' => $b->get($name, 0)])
            ->sortByDesc(fn ($r) => $r['current'] + $r['previous'])->take(8)->values()->all();
    }
}
