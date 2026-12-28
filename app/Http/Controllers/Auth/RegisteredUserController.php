<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register', [
            'countries' => config('workspace.countries'),
            'defaultCountry' => config('workspace.default_country'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $countries = config('workspace.countries');

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_name' => ['required', 'string', 'max:255'],
            // Older clients that omit the field get the default country.
            'country_code' => ['sometimes', 'required', 'string', Rule::in(array_keys($countries))],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $countryCode = $request->input('country_code', config('workspace.default_country'));
        $country = $countries[$countryCode];

        $create = function () use ($request, $countryCode, $country) {
            $account = Account::create([
                'company_name' => $request->company_name,
                'country' => $country['name'],
                'country_code' => $countryCode,
                'timezone' => $country['timezone'],
                'currency' => $country['currency'],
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
        };

        // Retry when a simultaneous signup takes the same workspace slug.
        for ($attempt = 1; ; $attempt++) {
            try {
                $user = DB::transaction($create);
                break;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3 || ! str_contains($exception->getMessage(), 'slug')) {
                    throw $exception;
                }
            }
        }

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();

        return redirect(route('dashboard', absolute: false));
    }
}
