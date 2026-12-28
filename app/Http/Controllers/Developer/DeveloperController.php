<?php

namespace App\Http\Controllers\Developer;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Developer\OneTimeSecret;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DeveloperController extends Controller
{
    public function index(Request $request): Response
    {
        $account = self::account($request);
        $secret = OneTimeSecret::pull($request, 'token');

        $tokens = ApiToken::query()->with('user')->orderByDesc('id')->limit(100)->get();
        $webhooks = Webhook::query()->orderByDesc('id')->get();
        $deliveries = WebhookDelivery::query()
            ->with('webhook')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('developer.webhooks.recent_deliveries')))
            ->get();

        $latest = WebhookDelivery::query()
            ->whereIn('id', WebhookDelivery::query()->selectRaw('max(id)')->groupBy('webhook_id'))
            ->get()
            ->keyBy('webhook_id');

        $since = now()->subDay();

        return OneTimeSecret::protect(response()->view('developer.index', [
            'secret' => $secret,
            'secretName' => $secret === null ? null : $tokens->firstWhere('id', $secret['id'])?->name,
            'tokens' => $tokens,
            'webhooks' => $webhooks,
            'latest' => $latest,
            'deliveries' => $deliveries,
            'stats' => [
                'tokens' => $tokens->filter(fn (ApiToken $token) => $token->isUsable())->count(),
                'webhooks' => $webhooks->where('is_active', true)->count(),
                'delivered' => WebhookDelivery::query()->where('created_at', '>=', $since)->where('status', WebhookDelivery::DELIVERED)->count(),
                'failed' => WebhookDelivery::query()->where('created_at', '>=', $since)->where('status', WebhookDelivery::FAILED)->count(),
            ],
            'timezone' => self::timezone($account),
        ]), $secret);
    }

    public static function account(Request $request): Account
    {
        $account = $request->user()?->account;
        abort_if($account === null, 403);

        return $account;
    }

    public static function timezone(Account $account): string
    {
        return $account->timezone ?: (string) config('billing.defaults.timezone');
    }
}
