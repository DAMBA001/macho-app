<?php

namespace App\Http\Controllers\Subscribers;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberActionException;
use App\Services\Subscribers\SubscriberDiscount;
use App\Services\Subscribers\SubscriberStatement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubscriberBillingController extends Controller
{
    public function __construct(
        private readonly SubscriberDiscount $discounts,
        private readonly SubscriberStatement $statements,
    ) {}

    public function discount(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $data = $request->validateWithBag('discount', [
            'discount_type' => ['required', 'string', Rule::in([SubscriberDiscount::PERCENT, SubscriberDiscount::FIXED])],
            'discount_amount' => ['required', 'string', 'max:24'],
            'discount_ends_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ], [], [
            'discount_type' => 'discount type',
            'discount_amount' => 'discount',
            'discount_ends_on' => 'end date',
        ]);

        try {
            $this->discounts->set($subscriber, $data['discount_type'], $data['discount_amount'], $data['discount_ends_on'] ?? null);
        } catch (SubscriberActionException $e) {
            return redirect()->route('subscribers.show', $subscriber)->with('error', $e->getMessage());
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[match ($field) {
                    'discount_value' => 'discount_amount',
                    'discount_ends_at' => 'discount_ends_on',
                    default => $field,
                }] = $messages;
            }

            throw ValidationException::withMessages($errors)->errorBag('discount');
        }

        return redirect()->route('subscribers.show', $subscriber)->with('success', 'Discount saved.');
    }

    public function removeDiscount(Subscriber $subscriber): RedirectResponse
    {
        try {
            $this->discounts->clear($subscriber);
        } catch (SubscriberActionException $e) {
            return redirect()->route('subscribers.show', $subscriber)->with('error', $e->getMessage());
        } catch (ValidationException $e) {
            return redirect()->route('subscribers.show', $subscriber)->with('error', $e->getMessage());
        }

        return redirect()->route('subscribers.show', $subscriber)->with('success', 'Discount removed.');
    }

    public function statement(Request $request, Subscriber $subscriber): Response|RedirectResponse
    {
        try {
            $data = $request->validate([
                'from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
                'to' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            ], [], ['from' => 'start date', 'to' => 'end date']);

            return $this->statements->pdf($subscriber, $data['from'], $data['to'], $request->user()->can(Permission::RevenueView->value));
        } catch (ValidationException $e) {
            return redirect()->route('subscribers.show', $subscriber)
                ->withErrors($e->errors(), 'statement')
                ->withInput(array_filter($request->only(['from', 'to']), 'is_string'));
        }
    }
}
