@props([
    'variant' => 'info',
])

<div {{ $attributes->class(['ui-notice', 'ui-notice--warning' => $variant === 'warning']) }} role="{{ $variant === 'warning' ? 'alert' : 'status' }}">
    {{ $slot }}
</div>
