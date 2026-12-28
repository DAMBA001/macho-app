<?php

namespace App\Http\Controllers\Messaging;

use App\Enums\MessageEvent;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Messaging\MessageComposer;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\SmsProvider;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ComposeController extends Controller
{
    private const SESSION = 'messaging.drafts';

    public function __construct(
        private readonly MessageComposer $composer,
        private readonly SmsProvider $provider,
        private readonly TenantContext $tenant,
    ) {}

    public function create(Request $request, MessageTemplates $templates): View
    {
        $account = $this->tenant->account();

        $data = $request->validate([
            'subscriber_id' => ['nullable', 'integer', 'min:1', 'max:'.PHP_INT_MAX,
                Rule::exists('subscribers', 'id')->where('account_id', $account->id)->whereNull('deleted_at')],
            'draft' => ['nullable', 'uuid'],
        ]);

        $ids = [];
        $body = '';

        if (filled($data['draft'] ?? null) && ($draft = $this->find($request, $data['draft'])) !== null) {
            $ids = $draft['subscriber_ids'];
            $body = $draft['body'];
        } elseif (filled($data['subscriber_id'] ?? null)) {
            $ids = [(int) $data['subscriber_id']];
        }

        if ($request->session()->hasOldInput('subscriber_ids') || $request->session()->hasOldInput('body')) {
            $ids = $this->ids($request->old('subscriber_ids', []));
            $body = is_string($request->old('body')) ? $request->old('body') : '';
        }

        $selected = $ids === [] ? collect() : $this->composer->load(array_slice($ids, 0, $this->composer->maxRecipients()));

        return view('messaging.compose', [
            'selected' => $selected->map(fn (Subscriber $subscriber) => $this->option($subscriber))->values()->all(),
            'options' => $this->search('', null, null),
            'body' => $body,
            'max' => $this->composer->maxRecipients(),
            'maxLength' => (int) config('messaging.max_body_length'),
            'types' => SubscriberType::cases(),
            'statuses' => SubscriberStatus::cases(),
            'provider' => $this->provider->status(),
            'canSendCredentials' => $request->user()->can(Permission::SubscribersViewCredentials->value),
            'credentialsEnabled' => $templates->isEnabled(MessageEvent::Credentials),
            'instructionsEnabled' => $templates->isEnabled(MessageEvent::PaymentInstructions),
        ]);
    }

    public function subscribers(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'status' => ['nullable', Rule::enum(SubscriberStatus::class)],
        ]);

        return response()->json([
            'subscribers' => $this->search(trim((string) ($filters['q'] ?? '')), $filters['type'] ?? null, $filters['status'] ?? null),
        ]);
    }

    public function review(Request $request): RedirectResponse
    {
        try {
            $max = $this->composer->maxRecipients();

            $data = $request->validate([
                'kind' => ['nullable', Rule::in(array_map(fn (MessageEvent $kind) => $kind->value, MessageComposer::KINDS))],
                'subscriber_ids' => ['required', 'array', 'min:1', 'max:'.$max],
                'subscriber_ids.*' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
                'body' => ['nullable', 'string', 'max:'.(int) config('messaging.max_body_length')],
            ], [
                'subscriber_ids.required' => 'Select at least one subscriber.',
                'subscriber_ids.max' => "Select up to {$max} subscribers at a time.",
            ]);

            $kind = MessageEvent::from($data['kind'] ?? MessageEvent::Manual->value);
            $this->authorizeKind($request, $kind);

            $subscribers = $this->composer->subscribers($this->ids($data['subscriber_ids']));
            $body = (string) ($data['body'] ?? '');
            $this->composer->review($kind, $subscribers, $body);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('messages.compose'));
        }

        $id = (string) Str::uuid();
        $drafts = (array) $request->session()->get(self::SESSION, []);
        $drafts[$id] = [
            'account_id' => $this->tenant->require(),
            'user_id' => (int) $request->user()->getAuthIdentifier(),
            'kind' => $kind->value,
            'subscriber_ids' => $subscribers->map(fn (Subscriber $subscriber) => (int) $subscriber->getKey())->all(),
            'body' => $body,
        ];
        $request->session()->put(self::SESSION, array_slice($drafts, -5, null, true));

        return redirect()->route('messages.compose.confirm', $id);
    }

    public function confirm(Request $request, string $draft): View|RedirectResponse
    {
        $data = $this->find($request, $draft);

        if ($data === null) {
            return $this->missing($request, $draft);
        }

        $kind = MessageEvent::from($data['kind']);
        $this->authorizeKind($request, $kind);

        if ($this->composer->alreadySent($draft) > 0) {
            return $this->done($request, 'This message was already sent.');
        }

        try {
            $review = $this->composer->review($kind, $this->composer->load($data['subscriber_ids']), $data['body']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('messages.compose', ['draft' => $draft]));
        }

        return view('messaging.review', [
            'draft' => $draft,
            'review' => $review,
            'provider' => $this->provider->status(),
            'phones' => $review['recipients']->mapWithKeys(fn (Subscriber $subscriber) => [$subscriber->getKey() => $this->composer->recipient($subscriber)]),
        ]);
    }

    public function send(Request $request, string $draft): RedirectResponse
    {
        $data = $this->find($request, $draft);

        if ($data === null) {
            return $this->missing($request, $draft);
        }

        $kind = MessageEvent::from($data['kind']);
        abort_if($kind === MessageEvent::Credentials, 403);

        return $this->deliver($request, $draft, $data, $kind);
    }

    public function credentials(Request $request, string $draft): RedirectResponse
    {
        $data = $this->find($request, $draft);

        if ($data === null) {
            return $this->missing($request, $draft);
        }

        $kind = MessageEvent::from($data['kind']);
        abort_unless($kind === MessageEvent::Credentials, 404);

        return $this->deliver($request, $draft, $data, $kind);
    }

    /** @param  array{kind: string, subscriber_ids: list<int>, body: string}  $data */
    private function deliver(Request $request, string $draft, array $data, MessageEvent $kind): RedirectResponse
    {
        try {
            $result = $this->composer->send($draft, $kind, $data['subscriber_ids'], $data['body']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('messages.compose', ['draft' => $draft]));
        }

        if ($result['duplicate']) {
            return $this->done($request, 'This message was already sent.');
        }

        $count = $result['sent'];

        return $this->done($request, $count.' '.Str::plural('message', $count).' queued.');
    }

    private function done(Request $request, string $status): RedirectResponse
    {
        $route = $request->user()->can(Permission::MessagesView->value) ? 'messages.index' : 'messages.compose';

        return redirect()->route($route)->with('success', $status);
    }

    private function missing(Request $request, string $draft): RedirectResponse
    {
        if ($this->composer->alreadySent($draft) > 0) {
            return $this->done($request, 'This message was already sent.');
        }

        return redirect()->route('messages.compose')->with('error', 'That draft has expired. Compose the message again.');
    }

    private function authorizeKind(Request $request, MessageEvent $kind): void
    {
        if ($kind === MessageEvent::Credentials) {
            abort_unless($request->user()->can(Permission::SubscribersViewCredentials->value), 403);
        }
    }

    /** @return array{account_id: int, user_id: int, kind: string, subscriber_ids: list<int>, body: string}|null */
    private function find(Request $request, string $id): ?array
    {
        $draft = ((array) $request->session()->get(self::SESSION, []))[$id] ?? null;

        if (! is_array($draft)
            || $draft['account_id'] !== $this->tenant->require()
            || $draft['user_id'] !== (int) $request->user()->getAuthIdentifier()) {
            return null;
        }

        return $draft;
    }

    /** @return list<int> */
    private function ids(mixed $ids): array
    {
        return collect(is_array($ids) ? $ids : [])
            ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id) && strlen((string) $id) <= 18)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function search(string $search, ?string $type, ?string $status): array
    {
        $query = Subscriber::query()->where('account_id', $this->tenant->require());

        if (filled($type)) {
            $query->where('type', $type);
        }

        if (filled($status)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
            $digits = (string) preg_replace('/\D/', '', $search);

            $query->where(function ($query) use ($term, $search, $digits): void {
                foreach (['name', 'username', 'account_number', 'phone'] as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }

                if (strlen($digits) >= 6 && preg_match('/^[\d\s\-+()]+$/', $search)) {
                    $query->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%');
                }
            });
        }

        return $query->orderBy('name')->orderBy('id')
            ->limit(max(1, (int) config('messaging.compose.search_limit', 50)))
            ->get(['id', 'account_id', 'name', 'account_number', 'username', 'phone', 'type', 'status'])
            ->map(fn (Subscriber $subscriber) => $this->option($subscriber))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function option(Subscriber $subscriber): array
    {
        return [
            'id' => (int) $subscriber->getKey(),
            'name' => (string) $subscriber->name,
            'account_number' => (string) $subscriber->account_number,
            'phone' => $this->composer->recipient($subscriber),
            'type' => $subscriber->type?->value,
        ];
    }
}
