<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Machine;
use App\Models\MaterialRequest;
use App\Models\ProductionSchedule;
use App\Models\ScheduleProStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaterialRequestTest extends TestCase
{
    use RefreshDatabase;

    private Machine $machine;

    private ProductionSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $area = Area::firstOrCreate(['name' => 'Area 02']);
        $this->machine = Machine::firstOrCreate(['code' => 'CUTP-501'], ['type' => 'CUTP', 'area_id' => $area->id, 'is_active' => true]);
        $this->schedule = ProductionSchedule::create(['schedule_date' => now()->toDateString(), 'machine_id' => $this->machine->id, 'order_no' => '500000451683',
            'customer_id' => Customer::create(['name' => 'RINNAI INDONESIA'])->id, 'spec' => 'STAM 390 G', 'diameter_mm' => '22.2', 'thickness_mm' => 1.5, 'length_mm' => 210]);
    }

    private function user(string $role, string $suffix = '1'): User
    {
        return User::firstOrCreate(['username' => $role.$suffix], ['name' => ucfirst($role).$suffix, 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    private function payload(array $extra = []): array
    {
        return ['items' => [$this->item($extra)]];
    }

    private function item(array $extra = []): array
    {
        return $extra + ['machine_id' => $this->machine->id, 'schedule_id' => $this->schedule->id, 'shift' => 2, 'purpose' => 'cutting',
            'batches' => [['batch_no' => '5260817 e0a', 'length_mm' => 6440, 'qty' => 20], ['batch_no' => '5263115 E0A', 'length_mm' => 6440, 'qty' => 10]], 'note' => 'segera'];
    }

    /** Isian Pakai: semua batang terpakai kecuali $left di batch pertama. */
    private function used(MaterialRequest $call, int $left = 0): array
    {
        return ['used' => $call->items()->get()->mapWithKeys(fn ($i, $n) => [$i->id => $i->qty - ($n === 0 ? $left : 0)])->all()];
    }

    private function openRows(string $role = 'warehouse'): array
    {
        return $this->actingAs($this->user($role))->getJson(route('material.data'))->assertOk()->json('rows');
    }

    public function test_call_stays_open_for_warehouse_until_a_karu_finishes_it(): void
    {
        $this->assertSame([], $this->openRows());
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload())->assertRedirect(route('material.index'))->assertSessionHas('success');

        $row = $this->openRows()[0];
        $this->assertSame(['CUTP-501', '500000451683', 'RINNAI INDONESIA', 'Ø22,2 × 1,5 × 210', 30, 'segera', 'Karu1'],
            [$row['machine'], $row['order_no'], $row['customer'], $row['dimension'], $row['qty'], $row['note'], $row['requester']]);
        $this->travel(2)->hours();
        $this->assertCount(1, $this->openRows()); // tidak pernah berhenti sendiri

        // karu shift berikutnya boleh menutup
        $this->actingAs($this->user('karu', '2'))->post($row['done_url'], $this->used(MaterialRequest::sole()))->assertSessionHas('success');
        $this->assertSame([], $this->openRows());
        $call = MaterialRequest::sole();
        $this->assertSame(['done', 'Karu2'], [$call->status, $call->closer->name]);
        $this->assertSame(120, $call->toRow()['minutes']);
        $this->assertSame(['create', 'update'], ActivityLog::where('subject_type', 'material_request')->orderBy('id')->pluck('action')->all());

        // sudah ditutup: tidak bisa diubah lagi
        $this->actingAs($this->user('karu'))->post(route('material.cancel', $call))->assertSessionHas('error');
        $this->assertSame('done', $call->refresh()->status);
    }

    public function test_only_karu_can_finish_a_call_not_warehouse(): void
    {
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $call = MaterialRequest::sole();
        $this->actingAs($this->user('warehouse'))->get(route('material.index'))->assertOk()->assertDontSee('$store.material.finish(r)', false)->assertDontSee('Batalkan');
        $this->postJson(route('material.done', $call))->assertForbidden();
        $this->assertCount(1, $this->openRows()); // alarm tetap berbunyi

        $this->actingAs($this->user('karu'))->get(route('material.index'))->assertOk()->assertSee('$store.material.finish(r)', false);
        $this->postJson(route('material.done', $call), $this->used($call))->assertOk()->assertExactJson(['status' => 'done']);
        $this->assertSame('Karu1', $call->refresh()->closer->name);
        $this->assertSame([], $this->openRows());
    }

    public function test_warehouse_starts_a_call_and_it_stays_open_until_karu_finishes(): void
    {
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $call = MaterialRequest::sole();
        $this->get(route('material.index'))->assertDontSee('$store.material.begin(r)', false);
        foreach (['karu', 'viewer'] as $role) {
            $this->actingAs($this->user($role))->postJson(route('material.start', $call))->assertForbidden();
        }
        $this->assertNull($this->openRows()[0]['started_at']);

        $this->get(route('material.index'))->assertSee('$store.material.begin(r)', false);
        $this->postJson(route('material.start', $call))->assertOk()->assertExactJson(['status' => 'open', 'starter' => 'Warehouse1']);
        $started = $call->refresh()->started_at;
        $this->assertSame('Warehouse1', $this->openRows('karu')[0]['starter']); // masih terbuka, Karu melihat siapa yang menyiapkan

        // klik kedua / warehouse lain tidak mengganti yang pertama
        $this->travel(5)->minutes();
        $this->actingAs($this->user('warehouse', '2'))->postJson(route('material.start', $call))->assertOk()->assertJson(['starter' => 'Warehouse1']);
        $this->assertTrue($started->equalTo($call->refresh()->started_at));

        $this->actingAs($this->user('karu'))->postJson(route('material.done', $call), $this->used($call))->assertOk();
        $this->assertSame([], $this->openRows());

        // sudah ditutup sebelum Mulai ditekan: tidak bisa dimulai
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $second = MaterialRequest::latest('id')->first();
        $this->post(route('material.cancel', $second));
        $this->actingAs($this->user('warehouse'))->postJson(route('material.start', $second))->assertOk()->assertExactJson(['status' => 'cancelled', 'starter' => null]);
        $this->assertNull($second->refresh()->started_at);
    }

    public function test_warehouse_and_viewer_cannot_call_or_cancel_but_supervisor_can(): void
    {
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $call = MaterialRequest::sole();
        $this->actingAs($this->user('produksi'))->get(route('material.index'))->assertOk()->assertSee('$store.material.finish(r)', false)->assertSee('Panggil warehouse');
        $this->actingAs($this->user('warehouse'))->get(route('material.index'))->assertOk()->assertDontSee('$store.material.finish(r)', false)->assertDontSee('Panggil warehouse');
        $this->post(route('material.done', $call))->assertForbidden();
        $this->post(route('material.cancel', $call))->assertForbidden();
        $this->post(route('material.store'), $this->payload())->assertForbidden();
        $this->actingAs($this->user('viewer'))->get(route('material.index'))->assertOk()
            ->assertDontSee('$store.material.finish(r)', false)->assertDontSee('$store.material.begin(r)', false)->assertDontSee('Panggil warehouse');
        $this->getJson(route('material.data'))->assertOk()->assertJsonCount(1, 'rows');
        $this->post(route('material.done', $call))->assertForbidden();
        $this->post(route('material.cancel', $call))->assertForbidden();
        $this->post(route('material.store'), $this->payload())->assertForbidden();
        $this->assertSame('open', $call->refresh()->status);
    }

    public function test_alarm_runs_on_every_page_of_the_warehouse_account_only(): void
    {
        $alarm = 'Suara alarm belum aktif';
        $this->actingAs($this->user('warehouse'))->get(route('dashboard'))->assertOk()->assertSee($alarm);
        $this->get(route('material.index'))->assertOk()->assertSee($alarm);
        $this->get(route('schedules.index'))->assertOk()->assertSee($alarm);          // halaman yang hanya dilihat tetap membunyikan alarm
        $this->get(route('forms.production.index'))->assertOk()->assertSee($alarm);
        $this->actingAs($this->user('karu'))->get(route('material.index'))->assertOk()->assertSee('Panggil warehouse')->assertDontSee($alarm);
        $this->assertSame('material.index', $this->user('warehouse')->homeRoute());
    }

    public function test_duplicate_and_invalid_calls_are_rejected(): void
    {
        $this->actingAs($this->user('karu'));
        $this->post(route('material.store'), $this->payload())->assertSessionHasNoErrors();
        $this->post(route('material.store'), $this->payload())->assertSessionHasErrors('items.0.schedule_id');
        $this->post(route('material.store'), $this->payload(['batches' => [['batch_no' => '', 'length_mm' => 6000, 'qty' => 0]]]))->assertSessionHasErrors(['items.0.batches.0.batch_no', 'items.0.batches.0.qty']);
        $this->post(route('material.store'), $this->payload(['batches' => []]))->assertSessionHasErrors('items.0.batches');
        $this->post(route('material.store'), $this->payload(['batches' => array_fill(0, 9, ['batch_no' => 'A', 'length_mm' => 6000, 'qty' => 1])]))->assertSessionHasErrors('items.0.batches');
        $this->post(route('material.store'), $this->payload(['shift' => 4, 'purpose' => 'x']))->assertSessionHasErrors(['items.0.shift', 'items.0.purpose']);
        $this->assertSame(1, MaterialRequest::count());

        // dibatalkan: boleh memanggil lagi
        $this->post(route('material.cancel', MaterialRequest::sole()))->assertSessionHas('success');
        $this->post(route('material.store'), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(2, MaterialRequest::count());

        $noPro = ProductionSchedule::create(['schedule_date' => now()->toDateString(), 'machine_id' => $this->machine->id]);
        $this->post(route('material.store'), $this->payload(['schedule_id' => $noPro->id]))->assertSessionHasErrors('items.0.schedule_id');
        $closed = ProductionSchedule::create(['schedule_date' => now()->toDateString(), 'machine_id' => $this->machine->id, 'order_no' => '500000451999']);
        ScheduleProStatus::create(['order_no' => '500000451999', 'status' => 'selesai', 'user_id' => $this->user('produksi')->id]);
        $this->post(route('material.store'), $this->payload(['schedule_id' => $closed->id]))->assertSessionHasErrors('items.0.schedule_id');
        $this->machine->update(['is_active' => false]);
        $this->post(route('material.store'), $this->payload())->assertSessionHasErrors('items.0.machine_id');
    }

    public function test_several_requests_are_sent_at_once_and_all_rejected_when_one_is_wrong(): void
    {
        $other = Machine::create(['code' => 'CUTP-502', 'type' => 'CUTP', 'is_active' => true]);
        $pro2 = ProductionSchedule::create(['schedule_date' => now()->toDateString(), 'machine_id' => $other->id, 'order_no' => '500000451700']);
        $second = $this->item(['machine_id' => $other->id, 'schedule_id' => $pro2->id, 'batches' => [['batch_no' => 'B1', 'length_mm' => 6000, 'qty' => 5]]]);
        $this->actingAs($this->user('karu'));

        $this->post(route('material.store'), ['items' => [$this->item(), $second, $this->item()]])->assertSessionHasErrors('items.2.schedule_id'); // PRO & mesin sama dua kali
        $this->post(route('material.store'), ['items' => [$this->item(), ['batches' => [['batch_no' => 'B1', 'length_mm' => 6000, 'qty' => '']]] + $second]])->assertSessionHasErrors('items.1.batches.0.qty');
        $this->post(route('material.store'), ['items' => []])->assertSessionHasErrors('items');
        $this->post(route('material.store'), ['items' => array_fill(0, 11, $second)])->assertSessionHasErrors('items');
        $this->assertSame(0, MaterialRequest::count());

        $this->post(route('material.store'), ['items' => [$this->item(), $second]])
            ->assertSessionHas('success', 'Warehouse dipanggil untuk CUTP-501, CUTP-502 (2 permintaan). Tekan Selesai setelah bahan diterima.');
        $this->assertSame([['CUTP-501', 30], ['CUTP-502', 5]], array_map(fn ($r) => [$r['machine'], $r['qty']], $this->openRows()));
        // selesai per permintaan: yang lain tetap menunggu
        $this->actingAs($this->user('karu'))->postJson(route('material.done', MaterialRequest::first()), $this->used(MaterialRequest::first()))->assertOk();
        $this->assertSame(['CUTP-502'], array_column($this->openRows(), 'machine'));
    }

    public function test_karu_must_fill_used_qty_before_the_call_closes_and_left_is_calculated(): void
    {
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload())->assertSessionHasNoErrors();
        $call = MaterialRequest::sole();
        [$a, $b] = $call->items->all();
        $this->assertSame(['5260817 E0A', 6440, 20, null], [$a->batch_no, $a->length_mm, $a->qty, $a->leftQty()]);

        $url = route('material.done', $call);
        $this->postJson($url)->assertUnprocessable();
        $this->postJson($url, ['used' => [$a->id => 20]])->assertJsonValidationErrors("used.{$b->id}");
        $this->postJson($url, ['used' => [$a->id => 21, $b->id => 10]])->assertJsonValidationErrors(["used.{$a->id}" => 'Pakai batch 5260817 E0A tidak boleh lebih dari Bon (20).']);
        $this->assertSame('open', $call->refresh()->status); // alarm tetap berbunyi
        $this->assertNull($a->refresh()->used_qty);

        $this->postJson($url, ['used' => [$a->id => 17, $b->id => 0]])->assertOk();
        $row = $this->getJson(route('material.data'))->json('recent.0');
        $this->assertSame([30, 17, 13, [3, 10]], [$row['qty'], $row['used'], $row['left'], array_column($row['items'], 'left')]);
    }

    public function test_bon_print_page_follows_the_paper_form(): void
    {
        $this->schedule->update(['material_code' => 'UAB0000A', 'diameter_mm' => '40/20']);
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $call = MaterialRequest::sole();
        $this->postJson(route('material.done', $call), $this->used($call, 3))->assertOk();
        foreach (['karu', 'warehouse', 'produksi', 'viewer'] as $role) {
            $this->actingAs($this->user($role))->get(route('material.print', $call))->assertOk()
                ->assertSee('BON PERMINTAAN PIPA')->assertSee('500000451683')->assertSee('RINNAI INDONESIA')->assertSee('<span class="ring">II</span>', false)
                ->assertSeeInOrder(['5260817 E0A', 'UAB0000A', '<td>40</td><td>20</td><td>1,5</td>', '<td>6440</td><td>20</td><td>17</td><td>3</td>', '5263115 E0A'], false);
        }
    }

    public function test_request_without_batches_from_before_the_bon_form_can_still_be_finished(): void
    {
        $call = MaterialRequest::create(['machine_id' => $this->machine->id, 'order_no' => '500000451683', 'qty' => 5, 'status' => 'open', 'requested_by' => $this->user('karu')->id]);
        $this->actingAs($this->user('karu'))->postJson(route('material.done', $call))->assertOk()->assertExactJson(['status' => 'done']);
    }

    public function test_open_call_survives_a_replaced_schedule_row(): void
    {
        $this->actingAs($this->user('karu'))->post(route('material.store'), $this->payload());
        $this->schedule->delete();
        $this->assertSame('500000451683', $this->openRows()[0]['order_no']);
    }

    public function test_warehouse_account_only_handles_machines_in_its_own_area(): void
    {
        $this->machine->update(['building' => 'Gd Eksisting']);
        $calls = ['CUTP-501' => $this->machine];
        foreach (['CUTP-506' => 'Gd Ekspansi', 'CUTP-599' => null] as $code => $building) {
            $calls[$code] = Machine::create(['code' => $code, 'type' => 'CUTP', 'is_active' => true, 'building' => $building]);
        }
        foreach ($calls as $code => $machine) {
            $calls[$code] = MaterialRequest::create(['machine_id' => $machine->id, 'order_no' => '500000451683', 'qty' => 5, 'status' => 'open', 'requested_by' => $this->user('karu')->id]);
        }
        $this->user('warehouse', '-lama')->update(['building' => 'Gd Eksisting']);
        $this->user('warehouse', '-baru')->update(['building' => 'Gd Ekspansi']);
        $see = fn (string $role, string $suffix, string $key = 'rows') => collect($this->actingAs($this->user($role, $suffix))->getJson(route('material.data'))->assertOk()->json($key))->pluck('machine')->sort()->values()->all();

        // mesin tanpa gedung masuk ke semua warehouse, supaya tidak ada panggilan yang hilang
        $this->assertSame(['CUTP-501', 'CUTP-599'], $see('warehouse', '-lama'));
        $this->assertSame(['CUTP-506', 'CUTP-599'], $see('warehouse', '-baru'));
        foreach ([['warehouse', '1'], ['karu', '1'], ['produksi', '1'], ['master', '1']] as [$role, $suffix]) {
            $this->assertSame(['CUTP-501', 'CUTP-506', 'CUTP-599'], $see($role, $suffix), $role);
        }

        $this->actingAs($this->user('warehouse', '-baru'))->get(route('material.index'))->assertOk()->assertSee('Area Ekspansi');
        $this->postJson(route('material.start', $calls['CUTP-501']))->assertForbidden();
        $this->get(route('material.print', $calls['CUTP-501']))->assertForbidden();
        $this->assertNull($calls['CUTP-501']->refresh()->started_at);
        $this->postJson(route('material.start', $calls['CUTP-506']))->assertOk();
        $this->get(route('material.print', $calls['CUTP-506']))->assertOk();

        MaterialRequest::query()->update(['status' => 'done', 'closed_by' => $this->user('karu')->id, 'closed_at' => now()]);
        $this->assertSame(['CUTP-501', 'CUTP-599'], $see('warehouse', '-lama', 'recent'));
    }

    public function test_admin_sets_the_warehouse_area_and_it_is_cleared_for_other_roles(): void
    {
        $data = ['name' => 'Gudang Satu', 'create_account' => 1, 'username' => 'gudang1', 'password' => 'rahasia123', 'role' => 'warehouse', 'building' => 'Gd Ekspansi'];
        $this->actingAs($this->user('master'))->get(route('employees.create'))->assertOk()->assertSee('Area warehouse');
        $this->post(route('employees.store'), ['building' => 'Gd Lain'] + $data)->assertSessionHasErrors('building');
        $this->post(route('employees.store'), $data)->assertSessionHasNoErrors();
        $user = User::where('username', 'gudang1')->sole();
        $this->assertSame('Gd Ekspansi', $user->building);
        $this->get(route('employees.index', ['q' => 'gudang1']))->assertOk()->assertSee('Area Ekspansi');

        $edit = ['name' => 'Gudang Satu', 'username' => 'gudang1', 'is_active' => 1];
        $this->put(route('employees.update', $user->employee), $edit + ['role' => 'warehouse', 'building' => ''])->assertSessionHasNoErrors();
        $this->assertNull($user->refresh()->building); // semua area
        $this->put(route('employees.update', $user->employee), $edit + ['role' => 'viewer', 'building' => 'Gd Ekspansi'])->assertSessionHasNoErrors();
        $this->assertNull($user->refresh()->building);
    }
}
