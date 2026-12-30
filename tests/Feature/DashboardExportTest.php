<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/** Export Excel dashboard: angka sama dengan layar, grafik ikut, filter berlaku. */
class DashboardExportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create(['name' => $role, 'username' => $role, 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    private function seedData(): void
    {
        $area = Area::create(['name' => 'Area 01']);
        $a = Machine::create(['code' => 'CUTP-501', 'type' => 'CUTP', 'area_id' => $area->id]);
        $b = Machine::create(['code' => 'CUTL-501', 'type' => 'CUTL', 'area_id' => $area->id]);
        foreach ([['2026-11-23', $a, 900], ['2026-11-30', $a, 1000], ['2026-11-30', $b, 500]] as [$date, $m, $ok]) {
            DB::table('production_reports')->insert(['production_date' => $date, 'shift' => 1, 'machine_id' => $m->id, 'order_no' => '1']);
            DB::table('daily_machine_summaries')->insert(['production_date' => $date, 'shift' => 1, 'machine_id' => $m->id, 'area_id' => $area->id, 'report_count' => 1, 'ok_qty' => $ok, 'nc_qty' => 10,
                'reject_qty' => 10, 'total_cutting_qty' => $ok + 20, 'working_minutes' => 600, 'downtime_minutes' => 120, 'setup_minutes' => 60, 'cutting_minutes' => 480, 'ok_kg' => $ok, 'total_kg' => $ok + 20]);
        }
        foreach (['setup' => ['ganti panjang', 'Ganti Panjang', 'planned'], 'downtime' => ['tunggu bahan', '=Tunggu Bahan', 'unplanned']] as $cat => [$key, $name, $type]) {
            $catId = DB::table('downtime_categories')->insertGetId(['key' => $cat, 'name' => $cat === 'setup' ? 'Set Up' : 'Downtime']);
            $reason = DB::table('downtime_reasons')->insertGetId(['downtime_category_id' => $catId, 'key' => $key, 'name' => $name, 'dt_type' => $type]);
            DB::table('daily_downtime_summaries')->insert(['production_date' => '2026-11-30', 'shift' => 1, 'machine_id' => $a->id, 'area_id' => $area->id, 'downtime_reason_id' => $reason,
                'downtime_category_id' => $catId, 'minutes' => 60, 'frequency' => 1, 'occurrences' => 2]);
        }
    }

    private function book(string $url): Spreadsheet
    {
        $response = $this->get($url)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'dash').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::createReader('Xlsx')->setIncludeCharts(true)->load($path);
        unlink($path);

        return $book;
    }

    /** @return array<string, mixed> judul kolom => nilai, dari baris yang kolom A-nya $label */
    private function row(Worksheet $ws, string $label): array
    {
        $rows = $ws->toArray(null, false, false);
        $found = collect(array_slice($rows, 4))->first(fn ($r) => $r[0] === $label);
        $this->assertNotNull($found, $label.' ada di '.$ws->getTitle());

        return array_combine(array_filter($rows[3], fn ($h) => $h !== null), array_slice($found, 0, count(array_filter($rows[3], fn ($h) => $h !== null))));
    }

    public function test_production_export_matches_the_screen_and_contains_real_charts(): void
    {
        $this->seedData();
        $this->actingAs($this->user('viewer'));
        $query = ['from' => '2026-11-23', 'to' => '2026-11-30', 'period' => 'week'];
        $screen = $this->getJson(route('dashboard.data', $query))->json();
        $book = $this->book(route('dashboard.export', ['page' => 'production'] + $query));

        $this->assertSame(['Ringkasan', 'Hasil Produksi', 'Tren Kualitas', 'Per Shift', 'Per Area', 'Per Mesin', 'Customer', 'Matriks Item', 'Defect', 'Penyebab NC'], $book->getSheetNames());
        $good = $this->row($book->getSheetByName('Ringkasan'), 'Good Results (pcs)');
        $this->assertEquals([$screen['kpi']['ok'], 2400], [$good['Periode ini'], $good['Periode ini']]);
        $this->assertStringContainsString('Semua shift · Semua mesin', $book->getSheetByName('Ringkasan')->getCell('A2')->getValue());

        $trend = $book->getSheetByName('Hasil Produksi');
        $w49 = $this->row($trend, 'W49');
        $this->assertEquals([$screen['trend'][1]['ok'], 0.8], [$w49['Baik (pcs)'], $w49['Cutting time %']]);
        $this->assertEquals(900, $this->row($trend, 'W48')['Baik (pcs)']);
        $this->assertCount(2, $trend->getChartCollection());
        $this->assertSame("'Hasil Produksi'!\$C\$5:\$C\$6", $trend->getChartCollection()[0]->getPlotArea()->getPlotGroupByIndex(0)->getPlotValuesByIndex(0)->getDataSource());
        $this->assertEquals(1000, $this->row($book->getSheetByName('Per Shift'), 'Shift 1')['Baik (pcs)'] - 1400);

        $matrix = $book->getSheetByName('Matriks Item')->toArray(null, false, false);
        $this->assertSame(['Haven', 'CUTP-501'], array_slice($matrix[4], 0, 2));
        $this->assertEquals(2, $matrix[4][array_search('Ganti panjang', $matrix[3], true)]);

        // filter mesin ikut; bagian tanpa data diberi keterangan, bukan error
        $book = $this->book(route('dashboard.export', ['page' => 'production', 'machine_ids' => Machine::where('code', 'CUTL-501')->value('id')] + $query));
        $this->assertStringContainsString('Mesin CUTL-501', $book->getSheetByName('Per Mesin')->getCell('A2')->getValue());
        $this->assertSame('CUTL-501', $book->getSheetByName('Per Mesin')->getCell('A5')->getValue());
        $this->assertNull($book->getSheetByName('Per Mesin')->getCell('A6')->getValue());
        $this->assertSame('Belum ada data untuk filter ini', $book->getSheetByName('Customer')->getCell('A5')->getValue());
    }

    public function test_downtime_and_performance_exports(): void
    {
        $this->seedData();
        $this->actingAs($this->user('produksi'));
        $book = $this->book(route('dashboard.export', ['page' => 'downtime', 'from' => '2026-11-23', 'to' => '2026-11-30', 'period' => 'day']));
        $this->assertSame(['Ringkasan', 'Set Up & Downtime', 'Planned vs Unplanned', 'Pareto Planned DT', 'Pareto Unplanned DT', 'Semua Penyebab', 'Per Mesin'], $book->getSheetNames());
        $this->assertEquals(1, $this->row($book->getSheetByName('Set Up & Downtime'), '30 Nov')['Downtime (jam)']);
        $cause = $this->row($book->getSheetByName('Semua Penyebab'), '=Tunggu Bahan'); // nama berawalan "=" tetap teks, bukan rumus
        $this->assertEquals([2, 30, 'Unplanned', 'CUTP-501 (1,0 jam)'], [$cause['Kejadian'], $cause['Rata-rata menit / kejadian'], $cause['Jenis DT'], $cause['3 mesin terbesar']]);

        $book = $this->book(route('performance.export', ['process' => 'haven', 'year' => 2026, 'month' => 11]));
        $this->assertSame(['Ringkasan', 'Per Bulan 2026', 'Per Bulan 2025', 'Per Mesin 2026', 'Per Mesin 2025', 'Per Area'], $book->getSheetNames());
        $nov = $this->row($book->getSheetByName('Per Bulan 2026'), 'Nov');
        $this->assertEquals([1940, 0.8, 0.1], [$nov['Total PC'], $nov['CT%'], $nov['SU%']]);
        $this->assertNull($this->row($book->getSheetByName('Per Bulan 2026'), 'Jan')['Total PC'], 'bulan tanpa data dikosongkan');
        $this->assertCount(3, $book->getSheetByName('Per Mesin 2026')->getChartCollection());
        $this->get(route('performance.export', 'ngawur'))->assertNotFound();
    }

    public function test_export_without_any_data_and_access(): void
    {
        $this->actingAs($this->user('master'));
        foreach ([route('dashboard.export', 'production'), route('dashboard.export', 'downtime'), route('performance.export', 'haven')] as $url) {
            $this->book($url);
        }
        $this->get(route('dashboard'))->assertSee('Export Excel');
        $this->get(route('performance.show', 'haven'))->assertSee('Export Excel');

        // karu tidak bisa export, sama dengan export lain
        $this->actingAs($this->user('karu'))->get(route('dashboard.export', 'production'))->assertForbidden();
        $this->get(route('performance.export', 'haven'))->assertForbidden();
        $this->get(route('performance.show', 'haven'))->assertOk()->assertDontSee('Export Excel');
    }
}
