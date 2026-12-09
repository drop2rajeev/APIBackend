---
name: payment-gateway
description: Use when working on subscriptions, plans, renewals, trial logic or a payment gateway (Razorpay, PayPal, PhonePe, Paytm) in APIBackend. Covers the gateway contract, the payment → subscription flow, idempotency and credential rules.
---

# Subscriptions & payment gateways

Flow and tables: `Document/01-Project-Plan.md` §3, `Document/02-Database-Architecture.md` §3.

## Gateway contract
`App\Contracts\PaymentGatewayContract`: `createOrder(SubscriptionPayment $p): array`, `verify(array $payload): bool`, `handleWebhook(Request $r): ?SubscriptionPayment`, `refund(SubscriptionPayment $p): bool`.
One class per gateway in `app/Services/Payment/Gateways/` (`RazorpayGateway`, `PaypalGateway`). A resolver picks the class by `gateway` key, and only gateways enabled in `SystemConfig::getValue('PAYMENT_GATEWAYS')` are allowed.

## Adding a gateway (PhonePe, Paytm …)
1. New `{Name}Gateway` implementing the contract.
2. Register it in the resolver map.
3. Add `{ enabled, mode, sort }` under `PAYMENT_GATEWAYS` (seeder + migration-free `setValue`).
4. Platform credentials in `.env` / `config/services.php` only (see `system-config-redis`); a client's own gateway keys live in `client_integrations` (`INTEGRATIONS_KEY` encrypter, masked, never logged).
5. Webhook route in `routes/webhooks.php` (no auth, signature-verified, CSRF-free).

## Payment → subscription (one `DB::transaction`)
1. Lock the `subscription_payments` row; if already `paid`, return it (webhook and frontend callback both arrive — must be idempotent; unique `(gateway, gateway_order_id)`).
2. Verify signature / amount / currency against the row, never against the request.
3. Mark `paid`, store `gateway_payment_id`, `response`.
4. Create `subscriptions` row: `starts_at = max(now, businesses.subscription_ends_at)`, `ends_at = starts_at + plan.duration_months`, `plan_id` + `business_id` from the payment, `amount_paid` = paid amount.
5. Update `businesses.subscription_ends_at`; after commit forget `business:{id}:subscription`.
6. Queue the receipt email / platform invoice.

## Trial & expiry
- Subscriptions are **per business**. `plans` is one simple table: each row = tier + `duration_months` + `price` (+ `strike_price`, `max_users`, `max_warehouses`, `features`), INR only. A payment buys a `plan_id` for a `business_id`, always in full (no part payments).
- The client's **first business** gets the trial subscription (`subscription_status = trial`) for the days of the one `plans.is_trial` row (set by the super admin in Plans & prices; off = no trial), its limits and a plan snapshot in `subscriptions.meta`; `clients.trial_used = true`, so no second trial (and `clients.user_id` is unique, so no second client account).
- `EnsureSubscriptionActive` reads Redis only; expired → employees refused for that business, owner read-only with the renew page.
- Daily job: mark expired rows, send reminders at the days in `SUBSCRIPTION.reminder_days`.
- Plan limits (`max_users`, `max_warehouses`, NULL = unlimited) are checked per business when adding an employee / warehouse.
