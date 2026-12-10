<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Expense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Expenses: added with a private bill, totalled per category, changed and soft-deleted with history; closed to staff without money. */
final class ExpenseTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    private string $ownerToken;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpBusiness();
        $this->ownerToken = $this->signIn($this->owner);
    }

    public function test_an_expense_is_added_with_a_private_bill_and_totalled_per_category(): void
    {
        $rent = $this->asToken($this->ownerToken)->post($this->url('/expenses'), [
            'expense_type' => 'business', 'expense_category' => 'Rent', 'amount' => 15000, 'expense_date' => now()->toDateString(), 'payment_method' => 'bank',
            'bill' => UploadedFile::fake()->image('rent.jpg', 2400, 1200),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.has_bill', true)->assertJsonMissingPath('data.attachment_path');

        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'business', 'expense_category' => 'Freight', 'amount' => 1180, 'tax_amount' => 180, 'expense_date' => now()->toDateString(), 'payment_method' => 'upi',
        ])->assertCreated();

        $list = $this->asToken($this->ownerToken)->getJson($this->url('/expenses?from='.now()->toDateString()))->assertOk();
        $list->assertJsonCount(2, 'data')->assertJsonPath('meta.totals.total', 16180)->assertJsonPath('meta.totals.tax', 180)
            ->assertJsonPath('meta.totals.by_category.0.category', 'Rent');

        // Stored re-encoded on the private disk, streamed only through the API.
        $path = Expense::query()->whereKey($rent->json('data.expense_id'))->value('attachment_path');
        $this->assertStringEndsWith('.webp', $path);
        Storage::disk('local')->assertExists($path);
        $this->asToken($this->ownerToken)->get($this->url("/expenses/{$rent->json('data.expense_id')}/bill"))->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_a_change_is_logged_a_delete_hides_it_and_bad_input_is_refused(): void
    {
        $expenseId = $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'other', 'amount' => 500, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->json('data.expense_id');

        $this->asToken($this->ownerToken)->postJson($this->url("/expenses/{$expenseId}"), [
            'expense_type' => 'other', 'expense_category' => 'Repairs', 'amount' => 650, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertOk()->assertJsonPath('data.amount', '650.00');
        $this->asToken($this->ownerToken)->getJson($this->url("/expenses/{$expenseId}/history"))->assertOk()->assertJsonFragment(['action' => 'updated']);

        $this->asToken($this->ownerToken)->deleteJson($this->url("/expenses/{$expenseId}"))->assertOk();
        $this->asToken($this->ownerToken)->getJson($this->url('/expenses'))->assertJsonCount(0, 'data');
        $this->assertSoftDeleted('expenses', ['expense_id' => $expenseId]);

        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'salary', 'amount' => 100, 'tax_amount' => 200, 'expense_date' => now()->addDay()->toDateString(), 'payment_method' => 'cash',
        ])->assertJsonValidationErrors('expense_date');
        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'salary', 'amount' => 100, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertJsonValidationErrors('employee_user_id');
        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'salary', 'employee_user_id' => $this->neha->user_id, 'amount' => 100, 'tax_amount' => 200, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertJsonValidationErrors('tax_amount');
        $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'salary', 'employee_user_id' => $this->neha->user_id, 'amount' => 12000, 'expense_date' => now()->toDateString(), 'payment_method' => 'bank',
        ])->assertCreated()->assertJsonPath('data.employee_user_id', $this->neha->user_id);
    }

    public function test_staff_without_money_cannot_open_expenses(): void
    {
        $nehaToken = $this->signIn($this->neha);

        $this->asToken($nehaToken)->getJson($this->url('/expenses'))->assertForbidden();
        $this->asToken($nehaToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'other', 'amount' => 5, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertForbidden();
    }

    public function test_the_expense_list_costs_the_same_queries_whatever_its_length(): void
    {
        $add = fn () => $this->asToken($this->ownerToken)->postJson($this->url('/expenses'), [
            'expense_type' => 'business', 'expense_category' => 'Rent', 'amount' => 10, 'expense_date' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertCreated();
        $add();
        $withOne = $this->queriesOf($this->ownerToken, '/expenses');
        $add();
        $add();

        // Token + user, then totals and the page; no name lookups for a page without vendors or staff.
        $this->assertSame($withOne, $this->queriesOf($this->ownerToken, '/expenses'));
        $this->assertSame(4, $withOne);
    }
}
