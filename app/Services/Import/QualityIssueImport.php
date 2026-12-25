<?php

namespace App\Services\Import;

use App\Models\Customer;
use App\Models\QualityIssue;
use DateInterval;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Import Excel QA "Data Claim Customer periode bulan … dengan origin problem Reprocessing"; file lain (mis. rekap "CLAIM QIR REPRO") ditolak.
 * Sheet dikenali dari baris judul & judul kolomnya, bukan namanya. Hanya origin problem Reprocessing yang diambil.
 * Bila isi antar-sheet berbeda, sheet lengkap (yang punya kolom KPI, "Sheet1 (ok)") yang dipakai; pivot di file juga memakai sheet itu.
 * Aman diulang: baris yang sudah ada tidak digandakan dan isiannya tidak ditimpa, hanya kolom yang masih kosong dilengkapi.
 */
class QualityIssueImport
{
    /** kolom => judul di Excel (sudah lewat ExcelValue::header), dicoba berurutan */
    private const COLUMNS = [
        'claim_date' => ['tanggal claim memo diterima qa'], 'ncr_date' => ['ncr dibuat actual'], 'claim_no' => ['claim no'], 'ncr_no' => ['ncr no'],
        'customer_name' => ['customer'], 'industry' => ['industry'], 'pic_qa' => ['pic qa'], 'spec' => ['spec'], 'od' => ['od'], 'thickness' => ['t'], 'length' => ['l'],
        'batch_no' => ['no batch'], 'machine' => ['mesin'], 'total_delivery' => ['total delivery'], 'delivery_kg' => ['total delivery kgs'],
        'qty_claim' => ['quantity claim pcs'], 'claim_kg' => ['kg claim'], 'qty_sorted' => ['qty sortir'], 'qty_reject' => ['qty reject'],
        'qty_ng' => ['qty ng aktual'], 'ng_kg' => ['kg ng'], 'level' => ['level catagory', 'level category'],
        'defect' => ['defect name', 'defect'], 'defect_detail' => ['defect'], 'defect_category' => ['defect cat'],
        'category' => ['kategori'], 'finding' => ['hasil pemeriksaan', 'keterangan'], 'disposition' => ['disposisi'], 'status' => ['status claim'],
        'origin' => ['origin problem'], 'kpi' => ['kpi kadep'],
    ];

    private const REQUIRED = ['claim_date', 'customer_name', 'qty_claim', 'defect', 'origin', 'status'];

    private const DECIMALS = ['delivery_kg', 'claim_kg', 'ng_kg'];

    private const INTEGERS = ['total_delivery', 'qty_claim', 'qty_sorted', 'qty_reject', 'qty_ng'];

    private const MAX = ['claim_no' => 30, 'ncr_no' => 60, 'industry' => 30, 'pic_qa' => 60, 'spec' => 60, 'od' => 30, 'machine' => 40, 'batch_no' => 60, 'level' => 20,
        'defect_detail' => 190, 'category' => 30,
        'finding' => 5000, 'disposition' => 5000];

    /** @return array{created: int, completed: int, unchanged: int, other_origin: int, errors: list<string>} */
    public function run(string $path, ?int $userId = null): array
    {
        [$sheets, $other, $errors] = $this->read($path);
        if (! $sheets) {
            throw new RuntimeException('File ini bukan Data Claim Customer. Pakai Excel dari QA yang baris pertamanya berjudul "Data Claim Customer periode bulan …".');
        }

        $result = ['created' => 0, 'completed' => 0, 'unchanged' => 0, 'other_origin' => $other, 'errors' => $errors];
        $touched = [];
        DB::transaction(function () use ($sheets, $userId, &$result, &$touched) {
            QualityIssue::withoutEvents(function () use ($sheets, $userId, &$result, &$touched) {
                $existing = QualityIssue::withTrashed()->get()->keyBy('import_key');
                foreach ($sheets as $rows) {
                    $seen = [];
                    foreach ($rows as $row) {
                        $base = QualityIssue::baseKey($row);
                        $key = $base.'#'.($seen[$base] = ($seen[$base] ?? 0) + 1);
                        if (! $issue = $existing->get($key)) {
                            $existing[$key] = QualityIssue::create($row + ['import_key' => $key, 'created_by' => $userId]);
                            $touched[$key] = 'created';

                            continue;
                        }
                        // data yang sudah dihapus di website tidak dihidupkan lagi oleh import
                        $fill = $issue->trashed() ? [] : array_filter($row, fn ($v, $k) => $v !== null && $issue->getAttribute($k) === null, ARRAY_FILTER_USE_BOTH);
                        if ($fill) {
                            $issue->update($fill);
                        }
                        $touched[$key] ??= $fill ? 'completed' : 'unchanged';
                    }
                }
            });
        });
        foreach ($touched as $what) {
            $result[$what]++;
        }

        return $result;
    }

    /** @return array{0: list<list<array<string, mixed>>>, 1: int, 2: list<string>} */
    private function read(string $path): array
    {
        $sheets = [];
        $other = 0;
        $errors = [];
        $reader = new Reader;
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $map = null;
                $titled = false;
                $rows = [];
                foreach ($sheet->getRowIterator() as $no => $row) {
                    $values = ExcelValue::rowValues($row);
                    if ($map === null) {
                        if ($no > 10) {
                            break; // bukan sheet data claim
                        }
                        $titled = $titled || preg_match('/data\s+claim\s+customer\s+periode/i', implode(' ', array_filter($values, 'is_string')));
                        $map = $titled ? $this->headerMap($values) : null;

                        continue;
                    }
                    if (ExcelValue::str($this->cell($values, $map, 'customer_name')) === null) {
                        continue;
                    }
                    if (! self::isReprocessing($this->cell($values, $map, 'origin'))) {
                        $other++;

                        continue;
                    }
                    $data = $this->row($values, $map);
                    if ($data['claim_date'] === null || $data['customer_name'] === null) {
                        $errors[] = 'Sheet '.$sheet->getName()." baris $no: tanggal claim memo tidak terbaca.";

                        continue;
                    }
                    $rows[] = $data;
                }
                if ($map !== null) {
                    $map['kpi'] ? array_unshift($sheets, $rows) : $sheets[] = $rows;
                }
            }
        } finally {
            $reader->close();
        }

        return [$sheets, $other, array_values(array_unique($errors))];
    }

    /** @return array<string, list<int>>|null kolom => indeks sel; null bila bukan baris judul */
    private function headerMap(array $values): ?array
    {
        $byHeader = [];
        foreach ($values as $i => $v) {
            if (is_string($v)) {
                $byHeader[ExcelValue::header($v)][] = $i;
            }
        }
        $map = [];
        foreach (self::COLUMNS as $field => $headers) {
            $map[$field] = array_merge(...array_map(fn ($h) => $byHeader[$h] ?? [], $headers));
        }
        foreach (self::REQUIRED as $field) {
            if (! $map[$field]) {
                return null;
            }
        }

        return $map;
    }

    /** Sel pertama yang terisi di antara kolom-kolom kandidat. */
    private function cell(array $values, array $map, string $field): mixed
    {
        foreach ($map[$field] as $i) {
            $v = $values[$i] ?? null;
            if ($v !== null && $v !== '' && ExcelValue::str($v instanceof DateInterval ? 'x' : $v) !== null) {
                return $v;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function row(array $values, array $map): array
    {
        $out = [];
        foreach (array_keys(self::COLUMNS) as $field) {
            $v = $this->cell($values, $map, $field);
            $out[$field] = match (true) {
                in_array($field, ['claim_date', 'ncr_date'], true) => ExcelValue::date($v),
                $field === 'od' => self::size($v),
                in_array($field, ['thickness', 'length'], true) => self::number(self::size($v)),
                in_array($field, self::DECIMALS, true) => ($n = self::number($v)) === null || $n <= 0 ? null : round($n, 3),
                in_array($field, self::INTEGERS, true) => ($n = self::number($v)) === null ? null : max(0, (int) round($n)),
                $v instanceof DateInterval => null,
                default => ($s = ExcelValue::str($v)) === null ? null : trim($s),
            };
        }
        unset($out['origin'], $out['kpi']); // hanya penanda baris & sheet, tidak disimpan
        $out['qty_claim'] ??= 0;
        $out['customer_name'] = Customer::normalizeName($out['customer_name']);
        $out['machine'] = QualityIssue::normalizeMachine($out['machine']);
        $out['status'] = self::status($out['status']);
        $out['defect'] = Str::limit(self::defect($out['defect'] ?? 'Lainnya'), 120, '');
        $out['defect_category'] = self::defectCategory($out['defect_category']);
        foreach (['industry', 'pic_qa'] as $f) {
            $out[$f] = $out[$f] === null ? null : Str::title($out[$f]);
        }
        foreach (self::MAX as $f => $max) {
            $out[$f] = $out[$f] === null ? null : mb_substr($out[$f], 0, $max);
        }

        return $out;
    }

    /** "Reprocessing", "Reprocesing", "Repro", "Repro cessing"; origin gabungan ("Tubing & Repro") tidak ikut, sama dengan Mapping Origin di Excel. */
    public static function isReprocessing(mixed $origin): bool
    {
        return in_array(preg_replace('/[^a-z]/', '', strtolower((string) ExcelValue::str($origin))), ['reprocessing', 'reprocesing', 'repro'], true);
    }

    private static function number(mixed $v): ?float
    {
        return $v === null || $v === '' || $v instanceof DateInterval || ExcelValue::isInvalidNumber($v) ? null : ExcelValue::num($v);
    }

    /**
     * Ukuran pipa sebagai teks angka. Sel ukuran kadang berformat jam karena salah ketik ("38:1" maksudnya 38,1)
     * atau berformat tanggal (22,2 tampil sebagai 21-Jan-1900); keduanya dikembalikan ke angkanya.
     */
    private static function size(mixed $v): ?string
    {
        if ($v instanceof DateInterval) {
            return (string) (float) (($v->days ?: $v->d) * 24 + $v->h.'.'.$v->i);
        }
        if ($v instanceof DateTimeInterface) {
            $serial = (strtotime($v->format('Y-m-d H:i:s').' UTC') - strtotime('1899-12-30 00:00:00 UTC')) / 86400;

            return $serial >= 1 ? (string) round($serial, 2) : (string) (float) ($v->format('G').'.'.(int) $v->format('i'));
        }
        if (is_int($v) || is_float($v)) {
            return (string) round($v, 2);
        }
        $s = ExcelValue::str($v);

        return $s === null ? null : preg_replace('/\s+/', '', str_replace(',', '.', $s));
    }

    private static function status(?string $v): string
    {
        $s = strtoupper((string) $v);

        return match (true) {
            str_contains($s, 'TOLAK') => 'DITOLAK', str_contains($s, 'CLAIM') => 'CLAIM', default => 'QIR',
        };
    }

    /** Huruf disamakan supaya "dent" & "Dent" jadi satu; singkatan seperti NG / VIN tetap. */
    public static function defect(string $v): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $v));

        return preg_replace_callback('/(?<![\p{L}])\p{Ll}/u', fn ($m) => mb_strtoupper($m[0]), $s);
    }

    /** "Visual Pipa", "visual", "Visuat" -> "Visual"; lebih dari satu jenis -> "Gabungan". */
    public static function defectCategory(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = strtolower($v);
        $hit = array_keys(array_filter([
            'Visual' => (bool) preg_match('/visua|vsual/', $s), 'Dimensi' => str_contains($s, 'dimensi'), 'Welding' => str_contains($s, 'weld'),
            'Packing' => str_contains($s, 'pack'), 'Qty' => str_contains($s, 'qty'),
        ]));

        return match (count($hit)) {
            0 => 'Lainnya', 1 => $hit[0], default => 'Gabungan',
        };
    }
}
