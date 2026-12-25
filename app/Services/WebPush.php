<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Notifikasi browser (Web Push) tanpa paket tambahan: isi dienkripsi untuk perangkat tujuan (RFC 8291) dan pengirim
 * dibuktikan dengan kunci VAPID (RFC 8292). Kunci dibuat sendiri sekali di storage/app/private/webpush.pem;
 * bila file itu hilang, perangkat mendaftar ulang otomatis saat halaman Permintaan Bahan dibuka.
 */
class WebPush
{
    /** Layanan push resmi browser: Chrome / Edge Android, Firefox, Edge Windows, Safari. Alamat lain ditolak. */
    private const HOSTS = '/(^|\.)(fcm\.googleapis\.com|push\.services\.mozilla\.com|notify\.windows\.com|push\.apple\.com)$/';

    /** Perangkat yang sedang mati masih menerima notifikasi bila menyala dalam 4 jam. */
    private const TTL = 14400;

    public static function allowedEndpoint(string $url): bool
    {
        $u = parse_url($url);

        return ($u['scheme'] ?? '') === 'https' && ! isset($u['port']) && ! isset($u['user']) && preg_match(self::HOSTS, strtolower($u['host'] ?? '')) === 1;
    }

    /** Kunci publik untuk pushManager.subscribe() di browser. */
    public function publicKey(): string
    {
        return self::encode(self::point($this->key()));
    }

    /**
     * Kirim ke semua perangkat bersamaan; perangkat yang sudah mencabut izin dihapus. Gagal kirim hanya dicatat di log.
     *
     * @param  Collection<int, PushSubscription>  $devices
     * @param  array<string, mixed>  $message
     * @return int jumlah yang diterima layanan push
     */
    public function send(Collection $devices, array $message): int
    {
        if ($devices->isEmpty()) {
            return 0;
        }
        $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $devices = $devices->keyBy('id');
        $responses = Http::pool(fn (Pool $pool) => $devices->map(fn (PushSubscription $d) => $pool->as((string) $d->id)
            ->connectTimeout(5)->timeout(10)->withoutRedirecting()
            ->withHeaders(['Authorization' => $this->authorization($d->endpoint), 'Content-Encoding' => 'aes128gcm', 'TTL' => (string) self::TTL, 'Urgency' => 'high'])
            ->withBody(self::encrypt($json, self::decode($d->p256dh), self::decode($d->auth)), 'application/octet-stream')
            ->post($d->endpoint))->all());

        $sent = 0;
        foreach ($devices as $id => $device) {
            $res = $responses[$id] ?? null;
            if ($res instanceof Response && $res->successful()) {
                $sent++;
            } elseif ($res instanceof Response && in_array($res->status(), [404, 410], true)) {
                $device->delete();
                Log::info('Perangkat notifikasi dihapus: alamatnya tidak berlaku lagi', ['perangkat' => $id, 'status' => $res->status()]);
            } else {
                Log::warning('Notifikasi permintaan bahan gagal terkirim', ['perangkat' => $id, 'layanan' => parse_url($device->endpoint, PHP_URL_HOST),
                    'sebab' => $res instanceof Response ? $res->status().' '.mb_substr($res->body(), 0, 200) : $res?->getMessage()]);
            }
        }

        return $sent;
    }

    /** Isi terenkripsi aes128gcm (RFC 8188 / 8291). $key dan $salt hanya diisi oleh test. */
    public static function encrypt(string $text, string $device, string $auth, ?OpenSSLAsymmetricKey $key = null, ?string $salt = null): string
    {
        $key ??= self::newKey();
        $salt ??= random_bytes(16);
        $own = self::point($key);
        $peer = "-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$device)."\n-----END PUBLIC KEY-----\n";
        $secret = openssl_pkey_derive($peer, $key);
        if ($secret === false) {
            throw new RuntimeException('Kunci perangkat tidak sah.');
        }
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$device.$own, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $cipher = openssl_encrypt($text."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt.pack('N', 4096).chr(65).$own.$cipher.$tag;
    }

    /** Titik kunci publik P-256 yang memang ada di kurva (65 byte, tanpa kompresi). */
    public static function validDeviceKey(string $p256dh): bool
    {
        $raw = self::decode($p256dh);
        if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
            return false;
        }

        return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$raw)."\n-----END PUBLIC KEY-----\n") !== false;
    }

    public static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }

    private function authorization(string $endpoint): string
    {
        $url = (string) config('app.url');
        $claims = ['aud' => 'https://'.parse_url($endpoint, PHP_URL_HOST), 'exp' => time() + 43200, 'sub' => str_starts_with($url, 'https://') ? $url : 'mailto:admin@example.com'];
        $input = self::encode('{"typ":"JWT","alg":"ES256"}').'.'.self::encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
        openssl_sign($input, $der, $this->key(), OPENSSL_ALGO_SHA256);

        return 'vapid t='.$input.'.'.self::encode(self::rawSignature($der)).', k='.$this->publicKey();
    }

    /** Tanda tangan DER dari OpenSSL (dua angka) menjadi 64 byte r + s seperti yang diminta JWT. */
    private static function rawSignature(string $der): string
    {
        $r = substr($der, 4, ord($der[3]));
        $s = substr($der, 6 + strlen($r));

        return implode('', array_map(fn ($n) => str_pad(ltrim($n, "\0"), 32, "\0", STR_PAD_LEFT), [$r, $s]));
    }

    private static function point(OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private function key(): OpenSSLAsymmetricKey
    {
        $file = config('services.webpush.key_file');
        if (! is_file($file)) {
            openssl_pkey_export(self::newKey(), $pem, null, self::options());
            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            // ditulis ke file sementara lalu link(): dua permintaan bersamaan tidak saling menimpa kunci
            $temp = $file.'.'.bin2hex(random_bytes(6));
            if (file_put_contents($temp, $pem) === false) {
                throw new RuntimeException('Kunci notifikasi tidak bisa disimpan di '.dirname($file));
            }
            chmod($temp, 0600);
            @link($temp, $file) || is_file($file) || rename($temp, $file);
            @unlink($temp);
        }

        return openssl_pkey_get_private((string) file_get_contents($file)) ?: throw new RuntimeException('Kunci notifikasi rusak: '.$file);
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(self::options()) ?: throw new RuntimeException('OpenSSL tidak bisa membuat kunci: '.openssl_error_string());
    }

    /** PHP di Windows tidak menemukan openssl.cnf sendiri; di server Linux tidak perlu. */
    private static function options(): array
    {
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + (PHP_OS_FAMILY === 'Windows' && is_file($config) ? ['config' => $config] : []);
    }
}
