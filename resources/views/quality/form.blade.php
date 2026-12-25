@php($editing = $issue->exists)
<x-layouts.app :title="$editing ? 'Edit Quality Issue' : 'Input Quality Issue'">
<x-slot:actions>
    <a href="{{ route('quality.index') }}" class="btn"><x-icon name="arrow-left" :size="16" /><span class="hidden sm:inline">Daftar data</span></a>
</x-slot:actions>
<form method="POST" action="{{ $editing ? route('quality.update', $issue) : route('quality.store') }}" class="space-y-4 max-w-[1100px]"
      x-data="qualityForm" x-ref="form" @input="calc()">
    @csrf
    @if ($editing) @method('PUT') @endif

    @unless ($editing)
        <nav class="seg" aria-label="Jenis form"><a href="{{ route('quality.quick') }}">Info singkat</a><a href="{{ route('quality.create') }}" class="on" aria-current="page">Form lengkap</a></nav>
    @endunless
    {{-- Urutan isian sama dengan urutan kolom Excel "Data Claim Customer". Weeks, Months, Years & NG Ratio tidak diisi karena turunan kolom lain. --}}
    <section class="card card-pad">
        <h2 class="card-title">Data claim</h2>
        <div class="card-sub">Urutan isian sama dengan Excel Data Claim Customer. Origin problem otomatis Reprocessing.</div>
        <div class="mt-3 grid gap-3 grid-cols-1 sm:grid-cols-2 lg:grid-cols-4">
            @include('quality._field', ['name' => 'customer_name', 'required' => true, 'class' => 'sm:col-span-2'])
            @include('quality._field', ['name' => 'pic_qa'])
            @include('quality._field', ['name' => 'industry'])
            @include('quality._field', ['name' => 'claim_date', 'type' => 'date', 'required' => true])
            @include('quality._field', ['name' => 'ncr_date', 'type' => 'date'])
            @include('quality._field', ['name' => 'claim_no', 'placeholder' => 'mis. 2609014'])
            @include('quality._field', ['name' => 'ncr_no', 'placeholder' => 'mis. 10/NCR-SPINDO 5/IX/2026'])
        </div>
    </section>

    <section class="card card-pad">
        <h2 class="card-title">Pipa &amp; jumlah</h2>
        <div class="card-sub">Kolom kg yang dikosongkan dihitung otomatis dari OD, t, dan L.</div>
        <div class="mt-3 grid gap-3 grid-cols-2 lg:grid-cols-4">
            @include('quality._field', ['name' => 'spec'])
            @include('quality._field', ['name' => 'od', 'placeholder' => '31,8 atau 20/40'])
            @include('quality._field', ['name' => 'thickness', 'type' => 'dec'])
            @include('quality._field', ['name' => 'length', 'type' => 'dec'])
            @include('quality._field', ['name' => 'batch_no'])
            @include('quality._field', ['name' => 'machine'])
            @include('quality._field', ['name' => 'total_delivery', 'type' => 'int'])
            @include('quality._field', ['name' => 'delivery_kg', 'type' => 'dec', 'auto' => 'total_delivery'])
            @include('quality._field', ['name' => 'qty_claim', 'type' => 'int', 'required' => true])
            @include('quality._field', ['name' => 'claim_kg', 'type' => 'dec', 'auto' => 'qty_claim'])
            @include('quality._field', ['name' => 'qty_sorted', 'type' => 'int'])
            @include('quality._field', ['name' => 'qty_reject', 'type' => 'int'])
            @include('quality._field', ['name' => 'qty_ng', 'type' => 'int'])
            @include('quality._field', ['name' => 'ng_kg', 'type' => 'dec', 'auto' => 'qty_ng'])
        </div>
    </section>

    <section class="card card-pad">
        <h2 class="card-title">Defect &amp; hasil pemeriksaan</h2>
        <div class="mt-3 grid gap-3 grid-cols-1 sm:grid-cols-2 lg:grid-cols-4">
            @include('quality._field', ['name' => 'level', 'placeholder' => 'mis. Level II'])
            @include('quality._field', ['name' => 'defect', 'required' => true, 'placeholder' => 'Pilih dari daftar bila ada'])
            <div>
                <label class="label" for="qi-defect_category">Kategori defect</label>
                <select id="qi-defect_category" name="defect_category" class="input w-full">
                    <option value="">Belum diisi</option>
                    @foreach (\App\Models\QualityIssue::DEFECT_CATEGORIES as $c)<option @selected(old('defect_category', $issue->defect_category) === $c)>{{ $c }}</option>@endforeach
                </select>
                @error('defect_category')<div class="field-err">{{ $message }}</div>@enderror
            </div>
            @include('quality._field', ['name' => 'category', 'placeholder' => 'mis. Kategori 1'])
            @foreach (['finding', 'disposition'] as $name)
                <div class="sm:col-span-2">
                    <label class="label" for="qi-{{ $name }}">{{ \App\Models\QualityIssue::LABELS[$name] }}</label>
                    <textarea id="qi-{{ $name }}" name="{{ $name }}" rows="4" maxlength="5000" class="input w-full !h-auto py-2 @error($name) is-invalid @enderror">{{ old($name, $issue->$name) }}</textarea>
                    @error($name)<div class="field-err">{{ $message }}</div>@enderror
                </div>
            @endforeach
            <div>
                <label class="label" for="qi-status">Status claim *</label>
                <select id="qi-status" name="status" class="input w-full" required>
                    @foreach ($issue->status === 'INFO' ? \App\Models\QualityIssue::ALL_STATUSES : \App\Models\QualityIssue::STATUSES as $k => $l)<option value="{{ $k }}" @selected(old('status', $issue->status) === $k)>{{ $l }}</option>@endforeach
                </select>
                @if ($issue->status === 'INFO')<div class="mt-1 text-[12px]" style="color:var(--muted)">Ubah ke QIR, Claim, atau Ditolak setelah data QA lengkap.</div>@endif
                @error('status')<div class="field-err">{{ $message }}</div>@enderror
            </div>
            <div class="sm:col-span-2 lg:col-span-4">@include('quality._photos')</div>
        </div>
    </section>

    <section class="card card-pad">
        <h2 class="card-title">Label Customer Card (opsional)</h2>
        <div class="card-sub">Salin dari label di kemasan. Kosongkan yang tidak ada atau tidak terbaca.</div>
        <div class="mt-3 grid gap-3 grid-cols-1 sm:grid-cols-2 lg:grid-cols-4">
            @include('quality._field', ['name' => 'material_code', 'placeholder' => 'mis. UAB12AOA'])
            @include('quality._field', ['name' => 'order_no', 'placeholder' => 'mis. 500000442887'])
            @include('quality._field', ['name' => 'production_date', 'type' => 'date'])
            @include('quality._field', ['name' => 'operator_name'])
            @include('quality._field', ['name' => 'heat_no'])
            @include('quality._field', ['name' => 'mechanical_test'])
            @include('quality._field', ['name' => 'label_qty', 'type' => 'int'])
            @include('quality._field', ['name' => 'label_no', 'placeholder' => 'mis. 4002204615'])
        </div>
    </section>

    <div class="flex flex-wrap justify-end gap-2">
        <a href="{{ route('quality.index') }}" class="btn !h-10">Batal</a>
        @unless ($editing)<button name="again" value="1" class="btn !h-10">Simpan &amp; input lagi</button>@endunless
        <button class="btn btn-primary !h-10 min-w-[120px]">Simpan</button>
    </div>
</form>
</x-layouts.app>
