<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(string $role, string $name): User
    {
        $employee = Employee::create(['name' => $name]);

        return User::create(['name' => $name, 'username' => strtolower(str_replace(' ', '', $name)), 'password' => 'rahasia123', 'role' => $role, 'is_active' => true, 'employee_id' => $employee->id]);
    }

    public function test_every_role_sets_replaces_and_removes_their_own_photo(): void
    {
        foreach (['master', 'administrator', 'produksi', 'karu', 'warehouse', 'viewer'] as $role) {
            $user = $this->user($role, 'Akun '.$role);
            $this->actingAs($user)->get(route('profile.edit'))->assertOk()->assertSee('Pasang foto')->assertDontSee('Hapus foto');

            $this->postJson(route('profile.photo.store'), ['photo' => UploadedFile::fake()->image('saya.jpg', 400, 400)])->assertOk();
            $first = $user->refresh()->photo_path;
            Storage::disk('local')->assertExists($first);
            $this->get(route('profile.edit'))->assertOk()->assertSee($user->photoUrl(), false)->assertSee('Ganti foto');
            $this->get($user->photoUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg');

            $url = $user->photoUrl();
            $this->postJson(route('profile.photo.store'), ['photo' => UploadedFile::fake()->image('baru.png', 400, 400)])->assertOk();
            Storage::disk('local')->assertMissing($first);
            $this->assertNotSame($url, $user->refresh()->photoUrl());

            $this->delete(route('profile.photo.destroy'))->assertSessionHas('success');
            $this->assertNull($user->refresh()->photo_path);
            $this->assertSame([], Storage::disk('local')->allFiles('avatars'));
            $this->get(route('profile.photo.show', $user))->assertNotFound();
        }
    }

    public function test_photo_shows_in_the_account_list_and_card_but_needs_login(): void
    {
        $karu = $this->user('karu', 'Budi');
        $this->actingAs($karu)->postJson(route('profile.photo.store'), ['photo' => UploadedFile::fake()->image('saya.jpg')])->assertOk();
        $url = $karu->refresh()->photoUrl();

        $this->actingAs($this->user('master', 'Rizki'))->get(route('employees.index'))->assertOk()->assertSee($url, false);
        $this->getJson(route('employees.card', $karu->employee))->assertOk()->assertJsonPath('photo', $url);

        $this->post(route('logout'));
        $this->get($url)->assertRedirect(route('login'));
        $this->postJson(route('profile.photo.store'), ['photo' => UploadedFile::fake()->image('x.jpg')])->assertUnauthorized();
    }

    public function test_only_reasonable_images_are_accepted(): void
    {
        $user = $this->user('karu', 'Budi');
        foreach ([UploadedFile::fake()->create('virus.php', 5, 'application/x-php'), UploadedFile::fake()->createWithContent('gambar.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), UploadedFile::fake()->image('besar.jpg')->size(3000), null] as $file) {
            $this->actingAs($user)->postJson(route('profile.photo.store'), ['photo' => $file])->assertJsonValidationErrors('photo');
        }
        $this->assertNull($user->refresh()->photo_path);
    }
}
