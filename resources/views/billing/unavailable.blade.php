<x-app-layout>
    @php
        $canManageBilling = app(\App\Services\RolePermissionService::class)->canManageBilling(auth()->user());
    @endphp

    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Plan and usage</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $title }}</h2>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card p-6">
                <p class="text-sm leading-6 text-slate-700">{{ $message }}</p>
                @unless ($canManageBilling)
                    <p class="mt-3 text-sm text-slate-500">Ask the account owner to review the plan.</p>
                @endunless
                <div class="mt-6 flex flex-wrap gap-3">
                    @if ($canManageBilling)
                        <a href="{{ route('billing.index') }}" class="macho-primary-action">Open Billing</a>
                    @endif
                    @if ($locked)
                        <a href="{{ route('profile.edit') }}" class="macho-secondary-action">Profile</a>
                    @else
                        <a href="{{ route('dashboard') }}" class="macho-secondary-action">Back to Dashboard</a>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
