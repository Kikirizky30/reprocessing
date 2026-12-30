<?php

namespace App\Services\Export;

use App\Services\DashboardService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Chart\Axis;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Layout;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export dashboard Production, Downtime & Performance Mesin ke Excel: tiap bagian dashboard satu sheet berisi tabel,
 * grafiknya grafik Excel asli yang membaca tabel di sheet itu (bisa diubah / disalin ke presentasi).
 * Angka diambil dari layanan yang sama dengan layar (DashboardService / PerformanceService), tidak dihitung ulang di sini.
 */
class DashboardExport
{
    private const HEADER_ROW = 4;

    /** Lebih dari ini grafik jadi terlalu rapat untuk angka di atas batang. */
    private const MAX_LABELS = 14;

    private const BLUE = '2563EB';

    private const ORANGE = 'EA580C';

    private const RED = 'E11D48';

    private const GREEN = '0F9D76';

    private const PURPLE = '7C5CBF';

    private const FORMATS = ['text' => '@', 'int' => '#,##0', 'dec1' => '#,##0.0', 'dec3' => '#,##0.000', 'pct' => '0.0%', 'times' => '#,##0"×"'];

    private Spreadsheet $book;

    /**
     * @param  array<string, mixed>  $d  hasil DashboardService::data()
     */
    public function production(array $d): Spreadsheet
    {
        $f = $d['filters'];
        $this->start();
        $k = $d['kpi'];
        $p = $d['kpi_prev'];
        $this->summary('Dashboard Production', $f, $d['prev_range'], [
            ['Good Results (pcs)', 'int', $k['ok'], $p['ok']],
            ['Good Results (ton)', 'dec1', $k['ok_kg'] / 1000, $p['ok_kg'] / 1000],
            ['Total cutting (pcs)', 'int', $k['total'], $p['total']],
            ['Cutting time (% jam kerja)', 'pct', $k['cutting_pct'], $p['cutting_pct']],
            ['Jam kerja', 'dec1', $k['working_hours'], $p['working_hours']],
            ['Pcs / jam', 'dec1', $k['pcs_per_hour'], $p['pcs_per_hour']],
            ['Yield', 'pct', $k['yield_sap'], $p['yield_sap']],
            ['NC', 'pct', $k['nc_pct'], $p['nc_pct']],
            ['Reject', 'pct', $k['reject_pct'], $p['reject_pct']],
            ['Jumlah mesin', 'int', $k['machines'], $p['machines']],
            ['Jumlah hari', 'int', $k['days'], $p['days']],
        ]);

        $periods = $this->periodLabels(array_column($d['trend'], 'period'), $f['period']);
        $name = ['day' => 'Tanggal', 'week' => 'Minggu', 'month' => 'Bulan'][$f['period']];
        $result = [['ok', 'Baik (pcs)', 'int'], ['nc', 'NC (pcs)', 'int'], ['reject', 'Reject (pcs)', 'int'], ['total', 'Total (pcs)', 'int'],
            ['ton', 'Baik (ton)', 'dec1'], ['working_hours', 'Jam kerja', 'dec1'], ['cutting_pct', 'Cutting time %', 'pct']];
        $quality = [['nc_pct', 'NC %', 'pct'], ['reject_pct', 'Reject %', 'pct'], ['yield_sap', 'Yield %', 'pct']];
        $stack = ['type' => 'stacked', 'cols' => ['ok' => self::BLUE, 'nc' => self::ORANGE, 'reject' => self::RED], 'axis' => 'int'];
        $cutting = ['type' => 'line', 'cols' => ['cutting_pct' => self::GREEN], 'axis' => 'pct', 'title' => 'Cutting time (% jam kerja)'];
        $ton = fn (array $rows) => array_map(fn ($r) => $r + ['ton' => $r['ok_kg'] / 1000], $rows);
        $label = fn (array $rows, array $labels) => array_map(fn ($r, $l) => ['label' => $l] + $r, $rows, $labels);

        $trend = $label($ton($d['trend']), $periods);
        $this->sheet('Hasil Produksi', 'Hasil produksi per '.mb_strtolower($name), $f, [['label', $name, 'text'], ['period', 'Mulai tanggal', 'date'], ...$result], $trend,
            [['title' => 'Hasil produksi (pcs)'] + $stack, $cutting]);
        $this->sheet('Tren Kualitas', 'Yield, NC, dan Reject per '.mb_strtolower($name), $f, [['label', $name, 'text'], ['period', 'Mulai tanggal', 'date'], ...$quality], $trend, [
            ['type' => 'line', 'cols' => ['yield_sap' => self::BLUE], 'axis' => 'pct', 'title' => 'Yield %'],
            ['type' => 'bar', 'cols' => ['nc_pct' => self::ORANGE, 'reject_pct' => self::RED], 'axis' => 'pct', 'title' => 'NC % dan Reject %'],
        ]);
        $this->sheet('Per Shift', 'Hasil per shift', $f, [['label', 'Shift', 'text'], ...$result, ...$quality],
            $label($ton($d['shifts']), array_map(fn ($r) => 'Shift '.$r['shift'], $d['shifts'])), [['title' => 'Hasil per shift (pcs)'] + $stack]);
        $this->sheet('Per Area', 'Hasil per area', $f, [['label', 'Area', 'text'], ...$result, ...$quality],
            $label($ton($d['areas']), array_column($d['areas'], 'area')), [['title' => 'Hasil per area (pcs)'] + $stack]);
        $this->sheet('Per Mesin', 'Hasil per mesin', $f, [['code', 'Mesin', 'text'], ['area', 'Area', 'text'], ['building', 'Gudang', 'text'], ...$result, ['achievement', 'Capaian %', 'pct'], ...$quality],
            $ton($d['machines']), [['title' => 'Hasil per mesin (pcs)'] + $stack, ['type' => 'bar', 'title' => 'Cutting time per mesin'] + $cutting]);
        $this->sheet('Customer', '8 customer terbesar', $f, [['name', 'Customer', 'text'], ['qty', 'Baik (pcs)', 'int'], ['ton', 'Baik (ton)', 'dec1']],
            array_map(fn ($r) => $r + ['ton' => $r['kg'] / 1000], $d['customers']), [['type' => 'bar', 'cols' => ['qty' => self::BLUE], 'axis' => 'int', 'title' => 'Hasil baik per customer (pcs)']]);
        $this->matrix($d['item_matrix'], $f);
        $this->sheet('Defect', 'Jenis defect (reject)', $f, [['name', 'Defect', 'text'], ['qty', 'Reject (pcs)', 'int'], ['share', '% dari total', 'pct'], ['cumulative', '% kumulatif', 'pct']],
            $d['defect_pareto'], [['type' => 'bar', 'cols' => ['qty' => self::RED], 'axis' => 'int', 'title' => 'Reject per jenis defect (pcs)']]);
        $this->sheet('Penyebab NC', 'Penyebab NC', $f, [['name', 'Penyebab', 'text'], ['qty', 'NC (pcs)', 'int']],
            $d['nc_causes'], [['type' => 'bar', 'cols' => ['qty' => self::ORANGE], 'axis' => 'int', 'title' => 'NC per penyebab (pcs)']]);

        return $this->finish();
    }

    /**
     * @param  array<string, mixed>  $d  hasil DashboardService::data()
     */
    public function downtime(array $d): Spreadsheet
    {
        $f = $d['filters'];
        $this->start();
        $k = $d['kpi'];
        $p = $d['kpi_prev'];
        $lost = fn (array $x) => $x['downtime_hours'] + $x['setup_hours'];
        $lostPct = fn (array $x) => $x['working_hours'] > 0 ? $lost($x) / $x['working_hours'] * 100 : null;
        $this->summary('Dashboard Downtime', $f, $d['prev_range'], [
            ['Downtime (jam)', 'dec1', $k['downtime_hours'], $p['downtime_hours']],
            ['Downtime (kejadian)', 'int', $k['downtime_freq'], $p['downtime_freq']],
            ['Set Up (jam)', 'dec1', $k['setup_hours'], $p['setup_hours']],
            ['Set Up (kejadian)', 'int', $k['setup_freq'], $p['setup_freq']],
            ['Jam hilang (Set Up + Downtime)', 'dec1', $lost($k), $lost($p)],
            ['Jam hilang (% jam kerja)', 'pct', $lostPct($k), $lostPct($p)],
            ['Jam kerja', 'dec1', $k['working_hours'], $p['working_hours']],
        ]);

        $name = ['day' => 'Tanggal', 'week' => 'Minggu', 'month' => 'Bulan'][$f['period']];
        $series = function (array $periods, array $columns) use ($f): array {
            $rows = [];
            foreach ($this->periodLabels($periods, $f['period']) as $i => $label) {
                $rows[] = ['label' => $label, 'period' => $periods[$i]] + array_map(fn ($data) => $data[$i] ?? null, $columns);
            }

            return $rows;
        };
        $colors = ['setup' => self::ORANGE, 'downtime' => self::RED, 'planned' => self::BLUE, 'unplanned' => self::RED];
        $head = [['label', $name, 'text'], ['period', 'Mulai tanggal', 'date']];

        $t = $d['downtime_trend'];
        $cols = array_column($t['series'], 'data', 'key');
        $this->sheet('Set Up & Downtime', 'Jam Set Up, Downtime, dan Cutting time per '.mb_strtolower($name), $f,
            [...$head, ...array_map(fn ($s) => [$s['key'], $s['name'].' (jam)', 'dec1'], $t['series']), ['cutting', 'Cutting time (jam)', 'dec1']],
            $series($t['periods'], $cols + ['cutting' => $t['cutting']]), [
                ['type' => 'stacked', 'cols' => array_intersect_key($colors, $cols), 'axis' => 'dec1', 'title' => 'Set Up dan Downtime (jam)'],
                ['type' => 'line', 'cols' => ['cutting' => self::GREEN], 'axis' => 'int', 'title' => 'Cutting time (jam)'],
            ]);
        $t = $d['downtime_type'];
        $cols = array_column($t['series'], 'data', 'key');
        $this->sheet('Planned vs Unplanned', 'Jam Planned DT (termasuk Set Up) dan Unplanned DT per '.mb_strtolower($name), $f,
            [...$head, ...array_map(fn ($s) => [$s['key'], $s['name'].' (jam)', 'dec1'], $t['series'])], $series($t['periods'], $cols),
            [['type' => 'stacked', 'cols' => array_intersect_key($colors, $cols), 'axis' => 'dec1', 'title' => 'Planned DT dan Unplanned DT (jam)']]);
        foreach (['planned' => 'Pareto Planned DT', 'unplanned' => 'Pareto Unplanned DT'] as $key => $title) {
            $this->sheet($title, $title.' · 10 penyebab dengan jam terbesar', $f, [['name', 'Penyebab', 'text'], ['category', 'Kelompok', 'text'], ['hours', 'Jam', 'dec1'],
                ['occurrences', 'Kejadian', 'int'], ['share', '% dari total', 'pct'], ['cumulative', '% kumulatif', 'pct']], $d['downtime_pareto'][$key],
                [['type' => 'bar', 'cols' => ['hours' => $colors[$key]], 'axis' => 'dec1', 'title' => $title.' (jam)']]);
        }
        $types = ['planned' => 'Planned', 'unplanned' => 'Unplanned', 'setup' => 'Planned (Set Up)'];
        $this->sheet('Semua Penyebab', 'Semua penyebab Set Up dan Downtime', $f, [['name', 'Penyebab', 'text'], ['category', 'Kelompok', 'text'], ['type', 'Jenis DT', 'text'], ['hours', 'Jam', 'dec1'],
            ['occurrences', 'Kejadian', 'int'], ['avg_minutes', 'Rata-rata menit / kejadian', 'dec1'], ['share', '% dari kelompok', 'pct'], ['top', '3 mesin terbesar', 'text']],
            array_map(fn ($r) => $r + [
                'type' => $r['category_key'] === 'setup' ? $types['setup'] : ($types[$r['dt_type']] ?? '–'),
                'top' => implode(', ', array_map(fn ($m) => $m['code'].' ('.number_format($m['hours'], 1, ',', '.').' jam)', $r['machines'])),
            ], $d['downtime_evaluation']));
        $this->sheet('Per Mesin', 'Jam kerja, jam hilang, dan cutting time per mesin', $f, [['code', 'Mesin', 'text'], ['area', 'Area', 'text'], ['building', 'Gudang', 'text'], ['working_hours', 'Jam kerja', 'dec1'],
            ['downtime_hours', 'Set Up + Downtime (jam)', 'dec1'], ['downtime_pct', '% jam kerja', 'pct'], ['cutting_pct', 'Cutting time %', 'pct']], $d['machines'], [
                ['type' => 'bar', 'cols' => ['downtime_hours' => self::RED], 'axis' => 'dec1', 'title' => 'Set Up + Downtime per mesin (jam)'],
                ['type' => 'bar', 'cols' => ['cutting_pct' => self::GREEN], 'axis' => 'pct', 'title' => 'Cutting time per mesin'],
            ]);

        return $this->finish();
    }

    /**
     * @param  array<string, mixed>  $d  hasil PerformanceService::data()
     * @param  list<string>  $types
     */
    public function performance(string $label, array $types, array $d): Spreadsheet
    {
        $this->start();
        [$prev, $year] = $d['years'];
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $scope = $d['month'] ? $months[$d['month'] - 1] : 'Setahun penuh';
        $metrics = [['pc', 'Total PC', 'int'], ['kg', 'Total KG', 'int'], ['ct_pct', 'CT%', 'pct'], ['su_pct', 'SU%', 'pct'], ['dt_pct', 'DT%', 'pct'], ['hours', 'Jam kerja', 'dec1'], ['cut_hours', 'Jam CT', 'dec1'],
            ['kg_per_pc', 'KG/PC', 'dec3'], ['pc_per_hour', 'PC/Jam (JK)', 'dec1'], ['pc_per_cut_hour', 'PC/Jam (CT)', 'dec1'], ['kg_per_hour', 'KG/Jam (JK)', 'dec1'], ['kg_per_cut_hour', 'KG/Jam (CT)', 'dec1']];
        $charts = [
            ['type' => 'bar', 'cols' => ['pc' => self::BLUE], 'axis' => 'int', 'title' => 'Total PC'],
            ['type' => 'line', 'cols' => ['ct_pct' => self::GREEN, 'su_pct' => self::ORANGE, 'dt_pct' => self::RED], 'axis' => 'pct', 'title' => 'CT%, SU%, DT%'],
            ['type' => 'bar', 'cols' => ['pc_per_hour' => self::BLUE, 'pc_per_cut_hour' => self::PURPLE], 'axis' => 'int', 'title' => 'PC/Jam: jam kerja (JK) dan net cutting time (CT)'],
        ];
        // tanpa jam kerja = belum ada data: sel dikosongkan, bukan 0
        $clean = fn (array $r) => ($r['hours'] ?? 0) > 0 ? $r : array_diff_key($r, array_flip(array_column($metrics, 0)));
        $info = 'Mesin '.$label.' ('.implode(', ', $types).')';

        $c = $clean($d['monthly'][$year]['total']);
        $p = $clean($d['monthly'][$prev]['total']);
        $this->summary('Performance Mesin '.$label, $info.' · tahun '.$year.' dibanding '.$prev, [(string) $year, (string) $prev],
            array_map(fn ($m) => [$m[1], $m[2], $c[$m[0]] ?? null, $p[$m[0]] ?? null], $metrics));
        foreach ([$year, $prev] as $y) {
            $this->sheet("Per Bulan $y", "$label per bulan · $y", $info, [['label', 'Bulan', 'text'], ...$metrics],
                array_map(fn ($m) => ['label' => $months[$m['month'] - 1]] + $clean($m), $d['monthly'][$y]['months']), $charts, $clean($d['monthly'][$y]['total']));
        }
        foreach ([$year, $prev] as $y) {
            $this->sheet("Per Mesin $y", "$label per mesin · $y · $scope", $info, [['code', 'Mesin', 'text'], ...$metrics],
                array_map($clean, $d['machines'][$y]['rows']), $charts, $clean($d['machines'][$y]['total']));
        }
        $rows = [];
        foreach ($d['areas'] as $area) {
            foreach ([$year, $prev] as $y) {
                foreach ($area['years'][$y]['rows'] as $r) {
                    $rows[] = ['area' => $area['name'], 'year' => (string) $y] + $clean($r);
                }
            }
        }
        $this->sheet('Per Area', "$label per area dan mesin · $prev dan $year · $scope", $info, [['area', 'Area', 'text'], ['year', 'Tahun', 'text'], ['code', 'Mesin', 'text'], ...$metrics], $rows);

        return $this->finish();
    }

    // ---------------------------------------------------------------- isi sheet

    /**
     * Sheet pertama: filter yang dipakai dan kartu KPI dibanding periode sebelumnya.
     *
     * @param  array<string, mixed>|string  $filter
     * @param  array{0: string, 1: string}  $prev  rentang periode sebelumnya, atau [judul kolom sekarang, judul kolom pembanding]
     * @param  list<array{0: string, 1: string, 2: int|float|null, 3: int|float|null}>  $rows
     */
    private function summary(string $title, array|string $filter, array $prev, array $rows): void
    {
        $compare = is_array($filter)
            ? ['Periode ini', 'Periode sebelumnya ('.$this->date($prev[0]).' – '.$this->date($prev[1]).')']
            : $prev;
        $rows = array_map(function ($r) {
            [$label, $kind, $now, $before] = $r;
            // persen dibandingkan dalam poin, angka lain dalam persen perubahan (sama dengan ▲▼ di layar)
            $change = $now === null || $before === null || ($kind !== 'pct' && ! $before) ? null : ($kind === 'pct' ? $now - $before : ($now - $before) / $before * 100);

            return ['label' => $label, 'now' => $now, 'before' => $before, 'kind' => $kind,
                'change' => $change === null ? '–' : ($change >= 0 ? '+' : '−').number_format(abs($change), 1, ',', '.').($kind === 'pct' ? ' poin' : '%')];
        }, $rows);
        $ws = $this->sheet('Ringkasan', $title, $filter, [['label', 'Ringkasan', 'text'], ['now', $compare[0], 'dec1'], ['before', $compare[1], 'dec1'], ['change', 'Perubahan', 'text']], $rows);
        foreach ($rows as $i => $r) {
            $row = self::HEADER_ROW + 1 + $i;
            foreach (['B' => $r['now'], 'C' => $r['before']] as $col => $v) {
                $this->number($ws, $col.$row, $v, $r['kind']);
            }
            $ws->getStyle("D$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
        $ws->getStyle('D'.self::HEADER_ROW)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getColumnDimension('A')->setAutoSize(false)->setWidth(34);
        foreach (['B', 'C', 'D'] as $col) {
            $ws->getColumnDimension($col)->setAutoSize(false)->setWidth(24);
        }
    }

    /**
     * Satu sheet: judul, filter, tabel, lalu grafik di kanan tabel. Data kosong = tulisan "Belum ada data", tanpa grafik.
     *
     * @param  array<string, mixed>|string  $filter
     * @param  list<array{0: string, 1: string, 2: string}>  $cols  [kunci, judul kolom, jenis: text|date|int|dec1|dec3|pct|times]
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{type: string, cols: array<string, string>, axis: string, title: string}>  $charts
     * @param  array<string, mixed>|null  $total  baris total di bawah tabel (tidak ikut grafik)
     */
    private function sheet(string $name, string $title, array|string $filter, array $cols, array $rows, array $charts = [], ?array $total = null): Worksheet
    {
        $ws = new Worksheet($this->book, $name);
        $this->book->addSheet($ws);
        $ws->setShowGridlines(false);
        $ws->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $ws->setCellValueExplicit('A2', is_array($filter) ? $this->filterText($filter) : $filter, DataType::TYPE_STRING);
        $ws->getStyle('A2')->getFont()->getColor()->setARGB('FF64748B');

        $last = Coordinate::stringFromColumnIndex(count($cols));
        foreach ($cols as $i => [, $label, $kind]) {
            $cell = Coordinate::stringFromColumnIndex($i + 1).self::HEADER_ROW;
            $ws->setCellValueExplicit($cell, $label, DataType::TYPE_STRING);
            $ws->getStyle($cell)->getAlignment()->setHorizontal(in_array($kind, ['text', 'date'], true) ? Alignment::HORIZONTAL_LEFT : Alignment::HORIZONTAL_RIGHT);
        }
        $head = $ws->getStyle('A'.self::HEADER_ROW.":$last".self::HEADER_ROW);
        $head->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A8A');
        $head->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $ws->getRowDimension(self::HEADER_ROW)->setRowHeight(32);
        foreach ($cols as $i => [, $label, $kind]) {
            $longest = max([0, ...array_map(fn ($r) => $kind === 'text' ? mb_strlen((string) ($r[$cols[$i][0]] ?? '')) : 0, $rows)]);
            $ws->getColumnDimensionByColumn($i + 1)->setWidth($kind === 'text' ? min(60, max(12, $longest + 3)) : max(12, min(16, mb_strlen($label) + 2)));
        }

        if (! $rows) {
            $ws->setCellValueExplicit('A'.(self::HEADER_ROW + 1), 'Belum ada data untuk filter ini', DataType::TYPE_STRING);

            return $ws;
        }
        $row = self::HEADER_ROW;
        foreach ($rows as $r) {
            $this->row($ws, ++$row, $cols, $r);
        }
        $end = $row;
        if ($total) {
            $this->row($ws, ++$row, $cols, [$cols[0][0] => 'Total'] + $total);
            $style = $ws->getStyle("A$row:$last$row");
            $style->getFont()->setBold(true);
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        }
        $ws->getStyle('A'.(self::HEADER_ROW + 1).":$last$row")->getBorders()->getHorizontal()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFE2E8F0');
        $ws->getStyle("A$row:$last$row")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF94A3B8');
        // teks setelah kolom angka diberi jarak supaya tidak menempel
        foreach ($cols as $i => [, , $kind]) {
            if ($i && $kind === 'text' && $cols[$i - 1][2] !== 'text') {
                $col = Coordinate::stringFromColumnIndex($i + 1);
                $ws->getStyle($col.self::HEADER_ROW.":$col$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setIndent(2);
            }
        }
        $ws->freezePane('B'.(self::HEADER_ROW + 1));

        $top = self::HEADER_ROW;
        foreach ($charts as $i => $chart) {
            $this->chart($ws, $chart, $cols, $end, count($cols) + 2, $top + $i * 20, $i);
        }

        return $ws;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $cols
     * @param  array<string, mixed>  $values
     */
    private function row(Worksheet $ws, int $row, array $cols, array $values): void
    {
        foreach ($cols as $i => [$key, , $kind]) {
            $cell = Coordinate::stringFromColumnIndex($i + 1).$row;
            $v = $values[$key] ?? null;
            if ($kind === 'text') {
                $ws->setCellValueExplicit($cell, (string) ($v ?? '–'), DataType::TYPE_STRING);
            } elseif ($kind === 'date') {
                $ws->setCellValueExplicit($cell, $v ? $this->date($v) : '', DataType::TYPE_STRING);
            } else {
                $this->number($ws, $cell, $v, $kind);
            }
        }
    }

    /** Persen dari layanan bernilai 0–100; di Excel ditulis sebagai pecahan berformat % supaya bisa dihitung lagi. */
    private function number(Worksheet $ws, string $cell, int|float|null $v, string $kind): void
    {
        if ($v === null) {
            $ws->setCellValue($cell, null);

            return;
        }
        $ws->setCellValueExplicit($cell, $kind === 'pct' ? round($v / 100, 6) : $v, DataType::TYPE_NUMERIC);
        $ws->getStyle($cell)->getNumberFormat()->setFormatCode(self::FORMATS[$kind]);
    }

    /**
     * Matriks Sebaran Item: item berbeda per minggu, rata-rata dari minggu yang penuh, dan total ganti setting selama periode.
     *
     * @param  array{weeks: list<array<string, mixed>>, groups: list<array<string, mixed>>}  $m
     * @param  array<string, mixed>  $f
     */
    private function matrix(array $m, array $f): void
    {
        $cols = [['group', 'Kelompok', 'text'], ['code', 'Mesin', 'text']];
        foreach ($m['weeks'] as $i => $w) {
            $cols[] = ["w$i", $w['label'].($w['partial'] ? '*' : ''), 'int'];
        }
        $cols[] = ['avg', 'Rata-rata item / minggu', 'dec1'];
        foreach (array_values(DashboardService::SETUP_CHANGES) as $i => $label) {
            $cols[] = ["c$i", $label, 'times'];
        }
        $full = array_keys(array_filter($m['weeks'], fn ($w) => ! $w['partial'])) ?: array_keys($m['weeks']);
        $rows = [];
        foreach ($m['groups'] as $g) {
            foreach ($g['machines'] as $machine) {
                if (! $machine['total'] && ! array_sum($machine['changes'])) {
                    continue;
                }
                $row = ['group' => $g['name'], 'code' => $machine['code'], 'avg' => array_sum(array_map(fn ($i) => $machine['counts'][$i], $full)) / count($full)];
                foreach ($machine['counts'] as $i => $n) {
                    $row["w$i"] = $n;
                }
                foreach ($machine['changes'] as $i => $n) {
                    $row["c$i"] = $n;
                }
                $rows[] = $row;
            }
        }
        $ws = $this->sheet('Matriks Item', 'Matriks Sebaran Item / Efficiency Process · jumlah material berbeda per minggu (* = minggu tidak penuh)', $f, $cols, $rows);
        if (! $rows) {
            return;
        }
        // makin banyak item / ganti setting makin pekat, seperti di layar (ganti setting dibandingkan per kolom)
        $weeks = count($m['weeks']);
        $max = max([1, ...array_map(fn ($r) => max(array_map(fn ($i) => $r["w$i"], range(0, $weeks - 1))), $rows)]);
        foreach ($rows as $n => $r) {
            for ($i = 0; $i < $weeks; $i++) {
                $this->shade($ws, 3 + $i, self::HEADER_ROW + 1 + $n, $r["w$i"] / $max, [79, 63, 107]);
            }
            foreach (array_keys(array_values(DashboardService::SETUP_CHANGES)) as $i) {
                $top = max(1, ...array_column($rows, "c$i"));
                $this->shade($ws, 4 + $weeks + $i, self::HEADER_ROW + 1 + $n, $r["c$i"] / $top, [15, 118, 110]);
            }
        }
    }

    /** @param  array{0: int, 1: int, 2: int}  $rgb */
    private function shade(Worksheet $ws, int $col, int $row, float $share, array $rgb): void
    {
        if ($share <= 0) {
            return;
        }
        $p = 0.08 + $share * 0.82;
        $hex = implode('', array_map(fn ($c) => sprintf('%02X', (int) round(255 - (255 - $c) * $p)), $rgb));
        $style = $ws->getStyle(Coordinate::stringFromColumnIndex($col).$row);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF'.$hex);
        $style->getFont()->getColor()->setARGB($p > 0.55 ? 'FFFFFFFF' : 'FF0F172A');
    }

    /**
     * Grafik Excel dari kolom tabel di sheet yang sama. type: bar | stacked | line.
     *
     * @param  array{type: string, cols: array<string, string>, axis: string, title: string}  $spec
     * @param  list<array{0: string, 1: string, 2: string}>  $cols
     */
    private function chart(Worksheet $ws, array $spec, array $cols, int $end, int $left, int $top, int $index): void
    {
        $keys = array_column($cols, 0);
        $sheet = "'".str_replace("'", "''", $ws->getTitle())."'!";
        $first = self::HEADER_ROW + 1;
        $count = $end - self::HEADER_ROW;
        $labels = $values = $categories = [];
        foreach ($spec['cols'] as $key => $color) {
            $col = Coordinate::stringFromColumnIndex(array_search($key, $keys, true) + 1);
            $labels[] = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $sheet.'$'.$col.'$'.self::HEADER_ROW, null, 1);
            $categories[] = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $sheet.'$A$'.$first.':$A$'.$end, null, $count);
            $v = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER, $sheet.'$'.$col.'$'.$first.':$'.$col.'$'.$end, self::FORMATS[$spec['axis']], $count, [],
                $spec['type'] === 'line' ? 'circle' : null, $spec['type'] === 'line' ? null : $color);
            if ($spec['type'] === 'line') {
                $v->setLineColorProperties($color);
                $v->setLineStyleProperties(2.25);
                $v->getMarkerFillColor()->setColorProperties($color);
                $v->getMarkerBorderColor()->setColorProperties($color);
            }
            $values[] = $v;
        }
        $line = $spec['type'] === 'line';
        $series = new DataSeries(
            $line ? DataSeries::TYPE_LINECHART : DataSeries::TYPE_BARCHART,
            match ($spec['type']) {
                'line' => DataSeries::GROUPING_STANDARD, 'stacked' => DataSeries::GROUPING_STACKED, default => DataSeries::GROUPING_CLUSTERED
            },
            range(0, count($values) - 1), $labels, $categories, $values,
            $line ? null : DataSeries::DIRECTION_COL,
        );
        $layout = new Layout;
        if ($count * ($spec['type'] === 'bar' ? count($values) : 1) <= self::MAX_LABELS && $spec['type'] !== 'stacked') {
            $layout->setShowVal(true);
            if ($line) {
                $layout->setDLblPos('t'); // angka di atas garis, tidak menimpanya
            }
        }
        $y = new Axis;
        // persen kecil / satu garis butuh angka di belakang koma supaya label sumbunya tidak kembar
        $peak = max([0, ...array_map(fn ($key) => (float) max([0, ...array_column($ws->rangeToArray(
            Coordinate::stringFromColumnIndex(array_search($key, $keys, true) + 1).$first.':'.Coordinate::stringFromColumnIndex(array_search($key, $keys, true) + 1).$end, null, false, false), 0)]), array_keys($spec['cols']))]);
        $y->setAxisNumberProperties($spec['axis'] === 'pct' ? ($peak < 0.1 || ($line && count($values) === 1) ? '0.0%' : '0%') : '#,##0', true);
        if (! $line) {
            $y->setAxisOption('minimum', '0'); // batang selalu mulai dari 0 supaya perbandingannya jujur
        }
        $chart = new Chart('grafik'.$index.'_'.preg_replace('/\W+/', '', $ws->getTitle()), new Title($spec['title']),
            count($values) > 1 ? new Legend(Legend::POSITION_BOTTOM, null, false) : null, new PlotArea($layout, [$series]), true, DataSeries::EMPTY_AS_GAP, null, null, null, $y);
        $wide = min(22, max(10, (int) ceil($count / 3)));
        $chart->setTopLeftPosition(Coordinate::stringFromColumnIndex($left).$top);
        $chart->setBottomRightPosition(Coordinate::stringFromColumnIndex($left + $wide).($top + 19));
        $ws->addChart($chart);
        // area cetak sampai ujung grafik, supaya grafik tidak terpotong saat dicetak
        $ws->getPageSetup()->setPrintArea('A1:'.Coordinate::stringFromColumnIndex($left + $wide).max($end + 1, $top + 20));
    }

    // ---------------------------------------------------------------- helper

    private function start(): void
    {
        $this->book = new Spreadsheet;
        $this->book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $this->book->removeSheetByIndex(0);
    }

    private function finish(): Spreadsheet
    {
        foreach ($this->book->getAllSheets() as $ws) {
            $ws->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        }
        $this->book->setActiveSheetIndex(0);

        return $this->book;
    }

    private function date(string $date): string
    {
        return Carbon::parse($date)->translatedFormat('d M Y');
    }

    /**
     * Label sumbu seperti di layar: tanggal, nomor minggu ISO (W48), atau bulan. Minggu dari beberapa tahun diberi tahun.
     *
     * @param  list<string>  $periods
     * @return list<string>
     */
    private function periodLabels(array $periods, string $period): array
    {
        $dates = array_map(fn ($p) => Carbon::parse($p), $periods);
        $years = count(array_unique(array_map(fn ($d) => $d->isoWeekYear(), $dates))) > 1;

        return array_map(fn (Carbon $d) => match ($period) {
            'week' => 'W'.$d->isoWeek().($years ? " '".substr((string) $d->isoWeekYear(), 2) : ''),
            'month' => $d->translatedFormat('M y'),
            default => $d->translatedFormat('j M'),
        }, $dates);
    }

    /** @param  array<string, mixed>  $f */
    private function filterText(array $f): string
    {
        $parts = ['Periode '.$this->date($f['from']).' – '.$this->date($f['to'])];
        $parts[] = $f['shift'] ? 'Shift '.$f['shift'] : 'Semua shift';
        if ($f['building']) {
            $parts[] = $f['building'];
        }
        if ($f['area_id']) {
            $parts[] = (string) DB::table('areas')->where('id', $f['area_id'])->value('name');
        }
        if ($f['processes']) {
            $parts[] = 'Proses '.implode(', ', $f['processes']);
        }
        $parts[] = $f['machine_ids'] ? 'Mesin '.DB::table('machines')->whereIn('id', $f['machine_ids'])->orderBy('code')->pluck('code')->implode(', ') : 'Semua mesin';

        return implode(' · ', array_filter($parts));
    }
}
