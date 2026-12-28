<?php

namespace App\Http\Controllers\Packages;

use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Enums\Permission;
use App\Models\Package;
use App\Services\Packages\PackageUnits;
use App\Support\Money;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class PackageRequest extends FormRequest
{
    private const MAX_PRICE_MINOR = 1_000_000_000_000;

    private const MAX_KBPS = 100_000_000;

    private const MAX_BYTES = 1_000_000_000_000_000;

    private const MAX_DURATION = [
        'minute' => 525_600,
        'hour' => 8_760,
        'day' => 3_650,
        'week' => 520,
        'month' => 120,
        'year' => 10,
    ];

    private const BURST_SPEEDS = [
        'burst_download',
        'burst_upload',
        'burst_threshold_download',
        'burst_threshold_upload',
    ];

    private const FUP_SPEEDS = ['fup_download', 'fup_upload'];

    private const FUP_FIELDS = ['fup_limit', 'fup_limit_unit', 'fup_action', ...self::FUP_SPEEDS];

    private const MAX_GRACE_MINUTES = 60 * 24 * 90;

    /** @var array<string, mixed> */
    private array $parsed = [];

    public function authorize(): bool
    {
        $package = $this->route('package');

        if ($package instanceof Package) {
            abort_unless(in_array($package->type, PackageUnits::types(), true), 404);
        }

        return (bool) $this->user()?->can(Permission::PackagesManage->value);
    }

    protected function prepareForValidation(): void
    {
        foreach (['price', 'download', 'upload', 'data_cap', 'fup_limit', ...self::FUP_SPEEDS, ...self::BURST_SPEEDS] as $field) {
            $value = $this->input($field);

            if (is_int($value) || is_float($value)) {
                $this->merge([$field => (string) $value]);
            }
        }

        if (! $this->boolean('burst_enabled')) {
            foreach ([...self::BURST_SPEEDS, 'burst_seconds'] as $field) {
                $this->merge([$field => null]);
            }
        }

        if ($this->input('type') !== PackageType::Pppoe->value && $this->hasGraceInput()) {
            $this->merge(['grace' => null, 'grace_unit' => null]);
        }

        if ($this->hasFairUseInput()) {
            $cleared = match (true) {
                ! $this->boolean('fup_enabled') => self::FUP_FIELDS,
                $this->input('fup_action') === Package::FUP_BLOCK => self::FUP_SPEEDS,
                default => [],
            };

            foreach ($cleared as $field) {
                $this->merge([$field => null]);
            }
        }
    }

    private function hasGraceInput(): bool
    {
        return $this->exists('grace');
    }

    private function hasFairUseInput(): bool
    {
        return $this->exists('fup_enabled');
    }

    public function rules(): array
    {
        $accountId = app(TenantContext::class)->require();
        $burst = $this->boolean('burst_enabled');
        $bundle = $this->input('type') === PackageType::DataBundle->value;

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'type' => ['required', 'string', Rule::in(array_map(fn (PackageType $type) => $type->value, PackageUnits::types()))],
            'status' => ['required', 'string', Rule::enum(PackageStatus::class)],
            'price' => ['required', 'string', 'max:24'],
            'duration_value' => ['required', 'integer', 'min:1', 'max:1000000'],
            'duration_unit' => ['required', 'string', Rule::enum(DurationUnit::class)],
            'speed_unit' => ['required', 'string', Rule::in(array_keys(PackageUnits::SPEEDS))],
            'download' => ['required', 'string', 'max:24'],
            'upload' => ['required', 'string', 'max:24'],
            'burst_enabled' => ['nullable', 'boolean'],
            'burst_seconds' => [$burst ? 'required' : 'nullable', 'integer', 'min:1', 'max:86400'],
            'data_cap' => [$bundle ? 'required' : 'nullable', 'string', 'max:32'],
            'data_cap_unit' => ['required_with:data_cap', 'nullable', 'string', Rule::in(array_keys(PackageUnits::DATA))],
            'device_limit' => ['required', 'integer', 'min:1', 'max:1000'],
            'router_ids' => ['nullable', 'array', 'max:500'],
            'router_ids.*' => [
                'bail',
                'integer',
                'min:1',
                'max:'.PHP_INT_MAX,
                'distinct',
                Rule::exists('mikrotik_devices', 'id')->where('account_id', $accountId),
            ],
        ];

        foreach (self::BURST_SPEEDS as $field) {
            $rules[$field] = [$burst ? 'required' : 'nullable', 'string', 'max:24'];
        }

        if ($this->hasGraceInput()) {
            $rules['grace'] = ['nullable', 'integer', 'min:0', 'max:'.self::MAX_GRACE_MINUTES];
            $rules['grace_unit'] = ['required_with:grace', 'nullable', 'string', Rule::in(array_keys(PackageUnits::GRACE))];
        }

        if ($this->hasFairUseInput()) {
            $fup = $this->boolean('fup_enabled') ? 'required' : 'nullable';
            $throttle = $this->boolean('fup_enabled') && $this->input('fup_action') === Package::FUP_THROTTLE ? 'required' : 'nullable';

            $rules['fup_enabled'] = ['nullable', 'boolean'];
            $rules['fup_limit'] = [$fup, 'string', 'max:32'];
            $rules['fup_limit_unit'] = [$fup, 'string', Rule::in(array_keys(PackageUnits::DATA))];
            $rules['fup_action'] = [$fup, 'string', Rule::in(array_keys(PackageUnits::FAIR_USE_ACTIONS))];

            foreach (self::FUP_SPEEDS as $field) {
                $rules[$field] = [$throttle, 'string', 'max:24'];
            }
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'duration_value' => 'duration',
            'duration_unit' => 'duration unit',
            'download' => 'download speed',
            'upload' => 'upload speed',
            'burst_download' => 'burst download speed',
            'burst_upload' => 'burst upload speed',
            'burst_threshold_download' => 'download burst threshold',
            'burst_threshold_upload' => 'upload burst threshold',
            'burst_seconds' => 'burst time',
            'data_cap' => 'data cap',
            'grace' => 'grace period',
            'grace_unit' => 'grace unit',
            'fup_limit' => 'fair-use limit',
            'fup_limit_unit' => 'fair-use unit',
            'fup_action' => 'fair-use action',
            'fup_download' => 'fair-use download speed',
            'fup_upload' => 'fair-use upload speed',
            'router_ids' => 'routers',
            'router_ids.*' => 'router',
        ];
    }

    public function messages(): array
    {
        return [
            'data_cap.required' => 'A data bundle needs a data cap.',
            'router_ids.*.exists' => 'Choose routers that belong to this workspace.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();
            $currency = app(TenantContext::class)->account()->currency;

            if (! $errors->has('price')) {
                try {
                    $price = Money::fromDecimal($this->input('price'), $currency);

                    if ($price->minor < 0) {
                        $errors->add('price', 'The price cannot be negative.');
                    } elseif ($price->minor > self::MAX_PRICE_MINOR) {
                        $errors->add('price', 'The price is too large.');
                    }

                    $this->parsed['price_minor'] = $price->minor;
                    $this->parsed['currency'] = $price->currency;
                } catch (InvalidArgumentException $e) {
                    $errors->add('price', str_starts_with($e->getMessage(), 'Invalid amount')
                        ? 'Enter the price as a number, such as '.(Money::exponentFor($currency) > 0 ? '1500.50' : '1500').'.'
                        : $e->getMessage());
                }
            }

            if (! $errors->has('duration_value') && ! $errors->has('duration_unit')) {
                $max = self::MAX_DURATION[$this->input('duration_unit')];

                if ((int) $this->input('duration_value') > $max) {
                    $errors->add('duration_value', 'The duration can be at most '.number_format($max).' '.$this->input('duration_unit').'s.');
                }
            }

            if (! $errors->has('speed_unit')) {
                $fields = $this->boolean('burst_enabled') ? ['download', 'upload', ...self::BURST_SPEEDS] : ['download', 'upload'];

                foreach ($fields as $field) {
                    if ($errors->has($field)) {
                        continue;
                    }

                    $kbps = $this->parseUnit($validator, $field, $this->input('speed_unit'), PackageUnits::SPEEDS, self::MAX_KBPS);

                    if ($kbps !== null) {
                        $this->parsed[$field.'_kbps'] = $kbps;
                    }
                }

                if ($this->boolean('burst_enabled')) {
                    foreach (['download', 'upload'] as $direction) {
                        $base = $this->parsed[$direction.'_kbps'] ?? null;
                        $limit = $this->parsed['burst_'.$direction.'_kbps'] ?? null;
                        $threshold = $this->parsed['burst_threshold_'.$direction.'_kbps'] ?? null;

                        if ($base !== null && $limit !== null && $limit <= $base) {
                            $errors->add('burst_'.$direction, "The burst {$direction} speed must be higher than the {$direction} speed.");
                        }

                        if ($base !== null && $threshold !== null && $threshold > $base) {
                            $errors->add('burst_threshold_'.$direction, "The {$direction} burst threshold cannot be higher than the {$direction} speed.");
                        }
                    }
                }
            }

            $this->parsed['data_cap_bytes'] = null;

            if ($this->filled('data_cap') && ! $errors->has('data_cap') && ! $errors->has('data_cap_unit')) {
                $this->parsed['data_cap_bytes'] = $this->parseUnit($validator, 'data_cap', $this->input('data_cap_unit'), PackageUnits::DATA, self::MAX_BYTES);
            }

            $this->parseGrace($validator);
            $this->parseFairUse($validator);

            $package = $this->route('package');

            if ($package instanceof Package && ! $errors->has('type') && $package->type->value !== $this->input('type') && $package->subscribers()->exists()) {
                $errors->add('type', 'The type cannot change while subscribers use this package.');
            }
        }];
    }

    /** @return array<string, mixed> */
    public function packageAttributes(): array
    {
        $data = $this->validated();
        $burst = $this->boolean('burst_enabled');

        $attributes = [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'type' => $data['type'],
            'status' => $data['status'],
            'price_minor' => $this->parsed['price_minor'],
            'currency' => $this->parsed['currency'],
            'duration_value' => (int) $data['duration_value'],
            'duration_unit' => $data['duration_unit'],
            'download_kbps' => $this->parsed['download_kbps'],
            'upload_kbps' => $this->parsed['upload_kbps'],
            'burst_seconds' => $burst ? (int) $data['burst_seconds'] : null,
            'data_cap_bytes' => $this->parsed['data_cap_bytes'],
            'device_limit' => (int) $data['device_limit'],
        ];

        foreach (self::BURST_SPEEDS as $field) {
            $attributes[$field.'_kbps'] = $burst ? $this->parsed[$field.'_kbps'] : null;
        }

        if ($this->hasGraceInput()) {
            $attributes['grace_minutes'] = $this->parsed['grace_minutes'];
        }

        if ($this->hasFairUseInput()) {
            $fup = $this->boolean('fup_enabled');
            $throttle = $fup && $data['fup_action'] === Package::FUP_THROTTLE;

            $attributes += [
                'fup_limit_bytes' => $fup ? $this->parsed['fup_limit_bytes'] : null,
                'fup_action' => $fup ? $data['fup_action'] : null,
                'fup_period' => $fup ? Package::FUP_CYCLE : null,
                'fup_download_kbps' => $throttle ? $this->parsed['fup_download_kbps'] : null,
                'fup_upload_kbps' => $throttle ? $this->parsed['fup_upload_kbps'] : null,
            ];
        }

        return $attributes;
    }

    private function parseGrace(Validator $validator): void
    {
        $errors = $validator->errors();
        $this->parsed['grace_minutes'] = 0;

        if (! $this->hasGraceInput() || ! $this->filled('grace') || $errors->has('grace') || $errors->has('grace_unit')) {
            return;
        }

        $minutes = (int) $this->input('grace') * PackageUnits::GRACE[$this->input('grace_unit')]['factor'];

        if ($minutes > self::MAX_GRACE_MINUTES) {
            $errors->add('grace', 'The grace period can be at most '.PackageUnits::grace(self::MAX_GRACE_MINUTES).'.');

            return;
        }

        $this->parsed['grace_minutes'] = $minutes;
    }

    private function parseFairUse(Validator $validator): void
    {
        if (! $this->hasFairUseInput() || ! $this->boolean('fup_enabled')) {
            return;
        }

        $errors = $validator->errors();

        if (! $errors->has('fup_limit') && ! $errors->has('fup_limit_unit')) {
            $limit = $this->parseUnit($validator, 'fup_limit', $this->input('fup_limit_unit'), PackageUnits::DATA, self::MAX_BYTES);
            $cap = $this->parsed['data_cap_bytes'];

            if ($limit !== null && $cap !== null && $limit >= $cap) {
                $errors->add('fup_limit', 'The fair-use limit must be lower than the data cap.');
            }

            $this->parsed['fup_limit_bytes'] = $limit;
        }

        if ($this->input('fup_action') !== Package::FUP_THROTTLE || $errors->has('speed_unit')) {
            return;
        }

        foreach (['download', 'upload'] as $direction) {
            $field = 'fup_'.$direction;

            if ($errors->has($field)) {
                continue;
            }

            $kbps = $this->parseUnit($validator, $field, $this->input('speed_unit'), PackageUnits::SPEEDS, self::MAX_KBPS);
            $base = $this->parsed[$direction.'_kbps'] ?? null;

            if ($kbps !== null && $base !== null && $kbps >= $base) {
                $errors->add($field, "The fair-use {$direction} speed must be lower than the {$direction} speed.");
            }

            $this->parsed[$field.'_kbps'] = $kbps;
        }
    }

    /** @return list<int> */
    public function routerIds(): array
    {
        return array_values(array_map('intval', $this->validated('router_ids') ?? []));
    }

    private function parseUnit(Validator $validator, string $field, string $unit, array $units, int $max): ?int
    {
        try {
            $value = PackageUnits::parse($this->input($field), $unit, $units);
        } catch (InvalidArgumentException $e) {
            $validator->errors()->add($field, $e->getMessage());

            return null;
        }

        if ($value < 1 || $value > $max) {
            $validator->errors()->add($field, $value < 1 ? 'Enter an amount above zero.' : 'This number is too large.');

            return null;
        }

        return $value;
    }
}
