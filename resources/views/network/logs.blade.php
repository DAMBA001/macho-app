<x-app-layout>
    <x-slot name="header">
        @include('network.partials.header', [
            'eyebrow' => 'Router log',
            'title' => $router->name,
            'subtitle' => "The latest {$limit} entries, newest first. Times are as reported by the router.",
            'back' => route('routers.show', $router),
            'backLabel' => 'Back to router',
        ])
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            <x-ui.table-shell title="Log entries">
                <div class="mb-4 flex justify-end">
                    <a href="{{ route('routers.logs', $router) }}" class="macho-secondary-action">Refresh log</a>
                </div>
                @if ($error)
                    <x-ui.alert-banner tone="warning" role="alert">{{ $error }}</x-ui.alert-banner>
                @elseif ($entries === [])
                    <x-ui.empty-state label="Router log" title="No log entries" message="The router has no log entries in memory." />
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Topics</th>
                                    <th>Message</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($entries as $entry)
                                    <tr>
                                        <td data-label="Time" class="whitespace-nowrap font-mono text-xs">{{ $entry['time'] }}</td>
                                        <td data-label="Topics" class="text-xs text-slate-600">{{ $entry['topics'] }}</td>
                                        <td data-label="Message" class="break-words">{{ $entry['message'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
