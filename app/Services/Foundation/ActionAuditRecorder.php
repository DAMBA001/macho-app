<?php

namespace App\Services\Foundation;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\AccessPoint;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\FaultNotificationRule;
use App\Models\MikrotikDevice;
use App\Models\PushMonitoringFieldTrial;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\User;
use App\Tenancy\TenantContext;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes one audit entry for each existing staff action, with the
 * before-and-after values of the record that action changed.
 */
class ActionAuditRecorder
{
    /**
     * route => [action, subject model, route parameter, always record, context inputs]
     *
     * @var array<string, array{0: string, 1: class-string<Model>|null, 2?: string|null, 3?: bool, 4?: list<string>}>
     */
    public const ACTIONS = [
        'team.store' => ['staff.created', User::class],
        'team.update' => ['staff.role_changed', User::class, 'member'],
        'team.destroy' => ['staff.removed', User::class, 'member'],
        'sites.store' => ['site.created', Site::class],
        'sites.update' => ['site.updated', Site::class, 'site'],
        'sites.destroy' => ['site.deleted', Site::class, 'site'],
        'sites.fault-notification-rule.update' => ['fault_notification_rule.saved', FaultNotificationRule::class],
        'mikrotik-devices.store' => ['router.created', MikrotikDevice::class],
        'mikrotik-devices.update' => ['router.updated', MikrotikDevice::class, 'mikrotikDevice'],
        'mikrotik-devices.destroy' => ['router.deleted', MikrotikDevice::class, 'mikrotikDevice'],
        'mikrotik-devices.test' => ['router.connection_tested', MikrotikDevice::class, 'mikrotikDevice', true],
        'mikrotik-devices.free-scan' => ['router.scanned', MikrotikDevice::class, 'mikrotikDevice', true],
        'mikrotik-devices.monitoring.update' => ['router.monitoring_updated', MikrotikDevice::class, 'mikrotikDevice', false, ['monitoring_action']],
        'mikrotik-devices.push-monitoring.update' => ['router.push_monitoring_updated', MikrotikDevice::class, 'mikrotikDevice', false, ['push_action']],
        'mikrotik-devices.pull-monitoring.update' => ['router.pull_monitoring_updated', MikrotikDevice::class, 'mikrotikDevice', false, ['pull_action']],
        'mikrotik-devices.push-field-trial.update' => ['push_field_trial.updated', PushMonitoringFieldTrial::class, null, false, ['trial_action', 'checklist_key']],
        'access-points.update' => ['access_point.updated', AccessPoint::class, 'accessPoint'],
        'detected-devices.confirm-ap' => ['access_point.confirmed', AccessPoint::class],
        'detected-devices.ignore' => ['detected_device.ignored', DetectedDevice::class, 'detectedDevice'],
        'chains.store' => ['chain.created', Chain::class],
        'chains.update' => ['chain.updated', Chain::class, 'chain'],
        'chains.nodes.store' => ['chain.node_added', ChainNode::class],
        'chains.nodes.destroy' => ['chain.node_removed', ChainNode::class, 'chainNode'],
        'chains.fault-check' => ['chain.fault_checked', Chain::class, 'chain'],
        'alerts.read' => ['alert.read', Event::class, 'alert'],
        'alerts.read-all' => ['alert.all_read', null, null, true],
        'reports.access-points.csv' => ['report.exported', null, null, true],
        'reports.scans.csv' => ['report.exported', null, null, true],
        'reports.faults.csv' => ['report.exported', null, null, true],
        'profile.update' => ['profile.updated', User::class],
        'profile.destroy' => ['profile.deleted', User::class],
        'password.update' => ['password.changed', User::class],
    ];

    /** Related records whose IDs are noted in the entry's context. */
    private const RELATED = [
        'mikrotik-devices.free-scan' => ['scan_result_id' => ScanResult::class],
        'chains.fault-check' => ['fault_detection_id' => FaultDetection::class],
    ];

    private const IGNORED = ['id', 'account_id', 'created_at', 'updated_at', 'remember_token', 'last_login_at'];

    private ?string $route = null;

    private ?User $actor = null;

    private ?Model $subject = null;

    private array $old = [];

    private array $new = [];

    private array $related = [];

    private bool $recorded = false;

    public function __construct(
        private readonly AuditLogger $logger,
        private readonly TenantContext $tenant,
    ) {}

    /** @return list<class-string<Model>> */
    public static function watchedModels(): array
    {
        $models = array_filter(array_column(self::ACTIONS, 1));

        foreach (self::RELATED as $related) {
            $models = [...$models, ...array_values($related)];
        }

        return array_values(array_unique($models));
    }

    public function begin(string $route, User $actor): void
    {
        $this->route = $route;
        $this->actor = $actor;
        $this->subject = null;
        $this->old = [];
        $this->new = [];
        $this->related = [];
        $this->recorded = false;
    }

    public function end(): void
    {
        $this->route = null;
        $this->actor = null;
        $this->subject = null;
    }

    public function created(Model $model): void
    {
        if (! $this->tracks($model)) {
            return;
        }

        $this->new = $this->values($model, array_keys($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        if (! $this->tracks($model)) {
            return;
        }

        foreach (array_diff(array_keys($model->getChanges()), self::IGNORED) as $key) {
            if (! array_key_exists($key, $this->new)) {
                $this->old[$key] = $this->normalize($model->getOriginal($key));
            }

            $this->new[$key] = $this->normalize($model->getAttribute($key));
        }
    }

    public function deleting(Model $model): void
    {
        if (! $this->tracks($model)) {
            return;
        }

        $this->old = $this->values($model, array_keys($model->getAttributes()));
        $this->new = [];

        // The actor's own row must still exist when the entry references it.
        if ($model instanceof User && $model->is($this->actor)) {
            $this->write(self::ACTIONS[$this->route][0], $model, $this->old, [], ['route' => $this->route]);
            $this->recorded = true;
        }
    }

    public function finish(Request $request, Response $response): void
    {
        if ($this->route === null || $this->recorded || $response->getStatusCode() >= 400) {
            return;
        }

        $definition = self::ACTIONS[$this->route];
        [$action] = $definition;
        $parameter = $definition[2] ?? null;
        $always = $definition[3] ?? false;
        $inputs = $definition[4] ?? [];

        $flashed = $request->hasSession() ? (array) $request->session()->get('_flash.new', []) : [];

        if (in_array('errors', $flashed, true)) {
            return;
        }

        $failed = in_array('error', $flashed, true);
        $changed = $this->old !== [] || $this->new !== [] || $this->related !== [];

        if (! $always && (! $changed || $failed)) {
            return;
        }

        $subject = $this->subject ?? ($parameter ? $request->route()->parameter($parameter) : null);

        $context = ['route' => $this->route, ...$this->related];

        if ($always && $definition[1] !== null) {
            $context['outcome'] = $failed ? 'failed' : 'succeeded';
        }

        foreach ($inputs as $input) {
            $value = $request->input($input);
            if (is_scalar($value) && $value !== '') {
                $context[$input] = mb_substr((string) $value, 0, 80);
            }
        }

        if ($this->route === 'detected-devices.confirm-ap') {
            $context['detected_device_id'] = $request->route()->parameter('detectedDevice')?->getKey();
        }

        $this->write($action, $subject instanceof Model ? $subject : null, $this->old, $this->new, $context);
    }

    private function tracks(Model $model): bool
    {
        if ($this->route === null) {
            return false;
        }

        foreach (self::RELATED[$this->route] ?? [] as $key => $class) {
            if ($model instanceof $class) {
                $this->related[$key] = $model->getKey();
            }
        }

        $class = self::ACTIONS[$this->route][1];

        if ($class === null || ! $model instanceof $class) {
            return false;
        }

        $this->subject ??= $model;

        return $this->subject->is($model);
    }

    private function write(string $action, ?Model $subject, array $old, array $new, array $context): void
    {
        $accountId = (int) ($subject?->getAttribute('account_id') ?? $this->actor?->account_id);

        if ($accountId === 0) {
            return;
        }

        $this->tenant->runAs($accountId, fn () => $this->logger->record(
            $action, $subject, $old, $new, $context, AuditSource::User
        ));
    }

    private function values(Model $model, array $keys): array
    {
        $values = [];

        foreach (array_diff($keys, self::IGNORED) as $key) {
            $values[$key] = $this->normalize($model->getAttribute($key));
        }

        return $values;
    }

    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };
    }
}
