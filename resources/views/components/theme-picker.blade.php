{{-- Pilihan warna tema milik akun yang sedang masuk (User::THEMES), tersimpan di akun sehingga ikut di semua perangkat. --}}
<div class="relative" x-data="themePicker(@js(route('profile.theme')), @js(auth()->user()->themeColor()))" @keydown.escape="open = false">
    <button type="button" class="icon-btn" @click="open = !open" :aria-expanded="open" title="Warna tema" aria-label="Warna tema">
        <span class="theme-dot" style="background:conic-gradient(@foreach (\App\Models\User::THEMES as [$name, $color]){{ $color }} {{ round($loop->index / $loop->count * 100, 1) }}% {{ round($loop->iteration / $loop->count * 100, 1) }}%{{ $loop->last ? '' : ',' }}@endforeach)"></span>
    </button>
    <div x-show="open" x-cloak @click.outside="open = false" x-transition.opacity.duration.100ms
         class="absolute right-0 top-full mt-2 card p-3 z-50" style="box-shadow:0 12px 32px rgba(0,0,0,.18);border-color:var(--border)">
        <div class="text-[12.5px] font-medium mb-2 whitespace-nowrap">Warna tema · <span style="color:var(--muted)" x-text="names[color]"></span></div>
        <div class="flex gap-1.5" role="group" aria-label="Pilih warna tema">
            @foreach (\App\Models\User::THEMES as $key => [$name, $color])
                <button type="button" class="theme-swatch" :class="color === '{{ $key }}' && 'is-on'" @click="pick('{{ $key }}')" :aria-pressed="color === '{{ $key }}'"
                        title="{{ $name }}" aria-label="{{ $name }}" x-init="names['{{ $key }}'] = @js($name)"><span style="background:{{ $color }}"></span></button>
            @endforeach
        </div>
        <div class="mt-2 text-[12px]" style="color:var(--st-crit)" x-show="error" x-text="error" role="alert"></div>
    </div>
</div>
