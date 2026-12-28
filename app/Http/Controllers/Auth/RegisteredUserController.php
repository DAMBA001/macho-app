<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Security\PlatformMail;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(Request $request, PlatformMail $mail): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($request) {
            $account = Account::create([
                'company_name' => $request->company_name,
                'phone' => $request->phone,
                'email' => $request->email,
                'status' => 'trial',
            ]);

            $user = User::create([
                'account_id' => $account->id,
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'role' => 'owner',
            ]);

            $account->update([
                'owner_user_id' => $user->id,
            ]);

            $starterPlan = Plan::where('slug', 'starter')->first();

            if ($starterPlan) {
                Subscription::create([
                    'account_id' => $account->id,
                    'plan_id' => $starterPlan->id,
                    'status' => 'trial',
                    'starts_at' => now(),
                    'renews_at' => now()->addMonth(),
                ]);
            }

            return $user;
        });

        // A mail outage must not strand a new account; the user can resend the link.
        $mail->attempt(fn () => event(new Registered($user)));

        Auth::login($user);
        $request->session()->regenerate();

        return redirect(route('dashboard', absolute: false));
    }
}
