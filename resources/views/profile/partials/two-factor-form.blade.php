<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">Two-factor authentication</h2>
        <p class="mt-1 text-sm text-gray-600">
            @if ($user->hasTwoFactorEnabled())
                On. Your login needs a code from your authenticator app.
            @else
                Off. Protect your account with a code from an authenticator app.
            @endif
        </p>
    </header>

    <div class="mt-6">
        @if ($user->hasVerifiedEmail())
            <a href="{{ route('two-factor.show') }}" class="macho-primary-action">
                {{ $user->hasTwoFactorEnabled() ? 'Manage two-factor authentication' : 'Set up two-factor authentication' }}
            </a>
        @else
            <p class="text-sm text-gray-600">Verify your email address before setting this up.</p>
        @endif
    </div>
</section>
