<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Event timeline</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">
                    Activity
                </h2>
                <p class="mt-2 text-sm">
                    Recent account events from scans, AP actions, and fault checks.
                </p>
            </div>

            <a href="{{ route('dashboard') }}"
               class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">
                Back to Dashboard
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="macho-card overflow-hidden">
                <div class="p-6">
                    @if ($events->count() === 0)
                        <x-ui.empty-state label="Activity"
                            title="No activity yet"
                            message="Activity will appear after tests, scans, AP confirmations, and fault checks." />
                    @else
                        <div class="macho-table macho-table-stacked overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead>
                                <tr class="border-b">
                                    <th class="text-left py-3">Severity</th>
                                    <th class="text-left py-3">Title</th>
                                    <th class="text-left py-3">Message</th>
                                    <th class="text-left py-3">Site</th>
                                    <th class="text-left py-3">MikroTik</th>
                                    <th class="text-left py-3">Related</th>
                                    <th class="text-left py-3">Created</th>
                                </tr>
                                </thead>

                                <tbody>
                                @foreach ($events as $event)
                                    <tr class="border-b">
                                        <td data-label="Severity" class="py-3">
                                            <x-ui.severity-badge :severity="$event->severity" />
                                        </td>

                                        <td data-label="Title" class="py-3 font-semibold">{{ $event->title }}</td>

                                        <td data-label="Message" class="py-3">{{ $event->message }}</td>

                                        <td data-label="Site" class="py-3">{{ $event->site?->name ?? 'N/A' }}</td>

                                        <td data-label="MikroTik" class="py-3">{{ $event->mikrotikDevice?->name ?? 'N/A' }}</td>

                                        <td data-label="Related" class="py-3">
                                            {{ $event->related_type ? $event->related_type . ' #' . $event->related_id : 'N/A' }}
                                        </td>

                                        <td data-label="Created" class="py-3">{{ $event->created_at->diffForHumans() }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <x-ui.pagination :items="$events" />
        </div>
    </div>
</x-app-layout>
