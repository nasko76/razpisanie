@props([
    'variant' => 'info',
])

<span {{ $attributes->class(['ui-status', 'ui-status--'.$variant]) }}>
    {{ $slot }}
</span>
