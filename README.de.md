# WP Lead CRM Messenger

[English](README.md) | Deutsch

## Überblick

WP Lead CRM Messenger ist eine Demo eines individuellen WordPress-Plugins zur Erfassung von Leads, Verwaltung als CRM-Einträge und Synchronisierung mit externen Messenger- und Automatisierungsdiensten.

Dieses Repository ist eine bereinigte Portfolio-Version. Kundenspezifische Daten, Zugangsdaten, produktive Endpunkte und proprietäre Inhalte wurden entfernt oder durch Demo-Werte ersetzt.

## Meine Rolle

Ich habe die Plugin-Architektur, den Lead-Workflow, die WordPress-Adminoberfläche, den AJAX-Erfassungsprozess, REST/Webhook-Endpunkte und Integrationsadapter im Rahmen kommerzieller WordPress-Entwicklung umgesetzt.

## Hauptfunktionen

- Lead-CRM auf Basis eines Custom Post Type.
- AJAX Lead Capture mit Nonce-Prüfung und strukturierten Metadaten.
- REST API Endpunkte für Messenger- und Call-Tracking-Webhooks.
- PHP-OOP-Schicht für Repository, Einstellungen, Outbox, Messenger-Clients und Relay-Endpunkte.
- Admin UI für Lead-Status, Manager-Zuweisung, fehlgeschlagene Jobs und Integrationsparameter.
- Bereinigter Cloudflare-Worker-Relay als Beispiel für externe Token-Verwaltung.

## Technologie-Stack

PHP, WordPress Plugin API, REST API, AJAX, JavaScript, Cloudflare Workers, Telegram/MAX-ähnliche Messenger-Adapter, Webhook-Integrationen.

## Was dieses Repository zeigt

- Entwicklung eines eigenständigen WordPress-Plugins statt einfacher Theme-Formulare.
- Wartbare PHP-OOP-Struktur innerhalb von WordPress.
- Klare Integrationsgrenzen für Messenger, Analytics und Call Tracking.
- Sichere Portfolio-Bereinigung mit Platzhaltern statt realer Zugangsdaten.

## Architektur / Implementation

- `lead-crm-messenger.php` startet das Plugin.
- `src/Repository.php` verwaltet Lead-Speicherung, AJAX-Erfassung, Dublettenlogik und CRM-Metadaten.
- `src/Webhooks.php` stellt REST-Webhooks bereit.
- `src/Outbox.php` kapselt Queue-, Retry- und Fehlerlogik.
- `src/Admin.php` rendert CRM- und Integrationsoberflächen.
- `cloudflare/` enthält einen bereinigten Relay-Adapter.

## Setup

1. Repository nach `wp-content/plugins/wp-lead-crm-messenger` kopieren.
2. Plugin im WordPress-Adminbereich aktivieren.
3. Demo-Werte in den Plugin-Einstellungen eintragen.
4. Für Relay-Tests `.env.example` als Vorlage für den Secret Store verwenden.

Es sind keine echten Bot-Tokens, OAuth-Tokens, Webhook-Secrets, Chat-IDs, Kundendaten, privaten Domains oder produktiven Endpunkte enthalten.

## Screenshots

Screenshots sind nicht enthalten, weil die ursprünglichen Adminansichten kommerziellen Kundenkontext enthielten. Für GitHub sollten neue Screenshots aus einer synthetischen Demo-Installation erstellt werden.

## Hinweise

Dies ist ein Portfolio-/Demo-Repository und keine produktionsfertige Integration. Relay-Adapter und externe Dienste sollten vor Tests mit frischen Demo-Zugangsdaten geprüft werden.
