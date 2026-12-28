<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title">Platform admin</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Workspaces</h2>
            <p class="mt-2 text-sm">Review every ISP workspace on the platform and suspend or restore access.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if (session('success'))<x-ui.alert-banner>{{ session('success') }}</x-ui.alert-banner>@endif
            @if (session('error'))<x-ui.alert-banner tone="danger">{{ session('error') }}</x-ui.alert-banner>@endif

            <x-ui.card>
                <form method="GET" action="{{ route('platform.index') }}" class="flex flex-col gap-3 sm:flex-row sm:items-end" role="search">
                    <div class="flex-1">
                        <x-input-label for="q" value="Search by name or slug" />
                        <x-text-input id="q" name="q" type="search" maxlength="100" class="mt-1 block w-full text-sm" :value="$search" />
                    </div>
                    <button type="submit" class="macho-primary-action">Search</button>
                    @if ($search !== '')
                        <a href="{{ route('platform.index') }}" class="macho-secondary-action">Clear</a>
                    @endif
                </form>
            </x-ui.card>

            <x-ui.table-shell :title="number_format($workspaces->total()).' '.\Illuminate\Support\Str::plural('workspace', $workspaces->total())">
                @if ($workspaces->isEmpty())
                    @if ($search !== '')
                        <x-ui.empty-state label="Workspaces" title="No matching workspaces" message="Try another name or slug." action="Clear search" :href="route('platform.index')" />
                    @elseif ($workspaces->total() > 0)
                        <x-ui.empty-state label="Workspaces" title="No workspaces on this page" message="Go back to the first page of the list." action="First page" :href="route('platform.index')" />
                    @else
                        <x-ui.empty-state label="Workspaces" title="No workspaces yet" message="Workspaces appear here when ISPs sign up." />
                    @endif
                @else
                    <div class="macho-table macho-table-stacked">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Company</th>
                                    <th>Slug</th>
                                    <th>Owner email</th>
                                    <th>Status</th>
                                    <th>Plan</th>
                                    <th>Subscribers</th>
                                    <th>Routers</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($workspaces as $account)
                                    @php($summary = $summaries[$account->id])
                                    <tr data-workspace="{{ $account->id }}">
                                        <td data-label="Company" class="font-bold text-slate-950 break-words">{{ $account->company_name }}</td>
                                        <td data-label="Slug" class="[overflow-wrap:break-word]">{{ $account->slug ?: '—' }}</td>
                                        <td data-label="Owner email" class="[overflow-wrap:break-word]">{{ $summary['owner_email'] ?? '—' }}</td>
                                        <td data-label="Status" class="xl:whitespace-nowrap">@include('platform.partials.status', ['status' => $account->status])</td>
                                        <td data-label="Plan" class="xl:whitespace-nowrap">{{ $summary['plan'] ?? 'No plan' }}</td>
                                        <td data-label="Subscribers">{{ number_format($summary['subscribers']) }}</td>
                                        <td data-label="Routers">{{ number_format($summary['routers']) }}</td>
                                        <td data-label="Action" class="xl:whitespace-nowrap">
                                            @if ($account->status === 'suspended')
                                                <a href="{{ route('platform.workspaces.restore.confirm', $account->id) }}" class="macho-inline-link" aria-label="Restore {{ $account->company_name }}">Restore</a>
                                            @elseif ($isOwn($account))
                                                <span class="text-xs text-slate-500">Your workspace</span>
                                            @else
                                                <a href="{{ route('platform.workspaces.suspend.confirm', $account->id) }}" class="text-sm font-bold text-red-700 hover:underline" aria-label="Suspend {{ $account->company_name }}">Suspend</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$workspaces" />
                @endif
            </x-ui.table-shell>
        </div>
    </div>
</x-app-layout>
