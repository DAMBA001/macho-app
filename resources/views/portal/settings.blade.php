<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="macho-section-title text-cyan-300">Workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">Customer portal</h2>
            <p class="mt-2 text-sm">Where PPPoE subscribers check their service, renew and pay invoices.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <x-ui.alert-banner role="status">{{ session('status') }}</x-ui.alert-banner>
            @endif

            @if ($url === null)
                <x-ui.empty-state label="Customer portal" title="No portal link yet"
                                  message="Save your workspace settings to create the address of your portal."
                                  action="Workspace settings" :href="route('workspace.settings')" />
            @else
                <x-ui.card title="Portal link" subtitle="Share this link with your PPPoE subscribers.">
                    <div class="flex flex-wrap items-center gap-3">
                        <a href="{{ $url }}" target="_blank" rel="noopener" class="macho-inline-link break-all font-mono text-sm">{{ $url }}</a>
                        <x-ui.status-badge :status="$enabled ? 'active' : 'offline'">{{ $enabled ? 'On' : 'Off' }}</x-ui.status-badge>
                    </div>
                    <p class="macho-form-help mt-3">{{ $eligible }} PPPoE {{ \Illuminate\Support\Str::plural('subscriber', $eligible) }} can sign in with their username and access password.</p>
                </x-ui.card>

                <x-ui.card title="Availability">
                    <form method="POST" action="{{ route('portal-settings.update') }}" class="space-y-4">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="enabled" value="0">
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" role="switch" name="enabled" value="1" class="rounded border-slate-300" @checked(old('enabled', $enabled))>
                            Turn on the customer portal
                        </label>
                        <x-input-error :messages="$errors->get('enabled')" class="mt-2" />
                        <p class="macho-form-help">When the portal is off, subscribers see a message that it is unavailable.</p>
                        <x-primary-button>Save</x-primary-button>
                    </form>
                </x-ui.card>

                <x-ui.card title="What subscribers can do">
                    <ul class="space-y-2 text-sm text-slate-700">
                        <li>See their connection, package, expiry and data use.</li>
                        <li>Renew a live package by mobile money or redeem a voucher.</li>
                        <li>Pay open invoices and download invoices and receipts.</li>
                        <li>Update their name, email and address.</li>
                        <li>{{ $tickets ? 'Open support requests and reply to them.' : 'Support requests appear once tickets are enabled.' }}</li>
                    </ul>
                    <div class="mt-4 text-sm">
                        <a href="{{ route('workspace.settings') }}" class="macho-inline-link">Edit branding and terms</a>
                    </div>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
