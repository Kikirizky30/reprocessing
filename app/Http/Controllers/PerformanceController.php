<?php

namespace App\Http\Controllers;

use App\Services\Export\DashboardExport;
use App\Services\PerformanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Dashboard › Performance Mesin: satu halaman per jenis mesin (sheet Excel GRF PERFORMANCE REPRO). */
class PerformanceController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('performance.show', array_key_first(PerformanceService::processes()));
    }

    public function show(Request $request, string $process, PerformanceService $service): View
    {
        $processes = PerformanceService::processes();
        [$label, $types, $years, $year, $month] = $this->selection($request, $process, $service);

        return view('dashboard.performance', [
            'process' => $process,
            'label' => $label,
            'types' => $types,
            'processes' => collect($processes)->map(fn ($p) => $p[0])->all(),
            'years' => $years,
            'data' => $service->data($types, $year, $month),
        ]);
    }

    /** Unduh halaman ini (jenis mesin, tahun & bulan yang sedang dibuka): tabel + grafik Excel. */
    public function export(Request $request, string $process, PerformanceService $service, DashboardExport $export): StreamedResponse
    {
        [$label, $types, , $year, $month] = $this->selection($request, $process, $service);
        $book = $export->performance($label, $types, $service->data($types, $year, $month));

        return response()->streamDownload(function () use ($book) {
            $writer = IOFactory::createWriter($book, 'Xlsx');
            $writer->setIncludeCharts(true);
            $writer->save('php://output');
        }, "performance-{$process}_$year".($month ? sprintf('-%02d', $month) : '').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @return array{0: string, 1: list<string>, 2: list<int>, 3: int, 4: ?int} nama, jenis mesin, pilihan tahun, tahun, bulan */
    private function selection(Request $request, string $process, PerformanceService $service): array
    {
        $processes = PerformanceService::processes();
        abort_unless(isset($processes[$process]), 404);
        $years = $service->years();
        $year = in_array((int) $request->input('year'), $years, true) ? (int) $request->input('year') : $years[0];
        $month = (int) $request->input('month');

        return [...$processes[$process], $years, $year, $month >= 1 && $month <= 12 ? $month : null];
    }
}
