<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Packages</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Edit package</h2>
                <p class="mt-2 text-sm">{{ $package->name }}</p>
            </div>
            <a href="{{ route('packages.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to packages</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            @if ($package->currency !== $currency)
                <x-ui.alert-banner tone="warning" class="mb-6">This package is priced at {{ $package->price()->format() }}. Enter a price in {{ $currency }} to save it.</x-ui.alert-banner>
            @endif

            <form method="POST" action="{{ route('packages.update', $package) }}" class="space-y-6">
                @csrf
                @method('PATCH')
                @include('packages.partials.form')
                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <a href="{{ route('packages.index') }}" class="macho-inline-link text-sm">Cancel</a>
                    <x-primary-button>Save changes</x-primary-button>
                </div>
            </form>

            <x-ui.card title="Archive package" class="mt-8">
                <p class="text-sm text-slate-600">Remove this package from the list. You can restore it later.</p>
                <a href="{{ route('packages.archive', $package) }}" class="mt-4 inline-block rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">Archive package</a>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
