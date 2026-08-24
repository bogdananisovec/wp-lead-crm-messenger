# Cloudflare Worker setup

Deploy all `.mjs` files plus `worker.js` as an ES module Worker.

The Worker stores each site, client, manager group, and completed job in
SQLite-backed Durable Objects. In Relay mode WordPress registers through a
signed `/crm_register` Telegram command, so adding another site does not require
editing or redeploying the Worker.

Gudok webhooks use a per-site signed URL generated on the WordPress settings
page. Configure that URL in the matching Gudok project and select `POST`.

Configure these Worker variables/secrets:

- `DEFAULT_SITE_KEY`: usually `main`.
- `TELEGRAM_WEBHOOK_SECRET`: copy **Worker Telegram secret** from the plugin. All sites sharing one bot and Worker must use the same value.
- `REGISTRATION_SECRET`: one shared random key entered in every trusted plugin installation as **Ключ регистрации Worker**.
- `TELEGRAM_BOT_TOKEN`: shared Telegram bot token used only by Worker.
- `MAX_BOT_TOKEN`: shared MAX bot token used only by Worker.
- `MAX_WEBHOOK_SECRET`: verifies incoming MAX webhook requests.
- `YANDEX_METRIKA_READ_TOKEN`: OAuth token with `metrika:read` access.
- `YANDEX_METRIKA_WRITE_TOKEN`: OAuth token with `metrika:write` or offline-data upload access.
- `SITE_ROUTES_JSON`: optional legacy fallback mapping site keys to Telegram endpoints.
- `SITE_AUTH_HEADERS_JSON`: optional secret JSON object mapping protected staging site keys to a complete `Authorization` header. Omit it for public sites.

Set the registration secret once for the Worker:

```bash
npx wrangler secret put REGISTRATION_SECRET --env local
```

Example (replace every URL and key):

```json
{
  "main": "https://example.com/wp-json/lead-crm/v1/telegram?key=REPLACE_ME",
  "moskva": "https://moskva.example.com/wp-json/lead-crm/v1/telegram?key=REPLACE_ME"
}
```

For a staging origin protected by HTTP Basic Auth, store the header as a secret
instead of putting credentials in `SITE_ROUTES_JSON` or source code:

```json
{
  "local": "Basic BASE64_USERNAME_COLON_PASSWORD"
}
```

Telegram callback updates and messenger start payloads contain `site_key`.
The Worker then remembers the client or manager group and forwards subsequent
messages only to that site's WordPress endpoint. Unknown messages are not
broadcast.

Deploy Worker before plugin 1.3.0. Configure one global Telegram webhook and one
MAX subscription on Worker. In each WordPress site save Relay settings and send
its generated `/crm_register` command in that site's manager supergroup. Do not
enable WordPress `getUpdates` polling while the Telegram webhook is active.
