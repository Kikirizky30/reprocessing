<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Machine;
use App\Models\QualityIssue;
use App\Services\Import\QualityIssueImport;
use App\Services\QualityIssueStats;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use OpenSpout\Common\Exception\OpenSpoutException;
use RuntimeException;

/** Data Quality Issue (claim & QIR customer): daftar, input manual, import Excel QA. Supervisor & Admin Master. */
class QualityIssueController extends Controller
{
    public function index(Request $request, QualityIssueStats $stats): View
    {
        $q = trim((string) $request->string('q'));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $issues = QualityIssue::with('attachments')
            ->when($request->integer('year'), fn ($w, $y) => $w->whereBetween('claim_date', ["$y-01-01", "$y-12-31"]))
            ->when($request->integer('year') && in_array($request->integer('month'), range(1, 12), true), fn ($w) => $w->whereMonth('claim_date', $request->integer('month')))
            ->when(isset(QualityIssue::ALL_STATUSES[(string) $request->string('status')]), fn ($w) => $w->where('status', (string) $request->string('status')))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => collect(['customer_name', 'defect', 'claim_no', 'ncr_no', 'machine', 'batch_no', 'order_no', 'label_no', 'material_code'])
                ->each(fn ($c) => $s->orWhere($c, 'like', $like))))
            ->orderByDesc('claim_date')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        return view('quality.index', ['issues' => $issues, 'years' => $stats->years(true)]);
    }

    public function create(): View
    {
        return $this->form(new QualityIssue(['status' => 'QIR', 'claim_date' => now()->toDateString(), 'industry' => 'Auto']));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $issue = $this->saveNew($request, $data);

        return redirect()->route($request->boolean('again') ? 'quality.create' : 'quality.index')->with('success', $issue->auditLabel().' disimpan.');
    }

    /** Form singkat: komplain yang infonya baru sedikit (tanggal, problem, customer, ukuran, qty, catatan). */
    public function quick(): View
    {
        return $this->form(new QualityIssue(['claim_date' => now()->toDateString()]), 'quality.quick');
    }

    public function storeQuick(Request $request): RedirectResponse
    {
        $num = '\d+(?:[.,]\d+)?';
        // "22.2 x 1.2 x 267.5 mm" -> OD, t, L
        if (! preg_match("~^\s*($num(?:\s*/\s*$num)?)\s*[x×*]\s*($num)\s*[x×*]\s*($num)\s*(?:mm)?\s*$~iu", (string) $request->string('size'), $m)) {
            throw ValidationException::withMessages(['size' => 'Tulis ukuran sebagai OD x t x L. Contoh: 22,2 x 1,2 x 267,5']);
        }
        $n = fn (string $v) => (string) (float) str_replace(',', '.', trim($v));
        $request->replace($request->only(['claim_date', 'defect', 'customer_name', 'qty_claim', 'finding', 'again', 'size', 'attachments', 'spec', 'batch_no', ...QualityIssue::LABEL_FIELDS]) + [
            'status' => 'INFO', 'od' => implode('/', array_map($n, explode('/', $m[1]))), 'thickness' => $n($m[2]), 'length' => $n($m[3]),
        ]);
        $data = $this->validated($request);
        $issue = $this->saveNew($request, $data);

        return redirect()->route($request->boolean('again') ? 'quality.quick' : 'quality.index')->with('success', $issue->auditLabel().' disimpan sebagai info awal.');
    }

    public function edit(QualityIssue $issue): View
    {
        return $this->form($issue);
    }

    public function update(Request $request, QualityIssue $issue): RedirectResponse
    {
        $data = $this->validated($request);
        $photoIds = $this->photoIds($request, $issue);
        // info awal yang dilengkapi jadi kasus resmi: kunci mengikuti data resminya supaya import Excel QA mengenalinya
        if ($issue->status === 'INFO' && $data['status'] !== 'INFO' && ! str_starts_with($issue->import_key, QualityIssue::baseKey($data).'#')) {
            $data['import_key'] = QualityIssue::nextKey($data);
        }
        DB::transaction(function () use ($issue, $data, $photoIds): void {
            $issue->update($data);
            $before = $issue->attachments()->get(['id', 'path']);
            Attachment::purge($before->whereNotIn('id', $photoIds));
            $this->attach($issue, $photoIds);
            if ($before->pluck('id')->sort()->values()->all() !== collect($photoIds)->sort()->values()->all()) {
                ActivityLog::record('update', $issue, ['old' => ['attachments' => $before->count().' foto'], 'new' => ['attachments' => count($photoIds).' foto']]);
            }
        });

        return redirect()->route('quality.index')->with('success', $issue->auditLabel().' disimpan.');
    }

    public function destroy(QualityIssue $issue): RedirectResponse
    {
        DB::transaction(function () use ($issue): void {
            Attachment::purge($issue->attachments()->get(['id', 'path']));
            $issue->delete();
        });

        return redirect()->route('quality.index')->with('success', $issue->auditLabel().' dihapus.');
    }

    /** Info awal yang kasusnya sudah ada di data QA: foto, catatan & isian label dipindah ke kasus resmi, info awalnya dihapus. */
    public function merge(QualityIssue $issue): RedirectResponse
    {
        if (! $same = $issue->possibleMatch()) {
            return back()->with('error', 'Tidak ada kasus QA dengan ukuran yang sama untuk info awal ini.');
        }
        DB::transaction(function () use ($issue, $same): void {
            $this->attach($same, $issue->attachments()->pluck('id')->all());
            $fill = array_filter($issue->only(['finding', 'spec', 'batch_no', ...QualityIssue::LABEL_FIELDS]), fn ($v, $k) => $v !== null && $same->$k === null, ARRAY_FILTER_USE_BOTH);
            if ($fill) {
                $same->update($fill);
            }
            $issue->delete();
        });

        return redirect()->route('quality.index')->with('success', 'Info awal digabung ke '.$same->auditLabel().'.');
    }

    public function import(Request $request, QualityIssueImport $import): RedirectResponse
    {
        $request->validate(['file' => 'required|file|mimes:xlsx|max:51200'], [
            'file.required' => 'Pilih file Excel dulu.', 'file.mimes' => 'File harus berformat .xlsx', 'file.max' => 'Ukuran file maksimal 50 MB.',
        ]);
        @set_time_limit(300); // sheet QA berisi ribuan baris berumus
        $file = $request->file('file');
        try {
            $r = $import->run($file->getRealPath(), $request->user()->id);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (OpenSpoutException) {
            return back()->with('error', 'File tidak bisa dibaca. Simpan ulang sebagai .xlsx lalu coba lagi.');
        }
        ActivityLog::record('create', ['quality_issue', null, 'Import '.$file->getClientOriginalName()], ActivityLog::summaryPairs([
            'Kasus baru' => $r['created'], 'Dilengkapi' => $r['completed'], 'Sudah ada' => $r['unchanged'], 'Origin lain dilewati' => $r['other_origin'],
        ]));
        $n = fn (int $v) => number_format($v, 0, ',', '.');
        $back = redirect()->route('quality.index')->with('success', "Import selesai: {$n($r['created'])} kasus baru, {$n($r['completed'])} dilengkapi, {$n($r['unchanged'])} sudah ada. {$n($r['other_origin'])} baris origin lain dilewati.");

        return $r['errors'] ? $back->with('error', count($r['errors']).' baris tidak masuk. '.implode(' ', array_slice($r['errors'], 0, 5))) : $back;
    }

    private function form(QualityIssue $issue, string $view = 'quality.form'): View
    {
        $distinct = fn (string $c) => QualityIssue::whereNotNull($c)->distinct()->orderBy($c)->pluck($c);

        return view($view, [
            'issue' => $issue,
            // form kembali karena ada isian salah: foto yang sudah diunggah tetap tampil
            'photos' => (session()->hasOldInput() ? self::usablePhotos((array) old('attachments', []), $issue) : $issue->attachments()->get())
                ->map(fn ($a) => ['id' => $a->id, 'url' => $a->url()])->values(),
            'lists' => [
                'customer_name' => Customer::pickList()->merge($distinct('customer_name'))->unique()->sort()->values(),
                'machine' => Machine::where('is_active', true)->pluck('code')->merge($distinct('machine'))->unique()->sort()->values(),
                'defect' => $distinct('defect'), 'pic_qa' => $distinct('pic_qa'), 'spec' => $distinct('spec'), 'industry' => $distinct('industry'),
                'level' => $distinct('level'), 'category' => $distinct('category'),
            ],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function saveNew(Request $request, array $data): QualityIssue
    {
        $photoIds = $this->photoIds($request);

        return DB::transaction(function () use ($request, $data, $photoIds): QualityIssue {
            $issue = QualityIssue::create($data + ['import_key' => QualityIssue::nextKey($data), 'created_by' => $request->user()->id]);
            $this->attach($issue, $photoIds);

            return $issue;
        });
    }

    /** @param  array<int, int>  $ids */
    private function attach(QualityIssue $issue, array $ids): void
    {
        Attachment::whereIn('id', $ids)->update(['attachable_type' => 'quality_issue', 'attachable_id' => $issue->id]);
    }

    /**
     * Foto yang dikirim form: harus baru diunggah pengguna ini atau sudah menempel di kasus yang sama.
     *
     * @return list<int>
     */
    private function photoIds(Request $request, ?QualityIssue $issue = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $request->validate(
            ['attachments' => 'nullable|array|max:10', 'attachments.*' => 'integer'], ['attachments.max' => 'Foto maksimal 10.'],
        )['attachments'] ?? [])));
        if (self::usablePhotos($ids, $issue)->count() !== count($ids)) {
            throw ValidationException::withMessages(['attachments' => 'Sebagian foto tidak valid. Hapus lalu unggah ulang fotonya.']);
        }

        return $ids;
    }

    /** @param  array<int, mixed>  $ids */
    private static function usablePhotos(array $ids, ?QualityIssue $issue): Collection
    {
        return Attachment::whereIn('id', $ids)->where(fn ($q) => $q
            ->where(fn ($w) => $w->whereNull('attachable_id')->where('user_id', auth()->id()))
            ->when($issue?->exists, fn ($w) => $w->orWhere(fn ($o) => $o->where('attachable_type', 'quality_issue')->where('attachable_id', $issue->id))))
            ->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $pcs = ['nullable', 'integer', 'min:0', 'max:4000000000'];
        $kg = ['nullable', 'numeric', 'min:0', 'max:99999999'];
        $text = fn (int $max) => ['nullable', 'string', "max:$max"];
        $data = $request->validate([
            'claim_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:today'],
            'ncr_date' => ['nullable', 'date_format:Y-m-d'],
            'claim_no' => $text(30), 'ncr_no' => $text(60),
            'status' => ['required', Rule::in(array_keys(QualityIssue::ALL_STATUSES))],
            'customer_name' => ['required', 'string', 'max:150'],
            'industry' => $text(30), 'pic_qa' => $text(60), 'spec' => $text(60),
            'od' => ['nullable', 'string', 'max:30', 'regex:~^\d+([.,]\d+)?(/\d+([.,]\d+)?)?$~'],
            'thickness' => ['nullable', 'numeric', 'min:0', 'max:999'], 'length' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'batch_no' => $text(60), 'machine' => $text(40),
            'total_delivery' => $pcs, 'delivery_kg' => $kg, 'qty_claim' => ['required', 'integer', 'min:0', 'max:4000000000'], 'claim_kg' => $kg,
            'qty_sorted' => $pcs, 'qty_reject' => $pcs, 'qty_ng' => $pcs, 'ng_kg' => $kg,
            'level' => $text(20), 'defect' => ['required', 'string', 'max:120'], 'defect_detail' => $text(190),
            'defect_category' => ['nullable', Rule::in(QualityIssue::DEFECT_CATEGORIES)], 'category' => $text(30),
            'finding' => $text(5000), 'disposition' => $text(5000),
            'material_code' => $text(40), 'order_no' => $text(30), 'production_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'operator_name' => $text(120),
            'heat_no' => $text(40), 'mechanical_test' => $text(120), 'label_qty' => $pcs, 'label_no' => $text(40),
        ], [
            'required' => ':attribute wajib diisi.', 'integer' => ':attribute harus angka bulat.', 'numeric' => ':attribute harus angka.',
            'min' => ':attribute tidak boleh kurang dari :min.', 'max.string' => ':attribute maksimal :max karakter.', 'max.numeric' => ':attribute maksimal :max.',
            'od.regex' => 'OD diisi angka, atau dua angka dengan garis miring untuk pipa kotak. Contoh: 31,8 atau 20/40.',
            'production_date.before_or_equal' => 'Tgl produksi tidak boleh lewat dari hari ini.',
            'claim_date.before_or_equal' => 'Tanggal claim memo tidak boleh lewat dari hari ini.', 'date_format' => ':attribute tidak valid.', 'in' => ':attribute tidak ada di pilihan.',
        ], QualityIssue::LABELS);

        $data['customer_name'] = Customer::normalizeName($data['customer_name']);
        if ($data['customer_name'] === null) {
            throw ValidationException::withMessages(['customer_name' => 'Customer wajib diisi.']);
        }
        $data['defect'] = QualityIssueImport::defect($data['defect']);
        $data['machine'] = QualityIssue::normalizeMachine($data['machine'] ?? null);
        $data['od'] = isset($data['od']) ? str_replace(',', '.', $data['od']) : null;

        // kg yang dikosongkan dihitung dari ukuran, rumus sama dengan Excel QA
        $weight = QualityIssue::pieceWeight($data['od'], isset($data['thickness']) ? (float) $data['thickness'] : null, isset($data['length']) ? (float) $data['length'] : null);
        foreach (['delivery_kg' => 'total_delivery', 'claim_kg' => 'qty_claim', 'ng_kg' => 'qty_ng'] as $kgField => $qtyField) {
            if (! isset($data[$kgField]) && $weight !== null && ! empty($data[$qtyField])) {
                $data[$kgField] = round($weight * $data[$qtyField], 3);
            }
        }

        return $data;
    }
}
