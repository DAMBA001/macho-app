<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentCallbackHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentCallbackController extends Controller
{
    public function __invoke(Request $request, string $callbackKey, PaymentCallbackHandler $callbacks): JsonResponse
    {
        [$status, $message] = $callbacks->handle($callbackKey, $request);

        return response()->json(['message' => $message], $status);
    }
}
