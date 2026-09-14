=== Lead CRM Messenger ===
Contributors: bogdan
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.4.3
License: GPLv2 or later

CRM for website leads with Telegram/MAX client chats and one Telegram forum topic per lead.

== Features ==

* Private lead records in WordPress.
* Existing design-interera AJAX forms remain compatible.
* Public REST endpoint protected by X-Lead-CRM-Key for other themes and form plugins.
* Telegram and MAX deep links bind a client chat to a lead.
* A separate Telegram forum topic is created for every lead.
* Signed inline buttons claim a lead and change its status.
* Manager replies in a topic are delivered to the client's original messenger.
* Client replies return to the same manager topic and WordPress history.
* Optional mapping between a Telegram manager ID and a WordPress user.
* Multi-site routing through the bundled Cloudflare Worker.
* Automatic site registration and isolated client/group routes through Durable Objects.
* Worker Relay mode for hosting without outbound HTTPS.
* Durable WordPress outbox with retries and duplicate-send protection.
* Gudok call webhooks create or update leads and notify the correct Telegram topic.

== Installation ==

1. Upload and activate lead-crm-messenger.zip.
2. Open CRM - Заявки > Настройки.
3. Keep Worker Relay selected. The shared Worker URL, bot usernames and registration key are already filled.
4. Change Site key only for another project. Confirm the public HTTPS URL and save.
5. Copy the generated /crm_register command and send it once in the General topic of this site's manager supergroup.
6. Submit a test lead, open the returned messenger link, press Start and verify the created manager topic.

Telegram/MAX tokens and global webhooks are stored in Cloudflare Worker. WordPress does not call messenger APIs in Relay mode.

== Existing design-interera theme ==

The plugin disables the old lead CRM callbacks at runtime and keeps the existing
design_interera_submit_lead AJAX contract. No theme file needs to be deleted.

== Security ==

Rotate any bot tokens and webhook keys that were previously pasted into chats or
committed to source control. Do not hard-code secrets in worker.js.

== Changelog ==

= 1.4.2 =
* Repeated Gudok calls no longer enqueue a redundant unchanged manager-card update.
* Telegram's harmless "message is not modified" response is acknowledged without retries.

= 1.4.1 =
* Gudok connection tests no longer fail when their demonstration destination number differs from the configured project number.

= 1.4.0 =
* Added protected Gudok webhook routing through Cloudflare Worker.
* Added call deduplication, recent-phone lead matching, recordings, call details and Telegram topic notifications.

= 1.3.2 =
* Fixed a WordPress admin-menu collision that could incorrectly return 403 on the allowed CRM lead list for restricted managers.

= 1.3.1 =
* Restricted lead-manager roles to CRM leads only, including direct URL access and admin toolbar/menu cleanup.
* Migrated legacy `lead_manager` users away from inherited post and theme capabilities.
* Metrika synchronization now repairs damaged names of existing CRM goals without replacing their IDs or statistics.

= 1.3.0 =
* Added Yandex Metrika ClientID capture and CRM status offline conversions through Worker Relay.
* Added automatic counter detection, connection diagnostics, and editable status-to-goal mapping.

= 1.2.0 =

* Added Worker Relay mode with signed WordPress outbox leasing.
* Added signed Telegram group registration without Worker edits.
* Added Worker-side Telegram/MAX delivery, cron fallback and idempotency records.
* Preserved Direct mode, existing leads, settings and legacy routes.
