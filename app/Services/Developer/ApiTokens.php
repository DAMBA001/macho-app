<?php

namespace App\Services\Developer;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApiTokens
{
    public const PREFIX = 'macho_';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function looksValid(string $plain): bool
    {
        return preg_match('/^'.self::PREFIX.'[A-Za-z0-9]{48}$/D', $plain) === 1;
    }

    /**
     * @param  list<string>  $abilities
     * @return array{0: ApiToken, 1: string}
     */
    public function create(User $user, string $name, array $abilities, ?CarbonInterface $expiresAt = null): array
    {
        $accountId = $this->tenant->require();

        if ((int) $user->account_id !== $accountId) {
            throw ValidationException::withMessages(['name' => 'Tokens can only be created for your own workspace.']);
        }

        $allowed = array_keys(ApiAbilities::availableTo($user));
        $abilities = array_values(array_intersect($allowed, $abilities));

        if ($abilities === []) {
            throw ValidationException::withMessages(['abilities' => 'Choose at least one ability.']);
        }

        $plain = self::PREFIX.Str::random(48);

        $token = DB::transaction(function () use ($accountId, $user, $name, $abilities, $expiresAt, $plain): ApiToken {
            Account::query()->whereKey($accountId)->lockForUpdate()->first();

            $active = ApiToken::query()
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count();

            $limit = max(1, (int) config('developer.api.max_tokens'));

            if ($active >= $limit) {
                throw ValidationException::withMessages(['name' => "This workspace already has {$limit} active API tokens. Revoke one first."]);
            }

            $token = ApiToken::query()->create([
                'user_id' => $user->id,
                'name' => $name,
                'token_hash' => self::hash($plain),
                'abilities' => $abilities,
                'expires_at' => $expiresAt?->copy()->utc(),
            ]);

            $this->audit->record('api_token.created', $token, [], [
                'name' => $token->name,
                'abilities' => $abilities,
                'expires_at' => $token->expires_at?->toIso8601String(),
            ]);

            return $token;
        });

        return [$token, $plain];
    }

    public function revoke(ApiToken $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $locked = ApiToken::query()->whereKey($token->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->isRevoked()) {
                return false;
            }

            $locked->update(['revoked_at' => now()]);

            $this->audit->record('api_token.revoked', $locked, ['revoked_at' => null], [
                'revoked_at' => $locked->revoked_at->toIso8601String(),
            ]);

            return true;
        });
    }

    public function find(string $plain): ?ApiToken
    {
        if (! self::looksValid($plain)) {
            return null;
        }

        return $this->tenant->acrossAccounts(
            fn () => ApiToken::query()->with(['user', 'account'])->where('token_hash', self::hash($plain))->first()
        );
    }

    public function touch(ApiToken $token): void
    {
        if ($token->last_used_at !== null && $token->last_used_at->greaterThan(now()->subMinute())) {
            return;
        }

        ApiToken::query()->whereKey($token->getKey())->toBase()->update(['last_used_at' => now()]);
    }
}
