<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\QualityIssue;
use App\Models\User;
use App\Services\QualityIssueStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class QualityIssueTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['No.', 'Customer', 'Tanggal Claim Memo diterima QA', 'Claim No.', 'OD', 't', 'L', 'Mesin', 'Total Delivery ', 'Quantity Claim (Pcs)',
        'Kg Claim', 'Level Catagory ', 'Defect', 'Defect Cat.', 'Defect Name', 'Hasil Pemeriksaan', 'Origin Problem', 'Status Claim'];

    private function user(string $role): User
    {
        return User::firstOrCreate(['username' => $role.'1'], ['name' => ucfirst($role), 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function excel(array $rows, bool $titleRow = true): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qi').'.xlsx';
        $w = new Writer;
        $w->openToFile($path);
        if ($titleRow) {
            $w->addRow(Row::fromValues(['Data Claim Customer periode bulan September 2026 dengan origin problem Reprocessing']));
        }
        $w->addRow(Row::fromValues(self::HEADER));
        foreach ($rows as $r) {
            $r += ['Customer' => 'Menara terus Makmur', 'Tanggal Claim Memo diterima QA' => '2026-09-04', 'Claim No.' => 2609014, 'OD' => 31.8, 't' => 6.3, 'L' => 294,
                'Quantity Claim (Pcs)' => 10, 'Defect' => 'dent', 'Defect Cat.' => 'visual pipa', 'Defect Name' => 'dent', 'Origin Problem' => 'Reprocessing', 'Status Claim' => 'QIR'];
            $w->addRow(Row::fromValues(array_map(fn ($h) => $r[$h] ?? null, self::HEADER)));
        }
        $w->close();

        return new UploadedFile($path, 'claim.xlsx', null, null, true);
    }

    private function valid(array $extra = []): array
    {
        return $extra + ['claim_date' => '2026-09-04', 'claim_no' => '2609014', 'status' => 'QIR', 'customer_name' => 'PT. Menara Terus Makmur', 'od' => '31,8',
            'thickness' => '6.3', 'length' => '294', 'qty_claim' => '1140', 'defect' => 'dent', 'machine' => 'expand -501'];
    }

    public function test_only_supervisor_and_admin_can_input_while_every_role_sees_the_dashboard(): void
    {
        foreach (['karu', 'viewer'] as $role) {
            $this->actingAs($this->user($role))->get(route('dashboard.qir'))->assertOk()->assertDontSee(route('quality.quick'));
            $this->get(route('quality.create'))->assertForbidden();
            $role === 'viewer'
                ? $this->get(route('quality.index'))->assertOk()->assertDontSee(route('quality.quick'))->assertDontSee('Import Excel</span>', false)
                : $this->get(route('quality.index'))->assertForbidden();
            $this->actingAs($this->user($role))->post(route('quality.store'), $this->valid())->assertForbidden();
            $this->actingAs($this->user($role))->post(route('quality.import'))->assertForbidden();
        }
        $this->assertSame(0, QualityIssue::count());
        foreach (['produksi', 'master'] as $role) {
            $this->actingAs($this->user($role))->get(route('quality.index'))->assertOk();
            $this->actingAs($this->user($role))->get(route('quality.create'))->assertOk();
            $this->actingAs($this->user($role))->get(route('dashboard.qir'))->assertOk()->assertSee('Belum ada data Quality Issue');
        }
    }

    public function test_manual_input_normalizes_names_and_calculates_empty_kg_like_the_qa_excel(): void
    {
        $this->actingAs($this->user('produksi'));
        $this->post(route('quality.store'), $this->valid(['total_delivery' => '5000', 'claim_kg' => '7.5']))->assertRedirect(route('quality.index'));
        $i = QualityIssue::sole();
        $this->assertSame(['MENARA TERUS MAKMUR', 'EXPAND-501', 'Dent', '31.8'], [$i->customer_name, $i->machine, $i->defect, $i->od]);
        $this->assertEqualsWithDelta(5825, $i->delivery_kg, 0.001); // angka yang sama dengan Excel
        $this->assertEqualsWithDelta(7.5, $i->claim_kg, 0.001);     // isian manual tidak ditimpa
        $this->assertSame(1.259, QualityIssue::pieceWeight('20/40', 1.6, 872));

        $this->put(route('quality.update', $i), $this->valid(['status' => 'CLAIM']))->assertRedirect();
        $this->assertSame('CLAIM', $i->fresh()->status);
        $this->assertSame(2, ActivityLog::where('subject_type', 'quality_issue')->count());
        $this->get(route('dashboard.qir'))->assertOk()->assertSee('qi-month-cases')->assertSee('MENARA TERUS MAKMUR');
        $this->get(route('quality.edit', $i))->assertOk()->assertSee('value="31,8"', false);
        $this->get(route('quality.index', ['q' => 'menara', 'year' => 2026, 'month' => 9]))->assertOk()->assertSee('2609014');
        $this->delete(route('quality.destroy', $i))->assertRedirect();
        $this->assertSame(0, QualityIssue::count());
    }

    public function test_short_complaint_is_kept_out_of_the_dashboard_until_completed_and_then_recognized_by_import(): void
    {
        $quick = ['claim_date' => '2026-09-04', 'defect' => 'Diameter Over', 'customer_name' => 'PT. DPM', 'size' => '31.8 x 6,3 x 294 mm', 'qty_claim' => '5', 'finding' => 'Stock hold, minta sortir'];
        $this->actingAs($this->user('viewer'))->post(route('quality.quick.store'), $quick)->assertForbidden();
        $this->actingAs($this->user('produksi'))->get(route('quality.quick'))->assertOk();
        $this->post(route('quality.quick.store'), ['size' => '31.8 x 294'] + $quick)->assertSessionHasErrors('size');
        $this->post(route('quality.quick.store'), ['claim_date' => ''] + $quick)->assertSessionHasErrors('claim_date');
        $this->post(route('quality.quick.store'), $quick)->assertRedirect(route('quality.index'));
        $i = QualityIssue::sole();
        $this->assertSame(['INFO', 'DPM', '31.8', 6.3, 294.0, 5], [$i->status, $i->customer_name, $i->od, $i->thickness, $i->length, $i->qty_claim]);
        $this->get(route('dashboard.qir'))->assertOk()->assertSee('menunggu data QA')->assertSee('Belum ada data Quality Issue');
        $this->assertSame(0, (new QualityIssueStats)->build(['year' => 2026, 'month' => null, 'status' => null])['total']['cases']);

        // data resmi masuk terpisah lewat import: info awal diberi petunjuk
        $this->post(route('quality.import'), ['file' => $this->excel([[]])]);
        $this->assertSame('2609014', $i->possibleMatch()->claim_no);
        $this->get(route('quality.index', ['status' => 'INFO']))->assertOk()->assertSee('claim 2609014');

        // atau dilengkapi sendiri: import berikutnya mengenalinya, tidak menambah kasus
        QualityIssue::official()->sole()->forceDelete();
        $this->get(route('quality.edit', $i))->assertOk()->assertSee('Info awal');
        $this->put(route('quality.update', $i), $this->valid(['qty_claim' => '10']))->assertSessionHasNoErrors();
        $this->post(route('quality.import'), ['file' => $this->excel([[]])]);
        $this->assertSame('QIR', QualityIssue::sole()->status);
    }

    public function test_photos_are_attached_kept_on_errors_moved_on_merge_and_deleted_with_the_case(): void
    {
        Storage::fake('local');
        config(['filesystems.evidence_disk' => 'local']);
        $upload = fn () => $this->post(route('quality.photos.store'), ['file' => UploadedFile::fake()->image('wa.jpg', 60, 60)])->assertOk()->json('id');
        $quick = ['claim_date' => '2026-09-04', 'defect' => 'Dent', 'customer_name' => 'DPM', 'size' => '31,8 x 6,3 x 294', 'qty_claim' => '5', 'finding' => 'Hold',
            'spec' => 'SUS 409 L', 'batch_no' => '5260802HDA', 'material_code' => 'UAB12AOA', 'order_no' => '500000442887', 'production_date' => '2026-08-13', 'operator_name' => 'Operator A', 'label_qty' => '100', 'label_no' => '4002204615'];

        $this->actingAs($this->user('viewer'))->post(route('quality.photos.store'))->assertForbidden();
        $this->actingAs($this->user('master'));
        $foreign = $upload();
        $this->actingAs($this->user('produksi'));
        [$a, $b] = [$upload(), $upload()];
        $this->post(route('quality.quick.store'), $quick + ['attachments' => [$foreign]])->assertSessionHasErrors('attachments'); // foto orang lain
        $this->from(route('quality.quick'))->followingRedirects()->post(route('quality.quick.store'), ['qty_claim' => ''] + $quick + ['attachments' => [$a]])
            ->assertSee(str_replace('/', '\\\\\\/', parse_url(route('attachments.show', $a), PHP_URL_PATH)), false);
        $this->post(route('quality.quick.store'), $quick + ['attachments' => [$a, $b]])->assertSessionHasNoErrors();
        $info = QualityIssue::sole();
        $this->assertSame([$a, $b], $info->attachments->pluck('id')->all());
        $this->assertSame(['SUS 409 L', '5260802HDA', '500000442887', '2026-08-13', 100], [$info->spec, $info->batch_no, $info->order_no, $info->production_date->toDateString(), $info->label_qty]);
        $this->get(route('quality.edit', $info))->assertOk()->assertSee('value="UAB12AOA"', false)->assertSee('value="2026-08-13"', false);
        $this->get(route('quality.index', ['q' => '4002204615']))->assertOk()->assertSee('1 kasus');
        $this->post(route('quality.quick.store'), ['production_date' => '2099-01-01'] + $quick)->assertSessionHasErrors('production_date');
        $this->get(route('quality.index'))->assertOk()->assertSee($info->attachments[0]->url());
        $this->get(route('dashboard.qir'))->assertOk()->assertSee($info->attachments[0]->url());
        $this->get(route('attachments.show', $a))->assertOk();
        $this->actingAs($this->user('karu'))->get(route('attachments.show', $a))->assertForbidden();
        $this->get(route('dashboard.qir'))->assertOk()->assertDontSee($info->attachments[0]->url());
        // Viewer melihat foto kasus, tanpa tombol ubah
        $this->actingAs($this->user('viewer'))->get(route('attachments.show', $a))->assertOk();
        $this->get(route('dashboard.qir'))->assertOk()->assertSee($info->attachments[0]->url())->assertDontSee(route('quality.edit', $info));
        $this->get(route('quality.index'))->assertOk()->assertSee($info->attachments[1]->url())->assertDontSee(route('quality.edit', $info));

        // foto yang dibuang di Edit ikut terhapus dari penyimpanan
        $this->actingAs($this->user('produksi'));
        $removed = $info->attachments[1]->path;
        $edit = $this->valid(['status' => 'INFO', 'qty_claim' => '5', 'order_no' => '500000442887', 'label_no' => '4002204615']);
        $this->put(route('quality.update', $info), $edit + ['attachments' => [$a]])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($removed);
        $this->assertSame([$a], $info->attachments()->pluck('id')->all());

        // data QA masuk: info awal digabung, foto & catatan pindah
        $this->post(route('quality.import'), ['file' => $this->excel([[]])]);
        $this->get(route('quality.index'))->assertOk()->assertSee('Gabungkan');
        $this->post(route('quality.merge', $info))->assertRedirect(route('quality.index'));
        $case = QualityIssue::sole();
        $this->assertSame(['500000442887', '4002204615'], [$case->order_no, $case->label_no]);
        $this->assertSame(['QIR', '2609014', [$a]], [$case->status, $case->claim_no, $case->attachments->pluck('id')->all()]);

        // reset data form karu tidak menyentuh foto Quality Issue
        $this->artisan('produksi:reset', ['--forms' => true, '--force' => true, '--no-backup' => true])->assertSuccessful();
        $path = $case->attachments[0]->path;
        Storage::disk('local')->assertExists($path);
        $this->delete(route('quality.destroy', $case))->assertRedirect();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, $case->attachments()->count());
    }

    public function test_rejects_invalid_input_in_indonesian(): void
    {
        $this->actingAs($this->user('produksi'))->post(route('quality.store'), $this->valid(['od' => 'abc', 'qty_claim' => '-1', 'claim_date' => '2099-01-01', 'defect' => '']))
            ->assertSessionHasErrors(['claim_date' => 'Tanggal claim memo tidak boleh lewat dari hari ini.', 'qty_claim' => 'Qty claim (pcs) tidak boleh kurang dari 0.', 'defect' => 'Defect wajib diisi.', 'od']);
        $this->assertSame(0, QualityIssue::count());
    }

    public function test_import_takes_only_reprocessing_and_can_be_repeated_without_duplicates_or_overwriting_edits(): void
    {
        $this->actingAs($this->user('produksi'));
        $rows = [
            ['Mesin' => 'CUTP 509'],
            ['Mesin' => 'CUTP 509'], // baris kembar di file: tetap dua kasus
            ['Claim No.' => 2609006, 'OD' => '20/40', 'Origin Problem' => 'Repro cessing', 'Status Claim' => 'ClaiM', 'Defect Cat.' => 'Welding & Visual'],
            ['Claim No.' => 2609007, 'Origin Problem' => 'Tubing'],
            ['Claim No.' => 2609008, 'Origin Problem' => 'Tubing & Repro'],
            ['Claim No.' => 2609009, 'Tanggal Claim Memo diterima QA' => 'segera'],
        ];
        $this->post(route('quality.import'), ['file' => $this->excel($rows)])->assertRedirect(route('quality.index'))
            ->assertSessionHas('success', 'Import selesai: 3 kasus baru, 0 dilengkapi, 0 sudah ada. 2 baris origin lain dilewati.')
            ->assertSessionHas('error');
        $claim = QualityIssue::where('claim_no', '2609006')->sole();
        $this->assertSame(['CLAIM', '20/40', 'Gabungan', 'Dent'], [$claim->status, $claim->od, $claim->defect_category, $claim->defect]);
        $this->assertSame('CUTP-509', QualityIssue::where('claim_no', '2609014')->first()->machine);

        // diedit & dihapus di website, lalu file yang sama (sudah dilengkapi Level) diimport lagi
        $claim->update(['qty_claim' => 99, 'defect' => 'Penyok']);
        QualityIssue::where('claim_no', '2609014')->orderBy('id')->first()->delete();
        $this->post(route('quality.import'), ['file' => $this->excel(array_map(fn ($r) => $r + ['Level Catagory ' => 'Level II'], array_slice($rows, 0, 3)))])
            ->assertSessionHas('success', 'Import selesai: 0 kasus baru, 2 dilengkapi, 1 sudah ada. 0 baris origin lain dilewati.');
        $this->assertSame([99, 'Penyok', 'Level II'], [$claim->fresh()->qty_claim, $claim->fresh()->defect, $claim->fresh()->level]);
        $this->assertSame(2, QualityIssue::count());
    }

    public function test_import_rejects_a_file_without_claim_columns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qi').'.xlsx';
        $w = new Writer;
        $w->openToFile($path);
        $w->addRow(Row::fromValues(['Tanggal', 'Mesin']));
        $w->close();
        $this->actingAs($this->user('produksi'))->post(route('quality.import'), ['file' => new UploadedFile($path, 'x.xlsx', null, null, true)])->assertSessionHas('error');
        // rekap QA lain dengan kolom yang sama tetapi tanpa judul "Data Claim Customer periode …"
        $this->post(route('quality.import'), ['file' => $this->excel([[]], false)])->assertSessionHas('error');
        $this->assertSame(0, QualityIssue::count());
    }

    public function test_dashboard_with_only_one_month_shows_no_false_zeros_or_comparison(): void
    {
        $this->actingAs($this->user('produksi'))->post(route('quality.import'), ['file' => $this->excel([[]])])->assertSessionHasNoErrors();
        $s = new QualityIssueStats;
        $d = $s->build($s->filters([]));
        $this->assertSame([9, 9, false], [$d['from'], $d['through'], $d['has_prev']]);
        $this->assertSame([null, 1, null], array_column(array_slice($d['monthly']['current'], 7, 3), 'cases'));
        $this->get(route('dashboard.qir'))->assertOk()->assertSee('qi-categories')->assertDontSee('qi-compare')->assertDontSee('pembanding');
    }

    public function test_dashboard_compares_with_the_same_months_of_the_previous_year(): void
    {
        $make = fn (string $date, array $x = []) => QualityIssue::create($x + ['import_key' => $date.uniqid(), 'claim_date' => $date, 'status' => 'QIR', 'customer_name' => 'A', 'defect' => 'Dent', 'qty_claim' => 10]);
        $make('2025-02-10');
        $make('2025-12-10'); // sesudah bulan terakhir 2026: tidak ikut pembanding
        $make('2026-02-10', ['total_delivery' => 100, 'status' => 'CLAIM']);
        $make('2026-03-31', ['defect' => 'Karat']);
        $s = new QualityIssueStats;
        $d = $s->build($s->filters([]));
        $this->assertTrue($d['has_prev']);
        $this->assertSame([2026, 3, 2, 1], [$d['year'], $d['through'], $d['total']['cases'], $d['prev']['cases']]);
        $this->assertSame([1, 1, 10.0], [$d['total']['claim'], $d['total']['ratio_cases'], $d['total']['ratio']]);
        $this->assertSame([0, 1, 1, null], array_column(array_slice($d['monthly']['current'], 0, 4), 'cases'));
        $this->assertSame(100.0, $d['defects'][1]['cumulative']);
        $this->assertSame(1, $s->build($s->filters(['year' => 2026, 'status' => 'claim']))['total']['cases']);
    }
}
