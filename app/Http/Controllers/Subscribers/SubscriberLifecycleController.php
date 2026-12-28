<?php

namespace App\Http\Controllers\Subscribers;

use App\Contracts\SubscriberService;
use App\Enums\RouterOperationStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Subscribers\BindingManager;
use App\Services\Subscribers\SubscriberActionException;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubscriberLifecycleController extends Controller
{
    public const UNITS = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    public function __construct(
        private readonly SubscriberService $subscribers,
        private readonly BindingManager $bindings,
        private readonly TenantContext $tenant,
    ) {}

    public function pause(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $data = $request->validateWithBag('pause', [
            'indefinite' => ['sometimes', 'boolean'],
            'paused_until' => ['exclude_if:indefinite,1', 'required', 'date_format:Y-m-d\TH:i', 'before:2100-01-01'],
        ], [
            'paused_until.required' => 'Choose when the pause ends.',
        ]);

        $timezone = $this->tenant->account()->timezone ?: config('billing.defaults.timezone');
        $until = $request->boolean('indefinite')
            ? null
            : CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['paused_until'], $timezone);

        return $this->perform($subscriber, fn () => $this->subscribers->pause($subscriber, $until), 'Subscriber paused.', 'pause');
    }

    public function resume(Subscriber $subscriber): RedirectResponse
    {
        return $this->perform($subscriber, fn () => $this->subscribers->resume($subscriber), 'Subscriber resumed.');
    }

    public function block(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $data = $request->validateWithBag('block', [
            'block_reason' => ['required', 'string', 'max:255'],
        ], [
            'block_reason.required' => 'Give a reason for blocking this subscriber.',
        ]);

        return $this->perform($subscriber, fn () => $this->subscribers->block($subscriber, $data['block_reason']), 'Subscriber blocked.', 'block');
    }

    public function unblock(Subscriber $subscriber): RedirectResponse
    {
        return $this->perform($subscriber, fn () => $this->subscribers->unblock($subscriber), 'Subscriber unblocked.');
    }

    public function compensate(Request $request, Subscriber $subscriber): RedirectResponse
    {
        $data = $request->validateWithBag('compensate', [
            'amount' => ['required', 'integer', 'min:1', 'max:'.(int) config('subscribers.max_compensation_minutes')],
            'unit' => ['required', Rule::in(array_keys(self::UNITS))],
            'compensation_note' => ['required', 'string', 'max:255'],
        ], [
            'compensation_note.required' => 'Give a reason for the compensation.',
        ]);

        $minutes = (int) $data['amount'] * self::UNITS[$data['unit']];

        return $this->perform(
            $subscriber,
            fn () => $this->subscribers->compensate($subscriber, $minutes, $data['compensation_note']),
            'Compensation added.',
            'compensate',
            ['minutes' => 'amount', 'note' => 'compensation_note'],
        );
    }

    public function syncBinding(Subscriber $subscriber): RedirectResponse
    {
        return $this->perform($subscriber, function () use ($subscriber) {
            if ($subscriber->type !== SubscriberType::Binding || $subscriber->mikrotik_device_id === null) {
                throw new SubscriberActionException('Only a binding subscriber with a router can be synced.');
            }

            if (! $this->bindings->isManaged($this->bindings->connection((int) $subscriber->mikrotik_device_id))) {
                throw new SubscriberActionException('Bindings need a router with a managed connection.');
            }

            $busy = $this->bindings->recent($subscriber)->contains(
                fn ($operation) => in_array($operation->status, [RouterOperationStatus::Queued, RouterOperationStatus::Running], true),
            );

            if ($busy) {
                throw new SubscriberActionException('A binding update is already in progress.');
            }

            $this->bindings->syncLocked((int) $subscriber->id, force: true);
        }, 'Binding update queued.');
    }

    public function destroy(Subscriber $subscriber): RedirectResponse
    {
        $this->subscribers->delete($subscriber);

        return redirect()->route('subscribers.index')
            ->with('success', "Subscriber {$subscriber->account_number} deleted. Its payment history is kept.");
    }

    private function perform(Subscriber $subscriber, Closure $action, string $message, string $bag = 'default', array $fields = []): RedirectResponse
    {
        try {
            $action();
        } catch (SubscriberActionException $e) {
            return redirect()->route('subscribers.show', $subscriber)->with('error', $e->getMessage());
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[$fields[$field] ?? $field] = $messages;
            }

            throw ValidationException::withMessages($errors)->errorBag($bag);
        }

        return redirect()->route('subscribers.show', $subscriber)->with('success', $message);
    }
}
