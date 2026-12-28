<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Gateway setup</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Edit MikroTik Gateway</h2>
            <p class="mt-2 text-sm">Site: {{ $site->name }}</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            @if (session('error'))
                <x-ui.alert-banner tone="danger" class="mb-4">{{ session('error') }}</x-ui.alert-banner>
            @endif

            <div class="macho-alert macho-alert-warning mb-5 font-medium">
                Use read-only MikroTik credentials. MACHO APP stores the password encrypted and only runs approved read-only scanner commands.
            </div>

            <div class="macho-card">
                <div class="p-6">
                    <form method="POST" action="{{ route('mikrotik-devices.update', [$site, $device]) }}">
                        @csrf
                        @method('PATCH')

                        <div>
                            <x-input-label for="name" value="Gateway Name" />
                            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full"
                                          value="{{ old('name', $device->name) }}" required />
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="host" value="MikroTik IP / Host" />
                            <x-text-input id="host" name="host" type="text" class="mt-1 block w-full"
                                          value="{{ old('host', $device->host) }}" required />
                            <p class="mt-1 text-xs text-slate-500">Use a public IP address or hostname, or an address on an approved management network.</p>
                            <x-input-error :messages="$errors->get('host')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="ssh_port" value="SSH Port" />
                            <x-text-input id="ssh_port" name="ssh_port" type="number" class="mt-1 block w-full"
                                          value="{{ old('ssh_port', $device->ssh_port) }}" required />
                            <p class="mt-1 text-xs text-slate-500">Allowed ports: {{ app(\App\Services\Network\RouterEndpointValidator::class)->describePorts() }}</p>
                            <x-input-error :messages="$errors->get('ssh_port')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="username" value="MikroTik Username" />
                            <x-text-input id="username" name="username" type="text" class="mt-1 block w-full"
                                          value="{{ old('username', $device->username) }}" autocomplete="off" required />
                            <x-input-error :messages="$errors->get('username')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="password" value="New MikroTik Password" />
                            <x-text-input id="password" name="password" type="password" autocomplete="new-password"
                                          class="mt-1 block w-full" />
                            <p class="mt-1 text-xs text-slate-500">Leave blank to keep the saved password. Enter it again if you change the host or port.</p>
                            <x-input-error :messages="$errors->get('password')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="connection_type" value="Connection Type" />
                            <select id="connection_type" name="connection_type" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                                @foreach (['ssh' => 'SSH', 'routeros_api' => 'RouterOS API Later', 'mini_agent' => 'MikroTik Mini-Agent Later', 'full_agent' => 'Full Local Agent Later'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('connection_type', $device->connection_type) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('connection_type')" class="mt-2" />
                        </div>

                        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <a href="{{ route('sites.show', $site) }}" class="macho-inline-link text-sm">Cancel</a>
                            <x-primary-button>Save Changes</x-primary-button>
                        </div>
                    </form>
                </div>
            </div>

            <x-ui.delete-panel
                :action="route('mikrotik-devices.destroy', [$site, $device])"
                title="Delete gateway"
                message="Deleting this gateway also removes its access points, chains, scans and fault history."
                label="Delete Gateway" />
        </div>
    </div>
</x-app-layout>
