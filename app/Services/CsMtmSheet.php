<?php

namespace App\Services;

use App\Models\Machine;

/**
 * Check sheet incoming CS MTM (resources/templates/cs-mtm.xlsx) untuk mesin EXSW. Karu memilih tebal pipa dulu: 5,3 mm (K0JA)
 * atau 6,3 mm (K81); standar & judge mengikuti tebal itu. Karu mengisi kolom J–U kertas: satu hasil ukur (angka desimal, kolom "1") + judge OK / NG
 * untuk setiap titik item 1–10 (wajib; judge otomatis dari batas toleransi), dan judge item appearance 11–15 (opsional).
 *
 * Disimpan di evaluation_checks.check_sheet:
 * ['thickness' => '5.3' | '6.3', 'dimension' => ['1ac' => ['values' => [26.5], 'judge' => 'OK'], …], 'appearance' => ['11' => 'OK' | 'NG' | null, …]]
 */
class CsMtmSheet
{
    /** Jenis mesin (config production.machine_types) yang memakai check sheet ini. */
    public const MACHINE_TYPE = 'exs';

    /** Jumlah hasil ukur per titik (kertas menyediakan 5 kolom, pabrik cukup mengisi 1). */
    public const SAMPLES = 1;

    public const JUDGES = ['OK', 'NG'];

    public const MAX_VALUE = 10000;

    /** Tebal pipa untuk data lama yang disimpan sebelum ada pilihan tebal (saat itu hanya ada standar 5,3 mm). */
    public const LEGACY_THICKNESS = '5.3';

    /**
     * Standar per tebal pipa (mm). 5,3 = lembar "CONTOH CHECK SHEET (6)"; 6,3 = lembar 02/CS/MTM/I/2023 yang ditandatangani
     * (OD Center 31,8 ± 0,20 & Panjang Expand +4 / 0; lembar "t6,3 (rev)" di template masih memakai angka lama).
     * min / max = batas toleransi (inklusif, null = tanpa batas) untuk judge otomatis.
     * points: [label titik, baris Excel]; titik tanpa label = satu baris gabungan di kertas. appearance_row = baris Excel item 11.
     *
     * @var array<string, array{part: string, doc: string, appearance_row: int, dimensions: list<array{no: string, item: string, nominal: string, tolerance: string, instrument: string, min: ?float, max: ?float, points: list<array{0: string, 1: int}>}>}>
     */
    private const STANDARDS = [
        '5.3' => [
            'part' => 'STEM, STEERING K0JA', 'doc' => '01/CS/MTM/I/2023', 'appearance_row' => 35,
            'dimensions' => [
                ['no' => '1', 'item' => 'OD Swaging', 'nominal' => '26,5', 'tolerance' => '± 0,5', 'instrument' => 'Caliper', 'min' => 26.0, 'max' => 27.0, 'points' => [['a-c', 8], ['b-d', 9]]],
                ['no' => '2', 'item' => 'OD Center', 'nominal' => '32', 'tolerance' => '± 0,25', 'instrument' => 'Caliper', 'min' => 31.75, 'max' => 32.25, 'points' => [['a-c', 10], ['b-d', 11]]],
                ['no' => '3', 'item' => 'OD Expand', 'nominal' => '34,8', 'tolerance' => '+0,5 / 0', 'instrument' => 'Caliper', 'min' => 34.8, 'max' => 35.3, 'points' => [['a-c', 12], ['b-d', 13]]],
                ['no' => '4', 'item' => 'Panjang Expand', 'nominal' => '45', 'tolerance' => '+3 / 0', 'instrument' => 'Caliper', 'min' => 45.0, 'max' => 48.0, 'points' => [['', 14]]],
                ['no' => '5', 'item' => 'Panjang Swaging', 'nominal' => '85', 'tolerance' => '+1 / 0', 'instrument' => 'Caliper', 'min' => 85.0, 'max' => 86.0, 'points' => [['', 16]]],
                ['no' => '6a', 'item' => 'Panjang Total', 'nominal' => '292', 'tolerance' => '+1 / -0,5', 'instrument' => 'Caliper', 'min' => 291.5, 'max' => 293.0, 'points' => [['', 18]]],
                ['no' => '6b', 'item' => 'Panjang Area Welding', 'nominal' => '291', 'tolerance' => 'Min', 'instrument' => 'Caliper', 'min' => 291.0, 'max' => null, 'points' => [['', 20]]],
                ['no' => '7', 'item' => 'Tebal Area Swaging', 'nominal' => '5,4', 'tolerance' => 'Min', 'instrument' => 'Micrometer', 'min' => 5.4, 'max' => null, 'points' => [['a', 22], ['b', 23], ['c', 24], ['d', 25]]],
                ['no' => '8', 'item' => 'Tebal Area Expand', 'nominal' => '4,7', 'tolerance' => 'Min', 'instrument' => 'Micrometer', 'min' => 4.7, 'max' => null, 'points' => [['a', 26], ['b', 27], ['c', 28], ['d', 29]]],
                ['no' => '9', 'item' => 'Coaxialitas Area Swaging', 'nominal' => '0,2', 'tolerance' => 'Max', 'instrument' => 'Dial', 'min' => null, 'max' => 0.2, 'points' => [['', 30]]],
                ['no' => '10', 'item' => 'Coaxialitas Area Expand', 'nominal' => '0,25', 'tolerance' => 'Max', 'instrument' => 'Dial', 'min' => null, 'max' => 0.25, 'points' => [['', 32]]],
            ],
        ],
        '6.3' => [
            'part' => 'STEM, STEERING K81', 'doc' => '02/CS/MTM/I/2023', 'appearance_row' => 33,
            'dimensions' => [
                ['no' => '1', 'item' => 'OD Swaging', 'nominal' => '26,5', 'tolerance' => '± 0,5', 'instrument' => 'Caliper', 'min' => 26.0, 'max' => 27.0, 'points' => [['a-c', 8], ['b-d', 9]]],
                ['no' => '2', 'item' => 'OD Center', 'nominal' => '31,8', 'tolerance' => '± 0,20', 'instrument' => 'Caliper', 'min' => 31.6, 'max' => 32.0, 'points' => [['a-c', 10], ['b-d', 11]]],
                ['no' => '3', 'item' => 'OD Expand', 'nominal' => '34,4', 'tolerance' => 'Min', 'instrument' => 'Caliper', 'min' => 34.4, 'max' => null, 'points' => [['a-c', 12], ['b-d', 13]]],
                ['no' => '4', 'item' => 'Panjang Expand', 'nominal' => '46', 'tolerance' => '+4 / 0', 'instrument' => 'Caliper', 'min' => 46.0, 'max' => 50.0, 'points' => [['', 14]]],
                ['no' => '5', 'item' => 'Panjang Swaging', 'nominal' => '86', 'tolerance' => '+1 / 0', 'instrument' => 'Caliper', 'min' => 86.0, 'max' => 87.0, 'points' => [['', 16]]],
                ['no' => '6', 'item' => 'Panjang Total', 'nominal' => '294', 'tolerance' => '± 1', 'instrument' => 'Caliper', 'min' => 293.0, 'max' => 295.0, 'points' => [['', 18]]],
                ['no' => '7', 'item' => 'Tebal Area Swaging', 'nominal' => '6,9', 'tolerance' => 'Min', 'instrument' => 'Micrometer', 'min' => 6.9, 'max' => null, 'points' => [['a', 20], ['b', 21], ['c', 22], ['d', 23]]],
                ['no' => '8', 'item' => 'Tebal Area Expand', 'nominal' => '5,8', 'tolerance' => 'Min', 'instrument' => 'Micrometer', 'min' => 5.8, 'max' => null, 'points' => [['a', 24], ['b', 25], ['c', 26], ['d', 27]]],
                ['no' => '9', 'item' => 'Coaxialitas Area Swaging', 'nominal' => '0,2', 'tolerance' => 'Max', 'instrument' => 'Dial', 'min' => null, 'max' => 0.2, 'points' => [['', 28]]],
                ['no' => '10', 'item' => 'Coaxialitas Area Expand', 'nominal' => '0,25', 'tolerance' => 'Max', 'instrument' => 'Dial', 'min' => null, 'max' => 0.25, 'points' => [['', 30]]],
            ],
        ],
    ];

    /** @var list<array{no: string, item: string, standard: string}> */
    private const APPEARANCE = [
        ['no' => '11', 'item' => 'Crack or Flaws', 'standard' => 'No Harmfull Crack or Flaws'],
        ['no' => '12', 'item' => 'Rust', 'standard' => 'No Rust'],
        ['no' => '13', 'item' => 'Burrs', 'standard' => 'No Burrs'],
        ['no' => '14', 'item' => 'Scratch', 'standard' => 'No Scratch'],
        ['no' => '15', 'item' => 'Dent', 'standard' => 'No Dent'],
    ];

    /** Apakah pengecekan di mesin ini memakai check sheet CS MTM (mesin EXSW). */
    public static function appliesTo(?string $machineCode): bool
    {
        return $machineCode !== null && Machine::formType($machineCode) === self::MACHINE_TYPE;
    }

    /** @return list<string> */
    public static function thicknesses(): array
    {
        return array_map('strval', array_keys(self::STANDARDS));
    }

    /** Tebal pipa check sheet tersimpan; data lama tanpa tebal = 5,3 mm. */
    public static function thicknessOf(?array $sheet): string
    {
        $t = $sheet['thickness'] ?? null;

        return is_string($t) && isset(self::STANDARDS[$t]) ? $t : self::LEGACY_THICKNESS;
    }

    /** Mis. "5,3 mm". */
    public static function thicknessLabel(string $thickness): string
    {
        return str_replace('.', ',', $thickness).' mm';
    }

    /** Keterangan lembar, mis. "Tebal 5,3 mm · STEM, STEERING K0JA · 01/CS/MTM/I/2023". */
    public static function sheetLabel(?array $sheet): string
    {
        $t = self::thicknessOf($sheet);

        return 'Tebal '.self::thicknessLabel($t).' · '.self::STANDARDS[$t]['part'].' · '.self::STANDARDS[$t]['doc'];
    }

    /**
     * Titik ukur dimensi (satu baris input): kunci unik, nomor item, nama item, titik, baris Excel,
     * first = baris pertama item (untuk rowspan), span = jumlah titik item.
     *
     * @return list<array{key: string, no: string, item: string, nominal: string, tolerance: string, instrument: string, min: ?float, max: ?float, point: string, row: int, first: bool, span: int}>
     */
    public static function rows(string $thickness): array
    {
        $rows = [];
        foreach (self::STANDARDS[$thickness]['dimensions'] as $d) {
            foreach ($d['points'] as $i => [$point, $row]) {
                $rows[] = [
                    'key' => $d['no'].str_replace('-', '', $point),
                    'no' => $d['no'], 'item' => $d['item'], 'nominal' => $d['nominal'], 'tolerance' => $d['tolerance'], 'instrument' => $d['instrument'],
                    'min' => $d['min'], 'max' => $d['max'],
                    'point' => $point, 'row' => $row, 'first' => $i === 0, 'span' => count($d['points']),
                ];
            }
        }

        return $rows;
    }

    /** @return list<array{no: string, item: string, standard: string, row: int}> */
    public static function appearance(string $thickness): array
    {
        return array_map(
            fn (array $a, int $i) => $a + ['row' => self::STANDARDS[$thickness]['appearance_row'] + $i],
            self::APPEARANCE,
            array_keys(self::APPEARANCE),
        );
    }

    /** Definisi untuk form (Alpine). */
    public static function config(): array
    {
        return [
            'type' => self::MACHINE_TYPE, 'appearance' => self::APPEARANCE, 'samples' => self::SAMPLES, 'legacy' => self::LEGACY_THICKNESS,
            'standards' => array_map(fn (string $t) => [
                'thickness' => $t, 'label' => self::thicknessLabel($t), 'rows' => self::rows($t),
                'part' => self::STANDARDS[$t]['part'], 'doc' => self::STANDARDS[$t]['doc'],
            ], self::thicknesses()),
        ];
    }

    /**
     * Judge otomatis satu titik: OK bila semua hasil ukur di dalam batas toleransi (inklusif), selain itu NG.
     *
     * @param  array{min: ?float, max: ?float}  $row
     * @param  list<float>  $values
     */
    public static function judge(array $row, array $values): string
    {
        foreach ($values as $v) {
            $v = round((float) $v, 2);
            if (($row['min'] !== null && $v < $row['min']) || ($row['max'] !== null && $v > $row['max'])) {
                return 'NG';
            }
        }

        return 'OK';
    }

    /** Label titik untuk pesan / tampilan, mis. "1 OD Swaging a-c". */
    public static function rowLabel(array $row): string
    {
        return trim($row['no'].' '.$row['item'].' '.$row['point']);
    }

    /** Label satu hasil ukur, mis. "1 OD Swaging a-c" (atau "… no. 2" bila lebih dari satu sampel). */
    private static function sampleLabel(array $row, int $n): string
    {
        return self::rowLabel($row).(self::SAMPLES > 1 ? ' no. '.($n + 1) : '');
    }

    /**
     * Periksa isian check sheet; kunci error relatif ke $prefix (mis. "checks.0.check_sheet").
     * Tebal pipa wajib dipilih dulu karena menentukan standarnya. Item 1–10: hasil ukur wajib angka desimal ≥ 0 (maks. 2 angka di belakang koma); judge dihitung otomatis.
     * Appearance 11–15: judge opsional, bila diisi harus OK / NG.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $sheet, string $prefix): array
    {
        if (! is_array($sheet)) {
            return [$prefix => 'Check sheet CS MTM wajib diisi untuk mesin EXSW.'];
        }
        $thickness = $sheet['thickness'] ?? null;
        if (! is_string($thickness) || ! isset(self::STANDARDS[$thickness])) {
            return ["$prefix.thickness" => 'Pilih tebal pipa dulu ('.implode(' atau ', array_map([self::class, 'thicknessLabel'], self::thicknesses())).').'];
        }
        $errors = [];
        foreach (self::rows($thickness) as $row) {
            $entry = $sheet['dimension'][$row['key']] ?? null;
            $values = is_array($entry['values'] ?? null) ? array_values($entry['values']) : [];
            for ($n = 0; $n < self::SAMPLES; $n++) {
                $key = "$prefix.dimension.{$row['key']}.values.$n";
                $v = $values[$n] ?? null;
                $v = is_string($v) ? str_replace(',', '.', trim($v)) : $v;
                if ($v === null || $v === '') {
                    $errors[$key] = self::sampleLabel($row, $n).' wajib diisi.';
                } elseif (! is_numeric($v) || ! preg_match('/^\d+(\.\d{1,2})?$/', (string) $v)) {
                    $errors[$key] = self::sampleLabel($row, $n).' harus angka desimal ≥ 0, maks. 2 angka di belakang koma (mis. 26,45).';
                } elseif ((float) $v > self::MAX_VALUE) {
                    $errors[$key] = self::sampleLabel($row, $n).' maksimal '.self::MAX_VALUE.'.';
                }
            }
        }
        foreach (self::APPEARANCE as $a) {
            $judge = $sheet['appearance'][$a['no']] ?? null;
            if ($judge !== null && $judge !== '' && ! in_array($judge, self::JUDGES, true)) {
                $errors["$prefix.appearance.{$a['no']}"] = 'Judge '.$a['no'].' '.$a['item'].' harus OK / NG.';
            }
        }

        return $errors;
    }

    /**
     * Bentuk bersih untuk disimpan (hanya kunci yang dikenal, angka sebagai float, judge dihitung dari batas toleransi,
     * isian judge dari form diabaikan). Panggil setelah errors() kosong.
     *
     * @return array{thickness: string, dimension: array<string, array{values: list<float>, judge: string}>, appearance: array<string, ?string>}
     */
    public static function normalize(array $sheet): array
    {
        $thickness = self::thicknessOf($sheet);
        $out = ['thickness' => $thickness, 'dimension' => [], 'appearance' => []];
        foreach (self::rows($thickness) as $row) {
            $entry = $sheet['dimension'][$row['key']];
            $values = array_map(fn ($v) => (float) str_replace(',', '.', (string) $v), array_slice(array_values($entry['values']), 0, self::SAMPLES));
            $out['dimension'][$row['key']] = ['values' => $values, 'judge' => self::judge($row, $values)];
        }
        foreach (self::APPEARANCE as $a) {
            $judge = $sheet['appearance'][$a['no']] ?? null;
            $out['appearance'][$a['no']] = in_array($judge, self::JUDGES, true) ? $judge : null;
        }

        return $out;
    }

    /** Titik / item yang dinilai NG, mis. ["1 OD Swaging a-c", "12 Rust"]. */
    public static function ngPoints(?array $sheet): array
    {
        if (! $sheet) {
            return [];
        }
        $ng = [];
        foreach (self::rows(self::thicknessOf($sheet)) as $row) {
            if (($sheet['dimension'][$row['key']]['judge'] ?? null) === 'NG') {
                $ng[] = self::rowLabel($row);
            }
        }
        foreach (self::APPEARANCE as $a) {
            if (($sheet['appearance'][$a['no']] ?? null) === 'NG') {
                $ng[] = $a['no'].' '.$a['item'];
            }
        }

        return $ng;
    }

    /** Ringkasan satu baris untuk riwayat / export lain, mis. "OK semua" atau "NG: 1 OD Swaging a-c". */
    public static function summary(?array $sheet): ?string
    {
        if (! $sheet) {
            return null;
        }
        $ng = self::ngPoints($sheet);

        return $ng ? 'NG: '.implode(', ', $ng) : 'OK semua';
    }

    /** Semua isian dalam satu teks (untuk riwayat perubahan), mis. "Tebal 5,3 mm; 1 OD Swaging a-c: 26,5 OK; …". */
    public static function auditText(?array $sheet): ?string
    {
        if (! $sheet) {
            return null;
        }
        $parts = ['Tebal '.self::thicknessLabel(self::thicknessOf($sheet))];
        foreach (self::rows(self::thicknessOf($sheet)) as $row) {
            $e = $sheet['dimension'][$row['key']] ?? null;
            $parts[] = self::rowLabel($row).': '.implode('/', array_map([self::class, 'number'], $e['values'] ?? [])).' '.($e['judge'] ?? '–');
        }
        foreach (self::APPEARANCE as $a) {
            if ($judge = $sheet['appearance'][$a['no']] ?? null) {
                $parts[] = $a['no'].' '.$a['item'].': '.$judge;
            }
        }

        return implode('; ', $parts);
    }

    /** Angka hasil ukur untuk tampilan (koma desimal, tanpa nol di belakang). */
    public static function number(mixed $v): string
    {
        return $v === null ? '–' : rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
    }
}
