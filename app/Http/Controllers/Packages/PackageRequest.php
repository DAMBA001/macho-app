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
        foreach (['price', 'download', 'upload', 'data_cap', ...self::BURST_SPEEDS] as $field) {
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

        return $attributes;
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
