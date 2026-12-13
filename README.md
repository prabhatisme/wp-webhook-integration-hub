# WordPress Webhook Integration Hub

Send signed WordPress and WooCommerce events to five connector modes, accept authenticated CRM events, and diagnose or replay failed deliveries from WP Admin or WP-CLI. Save hooks write to a durable queue so receiver latency stays out of the publishing and order-status request.

Requires WordPress 6.6+ and PHP 8.2+. WooCommerce and Action Scheduler are optional. Activate per site on multisite.

## Architecture

```mermaid
flowchart LR
    WP[Published post save] --> E[Allowlisted event snapshot]
    WC[WooCommerce status change] --> E
    CRM[CRM client] -->|WordPress Application Password| REST[POST /wh-hub/v1/ingest]
    REST --> E
    E -->|One row per subscribed endpoint| DB[(Delivery log and queue)]
    AS[Action Scheduler or WP-Cron] --> Worker[Worker with atomic expiring claims]
    DB <--> Worker
    Worker --> Map[Connector maps payload]
    Map -->|Signed HTTPS POST| Dest[Destination]
    Admin[WP Admin and WP-CLI] -->|Inspect or replay| DB
```

| Event | Source | Payload data |
| --- | --- | --- |
| `post.saved` | A published WordPress post is saved | Post ID, sanitized title, operation |
| `order.status_changed` | WooCommerce status hook | Order ID and previous and new statuses |
| `crm.updated` | Authenticated REST ingest | External record ID and status |
| `hub.test` | Admin or WP-CLI | Empty data array |

Each envelope carries `id`, `type`, `occurred_at` in UTC, and `data`. The log stores the canonical event envelope and latest attempt summary. A connector can change the wire format.

The worker polls once per minute and claims rows atomically. Transport errors, HTTP 429 and HTTP 5xx get up to three retries, due after 60, 120, and 240 seconds. Scheduler cadence or queue backlog can delay an attempt past its due time. Other unsuccessful outcomes go to the dead-letter state immediately. After a worker exits mid-attempt, its claim expires in two minutes. A stale worker cannot finalize a reclaimed row. Completed and failed rows expire after 30 days.

Deliveries have at-least-once semantics. Retries and manual replay preserve the event ID, and each attempt has a newly computed signature and timestamp. Changing a URL or connector invalidates queued deliveries for the previous receiver. To resend to a new destination, generate a fresh source event. A signing secret can be rotated without invalidating pending events. Deactivation stops the scheduler and preserves endpoint configuration and history.

## Quickstart

With Docker running, start a local instance from the project root. [WordPress wp-env documentation](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/)

```sh
npx @wordpress/env start
npx @wordpress/env run cli wp plugin activate wp-webhook-integration-hub
```

1. Sign in at `http://localhost:8888/wp-admin/` with the wp-env development account and open **Settings → Webhook Hub**.
2. Add a public HTTPS receiver that you control, select a connector and events, and enter a shared secret using 32–256 letters, numbers, hyphens, or underscores if the receiver verifies signatures. A blank secret generates one for signing; the UI does not reveal it.
3. Click **Queue test**, then run a due worker or wait for normal scheduling. The delivery table shows the HTTP status, latency, payload preview, and replay action for failed deliveries.

```sh
npx @wordpress/env run cli wp cron event run wh_hub_process_deliveries
npx @wordpress/env run cli wp wh-hub health
```

For a regular WordPress install, copy this directory into `wp-content/plugins/wp-webhook-integration-hub` and activate it. The plugin ships with a PSR-4 loader and has no runtime Composer dependency.

## Connectors

| Connector | Receiver setup and output |
| --- | --- |
| Generic webhook | Configure a public HTTPS endpoint that accepts the full event envelope. Verify the exact body and headers before processing. |
| Slack | Use a Slack Incoming Webhook URL. Receives a text notification containing the event type and ID. [Slack setup](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/) |
| Discord | Use a Discord channel webhook URL. Receives the event type and ID as message content with mentions disabled. [Discord Execute Webhook](https://discord.com/developers/docs/resources/webhook#execute-webhook) |
| HubSpot workflow | Use the URL from **When a webhook is received**. Receives a flat payload with `event_id`, `event_type`, `occurred_at`, and event fields such as `external_id` and `status`. Map a source field to a unique property of an existing HubSpot record. Send a matching domain event to test enrollment. [HubSpot workflow setup](https://knowledge.hubspot.com/workflows/set-when-a-webhook-is-received-workflow-triggers) |
| Google Sheets | Deploy the [sample Apps Script](examples/sheets-web-app.gs) as a web app running as the sheet owner. Set the three script properties, allow webhook access, and use the deployment’s `/exec` URL. The receiver verifies HMAC, deduplicates by event ID in column A, and stores JSON in column B. [Apps Script Content Service](https://developers.google.com/apps-script/guides/content) |

Slack, Discord, and HubSpot authenticate requests to their webhook URLs using the destination’s provider mechanism. For receiver-side HMAC enforcement in front of those services, use a verifying gateway. Apps Script exposes query parameters and the POST body to `doPost`, so the Sheets connector also passes its short-lived timestamp and signature in the query string. The adapter reads the acknowledgement via a header-free GET only when Google replies with a 302/303 pointing to `script.googleusercontent.com`. Keep those query parameters out of intermediary logs.

## CRM ingress

Create a service account with the `wh_hub_ingest` capability and generate an Application Password in its profile. Administrators with `manage_options` can also submit. For example, assign the dedicated capability using `wp user add-cap hub-ingest wh_hub_ingest`.

```sh
curl --fail-with-body \
  --user 'hub-ingest' \
  --header 'Content-Type: application/json' \
  --data '{"event_id":"aaf5161c-6f1a-4987-a268-04a82f32ad27","external_id":"crm-42","status":"qualified"}' \
  'https://wordpress.example/wp-json/wh-hub/v1/ingest'
```

Enter the Application Password at curl’s password prompt. For sites using plain permalinks, use `/?rest_route=/wh-hub/v1/ingest`. HTTP 202 confirms the event has been accepted for fan-out to enabled `crm.updated` subscriptions. Configure at least one subscription to deliver it onward. Ingress caps JSON at 8 KiB, keeps only the two declared event fields, and deduplicates per endpoint and event ID while the delivery row exists. Retry HTTP 503 with the same UUID. Use a fresh UUID for each new CRM event. [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)

## Operations

```sh
wp wh-hub list
wp wh-hub test <endpoint_id>
wp wh-hub replay-failed --limit=25
wp wh-hub health
```

`wp wh-hub test` queues a signed test event and prints its delivery ID. Use the log to check the response. Replay resets the attempts for a failed row while preserving its event identity. Health reports scheduler timing, the latest worker start, and counts by status. Run a system cron each minute on low-traffic installs so due jobs run on time. For the fallback, configure the system runner to execute `wp cron event run --due-now`. With Action Scheduler installed, use its queue runner. Monitor growing queue counts and the `wh_hub_enqueue_failed` hook for persistence errors on publishing paths. [WP-Cron scheduling](https://developer.wordpress.org/plugins/cron/scheduling-wp-cron-events/), [Action Scheduler API](https://actionscheduler.org/api/)

## Security design

- The admin page and POST handlers check `manage_options`. Mutations use action-specific nonces and output is escaped. The URL and secret are omitted from CLI and delivery logs and are never populated back into editor fields. They are stored in WordPress options, so protect database access and backups.
- The worker uses WordPress’s safe HTTP API, requires HTTPS with public IPv4 DNS results, disables generic redirects, and bounds request time and response size. Use a network egress policy in production to enforce permitted hosts and block private address ranges after DNS resolution. [WordPress safe HTTP API](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/)
- Queue SQL uses `$wpdb->prepare()` for variable identifiers and values, or WordPress’s formatted database methods. The table name is `{$wpdb->prefix}wh_delivery_logs`, so it defaults to `wp_wh_delivery_logs`. Response bodies, customer contact data, and order totals are omitted from delivery snapshots.
- `X-WP-Hub-Timestamp` is Unix time in seconds. `X-WP-Hub-Signature` is `sha256=` followed by the lowercase hex HMAC-SHA256 of `timestamp.raw_body`. Use the exact request bytes in verification, reject timestamps more than 300 seconds from receiver time, and use constant-time comparison. After verification, persist `X-WP-Hub-Event-ID` transactionally alongside the receiver’s side effect to prevent duplicates inside the timestamp window. The Generic and Sheets envelopes also carry the event ID inside the signed body, and HubSpot carries it as `event_id`. For Generic receivers, derive the ID from the signed body or require the header to match it. See [Signature.php](src/Signature.php) for a PHP implementation.

## Development

```sh
composer install
composer lint
composer analyse
composer test -- --testsuite unit
WH_HUB_TEST_WP_LOAD=/absolute/path/to/test-wordpress/wp-load.php composer test -- --testsuite integration
```

Run the integration suite only against a disposable MySQL-backed WordPress site with the plugin active and `WP_ENVIRONMENT_TYPE` set to `local`. It clears the plugin queue and endpoint settings and creates test posts and users. WordPress’s `pre_http_request` filter supplies synthetic HTTP responses, so tests call the real queue and safe HTTP API without sending traffic to providers. CI runs PHP 8.2 with WordPress 6.6 and PHP 8.4 with current WordPress.

A connector implements [ConnectorInterface](src/Connectors/ConnectorInterface.php) and maps the event envelope into a provider payload. The transport layer applies signing and delivery policy after mapping. For extensions, the relevant precedents are [GatoGraphQL](https://github.com/GatoGraphQL/GatoGraphQL) and [CoCart](https://github.com/cocart-headless/cocart-community) for separating WordPress API concerns, [WP Trigger Netlify Build](https://github.com/iamtimsmith/wp-trigger-netlify-build) for publish-triggered dispatch, and [Git it Write](https://github.com/vaakash/git-it-write) for linking external events with WordPress workflows.

Licensed under [GPL-2.0-or-later](LICENSE). Portfolio resume bullets are in [candidate_profile.json](candidate_profile.json).
