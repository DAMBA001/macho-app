<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\PortalContext;
use App\Services\Portal\PortalInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

abstract class PortalController extends Controller
{
    protected function portal(Request $request): PortalContext
    {
        return PortalContext::of($request);
    }

    /**
     * Validate the named fields, or return a redirect back with the errors.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>|RedirectResponse
     */
    protected function validated(Request $request, string $back, array $rules, array $messages = []): array|RedirectResponse
    {
        $fields = array_keys($rules);
        $validator = Validator::make(PortalInput::only($request, $fields), $rules, $messages);

        if ($validator->fails()) {
            return $this->failed($request, $back, $validator->errors()->toArray(), $fields);
        }

        return $validator->validated();
    }

    /**
     * @param  array<string, string|list<string>>  $errors
     * @param  list<string>  $keep
     */
    protected function failed(Request $request, string $back, array $errors, array $keep = []): RedirectResponse
    {
        $input = [];

        foreach ($keep as $field) {
            if (in_array($field, ['password', 'code', 'submission_token'], true)) {
                continue;
            }

            $value = PortalInput::clean($request->input($field));

            if ($value !== null) {
                $input[$field] = mb_substr($value, 0, 5000);
            }
        }

        return redirect()->to($back)->withErrors($errors)->withInput($input);
    }

    protected function firstError(ValidationException $e, string $fallback): string
    {
        $message = collect($e->errors())->flatten()->first();

        return is_string($message) && $message !== '' ? $message : $fallback;
    }

    /** @param  array<string, mixed>  $parameters */
    protected function to(PortalContext $portal, string $name, array $parameters = []): RedirectResponse
    {
        return redirect()->to($portal->url($name, $parameters));
    }
}
