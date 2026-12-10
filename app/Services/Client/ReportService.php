<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\Commission;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\PurchaseItem;
use App\Models\Stock;
use App\Models\Warehouse;
use App\Services\BaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → dashboard and reports, read straight from indexed columns (no summary tables yet); revenue always without GST, net of received returns; money figures only for money viewers.
 */
final class ReportService extends BaseService
{
    public const PERIODS = ['today', '7d', '30d', 'month', 'fy', 'custom'];

    public const MONEY_REPORTS = ['pnl', 'gst', 'stock-valuation'];

    private const DASHBOARD_SECONDS = 60;

    private const TOP_ROWS = 50;

    /** A custom period is capped so every report stays inside the response budget. */
    private const MAX_DAYS = 366;

    /** Revenue without GST and delivery: what the goods sold for. */
    private const REVENUE_SQL = 'SUM(orders.subtotal - orders.discount_amount)';

    /**
     * One business or several (the ones this person may see), cached for 60 s per view.
     *
     * @param  list<int>  $businessIds
     */
    public function dashboard(array $businessIds, array $filters, bool $canSeeMoney): array
    {
        $clientId = $this->clientId();
        [$from, $to] = $this->period($clientId, $filters);
        sort($businessIds);
        $key = 'dashboard:'.$clientId.':'.implode(',', $businessIds).':'.$from.':'.$to.':'.(int) $canSeeMoney;

        return Cache::remember($key, self::DASHBOARD_SECONDS, function () use ($clientId, $businessIds, $from, $to, $canSeeMoney): array {
            $keys = ['orders.client_id' => $clientId, 'orders.business_id' => $businessIds];
            $days = $this->salesByDay($keys, $from, $to);
            $sales = $this->sum($days);

            $dues = $this->applyFilters(Party::query(), ['client_id' => $clientId, 'business_id' => $businessIds])
                ->selectRaw('SUM(CASE WHEN balance_amount > 0 THEN balance_amount ELSE 0 END) AS receivable, SUM(CASE WHEN balance_amount < 0 THEN -balance_amount ELSE 0 END) AS payable')
                ->first();

            $money = [];
            if ($canSeeMoney) {
                $expenses = (float) $this->applyFilters(Expense::query(), [
                    'client_id' => $clientId,
                    'business_id' => $businessIds,
                    'expense_date >=' => $from,
                    'expense_date <=' => $to,
                ])->sum('amount');
                $margin = $sales['revenue'] - $sales['cost'];
                $money = [
                    'margin' => round($margin, 2),
                    'margin_percent' => $sales['revenue'] > 0 ? round($margin * 100 / $sales['revenue'], 1) : null,
                    'expenses' => round($expenses, 2),
                    'commission' => $sales['commission'],
                    'net_profit' => round($margin - $expenses - $sales['commission'], 2),
                    'payable' => round((float) $dues->getAttribute('payable'), 2),
                    'commission_payable' => round((float) $this->applyFilters(Commission::query(), ['client_id' => $clientId, 'business_id' => $businessIds, 'status' => 'payable'])->sum('commission_amount'), 2),
                ];
            }

            return [
                'from' => $from,
                'to' => $to,
                'sales' => [
                    'orders' => $sales['orders'],
                    'revenue' => $sales['revenue'],
                    'tax' => $sales['tax'],
                    'returns' => $sales['returns'],
                ],
                'by_day' => array_map(static fn (array $day): array => ['date' => $day['date'], 'revenue' => $day['revenue']], $days),
                'receivable' => round((float) $dues->getAttribute('receivable'), 2),
                'low_stock' => $this->applyFilters(Stock::query(), ['client_id' => $clientId, 'business_id' => $businessIds, 'is_low_stock' => true])->count(),
                'held_bills' => $this->applyFilters(Order::query(), ['client_id' => $clientId, 'business_id' => $businessIds, 'order_type' => 'sale', 'status' => 'draft'])->count(),
                'top_products' => array_slice($this->productRows($keys, $from, $to, false), 0, 5),
                ...$money,
            ];
        });
    }

    /** One report tab of one business; the money tabs answer 403 without money access, the others leave money out. */
    public function report(int $businessId, string $report, array $filters, bool $canSeeMoney): array
    {
        if (in_array($report, self::MONEY_REPORTS, true) && ! $canSeeMoney) {
            throw new ApiException('This report is only for people who can see money.', 403);
        }

        $clientId = $this->clientId();
        [$from, $to] = $this->period($clientId, $filters);
        $keys = ['orders.client_id' => $clientId, 'orders.business_id' => $businessId];

        $data = match ($report) {
            'sales' => $this->salesReport($keys, $from, $to),
            'products' => ['rows' => $this->productRows($keys, $from, $to, $canSeeMoney)],
            'pnl' => $this->profitAndLoss($clientId, $businessId, $from, $to),
            'gst' => $this->gstSummary($clientId, $businessId, $from, $to),
            'stock-valuation' => $this->stockValuation($clientId, $businessId),
            'dues' => $this->dues($clientId, $businessId, $canSeeMoney),
            'referrals' => $this->referrals($clientId, $businessId, $from, $to),
            default => throw new ApiException('There is no such report.', 404),
        };

        return ['from' => $from, 'to' => $to, ...$data];
    }

    /**
     * Confirmed sales and received returns per day, one grouped query.
     *
     * @return list<array{date: string, orders: int, revenue: float, tax: float, total: float, cost: float, commission: float, returns: float}>
     */
    private function salesByDay(array $keys, string $from, string $to): array
    {
        $rows = $this->applyFilters(Order::query(), [
            ...$keys,
            'orders.status' => 'confirmed',
            'orders.order_date >=' => $from,
            'orders.order_date <=' => $to,
        ])
            ->selectRaw('orders.order_date AS day, orders.order_type AS kind, COUNT(*) AS orders, '.self::REVENUE_SQL.' AS revenue, SUM(orders.tax_total) AS tax, SUM(orders.grand_total) AS total, SUM(orders.cost_total) AS cost, SUM(orders.commission_total) AS commission')
            ->groupBy('orders.order_date', 'orders.order_type')
            ->orderBy('orders.order_date')
            ->toBase()
            ->get();

        $days = [];
        foreach ($rows as $row) {
            $date = substr((string) $row->day, 0, 10);
            $day = $days[$date] ?? ['date' => $date, 'orders' => 0, 'revenue' => 0.0, 'tax' => 0.0, 'total' => 0.0, 'cost' => 0.0, 'commission' => 0.0, 'returns' => 0.0];
            // A received return takes its value, tax and cost back off the day it was raised.
            $sign = $row->kind === 'return' ? -1 : 1;
            if ($sign === 1) {
                $day['orders'] += (int) $row->orders;
                $day['commission'] += (float) $row->commission;
            } else {
                $day['returns'] += (float) $row->total;
            }
            foreach (['revenue', 'tax', 'total', 'cost'] as $field) {
                $day[$field] = round($day[$field] + $sign * (float) $row->{$field}, 2);
            }
            $days[$date] = $day;
        }

        return array_values($days);
    }

    /** @param  list<array<string, mixed>>  $days */
    private function sum(array $days): array
    {
        $total = ['orders' => 0, 'revenue' => 0.0, 'tax' => 0.0, 'total' => 0.0, 'cost' => 0.0, 'commission' => 0.0, 'returns' => 0.0];
        foreach ($days as $day) {
            foreach ($total as $field => $value) {
                $total[$field] = $field === 'orders' ? $value + $day[$field] : round($value + $day[$field], 2);
            }
        }

        return $total;
    }

    private function salesReport(array $keys, string $from, string $to): array
    {
        $days = $this->salesByDay($keys, $from, $to);
        $strip = static fn (array $row): array => array_diff_key($row, ['cost' => 0, 'commission' => 0]);

        return ['totals' => $strip($this->sum($days)), 'rows' => array_map($strip, $days)];
    }

    /** Best sellers by revenue, net of returns, one joined query; cost and margin only for money viewers. */
    private function productRows(array $keys, string $from, string $to, bool $canSeeMoney): array
    {
        $sign = "CASE WHEN orders.order_type = 'return' THEN -1 ELSE 1 END";

        return $this->applyFilters(OrderItem::query()->join('orders', 'orders.order_id', '=', 'order_items.order_id'), [
            ...$keys,
            'orders.status' => 'confirmed',
            'orders.order_date >=' => $from,
            'orders.order_date <=' => $to,
        ])
            ->selectRaw("order_items.product_id, MAX(order_items.product_name) AS product_name, SUM({$sign} * order_items.quantity) AS quantity, SUM({$sign} * order_items.line_total) AS revenue, SUM({$sign} * order_items.quantity * order_items.unit_cost) AS cost")
            ->groupBy('order_items.product_id')
            ->orderByDesc('revenue')
            ->limit(self::TOP_ROWS)
            ->toBase()
            ->get()
            ->map(static function (object $row) use ($canSeeMoney): array {
                $revenue = round((float) $row->revenue, 2);
                $cost = round((float) $row->cost, 2);

                return [
                    'product_id' => (int) $row->product_id,
                    'product_name' => $row->product_name,
                    'quantity' => round((float) $row->quantity, 3),
                    'revenue' => $revenue,
                    ...($canSeeMoney ? [
                        'cost' => $cost,
                        'margin' => round($revenue - $cost, 2),
                        'margin_percent' => $revenue > 0 ? round(($revenue - $cost) * 100 / $revenue, 1) : null,
                    ] : []),
                ];
            })
            ->all();
    }

    /** Booked basis: sales on confirm, less returns, cost of goods frozen at sale, expenses by category, commission. */
    private function profitAndLoss(int $clientId, int $businessId, string $from, string $to): array
    {
        $sales = $this->sum($this->salesByDay(['orders.client_id' => $clientId, 'orders.business_id' => $businessId], $from, $to));
        $expenses = $this->applyFilters(Expense::query(), [
            'client_id' => $clientId,
            'business_id' => $businessId,
            'expense_date >=' => $from,
            'expense_date <=' => $to,
        ])
            ->selectRaw('expense_category, SUM(amount - tax_amount) AS total')
            ->groupBy('expense_category')
            ->orderByDesc('total')
            ->toBase()
            ->get()
            ->map(static fn (object $row): array => ['category' => $row->expense_category, 'total' => round((float) $row->total, 2)])
            ->all();
        $expenseTotal = round(array_sum(array_column($expenses, 'total')), 2);
        $grossMargin = round($sales['revenue'] - $sales['cost'], 2);

        return [
            'basis' => 'booked',
            'revenue' => $sales['revenue'],
            'cost_of_goods' => $sales['cost'],
            'gross_margin' => $grossMargin,
            'expenses' => $expenses,
            'expense_total' => $expenseTotal,
            'commission' => $sales['commission'],
            'net_profit' => round($grossMargin - $expenseTotal - $sales['commission'], 2),
        ];
    }

    /** Output GST (sales less returns) and input GST (received purchases, expense bills) per rate; three grouped queries. */
    private function gstSummary(int $clientId, int $businessId, string $from, string $to): array
    {
        $sign = "CASE WHEN orders.order_type = 'return' THEN -1 ELSE 1 END";
        $output = $this->applyFilters(OrderItem::query()->join('orders', 'orders.order_id', '=', 'order_items.order_id'), [
            'orders.client_id' => $clientId,
            'orders.business_id' => $businessId,
            'orders.status' => 'confirmed',
            'orders.order_date >=' => $from,
            'orders.order_date <=' => $to,
        ])
            ->selectRaw("order_items.tax_rate AS rate, SUM({$sign} * order_items.line_total) AS taxable, SUM({$sign} * order_items.tax_amount) AS tax")
            ->groupBy('order_items.tax_rate')
            ->orderBy('order_items.tax_rate')
            ->toBase()
            ->get();

        $input = $this->applyFilters(PurchaseItem::query()->join('purchases', 'purchases.purchase_id', '=', 'purchase_items.purchase_id'), [
            'purchases.client_id' => $clientId,
            'purchases.business_id' => $businessId,
            'purchases.purchase_type' => 'purchase',
            'purchases.status' => 'received',
            'purchases.purchase_date >=' => $from,
            'purchases.purchase_date <=' => $to,
        ])
            ->selectRaw('purchase_items.tax_rate AS rate, SUM(purchase_items.line_total) AS taxable, SUM(purchase_items.tax_amount) AS tax')
            ->groupBy('purchase_items.tax_rate')
            ->orderBy('purchase_items.tax_rate')
            ->toBase()
            ->get();

        $expenseTax = round((float) $this->applyFilters(Expense::query(), [
            'client_id' => $clientId,
            'business_id' => $businessId,
            'expense_date >=' => $from,
            'expense_date <=' => $to,
        ])->sum('tax_amount'), 2);

        $byRate = static fn (Collection $rows): array => $rows
            ->map(static fn (object $row): array => ['rate' => (float) $row->rate, 'taxable' => round((float) $row->taxable, 2), 'tax' => round((float) $row->tax, 2)])
            ->all();
        $outputRows = $byRate($output);
        $inputRows = $byRate($input);
        $outputTax = round(array_sum(array_column($outputRows, 'tax')), 2);
        $inputTax = round(array_sum(array_column($inputRows, 'tax')) + $expenseTax, 2);

        return [
            'output' => $outputRows,
            'input' => $inputRows,
            'expense_tax' => $expenseTax,
            'output_tax' => $outputTax,
            'input_tax' => $inputTax,
            'net_payable' => round($outputTax - $inputTax, 2),
        ];
    }

    /** Stock on hand at today's weighted-average cost, per warehouse, plus the most valuable products. */
    private function stockValuation(int $clientId, int $businessId): array
    {
        $base = fn () => $this->applyFilters(Stock::query()->join('products', 'products.product_id', '=', 'stocks.product_id'), [
            'stocks.client_id' => $clientId,
            'stocks.business_id' => $businessId,
            'stocks.quantity >' => 0,
        ]);

        $byWarehouse = $base()
            ->selectRaw('stocks.warehouse_id, SUM(stocks.quantity * products.cost_price) AS value, COUNT(*) AS products')
            ->groupBy('stocks.warehouse_id')
            ->toBase()
            ->get();
        $warehouseNames = $this->applyFilters(Warehouse::query(), ['warehouse_id' => $byWarehouse->pluck('warehouse_id')->all()])->pluck('name', 'warehouse_id');

        $products = $base()
            ->selectRaw('stocks.product_id, MAX(products.name) AS product_name, SUM(stocks.quantity) AS quantity, MAX(products.cost_price) AS cost_price, SUM(stocks.quantity * products.cost_price) AS value')
            ->groupBy('stocks.product_id')
            ->orderByDesc('value')
            ->limit(self::TOP_ROWS)
            ->toBase()
            ->get();

        $warehouses = $byWarehouse->map(static fn (object $row): array => [
            'warehouse_id' => (int) $row->warehouse_id,
            'warehouse_name' => $warehouseNames[$row->warehouse_id] ?? null,
            'products' => (int) $row->products,
            'value' => round((float) $row->value, 2),
        ])->all();

        return [
            'total' => round(array_sum(array_column($warehouses, 'value')), 2),
            'warehouses' => $warehouses,
            'rows' => $products->map(static fn (object $row): array => [
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'quantity' => round((float) $row->quantity, 3),
                'cost_price' => round((float) $row->cost_price, 2),
                'value' => round((float) $row->value, 2),
            ])->all(),
        ];
    }

    /** Who owes the business (largest first); what the business owes only for money viewers. */
    private function dues(int $clientId, int $businessId, bool $canSeeMoney): array
    {
        $list = fn (string $operator, string $direction) => $this->applyFilters(Party::query(), [
            'client_id' => $clientId,
            'business_id' => $businessId,
            "balance_amount {$operator}" => 0,
        ])
            ->orderBy('balance_amount', $direction)
            ->limit(100)
            ->get(['party_id', 'name', 'phone', 'is_customer', 'is_supplier', 'is_referrer', 'balance_amount'])
            ->map(static fn (Party $party): array => [...$party->only(['party_id', 'name', 'phone', 'is_customer', 'is_supplier', 'is_referrer']), 'amount' => round(abs((float) $party->balance_amount), 2)])
            ->all();

        $receivable = $list('>', 'desc');

        return [
            'receivable' => $receivable,
            'receivable_total' => round(array_sum(array_column($receivable, 'amount')), 2),
            ...($canSeeMoney ? (function () use ($list): array {
                $payable = $list('<', 'asc');

                return ['payable' => $payable, 'payable_total' => round(array_sum(array_column($payable, 'amount')), 2)];
            })() : []),
        ];
    }

    /** Who brought whom: customers per referrer, and what those customers bought in the period. Record only, nothing earned. */
    private function referrals(int $clientId, int $businessId, string $from, string $to): array
    {
        $keys = ['client_id' => $clientId, 'business_id' => $businessId];
        $referred = $this->applyFilters(Party::query(), [...$keys, 'referred_by_party_id !=' => null])->get(['party_id', 'referred_by_party_id']);
        if ($referred->isEmpty()) {
            return ['rows' => []];
        }

        $salesByCustomer = $this->applyFilters(Order::query(), [
            ...$keys,
            'order_type' => 'sale',
            'status' => 'confirmed',
            'customer_party_id' => $referred->pluck('party_id')->all(),
            'order_date >=' => $from,
            'order_date <=' => $to,
        ])
            ->selectRaw('customer_party_id, COUNT(*) AS orders, '.str_replace('orders.', '', self::REVENUE_SQL).' AS revenue')
            ->groupBy('customer_party_id')
            ->toBase()
            ->get()
            ->keyBy('customer_party_id');
        $referrerNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $referred->pluck('referred_by_party_id')->unique()->values()->all()])->pluck('name', 'party_id');

        return [
            'rows' => $referred->groupBy('referred_by_party_id')->map(static function (Collection $customers, int $referrerId) use ($salesByCustomer, $referrerNames): array {
                $sales = $customers->map(static fn (Party $customer): ?object => $salesByCustomer[$customer->party_id] ?? null)->filter();

                return [
                    'referrer_party_id' => $referrerId,
                    'referrer_name' => $referrerNames[$referrerId] ?? null,
                    'customers' => $customers->count(),
                    'orders' => (int) $sales->sum('orders'),
                    'revenue' => round((float) $sales->sum('revenue'), 2),
                ];
            })->sortByDesc('revenue')->values()->all(),
        ];
    }

    /**
     * The period as two dates (both included): today, last 7 / 30 days, this month, this financial year or from / to.
     *
     * @return array{0: string, 1: string}
     */
    private function period(int $clientId, array $filters): array
    {
        $today = Carbon::today();

        return match ($filters['period'] ?? 'month') {
            'today' => [$today->toDateString(), $today->toDateString()],
            '7d' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            '30d' => [$today->copy()->subDays(29)->toDateString(), $today->toDateString()],
            'fy' => (function () use ($clientId, $today): array {
                $startMonth = (int) ($this->applyFilters(Client::query(), ['client_id' => $clientId])->value('fy_start_month') ?: 4);
                $start = Carbon::create($today->month >= $startMonth ? $today->year : $today->year - 1, $startMonth, 1);

                return [$start->toDateString(), $today->toDateString()];
            })(),
            'custom' => Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) > self::MAX_DAYS
                ? throw new ApiException('Pick at most one year at a time.', 422)
                : [$filters['from'], $filters['to']],
            default => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
        };
    }

    private function clientId(): int
    {
        return $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);
    }
}
