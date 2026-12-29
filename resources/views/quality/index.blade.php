@php
    $monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $n = fn ($v) => $v === null ? '–' : number_format($v, 0, ',', '.');
@endphp
<x-layouts.app title="Input Quality Issue">
<x-slot:actions>
    <a href="{{ route('dashboard.qir') }}" class="btn"><x-icon name="layout-dashboard" :size="16" /><span class="hidden sm:inline">Dashboard</span></a>
    @admin
    <a href="{{ route('quality.quick') }}" class="btn btn-primary"><x-icon name="plus" :size="16" /><span class="hidden sm:inline">Input manual</span></a>
    @endadmin
</x-slot:actions>
<div class="space-y-4">
    @admin
    <form method="POST" action="{{ route('quality.import') }}" enctype="multipart/form-data" class="card card-pad grid gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center"
          x-data="{ name: '', busy: false }" @submit="busy = true">
        @csrf
        <label class="flex items-center gap-3 rounded-xl border-2 border-dashed px-4 py-4 cursor-pointer" style="border-color:var(--border-strong)">
            <x-icon name="file-spreadsheet" :size="24" :stroke="1.5" style="color:var(--muted)" />
            <span class="min-w-0">
                <span class="block text-[14px] font-medium truncate" x-text="name || 'Pilih Excel Data Claim Customer (.xlsx)'">Pilih Excel Data Claim Customer (.xlsx)</span>
                <span class="block text-[12px]" style="color:var(--muted)">File dari QA berjudul “Data Claim Customer periode bulan …”. Data yang sudah ada tidak digandakan atau ditimpa; kolom yang masih kosong dilengkapi.</span>
            </span>
            <input type="file" name="file" accept=".xlsx" class="sr-only" @change="name = $event.target.files[0]?.name || ''">
        </label>
        <button class="btn btn-primary !h-10" :disabled="!name || busy">
            <x-icon name="upload" :size="16" /><span x-show="!busy">Import Excel</span><span x-show="busy" x-cloak>Membaca file…</span>
        </button>
    </form>
    @endadmin

    <form method="GET" class="card card-pad !py-3 grid grid-cols-2 sm:flex sm:flex-wrap sm:items-end gap-2.5">
        <label class="block col-span-2 sm:flex-1 sm:min-w-[220px]"><span class="label">Cari</span>
            <input name="q" value="{{ request()->string('q') }}" class="input w-full" placeholder="Customer, defect, no. claim, no. NCR, mesin, batch"></label>
        <label class="block"><span class="label">Tahun</span>
            <select name="year" class="input w-full" onchange="this.form.submit()">
                <option value="">Semua</option>
                @foreach ($years as $y)<option value="{{ $y }}" @selected(request()->integer('year') === $y)>{{ $y }}</option>@endforeach
            </select>
        </label>
        @if (request()->integer('year'))
            <label class="block"><span class="label">Bulan</span>
                <select name="month" class="input w-full" onchange="this.form.submit()">
                    <option value="">Semua</option>
                    @foreach ($monthNames as $i => $m)<option value="{{ $i + 1 }}" @selected(request()->integer('month') === $i + 1)>{{ $m }}</option>@endforeach
                </select>
            </label>
        @endif
        <label class="block"><span class="label">Status claim</span>
            <select name="status" class="input w-full" onchange="this.form.submit()">
                <option value="">Semua</option>
                @foreach (\App\Models\QualityIssue::ALL_STATUSES as $k => $l)<option value="{{ $k }}" @selected((string) request()->string('status') === $k)>{{ $l }}</option>@endforeach
            </select>
        </label>
        <button class="btn col-span-2 sm:col-span-1"><x-icon name="search" :size="15" />Cari</button>
    </form>

    <div class="card overflow-hidden">
        <div class="px-4 py-3 text-[13px] border-b" style="color:var(--muted);border-color:var(--border)">{{ $n($issues->total()) }} kasus</div>
        <div class="overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>Tanggal</th><th>No. claim</th><th>No. NCR</th><th>Customer</th><th>Spec</th><th>Ukuran</th><th>Defect</th><th>Foto</th><th>Mesin</th><th class="num">Delivery</th><th class="num">Qty claim</th><th class="num">NG aktual</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @forelse ($issues as $i)
                    <tr>
                        <td>{{ $i->claim_date->format('d/m/Y') }}</td>
                        <td>{{ $i->claim_no ?? '–' }}</td>
                        <td>{{ $i->ncr_no ?? '–' }}</td>
                        <td class="font-medium">{{ $i->customer_name }}</td>
                        <td>{{ $i->spec ?? '–' }}</td>
                        <td>{{ $i->sizeText() }}</td>
                        <td>{{ $i->defect }}</td>
                        <td>@include('quality._photo_cell', ['issue' => $i])</td>
                        <td>{{ $i->machine ?? '–' }}</td>
                        <td class="num">{{ $n($i->total_delivery) }}</td>
                        <td class="num">{{ $n($i->qty_claim) }}</td>
                        <td class="num">{{ $n($i->qty_ng) }}</td>
                        <td><span class="chip {{ $i->statusChip() }}">{{ \App\Models\QualityIssue::ALL_STATUSES[$i->status] ?? $i->status }}</span>
                            @if (auth()->user()->isAdmin() && $same = $i->possibleMatch())<div class="mt-1 text-[12px]" style="color:var(--muted)">Ukuran sama dengan <a class="underline" href="{{ route('quality.edit', $same) }}">{{ $same->claim_no ? 'claim '.$same->claim_no : $same->customer_name }}</a> ({{ $same->customer_name }}).
                                <form method="POST" action="{{ route('quality.merge', $i) }}" class="inline" onsubmit="return confirm(@js('Gabungkan ke '.$same->auditLabel().'? Foto, catatan & isian label dipindah, lalu info awal ini dihapus.'))">@csrf<button class="underline">Gabungkan bila kasusnya sama</button></form></div>@endif</td>
                        <td class="text-right">
                            @admin
                            <a href="{{ route('quality.edit', $i) }}" class="btn !h-8"><x-icon name="pencil" :size="14" />Edit</a>
                            <form method="POST" action="{{ route('quality.destroy', $i) }}" class="inline" onsubmit="return confirm(@js('Hapus '.$i->auditLabel().($i->attachments->isNotEmpty() ? ' beserta fotonya' : '').'?'))">@csrf @method('DELETE')
                                <button class="btn btn-danger !h-8" aria-label="Hapus {{ $i->auditLabel() }}"><x-icon name="trash-2" :size="14" /></button>
                            </form>
                            @endadmin
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="14" class="text-center py-10" style="color:var(--muted)">Tidak ada kasus. Import Excel, input manual, atau ubah filter.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $issues->links() }}
</div>
</x-layouts.app>
