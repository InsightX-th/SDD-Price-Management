# AI Price Import — API and data contracts

Routes use the existing WordPress REST namespace `sdd/v1` and cookie authentication with `X-WP-Nonce`. Requests use same-origin credentials. The existing API rate and request-size restrictions remain in effect; new intake additionally limits drafts per user/hour. File uploads use multipart form data. Errors use the existing `WP_Error` response structure (`code`, localized `message`, `data.status`, `data.request_id`). Business operations never accept an actor, effective UTC epoch or a canonical price baseline directly from the browser.

## Import and review

The existing `/ai/imports` routes retain direct AI/Gateway/PDF extraction and the legacy temporary-promotion workflow. A new regular/permanent draft (`workflow_version=2`) cannot use the legacy per-row `confirm` endpoint to initiate a price write. Previously created row-based drafts maintain compatibility within the previous retention window.

| Endpoint | Method | Contract |
|---|---|---|
| `/ai/imports` | GET, POST | Owned drafts / create with `mode` (`regular`, `permanent`, legacy `temporary`), `name`, file `hash`, optional `repeat`, `template_only` for deterministic spreadsheet path; optional `price_settings` (`execution`, Bangkok `date` / `time`) persisted before analysis |
| `/ai/imports/{id}/upload` | POST multipart | Existing uploaded file + file index/page; bounded file access, source cell and server hash recorded |
| `/ai/imports/{id}/run` | POST | `revision`; process uploaded pages through real provider, deterministic table reader or manual-column state |
| `/ai/imports/{id}` | GET | Owned draft, page outcomes, persisted price settings, and while running actual Gateway status or Direct worker progress (queued/processing, current page, server timestamp) |
| `/ai/imports/{id}/pages/{page}` | GET | Owned private parsed source/image while within retention |
| `/ai/imports/{id}/rows/{row}` | POST | `revision`, product ID, price string, optional explicit `remove_sale`, `linked_sale_enabled`, `linked_sale`, `remap_reason`, `scheduled_review`, `review`, `skip`; mapping and validation stay server-side |
| `/ai/imports/{id}/manual-map` | POST | `revision`, page `index`, one-based `sku_column`, `price_column`, optional `name_column` (`0` for none); real source cells only |
| `/ai/imports/{id}/bulk-review` | POST | `revision`, explicit `indices` (1–50), `confirmed`, optional `scheduled_review`; only eligible exact SKU rows; each row revalidated |
| `/ai/imports/{id}/bulk-exclude` | POST | `revision`, explicit `indices` (1–50), `confirmed`; retains excluded rows |
| `/ai/imports/{id}/recommend` | POST | `revision`, `index`; direct provider result or asynchronous Gateway state; response action limited to `keep_current` or `review_source`, short reason. No write occurs |
| `/ai/imports/{id}/price-settings` | POST | `revision`, `execution`, local `date` and `time`, optional `group_name`, `business_note`; persists draft preferences |
| `/ai/imports/{id}/price-preview` | POST | `revision`, `execution` (`immediate`/`scheduled`), `datetime` (Gregorian `YYYY-MM-DDTHH:mm` in Asia/Bangkok when scheduled), optional `group_name`, `business_note`. Returns server snapshot: canonical targets, projected baseline/revisions, exact difference amounts, validations, exclusions, merge partners and `hash`. No reservation or price write |
| `/ai/imports/{id}/price-submit` | POST | Same inputs as preview plus `hash`, `confirmed:true`, required `exclude_ack`, `warning_ack`, `merge_ack` where applicable. Staff creates `pending_approval`; authorized Manager/Admin creates durable queue intent. Replay with same source draft revision and hash returns prior job |
| `/ai/imports/{id}/price-revise` | POST | `revision`; owner opens a new draft review version after eligible returned/rejected/cancelled/failed state, preserving previously committed rows from reapplication |

## Price job management

| Endpoint | Method | Contract |
|---|---|---|
| `/ai/price-jobs` | GET | `page`, `status`, `q` (job ID, file, group, creator), `type`, `creator`, `from`, `to`, `date_field=effective/processed`, `sort=created_desc/created_asc/effective_asc/effective_desc`; server pagination, scope-filtered results |
| `/ai/price-jobs/{id}` | GET | Job status, immutable snapshot, item results, counts, projected/executed metrics, sync state, permitted management capabilities, audit/downstream detail for managers |
| `/ai/price-jobs/{id}/approve` | POST | `version`, original `hash`, `confirmed`, `warning_ack`, `exclude_ack`, `merge_ack` as needed. Manager/Admin only; revalidates exact previously submitted intent and current authority |
| `/ai/price-jobs/{id}/changes_requested` and `/rejected` | POST | `version`, required reason; Manager/Admin only |
| `/ai/price-jobs/{id}/cancel` | POST | `version`, `confirmed:true`, `reason`, `invalidate_ack` if downstream jobs are affected; before worker claim only |
| `/ai/price-jobs/{id}/reschedule/preview` | POST | `version`, client operation UUID, selected item operation IDs, reason and new scheduled datetime |
| `/ai/price-jobs/{id}/amend/preview` | POST | `version`, client operation UUID, eligible selected item operation IDs, per-item `changes` (price string and/or explicit sale removal), reason and updated execution configuration; preserves approved original until confirmed |
| `/ai/price-jobs/{id}/retry/preview` and `/rollback/preview` | POST | `version`, client operation UUID, eligible selected item operation IDs, reason and execution configuration; no mutation |
| Same operation `/confirm` | POST | Repeat exact preview inputs and server `hash`; `confirmed`, `warning_ack`, `exclude_ack`, `merge_ack` as required. Creates a reviewed linked operation; reschedule atomically supersedes old intent |
| `/ai/price-jobs/{id}/reconcile` | POST | `version`, `confirmed`, reason; resolves recorded receipt or fences provably uncommitted operation only |
| `/ai/price-jobs/{id}/retry-sync` | POST | Authorized retry of matching failed/retryable cache outbox items; no price mutation |
| `/ai/price-jobs/{id}/report` | GET | Authorized CSV response (`filename`, `csv`), explicit projection/actual fields, per-item sync, excluded row and reason, and scope-appropriate margin |
| `/ai/price-jobs/{id}/source/{page}` | GET | Authorized relevant source page during existing retention window |
| `/ai/products/{id}/price-timeline` | GET | Authorized canonical current state, reserved timeline and recent events |
| `/ai/price-rules` | GET, POST | Manager/Admin configuration: expected `version`, warning percentage, lead/grace seconds, below/missing-cost policies, comparable cost basis and email preference |
| `/ai/price-rules/history` | GET | Manager/Admin only; latest 50 rule/control audit events, actor display name, timestamp and before/after values |
| `/ai/price-controls` | GET, POST | Manager/Admin `version`, `accept_new`, `execute`; pause new jobs independently of approved execution |
| `/ai/price-health` | GET | Authorized site-wide operational counts, last scan/worker timestamps, due lag and notification attention |
| `/ai/price-notifications` | GET | Scoped unread lifecycle notices |
| `/ai/price-notifications/read` | POST | Acknowledge visible notices for the current user |

## Storage and execution semantics

- `sdd_ai_import`: existing owner-scoped drafts, analysis pages, source coordinates and seven-day source retention.
- `sdd_price_jobs`: immutable approved input snapshot/hash per source draft revision, actor/approver, version, lifecycle, UTC instant, source and compensation links. Unique `(draft_id,draft_revision)` prevents duplicate submissions.
- `sdd_price_items`: per-product intent, exact canonical before/after and field revisions, durable operation UUID, reservation, result, actual commit time, attempt and next retry. Active reservation key includes product identity, price type, effective epoch and active marker; complementary types at identical instants require explicit merge into a single atomic pair, preserving the old job/item as superseded.
- `sdd_price_audit`: append-only lifecycle, policy and permission actions. Original prices and events still use existing `sdd_operations`, `sdd_operation_items`, `sdd_events` and `sdd_field_state` under `Writer`.
- `sdd_price_notifications`: separate retryable email delivery claims keyed by audit event and destination account. In-app notices derive from authorized audit events. Notification failure never changes a committed price.
- WooCommerce remains the only canonical product price storage. Sale removal is an explicit operation mapped to the existing WC empty string, distinct from a zero price. Numeric differences use exact integers; the UI uses `BigInt` formatting and two decimals.
- Price worker validates server time, immutable rules and authority, checks actual expected revisions and refuses late, stale or conflicting intents. Database advisory locks fence claims and product writes; existing Writer transaction, receipts and outbox record canonical outcomes. The periodic scanner recovers due jobs independently of browser requests.
- Report status distinguishes origin commit from cache delivery and storefront verification. Partial price outcomes retain their business state while the committed subset has independent cache synchronization. Cloudflare acceptance is an integration acknowledgement; an actual storefront visibility measurement requires the deployment-specific smoke/monitoring procedure.
