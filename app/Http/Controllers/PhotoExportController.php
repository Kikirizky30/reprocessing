<?php

namespace App\Http\Controllers;

use App\Services\Export\PhotoExport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Unduh Foto: semua foto form pada rentang tanggal dalam satu ZIP, nama filenya berisi judul foto. */
class PhotoExportController extends Controller
{
    public function index(Request $request, PhotoExport $export)
    {
        [$from, $to] = $this->period($request);
        $photos = $export->photos($from, $to);
        $names = $export->names($photos);
        $rows = $photos->whereIn('id', array_keys($names))->groupBy(fn ($a) => $export->type($a));

        return view('forms.photos', compact('from', 'to', 'names', 'rows'));
    }

    public function download(Request $request, PhotoExport $export)
    {
        [$from, $to] = $this->period($request);
        $type = $request->validate(['type' => ['nullable', Rule::in(array_keys(PhotoExport::TYPES))]])['type'] ?? null;
        // Form Packing jenis repair ada di folder Repair, jadi jenis dipilah setelah data diambil
        $photos = $export->photos($from, $to)->when($type, fn ($c) => $c->filter(fn ($a) => $a->attachable && $export->type($a) === $type));
        if ($photos->isEmpty()) {
            return redirect()->route('forms.photos.index', compact('from', 'to'))->with('error', 'Tidak ada foto pada tanggal itu.');
        }
        $label = $type ? str(PhotoExport::TYPES[$type])->slug() : 'semua';

        return response()->streamDownload(function () use ($export, $photos) {
            set_time_limit(0);
            $export->stream($photos);
        }, "foto-{$label}_{$from}_{$to}.zip", ['Content-Type' => 'application/zip', 'X-Accel-Buffering' => 'no']);
    }

    /** @return array{string, string} bawaan: hari ini */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', function ($attribute, $value, $fail) use ($request) {
                $from = $request->input('from');
                if ($from && strtotime($from) && Carbon::parse($from)->diffInDays(Carbon::parse($value)) >= PhotoExport::MAX_DAYS) {
                    $fail('Rentang tanggal paling lama '.PhotoExport::MAX_DAYS.' hari sekali unduh.');
                }
            }],
        ], ['to.after_or_equal' => 'Tanggal sampai tidak boleh sebelum tanggal dari.']);
        $from = $data['from'] ?? $data['to'] ?? now()->toDateString();

        return [$from, $data['to'] ?? $from];
    }
}
