<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Packages</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Add package</h2>
                <p class="mt-2 text-sm">Set the price, duration and limits of a new offer.</p>
            </div>
            <a href="{{ route('packages.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to packages</a>
        </div>
    </x-slot>

    <div class="py-8">
        <form method="POST" action="{{ route('packages.store') }}" class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @csrf
            @include('packages.partials.form')
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                <a href="{{ route('packages.index') }}" class="macho-inline-link text-sm">Cancel</a>
                <x-primary-button>Create package</x-primary-button>
            </div>
        </form>
    </div>
</x-app-layout>
