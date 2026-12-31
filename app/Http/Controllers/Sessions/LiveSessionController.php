<?php

namespace App\Http\Controllers\Sessions;

use App\Contracts\SessionController;
use App\Enums\AccessDenialReason;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\AccessAttempt;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Subscriber;
use App\Services\Sessions\DisconnectTransport;
use App\Services\Sessions\FakeDisconnectTransport;
use App\Services\Sessions\SessionDisconnectException;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LiveSessionController extends Controller
{
    private const FILTERS = ['q', 'state', 'type', 'mikrotik_device_id', 'subscriber_id', 'reason'];

    public function __construct(private readonly TenantContext $tenant) {}

    public function index(Request $request): View
    {
        $account = $this->tenant->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['online', 'ended', 'all'])],
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'mikrotik_device_id' => ['nullable', 'integer', 'digits_between:1,18', $this->owned('mikrotik_devices', $account)],
            'subscriber_id' => ['nullable', 'integer', 'digits_between:1,18', $this->owned('subscribers', $account)],
            'reason' => ['nullable', Rule::enum(AccessDenialReason::class)],
        ]);

        $filters = array_filter($filters, fn ($value) => filled($value));
        $state = $filters['state'] ?? 'online';

        $sessions = NetworkSession::query()->with([
            'router',
            'subscriber' => fn ($query) => $query->withTrashed(),
            'subscriber.package',
        ]);

        match ($state) {
            'online' => $sessions->online(),
            'ended' => $sessions->whereNotNull('stopped_at'),
            default => null,
        };

        $this->filter($sessions, $filters, ['username', 'framed_ip', 'mac_address']);

        $hours = (int) config('sessions.refusals.hours', 24);
        $refusals = AccessAttempt::query()
            ->with(['router', 'subscriber' => fn ($query) => $query->withTrashed()])
            ->where('accepted', false)
            ->where('created_at', '>=', now()->subHours($hours));

        $refusalCount = (clone $refusals)->count();

        $this->filter($refusals, $filters, ['username', 'mac_address']);

        if (isset($filters['reason'])) {
            $refusals->where('reason', $filters['reason']);
        }

        return view('sessions.index', [
            'sessions' => $sessions->latest('started_at')->latest('id')
                ->paginate((int) config('sessions.per_page', 25))->withQueryString(),
            'refusals' => $refusals->latest('created_at')->latest('id')->limit((int) config('sessions.refusals.limit', 20))->get(),
            'refusalCount' => $refusalCount,
            'refusalHours' => $hours,
            'onlineCount' => NetworkSession::query()->online()->count(),
            'filters' => $filters,
            'state' => $state,
            'types' => SubscriberType::cases(),
            'reasons' => AccessDenialReason::cases(),
            'routers' => MikrotikDevice::query()->orderBy('name')->get(['id', 'name']),
            'subscriber' => isset($filters['subscriber_id']) ? Subscriber::withTrashed()->find($filters['subscriber_id']) : null,
            'simulated' => config('sessions.disconnect.driver') === 'fake',
            'timezone' => $account->timezone ?: config('billing.defaults.timezone'),
        ]);
    }

    public function disconnect(Request $request, NetworkSession $session, SessionController $sessions): RedirectResponse
    {
        $back = redirect()->route('sessions.index', array_filter(
            $request->only([...self::FILTERS, 'page']),
            fn ($value) => is_string($value) && $value !== '',
        ));

        if ($session->stopped_at !== null) {
            return $back->with('success', "The session for {$session->username} had already ended.");
        }

        try {
            $sessions->disconnect($session);
        } catch (SessionDisconnectException $exception) {
            return $back->with('error', "Could not disconnect {$session->username}. {$exception->getMessage()}");
        }

        $simulated = app(DisconnectTransport::class) instanceof FakeDisconnectTransport;

        return $back->with('success', ($simulated ? 'Simulated disconnect: ' : '')."{$session->username} was disconnected.");
    }

    /** @param  list<string>  $columns */
    private function filter(Builder $query, array $filters, array $columns): void
    {
        foreach (['mikrotik_device_id', 'subscriber_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        if (isset($filters['type'])) {
            $query->whereHas('subscriber', fn (Builder $subscriber) => $subscriber->withTrashed()->where('type', $filters['type']));
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search === '') {
            return;
        }

        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';

        $query->where(function (Builder $query) use ($term, $columns): void {
            foreach ($columns as $column) {
                $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
            }

            $query->orWhereHas('subscriber', fn (Builder $subscriber) => $subscriber->withTrashed()->where(
                fn (Builder $inner) => $inner
                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(account_number) LIKE ? ESCAPE '!'", [$term])
            ));
        });
    }

    private function owned(string $table, Account $account): mixed
    {
        return Rule::exists($table, 'id')->where('account_id', $account->id);
    }
}
