<x-layouts.app title="Permintaan Bahan Baku">
<div class="space-y-4" x-data x-init="$store.material.start(@js(route('material.data')))">
    @if ($canRequest)
        <form method="POST" action="{{ route('material.store') }}" class="card card-pad karu max-w-[760px]"
              x-data="materialForm({ url: @js(route('schedules.search')), machines: @js($machines->pluck('code', 'id')), old: @js(array_values((array) old('items', []))), errors: @js($errors->getMessages()) })"
              @submit="sending = true" @pageshow.window="sending = false">
            @csrf
            <h2 class="card-title">Bon permintaan pipa</h2>
            <div class="card-sub">Alarm di warehouse berbunyi terus sampai Karu mengisi Pakai dan menekan Selesai.</div>
            <template x-for="(it, i) in items" :key="it.key">
                <fieldset class="mt-3 rounded-xl border p-3 min-w-0" style="border-color:var(--border)">
                    <div class="flex items-center justify-between gap-3 mb-2 min-h-[32px]" x-show="items.length > 1">
                        <span class="text-[13.5px] font-semibold" x-text="'Permintaan ' + (i + 1)"></span>
                        <button type="button" class="btn btn-danger" @click="items.splice(i, 1); errors = {}"><x-icon name="trash-2" :size="15" />Hapus</button>
                    </div>
                    <div class="grid gap-3 grid-cols-1 sm:grid-cols-2">
                        <label class="block"><span class="label">Mesin *</span>
                            <select :name="`items[${i}][machine_id]`" class="input" :class="err(i, 'machine_id') && 'is-invalid'" required x-model="it.machineId" @change="changeMachine(it)">
                                <option value="">Pilih mesin</option>
                                @foreach ($machines as $m)<option value="{{ $m->id }}">{{ $m->code }}</option>@endforeach
                            </select>
                            <span class="field-err block" x-text="err(i, 'machine_id')"></span></label>
                        <div class="grid gap-3 grid-cols-2">
                            <label class="block"><span class="label">Shift *</span>
                                <select :name="`items[${i}][shift]`" class="input" :class="err(i, 'shift') && 'is-invalid'" required x-model="it.shift">
                                    <option value="1">I</option><option value="2">II</option><option value="3">III</option>
                                </select>
                                <span class="field-err block" x-text="err(i, 'shift')"></span></label>
                            <label class="block"><span class="label">Digunakan untuk *</span>
                                <select :name="`items[${i}][purpose]`" class="input" :class="err(i, 'purpose') && 'is-invalid'" required x-model="it.purpose">
                                    @foreach (\App\Models\MaterialRequest::PURPOSES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                </select>
                                <span class="field-err block" x-text="err(i, 'purpose')"></span></label>
                        </div>

                        <div class="sm:col-span-2 min-w-0" x-show="it.machineId">
                            <span class="label">No. PRO *</span>
                            <input type="hidden" :name="`items[${i}][schedule_id]`" :value="it.picked?.id || ''">
                            <input type="hidden" :name="`items[${i}][order_no]`" :value="it.picked?.order_no || ''">
                            <div x-show="it.picked" class="rounded-xl border p-3 flex items-start gap-3" style="border-color:var(--ink-2)">
                                <div class="min-w-0 flex-1">
                                    <div class="font-semibold tabular-nums" x-text="it.picked?.order_no"></div>
                                    <div class="text-[13px]" x-text="detail(it.picked)"></div>
                                </div>
                                <button type="button" class="btn" @click="it.picked = null; load(it)">Ganti</button>
                            </div>
                            <div x-show="!it.picked">
                                <input type="search" class="input" x-model="it.q" @input.debounce.250ms="load(it)" @keydown.enter.prevent placeholder="Cari No. PRO / customer / kode material" aria-label="Cari No. PRO">
                                <div class="mt-2 rounded-xl border overflow-y-auto max-h-[280px]" style="border-color:var(--border)">
                                    <template x-for="r in it.rows" :key="r.id">
                                        <button type="button" class="combo-item !items-start !py-2 w-full text-left" @click="pick(it, r)">
                                            <span class="min-w-0 flex-1">
                                                <span class="block font-semibold tabular-nums"><span x-text="r.order_no"></span> <span class="font-normal text-[12px]" style="color:var(--muted)" x-text="(r.machine || 'mesin belum ada') + ' · ' + r.date.split('-').reverse().join('/')"></span></span>
                                                <span class="block text-[12.5px]" x-text="detail(r)"></span>
                                            </span>
                                        </button>
                                    </template>
                                    <div class="p-3 text-[13px]" style="color:var(--muted)" x-show="it.loading && !it.rows.length">Mencari…</div>
                                    <div class="p-3 text-[13px]" style="color:var(--bad)" x-show="it.failed">Gagal memuat schedule. Cek koneksi lalu coba lagi.</div>
                                    <div class="p-3 text-[13px]" style="color:var(--muted)" x-show="!it.loading && !it.failed && !it.rows.length">PRO tidak ditemukan di schedule. Ketik No. PRO untuk mencari di semua mesin.</div>
                                </div>
                            </div>
                            <span class="field-err block" x-text="err(i, 'schedule_id')"></span>
                        </div>

                        <div class="sm:col-span-2 min-w-0">
                            <div class="flex items-baseline justify-between gap-3"><span class="label">Pipa yang diminta *</span><span class="text-[12.5px]" style="color:var(--muted)" x-text="'Total ' + total(it) + ' batang'"></span></div>
                            <div class="space-y-2">
                                <template x-for="(b, n) in it.batches" :key="b.key">
                                    <div>
                                        <div class="grid gap-2 grid-cols-[1fr_1fr_44px] sm:grid-cols-[2fr_1fr_1fr_44px]">
                                            <label class="block min-w-0 col-span-3 sm:col-span-1"><span class="label" :class="n && 'sm:hidden'">No. Batch</span><input :name="`items[${i}][batches][${n}][batch_no]`" x-model="b.batch_no" required maxlength="40" autocapitalize="characters" autocomplete="off" placeholder="mis. 5260817 E0A" :aria-label="'No. Batch baris ' + (n + 1)" class="input uppercase placeholder:normal-case" :class="err(i, `batches.${n}.batch_no`) && 'is-invalid'"></label>
                                            <label class="block min-w-0"><span class="label" :class="n && 'sm:hidden'">Panjang (mm)</span><input :name="`items[${i}][batches][${n}][length_mm]`" x-model="b.length_mm" type="number" inputmode="numeric" min="1" max="20000" required :aria-label="'Panjang mm baris ' + (n + 1)" class="input min-w-0" :class="err(i, `batches.${n}.length_mm`) && 'is-invalid'"></label>
                                            <label class="block min-w-0"><span class="label" :class="n && 'sm:hidden'">Bon (pcs)</span><input :name="`items[${i}][batches][${n}][qty]`" x-model="b.qty" type="number" inputmode="numeric" min="1" max="10000" required :aria-label="'Bon pcs baris ' + (n + 1)" class="input min-w-0" :class="err(i, `batches.${n}.qty`) && 'is-invalid'"></label>
                                            <button type="button" class="btn !px-0 w-[44px] !h-11 self-end" :disabled="it.batches.length === 1" @click="it.batches.splice(n, 1); errors = {}" :aria-label="'Hapus baris ' + (n + 1)"><x-icon name="x" :size="16" /></button>
                                        </div>
                                        <span class="field-err block" x-text="err(i, `batches.${n}.batch_no`) || err(i, `batches.${n}.length_mm`) || err(i, `batches.${n}.qty`)"></span>
                                    </div>
                                </template>
                            </div>
                            <button type="button" class="btn mt-2" x-show="it.batches.length < {{ \App\Models\MaterialRequest::MAX_BATCHES }}" @click="addBatch(it)"><x-icon name="plus" :size="15" />Tambah No. Batch</button>
                            <span class="field-err block" x-text="err(i, 'batches')"></span>
                        </div>

                        <label class="block sm:col-span-2"><span class="label">Keterangan (opsional)</span>
                            <input :name="`items[${i}][note]`" maxlength="255" x-model="it.note" class="input" :class="err(i, 'note') && 'is-invalid'">
                            <span class="field-err block" x-text="err(i, 'note')"></span></label>
                    </div>
                </fieldset>
            </template>
            <button type="button" class="btn w-full mt-3" x-show="items.length < 10" @click="add()"><x-icon name="plus" :size="17" />Tambah permintaan</button>
            <button class="btn btn-primary w-full mt-3" :disabled="sending || items.some(it => !it.picked)"><x-icon name="package" :size="17" /><span x-text="items.length > 1 ? `Panggil warehouse (${items.length} permintaan)` : 'Panggil warehouse'">Panggil warehouse</span></button>
        </form>
    @endif

    @if (auth()->user()->role === 'warehouse')
        <section class="card card-pad max-w-[760px]" x-data="pushDevice({ key: @js($pushKey), url: @js(route('push.store', absolute: false)), testUrl: @js(route('push.test', absolute: false)) })" x-show="state !== 'loading'" x-cloak>
            <div class="flex flex-wrap items-center gap-3">
                <x-icon name="bell" :size="20" />
                <div class="min-w-0 flex-1 basis-[220px]">
                    <h2 class="card-title" x-text="state === 'on' ? 'Notifikasi aktif di perangkat ini' : 'Notifikasi saat website ditutup'"></h2>
                    <div class="card-sub" x-show="state === 'on'">Permintaan baru tetap muncul walaupun website ditutup. Alarm panjang hanya berbunyi saat website terbuka.</div>
                    <div class="card-sub" x-show="state === 'off'">Aktifkan di setiap HP atau komputer yang perlu diberi tahu.</div>
                    <div class="card-sub" x-show="state === 'denied'">Notifikasi diblokir di browser ini. Klik ikon di sebelah kiri alamat website, izinkan Notifikasi, lalu muat ulang halaman.</div>
                    <div class="card-sub" x-show="state === 'ios'">Di iPhone: tekan Bagikan, pilih Tambah ke Layar Utama, lalu buka website dari ikon itu dan aktifkan di sini.</div>
                    <div class="card-sub" x-show="state === 'unsupported'">Browser ini tidak mendukung notifikasi. Pakai Chrome atau Edge terbaru.</div>
                </div>
                <button type="button" class="btn btn-primary !h-11" x-show="state === 'off'" :disabled="busy" @click="enable()" x-text="busy ? 'Mengaktifkan… bisa sampai 1 menit' : 'Aktifkan notifikasi'">Aktifkan notifikasi</button>
                <button type="button" class="btn !h-11" x-show="state === 'on'" :disabled="busy" @click="test()">Coba</button>
                <button type="button" class="btn !h-11" x-show="state === 'on'" :disabled="busy" @click="disable()">Matikan</button>
            </div>
            <div class="mt-2 text-[13px]" role="status" x-show="message" x-text="message"></div>
        </section>
    @endif

    <x-alert type="crit" x-show="$store.material.error" x-cloak><span x-text="$store.material.error"></span></x-alert>

    <section aria-live="polite">
        <h2 class="card-title mb-2">Menunggu bahan (<span x-text="$store.material.rows.length">0</span>)@if (auth()->user()->excludedBuildings()) · {{ \App\Models\User::BUILDINGS[auth()->user()->building] }}@endif</h2>
        <div class="card card-pad text-[13.5px]" style="color:var(--muted)" x-show="!$store.material.rows.length" x-text="$store.material.loaded ? 'Tidak ada permintaan.' : 'Memuat…'"></div>
        <div class="grid gap-3 grid-cols-1 md:grid-cols-2 xl:grid-cols-3">
            <template x-for="r in $store.material.rows" :key="r.id">
                <article class="card card-pad" style="border-color:var(--st-crit)">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <div class="text-[24px] font-extrabold font-mono leading-tight" x-text="r.machine"></div>
                            <div class="text-[12.5px]" style="color:var(--muted)" x-text="r.area"></div>
                        </div>
                        <div class="text-right">
                            <div class="text-[24px] font-extrabold font-mono leading-tight tabular-nums"><span x-text="r.qty"></span> <span class="text-[14px] font-normal">batang</span></div>
                            <div class="text-[12.5px]" style="color:var(--st-crit)" x-text="r.minutes ? 'menunggu ' + r.minutes + ' menit' : 'baru saja'"></div>
                        </div>
                    </div>
                    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-[13.5px]">
                        <dt style="color:var(--muted)">No. PRO</dt><dd class="font-semibold tabular-nums" x-text="r.order_no"></dd>
                        <dt style="color:var(--muted)">Spec</dt><dd x-text="[r.spec, r.material_code].filter(Boolean).join(' · ') || '–'"></dd>
                        <dt style="color:var(--muted)">Ukuran di PRO</dt><dd x-text="r.dimension || '–'"></dd>
                        <dt style="color:var(--muted)">Customer</dt><dd x-text="r.customer || '–'"></dd>
                        <dt style="color:var(--muted)">Digunakan</dt><dd x-text="r.purpose + (r.shift ? ' · shift ' + ['I', 'II', 'III'][r.shift - 1] : '')"></dd>
                        <dt style="color:var(--muted)">Diminta</dt><dd x-text="r.requester + ' · ' + r.requested_at"></dd>
                        <dt style="color:var(--muted)" x-show="r.note">Keterangan</dt><dd class="font-semibold break-words" x-show="r.note" x-text="r.note"></dd>
                    </dl>
                    <table class="mt-3 w-full text-[13.5px] tabular-nums" x-show="r.items.length">
                        <thead><tr class="text-[12px]" style="color:var(--muted)"><th class="text-left font-normal pb-1">No. Batch</th><th class="text-right font-normal pb-1">Panjang</th><th class="text-right font-normal pb-1">Bon</th>
                            @if ($canRequest)<th class="text-right font-normal pb-1 pl-2 w-[92px]" x-show="$store.material.filling === r.id">Pakai</th><th class="text-right font-normal pb-1 pl-2" x-show="$store.material.filling === r.id">Sisa</th>@endif</tr></thead>
                        <tbody>
                            <template x-for="b in r.items" :key="b.id">
                                <tr class="border-t" style="border-color:var(--border)"><td class="py-1.5 font-semibold break-all" x-text="b.batch_no"></td><td class="text-right" x-text="b.length_mm"></td><td class="text-right font-semibold" x-text="b.qty"></td>
                                    @if ($canRequest)
                                        <td class="py-1 pl-2" x-show="$store.material.filling === r.id"><input type="number" inputmode="numeric" min="0" :max="b.qty" class="input text-right !px-2" x-model="$store.material.used[b.id]" :aria-label="'Pakai batch ' + b.batch_no" @keydown.enter.prevent="$store.material.finish(r)"></td>
                                        <td class="text-right pl-2" x-show="$store.material.filling === r.id" x-text="$store.material.left(b)"></td>
                                    @endif</tr>
                            </template>
                        </tbody>
                    </table>
                    <div class="mt-3 text-[13.5px] font-semibold" x-show="r.started_at" style="color:var(--good)" x-text="'Sedang disiapkan ' + r.starter + ' · mulai ' + r.started_at"></div>
                    @if ($canStart)
                        <button type="button" class="btn btn-primary w-full mt-3 !h-11" x-show="!r.started_at" :disabled="$store.material.closing === r.id" @click="$store.material.begin(r)"><x-icon name="package" :size="17" />Mulai</button>
                    @endif
                    @if ($canRequest)
                        <div x-show="$store.material.filling === r.id" x-cloak>
                            <div class="field-err" x-text="$store.material.finishError"></div>
                            <div class="mt-3 flex gap-2">
                                <button type="button" class="btn btn-primary flex-1 !h-11" :disabled="$store.material.closing === r.id" @click="$store.material.finish(r)"><x-icon name="check" :size="17" />Simpan &amp; Selesai</button>
                                <button type="button" class="btn !h-11" @click="$store.material.filling = null">Tutup</button>
                            </div>
                        </div>
                        <div class="mt-3 flex gap-2" x-show="$store.material.filling !== r.id">
                            <button type="button" class="btn btn-primary flex-1 !h-11" :disabled="$store.material.closing === r.id" @click="$store.material.openFinish(r)"><x-icon name="check" :size="17" />Selesai</button>
                            <form method="POST" :action="r.cancel_url" @submit="confirm('Batalkan permintaan ' + r.machine + '?') || $event.preventDefault()">@csrf<button class="btn btn-danger !h-11">Batalkan</button></form>
                        </div>
                    @endif
                    <a :href="r.print_url" target="_blank" class="btn w-full mt-2" x-show="r.items.length"><x-icon name="printer" :size="16" />Cetak bon</a>
                </article>
            </template>
        </div>
    </section>

    <section class="card" x-show="$store.material.recent.length" x-cloak>
        <div class="card-pad"><h2 class="card-title">20 permintaan terakhir</h2></div>
        <div class="overflow-x-auto">
            <table class="tbl">
                <thead><tr><th>Diminta</th><th>Mesin</th><th>No. PRO</th><th>Ukuran di PRO</th><th class="num">Bon</th><th class="num">Pakai</th><th class="num">Sisa</th><th>Status</th><th class="num">Lama</th><th>Ditutup oleh</th><th></th></tr></thead>
                <tbody>
                    <template x-for="r in $store.material.recent" :key="r.id">
                        <tr>
                            <td x-text="r.requested_at"></td><td x-text="r.machine"></td><td x-text="r.order_no"></td><td x-text="r.dimension || '–'"></td>
                            <td class="num" x-text="r.qty"></td><td class="num" x-text="r.used ?? '–'"></td><td class="num" x-text="r.left ?? '–'"></td>
                            <td><span class="chip" :class="r.status === 'done' ? 'chip-ok' : 'chip-muted'" x-text="r.status_label"></span></td>
                            <td class="num" x-text="r.minutes + ' menit'"></td><td x-text="r.closer + ' · ' + r.closed_at"></td>
                            <td><a :href="r.print_url" target="_blank" class="btn btn-mini" x-show="r.items.length"><x-icon name="printer" :size="14" />Cetak</a></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>
</div>
</x-layouts.app>
