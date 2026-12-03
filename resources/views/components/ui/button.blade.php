@props([
    'variant' => 'secondary',
    'href' => null,
    'type' => 'button',
])

@php($buttonClasses = ['ui-button', 'ui-button--'.$variant])

@if($href)
    <a href="{{ $href }}" {{ $attributes->class($buttonClasses) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->class($buttonClasses) }}>{{ $slot }}</button>
@endif
