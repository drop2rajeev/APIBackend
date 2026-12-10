<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ModuleLog;
use App\Models\Party;
use App\Models\User;
use App\Services\BaseService;
use App\Traits\CompressesImages;
use App\Traits\PagedQueries;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → expenses of a business (rent, salary, freight …) with a bill photo / PDF on the private disk; money data only.
 */
final class ExpenseService extends BaseService
{
    use CompressesImages, PagedQueries;

    private const FIELDS = ['expense_id', 'expense_type', 'expense_category', 'vendor_party_id', 'employee_user_id', 'amount', 'tax_amount', 'expense_date', 'payment_method', 'remarks', 'attachment_path'];

    private const BILL_SIDE = 1600;

    /** One page newest first, with the period's totals (all, GST) and per-category totals in one grouped query. */
    public function listExpenses(int $businessId, array $filters): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'expense_type' => $filters['type'] ?? null,
            'expense_category' => $filters['category'] ?? null,
            ...$this->dateRange($filters, 'expense_date'),
        ], static fn (mixed $value): bool => $value !== null);

        $byCategory = $this->applyFilters(Expense::query(), $conditions)
            ->selectRaw('expense_category, SUM(amount) AS total, SUM(tax_amount) AS tax, COUNT(*) AS expenses')
            ->groupBy('expense_category')
            ->get();

        $pageConditions = array_filter([
            ...$conditions,
            'expense_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        [$rows, $nextBeforeId] = $this->cursorPage($this->applyFilters(Expense::query(), $pageConditions)->select(self::FIELDS), 'expense_id');

        // Names only when the page holds such rows: a plain page costs no extra query.
        $vendorIds = $rows->pluck('vendor_party_id')->filter()->unique()->values();
        $vendorNames = $vendorIds->isEmpty() ? collect() : $this->applyFilters(Party::withTrashed(), ['party_id' => $vendorIds])->pluck('name', 'party_id');
        $employeeIds = $rows->pluck('employee_user_id')->filter()->unique()->values();
        $employeeNames = $employeeIds->isEmpty() ? collect() : $this->applyFilters(User::query(), ['user_id' => $employeeIds])->pluck('name', 'user_id');

        return [
            'rows' => $rows->map(fn (Expense $expense): array => $this->format($expense, $vendorNames->all(), $employeeNames->all()))->values()->all(),
            'totals' => [
                'total' => round((float) $byCategory->sum('total'), 2),
                'tax' => round((float) $byCategory->sum('tax'), 2),
                'expenses' => (int) $byCategory->sum('expenses'),
                'by_category' => $byCategory
                    ->map(static fn (Expense $row): array => ['category' => $row->expense_category, 'total' => round((float) $row->getAttribute('total'), 2)])
                    ->sortByDesc('total')
                    ->values()
                    ->all(),
            ],
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** Form lists: types, the business's own categories (most used first) plus suggestions, vendors and staff to pick from. */
    public function formOptions(int $businessId): array
    {
        $keys = $this->keys($businessId);
        $usedCategories = $this->applyFilters(Expense::query(), [...$keys, 'expense_category !=' => null])
            ->selectRaw('expense_category, COUNT(*) AS uses')
            ->groupBy('expense_category')
            ->orderByDesc('uses')
            ->limit(30)
            ->pluck('expense_category');

        $staffIds = $this->applyFilters(Employee::query(), [...$keys, 'status' => 'active', 'user_id !=' => null])->pluck('user_id');

        return [
            'types' => Expense::TYPES,
            'categories' => $usedCategories->merge(Expense::SUGGESTED_CATEGORIES)->unique(static fn (string $name): string => strtolower($name))->values()->all(),
            'vendors' => $this->applyFilters(Party::query(), [...$keys, 'is_supplier' => true])->orderBy('name')->limit(200)->get(['party_id', 'name'])->toArray(),
            'staff' => $staffIds->isEmpty() ? [] : $this->applyFilters(User::query(), ['user_id' => $staffIds])->orderBy('name')->get(['user_id', 'name'])->toArray(),
        ];
    }

    public function createExpense(int $businessId, array $data, ?UploadedFile $bill): array
    {
        $values = $this->checkedValues($businessId, $data);
        $path = $bill ? $this->storeBill($bill) : null;

        try {
            $expense = DB::transaction(function () use ($businessId, $values, $path): Expense {
                $expense = Expense::query()->create([...$this->keys($businessId), ...$values, 'attachment_path' => $path]);
                ModuleLog::record('expenses', 'created', ['business_id' => $businessId, 'expense_id' => $expense->expense_id], [
                    'category' => $expense->expense_category,
                    'amount' => $expense->amount,
                ]);

                return $expense;
            });
        } catch (\Throwable $exception) {
            $this->dropBill($path);

            throw $exception;
        }

        return $this->format($expense->refresh());
    }

    /** A new bill replaces the old file; remove_bill drops it. */
    public function updateExpense(int $businessId, int $expenseId, array $data, ?UploadedFile $bill): array
    {
        $values = $this->checkedValues($businessId, $data);
        $newPath = $bill ? $this->storeBill($bill) : null;

        try {
            [$expense, $oldPath] = DB::transaction(function () use ($businessId, $expenseId, $values, $newPath, $data): array {
                $expense = $this->applyFilters(Expense::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($expenseId);
                $oldPath = $expense->attachment_path;
                $replacesBill = $newPath !== null || ! empty($data['remove_bill']);

                $expense->fill([...$values, ...($replacesBill ? ['attachment_path' => $newPath] : [])]);
                $expense->save();
                $changes = ModuleLog::changesOf($expense);
                if ($changes) {
                    ModuleLog::record('expenses', 'updated', ['business_id' => $businessId, 'expense_id' => $expenseId], $changes);
                }

                return [$expense, $replacesBill ? $oldPath : null];
            });
        } catch (\Throwable $exception) {
            $this->dropBill($newPath);

            throw $exception;
        }

        $this->dropBill($oldPath);

        return $this->format($expense->refresh());
    }

    /** Soft delete: the row and its bill stay for history. */
    public function deleteExpense(int $businessId, int $expenseId): void
    {
        DB::transaction(function () use ($businessId, $expenseId): void {
            $expense = $this->applyFilters(Expense::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($expenseId);
            $expense->delete();
            ModuleLog::record('expenses', 'deleted', ['business_id' => $businessId, 'expense_id' => $expenseId], ['amount' => $expense->amount]);
        });
    }

    /** @return array{path: string, mime: string, name: string} the bill on the private disk, for streaming */
    public function billOf(int $businessId, int $expenseId): array
    {
        $path = $this->applyFilters(Expense::query(), $this->keys($businessId))->findOrFail($expenseId)->attachment_path
            ?? throw new ApiException('This expense has no bill.', 404);

        $isPdf = str_ends_with($path, '.pdf');

        return ['path' => $path, 'mime' => $isPdf ? 'application/pdf' : 'image/webp', 'name' => "expense-{$expenseId}-bill.".($isPdf ? 'pdf' : 'webp')];
    }

    /** Vendor and employee must belong to this business; a salary needs the employee, GST never exceeds the amount. */
    private function checkedValues(int $businessId, array $data): array
    {
        $keys = $this->keys($businessId);
        $vendorId = $data['vendor_party_id'] ?? null;
        $employeeId = $data['expense_type'] === 'salary' ? ($data['employee_user_id'] ?? null) : null;

        if ($data['expense_type'] === 'salary' && $employeeId === null) {
            throw ValidationException::withMessages(['employee_user_id' => 'Pick whose salary this is.']);
        }
        if ($vendorId && ! $this->applyFilters(Party::query(), [...$keys, 'party_id' => $vendorId, 'is_supplier' => true])->exists()) {
            throw ValidationException::withMessages(['vendor_party_id' => 'Pick a vendor of this business.']);
        }
        if ($employeeId && ! $this->applyFilters(Employee::query(), [...$keys, 'user_id' => $employeeId])->exists()) {
            throw ValidationException::withMessages(['employee_user_id' => 'Pick someone who works in this business.']);
        }
        if ((float) ($data['tax_amount'] ?? 0) > (float) $data['amount']) {
            throw ValidationException::withMessages(['tax_amount' => 'GST is part of the amount, so it cannot be more than it.']);
        }

        return [
            'expense_type' => $data['expense_type'],
            'expense_category' => isset($data['expense_category']) ? Str::squish($data['expense_category']) : null,
            'vendor_party_id' => $vendorId,
            'employee_user_id' => $employeeId,
            'amount' => $data['amount'],
            'tax_amount' => $data['tax_amount'] ?? 0,
            'expense_date' => $data['expense_date'],
            'payment_method' => $data['payment_method'],
            'remarks' => $data['remarks'] ?? null,
        ];
    }

    /** A photo is re-encoded to WebP; a PDF is kept only when it starts like one. Private disk, random name. */
    private function storeBill(UploadedFile $bill): string
    {
        if ($bill->getClientOriginalExtension() === 'pdf' || $bill->getMimeType() === 'application/pdf') {
            $bytes = (string) file_get_contents($bill->getRealPath());
            if (! str_starts_with($bytes, '%PDF-')) {
                throw ValidationException::withMessages(['bill' => 'That file is not a readable PDF.']);
            }
            $path = 'bills/'.Str::random(40).'.pdf';
        } else {
            $bytes = $this->webpFrom($bill, self::BILL_SIDE, 75);
            $path = 'bills/'.Str::random(40).'.webp';
        }
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    private function dropBill(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }

    private function format(Expense $expense, array $vendorNames = [], array $employeeNames = []): array
    {
        $row = $expense->only(self::FIELDS);
        unset($row['attachment_path']);

        return [
            ...$row,
            'expense_date' => $expense->expense_date?->toDateString(),
            'type_label' => Expense::TYPES[$expense->expense_type] ?? $expense->expense_type,
            'vendor_name' => $vendorNames[$expense->vendor_party_id] ?? null,
            'employee_name' => $employeeNames[$expense->employee_user_id] ?? null,
            'has_bill' => $expense->attachment_path !== null,
        ];
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
