@extends('portal.layout')
@section('title', 'New request')
@section('width', 'narrow')
@section('content')
    <a class="back" href="{{ $portal->url('tickets.index') }}">&larr; Support</a>
    <h1>New request</h1>
    <p class="lead">Tell us what is wrong and we will reply here.</p>
    <section class="card">
        @error('ticket')
            <div class="notice bad" role="alert">{{ $message }}</div>
        @enderror
        <form method="POST" action="{{ $portal->url('tickets.store') }}" data-once>
            @csrf
            <label class="field" for="subject">Subject</label>
            <input id="subject" name="subject" type="text" maxlength="{{ config('portal.tickets.subject_max') }}" required value="{{ is_string(old('subject')) ? old('subject') : '' }}">
            @include('portal.partials.error', ['field' => 'subject'])
            <label class="field" for="description">Details</label>
            <textarea id="description" name="description" maxlength="{{ config('portal.tickets.body_max') }}" required>{{ is_string(old('description')) ? old('description') : '' }}</textarea>
            @include('portal.partials.error', ['field' => 'description'])
            <button class="btn" type="submit">Send request</button>
        </form>
    </section>
@endsection
