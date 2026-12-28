<?php

namespace App\Http\Controllers\Developer;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Services\Developer\ApiAbilities;
use App\Services\Developer\ApiTokens;
use App\Services\Developer\OneTimeSecret;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ApiTokenController extends Controller
{
    public function __construct(private readonly ApiTokens $tokens) {}

    public function create(Request $request): View
    {
        $timezone = DeveloperController::timezone(DeveloperController::account($request));

        return view('developer.tokens.create', [
            'abilities' => ApiAbilities::availableTo($request->user()),
            'timezone' => $timezone,
            'today' => now($timezone)->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $timezone = DeveloperController::timezone(DeveloperController::account($request));
        $today = now($timezone)->toDateString();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in(array_keys(ApiAbilities::availableTo($request->user())))],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before:2100-01-01'],
        ], [
            'abilities.required' => 'Choose at least one ability.',
            'expires_on.after_or_equal' => 'Choose today or a later date.',
        ]);

        $expiresAt = filled($validated['expires_on'] ?? null)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['expires_on'], $timezone)->endOfDay()->startOfSecond()->utc()
            : null;

        [$token, $plain] = $this->tokens->create($request->user(), trim($validated['name']), array_values($validated['abilities']), $expiresAt);

        return OneTimeSecret::flash(
            redirect()->route('developer.index')->with('success', "API token {$token->name} created."),
            'token',
            (int) $token->id,
            $plain,
        );
    }

    public function destroy(Request $request, ApiToken $apiToken): RedirectResponse
    {
        DeveloperController::account($request);

        $message = $this->tokens->revoke($apiToken)
            ? "API token {$apiToken->name} revoked."
            : "API token {$apiToken->name} was already revoked.";

        return redirect()->route('developer.index')->with('success', $message);
    }
}
