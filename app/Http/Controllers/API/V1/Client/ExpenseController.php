<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ExpenseRequest;
use App\Services\Client\ExpenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Expenses page; Expenses access plus money on every endpoint (routes/client.php + this controller).
 */
final class ExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $expenseService) {}

    public function index(ExpenseRequest $request, int $business): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);
            $page = $this->expenseService->listExpenses($business, $request->validated());

            return $this->respondSuccess($page['rows'], 'Expenses', meta: ['totals' => $page['totals'], 'next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the expenses.');
        }
    }

    public function options(Request $request, int $business): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);

            return $this->respondSuccess($this->expenseService->formOptions($business), 'Expense form options');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the form.');
        }
    }

    public function store(ExpenseRequest $request, int $business): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);

            return $this->respondSuccess($this->expenseService->createExpense($business, $request->validated(), $request->file('bill')), 'Expense added.', 201);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the expense.');
        }
    }

    public function update(ExpenseRequest $request, int $business, int $expense): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);

            return $this->respondSuccess($this->expenseService->updateExpense($business, $expense, $request->validated(), $request->file('bill')), 'Expense saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the expense.');
        }
    }

    public function destroy(Request $request, int $business, int $expense): JsonResponse
    {
        try {
            $this->assertMoney($request, $business);
            $this->expenseService->deleteExpense($business, $expense);

            return $this->respondSuccess(null, 'Expense deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the expense.');
        }
    }

    /** The bill streamed from the private disk; never a public URL. */
    public function bill(Request $request, int $business, int $expense): Response
    {
        try {
            $this->assertMoney($request, $business);
            $bill = $this->expenseService->billOf($business, $expense);

            return Storage::disk('local')->response($bill['path'], $bill['name'], [
                'Content-Type' => $bill['mime'],
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=300',
            ], 'inline');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not open the bill.');
        }
    }

    /** Expenses are money data: without money access every endpoint is closed. */
    private function assertMoney(Request $request, int $business): void
    {
        if (! $this->canSeeMoney($request, $business)) {
            throw new ApiException('Expenses are only for people who can see money.', 403);
        }
    }
}
