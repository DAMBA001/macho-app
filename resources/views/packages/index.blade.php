@use('App\Enums\PackageStatus')
@use('App\Services\Packages\PackageUnits')
<x-app-layout>
    @php
        $canManage = auth()->user()->can(\App\Enums\Permission::PackagesManage->value);
        $total = (int) $counts->sum();
        $listQuery = $filters + ($packages->currentPage() > 1 ? ['page' => $packages->currentPage()] : []);
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Billing</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Packages</h2>
                <p class="mt-2 text-sm">The Hotspot, PPPoE and data bundle offers your customers buy.</p>
            </div>
            <div class="macho-page-actions">
                <a href="{{ route('packages.archived') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Archived ({{ $archivedCount }})</a>
                @if ($canManage)
                    <a href="{{ route('packages.create') }}" class="macho-primary-action">Add package</a>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            @if (session('success'))
                <x-ui.alert-banner class="mb-5" role="status">{{ session('success') }}</x-ui.alert-banner>
            @endif

            @if ($errors->any())
                <x-ui.alert-banner tone="danger" class="mb-5" role="alert">{{ $errors->first() }}</x-ui.alert-banner>
            @endif

            @if ($total === 0)
                <x-ui.empty-state label="Packages"
                    title="No packages yet"
                    :message="$canManage ? 'Create your first Hotspot, PPPoE or data bundle package.' : 'Ask an owner or admin to create the first package.'"
                    :action="$canManage ? 'Add package' : null"
                    :href="$canManage ? route('packages.create') : null" />
            @else
                <div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <x-ui.stat-card label="All packages" :value="$total" :href="route('packages.index')" icon="billing" />
                    @foreach (PackageStatus::cases() as $status)
                        <x-ui.stat-card :label="PackageUnits::statusLabel($status)" :value="(int) ($counts[$status->value] ?? 0)" :href="route('packages.index', ['status' => $status->value])" />
                    @endforeach
                </div>

                <x-ui.table-shell title="Your packages" subtitle="Packages are listed in display order.">
                    <form method="GET" action="{{ route('packages.index') }}" class="mb-5 flex flex-wrap items-end gap-3">
                        <div>
                            <x-input-label for="filter-type" value="Type" />
                            <select id="filter-type" name="type" class="mt-1 rounded-md border-slate-300 text-sm shadow-sm focus:border-cyan-500 focus:ring-cyan-500">
                                <option value="">All types</option>
                                @foreach (PackageUnits::types() as $type)
                                    <option value="{{ $type->value }}" @selected(($filters['type'] ?? null) === $type->value)>{{ PackageUnits::typeLabel($type) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <x-input-label for="filter-status" value="Status" />
                            <select id="filter-status" name="status" class="mt-1 rounded-md border-slate-300 text-sm shadow-sm focus:border-cyan-500 focus:ring-cyan-500">
                                <option value="">All statuses</option>
                                @foreach (PackageStatus::cases() as $status)
                                    <option value="{{ $status->value }}" @selected(($filters['status'] ?? null) === $status->value)>{{ PackageUnits::statusLabel($status) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <x-secondary-button type="submit">Filter</x-secondary-button>
                        @if ($filters)
                            <a href="{{ route('packages.index') }}" class="macho-inline-link py-2 text-sm">Clear</a>
                        @endif
                    </form>

                    @if ($packages->isEmpty())
                        <x-ui.empty-state label="Packages" title="No matching packages" message="Try a different type or status." action="Show all packages" :href="route('packages.index')" />
                    @else
                        <ul class="space-y-3 lg:hidden">
                            @foreach ($packages as $package)
                                @php($position = $packages->firstItem() + $loop->index)
                                <li class="rounded-xl border border-slate-200 p-4 text-sm text-slate-700">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <p class="break-words font-semibold text-slate-950">{{ $package->name }}</p>
                                            <p class="text-xs text-slate-500">{{ PackageUnits::typeLabel($package->type) }} · {{ $package->subscribers_count }} {{ \Illuminate\Support\Str::plural('subscriber', $package->subscribers_count) }}</p>
                                        </div>
                                        @include('packages.partials.status', ['status' => $package->status])
                                    </div>
                                    <p class="mt-3 font-semibold text-slate-900">{{ $package->price()->format() }} <span class="font-normal text-slate-500">· {{ PackageUnits::duration($package->duration_value, $package->duration_unit) }} @if ($package->grace_minutes > 0) · {{ PackageUnits::grace($package->grace_minutes) }} grace @endif</span></p>
                                    <dl class="mt-2 grid grid-cols-2 gap-2 text-xs">
                                        <div><dt class="text-slate-500">Speed</dt><dd>↓ {{ PackageUnits::speed($package->download_kbps) }} ↑ {{ PackageUnits::speed($package->upload_kbps) }}</dd></div>
                                        <div><dt class="text-slate-500">Limits</dt><dd>{{ PackageUnits::data($package->data_cap_bytes) }} · {{ $package->device_limit }} {{ \Illuminate\Support\Str::plural('device', $package->device_limit) }} @if ($fairUse = PackageUnits::fairUse($package))<span class="block">{{ $fairUse }}</span>@endif</dd></div>
                                        <div class="col-span-2"><dt class="text-slate-500">Routers</dt><dd>{{ $package->routers->isEmpty() ? 'All routers' : $package->routers->pluck('name')->implode(', ') }}</dd></div>
                                    </dl>
                                    @if ($canManage)
                                        <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                                            @foreach (['up' => ['↑', $position === 1], 'down' => ['↓', $position === $packages->total()]] as $direction => [$arrow, $disabled])
                                                <form method="POST" action="{{ route('packages.move', ['package' => $package] + $listQuery) }}">
                                                    @csrf
                                                    <input type="hidden" name="direction" value="{{ $direction }}">
                                                    <button type="submit" @disabled($disabled) aria-label="Move {{ $package->name }} {{ $direction }}"
                                                            class="h-9 w-9 rounded-md border border-slate-200 text-slate-600 disabled:opacity-30">{{ $arrow }}</button>
                                                </form>
                                            @endforeach
                                            <form method="POST" action="{{ route('packages.status', ['package' => $package] + $listQuery) }}" class="flex items-center gap-1">
                                                @csrf
                                                @method('PATCH')
                                                <select name="status" aria-label="Status for {{ $package->name }}" class="rounded-md border-slate-300 py-1.5 pl-2 pr-7 text-xs focus:border-cyan-500 focus:ring-cyan-500">
                                                    @foreach (PackageStatus::cases() as $status)
                                                        <option value="{{ $status->value }}" @selected($package->status === $status)>{{ PackageUnits::statusLabel($status) }}</option>
                                                    @endforeach
                                                </select>
                                                <button type="submit" class="macho-inline-link px-1 text-xs" aria-label="Save status for {{ $package->name }}">Save</button>
                                            </form>
                                            <div class="flex w-full items-center justify-end gap-4">
                                                @if (in_array($package->type, PackageUnits::types(), true))
                                                    <a href="{{ route('packages.edit', $package) }}" class="macho-inline-link">Edit</a>
                                                @endif
                                                <a href="{{ route('packages.archive', $package) }}" class="inline-flex min-h-10 items-center px-1 font-bold text-red-700">Archive</a>
                                            </div>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        <div class="macho-table hidden lg:block">
                            <table class="w-full">
                                <thead>
                                    <tr>
                                        @if ($canManage)<th>Order</th>@endif
                                        <th>Package</th>
                                        <th>Price</th>
                                        <th>Speed</th>
                                        <th>Limits</th>
                                        <th>Routers</th>
                                        <th>Status</th>
                                        @if ($canManage)<th class="text-right">Actions</th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($packages as $package)
                                        @php($position = $packages->firstItem() + $loop->index)
                                        <tr>
                                            @if ($canManage)
                                                <td>
                                                    <div class="flex flex-col gap-1">
                                                        @foreach (['up' => ['↑', 'up', $position === 1], 'down' => ['↓', 'down', $position === $packages->total()]] as $direction => [$arrow, $label, $disabled])
                                                            <form method="POST" action="{{ route('packages.move', ['package' => $package] + $listQuery) }}">
                                                                @csrf
                                                                <input type="hidden" name="direction" value="{{ $direction }}">
                                                                <button type="submit" @disabled($disabled) aria-label="Move {{ $package->name }} {{ $label }}"
                                                                        class="h-7 w-7 rounded-md border border-slate-200 text-slate-600 hover:bg-slate-100 disabled:opacity-30">{{ $arrow }}</button>
                                                            </form>
                                                        @endforeach
                                                    </div>
                                                </td>
                                            @endif
                                            <td>
                                                <p class="font-semibold text-slate-950">{{ $package->name }}</p>
                                                <p class="text-xs text-slate-500">{{ PackageUnits::typeLabel($package->type) }} · {{ $package->subscribers_count }} {{ \Illuminate\Support\Str::plural('subscriber', $package->subscribers_count) }}</p>
                                            </td>
                                            <td class="whitespace-nowrap">
                                                <p class="font-semibold">{{ $package->price()->format() }}</p>
                                                <p class="text-xs text-slate-500">{{ PackageUnits::duration($package->duration_value, $package->duration_unit) }}</p>
                                                @if ($package->grace_minutes > 0)
                                                    <p class="text-xs text-slate-500">{{ PackageUnits::grace($package->grace_minutes) }} grace</p>
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap">
                                                <p>↓ {{ PackageUnits::speed($package->download_kbps) }}</p>
                                                <p>↑ {{ PackageUnits::speed($package->upload_kbps) }}</p>
                                                @if (PackageUnits::hasBurst($package))
                                                    <p class="text-xs text-slate-500">Burst {{ PackageUnits::speed($package->burst_download_kbps ?? $package->download_kbps) }} / {{ PackageUnits::speed($package->burst_upload_kbps ?? $package->upload_kbps) }}</p>
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap">
                                                <p>{{ PackageUnits::data($package->data_cap_bytes) }}</p>
                                                <p class="text-xs text-slate-500">{{ $package->device_limit }} {{ \Illuminate\Support\Str::plural('device', $package->device_limit) }}</p>
                                                @if ($fairUse = PackageUnits::fairUse($package))
                                                    <p class="max-w-48 whitespace-normal text-xs text-slate-500">{{ $fairUse }}</p>
                                                @endif
                                            </td>
                                            <td>
                                                {{ $package->routers->isEmpty() ? 'All routers' : $package->routers->pluck('name')->implode(', ') }}
                                            </td>
                                            <td>
                                                @include('packages.partials.status', ['status' => $package->status])
                                                @if ($canManage)
                                                    <form method="POST" action="{{ route('packages.status', ['package' => $package] + $listQuery) }}" class="mt-2 flex items-center gap-1">
                                                        @csrf
                                                        @method('PATCH')
                                                        <select name="status" aria-label="Status for {{ $package->name }}" class="rounded-md border-slate-300 py-1 pl-2 pr-7 text-xs focus:border-cyan-500 focus:ring-cyan-500">
                                                            @foreach (PackageStatus::cases() as $status)
                                                                <option value="{{ $status->value }}" @selected($package->status === $status)>{{ PackageUnits::statusLabel($status) }}</option>
                                                            @endforeach
                                                        </select>
                                                        <button type="submit" class="macho-inline-link px-1 text-xs" aria-label="Save status for {{ $package->name }}">Save</button>
                                                    </form>
                                                @endif
                                            </td>
                                            @if ($canManage)
                                                <td>
                                                    <div class="macho-table-actions">
                                                        @if (in_array($package->type, PackageUnits::types(), true))
                                                            <a href="{{ route('packages.edit', $package) }}" class="macho-inline-link">Edit</a>
                                                        @endif
                                                        <a href="{{ route('packages.archive', $package) }}" class="font-bold text-red-700 hover:text-red-900">Archive</a>
                                                    </div>
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <x-ui.pagination :items="$packages" />
                    @endif
                </x-ui.table-shell>
            @endif
        </div>
    </div>
</x-app-layout>
