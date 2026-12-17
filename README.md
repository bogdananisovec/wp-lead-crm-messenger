# WP Lead CRM Messenger

A WordPress plugin that brings website enquiries, messenger conversations and call events into one manager workflow.

[Deutsch](README.de.md) · [Developer portfolio](https://bohdan-anisovets.com/) · [View project](https://bohdan-anisovets.com/projects/crm/)

![Project preview](docs/preview-1.webp)

![Project preview](docs/preview-2.webp)

## My contribution

I developed the plugin, WordPress admin screens, lead lifecycle and messenger/Worker integration. The original system is used on multiple websites.

## Features

- Lead records with status, responsible manager and conversation history.
- Telegram manager topics, two-way text conversations and ownership claiming.
- Telegram/MAX, Gudok call events, REST intake and Metrika status events.
- Signed relay registration, queued delivery, retries and duplicate protection.

## Stack and structure

PHP, WordPress REST API, JavaScript, Cloudflare Workers / Durable Objects

`src/` contains PHP services; `cloudflare/` contains the relay; `tests/` covers domain rules and mocked routing.

## Local setup

1. Use a separate WordPress installation with PHP 8.2 or newer.
2. Copy this repository into `wp-content/plugins/wp-lead-crm-messenger` and activate it.
3. Configure your own relay URL and fresh test credentials in CRM settings. The public package has no preconfigured bot or registration secret.
4. Follow [Worker setup](cloudflare/README.md) for an isolated test relay.

## Validation

`php tests/run.php`

`node tests/worker-router.mjs`

`php tests/outbox-lease.php` (requires SQLite3). Tests conditional SQL with competing callbacks, expired leases and reassignment. Processing claims expire after five minutes. External provider side effects still require retry-safe handling.

WordPress integration tests require a separate configured WordPress database; do not run them against customer data.

## Scope of this public copy

The included screenshots are illustrative UI presentations with synthetic data, not production customer records. Manager-to-client photo/document delivery is not implemented. External messenger and call-provider delivery requires separate integration testing.

This is a standalone portfolio source copy. Production databases, credentials, customer records and local runtime data are excluded. Third-party packages and assets retain their respective rights; their inclusion does not imply authorship.
