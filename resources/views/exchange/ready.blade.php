<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Reports</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ ucfirst($export) }} export</h2>
            <p class="mt-2 text-sm">Your password is confirmed and the CSV download has started.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <x-ui.card title="Download started" subtitle="If the file does not appear, download it again.">
                <div class="flex flex-wrap items-center gap-3" x-data x-init="window.location.assign($refs.download.href)">
                    <a x-ref="download" href="{{ $download }}" class="macho-primary-action">Download {{ $export }} CSV</a>
                    <a href="{{ $back }}" class="macho-secondary-action">Back</a>
                </div>
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
