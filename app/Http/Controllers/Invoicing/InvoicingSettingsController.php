<?php

namespace App\Http\Controllers\Invoicing;

use App\Http\Controllers\Controller;
use App\Services\Invoicing\InvoicingSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InvoicingSettingsController extends Controller
{
    public function __construct(private readonly InvoicingSettings $settings) {}

    public function edit(): View
    {
        $values = $this->settings->for($this->settings->account());

        return view('invoicing.settings', [
            'values' => $values,
            'taxRate' => InvoicingSettings::percent($values['tax_rate_bps']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'prefix' => ['required', 'string', 'regex:'.InvoicingSettings::PREFIX_PATTERN],
            'tax_rate' => ['required', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/D'],
            'due_days' => ['required', 'integer', 'min:0', 'max:'.config('invoicing.max_due_days')],
            'recurring_enabled' => ['sometimes', 'boolean'],
            'recurring_lead_days' => ['required', 'integer', 'min:1', 'max:'.config('invoicing.max_lead_days')],
        ], [
            'prefix.regex' => 'Use up to 12 letters, digits, dashes, slashes or underscores.',
            'tax_rate.regex' => 'Enter a percentage with at most two decimal places.',
        ]);

        [$whole, $fraction] = array_pad(explode('.', $data['tax_rate']), 2, '');
        $basisPoints = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        if ($basisPoints > 10000) {
            throw ValidationException::withMessages(['tax_rate' => 'The tax rate cannot be more than 100%.']);
        }

        $this->settings->save([
            'prefix' => $data['prefix'],
            'tax_rate_bps' => $basisPoints,
            'due_days' => (int) $data['due_days'],
            'recurring_enabled' => $request->boolean('recurring_enabled'),
            'recurring_lead_days' => (int) $data['recurring_lead_days'],
        ]);

        return redirect()->route('invoices.settings.edit')->with('success', 'Invoice settings saved.');
    }
}
