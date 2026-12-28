    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="macho-section-title">Messaging</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight leading-tight">{{ $title }}</h2>
            <p class="mt-2 text-sm">{{ $subtitle }}</p>
        </div>

        <nav class="flex flex-wrap gap-2" aria-label="Messaging">
            <a href="{{ route('messages.index') }}" class="{{ request()->routeIs('messages.index', 'messages.show') ? 'macho-primary-action' : 'macho-secondary-action' }}">Delivery log</a>
            <a href="{{ route('messages.templates.index') }}" class="{{ request()->routeIs('messages.templates.*') ? 'macho-primary-action' : 'macho-secondary-action' }}">Templates</a>
            @can('integrations.manage')
                <a href="{{ route('messages.provider.edit') }}" class="{{ request()->routeIs('messages.provider.*') ? 'macho-primary-action' : 'macho-secondary-action' }}">SMS provider</a>
            @endcan
        </nav>
    </div>
