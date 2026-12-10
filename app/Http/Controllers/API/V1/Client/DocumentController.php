<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Services\Client\DocumentService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → invoice and credit note pages: the filled template as HTML inside JSON, shown in a sandboxed frame and printed from there (routes/client.php).
 */
final class DocumentController extends Controller
{
    public function __construct(private readonly DocumentService $documentService) {}

    public function invoice(int $business, int $invoice): JsonResponse
    {
        try {
            return $this->respondSuccess($this->documentService->invoiceDocument($business, $invoice), 'Invoice');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not prepare the invoice.');
        }
    }

    public function creditNote(int $business, int $creditNote): JsonResponse
    {
        try {
            return $this->respondSuccess($this->documentService->creditNoteDocument($business, $creditNote), 'Credit note');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not prepare the credit note.');
        }
    }
}
