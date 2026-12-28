<?php

namespace App\Http\Controllers\Radius;

use App\Contracts\AccessAuthorizer;
use App\Contracts\SessionAccounting;
use App\Data\AccessRequest;
use App\Data\AccountingUpdate;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Services\Radius\BridgePayload;
use App\Services\Radius\ChallengeVerifier;
use App\Services\Radius\RadiusSessionAccounting;
use App\Services\Radius\RadiusValues;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RadiusBridgeController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function client(Request $request): Response|JsonResponse
    {
        return $this->forRouter($request, fn (RouterConnection $connection) => $this->attributes('control', [
            'FreeRADIUS-Client-IP-Address' => $connection->tunnel_ip,
            'FreeRADIUS-Client-Secret' => (string) $connection->radius_secret,
            'FreeRADIUS-Client-Shortname' => 'router-'.$connection->mikrotik_device_id,
        ]));
    }

    public function authorize(Request $request, AccessAuthorizer $authorizer, ChallengeVerifier $verifier): Response|JsonResponse
    {
        return $this->forRouter($request, function (RouterConnection $connection, MikrotikDevice $router, BridgePayload $payload) use ($authorizer, $verifier) {
            $username = $payload->username();
            [$password, $proof] = $this->credentials((int) $connection->account_id, $username, $payload, $verifier);

            $decision = $authorizer->authorize(new AccessRequest(
                router: $router,
                username: $username,
                password: $password,
                macAddress: $payload->mac(),
                serviceType: $payload->serviceType(),
            ));

            if (! $decision->accepted) {
                return response()->json((object) [], 401);
            }

            return $this->attributes('reply', [...$decision->attributes, ...$proof]);
        });
    }

    public function accounting(Request $request, SessionAccounting $accounting): Response|JsonResponse
    {
        return $this->forRouter($request, function (RouterConnection $connection, MikrotikDevice $router, BridgePayload $payload) use ($accounting) {
            $raw = (string) $payload->string('Acct-Status-Type', 'status_type');
            $at = CarbonImmutable::now()->subSeconds(min($payload->int('Acct-Delay-Time'), 86400));

            $restart = match (strtolower($raw)) {
                'accounting-on', '7' => 'NAS-Reboot',
                'accounting-off', '8' => 'NAS-Request',
                default => null,
            };

            if ($restart !== null) {
                app(RadiusSessionAccounting::class)->closeRouter($router, $restart, $at);

                return response()->noContent();
            }

            $status = RadiusSessionAccounting::statusType($raw);
            $sessionId = (string) $payload->string('Acct-Session-Id', 'acct_session_id');

            if ($status === null || $sessionId === '') {
                return response()->json(['message' => 'Unsupported accounting record.'], 422);
            }

            $key = (string) $payload->string('Acct-Unique-Session-Id', 'session_key');

            if ($key === '') {
                $class = $payload->string('Class');
                $key = $class === null ? $sessionId : hash('sha256', $class.','.$sessionId);
            }

            $accounting->record(new AccountingUpdate(
                router: $router,
                statusType: $status,
                sessionKey: $key,
                acctSessionId: $sessionId,
                username: $payload->username(),
                occurredAt: $at,
                uploadBytes: $payload->bytes('Input'),
                downloadBytes: $payload->bytes('Output'),
                framedIp: RadiusValues::ip($payload->string('Framed-IP-Address', 'framed_ip')),
                macAddress: $payload->mac(),
                serviceType: $payload->serviceType(),
                terminateCause: $payload->string('Acct-Terminate-Cause', 'terminate_cause'),
            ));

            return response()->noContent();
        });
    }

    /**
     * Turn a PAP, CHAP or MS-CHAPv2 login into the password the authorizer compares.
     *
     * @return array{string, array<string, string>}
     */
    private function credentials(int $accountId, string $username, BridgePayload $payload, ChallengeVerifier $verifier): array
    {
        if ($payload->has('MS-CHAP2-Response') || $payload->has('CHAP-Password')) {
            $stored = (string) RadiusValues::subscriber($accountId, $username)?->access_password;

            if ($stored === '') {
                return ['', []];
            }

            if ($payload->has('MS-CHAP2-Response')) {
                $proof = $verifier->msChapV2(
                    $username,
                    $stored,
                    (string) $payload->octets('MS-CHAP2-Response'),
                    (string) $payload->octets('MS-CHAP-Challenge'),
                );

                return $proof === null ? ['', []] : [$stored, $proof];
            }

            $valid = $verifier->chap($stored, (string) $payload->octets('CHAP-Password'), (string) $payload->octets('CHAP-Challenge'));

            return [$valid ? $stored : '', []];
        }

        return [(string) $payload->string('User-Password', 'password'), []];
    }

    private function forRouter(Request $request, Closure $callback): Response|JsonResponse
    {
        $payload = BridgePayload::from($request);

        if ($payload === null) {
            return response()->json(['message' => 'Send a JSON object.'], 400);
        }

        $query = $request->query('tunnel_ip');
        $ip = RadiusValues::ip(is_string($query) ? $query : $payload->string('tunnel_ip'));

        if ($ip === null) {
            return response()->json(['message' => 'A tunnel_ip is required.'], 422);
        }

        $match = $this->tenant->acrossAccounts(fn () => RouterConnection::query()
            ->where('tunnel_ip', $ip)
            ->first(['id', 'account_id']));

        $result = $match === null ? null : $this->tenant->runAs((int) $match->account_id, function () use ($match, $ip, $payload, $callback) {
            $connection = RouterConnection::query()
                ->where('account_id', $match->account_id)
                ->where('tunnel_ip', $ip)
                ->whereNull('setup_token_hash')
                ->whereNotNull('radius_secret')
                ->find($match->id);

            $router = $connection === null ? null : MikrotikDevice::query()
                ->where('account_id', $match->account_id)
                ->find($connection->mikrotik_device_id);

            if ($router === null || (string) $connection->radius_secret === '') {
                return null;
            }

            return $callback($connection, $router, $payload);
        });

        return $result ?? response()->json(['message' => 'Unknown router.'], 404);
    }

    /** @param array<string, int|string> $attributes */
    private function attributes(string $list, array $attributes): JsonResponse
    {
        $body = [];

        foreach ($attributes as $name => $value) {
            $body[$list.':'.$name] = ['value' => [$value], 'op' => ':=', 'do_xlat' => false];
        }

        return response()->json((object) $body);
    }
}
