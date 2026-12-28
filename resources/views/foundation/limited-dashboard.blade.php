<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Dashboard</h2>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card">
                <div class="p-6">
                    <x-ui.role-badge :role="auth()->user()->role" />
                    <h3 class="mt-4 text-lg font-black text-slate-950">Network monitoring is not part of your role</h3>
                    <p class="mt-2 text-sm text-gray-600">
                        You are signed in to {{ auth()->user()->account?->company_name ?? 'this workspace' }}.
                        Ask an owner or admin if you need access to sites, routers or scans.
                    </p>
                    <a href="{{ route('profile.edit') }}" class="macho-secondary-action mt-5">Open profile</a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
