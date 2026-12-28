<?php

namespace App\Http\Controllers\Messaging;

use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Subscriber;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\SmsProvider;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MessageController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SmsProvider $provider,
    ) {}

    public function index(Request $request, MessageTemplates $templates): View
    {
        $account = $this->tenant->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(MessageStatus::class)],
            'event' => ['nullable', Rule::enum(MessageEvent::class)],
            'subscriber_id' => ['nullable', 'integer', 'min:1', Rule::exists('subscribers', 'id')->where('account_id', $account->id)],
        ]);

        $query = Message::query()->with(['subscriber', 'integration']);

        foreach (['status', 'event', 'subscriber_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
            $digits = (string) preg_replace('/\D/', '', $search);

            $query->where(function ($query) use ($term, $search, $digits): void {
                $query->whereRaw("LOWER(recipient) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('subscriber', fn ($subscriber) => $subscriber
                        ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("LOWER(account_number) LIKE ? ESCAPE '!'", [$term]));

                if (strlen($digits) >= 6 && preg_match('/^[\d\s\-+()]+$/', $search)) {
                    $query->orWhere('recipient', 'like', '%'.ltrim($digits, '0').'%');
                }
            });
        }

        $counts = Message::query()->toBase()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('messaging.index', [
            'messages' => $query->latest('id')->paginate((int) config('messaging.per_page'))->withQueryString(),
            'filters' => $filters,
            'counts' => $counts,
            'statuses' => MessageStatus::cases(),
            'events' => [...$templates->events(), MessageEvent::Manual],
            'subscriber' => filled($filters['subscriber_id'] ?? null) ? Subscriber::withTrashed()->find($filters['subscriber_id']) : null,
            'provider' => $this->provider->status(),
            'timezone' => $account->timezone ?: config('billing.defaults.timezone'),
            'canViewCredentials' => $request->user()->can(Permission::SubscribersViewCredentials->value),
        ]);
    }

    public function show(Request $request, Message $message): View
    {
        $account = $this->tenant->account();
        $message->load(['subscriber', 'integration', 'user']);

        return view('messaging.show', [
            'message' => $message,
            'timezone' => $account->timezone ?: config('billing.defaults.timezone'),
            'currency' => $account->currency,
            'canViewCredentials' => $request->user()->can(Permission::SubscribersViewCredentials->value),
        ]);
    }
}
