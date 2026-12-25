@php
    // ukuran pipa kotak "40/20" mengisi dua kolom mm, pipa bulat hanya kolom pertama
    [$size1, $size2] = array_pad(explode('/', (string) $call->diameter_mm, 2), 2, '');
    $num = fn ($v) => $v === null || $v === '' ? '' : str_replace('.', ',', (string) (float) $v);
    $rows = $call->items;
    $blank = max(0, \App\Models\MaterialRequest::MAX_BATCHES - $rows->count());
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Bon Permintaan Pipa {{ $call->machine->code }} {{ $call->order_no }}</title>
<style>
    @page { size: A4 portrait; margin: 6mm; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #e9e9ec; color: #000; font: 8.5pt/1.25 'Times New Roman', Times, serif; }
    .bar { display: flex; gap: 8px; justify-content: center; padding: 14px; font-family: system-ui, 'Segoe UI', sans-serif; }
    .bar button, .bar a { font: 600 15px system-ui, 'Segoe UI', sans-serif; padding: 11px 20px; border-radius: 8px; border: 1px solid #18181b; background: #fff; color: #18181b; text-decoration: none; cursor: pointer; }
    .bar button { background: #18181b; color: #fff; }
    .scroll { overflow-x: auto; padding: 0 12px 24px; }
    .bon { width: 198mm; margin: 0 auto; background: #fff; border: 1.5px solid #000; }
    i { font-size: .9em; }
    table { width: 100%; border-collapse: collapse; }
    .kop td { border-bottom: 1px solid #000; vertical-align: middle; }
    .kop .logo { width: 28mm; text-align: center; border-right: 1px solid #000; padding: 1mm; }
    .kop .logo img { height: 11mm; }
    .kop .pt { text-align: center; font-size: 12pt; font-weight: bold; }
    .kop .doc { width: 46mm; padding: 0; border-left: 1px solid #000; }
    .doc td { border: 0; border-bottom: 1px solid #000; font-size: 7pt; padding: .3mm 1.5mm; }
    .doc tr:last-child td { border-bottom: 0; }
    .title { text-align: center; font-size: 10.5pt; font-weight: bold; padding: 1mm; border-bottom: 1px solid #000; }
    .title i { font-weight: normal; }
    .head td { padding: .5mm 1.5mm; vertical-align: top; }
    .head .l { width: 27mm; }
    .head .v { font-family: Arial, sans-serif; font-weight: bold; }
    .ring { display: inline-block; border: 1.3px solid #000; border-radius: 50%; padding: 0 1.8mm; font-weight: bold; }
    .use { display: grid; grid-template-columns: 1fr 1.25fr; padding: 0 1.5mm 1mm; }
    .box { display: inline-block; width: 4.5mm; height: 3mm; border: 1px solid #000; margin-right: 1.5mm; line-height: 2.6mm; text-align: center; font: bold 8pt/2.6mm Arial, sans-serif; vertical-align: middle; }
    .use b { font-family: Arial, sans-serif; }
    .items th, .items td { border: 1px solid #000; text-align: center; padding: .3mm 1mm; }
    .items th { font-size: 7.5pt; }
    .items th i { font-weight: normal; }
    .items td { height: 5.2mm; font-family: Arial, sans-serif; font-size: 8.5pt; }
    .items td.t { text-align: left; }
    .items tr > :first-child { border-left: 0; }
    .items tr > :last-child { border-right: 0; }
    .sign td { width: 20%; text-align: center; vertical-align: top; padding: 1mm; }
    .sign .gap { height: 11mm; }
    .sign tr:last-child td { vertical-align: bottom; }
    .sign .who { font-family: Arial, sans-serif; font-size: 8pt; }
    .foot { border-top: 1px solid #000; padding: .5mm 1.5mm; }
    @media print {
        body { background: #fff; }
        .bar { display: none; }
        .scroll { overflow: visible; padding: 0; }
        .bon { page-break-inside: avoid; }
    }
</style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.print()">Cetak</button><a href="{{ route('material.index') }}">Kembali</a></div>
<div class="scroll"><div class="bon">
    <table class="kop"><tr>
        <td class="logo"><img src="{{ asset('spindo-logo.png') }}" alt="SPINDO"></td>
        <td class="pt">PT STEEL PIPE INDUSTRY OF INDONESIA Tbk<br>( S P I N D O )</td>
        {{-- Nomor form, revisi, dan tanggalnya tidak terbaca di foto contoh: isi di sini setelah dipastikan --}}
        <td class="doc"><table class="doc"><tr><td>Form No</td><td>:</td></tr><tr><td>Revision</td><td>:</td></tr><tr><td>Date</td><td>:</td></tr><tr><td>Page</td><td>: 1 of 1</td></tr></table></td>
    </tr></table>
    <div class="title">BON PERMINTAAN PIPA ( RESERVATION )<br><i>(PIPE REQUEST FORM) (RESERVATION)</i></div>
    <table class="head">
        <tr><td class="l">TANGGAL <i>(DATE)</i></td><td class="v">{{ $call->created_at->format('d-m-Y') }}</td><td class="l">PLANT <i>(PLANT)</i></td><td class="v">1105</td><td class="l">Dari <i>(From)</i></td><td>Warehouse</td></tr>
        <tr><td class="l">MESIN NO <i>(MACHINE NUMBER)</i></td><td class="v">{{ $call->machine->code }}</td><td class="l">NO ORDER <i>(ORDER NUMBER)</i></td><td class="v">{{ $call->order_no }}</td><td class="l">Distribusi <i>(Distribution)</i></td><td><span class="ring">Reprocessing</span> / Warehouse</td></tr>
        <tr><td class="l">SHIFT <i>(SHIFT)</i></td><td>@foreach ([1 => 'I', 2 => 'II', 3 => 'III'] as $n => $roman)<span @class(['ring' => $call->shift === $n])>{{ $roman }}</span>{{ $n < 3 ? ' / ' : '' }}@endforeach</td><td class="l">JAM KERJA <i>(WORK HOUR)</i></td><td></td><td></td><td></td></tr>
        <tr><td class="l">CUSTOMER <i>(CUSTOMER)</i></td><td class="v" colspan="5">{{ $call->customer_name }}</td></tr>
    </table>
    <div class="use">
        <div>Digunakan Untuk <i>(Used to)</i> :<br>
            @foreach (['cutting' => ['Potong Pipa', 'Pipe Cutting'], 'packing' => ['Marking & Packing', 'Marking & Packing'], 'other' => ['Lain - lain', 'Others']] as $key => [$id, $en])
                <span class="box">{{ $call->purpose === $key ? '✓' : '' }}</span>{{ $id }} <i>({{ $en }})</i>@if ($key === 'cutting' && $call->purpose === 'cutting' && $call->cut_length_mm) <b>{{ $num($call->cut_length_mm) }}</b>@endif<br>
            @endforeach
        </div>
        <div><br>Jam pengebonan pipa <i>(Pipe Request Hour)</i> : <b>{{ $call->created_at->format('H.i') }}</b><br>
            Jam penyerahan pipa <i>(Pipe Supply Hour)</i> :<br>
            Jam pengambilan sisa pipa <i>(Pipe Return Picking Hour)</i> :</div>
    </div>
    <table class="items">
        <thead>
            <tr><th rowspan="2" style="width:8mm">No.<br><i>(No)</i></th><th rowspan="2">No. Batch<br><i>(Batch Number)</i></th><th rowspan="2">KODE MATERIAL<br><i>(MATERIAL CODE)</i></th><th colspan="2">Ukuran <i>(Size)</i></th>
                <th rowspan="2">Tebal<br><i>(Thick)</i><br>(mm)</th><th rowspan="2">Panjang<br><i>(Length)</i><br>(mm)</th><th rowspan="2">Bon<br><i>(Request)</i><br>(Pcs)</th><th rowspan="2">Pakai<br><i>(Used)</i><br>(Pcs)</th><th rowspan="2">Sisa<br><i>(Return)</i><br>(Pcs)</th><th rowspan="2" style="width:32mm">Keterangan<br><i>(Description)</i></th></tr>
            <tr><th>(mm)</th><th>(mm)</th></tr>
        </thead>
        <tbody>
            @foreach ($rows as $i => $item)
                <tr><td>{{ $i + 1 }}</td><td class="t">{{ $item->batch_no }}</td><td class="t">{{ $call->material_code }}</td><td>{{ str_replace('.', ',', $size1) }}</td><td>{{ str_replace('.', ',', $size2) }}</td><td>{{ $num($call->thickness_mm) }}</td>
                    <td>{{ $item->length_mm }}</td><td>{{ $item->qty }}</td><td>{{ $item->used_qty }}</td><td>{{ $item->leftQty() }}</td><td class="t">{{ $i === 0 ? $call->note : '' }}</td></tr>
            @endforeach
            @for ($n = 0; $n < $blank; $n++)
                <tr>@for ($c = 0; $c < 11; $c++)<td></td>@endfor</tr>
            @endfor
        </tbody>
    </table>
    <table class="sign">
        <tr><td>Dibuat Oleh :<br><i>( Created By )</i></td><td>Dikeluarkan Oleh :<br><i>( Issued By )</i></td><td colspan="2">Diketahui Oleh :<br><i>( Acknowledge By )</i></td><td>Disetujui Oleh :<br><i>( Approved By )</i></td></tr>
        <tr><td class="gap" colspan="5"></td></tr>
        <tr><td><span class="who">( {{ $call->requester?->name }} )</span></td><td><span class="who">{{ $call->starter?->name }}</span><br>( Warehouse Operator )</td><td>( Reprocessing Foreman )</td><td>( Warehouse Foreman )</td><td>( Warehouse Section Head )</td></tr>
    </table>
    <div class="foot"><b>White</b> : Reprocessing &nbsp;&nbsp; <b>Yellow</b> : Warehouse</div>
</div></div>
</body>
</html>
