@use('App\Services\Packages\PackageUnits')
<x-app-layout>
    @php($canManage = auth()->user()->can(\App\Enums\Permission::PackagesManage->value))

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Packages</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Archived packages</h2>
                <p class="mt-2 text-sm">Packages removed from your list.</p>
            </div>
            <a href="{{ route('packages.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to packages</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            @if ($packages->isEmpty())
                <x-ui.empty-state label="Packages" title="No archived packages" message="Packages you archive will appear here." />
            @else
                <x-ui.table-shell>
                    <ul class="space-y-3 lg:hidden">
                        @foreach ($packages as $package)
                            <li class="rounded-xl border border-slate-200 p-4 text-sm text-slate-700">
                                <p class="break-words font-semibold text-slate-950">{{ $package->name }}</p>
                                <p class="text-xs text-slate-500">{{ PackageUnits::typeLabel($package->type) }} · {{ $package->subscribers_count }} {{ \Illuminate\Support\Str::plural('subscriber', $package->subscribers_count) }}</p>
                                <p class="mt-2 font-semibold text-slate-900">{{ $package->price()->format() }} <span class="font-normal text-slate-500">· {{ PackageUnits::duration($package->duration_value, $package->duration_unit) }}</span></p>
                                <div class="mt-3 flex items-center justify-between gap-3 border-t border-slate-100 pt-3">
                                    <span class="text-xs text-slate-500">Archived {{ $package->deleted_at->copy()->setTimezone($timezone)->format('j M Y, H:i') }}</span>
                                    @if ($canManage)
                                        <form method="POST" action="{{ route('packages.restore', $package) }}">
                                            @csrf
                                            <button type="submit" class="macho-inline-link" aria-label="Restore {{ $package->name }}">Restore</button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    <div class="macho-table hidden lg:block">
                        <table class="w-full">
                            <thead>
                                <tr>
                                    <th>Package</th>
                                    <th>Price</th>
                                    <th>Subscribers</th>
                                    <th>Archived</th>
                                    @if ($canManage)<th class="text-right">Actions</th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($packages as $package)
                                    <tr>
                                        <td>
                                            <p class="font-semibold text-slate-950">{{ $package->name }}</p>
                                            <p class="text-xs text-slate-500">{{ PackageUnits::typeLabel($package->type) }}</p>
                                        </td>
                                        <td class="whitespace-nowrap">
                                            <p class="font-semibold">{{ $package->price()->format() }}</p>
                                            <p class="text-xs text-slate-500">{{ PackageUnits::duration($package->duration_value, $package->duration_unit) }}</p>
                                        </td>
                                        <td>{{ $package->subscribers_count }}</td>
                                        <td class="whitespace-nowrap">{{ $package->deleted_at->copy()->setTimezone($timezone)->format('j M Y, H:i') }}</td>
                                        @if ($canManage)
                                            <td>
                                                <form method="POST" action="{{ route('packages.restore', $package) }}" class="macho-table-actions">
                                                    @csrf
                                                    <button type="submit" class="macho-inline-link" aria-label="Restore {{ $package->name }}">Restore</button>
                                                </form>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <x-ui.pagination :items="$packages" />
                </x-ui.table-shell>
            @endif
        </div>
    </div>
</x-app-layout>
