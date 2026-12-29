<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\EvaluationCheck;
use App\Models\PackingCheck;
use App\Models\PackingVerificationItem;
use App\Models\ProductionFormItem;
use App\Models\ProductionFormProblem;
use App\Models\RepairReport;
use App\Services\Export\PhotoExport;
use Illuminate\Http\Request;

/**
 * Foto bukti. Diunggah langsung saat dipilih (sudah diperkecil di HP), lalu ditautkan
 * ke mesin / pengecekan saat form disimpan.
 */
class AttachmentController extends Controller
{
    public function store(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:jpg,jpeg,png,webp|max:8192'], [
            'file.mimes' => 'Foto harus JPG, PNG, atau WEBP.',
            'file.max' => 'Ukuran foto maksimal 8 MB.',
        ]);
        $file = $request->file('file');
        $path = Attachment::disk()->putFile('evidence/'.now()->format('Y/m'), $file);
        abort_unless($path, 503, 'Foto gagal disimpan, coba lagi.');

        $a = Attachment::create([
            'user_id' => $request->user()->id,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 250),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
        ]);

        return response()->json(['id' => $a->id, 'url' => $a->url()]);
    }

    public function show(Request $request, Attachment $attachment, PhotoExport $export)
    {
        $user = $request->user();
        // Karu: foto miliknya sendiri, atau foto yang sudah tersimpan di form karu (semua karu boleh melihat form karu lain).
        // Foto karu lain yang belum ditempel ke form, foto form terhapus, dan foto di luar form karu (mis. Quality Issue) tetap tertutup.
        if ($user->role === 'karu' && $attachment->user_id !== $user->id) {
            $parent = $attachment->attachable;
            $visible = match (true) {
                $parent instanceof EvaluationCheck, $parent instanceof PackingCheck, $parent instanceof ProductionFormProblem, $parent instanceof RepairReport => true,
                $parent instanceof ProductionFormItem, $parent instanceof PackingVerificationItem => $parent->form !== null,
                default => false,
            };
            abort_unless($visible, 403);
        }
        // Viewer & Warehouse: semua foto yang menempel ke data yang masih ada, bukan unggahan yang belum ditempel / data terhapus
        if ($user->isObserver() && $attachment->user_id !== $user->id) {
            $parent = $attachment->attachable;
            abort_unless($parent && (! method_exists($parent, 'form') || $parent->form), 403);
        }
        $disk = $attachment->storedOn();
        abort_unless($disk, 404);

        return $disk->response($attachment->path, $export->fileName($attachment), ['Cache-Control' => 'private, max-age=604800']);
    }
}
