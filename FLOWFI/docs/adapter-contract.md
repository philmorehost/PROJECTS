# FlowFi venue adapter contract (v2 — enforcement)

FlowFi does not talk to routers directly. A small **adapter** runs on the venue
side (on the router, a Raspberry Pi, or the RADIUS/NAS box) and bridges three
things:

1. **Accounting in** — signed session events → `POST /api/router-events.php`
2. **Policy out** — the snapshot returned by every event response tells the
   adapter what to do with the device right now.
3. **Actions out** — block / unblock / throttle commands polled from
   `GET /api/router-actions.php` and acknowledged with `POST`.

The adapter is the only component that talks to the router's firewall/RADIUS, so
FlowFi stays vendor-neutral: the same contract works for OpenWrt/OpenNDS,
MikroTik HotSpot, UniFi/Omada, or a standalone FreeRADIUS box.

```
 router ──accounting──▶ adapter ──HTTP(S) signed──▶ FlowFi (router-events.php)
        ◀──firewall───  adapter ◀─poll actions────  FlowFi (router-actions.php)
        ──captive portal redirect──▶ FlowFi portal (/?mac=AA:BB:…)
```

## 1. Credentials

| Env var on FlowFi | Used by |
|---|---|
| `FLOWFI_ROUTER_WEBHOOK_SECRET` | adapter signs event bodies (`X-FlowFi-Signature`) |
| `FLOWFI_ROUTER_API_KEY` | adapter polls/acknowledges actions (Bearer) |

## 2. Accounting events (adapter → FlowFi)

`POST /api/router-events.php`

Headers: `Content-Type: application/json`, `X-FlowFi-Signature: lowercase-hex(HMAC-SHA256(raw_body, FLOWFI_ROUTER_WEBHOOK_SECRET))`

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

- `event`: `start` | `interim` | `stop`. Send interim every 30–60 s.
- `event_id` must be unique per delivery attempt: retries reuse it and FlowFi
  deduplicates (`router_events` unique key) and answers `duplicate: true` with
  the current policy snapshot.
- Counters are cumulative, non-negative 64-bit, strictly increasing within a
  session (`sequence_no`). A counter reset without a new session is treated as
  suspicious and blocks an unsubscribed device.
- `subscriber_email` is only trusted when it is an authenticated RADIUS/account
  identity — never an email someone typed into a portal.
- Response: HTTP 200 with the **policy snapshot** (§3) merged in. Non-2xx means
  "retry with the same `event_id` later".

## 3. Policy snapshot (the device's state right now)

Every successful event response contains these fields, in addition to the JSON
of the request:

| Field | Meaning |
|---|---|
| `action` | `allow` \| `block` \| `unblock` — coarse state derived from `access_state` |
| `access_state` | `allowed` \| `block_pending` \| `blocked` \| `unblock_pending` |
| `subscription_status` | `active` \| `none` (based on `subscriber_email` + time window) |
| `subscription_ends_at` | UTC `Y-m-d H:i:s` or null |
| `subscription_plan` | plan name or null |
| `data_used_bytes` / `data_limit_bytes` / `data_remaining_bytes` | quota counters (null limit = unlimited) |
| `quota_exhausted` | true when the device was blocked for exceeding its plan's data quota |
| `speed_down_kbps` / `speed_up_kbps` | plan's speed cap in kbps, or null for full speed |
| `usage_bytes_last_hour` | free-tier bandwidth used in the rolling last hour |
| `usage_limit_reached` | true at/above 1 GiB in the last hour (unsubscribed devices) |
| `block_reason` | e.g. `free_usage_limit`, `data_quota_exhausted`, `admin_block`, `accounting_counter_reset` |
| `portal_url` | present when `action` is `block`: `https://…/?mac=AA:BB:…` — send the client here in the captive-portal redirect |

**How the adapter should use the snapshot**

- `action: allow` → device is allowed; apply `speed_down_kbps` / `speed_up_kbps`
  if present (throttle if capped, remove any cap otherwise).
- `action: block` → block the MAC at the firewall and set the captive-portal
  redirect to `portal_url` (the guest buys a plan from there).
- `action: unblock` → remove the block, then read the speed fields and apply
  the throttle. The follow-up `throttle` action (below) carries the same
  numbers and can be treated as a confirmation.

The snapshot is the **continuous truth**: if the adapter restarts, the next
interim event re-syncs it without needing to replay router_actions.

## 4. Actions (FlowFi → adapter)

`GET /api/router-actions.php?router_id=venue-router-1`
Header: `Authorization: Bearer $FLOWFI_ROUTER_API_KEY`

```json
{
  "actions": [
    { "action_id": 41, "action": "block", "payload": null,
      "device_id": 7, "mac_address": "AA:BB:CC:DD:EE:FF",
      "current_ip": "192.0.2.25", "block_reason": "free_usage_limit",
      "access_state": "block_pending",
      "portal_url": "https://portal.example/?mac=AA%3ABB%3A…", "created_at": "2026-12-21 10:00:00" },
    { "action_id": 42, "action": "throttle", "payload": { "down_kbps": 2048, "up_kbps": 512 },
      "device_id": 7, "mac_address": "AA:BB:CC:DD:EE:FF", "portal_url": null, … }
  ]
}
```

| `action` | Meaning | `payload` |
|---|---|---|
| `block` | deny internet for this MAC / RADIUS user | null |
| `unblock` | allow again | null |
| `throttle` | apply a speed cap; `null` values mean "no cap on that direction" | `{"down_kbps": int|null, "up_kbps": int|null}` |

Acknowledge each action after applying it (POST JSON, same Bearer):

```json
{"router_id": "venue-router-1", "action_id": 41, "succeeded": true}
```

or with `"succeeded": false, "error": "reason"` — the action stays pending and
is retried (attempt_count increments). Acknowledgement is idempotent: a repeat
returns `{"acknowledged": true, "duplicate": true}`.

**Order guarantees:** actions for a device are delivered in creation order.
On a plan purchase FlowFi queues `unblock` then `throttle`, so applying actions
in the order returned is enough. `throttle` never changes `access_state`.

## 5. Store-and-forward (flaky uplinks)

The adapter should persist events in a local queue (file or SQLite) and retry
with the **same `event_id`** until a 2xx response. Events are idempotent, so
replays are safe. Recommended: queue depth ≥ 500 events, exponential backoff
(5 s → 5 min), and a per-device "last snapshot" cache so the firewall keeps the
last known policy while FlowFi is unreachable.

Policy when offline is a venue decision:

- *fail-closed* (default for paid networks): keep last known state.
- *fail-open* (never lock guests out): allow all for up to N minutes, then
  fall back to last state.

## 6. Device claim and MAC randomisation

When the adapter serves the captive portal redirect it should include the
device MAC on the FlowFi URL: `https://portal.example/?mac=AA:BB:CC:DD:EE:FF#plans`
(FlowFi's `portal_url` in the snapshot already does this).

The portal passes the MAC through checkout (`device_mac`), and on payment
FlowFi binds that device to the buyer's email and queues `unblock` + any
`throttle`. If the MAC is missing, the plan is still attached to the email and
matched later if a router event arrives with `subscriber_email`.

Because phones randomise MACs, the stable identity is the **authenticated
RADIUS username** (`subscriber_email`) — send it in accounting events whenever
the NAS knows it. MAC remains the per-connection attachment.

## 7. Walled garden

While a device is blocked it must still reach:

- the FlowFi portal host (your `APP_BASE_URL`)
- `merchant.payhub.com.ng` (PayHub inline checkout and hosted checkout assets)
- `blockpayne.payhub.com.ng` (BlockPayne inline checkout)
- DNS + DHCP (obviously)

Everything else is blocked. The adapter should also allow the portal host for
any device regardless of state so a returning guest can always buy again.

## 8. Reference implementations

| Platform | How | Notes |
|---|---|---|
| **OpenWrt + OpenNDS** | OpenNDS `fas` script (or `ndsctl`) posts accounting on `ndsctl json` poll; nftables/iptables set for block + `tc`/`nft` limits for throttle | Most portable: any OpenWrt router/AP, GL.iNet, Raspberry Pi as gateway |
| **MikroTik HotSpot** | HotSpot `login.html` redirect → FlowFi; RADIUS accounting from `/radius` → adapter; `ip hotspot ip-binding` or address-list for block; `/queue simple` for throttle | RouterOS API or SSH from the adapter |
| **UniFi / Omada** | Guest portal external redirect + controller API for client block (`sta:block` / `disable`) and bandwidth profile for throttle; RADIUS accounting if configured | Controller API version specific — keep the adapter thin |
| **FreeRADIUS** | `rlm_rest` or a small daemon reading `radacct` rows → signed events; RADIUS `Disconnect-Request` / CoA for block | Best when venue already runs RADIUS |

An adapter is ~300–600 lines: an HTTP client that signs a body, a poller, and
a handful of router commands.

## 9. Test checklist for a new adapter

1. `start` → response `action: allow`, device appears in `/admin/devices.php`.
2. Send `interim` with growing counters every 30 s → `usage_bytes_last_hour` grows.
3. Cross 1 GiB with no subscription → response `action: block` + `portal_url`;
   poll actions → `block` delivered; ack → device `blocked`.
4. Open `portal_url`, pay (or redeem a voucher) → within one poll the adapter
   receives `unblock` (+ `throttle` if the plan has a speed cap).
5. Buy a data-limited plan (e.g. 5 MB for testing), burn past it → response
   `quota_exhausted: true`, `action: block`, subscription `expired` in admin.
6. Restart the adapter mid-session → next interim re-syncs policy from the snapshot.
7. Replay the same `event_id` twice → second response `duplicate: true`, no double counting.
