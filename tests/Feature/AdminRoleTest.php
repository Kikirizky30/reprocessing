<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Role Admin & Supervisor: semua menu Admin Master kecuali Unduh Foto dan akun Admin Master. */
class AdminRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $master;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->user('master', 'Rizki');
        $this->admin = $this->user('administrator', 'Admin Satu');
    }

    private function user(string $role, string $name): User
    {
        $employee = Employee::create(['name' => $name]);

        return User::create(['name' => $name, 'username' => strtolower(str_replace(' ', '', $name)), 'password' => 'rahasia123', 'role' => $role, 'is_active' => true, 'employee_id' => $employee->id]);
    }

    private function form(User $user, array $extra = []): array
    {
        return $extra + ['name' => $user->name, 'username' => $user->username, 'role' => $user->role, 'is_active' => 1];
    }

    public function test_admin_opens_every_menu_except_photo_download(): void
    {
        $menus = ['dashboard', 'dashboard.downtime', 'performance.index', 'dashboard.qir', 'schedules.index', 'material.index', 'forms.monitoring',
            'forms.production.index', 'forms.evaluation.index', 'imports.index', 'reports.index', 'quality.index', 'master.machines.index',
            'master.materials.index', 'master.customers.index', 'master.operators.index', 'master.downtimes.index', 'master.options.index',
            'employees.index', 'activity.index'];
        $spv = $this->user('produksi', 'Supervisor');
        foreach ($menus as $menu) {
            $status = $this->actingAs($this->master)->get(route($menu))->status();
            $this->assertContains($status, [200, 302], $menu);
            $this->assertSame($status, $this->actingAs($this->admin)->get(route($menu))->status(), $menu);
            $this->assertSame($status, $this->actingAs($spv)->get(route($menu))->status(), $menu);
        }
        $this->actingAs($this->admin)->get(route('forms.repair.create'))->assertOk();
        $this->actingAs($this->admin)->get(route('employees.index'))->assertDontSee('Unduh Foto')->assertSee('Log Aktivitas');

        foreach (['forms.photos.index', 'forms.photos.download'] as $route) {
            $this->actingAs($this->admin)->get(route($route))->assertForbidden();
            $this->actingAs($spv)->get(route($route))->assertForbidden();
        }
        $this->actingAs($spv)->get(route('employees.edit', $this->master->employee))->assertForbidden();
        $this->actingAs($spv)->put(route('employees.update', $spv->employee), $this->form($spv, ['role' => 'master']))->assertSessionHasErrors('role');
        $this->actingAs($this->master)->get(route('forms.photos.index'))->assertOk();
    }

    public function test_admin_manages_other_accounts_but_never_an_admin_master(): void
    {
        $spv = $this->user('produksi', 'Supervisor Satu');
        $this->actingAs($this->admin)->put(route('employees.update', $spv->employee), $this->form($spv, ['role' => 'viewer']))->assertRedirect(route('employees.index'));
        $this->assertSame('viewer', $spv->refresh()->role);

        // tidak bisa menjadikan siapa pun Admin Master, termasuk dirinya
        $this->actingAs($this->admin)->get(route('employees.create'))->assertOk()->assertDontSee('value="master"', false)->assertSee('value="administrator"', false);
        foreach ([$spv, $this->admin] as $target) {
            $this->actingAs($this->admin)->put(route('employees.update', $target->employee), $this->form($target, ['role' => 'master']))->assertSessionHasErrors('role');
        }
        $this->actingAs($this->admin)->post(route('employees.store'), ['name' => 'Baru', 'create_account' => 1, 'username' => 'baru', 'password' => 'rahasia123', 'role' => 'master'])->assertSessionHasErrors('role');
        $this->assertSame(1, User::where('role', 'master')->count());

        // akun Admin Master tidak bisa dibuka, direset, dinonaktifkan, dihapus, atau dipulihkan
        $employee = $this->master->employee;
        $before = $this->master->refresh()->password;
        $this->actingAs($this->admin)->get(route('employees.edit', $employee))->assertForbidden();
        $this->actingAs($this->admin)->put(route('employees.update', $employee), $this->form($this->master, ['role' => 'viewer', 'password' => 'diambilalih1']))->assertForbidden();
        $this->actingAs($this->admin)->post(route('employees.toggle-active', $employee))->assertForbidden();
        $this->actingAs($this->admin)->delete(route('employees.destroy', $employee))->assertForbidden();
        $this->actingAs($this->admin)->post(route('employees.restore', $employee))->assertForbidden();
        $this->actingAs($this->admin)->get(route('employees.index'))->assertSee('Hanya Admin Master');
        $this->master->refresh();
        $this->assertSame(['master', true, $before], [$this->master->role, $this->master->is_active, $this->master->password]);
    }

    public function test_master_turns_another_master_into_admin(): void
    {
        $other = $this->user('master', 'Master Lama');
        $this->actingAs($this->master)->put(route('employees.update', $other->employee), $this->form($other, ['role' => 'administrator']))->assertRedirect(route('employees.index'));
        $this->assertSame('Admin', $other->refresh()->roleLabel());
        $this->actingAs($other)->get(route('forms.photos.index'))->assertForbidden();
    }
}
