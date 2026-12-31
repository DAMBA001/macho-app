<?php

namespace App\Services\Support;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Enums\LeadStage;
use App\Enums\SubscriberType;
use App\Models\Account;
use App\Models\Lead;
use App\Models\Subscriber;
use App\Services\Subscribers\PhoneNumber;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class LeadManager
{
    public const FIELDS = ['name', 'phone', 'email', 'address', 'source', 'stage', 'assigned_to', 'package_id', 'next_action', 'next_action_at', 'notes'];

    private const CONVERSION_FIELDS = ['type', 'package_id', 'mikrotik_device_id', 'username', 'mac_address', 'static_ip'];

    public function __construct(
        private readonly SupportWorkspace $workspace,
        private readonly AuditLogger $audit,
        private readonly SubscriberService $subscribers,
        private readonly PhoneNumber $phones,
    ) {}

    /** @return list<LeadStage> */
    public static function pipelineStages(): array
    {
        return array_values(array_filter(LeadStage::cases(), fn (LeadStage $stage) => $stage !== LeadStage::Converted));
    }

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Lead
    {
        $account = $this->workspace->account();
        $data = $this->prepare($attributes, $account, null);

        return DB::transaction(function () use ($account, $data) {
            $lead = new Lead($data);
            $lead->account_id = $account->id;
            $lead->save();

            $this->audit->record('lead.created', $lead, [], $this->workspace->snapshot($lead, ['name', 'phone', 'stage', 'source', 'assigned_to', 'package_id']));

            return $lead;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(Lead $lead, array $attributes): Lead
    {
        return $this->locked($lead, function (Lead $locked, Account $account) use ($attributes) {
            $locked->fill($this->prepare($attributes, $account, $locked));
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return $locked;
            }

            $old = $this->workspace->snapshot($locked, $changed, original: true);
            $locked->save();

            $this->audit->record('lead.updated', $locked, $old, $this->workspace->snapshot($locked, $changed));

            return $locked;
        });
    }

    /**
     * Create a subscriber from the lead. A lead converts only once.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function convert(Lead $lead, array $attributes): Subscriber
    {
        $account = $this->workspace->account();
        $data = $this->workspace->normalize(Arr::only($attributes, self::CONVERSION_FIELDS));

        Validator::make($data, [
            'type' => ['required', Rule::enum(SubscriberType::class)],
            'package_id' => ['required', 'integer', 'min:1'],
            'mikrotik_device_id' => [...$this->workspace->idRules(), Rule::exists('mikrotik_devices', 'id')->where('account_id', $account->id)],
            'username' => ['nullable', 'string', 'max:128'],
            'mac_address' => ['nullable', 'string', 'max:32'],
            'static_ip' => ['nullable', 'string', 'max:45'],
        ])->validate();

        $type = SubscriberType::from($data['type']);
        $package = $this->workspace->package($account, $data['package_id']);

        if (! $package->supports($type)) {
            throw ValidationException::withMessages(['package_id' => 'This package does not support the selected subscriber type.']);
        }

        return $this->locked($lead, function (Lead $locked) use ($data, $type, $package) {
            $this->assertOpen($locked);

            $subscriber = $this->subscribers->create([
                'type' => $type->value,
                'name' => $locked->name,
                'phone' => $locked->phone,
                'email' => $locked->email,
                'address' => $locked->address,
                'package_id' => $package->id,
                'mikrotik_device_id' => $data['mikrotik_device_id'] ?? null,
                'username' => $data['username'] ?? null,
                'mac_address' => $type === SubscriberType::Binding ? ($data['mac_address'] ?? null) : null,
                'static_ip' => $type === SubscriberType::Hotspot ? null : ($data['static_ip'] ?? null),
            ]);

            $this->markConverted($locked, $subscriber, 'lead.converted', (int) $package->id);

            return $subscriber;
        });
    }

    public function link(Lead $lead, Subscriber $subscriber): Lead
    {
        return $this->locked($lead, function (Lead $locked, Account $account) use ($subscriber) {
            $this->assertOpen($locked);

            $subscriber = $this->workspace->subscriber($account, $subscriber->getKey());

            $this->markConverted($locked, $subscriber, 'lead.linked', $subscriber->package_id === null ? null : (int) $subscriber->package_id);

            return $locked;
        });
    }

    private function assertOpen(Lead $lead): void
    {
        if ($lead->isConverted()) {
            throw ValidationException::withMessages(['lead' => 'This lead has already been converted.']);
        }
    }

    private function markConverted(Lead $lead, Subscriber $subscriber, string $action, ?int $packageId): void
    {
        $fields = ['stage', 'subscriber_id', 'package_id', 'converted_at'];
        $old = $this->workspace->snapshot($lead, $fields);

        $lead->forceFill([
            'stage' => LeadStage::Converted,
            'subscriber_id' => $subscriber->id,
            'package_id' => $packageId ?? $lead->package_id,
            'converted_at' => $this->workspace->now(),
        ])->save();

        $this->audit->record($action, $lead, $old, $this->workspace->snapshot($lead, $fields), [
            'subscriber_id' => $subscriber->id,
            'account_number' => $subscriber->account_number,
        ]);
    }

    /** @return array<string, mixed> */
    private function prepare(array $attributes, Account $account, ?Lead $current): array
    {
        $data = $this->workspace->normalize(Arr::only($attributes, self::FIELDS));
        $required = $current === null ? 'required' : 'sometimes';

        $stages = array_map(fn (LeadStage $stage) => $stage->value, self::pipelineStages());

        if ($current?->isConverted()) {
            $stages = [LeadStage::Converted->value];
        }

        Validator::make($data, [
            'name' => [$required, 'required', 'string', 'max:255'],
            'phone' => [$required, 'required', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:48'],
            'stage' => ['sometimes', 'required', Rule::in($stages)],
            'assigned_to' => $this->workspace->idRules(),
            'package_id' => $this->workspace->idRules(),
            'next_action' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:'.config('support.max_text')],
        ], [
            'stage.in' => $current?->isConverted()
                ? 'A converted lead stays converted.'
                : 'Choose a pipeline stage. Convert or link the lead to mark it converted.',
        ], [
            'assigned_to' => 'owner',
        ])->validate();

        if (isset($data['phone'])) {
            try {
                $data['phone'] = $this->phones->toE164($data['phone'], $account->country_code);
            } catch (InvalidArgumentException $e) {
                $code = config('subscribers.calling_codes.'.strtoupper((string) $account->country_code));

                throw ValidationException::withMessages(['phone' => $code === null ? $e->getMessage() : "Enter a valid local phone number or an international number such as one starting with +{$code}."]);
            }
        }

        if (array_key_exists('assigned_to', $data)) {
            $data['assigned_to'] = $this->workspace->assignee($account, $data['assigned_to'], $current?->assigned_to === null ? null : (int) $current->assigned_to);
        }

        if (array_key_exists('package_id', $data)) {
            $data['package_id'] = $this->workspace->package($account, $data['package_id'], $current?->package_id === null ? null : (int) $current->package_id)?->id;
        }

        if (array_key_exists('next_action_at', $data)) {
            $data['next_action_at'] = $this->workspace->date('next_action_at', $data['next_action_at']);
        }

        return $data;
    }

    private function locked(Lead $lead, Closure $callback): mixed
    {
        $account = $this->workspace->account();

        if (! $lead->exists || (int) $lead->account_id !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel(Lead::class, [$lead->getKey()]);
        }

        return DB::transaction(function () use ($lead, $account, $callback) {
            $locked = Lead::query()->where('account_id', $account->id)->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();

            return $callback($locked, $account);
        });
    }
}
