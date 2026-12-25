{{-- Satu isian form Quality Issue. $name, $type (text|date|int|dec), $required, $label; daftar saran dari $lists[$name]. --}}
@php
    $type ??= 'text';
    $required ??= false;
    $label ??= \App\Models\QualityIssue::LABELS[$name];
    $value = old($name, $type === 'date' ? $issue->$name?->format('Y-m-d') : $issue->$name);
    if ($name === 'od' && $value !== null) {
        $value = str_replace('.', ',', $value);
    }
@endphp
<div class="{{ $class ?? '' }}">
    <label class="label" for="qi-{{ $name }}">{{ $label }}{{ $required ? ' *' : '' }}</label>
    <input id="qi-{{ $name }}" name="{{ $name }}" value="{{ $value }}" class="input w-full @error($name) is-invalid @enderror" autocomplete="off" @required($required)
        @if ($type === 'date') type="date" max="{{ $name === 'ncr_date' ? '' : now()->toDateString() }}"
        @elseif ($type === 'int') type="number" min="0" step="1" inputmode="numeric"
        @elseif ($type === 'dec') type="number" min="0" step="any" inputmode="decimal"
        @else type="text" @endif
        @if (isset($lists[$name])) list="qi-list-{{ $name }}" @endif
        @isset($auto) :placeholder="kg('{{ $auto }}')" @endisset
        @isset($placeholder) placeholder="{{ $placeholder }}" @endisset>
    @if (isset($lists[$name]))
        <datalist id="qi-list-{{ $name }}">@foreach ($lists[$name] as $opt)<option value="{{ $opt }}"></option>@endforeach</datalist>
    @endif
    @error($name)<div class="field-err">{{ $message }}</div>@enderror
</div>
