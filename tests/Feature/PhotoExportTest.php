<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\EvaluationForm;
use App\Models\FormOption;
use App\Models\Machine;
use App\Models\PackingForm;
use App\Models\PackingVerification;
use App\Models\ProductionForm;
use App\Models\QualityIssue;
use App\Models\RepairReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class PhotoExportTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-16';

    private User $karu;

    private Machine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->karu = $this->user('karu', 'Budi Santoso');
        $this->machine = Machine::where('code', 'M&P-502')->sole();
    }

    private function user(string $role, string $name): User
    {
        return User::create(['name' => $name, 'username' => strtolower(str_replace(' ', '', $name)), 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    private function photo(string $type, int $id, ?string $purpose = null, bool $stored = true): Attachment
    {
        $path = 'evidence/2026/12/'.uniqid('acak', true).'.jpg';
        if ($stored) {
            Storage::disk('local')->put($path, 'isi '.$path);
        }

        return Attachment::create(['user_id' => $this->karu->id, 'path' => $path, 'size' => 10, 'attachable_type' => $type, 'attachable_id' => $id, 'purpose' => $purpose]);
    }

    private function header(array $extra = []): array
    {
        return ['form_date' => self::DATE, 'shift' => 2, 'user_id' => $this->karu->id, 'created_by' => $this->karu->id] + $extra;
    }

    private function rekapan(string $date = self::DATE): ProductionForm
    {
        $form = ProductionForm::create(['form_date' => $date] + $this->header());
        $form->items()->create(['machine_id' => $this->machine->id, 'order_no' => '500002000692']);

        return $form;
    }

    /** @return array<string, string> [nama file => isi] */
    private function unzip(string $content): array
    {
        $file = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents($file, $content);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::CHECKCONS));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);

        return $out;
    }

    public function test_every_form_photo_is_downloaded_with_a_title_and_the_original_file_is_kept(): void
    {
        $item = $this->rekapan()->items->sole();
        $dt = FormOption::where('group', 'dt')->first() ?? FormOption::create(['group' => 'dt', 'label' => 'Ganti cekam', 'sort' => 1]);
        $dt->update(['label' => 'Ganti cekam / pisau']);
        $problem = $item->problems()->create(['kind' => 'dt', 'form_option_id' => $dt->id, 'minutes' => 40]);
        $check = EvaluationForm::create($this->header())->checks()->create(['seq' => 1, 'check_time' => '21:15', 'machine_id' => $this->machine->id]);
        $packing = PackingForm::create($this->header(['kind' => 'packing', 'packing_area' => 'ekspansi']))->checks()->create(['seq' => 1, 'check_time' => '20:00', 'order_no' => '77']);
        $repairCheck = PackingForm::create($this->header(['kind' => 'repair', 'packing_area' => 'eksisting']))->checks()->create(['seq' => 1, 'check_time' => '19:30']);
        $box = PackingVerification::create($this->header(['machine_id' => $this->machine->id]))->items()->create([
            'seq' => 1, 'order_no' => '88', 'box_no' => '821', 'dia' => '28,6', 'thickness_mm' => 1.6, 'length_mm' => 520, 'rows' => 1, 'columns' => '1', 'per_shaft' => 1, 'qty' => 1, 'operator' => 'Ridwan', 'checker' => 'Sugeng',
        ]);
        $repair = RepairReport::create($this->header(['job_type' => 'sortir', 'source' => 'tubing', 'machine_id' => $this->machine->id, 'start_time' => '16:00', 'end_time' => '17:00']));
        $issue = QualityIssue::create(['import_key' => 'uji-1', 'claim_date' => self::DATE, 'status' => 'CLAIM', 'claim_no' => '12/QA', 'customer_name' => 'ASTEMO', 'defect' => 'Penyok']);

        $first = $this->photo('production_item', $item->id);
        $this->photo('production_item', $item->id);
        $this->photo('production_problem', $problem->id);
        $this->photo('evaluation_check', $check->id, Attachment::VISUAL_PIPE);
        $this->photo('evaluation_check', $check->id);
        $this->photo('packing_check', $packing->id, Attachment::VISUAL_PIPE);
        $this->photo('packing_check', $repairCheck->id);
        $this->photo('packing_verification_item', $box->id);
        $this->photo('repair_report', $repair->id, RepairReport::REPORT_PHOTO);
        $this->photo('quality_issue', $issue->id);

        $master = $this->user('master', 'Admin');
        $this->actingAs($master)->get(route('forms.photos.index', ['from' => self::DATE, 'to' => self::DATE]))->assertOk()
            ->assertSee('10 foto')->assertSee('Unduh semua')->assertSee('2026-12-16_Shift-2_M-P-502_PRO-500002000692_Foto-Produksi_Budi-Santoso_1.jpg');

        $files = $this->unzip($this->actingAs($master)->get(route('forms.photos.download', ['from' => self::DATE, 'to' => self::DATE]))->assertOk()->streamedContent());
        $this->assertEqualsCanonicalizing([
            '2026-12-16/Form Rekapan/2026-12-16_Shift-2_M-P-502_PRO-500002000692_Foto-Produksi_Budi-Santoso_1.jpg',
            '2026-12-16/Form Rekapan/2026-12-16_Shift-2_M-P-502_PRO-500002000692_Foto-Produksi_Budi-Santoso_2.jpg',
            '2026-12-16/Form Rekapan/2026-12-16_Shift-2_M-P-502_PRO-500002000692_Downtime-Ganti-cekam-pisau_Budi-Santoso_1.jpg',
            '2026-12-16/Daily Supervisor/2026-12-16_Shift-2_M-P-502_Jam-21.15_Visual-Pipa_Budi-Santoso_1.jpg',
            '2026-12-16/Daily Supervisor/2026-12-16_Shift-2_M-P-502_Jam-21.15_Evidence-Pengecekan_Budi-Santoso_1.jpg',
            '2026-12-16/Packing/2026-12-16_Shift-2_Ekspansi_Jam-20.00_PRO-77_Packing-Visual-Pipa_Budi-Santoso_1.jpg',
            '2026-12-16/Repair/2026-12-16_Shift-2_Eksisting_Jam-19.30_Repair-Evidence_Budi-Santoso_1.jpg',
            '2026-12-16/Verifikasi Packing/2026-12-16_Shift-2_M-P-502_PRO-88_Box-821_Foto-Box_Budi-Santoso_1.jpg',
            '2026-12-16/Repair/2026-12-16_Shift-2_M-P-502_Laporan-Sortir_Budi-Santoso_1.jpg',
            '2026-12-16/Quality Issue/2026-12-16_ASTEMO_Claim-12-QA_Penyok_1.jpg',
        ], array_keys($files));
        $this->assertSame('isi '.$first->path, $files['2026-12-16/Form Rekapan/2026-12-16_Shift-2_M-P-502_PRO-500002000692_Foto-Produksi_Budi-Santoso_1.jpg']);
        Storage::disk('local')->assertExists($first->path);

        // per jenis: Repair memuat form repair dan laporan repair
        $repairs = $this->unzip($this->actingAs($master)->get(route('forms.photos.download', ['from' => self::DATE, 'to' => self::DATE, 'type' => 'repair']))->streamedContent());
        $this->assertCount(2, $repairs);

        // satu foto yang dibuka lalu disimpan dari browser juga berjudul
        $this->actingAs($master)->get(route('attachments.show', $first))->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename=2026-12-16_Shift-2_M-P-502_PRO-500002000692_Foto-Produksi_Budi-Santoso.jpg');
    }

    public function test_only_photos_of_existing_forms_in_the_period_are_included_and_missing_files_are_listed(): void
    {
        $master = $this->user('master', 'Admin');
        $kept = $this->rekapan();
        $deleted = $this->rekapan();
        $this->photo('production_item', $kept->items->sole()->id);
        $this->photo('production_item', $kept->items->sole()->id, stored: false);
        $this->photo('production_item', $deleted->items->sole()->id);
        $this->photo('production_item', $this->rekapan('2026-12-17')->items->sole()->id);
        $deleted->delete();

        $files = $this->unzip($this->actingAs($master)->get(route('forms.photos.download', ['from' => self::DATE]))->assertOk()->streamedContent());
        $this->assertCount(2, $files);
        $this->assertStringContainsString('Foto-Produksi_Budi-Santoso_2.jpg', $files['FOTO TIDAK DITEMUKAN.txt']);

        $this->actingAs($master)->get(route('forms.photos.download', ['from' => '2026-01-01']))->assertRedirect()->assertSessionHas('error');
        $this->actingAs($master)->get(route('forms.photos.download', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertOk();
        $this->actingAs($master)->get(route('forms.photos.download', ['from' => '2026-12-01', 'to' => '2027-01-01']))->assertSessionHasErrors('to');
    }

    public function test_only_master_can_download_photos(): void
    {
        foreach (['karu' => $this->karu, 'produksi' => $this->user('produksi', 'Supervisor'), 'warehouse' => $this->user('warehouse', 'Gudang')] as $user) {
            foreach (['forms.photos.index', 'forms.photos.download'] as $route) {
                $this->actingAs($user)->get(route($route))->assertForbidden();
            }
            $this->actingAs($user)->get(route('profile.edit'))->assertOk()->assertDontSee('Unduh Foto')->assertDontSee('nav-backup', false);
        }
        $this->actingAs($this->user('master', 'Admin'))->get(route('forms.photos.index'))->assertOk()->assertSee('nav-backup', false)->assertSee('Unduh Foto');
    }
}
