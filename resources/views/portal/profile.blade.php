@extends('portal.layout')
@section('title', 'Profile')
@section('width', 'narrow')
@php($value = fn (string $field) => session()->hasOldInput() ? (is_string(old($field)) ? old($field) : '') : $subscriber->{$field})
@section('content')
    <h1>Profile</h1>
    <p class="lead">Username {{ $subscriber->username }} · Account {{ $subscriber->account_number }}</p>
    <section class="card">
        @error('profile')
            <div class="notice bad" role="alert">{{ $message }}</div>
        @enderror
        <form method="POST" action="{{ $portal->url('profile.update') }}" data-once>
            @csrf
            @method('PATCH')
            <label class="field" for="name">Name</label>
            <input id="name" name="name" type="text" autocomplete="name" maxlength="255" required value="{{ $value('name') }}">
            @include('portal.partials.error', ['field' => 'name'])

            <label class="field" for="email">Email</label>
            <input id="email" name="email" type="email" autocomplete="email" maxlength="255" value="{{ $value('email') }}">
            @include('portal.partials.error', ['field' => 'email'])

            <label class="field" for="address">Address</label>
            <input id="address" name="address" type="text" autocomplete="street-address" maxlength="255" value="{{ $value('address') }}">
            @include('portal.partials.error', ['field' => 'address'])

            <label class="field" for="phone">Phone number</label>
            <input id="phone" type="tel" readonly value="{{ $subscriber->phone ?: 'Not set' }}">
            <p class="help">Contact support to change your phone number.</p>

            <button class="btn" type="submit">Save profile</button>
        </form>
    </section>
@endsection
