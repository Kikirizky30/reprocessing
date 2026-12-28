<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        return view('profile.edit', ['user' => $request->user()->load('employee')]);
    }

    /** Data diri yang boleh diubah sendiri: email & jenis kelamin. Nama, kode, ID card, jabatan diatur Admin Master. */
    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'gender' => ['nullable', Rule::in(['L', 'P'])],
        ]);
        $user->update(['email' => ($data['email'] ?? null) ?: null]);
        $user->employee?->update(['email' => ($data['email'] ?? null) ?: null, 'gender' => ($data['gender'] ?? null) ?: null]);

        return back()->with('success', 'Profil disimpan.');
    }

    /** Warna tema milik akun ini. Disimpan tanpa event supaya tidak memenuhi Log Aktivitas. */
    public function theme(Request $request): JsonResponse
    {
        $color = $request->validate(['color' => ['required', Rule::in(array_keys(User::THEMES))]])['color'];
        $request->user()->forceFill(['theme_color' => $color])->saveQuietly();

        return response()->json(['color' => $color]);
    }

    /** Pasang / ganti foto profil akun sendiri (sudah dipotong persegi & diperkecil di browser). Foto lama dihapus. */
    public function storePhoto(Request $request): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048']], [
            'photo.required' => 'Pilih foto dulu.',
            'photo.uploaded' => 'Foto gagal diunggah, coba lagi.',
            'photo.mimes' => 'Foto harus JPG, PNG, atau WEBP.',
            'photo.max' => 'Ukuran foto maksimal 2 MB.',
        ]);
        $path = Storage::disk('local')->putFile('avatars', $request->file('photo'));
        abort_unless($path, 503, 'Foto gagal disimpan, coba lagi.');
        $this->replacePhoto($request->user(), $path);

        return response()->json(['url' => $request->user()->photoUrl()]);
    }

    public function destroyPhoto(Request $request): RedirectResponse
    {
        $this->replacePhoto($request->user(), null);

        return back()->with('success', 'Foto profil dihapus.');
    }

    /** Foto profil bisa dilihat semua pengguna yang sudah login. */
    public function showPhoto(User $user)
    {
        $disk = Storage::disk('local');
        abort_unless($user->photo_path && $disk->exists($user->photo_path), 404);

        return $disk->response($user->photo_path, null, ['Cache-Control' => 'private, max-age=604800', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Disimpan tanpa event supaya tidak memenuhi Log Aktivitas. */
    private function replacePhoto(User $user, ?string $path): void
    {
        $old = $user->photo_path;
        $user->forceFill(['photo_path' => $path])->saveQuietly();
        if ($old) {
            Storage::disk('local')->delete($old);
        }
    }

    public function password(Request $request)
    {
        $user = $request->user();
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ], [
            'current_password.current_password' => 'Password lama salah.',
            'password.different' => 'Password baru harus berbeda dari password lama.',
            'password.confirmed' => 'Konfirmasi password tidak sama.',
        ], ['password' => 'password baru']);

        $user->forceFill(['password' => Hash::make($request->input('password')), 'must_change_password' => false])->save();

        return redirect()->route($user->homeRoute())->with('success', 'Password berhasil diganti.');
    }
}
