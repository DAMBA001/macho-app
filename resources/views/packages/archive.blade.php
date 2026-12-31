@use('App\Services\Packages\PackageUnits')
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Packages</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Archive package</h2>
                <p class="mt-2 text-sm">{{ $package->name }}</p>
            </div>
            <a href="{{ route('packages.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to packages</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
            <x-ui.card :title="$package->name" :subtitle="PackageUnits::typeLabel($package->type).' · '.$package->price()->format().' · '.PackageUnits::duration($package->duration_value, $package->duration_unit)">
                @if ($package->subscribers_count > 0)
                    <x-ui.alert-banner tone="warning" class="mb-4">
                        {{ $package->subscribers_count }} {{ \Illuminate\Support\Str::plural('subscriber', $package->subscribers_count) }} currently {{ $package->subscribers_count === 1 ? 'uses' : 'use' }} this package.
                    </x-ui.alert-banner>
                @endif

                <p class="text-sm text-slate-600">Archiving removes this package from your list so it is no longer offered. Its history is kept, and you can restore it from the archived packages. You may be asked to confirm your password.</p>

                <form method="POST" action="{{ route('packages.destroy', $package) }}" class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    @csrf
                    @method('DELETE')
                    <a href="{{ route('packages.index') }}" class="macho-inline-link text-sm">Keep package</a>
                    <x-danger-button>Archive package</x-danger-button>
                </form>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
