@php $id = $export.'-'.$name; @endphp
<div>
    <x-input-label :for="$id" :value="$title" />
    <select id="{{ $id }}" name="{{ $name }}" class="mt-1 block w-full text-sm">
        <option value="">{{ $all }}</option>
        @foreach ($options as $value => $text)
            <option value="{{ $value }}" @selected((string) $current === (string) $value)>{{ $text }}</option>
        @endforeach
    </select>
</div>
