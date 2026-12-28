<?php

namespace App\Http\Controllers\Developer;

use App\Http\Controllers\Controller;
use App\Models\Webhook;
use App\Services\Developer\OneTimeSecret;
use App\Services\Developer\WebhookEvents;
use App\Services\Developer\Webhooks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WebhookController extends Controller
{
    public function __construct(private readonly Webhooks $webhooks) {}

    public function create(Request $request): View
    {
        DeveloperController::account($request);

        return view('developer.webhooks.form', [
            'webhook' => new Webhook(['events' => WebhookEvents::names()]),
            'events' => WebhookEvents::ALL,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        DeveloperController::account($request);
        $validated = $this->validated($request);

        [$webhook, $secret] = $this->webhooks->create($validated['name'], $validated['url'], $validated['events']);

        return OneTimeSecret::flash(
            redirect()->route('developer.webhooks.show', $webhook)->with('success', "Webhook {$webhook->name} created."),
            'webhook',
            (int) $webhook->id,
            $secret,
        );
    }

    public function show(Request $request, Webhook $webhook): Response
    {
        $account = DeveloperController::account($request);
        $secret = OneTimeSecret::pull($request, 'webhook', (int) $webhook->id);

        return OneTimeSecret::protect(response()->view('developer.webhooks.show', [
            'webhook' => $webhook,
            'secret' => $secret,
            'deliveries' => $webhook->deliveries()
                ->orderByDesc('id')
                ->paginate(max(1, (int) config('developer.webhooks.recent_deliveries'))),
            'timezone' => DeveloperController::timezone($account),
        ]), $secret);
    }

    public function edit(Request $request, Webhook $webhook): View
    {
        DeveloperController::account($request);

        return view('developer.webhooks.form', [
            'webhook' => $webhook,
            'events' => WebhookEvents::ALL,
        ]);
    }

    public function update(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $validated = $this->validated($request);

        $this->webhooks->update($webhook, $validated['name'], $validated['url'], $validated['events']);

        return redirect()->route('developer.webhooks.show', $webhook)->with('success', 'Webhook saved.');
    }

    public function pause(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $this->webhooks->setActive($webhook, false);

        return redirect()->route('developer.webhooks.show', $webhook)->with('success', 'Webhook paused. No events are sent until you resume it.');
    }

    public function resume(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $this->webhooks->setActive($webhook, true);

        return redirect()->route('developer.webhooks.show', $webhook)->with('success', 'Webhook resumed.');
    }

    public function rotate(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $secret = $this->webhooks->rotateSecret($webhook);

        return OneTimeSecret::flash(
            redirect()->route('developer.webhooks.show', $webhook)->with('success', 'Signing secret replaced. Update your receiver with the new secret.'),
            'webhook',
            (int) $webhook->id,
            $secret,
        );
    }

    public function test(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $this->webhooks->sendTest($webhook);

        return redirect()->route('developer.webhooks.show', $webhook)->with('success', 'Test event queued.');
    }

    public function destroy(Request $request, Webhook $webhook): RedirectResponse
    {
        DeveloperController::account($request);
        $name = $webhook->name;
        $this->webhooks->delete($webhook);

        return redirect()->route('developer.index')->with('success', "Webhook {$name} deleted.");
    }

    /** @return array{name: string, url: string, events: list<string>} */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:2048'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(WebhookEvents::names())],
        ], [
            'events.required' => 'Choose at least one event.',
        ]);

        return [
            'name' => trim($validated['name']),
            'url' => trim($validated['url']),
            'events' => array_values($validated['events']),
        ];
    }
}
