# FlowFi router / RADIUS adapter contract

FlowFi does not discover devices from browser JavaScript. The venue's AP/router or
RADIUS accounting service must report device sessions and byte counters. This
contract is vendor-neutral; it does not yet configure or directly connect to a
specific router model.

## Device identity and subscription matching

- Send the AP/router's MAC address (`AA:BB:CC:DD:EE:FF`) and current IP separately.
  FlowFi keys inventory and usage by `(router_id, MAC)`, so DHCP/IP changes keep the
  same device and usage history.
- Send `subscriber_email` only when it is an authenticated account identity, such
  as a verified RADIUS username. Do not copy an unverified email typed into a
  captive-portal form into trusted router accounting events.
- A confirmed Payhub payment creates a subscription against the checkout email.
  The adapter must report that same verified account identity for FlowFi to
  recognize the device as subscribed.
- MAC addresses are not unspoofable. MAC randomization can create a new device
  record. For stronger identity, authenticate users with RADIUS/802.1X and have
  the router enforce policy against the authenticated account. Do not use invasive
  browser fingerprinting as a substitute.

## Usage event ingestion

POST JSON to `/api/router-events.php`. Sign the **exact request body bytes** with
the server-configured `FLOWFI_ROUTER_WEBHOOK_SECRET`:

```text
X-FlowFi-Signature: lowercase-hex(HMAC-SHA256(raw_body, secret))
```

Payload:

```json
{
  "router_id": "venue-router-1",
  "event_id": "unique-event-123",
  "session_id": "accounting-session-456",
  "sequence_no": 3,
  "event": "interim",
  "mac_address": "AA:BB:CC:DD:EE:FF",
  "ip_address": "192.0.2.25",
  "input_bytes": 1250000,
  "output_bytes": 4500000,
  "subscriber_email": "verified-radius-user@example.com"
}
```

`event` is `start`, `interim`, or `stop`. Use a unique `event_id`, a unique
`session_id` for each connection, and strictly increasing `sequence_no` values
within that session. Byte counters are cumulative, nonnegative 64-bit counters;
send accounting updates frequently (recommended 30–60 seconds) and create a new
session if the router resets its counters. A counter reset without a new session
blocks an unsubscribed device until it has a subscription, to avoid silently
granting unmetered access.

FlowFi responds with the rolling-hour usage, subscription state, access state, and
an `action` of `allow`, `block`, or `unblock`. When blocked, `portal_url` points to
the FlowFi plans section and carries the device's MAC as `?mac=AA:BB:...`. The 1 GiB
limit is checked against the previous rolling 60 minutes and blocks at or above
1,073,741,824 bytes.

### Quota and speed enforcement

Every event response also carries the subscription's quota and speed profile
(see `docs/adapter-contract.md` §3 for the full snapshot):

- `data_used_bytes`, `data_limit_bytes`, `data_remaining_bytes`, `quota_exhausted`.
  Each interim event's delta is counted against the active plan; when the plan's
  data limit is reached the subscription is expired (`ended_reason =
  'data_quota_exhausted'`) and the device is queued for `block` with
  `block_reason = 'data_quota_exhausted'`. Buying a new plan unblocks it again.
- `speed_down_kbps`, `speed_up_kbps` — the plan's speed cap, or null for full
  speed. When a plan with caps is activated, FlowFi queues a `throttle` action
  (payload `{down_kbps, up_kbps}`) right after `unblock`; the adapter applies the
  cap for that device.

### Device claim (portal → payment)

When the guest opens `portal_url` and completes a checkout, the portal sends the
`mac` from the URL with the order. After the payment is verified, FlowFi binds that
device (same MAC, no subscriber yet) to the buyer's email and queues an `unblock`
action. The adapter then applies the unblock on its next poll. If the guest pays
without the `mac` hint (for example after typing the site address), the plan is
still recorded against the email and the device can be matched later by a router
event carrying `subscriber_email`.

## Applying and acknowledging network actions

The adapter polls `GET /api/router-actions.php?router_id=venue-router-1` with
`Authorization: Bearer $FLOWFI_ROUTER_API_KEY`. Actions are `block`, `unblock`, and
`throttle` (`payload: {down_kbps, up_kbps}`; null = no cap on that direction).
For each returned action, apply it at the router, then acknowledge it:

```json
{"router_id": "venue-router-1", "action_id": 42, "succeeded": true}
```

POST that body to `/api/router-actions.php` with the same bearer token. A failed
action can include an `error` description; it stays pending for retry. Router
actions must be idempotent because responses or acknowledgements can be retried.
The adapter must allow access to the captive portal/payment endpoints while
blocking general internet access, so guests can subscribe.

The complete vendor-neutral contract — snapshot fields, action payloads,
store-and-forward, walled garden, per-platform notes and a test checklist — is in
[adapter-contract.md](adapter-contract.md).

## Inventory

`GET /api/systems.php` requires
`Authorization: Bearer $FLOWFI_SYSTEMS_API_KEY`. It lists devices, current IP,
connection state, access state, current subscription/plan/expiry, total usage,
rolling-hour usage, and summary counts. Optional filters:

- `connection=connected|disconnected`
- `subscription=active|none`
- `after_id=<last system ID>&limit=1..500` for pagination

Keep both API keys and the webhook secret server-side. Restrict adapter traffic to
HTTPS, set an appropriate accounting update interval, monitor pending actions, and
retain MAC/accounting records only as long as operationally necessary.
