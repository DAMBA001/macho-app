<?php

namespace App\Http\Middleware\Developer;

use App\Enums\Permission;
use App\Models\ApiToken;
use App\Services\Developer\ApiAbilities;
use App\Services\Developer\ApiErrors;
use App\Services\Developer\ApiTokens;
use App\Services\PlanLimitService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public const ATTRIBUTE = 'developer.api_token';

    public function __construct(
        private readonly ApiTokens $tokens,
        private readonly TenantContext $tenant,
        private readonly PlanLimitService $plans,
    ) {}

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $request->headers->set('Accept', 'application/json');

        $failures = 'developer-api-failures:'.$request->ip();
        $failureLimit = max(1, (int) config('developer.api.failed_auth_per_minute'));

        if (RateLimiter::tooManyAttempts($failures, $failureLimit)) {
            return $this->limited($failures, $failureLimit);
        }

        $plain = (string) $request->bearerToken();
        $token = $plain === '' ? null : $this->tokens->find($plain);

        if ($token === null || ! $token->isUsable()) {
            RateLimiter::hit($failures, 60);

            return ApiErrors::response(401, 'unauthenticated', 'A valid API token is required.', [], [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        $user = $token->user;
        $account = $token->account;

        if ($account === null || $user === null || (int) $user->account_id !== (int) $token->account_id
            || ! $user->isActiveStaff() || ! $user->hasPermission(Permission::DeveloperManage)) {
            return ApiErrors::response(403, 'token_disabled', 'The owner of this API token can no longer use the API.');
        }

        if (! $this->plans->hasAccess($account)) {
            return ApiErrors::response(403, 'workspace_inactive', 'This workspace does not have an active subscription.');
        }

        $key = 'developer-api:'.$token->getKey();
        $limit = max(1, (int) config('developer.api.rate_limit_per_minute'));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return $this->limited($key, $limit);
        }

        RateLimiter::hit($key, 60);

        $permission = ApiAbilities::permission($ability);

        if ($permission === null || ! $token->hasAbility($ability) || ! $user->hasPermission($permission)) {
            return ApiErrors::response(403, 'missing_ability', "This API token does not have the {$ability} ability.");
        }

        $request->attributes->set(self::ATTRIBUTE, $token);

        $response = $this->tenant->runAs($account, function () use ($request, $next, $token): Response {
            $this->tokens->touch($token);

            return $next($request);
        });

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($key, $limit));

        return $response;
    }

    public static function token(Request $request): ApiToken
    {
        return $request->attributes->get(self::ATTRIBUTE);
    }

    private function limited(string $key, int $limit): Response
    {
        return ApiErrors::response(429, 'rate_limited', 'Too many requests.', [], [
            'Retry-After' => (string) max(1, RateLimiter::availableIn($key)),
            'X-RateLimit-Limit' => (string) $limit,
            'X-RateLimit-Remaining' => '0',
        ]);
    }
}
