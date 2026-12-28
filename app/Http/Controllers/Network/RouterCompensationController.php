<?php

namespace App\Http\Controllers\Network;

use App\Enums\RouterOperationStatus;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\RouterOperation;
use App\Models\Subscriber;
use App\Services\Network\OutageCompensation;
use App\Services\Network\RouterOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RouterCompensationController extends Controller
{
    private const SESSION = 'network.compensation';

    public function __construct(private readonly OutageCompensation $compensation) {}

    public function create(Request $request, MikrotikDevice $router): View
    {
        $search = $request->query('q', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $query = $this->compensation->subscribersOf($router)->with('package')->orderBy('name')->orderBy('id');

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
            $query->where(function ($where) use ($term): void {
                foreach (['name', 'username', 'account_number'] as $column) {
                    $where->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }

        $total = (clone $query)->count();
        $subscribers = $query->limit($this->compensation->maxSubscribers())->get();

        return view('network.compensation.create', [
            'router' => $router,
            'subscribers' => $subscribers,
            'problems' => $subscribers->mapWithKeys(fn (Subscriber $subscriber) => [$subscriber->id => $this->compensation->problem($subscriber)]),
            'total' => $total,
            'search' => $search,
            'maxMinutes' => $this->compensation->maxMinutes(),
            'runs' => RouterOperation::query()
                ->where('mikrotik_device_id', $router->id)
                ->where('operation', OutageCompensation::OPERATION)
                ->latest('id')
                ->limit(10)
                ->get(),
            'timezone' => RouterOperations::timezone($request->user()->account->timezone),
        ]);
    }

    public function preview(Request $request, MikrotikDevice $router): RedirectResponse
    {
        $validated = $request->validate([
            'subscriber_ids' => ['required', 'array', 'min:1', 'max:'.$this->compensation->maxSubscribers()],
            'subscriber_ids.*' => ['integer', 'distinct'],
            'minutes' => ['required', 'integer', 'min:1', 'max:'.$this->compensation->maxMinutes()],
            'note' => ['required', 'string', 'max:255'],
        ], ['subscriber_ids.required' => 'Select at least one subscriber.']);

        $ids = array_map('intval', $validated['subscriber_ids']);
        $rows = $this->compensation->preview($router, $ids, (int) $validated['minutes']);

        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['subscriber_ids' => 'Select subscribers of this router only.']);
        }

        if ($rows->whereNull('problem')->isEmpty()) {
            throw ValidationException::withMessages(['subscriber_ids' => 'None of the selected subscribers can be compensated.']);
        }

        $token = Str::random(32);

        $request->session()->put(self::SESSION, [
            'token' => $token,
            'router' => $router->id,
            'user' => $request->user()->id,
            'subscriber_ids' => $ids,
            'minutes' => (int) $validated['minutes'],
            'note' => trim($validated['note']),
            'expires' => now()->addMinutes(max(1, (int) config('network.compensation.preview_minutes', 30)))->getTimestamp(),
        ]);

        return redirect()->route('routers.compensation.review', [$router, $token]);
    }

    public function review(Request $request, MikrotikDevice $router, string $token): View|RedirectResponse
    {
        if (($run = $this->compensation->find($router, $token)) !== null && $run->status !== RouterOperationStatus::Running) {
            return redirect()->route('routers.compensation.show', [$router, $run->id]);
        }

        $preview = $this->stored($request, $router, $token);

        if ($preview === null) {
            return redirect()->route('routers.compensation.create', $router)->with('error', 'This compensation preview has expired. Create a new one.');
        }

        return view('network.compensation.review', [
            'router' => $router,
            'preview' => $preview,
            'rows' => $this->compensation->preview($router, $preview['subscriber_ids'], $preview['minutes']),
            'timezone' => RouterOperations::timezone($request->user()->account->timezone),
        ]);
    }

    public function apply(Request $request, MikrotikDevice $router, string $token): RedirectResponse
    {
        $preview = $this->stored($request, $router, $token);
        $run = $this->compensation->find($router, $token);

        if ($run !== null && $run->status !== RouterOperationStatus::Running) {
            return redirect()->route('routers.compensation.show', [$router, $run->id])->with('error', 'This compensation run was already applied.');
        }

        if ($preview === null) {
            return redirect()->route('routers.compensation.create', $router)->with('error', 'This compensation preview has expired. Create a new one.');
        }

        $rows = $this->compensation->preview($router, $preview['subscriber_ids'], $preview['minutes']);
        $ids = $run?->payload['subscriber_ids']
            ?? $rows->whereNull('problem')->map(fn (array $row) => (int) $row['subscriber']->id)->values()->all();

        if ($ids === []) {
            return redirect()->route('routers.compensation.create', $router)->with('error', 'None of the selected subscribers can be compensated any more.');
        }

        $run = $this->compensation->apply($router, $token, $ids, $preview['minutes'], $preview['note']);
        $request->session()->forget(self::SESSION);

        $redirect = redirect()->route('routers.compensation.show', [$router, $run->id]);

        return $run->status === RouterOperationStatus::Succeeded
            ? $redirect->with('success', $run->result['steps'][0])
            : $redirect->with('error', $run->error ?? 'The compensation failed.');
    }

    public function show(Request $request, MikrotikDevice $router, int $run): View
    {
        $operation = RouterOperation::query()
            ->where('mikrotik_device_id', $router->id)
            ->where('operation', OutageCompensation::OPERATION)
            ->with('user')
            ->findOrFail($run);

        $subscribers = Subscriber::withTrashed()
            ->where('account_id', $operation->account_id)
            ->whereKey($operation->payload['subscriber_ids'] ?? [])
            ->get()
            ->keyBy('id');

        return view('network.compensation.show', [
            'router' => $router,
            'run' => $operation,
            'subscribers' => $subscribers,
            'timezone' => RouterOperations::timezone($request->user()->account->timezone),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function stored(Request $request, MikrotikDevice $router, string $token): ?array
    {
        $preview = $request->session()->get(self::SESSION);

        if (! is_array($preview)
            || ! hash_equals((string) ($preview['token'] ?? ''), $token)
            || ($preview['router'] ?? null) !== $router->id
            || ($preview['user'] ?? null) !== $request->user()->id
            || ($preview['expires'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return $preview;
    }
}
