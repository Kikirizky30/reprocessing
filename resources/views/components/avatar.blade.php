@props(['user' => null, 'name' => null, 'size' => 28, 'font' => 11.5])
{{-- Foto profil bulat; tanpa foto (atau filenya hilang) tampil inisial nama. Pemakaian: <x-avatar :user="$u" :size="56" :font="18" /> --}}
@php
    $label = $user?->name ?? $name;
    $initials = collect(explode(' ', (string) $label))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->join('');
@endphp
<span {{ $attributes->merge(['class' => 'relative grid place-items-center rounded-full overflow-hidden font-semibold shrink-0']) }}
      style="width:{{ $size }}px;height:{{ $size }}px;font-size:{{ $font }}px;background:var(--active);color:var(--ink)">
    {{ mb_strtoupper($initials) }}
    @if ($user?->photoUrl())<img src="{{ $user->photoUrl() }}" alt="" class="absolute inset-0 w-full h-full object-cover" onerror="this.remove()">@endif
</span>
