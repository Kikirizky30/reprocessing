{{-- Kolom foto di tabel (klik untuk perbesar). $issue dengan relasi attachments --}}
@if ($issue->attachments->isEmpty())
    <span style="color:var(--muted)">–</span>
@else
    <div x-data="gallery" class="flex gap-1.5">
        @foreach (auth()->user()->isAdmin() ? $issue->attachments->take(3) : $issue->attachments as $p)
            <button type="button" class="thumb !w-11 !h-11 shrink-0" @click="open(@js($p->url()))" aria-label="Perbesar foto {{ $loop->iteration }}"><img src="{{ $p->url() }}" alt="Foto {{ $issue->defect }}" loading="lazy"></button>
        @endforeach
        @if (auth()->user()->isAdmin() && $issue->attachments->count() > 3)<a href="{{ route('quality.edit', $issue) }}" class="self-center text-[12px] underline">+{{ $issue->attachments->count() - 3 }}</a>@endif
        <template x-teleport="body">
            <div x-show="src" x-cloak class="fixed inset-0 z-50 grid place-items-center p-4" style="background:rgba(0,0,0,.85)" @click="src = null" @keydown.escape.window="src = null">
                <img :src="src" class="max-w-full max-h-full rounded-lg" alt="Foto {{ $issue->defect }}">
            </div>
        </template>
    </div>
@endif
