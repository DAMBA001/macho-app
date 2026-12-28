<?php

namespace App\Http\Controllers\Subscribers;

use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Messaging\MessageComposer;
use App\Services\Subscribers\BulkCompensation;
use App\Services\Subscribers\SubscriberActionException;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SubscriberBulkController extends Controller
{
    private const SESSION = 'subscribers.bulk_compensation';

    public function __construct(
        private readonly BulkCompensation $compensation,
        private readonly TenantContext $tenant,
    ) {}

    public function message(Request $request, MessageComposer $composer): RedirectResponse
    {
        $ids = $this->selection($request, $composer->maxRecipients());

        $ids = $composer->subscribers($ids)
            ->map(fn (Subscriber $subscriber) => (int) $subscriber->getKey())
            ->values()
            ->all();

        return redirect()->route('messages.compose')->withInput(['subscriber_ids' => $ids]);
    }

    public function start(Request $request): RedirectResponse
    {
        $ids = $this->selection($request, $this->compensation->maxSubscribers());

        if ($this->compensation->preview($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['subscriber_ids' => 'One or more selected subscribers could not be found.']);
        }

        $run = (string) Str::uuid();

        $this->store($request, [
            'run' => $run,
            'account_id' => $this->tenant->require(),
            'user_id' => (int) $request->user()->getAuthIdentifier(),
            'subscriber_ids' => $ids,
            'preview' => null,
        ]);

        return redirect()->route('subscribers.bulk.compensation.edit', $run);
    }

    public function edit(Request $request, string $run): View|RedirectResponse
    {
        if (($draft = $this->draft($request, $run)) instanceof RedirectResponse) {
            return $draft;
        }

        return view('subscribers.bulk.edit', [
            'draft' => $draft,
            'rows' => $this->compensation->preview($draft['subscriber_ids']),
            'timezone' => $this->timezone(),
        ]);
    }

    public function preview(Request $request, string $run): RedirectResponse
    {
        if (($draft = $this->draft($request, $run)) instanceof RedirectResponse) {
            return $draft;
        }

        $max = $this->compensation->maxMinutes();
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.$max],
            'unit' => ['required', Rule::in(array_keys(SubscriberLifecycleController::UNITS))],
            'compensation_note' => ['required', 'string', 'max:255'],
        ], [
            'compensation_note.required' => 'Give a reason for the compensation.',
        ]);

        $minutes = (int) $data['amount'] * SubscriberLifecycleController::UNITS[$data['unit']];

        if ($minutes > $max) {
            throw ValidationException::withMessages(['amount' => "Compensation must be between 1 and {$max} minutes."]);
        }

        $eligible = $this->compensation->preview($draft['subscriber_ids'], $minutes)
            ->whereNull('problem')
            ->map(fn (array $row) => (int) $row['subscriber']->id)
            ->values()
            ->all();

        if ($eligible === []) {
            throw ValidationException::withMessages(['subscriber_ids' => 'None of the selected subscribers can be compensated.']);
        }

        $draft['preview'] = [
            'revision' => Str::random(16),
            'amount' => (int) $data['amount'],
            'unit' => $data['unit'],
            'minutes' => $minutes,
            'note' => trim($data['compensation_note']),
            'eligible' => $eligible,
        ];

        $this->store($request, $draft);

        return redirect()->route('subscribers.bulk.compensation.review', $run);
    }

    public function review(Request $request, string $run): View|RedirectResponse
    {
        if (($draft = $this->draft($request, $run)) instanceof RedirectResponse) {
            return $draft;
        }

        if ($draft['preview'] === null) {
            return redirect()->route('subscribers.bulk.compensation.edit', $run);
        }

        $eligible = $draft['preview']['eligible'];

        $rows = $this->compensation->preview($draft['subscriber_ids'], $draft['preview']['minutes'])
            ->map(function (array $row) use ($eligible): array {
                if ($row['problem'] === null && ! in_array((int) $row['subscriber']->id, $eligible, true)) {
                    $row['problem'] = 'Changed since preview';
                    $row['next'] = null;
                }

                return $row;
            });

        return view('subscribers.bulk.review', [
            'draft' => $draft,
            'preview' => $draft['preview'],
            'rows' => $rows,
            'missing' => count($draft['subscriber_ids']) - $rows->count(),
            'timezone' => $this->timezone(),
        ]);
    }

    public function apply(Request $request, string $run): RedirectResponse
    {
        if (($draft = $this->draft($request, $run)) instanceof RedirectResponse) {
            return $draft;
        }

        $preview = $draft['preview'];
        $revision = $request->input('revision');

        if ($preview === null) {
            return redirect()->route('subscribers.bulk.compensation.edit', $run);
        }

        if (! is_string($revision) || ! hash_equals($preview['revision'], $revision)) {
            return redirect()->route('subscribers.bulk.compensation.review', $run)
                ->with('error', 'This preview has changed. Review it again before applying.');
        }

        try {
            $result = $this->compensation->apply($run, $preview['eligible'], $preview['minutes'], $preview['note']);
        } catch (SubscriberActionException $e) {
            return redirect()->route('subscribers.bulk.compensation.review', $run)->with('error', $e->getMessage());
        }

        $request->session()->forget(self::SESSION);
        $back = redirect()->route('subscribers.index');

        if ($result['duplicate']) {
            return $back->with('error', 'This compensation run was already applied.');
        }

        if ($result['compensated'] === 0) {
            return $back->with('error', 'None of the selected subscribers can be compensated any more.');
        }

        $skipped = count($draft['subscriber_ids']) - $result['compensated'];
        $message = 'Compensated '.$result['compensated'].' '.Str::plural('subscriber', $result['compensated'])
            .' with '.$preview['amount'].' '.Str::plural(Str::singular($preview['unit']), $preview['amount']).'.';

        return $back->with('success', $skipped > 0 ? $message." Skipped {$skipped}." : $message);
    }

    /** @return list<int> */
    private function selection(Request $request, int $max): array
    {
        $data = $request->validate([
            'subscriber_ids' => ['required', 'array', 'min:1', 'max:'.$max],
            'subscriber_ids.*' => ['required', 'integer', 'min:1', 'max:999999999999999999'],
        ], [
            'subscriber_ids.required' => 'Select at least one subscriber.',
            'subscriber_ids.max' => "Select up to {$max} subscribers at a time.",
        ]);

        return array_values(array_unique(array_map('intval', $data['subscriber_ids'])));
    }

    private function store(Request $request, array $draft): void
    {
        $draft['expires'] = now()->addMinutes(max(1, (int) config('subscribers.bulk.preview_minutes', 30)))->getTimestamp();

        $request->session()->put(self::SESSION, $draft);
    }

    /** @return array<string, mixed>|RedirectResponse */
    private function draft(Request $request, string $run): array|RedirectResponse
    {
        if ($this->compensation->applied($run) !== null) {
            return redirect()->route('subscribers.index')->with('error', 'This compensation run was already applied.');
        }

        $draft = $request->session()->get(self::SESSION);

        if (! is_array($draft)
            || ! hash_equals((string) ($draft['run'] ?? ''), $run)
            || ($draft['account_id'] ?? null) !== $this->tenant->require()
            || ($draft['user_id'] ?? null) !== (int) $request->user()->getAuthIdentifier()
            || ($draft['expires'] ?? 0) < now()->getTimestamp()) {
            return redirect()->route('subscribers.index')->with('error', 'This compensation preview has expired. Select the subscribers again.');
        }

        return $draft;
    }

    private function timezone(): string
    {
        return $this->tenant->account()->timezone ?: config('billing.defaults.timezone');
    }
}
