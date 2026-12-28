<?php

namespace App\Http\Controllers;

use App\Models\MikrotikDevice;
use App\Services\MikrotikPushSnapshotService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class MikrotikPushSnapshotController extends Controller
{
    public function store(Request $request, string $mikrotikDevice, MikrotikPushSnapshotService $snapshots, TenantContext $tenant): JsonResponse
    {
        $device = ctype_digit($mikrotikDevice) && strlen($mikrotikDevice) <= 18
            ? $tenant->acrossAccounts(fn () => MikrotikDevice::query()->find((int) $mikrotikDevice))
            : null;

        abort_if($device === null, 404);

        return $tenant->runAs((int) $device->account_id, fn () => $this->receive($request, $device, $snapshots));
    }

    private function receive(Request $request, MikrotikDevice $mikrotikDevice, MikrotikPushSnapshotService $snapshots): JsonResponse
    {
        if (! $mikrotikDevice->push_enabled) {
            return response()->json([
                'message' => 'Push monitoring is disabled for this device.',
            ], 403);
        }

        $token = $this->requestToken($request);

        if ($token === null || $mikrotikDevice->push_token_hash === null || ! Hash::check($token, $mikrotikDevice->push_token_hash)) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 401);
        }

        $payload = $this->jsonPayload($request);

        if ($payload === null) {
            return response()->json([
                'message' => 'Malformed JSON payload.',
            ], 422);
        }

        if (strlen($request->getContent()) > 262144) {
            return response()->json([
                'message' => 'Snapshot payload is too large.',
            ], 413);
        }

        $validator = Validator::make($payload, [
            'identity' => ['nullable', 'string', 'max:255'],
            'routeros_version' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'uptime' => ['nullable', 'string', 'max:255'],
            'cpu_load' => ['nullable', 'integer', 'min:0', 'max:100'],
            'free_memory' => ['nullable', 'integer', 'min:0', 'max:1099511627776'],
            'total_memory' => ['nullable', 'integer', 'min:0', 'max:1099511627776'],
            'interfaces' => ['nullable', 'array', 'max:256'],
            'interfaces.*' => ['array'],
            'interfaces.*.name' => ['nullable', 'string', 'max:128'],
            'interfaces.*.running' => ['nullable', 'boolean'],
            'interfaces.*.disabled' => ['nullable', 'boolean'],
            'interfaces.*.type' => ['nullable', 'string', 'max:64'],
            'bridge_hosts' => ['nullable', 'array', 'max:1024'],
            'bridge_hosts.*' => ['array'],
            'bridge_hosts.*.mac_address' => ['nullable', 'string', 'max:64'],
            'bridge_hosts.*.interface' => ['nullable', 'string', 'max:128'],
            'bridge_hosts.*.bridge' => ['nullable', 'string', 'max:128'],
            'arp_entries' => ['nullable', 'array', 'max:1024'],
            'arp_entries.*' => ['array'],
            'arp_entries.*.mac_address' => ['nullable', 'string', 'max:64'],
            'arp_entries.*.ip_address' => ['nullable', 'string', 'max:64'],
            'arp_entries.*.interface' => ['nullable', 'string', 'max:128'],
            'dhcp_leases' => ['nullable', 'array', 'max:1024'],
            'dhcp_leases.*' => ['array'],
            'dhcp_leases.*.mac_address' => ['nullable', 'string', 'max:64'],
            'dhcp_leases.*.ip_address' => ['nullable', 'string', 'max:64'],
            'dhcp_leases.*.hostname' => ['nullable', 'string', 'max:255'],
            'dhcp_leases.*.status' => ['nullable', 'string', 'max:64'],
            'captured_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Snapshot payload validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $snapshot = $snapshots->ingest($mikrotikDevice, $this->sanitizedPayload($validator->validated()), $request->ip());

        return response()->json([
            'ok' => true,
            'snapshot_id' => $snapshot->id,
            'observations_touched' => $snapshot->observations_touched,
            'received_at' => $snapshot->received_at?->toISOString(),
        ]);
    }

    private function requestToken(Request $request): ?string
    {
        $token = $request->bearerToken() ?: $request->header('X-Macho-Push-Token');

        $token = is_string($token) ? trim($token) : '';

        return $token !== '' && strlen($token) <= 255 ? $token : null;
    }

    private function jsonPayload(Request $request): ?array
    {
        $decoded = json_decode($request->getContent(), true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        return $decoded;
    }

    private function sanitizedPayload(array $validated): array
    {
        $payload = array_intersect_key($validated, array_flip([
            'identity',
            'routeros_version',
            'model',
            'uptime',
            'cpu_load',
            'free_memory',
            'total_memory',
            'interfaces',
            'bridge_hosts',
            'arp_entries',
            'dhcp_leases',
            'captured_at',
        ]));

        $payload['interfaces'] = $this->sanitizeRows($payload['interfaces'] ?? [], [
            'name',
            'running',
            'disabled',
            'type',
        ]);
        $payload['bridge_hosts'] = $this->sanitizeRows($payload['bridge_hosts'] ?? [], [
            'mac_address',
            'interface',
            'bridge',
        ]);
        $payload['arp_entries'] = $this->sanitizeRows($payload['arp_entries'] ?? [], [
            'mac_address',
            'ip_address',
            'interface',
        ]);
        $payload['dhcp_leases'] = $this->sanitizeRows($payload['dhcp_leases'] ?? [], [
            'mac_address',
            'ip_address',
            'hostname',
            'status',
        ]);

        return $payload;
    }

    private function sanitizeRows(array $rows, array $allowedKeys): array
    {
        $allowed = array_flip($allowedKeys);

        return array_map(
            fn (array $row) => array_intersect_key($row, $allowed),
            array_values(array_filter($rows, 'is_array'))
        );
    }
}
