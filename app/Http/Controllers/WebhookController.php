<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Client\PaymentLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Inbound gateway webhooks: no sign-in, the signature of the integration in the URL is the only proof; 200 once handled so the gateway stops retrying.
 */
final class WebhookController extends Controller
{
    public function __construct(private readonly PaymentLinkService $paymentLinkService) {}

    public function razorpay(Request $request, int $integration): JsonResponse
    {
        $isSigned = $this->paymentLinkService->handleRazorpayWebhook($integration, $request->getContent(), (string) $request->header('X-Razorpay-Signature'));

        return response()->json(['ok' => $isSigned], $isSigned ? 200 : 401);
    }
}
