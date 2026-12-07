---
name: notifications
description: Use when sending, logging or listing notifications (email, push, WhatsApp, SMS) in APIBackend, adding a channel or provider, or building the client-panel notification bell.
---

# Notifications

Design: `Document/03-Platform-Architecture.md` §4. Table: `notifications` in `Document/02-Database-Architecture.md`.

## Sending
- Everything sends through `App\Handlers\NotifyHandler` as `$this->notifyHandler->notifyEmail(subject, to, body, cc, bcc, from, isHtml, replace, attachments, event, secret, person, queue)`, `->notifySms(to, message, replace, event, secret, person, queue)`, `->notifyWhatsapp(...)` (same) and `->notifyPush(person, title, message, payload, replace, event, queue)` (trait `UsesHandlers`); never a provider directly. Default is the queue (`queue: true`, `notifications` queue, `afterCommit()`, payload encrypted); `queue: false` sends now. Every message is one `notifications` row from the moment it is asked for (`queued`); the same row becomes `sent` / `failed` in one UPDATE (attempt_count, provider, error). `secret:` is masked in the row and in the error. Outside production mail goes only to `MAIL_TEST_TO`. Channels are private methods of the handler (`sendEmail`, `sendSms`, `sendWhatsapp`, `sendPush`); SMS / WhatsApp go through Twilio or the `log` provider, push through FCM HTTP v1 (JWT signed with openssl, token cached 50 min, devices in parallel via `Http::pool`, tokens FCM reports dead are cleared).
- Texts come only from the `templates` table via the placeholder-only renderer (`{{key}}` from a fixed list, `@if(key)`, `@items`; never Blade, never eval). OTP / verify email / password reset use platform templates only — clients cannot copy them.
- Channels = event defaults (`NOTIFICATION_EVENTS`) ∩ enabled platform-wide (`NOTIFICATION_CHANNELS`) ∩ business/user preference.
- One bulk insert into `notifications` (`status = queued`), then one `SendNotificationJob` per row on the `notifications` queue, `afterCommit()`.
- The job resolves the driver through `NotificationChannelContract` (`EmailChannel`, `PushChannel`, `WhatsAppChannel`, `SmsChannel`) and updates `status`, `provider`, `provider_message_id`, `error`, `attempts`, `sent_at`.
- **Every** notification on every channel is logged, success or failure. Never send without a row.

## Admin notifications (admin panel bell)
- `NotifyHandler::notifyAdmins(event, title, body, payload)` writes one push row per active, verified admin (`notifications.admin_id`) and queues delivery on `notifications` (afterCommit).
- Triggers live on the models (`Client::created`, `SubscriptionPayment` created / updated to `paid`), so every flow notifies exactly once.
- Devices = Sanctum sign-ins: `personal_access_tokens.push_token` (+ device type / name), sent at login. Admin push goes only to live tokens whose `tokenable_type` is `App\Models\Admin` (a user token with the same numeric id never matches); no devices table.
- No device or FCM not configured → the row is `failed` with the reason, but the bell still shows it. Invalid tokens (FCM 404 / UNREGISTERED) are deleted.
- The Firebase JS SDK is lazy-loaded only when FCM is configured and push is enabled — keep it that way (lightweight).

## Push
- One row per user; the job fans out to the user's live (not expired) `personal_access_tokens.push_token` values (FCM HTTP v1) and stores per-device results in `meta`; clear tokens FCM marks invalid.
- Increment Redis `user:{id}:unread_push` on send.

## Client panel
- Shows **only `channel = push`** for the logged-in user: cursor-paginated list, unread count (Redis), mark read / mark all read (reset the Redis counter).
- Email, WhatsApp and SMS rows are visible only to the super admin (delivery log).

## Providers
- Push: FCM (`token_uri` fixed to `https://oauth2.googleapis.com/token`, access-token cache key per integration). SMS and WhatsApp: Twilio, MSG91, Gupshup — one driver class each behind `SmsProviderContract` / `WhatsAppProviderContract`.
- Active provider + fallback per channel come from `NOTIFICATION_CHANNELS`; after retries on the active one, retry once on the fallback and record the delivering provider.

## Retention
Rows older than `NOTIFICATION_RETENTION_DAYS` (default 60) are deleted by a queued sweep at most once a day, started from the write path (`Cache::add` lock), through `deleteInBatches()`.

## Adding a channel or provider
New class implementing the channel/provider contract + entry in `NOTIFICATION_CHANNELS`; platform credentials only in `.env` → `config/services.php`; a client's own credentials in `client_integrations` (`INTEGRATIONS_KEY` encrypter, masked, never logged).
- Platform SMS: +91 only, per-IP and global daily caps with an admin alert; phone OTP only after the email is verified; the `log` provider is refused in production.
