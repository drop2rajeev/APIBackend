<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PaymentRequest;
use App\Services\Client\PaymentService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Payments page and the Pay / Receive buttons of bills and parties (routes/client.php).
 */
final class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $paymentService) {}

    public function index(PaymentRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->paymentService->listPayments($business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Payments', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the payments.');
        }
    }

    public function summary(PaymentRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->paymentService->summarize($business, $request->validated(), $this->canSeeMoney($request, $business)), 'Payment summary');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the summary.');
        }
    }

    /** 201 for a new payment, 200 when a retry found the first one. */
    public function store(PaymentRequest $request, int $business): JsonResponse
    {
        try {
            $result = $this->paymentService->recordPayment(
                $business,
                $request->validated(),
                $this->canSeeMoney($request, $business),
                $this->canInBusiness($request, $business, 'payments', 'approve'),
            );

            return $result['is_new']
                ? $this->respondCreated($result['payment'], 'Payment recorded.')
                : $this->respondSuccess($result['payment'], 'Payment already recorded.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not record the payment.');
        }
    }

    public function reverse(PaymentRequest $request, int $business, int $payment): JsonResponse
    {
        try {
            $reversal = $this->paymentService->reversePayment($business, $payment, $request->validated('remarks'), $this->canSeeMoney($request, $business));

            return $this->respondCreated($reversal, 'Payment reversed.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not reverse the payment.');
        }
    }
}
