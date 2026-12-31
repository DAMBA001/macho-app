<?php

namespace App\Http\Controllers\Messaging;

use App\Enums\IntegrationKind;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\Messaging\AfricasTalkingGateway;
use App\Services\Messaging\MessageDelivery;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DeliveryReportController extends Controller
{
    public function __invoke(Request $request, string $callbackKey, TenantContext $tenant, MessageDelivery $delivery): JsonResponse
    {
        $integration = $tenant->acrossAccounts(fn () => Integration::query()
            ->where('callback_key', strtolower($callbackKey))
            ->where('kind', IntegrationKind::Sms->value)
            ->where('provider', AfricasTalkingGateway::KEY)
            ->first());

        abort_if($integration === null, 404);

        $validator = Validator::make($request->all(), [
            'id' => ['required', 'string', 'max:128'],
            'status' => ['required', 'string', 'max:32'],
            'failureReason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid delivery report.'], 422);
        }

        $data = $validator->validated();

        $status = AfricasTalkingGateway::reportStatus($data['status']);

        if ($status === null) {
            return response()->json(['message' => 'Unknown status.'], 422);
        }

        $tenant->runAs((int) $integration->account_id, fn () => $delivery->report(
            $integration,
            $data['id'],
            $status,
            $data['failureReason'] ?? $data['status'],
        ));

        return response()->json(['ok' => true]);
    }
}
