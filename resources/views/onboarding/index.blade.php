<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Getting started</h2>
            <p class="mt-2 max-w-2xl text-sm">Follow these steps to go from a new workspace to your first paid subscriber.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <x-ui.card title="Launch checklist" :subtitle="count($steps).' steps, in the order you will usually need them.'">
                <ol class="space-y-3" data-getting-started>
                    @foreach ($steps as $index => $step)
                        <li class="flex flex-col gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 sm:flex-row sm:items-center" data-step="{{ $step['route'] }}">
                            <div class="flex min-w-0 flex-1 items-start gap-4">
                                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-cyan-100 text-sm font-black text-cyan-800" aria-hidden="true">{{ $index + 1 }}</span>
                                <div class="min-w-0">
                                    <h4 class="font-bold text-slate-950"><span class="sr-only">Step {{ $index + 1 }}: </span>{{ $step['title'] }}</h4>
                                    <p class="mt-1 text-sm text-slate-600">{{ $step['explanation'] }}</p>
                                </div>
                            </div>
                            @if ($step['url'])
                                <a href="{{ $step['url'] }}" class="macho-secondary-action shrink-0 whitespace-nowrap sm:w-52 sm:justify-center">{{ $step['action'] }}</a>
                            @else
                                <span class="text-xs text-slate-500">Not available for your role</span>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
