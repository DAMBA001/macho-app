<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">{{ $subscriber->account_number }}</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Edit {{ $subscriber->name }}</h2>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            @include('subscribers.partials.form')
        </div>
    </div>
</x-app-layout>
