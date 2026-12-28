@php
    $dashboardUser = auth()->user();
    $dashboardModules = app(\App\Services\Workspace\ConsoleNavigation::class)->modules($dashboardUser);
@endphp

<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">{{ $dashboardUser->account?->displayName() ?? 'Workspace' }}</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Dashboard</h2>
            <p class="mt-2 text-sm">Welcome, {{ $dashboardUser->name }}.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto space-y-6 sm:px-6 lg:px-8">
            @includeIf('reporting.partials.dashboard')

            <x-ui.card title="Your modules" subtitle="The parts of this workspace your role can use.">
                <div class="mb-4">
                    <x-ui.role-badge :role="$dashboardUser->role" />
                </div>

                @if ($dashboardModules !== [])
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-dashboard-modules>
                        @foreach ($dashboardModules as $module)
                            <a href="{{ $module['url'] }}" class="macho-panel group flex items-start gap-4 transition hover:border-cyan-300">
                                <span class="macho-brand-mark inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl">
                                    @include('workspace.partials.icon', ['name' => $module['icon'], 'class' => 'h-5 w-5'])
                                </span>
                                <span class="min-w-0">
                                    <span class="block font-black text-slate-950 group-hover:text-cyan-700">{{ __($module['label']) }}</span>
                                    <span class="mt-1 block text-sm text-slate-600">{{ __($module['description']) }}</span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-slate-600">No modules are available for your role yet. They will appear here once they are enabled.</p>
                @endif
            </x-ui.card>

            <x-ui.card>
                <h3 class="text-base font-bold text-slate-950">Network monitoring is not part of your role</h3>
                <p class="mt-2 text-sm text-gray-600">
                    You are signed in to {{ $dashboardUser->account?->displayName() ?? 'this workspace' }}.
                    Ask an owner or admin if you need access to sites, routers or scans.
                </p>
                <a href="{{ route('profile.edit') }}" class="macho-secondary-action mt-5">Open profile</a>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
