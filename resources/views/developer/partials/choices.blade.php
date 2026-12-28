@php
    $chosen = old('_token') !== null ? (array) old($name, []) : (array) $selected;
@endphp
<fieldset>
    <legend class="text-sm font-medium text-slate-700">{{ $legend }}</legend>
    <div class="mt-2 space-y-2">
        @foreach ($options as $value => $label)
            <label class="flex items-start gap-3 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-800">
                <input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" @checked(in_array($value, $chosen, true))
                    class="mt-0.5 rounded border-slate-300 text-cyan-600 focus:ring-cyan-500">
                <span>
                    <span class="font-semibold">{{ $label }}</span>
                    <span class="block font-mono text-xs text-slate-500">{{ $value }}</span>
                </span>
            </label>
        @endforeach
    </div>
    <x-input-error :messages="array_merge($errors->get($name), collect($errors->get($name.'.*'))->flatten()->unique()->values()->all())" class="mt-2" />
</fieldset>
