<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use App\Services\Workspace\WorkspaceSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WorkspaceSettingsController extends Controller
{
    public function __construct(private readonly WorkspaceSettings $settings) {}

    public function edit(Request $request): View
    {
        abort_if($request->user()->account_id === null, 404);

        $account = $this->settings->account();

        return view('workspace.settings', [
            'account' => $account,
            'currencies' => $this->settings->currencies($account),
            'timezones' => $this->settings->timezones($account),
            'currencyLocked' => $this->settings->currencyLocked($account),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_if($request->user()->account_id === null, 404);

        $account = $this->settings->account();
        $logo = config('workspace.logo');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logo' => [
                'nullable',
                'file',
                'max:'.$logo['max_kilobytes'],
                function (string $attribute, mixed $value, Closure $fail) use ($logo): void {
                    if ($value instanceof UploadedFile && $value->isValid() && $this->settings->logoExtension($value) === null) {
                        $fail("The logo must be a PNG, JPEG or WebP image, at most {$logo['max_dimension']} pixels wide or tall.");
                    }
                },
            ],
            'remove_logo' => ['nullable', 'boolean'],
            'brand_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'support_phone' => [
                'nullable',
                'string',
                'max:32',
                function (string $attribute, mixed $value, Closure $fail) use ($account): void {
                    if (is_string($value) && $this->settings->normalizePhone($value, $account) === null) {
                        $fail('Enter a valid phone number, such as +256700000000.');
                    }
                },
            ],
            'support_email' => ['nullable', 'string', 'email', 'max:255'],
            'terms' => ['nullable', 'string', 'max:'.config('workspace.terms_max_length')],
            'timezone' => ['required', 'string', Rule::in($this->settings->timezones($account))],
            'currency' => ['sometimes', 'required', 'string', Rule::in($this->settings->currencies($account))],
        ], [
            'brand_color.regex' => 'Choose a colour in the format #rrggbb.',
        ]);

        if (isset($data['brand_color'])) {
            $data['brand_color'] = strtolower($data['brand_color']);
        }

        if (isset($data['support_phone'])) {
            $data['support_phone'] = $this->settings->normalizePhone($data['support_phone'], $account);
        }

        if (isset($data['support_email'])) {
            $data['support_email'] = strtolower($data['support_email']);
        }

        $this->settings->update($data, $request->file('logo'), $request->boolean('remove_logo'));

        return redirect()->route('workspace.settings')->with('status', 'Workspace settings saved.');
    }
}
