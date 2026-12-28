<x-layouts.app title="Unduh Foto">
@php
    $total = $rows->flatten(1);
    $mb = fn ($photos) => number_format($photos->sum('size') / 1048576, 1, ',', '.').' MB';
@endphp
<div class="space-y-4">
    <form method="GET" action="{{ route('forms.photos.index') }}" class="card card-pad !py-3 flex flex-wrap items-end gap-2.5">
        <label class="block"><span class="label">Dari</span><input type="date" name="from" value="{{ $from }}" class="input" required></label>
        <label class="block"><span class="label">Sampai</span><input type="date" name="to" value="{{ $to }}" class="input" required></label>
        <button class="btn">Terapkan</button>
        <span class="text-[12.5px] self-center" style="color:var(--muted)">Paling lama {{ \App\Services\Export\PhotoExport::MAX_DAYS }} hari sekali unduh.</span>
    </form>

    <div class="card">
        @if ($total->isEmpty())
            <div class="card-pad text-center py-12">
                <div class="text-[15px] font-semibold">Belum ada foto pada tanggal ini</div>
                <p class="text-[13px] mt-1" style="color:var(--muted)">Pilih tanggal lain, lalu klik Terapkan.</p>
            </div>
        @else
            <div class="card-pad !py-3 border-b flex flex-wrap items-center gap-3" style="border-color:var(--border)">
                <div class="min-w-0 flex-1">
                    <div class="card-title">{{ number_format($total->count(), 0, ',', '.') }} foto · {{ $mb($total) }}</div>
                    <div class="card-sub">Satu file ZIP, dibagi per tanggal dan jenis form. Nama filenya sudah berisi judul foto.</div>
                </div>
                <a href="{{ route('forms.photos.download', compact('from', 'to')) }}" class="btn btn-primary"><x-icon name="download" :size="16" />Unduh semua</a>
            </div>
            <ul>
                @foreach (\App\Services\Export\PhotoExport::TYPES as $key => $label)
                    @continue(! $rows->has($key))
                    <li class="flex flex-wrap items-center gap-3 px-4 sm:px-5 py-3.5 border-b" style="border-color:var(--border)">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14.5px] font-semibold">{{ $label }}</span>
                            <span class="block text-[12.5px]" style="color:var(--muted)">{{ $rows[$key]->count() }} foto · {{ $mb($rows[$key]) }}</span>
                            <span class="block text-[12.5px] mt-0.5 break-all" style="color:var(--ink-2)">Contoh: {{ basename($names[$rows[$key]->first()->id]) }}</span>
                        </span>
                        <a href="{{ route('forms.photos.download', ['from' => $from, 'to' => $to, 'type' => $key]) }}" class="btn" aria-label="Unduh foto {{ $label }}"><x-icon name="download" :size="16" />Unduh</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
</x-layouts.app>
