<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="macho-section-title text-cyan-300">Network footprint</p>
                <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Create Site</h2>
                <p class="mt-2 text-sm">Start a monitored location, then add its read-only gateway.</p>
            </div>
            <a href="{{ route('sites.index') }}" class="macho-secondary-action border-white/20 bg-white/10 text-white hover:bg-white/15">Back to Sites</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">

            @if (session('error'))
                <x-ui.alert-banner tone="danger" class="mb-4">{{ session('error') }}</x-ui.alert-banner>
            @endif

            <div class="macho-card">
                <div class="p-6">
                    <form method="POST" action="{{ route('sites.store') }}">
                        @csrf

                        <div>
                            <x-input-label for="name" value="Site Name" />
                            <x-text-input id="name"
                                          name="name"
                                          type="text"
                                          class="mt-1 block w-full"
                                          value="{{ old('name') }}"
                                          placeholder="Example: Kiwanga Zone"
                                          required />
                            <x-input-error :messages="$errors->get('name')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="location" value="Location" />
                            <x-text-input id="location"
                                          name="location"
                                          type="text"
                                          class="mt-1 block w-full"
                                          value="{{ old('location') }}"
                                          placeholder="Example: Mukono Main Road" />
                            <x-input-error :messages="$errors->get('location')" class="mt-2" />
                        </div>

                        <div class="mt-4">
                            <x-input-label for="description" value="Description" />
                            <textarea id="description"
                                      name="description"
                                      rows="4"
                                      class="mt-1 block w-full border-gray-300 rounded-md shadow-sm"
                                      placeholder="Short notes about this site">{{ old('description') }}</textarea>
                            <x-input-error :messages="$errors->get('description')" class="mt-2" />
                        </div>

                        <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <a href="{{ route('sites.index') }}"
                               class="macho-inline-link text-sm">
                                Cancel
                            </a>

                            <x-primary-button>
                                Save Site
                            </x-primary-button>
                        </div>
                    </form>
                </div>
            </div>

        </div>
    </div>
</x-app-layout>
