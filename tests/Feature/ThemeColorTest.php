<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThemeColorTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $username, string $role): User
    {
        return User::create(['name' => ucfirst($username), 'username' => $username, 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    public function test_each_account_keeps_its_own_theme_color(): void
    {
        $karu = $this->user('karu1', 'karu');
        $gudang = $this->user('gudang1', 'warehouse');

        // belum memilih: oranye
        $this->actingAs($karu)->get('/profile')->assertOk()->assertSee('data-color="oranye"', false)->assertSee('Warna tema');

        $this->actingAs($karu)->putJson('/profile/theme', ['color' => 'army'])->assertOk()->assertJson(['color' => 'army']);
        $this->actingAs($karu->fresh())->get('/profile')->assertSee('data-color="army"', false);
        $this->actingAs($gudang)->get('/profile')->assertSee('data-color="oranye"', false);

        // merah SPINDO tetap bisa dipilih dan tidak kembali ke oranye
        $this->actingAs($karu)->putJson('/profile/theme', ['color' => 'merah'])->assertOk();
        $this->assertSame('merah', $karu->fresh()->theme_color);
        $this->actingAs($karu->fresh())->get('/profile')->assertDontSee('data-color="', false);
    }

    public function test_default_look_is_dark_orange_including_login_page(): void
    {
        $this->get('/login')->assertOk()->assertSee('data-theme="dark" data-color="oranye"', false);
        $this->actingAs($this->user('karu2', 'karu'))->get('/profile')->assertOk()->assertSee('data-theme="dark"', false)->assertSee('data-color="oranye"', false);
    }

    public function test_unknown_color_is_rejected_and_guests_cannot_save(): void
    {
        $this->putJson('/profile/theme', ['color' => 'biru'])->assertUnauthorized();

        $user = $this->user('spv1', 'produksi');
        $this->actingAs($user)->putJson('/profile/theme', ['color' => 'pink"><script>'])->assertStatus(422);
        $this->assertNull($user->fresh()->theme_color);
    }
}
