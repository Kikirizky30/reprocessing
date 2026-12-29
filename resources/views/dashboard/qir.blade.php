@php
    $monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $canInput = auth()->user()->hasRole('produksi');
    $canSee = auth()->user()->hasRole('produksi', 'viewer'); // foto & daftar lengkap; Viewer hanya melihat
    $year = $data['year'];
    $prevYear = $year - 1;
    $scope = $data['month'] ? $monthNames[$data['month'] - 1] : implode(' – ', array_unique([$monthNames[$data['from'] - 1], $monthNames[$data['through'] - 1]]));
    $versus = $data['has_prev'] ? "$year dibanding $prevYear" : (string) $year;
    $n = fn ($v, $d = 0) => number_format($v, $d, ',', '.');
    $t = $data['total'];
    $p = $data['prev'];
    $kpis = [
        ['Total kasus', $n($t['cases']), $n($p['cases']), null],
        ['QIR', $n($t['qir']), $n($p['qir']), null],
        ['Claim', $n($t['claim']), $n($p['claim']), null],
        ['Ditolak', $n($t['rejected']), $n($p['rejected']), null],
        ['Qty claim (pcs)', $n($t['qty']), $n($p['qty']), null],
        ['Claim (kg)', $n($t['kg']), $n($p['kg']), null],
        ['Rasio claim', $t['ratio'] === null ? '–' : $n($t['ratio'], 2).'%', $p['ratio'] === null ? '–' : $n($p['ratio'], 2).'%',
            'Qty claim ÷ total delivery × 100, hanya dari kasus yang total delivery-nya diisi ('.$n($t['ratio_cases']).' dari '.$n($t['cases']).' kasus).'],
    ];
    $charts = [
        ['qi-month-cases', 'Kasus per bulan', "$versus · jumlah kasus"],
        ['qi-month-qty', 'Qty claim per bulan', "$versus · pcs"],
        ['qi-defects', 'Pareto defect · 10 terbanyak', "$scope $year · jumlah kasus"],
        $data['has_prev'] ? ['qi-compare', "Defect $prevYear vs $year", "$scope · 8 defect terbanyak dari dua tahun"]
            : ['qi-categories', 'Kategori defect', "$scope $year · jumlah kasus"],
        ['qi-customers', 'Customer · 10 kasus terbanyak', "$scope $year · jumlah kasus"],
        ['qi-machines', 'Mesin · 10 kasus terbanyak', "$scope $year · ".($data['no_machine'] ? $n($data['no_machine']).' kasus belum ada mesinnya' : 'jumlah kasus')],
    ];
@endphp
<x-layouts.app :title="'Dashboard · Quality Issue'">
@if ($canInput)
    <x-slot:actions>
        <a href="{{ route('quality.quick') }}" class="btn btn-primary"><x-icon name="plus" :size="16" /><span class="hidden sm:inline">Input Quality Issue</span></a>
    </x-slot:actions>
@endif
@if ($info->isNotEmpty())
    <div class="card overflow-hidden mb-4">
        <div class="card-pad flex items-center justify-between gap-3">
            <div><div class="card-title">Info awal · menunggu data QA ({{ $n($info->count()) }})</div><div class="card-sub">Belum ikut dihitung di angka dan grafik.</div></div>
            @if ($canInput)<a href="{{ route('quality.index', ['status' => 'INFO']) }}" class="btn !h-8">Lengkapi</a>@endif
        </div>
        <div class="overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>Tanggal</th><th>Customer</th><th>Problem</th>@if ($canSee)<th>Foto</th>@endif<th>Ukuran</th><th class="num">Qty temuan</th></tr></thead>
                <tbody>
                @foreach ($info->take(5) as $i)
                    <tr><td>{{ $i->claim_date->format('d/m/Y') }}</td><td class="font-medium">{{ $i->customer_name }}</td><td>{{ $i->defect }}</td>@if ($canSee)<td>@include('quality._photo_cell', ['issue' => $i])</td>@endif<td>{{ $i->sizeText() }}</td><td class="num">{{ $n($i->qty_claim) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
@if (! $hasData)
    <div class="card card-pad">
        <div class="flex flex-col items-center text-center py-12 sm:py-16 max-w-[520px] mx-auto">
            <span class="grid place-items-center w-14 h-14 rounded-2xl" style="background:var(--brand-soft);color:var(--brand)"><x-icon name="shield-check" :size="26" /></span>
            <h1 class="mt-5 text-[20px] font-semibold tracking-tight">Belum ada data Quality Issue</h1>
            <p class="mt-2 text-[14px]" style="color:var(--muted)">
                {{ $canInput ? 'Import Excel Data Claim Customer dari QA, atau input kasus satu per satu. Grafik muncul setelah data masuk.' : 'Grafik muncul setelah Supervisor memasukkan data claim customer.' }}
            </p>
            @if ($canInput)
                <div class="mt-6 flex flex-wrap justify-center gap-2">
                    <a href="{{ route('quality.index') }}" class="btn btn-primary"><x-icon name="upload" :size="16" /> Import Excel</a>
                    <a href="{{ route('quality.quick') }}" class="btn"><x-icon name="plus" :size="16" /> Input manual</a>
                </div>
            @endif
        </div>
    </div>
@else
<div class="space-y-4" x-data="qualityIssue(@js(['data' => $data, 'scope' => $scope]))">
    <form method="GET" class="card card-pad !py-3.5 flex flex-wrap items-end gap-2.5" x-ref="filter">
        <label class="block"><span class="label">Tahun</span>
            <select name="year" class="input w-[110px]" @change="$refs.filter.submit()">
                @foreach ($years as $y)<option value="{{ $y }}" @selected($y === $year)>{{ $y }}</option>@endforeach
            </select>
        </label>
        <label class="block"><span class="label">Bulan</span>
            <select name="month" class="input w-[160px]" @change="$refs.filter.submit()">
                <option value="">Semua bulan</option>
                @foreach ($monthNames as $i => $m)<option value="{{ $i + 1 }}" @selected($data['month'] === $i + 1)>{{ $m }}</option>@endforeach
            </select>
        </label>
        <label class="block"><span class="label">Status claim</span>
            <select name="status" class="input w-[130px]" @change="$refs.filter.submit()">
                <option value="">Semua</option>
                @foreach (\App\Models\QualityIssue::STATUSES as $k => $l)<option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $l }}</option>@endforeach
            </select>
        </label>
        <noscript><button class="btn">Terapkan</button></noscript>
        <div class="text-[12px] sm:ml-auto self-center" style="color:var(--muted)">{{ $scope }} {{ $year }}@if ($data['has_prev']) · pembanding: periode yang sama {{ $prevYear }}@endif</div>
    </form>

    <div class="grid gap-3 grid-cols-2 md:grid-cols-4 xl:grid-cols-7">
        @foreach ($kpis as [$label, $value, $before, $info])
            <div class="card card-pad !py-4">
                <span class="text-[12.5px] font-medium inline-flex items-center gap-1" style="color:var(--ink-2)">{{ $label }}@if ($info)<x-info-tip>{{ $info }}</x-info-tip>@endif</span>
                <div class="kpi-value mt-1.5">{{ $value }}</div>
                @if ($data['has_prev'])<div class="mt-1 text-[12px]" style="color:var(--muted)">{{ $prevYear }}: {{ $before }}</div>@endif
            </div>
        @endforeach
    </div>

    <div class="grid gap-4 grid-cols-1 xl:grid-cols-2">
        @foreach ($charts as [$id, $title, $sub])
            <div class="card card-pad">
                <div class="card-title">{{ $title }}</div>
                <div class="card-sub">{{ $sub }}</div>
                <div id="{{ $id }}" class="mt-2 min-h-[320px]"></div>
            </div>
        @endforeach
    </div>

    <div class="card overflow-hidden">
        <div class="card-pad flex items-center justify-between gap-3">
            <div class="card-title">Kasus terbaru</div>
            @if ($canSee)<a href="{{ route('quality.index') }}" class="btn !h-8">Lihat semua data</a>@endif
        </div>
        <div class="overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>Tanggal</th><th>No. claim</th><th>Customer</th><th>Ukuran</th><th>Defect</th>@if ($canSee)<th>Foto</th>@endif<th>Mesin</th><th class="num">Qty claim</th><th>Status</th></tr></thead>
                <tbody>
                @foreach ($latest as $i)
                    <tr>
                        <td>{{ $i->claim_date->format('d/m/Y') }}</td>
                        <td>{{ $i->claim_no ?? '–' }}</td>
                        <td class="font-medium">{{ $i->customer_name }}</td>
                        <td>{{ $i->sizeText() }}</td>
                        <td>{{ $i->defect }}</td>
                        @if ($canSee)<td>@include('quality._photo_cell', ['issue' => $i])</td>@endif
                        <td>{{ $i->machine ?? '–' }}</td>
                        <td class="num">{{ $n($i->qty_claim) }}</td>
                        <td><span class="chip {{ $i->statusChip() }}">{{ \App\Models\QualityIssue::STATUSES[$i->status] ?? $i->status }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif
</x-layouts.app>
