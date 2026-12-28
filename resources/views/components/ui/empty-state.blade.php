@props(['title', 'message' => null, 'action' => null, 'href' => null, 'label' => 'Operations queue'])

<div {{ $attributes->merge(['class' => 'macho-empty']) }}>
    <span class="mx-auto grid h-12 w-12 place-items-center rounded-2xl bg-cyan-100 text-cyan-700 shadow-sm ring-1 ring-cyan-200"><x-ui.icon name="scan" class="h-6 w-6" /></span>
    <p class="text-[11px] font-black uppercase tracking-[0.2em] text-cyan-700">{{ $label }}</p>
    <h3 class="mt-2 text-xl font-black tracking-tight text-slate-950">{{ $title }}</h3>

    @if ($message)
        <p class="mx-auto mt-2 max-w-2xl text-sm text-slate-500">{{ $message }}</p>
    @endif

    @if ($action && $href)
        <a href="{{ $href }}" class="macho-primary-action mt-5">
            {{ $action }}
        </a>
    @endif
</div>
