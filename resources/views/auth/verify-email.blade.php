<x-guest-layout>
    <h2 class="text-lg font-semibold text-gray-900">Check your email</h2>
    <div class="mt-1 mb-4 text-sm text-gray-600">
        Open the verification link sent to <span class="font-semibold text-gray-900">{{ auth()->user()->email }}</span> to continue. If it has not arrived, we can send another.
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="mb-4 font-medium text-sm text-green-600">
            A new verification link has been sent.
        </div>
    @elseif (session('status') == 'verification-link-failed')
        <div class="mb-4 font-medium text-sm text-red-600">
            We could not send the email right now. Please try again shortly.
        </div>
    @endif

    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf

            <div>
                <x-primary-button>
                    {{ __('Resend Verification Email') }}
                </x-primary-button>
            </div>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf

            <button type="submit" class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                {{ __('Log Out') }}
            </button>
        </form>
    </div>

    <a href="{{ route('profile.edit') }}" class="mt-4 inline-block text-sm text-gray-600 underline">Wrong address? Change your email</a>
</x-guest-layout>
