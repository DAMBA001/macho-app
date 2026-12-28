@php
    $status = $subscriber->status->value;
    $pauseErrors = $errors->getBag('pause');
    $blockErrors = $errors->getBag('block');
    $open = $pauseErrors->any() ? 'pause' : ($blockErrors->any() ? 'block' : '');
@endphp

<x-ui.card title="Service actions">
    <div class="space-y-4" x-data="{ open: @js($open) }">
        @if ($status === 'paused')
            <p class="text-sm text-slate-600">
                Paused since {{ $subscriber->paused_at ? $when($subscriber->paused_at) : 'an unknown time' }}.
                {{ $subscriber->paused_until ? 'Resumes '.$when($subscriber->paused_until).'.' : 'Stays paused until resumed.' }}
            </p>
            <form method="POST" action="{{ route('subscribers.resume', $subscriber) }}">
                @csrf
                <x-primary-button>Resume</x-primary-button>
            </form>
        @endif

        @if ($status === 'blocked')
            <p class="text-sm text-slate-600">Blocked since {{ $subscriber->blocked_at ? $when($subscriber->blocked_at) : 'an unknown time' }}.</p>
            <form method="POST" action="{{ route('subscribers.unblock', $subscriber) }}">
                @csrf
                <x-primary-button>Unblock</x-primary-button>
            </form>
        @endif

        @if ($status !== 'blocked')
            <div class="flex flex-wrap gap-3">
                @if ($status === 'active')
                    <x-secondary-button @click="open = open === 'pause' ? '' : 'pause'" x-bind:aria-expanded="open === 'pause'">Pause</x-secondary-button>
                @endif
                <x-secondary-button @click="open = open === 'block' ? '' : 'block'" x-bind:aria-expanded="open === 'block'">Block</x-secondary-button>
            </div>
        @endif

        @if ($status === 'active')
            <form method="POST" action="{{ route('subscribers.pause', $subscriber) }}" class="space-y-4 border-t border-slate-100 pt-4"
                  x-show="open === 'pause'" @if ($open !== 'pause') style="display: none" @endif
                  x-data="{ indefinite: @js($pauseErrors->any() && (bool) old('indefinite')) }">
                @csrf
                <div>
                    <x-input-label for="paused_until" value="Pause until" />
                    <x-text-input id="paused_until" name="paused_until" type="datetime-local" class="mt-1 block w-full disabled:opacity-50"
                        :value="$pauseErrors->any() ? old('paused_until') : ''" x-bind:disabled="indefinite" x-bind:required="! indefinite" />
                    <p class="macho-form-help">Time in {{ $timezone }}. Time spent paused is added back on resume.</p>
                    <x-input-error :messages="$pauseErrors->get('paused_until')" class="mt-2" />
                </div>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="indefinite" value="1" x-model="indefinite" class="rounded border-slate-300">
                    Until resumed manually
                </label>
                <x-primary-button>Pause subscriber</x-primary-button>
            </form>
        @endif

        @if ($status !== 'blocked')
            <form method="POST" action="{{ route('subscribers.block', $subscriber) }}" class="space-y-4 border-t border-slate-100 pt-4"
                  x-show="open === 'block'" @if ($open !== 'block') style="display: none" @endif>
                @csrf
                <div>
                    <x-input-label for="block_reason" value="Reason for blocking" />
                    <textarea id="block_reason" name="block_reason" rows="3" maxlength="255" required class="mt-1 block w-full">{{ $blockErrors->any() ? old('block_reason') : '' }}</textarea>
                    <x-input-error :messages="$blockErrors->get('block_reason')" class="mt-2" />
                </div>
                <x-danger-button>Block subscriber</x-danger-button>
            </form>
        @endif
    </div>
</x-ui.card>
