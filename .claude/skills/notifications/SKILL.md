---
name: notifications
description: Use when sending, logging or listing notifications (email, push, WhatsApp, SMS) in APIBackend, adding a channel or provider, or building the client-panel notification bell.
---

# Notifications

Design: `Document/03-Platform-Architecture.md` §4. Table: `notifications` in `Document/02-Database-Architecture.md`.

## Sending
- Everything sends through `App\Handlers\NotificationHandler` as `$this->notificationHandler->notifyEmail(subject, to, body, cc, bcc, from, emailType, replace, attachments, async, event, secret)`, `->notifySms(to, message, replace, async, event, secret)`, `->notifyPush(title, body, adminIds, data, link, replace, async, event)` (trait `UsesHandlers`); never a channel or provider directly. Default is the queue (`async: true`); `notify()` sends now. Every message is a `notifications` row from the moment it is asked for (`queued`), and the same row becomes `sent` / `failed` (attempts, provider, error). `secret:` (an OTP) is masked in the row; the queued payload is encrypted. Outside production mail goes only to `MAIL_TEST_TO`.
- Texts come only from the `templates` table via the placeholder-only renderer (`{{key}}` from a fixed list, `@if(key)`, `@items`; never Blade, never eval). OTP / verify email / password reset use platform templates only — clients cannot copy them.
- Channels = event defaults (`NOTIFICATION_EVENTS`) ∩ enabled platform-wide (`NOTIFICATION_CHANNELS`) ∩ business/user preference.
- One bulk insert into `notifications` (`status = queued`), then one `SendNotificationJob` per row on the `notifications` queue, `afterCommit()`.
- The job resolves the driver through `NotificationChannelContract` (`EmailChannel`, `PushChannel`, `WhatsAppChannel`, `SmsChannel`) and updates `status`, `provider`, `provider_message_id`, `error`, `attempts`, `sent_at`.
- **Every** notification on every channel is logged, success or failure. Never send without a row.

## Admin notifications (admin panel bell)
- `NotificationHandler::notifyAdmins(event, title, body, payload)` writes one push row per active, verified admin (`notifications.admin_id`) and queues delivery on `notifications` (afterCommit).
- Triggers live on the models (`Client::created`, `SubscriptionPayment` created / updated to `paid`), so every flow notifies exactly once.
- Devices = API sign-ins: `oauth_access_tokens.push_token` (+ device_id / type / name), sent at login. Admin push goes to live sign-ins of an app whose provider is `admins` (never a users-app token with the same numeric id); no devices table. The temporary Blade panel has no browser push.
- No device or FCM not configured → the row is `failed` with the reason, but the bell still shows it. Invalid tokens (FCM 404 / UNREGISTERED) are deleted.
- The Firebase JS SDK is lazy-loaded only when FCM is configured and push is enabled — keep it that way (lightweight).

## Push
- One row per user; the job fans out to the user's non-revoked `oauth_access_tokens.push_token` values (FCM HTTP v1) and stores per-device results in `meta`; clear tokens FCM marks invalid.
- Increment Redis `user:{id}:unread_push` on send.

## Client panel
- Shows **only `channel = push`** for the logged-in user: cursor-paginated list, unread count (Redis), mark read / mark all read (reset the Redis counter).
- Email, WhatsApp and SMS rows are visible only to the super admin (delivery log).

## Providers
- Push: FCM (`token_uri` fixed to `https://oauth2.googleapis.com/token`, access-token cache key per integration). SMS and WhatsApp: Twilio, MSG91, Gupshup — one driver class each behind `SmsProviderContract` / `WhatsAppProviderContract`.
- Active provider + fallback per channel come from `NOTIFICATION_CHANNELS`; after retries on the active one, retry once on the fallback and record the delivering provider.

## Retention
`app:housekeeping` deletes rows older than `APP_SETTINGS.retention.notifications_days` (180), 1000 per batch.

## Adding a channel or provider
New class implementing the channel/provider contract + entry in `NOTIFICATION_CHANNELS`; platform credentials only in `.env` → `config/services.php`; a client's own credentials in `client_integrations` (`INTEGRATIONS_KEY` encrypter, masked, never logged).
- Platform SMS: +91 only, per-IP and global daily caps with an admin alert; phone OTP only after the email is verified; the `log` provider is refused in production.
