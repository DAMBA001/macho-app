@props(['role' => 'viewer'])

@php
    $classes = match (strtolower((string) $role)) {
        'owner' => 'border-cyan-200 bg-cyan-50 text-cyan-800',
        'admin' => 'border-blue-200 bg-blue-50 text-blue-800',
        'finance' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        'support' => 'border-amber-200 bg-amber-50 text-amber-800',
        'sales' => 'border-rose-200 bg-rose-50 text-rose-800',
        'technician' => 'border-violet-200 bg-violet-50 text-violet-800',
        default => 'border-slate-200 bg-slate-100 text-slate-700',
    };
@endphp

<span {{ $attributes->merge(['class' => 'macho-badge ' . $classes]) }}><x-ui.icon name="team" class="h-3.5 w-3.5" />{{ ucfirst($role) }}</span>
