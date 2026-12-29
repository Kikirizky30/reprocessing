<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EvaluationForm;
use App\Models\FormOption;
use App\Models\ImportBatch;
use App\Models\Machine;
use App\Models\Material;
use App\Models\Operator;
use App\Models\PackingForm;
use App\Models\PackingVerification;
use App\Models\ProductionForm;
use App\Models\ProductionSchedule;
use App\Models\QualityIssue;
use App\Models\RepairReport;
use App\Models\User;
use App\Services\PerformanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Viewer & Warehouse: semua menu hanya dilihat (kecuali Unduh Foto), dan di-export, tanpa isi / edit / hapus / import. */
class ViewerReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'username' => $role, 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    /** @return array{0: string, 1: Area, 2: array<string, int>} tanggal, area, id form per jenis */
    private function forms(User $karu): array
    {
        $date = now()->toDateString();
        $area = Area::create(['name' => 'Area 01']);
        $machine = Machine::create(['code' => 'CUTP-501', 'type' => 'CUTP', 'area_id' => $area->id]);
        $base = ['user_id' => $karu->id, 'form_date' => $date, 'shift' => 1, 'created_by' => $karu->id];
        $production = ProductionForm::create($base + ['area_id' => $area->id]);
        $production->items()->create(['machine_id' => $machine->id, 'order_no' => '408894', 'ok_qty' => 900, 'working_minutes' => 460]);

        return [$date, $area, [
            'production' => $production->id,
            'evaluation' => EvaluationForm::create($base + ['area_id' => $area->id])->id,
            'packing' => PackingForm::create($base + ['kind' => 'packing', 'packing_area' => 'eksisting'])->id,
            'repair' => RepairReport::create($base + ['job_type' => 'repair', 'source' => 'tubing', 'start_time' => '07:00', 'end_time' => '15:00'])->id,
            'packing-verification' => PackingVerification::create($base)->id,
        ]];
    }

    #[TestWith(['viewer'])]
    #[TestWith(['warehouse'])]
    public function test_viewer_can_open_every_page_without_any_button_that_changes_data(string $role): void
    {
        $karu = $this->user('karu');
        [$date, $area, $ids] = $this->forms($karu);
        $customer = Customer::create(['name' => 'RINNAI INDONESIA']);
        Material::create(['code' => 'X1B13AIA0100+08620']);
        Operator::create(['name' => 'Budi']);
        FormOption::create(['group' => 'dt', 'label' => 'Briefing', 'dt_type' => 'planned']);
        FormOption::create(['group' => 'setup', 'label' => 'Setting Awal']);
        QualityIssue::create(['import_key' => 'uji', 'claim_date' => $date, 'status' => 'QIR', 'customer_name' => 'DPM', 'defect' => 'Dent', 'od' => '31.8', 'thickness' => 6.3, 'length' => 294, 'qty_claim' => 5]);
        $employee = Employee::create(['name' => 'Budi Karyawan', 'code' => 'KA001']);
        $karu->update(['employee_id' => $employee->id]);
        ProductionSchedule::create(['schedule_date' => $date, 'machine_id' => Machine::where('code', 'CUTP-501')->value('id'), 'order_no' => '408894', 'customer_id' => $customer->id, 'source' => 'manual', 'planned_qty' => 100]);
        $batch = ImportBatch::create(['type' => 'daily', 'user_id' => $karu->id, 'file_name' => 'harian.xlsx', 'file_path' => 'imports/harian.xlsx', 'status' => 'preview', 'rows_valid' => 1, 'groups' => []]);
        $order = DB::table('production_orders')->insertGetId(['order_no' => '408894', 'customer_id' => $customer->id]);
        $report = DB::table('production_reports')->insertGetId(['production_date' => $date, 'shift' => 1, 'machine_id' => Machine::where('code', 'CUTP-501')->value('id'), 'order_no' => '408894', 'production_order_id' => $order, 'customer_id' => $customer->id, 'import_batch_id' => $batch->id]);
        $this->actingAs($this->user($role));

        $this->get('/')->assertOk()->assertSee('Monitoring Karu')->assertSee('Form Rekapitulasi')->assertSee('Form Daily Supervisor')
            ->assertSee('Jadwal Produksi')->assertSee('Permintaan Bahan')->assertSee('Import Data')->assertSee('Data Master')->assertSee('Karyawan &amp; Akun', false)->assertSee('Log Aktivitas')
            ->assertDontSee('Unduh Foto');
        $this->get(route('forms.monitoring'))->assertOk();
        $this->getJson(route('forms.monitoring.data', ['date' => $date]))->assertOk()->assertJsonPath('machines.0.code', 'CUTP-501');

        $pages = [
            route('forms.production.index'), route('forms.production.day', $date), route('forms.production.area', [$date, $area->id]),
            route('forms.evaluation.index'), route('forms.evaluation.day', $date), route('forms.evaluation.area', [$date, $area->id]),
            route('forms.packing.sheet', ['packing', $date]), route('forms.repair.day', $date), route('forms.packing-verification.day', $date),
            route('forms.production.show', $ids['production']), route('forms.evaluation.show', $ids['evaluation']), route('forms.packing.show', $ids['packing']),
            route('forms.repair.show', $ids['repair']), route('forms.packing-verification.show', $ids['packing-verification']),
            route('schedules.index', ['from' => $date]), route('schedules.imports'), route('material.index'),
            route('imports.index'), route('imports.show', $batch), route('reports.index', ['from' => $date, 'to' => $date, 'shift' => 1]), route('orders.show', '408894'), route('customers.show', $customer),
            route('quality.index'), route('dashboard.qir'), route('dashboard.downtime'), route('performance.show', array_key_first(PerformanceService::processes())),
            route('master.machines.index'), route('master.materials.index'), route('master.customers.index'), route('master.operators.index'), route('master.downtimes.index'), route('master.options.index'),
            route('employees.index'), route('activity.index', ['from' => $date]),
        ];
        foreach ($pages as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $html = str_replace('btn btn-danger w-full !h-12', '', $html); // tombol buka alarm di akun Warehouse, bukan pengubah data
            foreach (['/edit"', '/create', '/imports/template', 'value="DELETE"', 'btn-danger', '/hapus"', 'openEdit(', 'openStatus(', "dispatch('master-add')"] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "$url memuat $forbidden");
            }
            // satu-satunya formulir pengirim data: tombol keluar
            preg_match_all('/<form[^>]*method="POST"[^>]*>/i', $html, $posts);
            $this->assertSame([], array_values(array_filter($posts[0], fn ($form) => ! str_contains($form, route('logout')))), "$url memuat formulir pengubah data");
        }
        $this->get(route('forms.production.show', $ids['production']))->assertSee('Riwayat perubahan')->assertSee('Terakhir diubah');
        $this->getJson(route('employees.card', $employee))->assertOk()->assertJsonPath('edit_url', null);
        $this->getJson(route('reports.show', $report))->assertOk();
        $this->getJson(route('dashboard.kpi', ['type' => 'dept', 'month' => now()->format('Y-m'), 'area_id' => $area->id]))->assertOk();
        $this->get(route('forms.production.area', [$date, $area->id]))->assertSee(route('forms.production.show', $ids['production']));
    }

    #[TestWith(['viewer'])]
    #[TestWith(['warehouse'])]
    public function test_viewer_can_export_but_cannot_change_anything_even_by_direct_address(string $role): void
    {
        $karu = $this->user('karu');
        [$date, $area, $ids] = $this->forms($karu);
        $this->actingAs($this->user($role));

        foreach ($ids as $kind => $id) {
            $this->get(route("forms.$kind.edit", $id))->assertForbidden();
            $this->put(route("forms.$kind.update", $id), [])->assertForbidden();
            $this->delete(route("forms.$kind.destroy", $id))->assertForbidden();
            $this->get($kind === 'packing' ? route('forms.packing.create', 'packing') : route("forms.$kind.create"))->assertForbidden();
            $this->post($kind === 'packing' ? route('forms.packing.store', 'packing') : route("forms.$kind.store"), [])->assertForbidden();
        }
        foreach (['production', 'repair', 'packing-verification'] as $kind) {
            $this->post(route("forms.$kind.destroy-many"), ['ids' => [$ids[$kind]]])->assertForbidden();
        }
        $this->post(route('attachments.store'))->assertForbidden();
        $exports = [route('forms.production.export', ['from' => $date, 'to' => $date]), route('forms.evaluation.export', $ids['evaluation']), route('forms.packing.export', $ids['packing']),
            route('forms.repair.export', $ids['repair']), route('forms.repair.day-export', $date), route('forms.packing-verification.export', $ids['packing-verification']),
            route('forms.packing-verification.day-export', $date), route('schedules.export'), route('reports.export', ['from' => $date, 'to' => $date])];
        foreach ($exports as $url) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'), $url);
        }
        $this->get(route('forms.production.index'))->assertSee('Export');
        $this->get(route('forms.repair.show', $ids['repair']))->assertSee('Export QCC/QM/29');
        $this->get(route('reports.index'))->assertSee(route('reports.export'));
        $this->get(route('schedules.index'))->assertSee(route('schedules.export'));
        foreach ([route('imports.template'), route('employees.create'), route('quality.create'), route('quality.quick'),
            route('forms.photos.index'), route('forms.photos.download')] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->assertSame(1, ProductionForm::count());

        // semua alamat simpan / ubah / hapus ditolak, termasuk yang ditambahkan nanti; hanya profil sendiri & keluar yang boleh
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $method = collect($route->methods())->first(fn ($m) => ! in_array($m, ['GET', 'HEAD', 'OPTIONS'], true));
            if (! $method || ! in_array('auth', $route->gatherMiddleware(), true) || str_starts_with((string) $route->getName(), 'profile.') || $route->getName() === 'logout'
                || ($role === 'warehouse' && ($route->getName() === 'material.start' || str_starts_with((string) $route->getName(), 'push.')))) {
                continue;
            }
            $status = $this->json($method, preg_replace('/\{[^}]+\}/', '1', $route->uri()))->status();
            $this->assertContains($status, [403, 404], $method.' '.$route->uri()); // 404 = nomor 1 tidak ada di data tes
            $checked += $status === 403 ? 1 : 0;
        }
        $this->assertGreaterThan(30, $checked);
        $this->put(route('profile.theme'), ['color' => 'hijau'])->assertSuccessful();

        // form yang sudah dihapus tetap tertutup untuk Viewer
        ProductionForm::find($ids['production'])->delete();
        $this->get(route('forms.production.show', $ids['production']))->assertNotFound();
    }

    #[TestWith(['viewer'])]
    #[TestWith(['warehouse'])]
    public function test_viewer_sees_photos_attached_to_a_form_but_not_loose_uploads(string $role): void
    {
        Storage::fake('local');
        $karu = $this->user('karu');
        [, , $ids] = $this->forms($karu);
        $photo = function (array $extra = []) use ($karu): Attachment {
            $path = 'evidence/'.uniqid().'.jpg';
            Storage::disk('local')->put($path, 'foto');

            return Attachment::find(DB::table('attachments')->insertGetId($extra + ['user_id' => $karu->id, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]));
        };
        $report = RepairReport::find($ids['repair']);
        $attached = $photo(['attachable_type' => $report->getMorphClass(), 'attachable_id' => $report->id]);
        $loose = $photo();

        $this->actingAs($this->user($role));
        $this->get(route('attachments.show', $attached))->assertOk();
        $this->get(route('attachments.show', $loose))->assertForbidden();
    }
}
