<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Network footprint</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Edit Site</h2>
                <p class="mt-2 text-sm">{{ $site->name }}</p>
            </div>
            <a href="{{ route('sites.show', $site) }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to Site</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            @if (session('error'))
                <x-ui.alert-banner tone="danger" class="mb-4">{{ session('error') }}</x-ui.alert-banner>
            @endif

            <div class="macho-card">
                <div class="p-6">
                    <form method="POST" action="{{ route('sites.update', $site) }}">
                        @csrf
                        @method('PATCH')

                        <div>
                            <x-input-label for="name" value="Site Name" />
                            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full"
                                          value="{{ old('name', $site->name) }}" required />
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="location" value="Location" />
                            <x-text-input id="location" name="location" type="text" class="mt-1 block w-full"
                                          value="{{ old('location', $site->location) }}" />
                            <x-input-error :messages="$errors->get('location')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="description" value="Description" />
                            <textarea id="description" name="description" rows="4"
                                      class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">{{ old('description', $site->description) }}</textarea>
                            <x-input-error :messages="$errors->get('description')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="status" value="Status" />
                            <select id="status" name="status" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                                @foreach (['active', 'inactive', 'suspended'] as $status)
                                    <option value="{{ $status }}" @selected(old('status', $site->status) === $status)>{{ ucfirst($status) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('status')" class="mt-2" />
                        </div>

                        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <a href="{{ route('sites.show', $site) }}" class="macho-inline-link text-sm">Cancel</a>
                            <x-primary-button>Save Changes</x-primary-button>
                        </div>
                    </form>
                </div>
            </div>

            <x-ui.delete-panel
                :action="route('sites.destroy', $site)"
                title="Delete site"
                message="Deleting this site also removes its gateways, access points, chains, scans and fault history."
                label="Delete Site" />
        </div>
    </div>
</x-app-layout>
