<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Security\PasswordConfirmation;
use App\Services\Security\PlatformMail;
use App\Services\Security\SecurityAudit;
use App\Services\Staff\StaffMemberService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request, StaffMemberService $staff): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
            'lastOwner' => $staff->isLastActiveOwner($request->user()),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, PasswordConfirmation $confirmation, PlatformMail $mail, SecurityAudit $audit): Response
    {
        $user = $request->user();
        $previousEmail = $user->email;
        $emailChanged = $request->validated('email') !== $previousEmail;

        if ($emailChanged && ! $confirmation->isConfirmed($request)) {
            return $confirmation->challenge($request);
        }

        $user->fill($request->validated());

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $audit->record($user, 'auth.email_changed', ['from' => $previousEmail, 'to' => $user->email]);
            $mail->attempt(fn () => $user->sendEmailVerificationNotification());
            $mail->notifySecurityChange($user, 'Your email address was changed', "The email address on your account was changed to {$user->email}.", $previousEmail);
        }

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, StaffMemberService $staff): RedirectResponse
    {
        $user = $request->user();
        $key = 'profile-delete:'.$user->getAuthIdentifier();
        $limit = max(1, (int) config('security.account_deletion.max_attempts', 5));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

            throw ValidationException::withMessages([
                'password' => "Too many incorrect passwords. Try again in {$minutes} minute(s).",
            ])->errorBag('userDeletion');
        }

        try {
            $request->validateWithBag('userDeletion', [
                'password' => ['required', 'string', 'current_password'],
            ]);
        } catch (ValidationException $exception) {
            RateLimiter::hit($key, max(1, (int) config('security.account_deletion.lockout_seconds', 900)));

            throw $exception;
        }

        RateLimiter::clear($key);

        $staff->deleteOwnAccount($user, fn () => Auth::logout());

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
