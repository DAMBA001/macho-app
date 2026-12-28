<x-guest-layout>
    @if ($signedIn)
        <h2 class="text-xl font-black text-slate-950">You are already signed in</h2>
        <p class="mt-2 text-sm text-slate-600">Sign out, then open the invitation link again to accept it.</p>
        <form method="POST" action="{{ route('logout') }}" class="mt-5">
            @csrf
            <x-primary-button class="w-full">Sign out</x-primary-button>
        </form>
    @else
        <h2 class="text-xl font-black text-slate-950">This invitation is no longer available</h2>
        <p class="mt-2 text-sm text-slate-600">It may have expired, been revoked, or already been used. Ask your team administrator for a new one.</p>
        <a href="{{ route('login') }}" class="macho-secondary-action mt-5 w-full">Go to sign in</a>
    @endif
</x-guest-layout>
