<x-layouts.app title="Info Komplain Customer">
<x-slot:actions>
    <a href="{{ route('quality.index') }}" class="btn"><x-icon name="arrow-left" :size="16" /><span class="hidden sm:inline">Daftar data</span></a>
</x-slot:actions>
<form method="POST" action="{{ route('quality.quick.store') }}" class="space-y-4 max-w-[640px]">
    @csrf
    <nav class="seg" aria-label="Jenis form"><a href="{{ route('quality.quick') }}" class="on" aria-current="page">Info singkat</a><a href="{{ route('quality.create') }}">Form lengkap</a></nav>
    <section class="card card-pad">
        <h2 class="card-title">Informasi komplain customer</h2>
        <div class="card-sub">Untuk komplain yang baru masuk. Disimpan sebagai Info awal dan belum dihitung di dashboard sampai data QA dilengkapi.</div>
        <div class="mt-3 grid gap-3 grid-cols-1 sm:grid-cols-2">
            @include('quality._field', ['name' => 'claim_date', 'type' => 'date', 'required' => true, 'label' => 'Tanggal'])
            @include('quality._field', ['name' => 'defect', 'required' => true, 'label' => 'Problem', 'placeholder' => 'mis. Diameter Over'])
            @include('quality._field', ['name' => 'customer_name', 'required' => true, 'class' => 'sm:col-span-2', 'placeholder' => 'Pilih dari daftar bila ada'])
            @include('quality._field', ['name' => 'size', 'required' => true, 'label' => 'Ukuran (OD x t x L)', 'placeholder' => 'mis. 22,2 x 1,2 x 267,5'])
            @include('quality._field', ['name' => 'qty_claim', 'type' => 'int', 'required' => true, 'label' => 'Qty temuan (pcs)'])
            <div class="sm:col-span-2">
                <label class="label" for="qi-finding">Note / detail</label>
                <textarea id="qi-finding" name="finding" rows="5" maxlength="5000" class="input w-full !h-auto py-2 @error('finding') is-invalid @enderror">{{ old('finding') }}</textarea>
                @error('finding')<div class="field-err">{{ $message }}</div>@enderror
            </div>
            <div class="sm:col-span-2">@include('quality._photos')</div>
        </div>
    </section>
    <section class="card card-pad">
        <h2 class="card-title">Label Customer Card (opsional)</h2>
        <div class="card-sub">Salin dari label di kemasan. Kosongkan yang tidak ada atau tidak terbaca.</div>
        <div class="mt-3 grid gap-3 grid-cols-1 sm:grid-cols-2">
            @include('quality._field', ['name' => 'material_code', 'placeholder' => 'mis. UAB12AOA'])
            @include('quality._field', ['name' => 'spec', 'placeholder' => 'mis. SUS 409 L'])
            @include('quality._field', ['name' => 'batch_no', 'label' => 'Batch SKF', 'placeholder' => 'mis. 5260802HDA'])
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
        <button name="again" value="1" class="btn !h-10">Simpan &amp; input lagi</button>
        <button class="btn btn-primary !h-10 min-w-[120px]">Simpan</button>
    </div>
</form>
</x-layouts.app>
