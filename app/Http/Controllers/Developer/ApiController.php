<?php

namespace App\Http\Controllers\Developer;

use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Developer\AuthenticateApiToken;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Developer\ApiRecords;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class ApiController extends Controller
{
    public function subscribers(Request $request): JsonResponse
    {
        $accountId = $this->accountId($request);

        $filters = $request->validate($this->pageRules() + [
            'type' => ['nullable', Rule::enum(SubscriberType::class)],
            'status' => ['nullable', Rule::enum(SubscriberStatus::class)],
            'package_id' => $this->related('packages', $accountId),
            'router_id' => $this->related('mikrotik_devices', $accountId),
            'account_number' => ['nullable', 'string', 'max:32'],
            'username' => ['nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:32'],
        ]);

        $query = $this->scoped(Subscriber::class, $accountId);
        $this->match($query, $filters, [
            'type' => 'type',
            'status' => 'status',
            'package_id' => 'package_id',
            'router_id' => 'mikrotik_device_id',
            'account_number' => 'account_number',
            'username' => 'username',
            'phone' => 'phone',
        ]);

        return $this->page($query->orderBy('id'), $filters, ApiRecords::subscriber(...));
    }

    public function subscriber(Request $request, string $id): JsonResponse
    {
        return $this->one(Subscriber::class, $request, $id, ApiRecords::subscriber(...));
    }

    public function packages(Request $request): JsonResponse
    {
        $filters = $request->validate($this->pageRules() + [
            'type' => ['nullable', Rule::enum(PackageType::class)],
            'status' => ['nullable', Rule::enum(PackageStatus::class)],
            'include_archived' => ['nullable', 'boolean'],
        ]);

        $query = $this->scoped(Package::class, $this->accountId($request));

        if ($request->boolean('include_archived')) {
            $query->withTrashed();
        }

        $this->match($query, $filters, ['type' => 'type', 'status' => 'status']);

        return $this->page($query->orderBy('sort_order')->orderBy('id'), $filters, ApiRecords::package(...));
    }

    public function package(Request $request, string $id): JsonResponse
    {
        $package = $this->scoped(Package::class, $this->accountId($request))->withTrashed()->findOrFail((int) $id);

        return response()->json(['data' => ApiRecords::package($package)]);
    }

    public function payments(Request $request): JsonResponse
    {
        $accountId = $this->accountId($request);

        $filters = $request->validate($this->pageRules() + [
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'subscriber_id' => $this->related('subscribers', $accountId),
            'package_id' => $this->related('packages', $accountId),
            'router_id' => $this->related('mikrotik_devices', $accountId),
            'created_from' => $this->timestamp(),
            'created_to' => $this->timestamp(),
        ]);

        $query = $this->scoped(Payment::class, $accountId);
        $this->match($query, $filters, [
            'status' => 'status',
            'method' => 'method',
            'subscriber_id' => 'subscriber_id',
            'package_id' => 'package_id',
            'router_id' => 'mikrotik_device_id',
        ]);

        if (filled($filters['created_from'] ?? null)) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['created_from'], 'UTC')->utc());
        }

        if (filled($filters['created_to'] ?? null)) {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['created_to'], 'UTC')->utc());
        }

        return $this->page($query->orderByDesc('id'), $filters, ApiRecords::payment(...));
    }

    public function payment(Request $request, string $id): JsonResponse
    {
        return $this->one(Payment::class, $request, $id, ApiRecords::payment(...));
    }

    private function accountId(Request $request): int
    {
        return (int) AuthenticateApiToken::token($request)->account_id;
    }

    /** @param  class-string<Model>  $model */
    private function scoped(string $model, int $accountId): Builder
    {
        return $model::query()->where((new $model)->qualifyColumn('account_id'), $accountId);
    }

    /** @return array<string, list<string>> */
    private function pageRules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.$this->maxPerPage()],
        ];
    }

    private function maxPerPage(): int
    {
        return max(1, (int) config('developer.api.max_per_page'));
    }

    /** @return list<string> */
    private function timestamp(): array
    {
        return ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/D', 'date'];
    }

    /** @return list<string|Exists> */
    private function related(string $table, int $accountId): array
    {
        return ['nullable', 'integer', 'min:1', 'max:999999999999999999', Rule::exists($table, 'id')->where('account_id', $accountId)];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columns
     */
    private function match(Builder $query, array $filters, array $columns): void
    {
        foreach ($columns as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, $filters[$filter]);
            }
        }
    }

    /** @param  array<string, mixed>  $filters */
    private function page(Builder $query, array $filters, Closure $present): JsonResponse
    {
        $perPage = (int) ($filters['per_page'] ?? min((int) config('developer.api.per_page'), $this->maxPerPage()));
        $page = $query->paginate($perPage, ['*'], 'page', (int) ($filters['page'] ?? 1))->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map($present)->values()->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
            'links' => [
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
            ],
        ]);
    }

    /** @param  class-string<Model>  $model */
    private function one(string $model, Request $request, string $id, Closure $present): JsonResponse
    {
        $record = $this->scoped($model, $this->accountId($request))->findOrFail((int) $id);

        return response()->json(['data' => $present($record)]);
    }
}
