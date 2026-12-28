@props(['action', 'title', 'message', 'label'])

<div class="macho-card mt-6 border-red-200 p-6" x-data="{ confirming: false }">
    <h3 class="font-bold text-red-800">{{ $title }}</h3>
    <p class="mt-2 text-sm text-slate-600">{{ $message }}</p>

    <button type="button" x-show="!confirming" @click="confirming = true"
            class="mt-4 rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">
        {{ $label }}
    </button>

    <form method="POST" action="{{ $action }}" x-show="confirming" style="display: none;" class="mt-4 flex flex-wrap items-center gap-3">
        @csrf
        @method('DELETE')
        <span class="text-sm font-semibold text-red-800">This cannot be undone.</span>
        <button type="submit" class="rounded-md bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">
            Yes, delete permanently
        </button>
        <button type="button" @click="confirming = false" class="macho-secondary-action">Keep it</button>
    </form>
</div>
