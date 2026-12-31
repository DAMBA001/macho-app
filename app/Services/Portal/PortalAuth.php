<?php

namespace App\Services\Portal;

use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\Account;
use App\Models\Subscriber;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;

/** Signs subscribers in to the customer portal, apart from the staff guard. */
class PortalAuth
{
    public const SESSION_KEY = 'portal.auth';

    public function attempt(Account $account, string $username, string $password): ?Subscriber
    {
        $subscriber = Subscriber::query()
            ->where('account_id', $account->getKey())
            ->where('username', $username)
            ->first();

        $stored = $subscriber === null ? null : $this->password($subscriber);

        // Always compare, so unknown usernames take the same path.
        $matches = hash_equals($stored ?? bin2hex(random_bytes(16)), $password);

        if ($subscriber === null || $stored === null || ! $matches || ! $this->eligible($subscriber)) {
            return null;
        }

        return $subscriber;
    }

    public function login(Request $request, Subscriber $subscriber): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'account_id' => (int) $subscriber->account_id,
            'subscriber_id' => (int) $subscriber->getKey(),
            'fingerprint' => $this->fingerprint($subscriber),
            'signed_in_at' => now()->getTimestamp(),
        ]);
    }

    public function logout(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
        $request->session()->regenerate();
    }

    public function current(Request $request, Account $account): ?Subscriber
    {
        $entry = $request->session()->get(self::SESSION_KEY);

        if (! is_array($entry)) {
            return null;
        }

        if (($entry['account_id'] ?? null) !== (int) $account->getKey()) {
            return null;
        }

        $id = $entry['subscriber_id'] ?? null;
        $fingerprint = $entry['fingerprint'] ?? null;
        $since = $entry['signed_in_at'] ?? null;

        $subscriber = is_int($id)
            ? Subscriber::query()->where('account_id', $account->getKey())->find($id)
            : null;

        $expired = ! is_int($since) || $since + ((int) config('portal.session_minutes', 480)) * 60 <= now()->getTimestamp();

        if ($expired || $subscriber === null || ! $this->eligible($subscriber) || ! is_string($fingerprint)
            || $this->password($subscriber) === null || ! hash_equals($this->fingerprint($subscriber), $fingerprint)) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        return $subscriber;
    }

    private function eligible(Subscriber $subscriber): bool
    {
        return ! $subscriber->trashed()
            && $subscriber->type === SubscriberType::Pppoe
            && $subscriber->status !== SubscriberStatus::Blocked;
    }

    private function password(Subscriber $subscriber): ?string
    {
        try {
            $password = $subscriber->access_password;
        } catch (DecryptException) {
            return null;
        }

        return is_string($password) && $password !== '' ? $password : null;
    }

    private function fingerprint(Subscriber $subscriber): string
    {
        return hash_hmac(
            'sha256',
            $subscriber->account_id.'|'.$subscriber->getKey().'|'.$this->password($subscriber),
            (string) config('app.key'),
        );
    }
}
