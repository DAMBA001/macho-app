<?php

namespace Tests;

use App\Services\Security\PasswordConfirmation;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Signed-in test users start with a confirmed password so feature tests
     * can reach sensitive actions. Call withoutPasswordConfirmation() to test the prompt.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);

        return $this->withSession([PasswordConfirmation::SESSION_KEY => now()->getTimestamp()]);
    }

    protected function withoutPasswordConfirmation(): static
    {
        $this->startSession();
        $this->app['session']->forget(PasswordConfirmation::SESSION_KEY);

        return $this;
    }
}
