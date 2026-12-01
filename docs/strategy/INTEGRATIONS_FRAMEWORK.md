# Integrations framework (v1, in-process)

Implements research 07 section 3.4 and strategic assessment D3. Administrators configure optional integrations in **Settings > Integrations**; nothing is hardcoded per organisation, nothing is a paid service, and no core flow depends on any of them.

## Principles

- **Optional by construction.** Core code never calls a connector. It publishes an event; a worker delivers it later. If every integration is down, check-ins, jobs, approvals and protection commands behave exactly as before.
- **Capability-typed.** Core knows `Notifier`, `SiemSink`, `WebhookSink` (namespace `App\Integrations\Contracts`), never a vendor.
- **Secrets encrypted and write-only.** Fields marked `x-secret` are stored in `connector_instances.secrets` using Laravel's `encrypted:array` cast (APP_KEY). After saving they are never rendered, serialised (`$hidden`), audited, or returned to the browser; the form shows only "Saved - leave blank to keep". Connector error text is scrubbed of secret values before it is stored.
- **Everything audited** via `AuditLogger`: `integration.created|updated|enabled|disabled|deleted|tested`, `integration.routing.updated`, `integration.outbox.retried|dead`, `settings.organization.updated`. Audit payloads carry config values and `secrets_set` flags, never secrets.
- **Tenant-aware.** `connector_instances`, `integration_routes`, `integration_outbox` have a nullable `tenant_id` (and `scope`, `platform` today) and use `BelongsToTenant`.

## Pieces

| Piece | Where |
|---|---|
| Contracts: `Connector`, `Manifest`, `Health`, `Outcome`, `ConnectorContext`, `ConnectorEvent`, `Notifier`, `SiemSink`, `WebhookSink` | `app/Integrations/Contracts` |
| Registry (auto-discovers `app/Integrations/Connectors/*Connector.php`, plus `register()`) | `app/Integrations/ConnectorRegistry.php` |
| Schema subset validator, SSRF guard | `app/Integrations/Support/{SchemaValidator,SafeUrl}.php` |
| Built-in connectors | `app/Integrations/Connectors/{Smtp,Webhook,Syslog}Connector.php` (+ `Transport/` seams for tests) |
| Instance CRUD, test, secrets | `app/Services/Integrations/ConnectorManager.php` |
| Health state machine, circuit breaker | `app/Services/Integrations/HealthMonitor.php` |
| Router (event type to connectors) and outbox writer | `app/Services/Integrations/NotificationRouter.php` |
| Delivery worker (retry, back-off, dead-letter) | `app/Services/Integrations/OutboxDispatcher.php`, `DeliverIntegrationOutboxJob`, `dms:integrations:deliver` |
| Scheduled probes | `dms:integrations:health` (every 5 min), delivery every minute (`routes/console.php`) |
| Domain-event hooks | `app/Providers/IntegrationsServiceProvider.php` |
| UI | `routes/integrations.php`, `IntegrationsController`, `OrganizationSettingsController`, `resources/views/admin/integrations/*`, `admin/settings-organization.blade.php` |
| Tables | `connector_instances`, `integration_routes`, `integration_outbox` (migration `2026_12_01_120000_...`), permission `settings.manage` (`2026_12_01_120100_...`) |

## Health states and circuit breaker

`disabled` (kill switch) > `unconfigured` (required settings missing) > `degraded` (last check or delivery failed) > `enabled` (healthy). Failures back off 5, 10, 20, 40, then 60 minutes (cap). After 3 consecutive failures the circuit opens: deliveries for that connector pause (rows stay queued, no attempt is burned) until the next probe succeeds. Disabling never deletes configuration, secrets, routes, or queued outbox rows; enabling resumes delivery.

## Outbox semantics

`NotificationRouter::publish()` writes only to the local database, so inside a transaction the outbox row commits or rolls back with the domain event. It never throws and never touches the network. `(connector_instance_id, event_key)` is unique, so republishing the same event is a no-op. The worker claims a row, calls the capability interface, then marks it `delivered`, schedules a retry (30 s doubling, cap 1 h), or marks it `dead` after 8 attempts or a non-retryable outcome (for example HTTP 4xx). Dead rows show in the delivery log with a Retry button. Delivered rows are pruned after 14 days.

Wired events (Eloquent `created` hooks, so no change to the services that raise them): `protection.alert` (ProtectionEvent, warning/critical), `security.event` (DeviceSecurityEvent, warning/critical, which includes `checkin_missed`), `approval.requested` (ApprovalRequest, pending). Administrators choose the destinations in "Notification routing". Without a route the hook costs one indexed query.

## Built-in connectors

- **Email (SMTP)**: per-instance host, port, STARTTLS/SSL/none, optional credentials, from, recipients. Uses Symfony Mailer directly, so it does not depend on `MAIL_*`. "Test" sends a real test email.
- **Webhook (HTTPS)**: JSON POST, headers `X-DMS-Event`, `X-DMS-Delivery`, `X-DMS-Timestamp`, `X-DMS-Signature: sha256=hex(HMAC_SHA256(secret, "<timestamp>.<body>"))`. SSRF-safe (`SafeUrl`): https only, no URL credentials, hostname resolved and every address checked, loopback/link-local/metadata always blocked, private ranges blocked unless the admin ticks "allow private network", resolved IP pinned for the request (`CURLOPT_RESOLVE`), redirects not followed. (The security work did not leave a reusable HTTP helper in the tree, so this guard was written here; it is the one to reuse.)
- **Syslog (RFC 5424)** over UDP, TCP or TLS (RFC 6587 octet counting; TLS verifies the collector certificate by default). Structured data id `dms@32473`.

## How to write a connector

1. Create `app/Integrations/Connectors/AcmeConnector.php` implementing `Connector` plus one or more capability interfaces:

```php
final class AcmeConnector implements Connector, Notifier
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'acme', name: 'Acme chat', description: 'Plain-language description shown to admins.',
            category: 'notification', capabilities: ['notifier'],
            schema: [
                'type' => 'object',
                'required' => ['channel', 'token'],
                'additionalProperties' => false,
                'properties' => [
                    'channel' => ['type' => 'string', 'title' => 'Channel', 'maxLength' => 80, 'x-order' => 1],
                    'token'   => ['type' => 'string', 'title' => 'API token', 'x-secret' => true, 'x-order' => 2],
                ],
            ],
        );
    }
    public function health(ConnectorContext $c): Health { /* cheap probe; return Health::ok()/failed('why') */ }
    public function test(ConnectorContext $c): Outcome { /* send a harmless message */ }
    public function notify(ConnectorContext $c, ConnectorEvent $e): Outcome { /* Outcome::delivered() / failed($msg, retryable) */ }
}
```

2. That is all: the registry finds it, the UI form is generated from the schema (supported keywords: `type` string/integer/number/boolean/array, `required`, `enum`, `minLength`, `maxLength`, `minimum`, `maximum`, `pattern`, `format` uri/https-uri/email/hostname, `default`, `additionalProperties:false`; UI hints `title`, `x-help`, `x-placeholder`, `x-order`, `x-secret`).
3. Rules: never throw for expected failures (return `Outcome::failed`); mark 4xx-style permanent errors `retryable: false`; call external URLs only through `SafeUrl::vet()`; read secrets only via `$context->secret()`; take network access through an injectable seam (see `Transport/`) so tests need no network.
4. Test with a fake transport (see `tests/Feature/Integrations/IntegrationsFrameworkTest.php`, `tests/Support/FakeConnector.php`). Modules outside the tree can call `app(ConnectorRegistry::class)->register(Class::class)` from a service provider.

New event types: add to `EventCatalog::all()` and call `NotificationRouter::publish($type, $severity, $title, $body, $data, $stableEventKey, $tenantId)` from the code (or a model hook) that raises it.

## Settings > Organization

Backed by `SettingsService` (`org.name`, `org.support_contact`, `org.timezone`, `org.locale`, and `network.preset_*`). Viewing needs `settings.manage`; saving needs `platform.admin` (platform-level values). The former hardcoded `10.0.0.x` prefills in the DNS/IP policy forms are now admin-editable presets (empty by default, placeholders use the documentation range 192.0.2.0/24).

## AI model capability (`llm_provider`)

`OpenAiCompatibleConnector` implements `App\Integrations\Contracts\LlmProvider` (Ollama, llama.cpp, vLLM, any OpenAI-compatible API, OpenAI itself as one configuration). Core code reaches it only through `App\Ai\LlmGateway`; without an enabled instance DMS runs in "Rule-based mode". New event types `automation.notice` and `ticket.created` were added to `EventCatalog`. See AUTOMATION_AND_AI.md.

## Out of scope for v1

Out-of-process connectors over HTTP/JSON, Composer-packaged modules with signed licences, LDAP/OIDC/Slack/Teams/ticketing connectors, per-tenant instance management UI, metrics export. The manifest and capability split were designed so these slot in without changing core.

## Dependencies and licences

No new Composer dependency. Symfony Mailer (MIT) is already installed through Laravel; the JSON-Schema handling is a small in-tree validator for the subset above (no library licence to track).

## Backup targets and events (BACKUP_AND_DR.md)

New capability `backup_target` (`App\Integrations\Contracts\BackupTarget`: `put`, `listFiles`, `delete`) with the connectors `backup_local`, `backup_s3` (own minimal SigV4 signer, no SDK) and `backup_sftp` (needs the optional MIT library phpseclib, not bundled). They receive only encrypted archives and sidecar manifests and only act on names beginning `dms-backup-`. New event types `backup.failed` and `backup.verify_failed` were added to `EventCatalog`.
