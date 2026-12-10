<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\CreditNoteRequest;
use App\Services\Client\CreditNoteService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Credit notes page and the customer's open notes at the sale counter (routes/client.php).
 */
final class CreditNoteController extends Controller
{
    public function __construct(private readonly CreditNoteService $creditNoteService) {}

    public function index(CreditNoteRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->creditNoteService->listCreditNotes($business, $request->validated());

            return $this->respondSuccess($page['rows'], 'Credit notes', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the credit notes.');
        }
    }

    public function store(CreditNoteRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->creditNoteService->createManual($business, $request->validated()), 'Credit note given.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not give the credit note.');
        }
    }
}
