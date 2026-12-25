<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\MaterialRequest;
use App\Models\ProductionSchedule;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebPushTest extends TestCase
{
    use RefreshDatabase;

    /** Kunci perangkat & contoh resmi dari RFC 8291 */
    private const DEVICE = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';

    private const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyFile = sys_get_temp_dir().'/webpush-test-'.bin2hex(random_bytes(6)).'.pem';
        config(['services.webpush.key_file' => $this->keyFile]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        parent::tearDown();
    }

    private function user(string $role): User
    {
        return User::firstOrCreate(['username' => $role.'1'], ['name' => ucfirst($role), 'password' => 'rahasia123', 'role' => $role, 'is_active' => true]);
    }

    private function device(string $id = 'a', string $role = 'warehouse'): PushSubscription
    {
        $url = 'https://fcm.googleapis.com/fcm/send/'.$id;

        return PushSubscription::create(['user_id' => $this->user($role)->id, 'endpoint' => $url, 'endpoint_hash' => hash('sha256', $url), 'p256dh' => self::DEVICE, 'auth' => self::AUTH]);
    }

    private function body(string $endpoint = 'https://fcm.googleapis.com/fcm/send/a', array $keys = []): array
    {
        return ['endpoint' => $endpoint, 'keys' => $keys + ['p256dh' => self::DEVICE, 'auth' => self::AUTH]];
    }

    private function requestMaterial(): void
    {
        $machine = Machine::firstOrCreate(['code' => 'CUTP-501'], ['type' => 'CUTP', 'is_active' => true]);
        $pro = ProductionSchedule::create(['schedule_date' => now()->toDateString(), 'machine_id' => $machine->id, 'order_no' => '500000451683']);
        $this->actingAs($this->user('karu'))->post(route('material.store'), ['items' => [['machine_id' => $machine->id, 'schedule_id' => $pro->id, 'shift' => 1, 'purpose' => 'cutting',
            'batches' => [['batch_no' => 'B1', 'length_mm' => 6000, 'qty' => 30]]]]])->assertSessionHas('success');
    }

    public function test_encryption_matches_the_official_rfc_8291_example(): void
    {
        $private = WebPush::decode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
        $public = WebPush::decode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $der = hex2bin('30770201010420').$private.hex2bin('a00a06082a8648ce3d030107a144034200').$public;
        $key = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n");

        $out = WebPush::encrypt('When I grow up, I want to be a watermelon', WebPush::decode(self::DEVICE), WebPush::decode(self::AUTH), $key, WebPush::decode('DGv6ra1nlYgDCS1FRnbzlw'));
        $this->assertSame('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', WebPush::encode($out));
    }

    public function test_new_call_is_pushed_to_active_warehouse_devices_with_a_valid_signature(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        $this->device('a');
        $this->device('b', 'karu');
        $this->requestMaterial();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $this->assertSame('https://fcm.googleapis.com/fcm/send/a', $r->url());
            $this->assertSame(['aes128gcm', '14400', 'high'], [$r->header('Content-Encoding')[0], $r->header('TTL')[0], $r->header('Urgency')[0]]);
            $this->assertMatchesRegularExpression('/^vapid t=([\w-]+\.[\w-]+)\.([\w-]+), k=([\w-]+)$/', $r->header('Authorization')[0]);
            preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $r->header('Authorization')[0], $m);
            $this->assertSame('https://fcm.googleapis.com', json_decode(WebPush::decode($m[2]), true)['aud']);
            $this->assertSame((new WebPush)->publicKey(), $m[4]);

            // tanda tangan 64 byte dikembalikan ke DER lalu diperiksa dengan kunci publik
            $int = function (string $n) {
                $n = ltrim($n, "\0");
                $n = ord($n[0]) > 127 ? "\0".$n : $n;

                return "\x02".chr(strlen($n)).$n;
            };
            $raw = WebPush::decode($m[3]);
            $this->assertSame(64, strlen($raw));
            $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
            $public = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($this->keyFile)))['key'];

            return openssl_verify($m[1].'.'.$m[2], "\x30".chr(strlen($seq)).$seq, $public, OPENSSL_ALGO_SHA256) === 1;
        });

        // role diganti / akun nonaktif: tidak dikirimi lagi
        $this->user('warehouse')->update(['is_active' => false]);
        MaterialRequest::query()->update(['status' => 'done']);
        $this->requestMaterial();
        Http::assertSentCount(1);
    }

    public function test_device_is_only_notified_for_machines_in_its_own_area(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        Machine::create(['code' => 'CUTP-501', 'type' => 'CUTP', 'is_active' => true, 'building' => 'Gd Eksisting']);
        $this->device('semua');
        foreach (['lama' => 'Gd Eksisting', 'baru' => 'Gd Ekspansi'] as $id => $building) {
            $user = User::create(['username' => $id, 'name' => $id, 'password' => 'rahasia123', 'role' => 'warehouse', 'building' => $building, 'is_active' => true]);
            $this->device($id)->update(['user_id' => $user->id]);
        }
        $this->requestMaterial();
        $this->assertSame(['lama', 'semua'], Http::recorded()->map(fn ($r) => basename($r[0]->url()))->sort()->values()->all());
    }

    public function test_push_failure_never_blocks_the_call_and_expired_devices_are_removed(): void
    {
        Http::fake(['*/send/gone' => Http::response('', 410), '*/send/error' => Http::response('', 500), '*/send/down' => Http::failedConnection()]);
        $this->device('gone');
        $this->device('error');
        $this->device('down');
        $this->requestMaterial();
        $this->assertSame(1, MaterialRequest::where('status', 'open')->count());
        $this->assertSame(['down', 'error'], PushSubscription::pluck('endpoint')->map(fn ($e) => basename($e))->sort()->values()->all());
    }

    public function test_warehouse_registers_tests_and_removes_a_device(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        $this->actingAs($this->user('warehouse'))->get(route('material.index'))->assertOk()->assertSee('Aktifkan notifikasi')->assertSee((new WebPush)->publicKey());
        $this->postJson(route('push.store'), $this->body())->assertOk();
        $this->postJson(route('push.store'), $this->body())->assertOk(); // dibuka lagi: tidak dobel
        $this->assertSame(1, PushSubscription::count());
        $this->postJson(route('push.test'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a'])->assertOk()->assertExactJson(['sent' => 1]);
        $this->deleteJson(route('push.destroy'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a'])->assertOk();
        $this->assertSame(0, PushSubscription::count());

        // Keluar: perangkat ini berhenti menerima
        $this->postJson(route('push.store'), $this->body())->assertOk();
        $this->device('lain');
        $this->post(route('logout'));
        $this->assertSame(['lain'], PushSubscription::pluck('endpoint')->map(fn ($e) => basename($e))->all());
    }

    public function test_foreign_addresses_bad_keys_and_other_roles_are_rejected(): void
    {
        $this->actingAs($this->user('warehouse'));
        foreach (['http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://evilfcm.googleapis.com.example.com/x', 'https://fcm.googleapis.com:8080/x', 'https://notfcm.googleapis.com/x'] as $url) {
            $this->postJson(route('push.store'), $this->body($url))->assertJsonValidationErrors('endpoint');
        }
        $this->postJson(route('push.store'), $this->body(keys: ['p256dh' => WebPush::encode("\x04".str_repeat('a', 64))]))->assertJsonValidationErrors('keys.p256dh');
        $this->postJson(route('push.store'), $this->body(keys: ['auth' => 'abc']))->assertJsonValidationErrors('keys.auth');
        foreach (['karu', 'produksi', 'viewer'] as $role) {
            $this->actingAs($this->user($role))->postJson(route('push.store'), $this->body())->assertForbidden();
        }
        $this->actingAs($this->user('karu'))->get(route('material.index'))->assertDontSee('Aktifkan notifikasi');
        $this->assertSame(0, PushSubscription::count());
    }
}
