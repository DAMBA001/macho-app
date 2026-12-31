@extends('portal.layout')
@section('title', 'Sign in')
@section('width', 'narrow')
@section('content')
    <h1>Sign in</h1>
    <p class="lead">Use the username and password of your internet connection.</p>
    <div class="card">
        @error('login')
            <div class="notice bad" role="alert">{{ $message }}</div>
        @enderror
        <form method="POST" action="{{ $portal->url('login.store') }}" data-once>
            @csrf
            <label class="field" for="username">Username</label>
            <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="128" required
                   value="{{ is_string(old('username')) ? old('username') : '' }}">
            <label class="field" for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" maxlength="128" required>
            <button class="btn" type="submit">Sign in</button>
        </form>
        @include('portal.partials.terms')
    </div>
@endsection
