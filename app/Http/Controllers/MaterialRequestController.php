<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\MaterialRequest;
use App\Models\ProductionSchedule;
use App\Models\PushSubscription;
use App\Models\ScheduleProStatus;
use App\Services\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Permintaan bahan baku: Karu memanggil warehouse untuk satu mesin, alarm di akun Warehouse berbunyi terus
 * sampai Karu menekan Selesai (atau Batalkan). Warehouse menekan Mulai saat menyiapkan bahan, tidak bisa menutup panggilan.
 */
class MaterialRequestController extends Controller
{
    public function index(Request $request): View
    {
        return view('material.index', [
            'canRequest' => $request->user()->hasRole('karu'),
            'canStart' => $request->user()->hasRole('warehouse'),
            'pushKey' => $request->user()->role === 'warehouse' ? rescue(fn () => app(WebPush::class)->publicKey()) : null,
            'machines' => $this->machines()->orderBy('code')->get(['id', 'code']),
        ]);
    }

    /** Dibaca berkala oleh layar karu & warehouse. */
    public function data(Request $request): JsonResponse
    {
        $user = $request->user();
        $with = ['items', 'machine.area:id,name', 'requester:id,name', 'starter:id,name', 'closer:id,name'];

        return response()->json([
            'rows' => MaterialRequest::with($with)->visibleTo($user)->where('status', 'open')->orderBy('id')->get()->map->toRow(),
            'recent' => MaterialRequest::with($with)->visibleTo($user)->where('status', '!=', 'open')->orderByDesc('closed_at')->orderByDesc('id')->limit(20)->get()->map->toRow(),
        ])->header('Cache-Control', 'no-store');
    }

    /** Satu kiriman berisi 1-10 permintaan; bila satu baris ditolak, tidak ada yang tersimpan. */
    public function store(Request $request): RedirectResponse
    {
        $items = $request->validate([
            'items' => 'required|array|list|min:1|max:10',
            'items.*.machine_id' => ['required', 'integer', Rule::in($this->machines()->pluck('id'))],
            'items.*.schedule_id' => ['required', 'integer', Rule::exists('production_schedules', 'id')->whereNotNull('order_no')],
            'items.*.shift' => 'required|integer|in:1,2,3',
            'items.*.purpose' => ['required', Rule::in(array_keys(MaterialRequest::PURPOSES))],
            'items.*.batches' => 'required|array|list|min:1|max:'.MaterialRequest::MAX_BATCHES,
            'items.*.batches.*.batch_no' => 'required|string|max:40',
            'items.*.batches.*.length_mm' => 'required|integer|min:1|max:20000',
            'items.*.batches.*.qty' => 'required|integer|min:1|max:10000',
            'items.*.note' => 'nullable|string|max:255',
        ], [
            'items.*.schedule_id.required' => 'Pilih No. PRO dari daftar.',
            'items.*.schedule_id.exists' => 'PRO ini sudah berubah di schedule. Pilih lagi dari daftar.',
        ], ['items' => 'Permintaan', 'items.*.machine_id' => 'Mesin', 'items.*.schedule_id' => 'No. PRO', 'items.*.shift' => 'Shift', 'items.*.purpose' => 'Digunakan untuk',
            'items.*.batches' => 'No. Batch', 'items.*.batches.*.batch_no' => 'No. Batch', 'items.*.batches.*.length_mm' => 'Panjang', 'items.*.batches.*.qty' => 'Bon', 'items.*.note' => 'Keterangan'])['items'];

        $schedules = ProductionSchedule::with('customer:id,name')->findMany(array_column($items, 'schedule_id'))->keyBy('id');
        $closed = ScheduleProStatus::whereIn('order_no', $schedules->pluck('order_no'))->pluck('status', 'order_no');

        $calls = DB::transaction(function () use ($items, $schedules, $closed, $request) {
            $calls = collect();
            // kunci mesin (urut id): klik ganda / dua karu bersamaan tidak membuat panggilan dobel
            $machines = Machine::whereIn('id', array_column($items, 'machine_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $i => $d) {
                $machine = $machines[$d['machine_id']];
                $schedule = $schedules[$d['schedule_id']];
                if ($status = $closed[$schedule->order_no] ?? null) {
                    throw ValidationException::withMessages(["items.$i.schedule_id" => 'PRO '.$schedule->order_no.' sudah '.ucfirst($status).'.']);
                }
                if (MaterialRequest::where('status', 'open')->where('machine_id', $machine->id)->where('order_no', $schedule->order_no)->exists()) {
                    throw ValidationException::withMessages(["items.$i.schedule_id" => $machine->code.' sudah memanggil warehouse untuk PRO '.$schedule->order_no.' dan belum selesai, atau PRO ini diisi dua kali.']);
                }
                $call = MaterialRequest::create([
                    'machine_id' => $machine->id, 'production_schedule_id' => $schedule->id, 'order_no' => $schedule->order_no,
                    'shift' => $d['shift'], 'purpose' => $d['purpose'],
                    'customer_name' => $schedule->customer?->name, 'material_code' => $schedule->material_code, 'spec' => $schedule->spec,
                    'dimension' => $schedule->dimensionText() ?: null, 'diameter_mm' => $schedule->diameter_mm,
                    'thickness_mm' => $schedule->thickness_mm, 'cut_length_mm' => $schedule->length_mm,
                    'qty' => array_sum(array_column($d['batches'], 'qty')),
                    'note' => filled($d['note'] ?? null) ? trim($d['note']) : null,
                    'status' => 'open', 'requested_by' => $request->user()->id,
                ]);
                $call->items()->createMany(array_map(fn ($b) => [
                    'batch_no' => mb_strtoupper(trim($b['batch_no'])), 'length_mm' => $b['length_mm'], 'qty' => $b['qty'],
                ], $d['batches']));
                $calls->push($call->setRelation('machine', $machine));
            }

            return $calls;
        });
        $codes = $calls->pluck('machine.code')->unique()->sort()->join(', ');
        // dikirim setelah halaman Karu selesai dimuat; gagal kirim tidak mengganggu permintaan
        defer(fn () => rescue(fn () => $this->notifyWarehouse($calls)));

        return redirect()->route('material.index')->with('success', 'Warehouse dipanggil untuk '.$codes.(count($items) > 1 ? ' ('.count($items).' permintaan)' : '').'. Tekan Selesai setelah bahan diterima.');
    }

    /** Warehouse mulai menyiapkan bahan. Panggilan tetap terbuka (alarm tetap berbunyi); klik kedua tidak mengubah apa pun. */
    public function start(Request $request, MaterialRequest $call): JsonResponse
    {
        abort_unless($call->isVisibleTo($request->user()), 403, 'Mesin ini bukan bagian area Anda.');
        $row = DB::transaction(function () use ($request, $call) {
            $row = MaterialRequest::whereKey($call->id)->lockForUpdate()->firstOrFail();
            if ($row->status === 'open' && ! $row->started_at) {
                $row->update(['started_by' => $request->user()->id, 'started_at' => now()]);
            }

            return $row;
        });

        return response()->json(['status' => $row->status, 'starter' => $row->starter?->name]);
    }

    /** Bon Permintaan Pipa siap cetak, susunannya mengikuti kertas SPINDO. */
    public function print(Request $request, MaterialRequest $call): View
    {
        abort_unless($call->isVisibleTo($request->user()), 403, 'Mesin ini bukan bagian area Anda.');

        return view('material.print', ['call' => $call->load(['items', 'machine:id,code', 'requester:id,name', 'starter:id,name'])]);
    }

    /** Karu mengisi Pakai tiap batch (used[id baris]) lalu panggilan ditutup; Sisa = Bon - Pakai. */
    public function done(Request $request, MaterialRequest $call): RedirectResponse|JsonResponse
    {
        $used = [];
        if ($call->status === 'open' && $call->items->isNotEmpty()) {
            $rules = $names = [];
            foreach ($call->items as $item) {
                $rules["used.{$item->id}"] = "required|integer|min:0|max:{$item->qty}";
                $names["used.{$item->id}"] = 'Pakai batch '.$item->batch_no;
            }
            $used = $request->validate($rules, [
                'used.*.required' => 'Isi :attribute dulu. Tulis 0 bila tidak terpakai.', 'used.*.integer' => ':attribute harus angka bulat.',
                'used.*.min' => ':attribute tidak boleh kurang dari 0.', 'used.*.max' => ':attribute tidak boleh lebih dari Bon (:max).',
            ], $names)['used'];
        }
        $response = $this->close($request, $call, 'done', 'selesai', $used);

        return $request->expectsJson() ? response()->json(['status' => $call->refresh()->status]) : $response;
    }

    public function cancel(Request $request, MaterialRequest $call): RedirectResponse
    {
        return $this->close($request, $call, 'cancelled', 'dibatalkan');
    }

    private function close(Request $request, MaterialRequest $call, string $status, string $label, array $used = []): RedirectResponse
    {
        $closed = DB::transaction(function () use ($request, $call, $status, $used) {
            $row = MaterialRequest::whereKey($call->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'open') {
                return false;
            }
            foreach ($used as $id => $qty) {
                $row->items()->whereKey($id)->update(['used_qty' => $qty]);
            }

            return $row->update(['status' => $status, 'closed_by' => $request->user()->id, 'closed_at' => now()]);
        });
        $name = 'Permintaan '.$call->machine->code.' (PRO '.$call->order_no.')';

        return redirect()->route('material.index')->with($closed ? 'success' : 'error', $closed ? "$name $label." : "$name sudah ditutup sebelumnya.");
    }

    /** Tiap perangkat hanya diberi tahu mesin di area akunnya. @param  Collection<int, MaterialRequest>  $calls */
    private function notifyWarehouse(Collection $calls): void
    {
        foreach (PushSubscription::forWarehouse()->with('user')->get()->groupBy('user.building') as $devices) {
            $own = $calls->filter(fn ($c) => $c->isVisibleTo($devices->first()->user))->values();
            if ($own->isNotEmpty()) {
                $this->pushCalls($devices, $own);
            }
        }
    }

    /** @param  Collection<int, MaterialRequest>  $calls */
    private function pushCalls(Collection $devices, Collection $calls): void
    {
        $codes = $calls->pluck('machine.code')->unique()->sort()->join(', ');
        app(WebPush::class)->send($devices, [
            'title' => Str::limit($codes, 80).' minta bahan',
            'body' => $calls->take(4)->map(fn ($c) => ($calls->count() > 1 ? $c->machine->code.': ' : '').$c->qty.' batang · PRO '.$c->order_no)->join("\n").($calls->count() > 4 ? "\n+".($calls->count() - 4).' permintaan lain' : ''),
            'url' => route('material.index', absolute: false),
            'ids' => $calls->pluck('id')->all(),
        ]);
    }

    /** Mesin produksi aktif (tanpa mesin Packing & Repair yang tidak memakai pipa panjang). */
    private function machines()
    {
        return Machine::where('is_active', true)->whereNotIn('type', Machine::processTypes());
    }
}
