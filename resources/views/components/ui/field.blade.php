@props([
    'label',
    'for' => null,
])

<label @if($for) for="{{ $for }}" @endif {{ $attributes->class(['ui-field']) }}>
    <span>{{ $label }}</span>
    {{ $slot }}
</label>
