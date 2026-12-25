<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\WebPush;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Notifikasi permintaan bahan di perangkat warehouse: aktifkan, coba, matikan. */
class PushSubscriptionController extends Controller
{
    /** Dipanggil saat diaktifkan dan setiap halaman dibuka, jadi alamat perangkat yang berubah ikut diperbarui. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', fn (string $a, mixed $v, Closure $fail) => WebPush::allowedEndpoint((string) $v) || $fail('Browser ini belum didukung untuk notifikasi.')],
            'keys.p256dh' => ['required', 'string', 'max:100', fn (string $a, mixed $v, Closure $fail) => WebPush::validDeviceKey((string) $v) || $fail('Kunci perangkat tidak sah.')],
            'keys.auth' => ['required', 'string', 'max:30', fn (string $a, mixed $v, Closure $fail) => strlen(WebPush::decode((string) $v)) === 16 || $fail('Kunci perangkat tidak sah.')],
        ]);
        $device = PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $data['endpoint'])], [
            'user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'],
        ]);
        $request->session()->put('push_subscription_id', $device->id); // dihapus saat Keluar

        return response()->json(['status' => 'on']);
    }

    /** Notifikasi percobaan, hanya ke perangkat yang menekan tombolnya. */
    public function test(Request $request, WebPush $push): JsonResponse
    {
        $devices = $this->mine($request)->get();
        $sent = $push->send($devices, ['title' => 'Notifikasi aktif', 'body' => 'Permintaan bahan dari mesin akan muncul seperti ini.', 'url' => route('material.index', absolute: false), 'ids' => []]);

        return response()->json(['sent' => $sent], $sent ? 200 : 502);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->mine($request)->delete();

        return response()->json(['status' => 'off']);
    }

    private function mine(Request $request)
    {
        $endpoint = $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint'];

        return PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $endpoint));
    }
}
