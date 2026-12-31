<x-ui.card :title="$title" :subtitle="$subtitle" x-data="{ copied: false }" data-one-time-secret>
    <input id="one-time-secret" x-ref="secret" type="text" readonly value="{{ $value }}" aria-label="{{ $title }}"
        class="block w-full rounded-md border-slate-300 bg-slate-50 font-mono text-sm" @focus="$el.select()">
    <div class="mt-3 flex flex-wrap items-center gap-3">
        <button type="button" class="macho-primary-action"
            @click="$refs.secret.select(); navigator.clipboard?.writeText($refs.secret.value); copied = true"
            x-text="copied ? 'Copied' : 'Copy'">Copy</button>
        <p class="text-sm font-semibold text-amber-800">Copy it now. It is shown only once.</p>
    </div>
</x-ui.card>
