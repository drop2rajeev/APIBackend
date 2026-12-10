<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PaymentLinkRequest;
use App\Services\Client\PaymentLinkService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Payment links page and the link button of an order; Payments access (routes/client.php).
 */
final class PaymentLinkController extends Controller
{
    public function __construct(private readonly PaymentLinkService $paymentLinkService) {}

    public function index(PaymentLinkRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->paymentLinkService->listLinks($business, $request->validated());

            return $this->respondSuccess($page['rows'], 'Payment links', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the payment links.');
        }
    }

    public function store(PaymentLinkRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->paymentLinkService->createLink($business, $request->validated()), 'Payment link sent.', 201);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not create the payment link.');
        }
    }

    public function cancel(int $business, int $link): JsonResponse
    {
        try {
            return $this->respondSuccess($this->paymentLinkService->cancelLink($business, $link), 'Payment link cancelled.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not cancel the payment link.');
        }
    }
}
