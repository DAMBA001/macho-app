@php
    $type ??= 'text';
    $required ??= false;
    $help ??= null;
    $max ??= null;
    $class ??= '';
    $current = old($name, $values[$name] ?? null);
    $current = is_scalar($current) ? (string) $current : '';
@endphp
<div class="{{ $class }}">
    <x-input-label :for="$name" :value="$label" />
    @if ($type === 'select')
        <select id="{{ $name }}" name="{{ $name }}" class="mt-1 block w-full" @required($required)>
            @foreach ($options as $key => $option)
                <option value="{{ $key }}" @selected($current === (string) $key)>{{ $option }}</option>
            @endforeach
        </select>
    @elseif ($type === 'textarea')
        <textarea id="{{ $name }}" name="{{ $name }}" rows="3" class="mt-1 block w-full" @if ($max) maxlength="{{ $max }}" @endif @required($required)>{{ $current }}</textarea>
    @else
        <x-text-input :id="$name" :name="$name" :type="$type" class="mt-1 block w-full" :value="$current"
            :maxlength="$max" :required="$required" :placeholder="$placeholder ?? null" :inputmode="$inputmode ?? null" />
    @endif
    @if ($help)
        <p class="macho-form-help">{{ $help }}</p>
    @endif
    <x-input-error :messages="$errors->get($name)" class="mt-2" />
</div>
