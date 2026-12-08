# Connector Network & Leadership

Connectors invite other connectors; each connector's **designation** is derived from how many generations deep their downline goes. Designations are recognition milestones — they carry **no commission or financial reward**.

## Designation rule

```
designation_level = MIN(6, network_depth + 1)
```

`network_depth` is the maximum number of generations below the connector (not head-count).

| Level | Designation      | Network depth |
| ----- | ---------------- | ------------- |
| 1     | Connector        | 0             |
| 2     | Team Leader      | 1             |
| 3     | Sr. Team Leader  | 2             |
| 4     | Team Manager     | 3             |
| 5     | Sr. Team Manager | 4             |
| 6     | Team Director    | 5 or more     |

Network growth is unlimited; the level simply stops at 6.

## Data model (additive only)

The referral parent already existed as `connectors.referred_by_connector_id` (→ `users.id`), so it is **reused** instead of adding `parent_connector_id`. All ids in the network APIs are `users.id`.

| Change | Where |
| ------ | ----- |
| `network_depth`, `network_size`, `designation_level`, `promoted_at` | new columns on `connectors` |
| `connector_promotions` (unique `connector_id + new_level`) | new table: promotion history |
| composite indexes on `(referred_by_connector_id, status)` / `(…, joined_at)` | `connectors` |
| `CHECK (referred_by_connector_id <> user_id)` | MySQL/MariaDB only |

Existing connectors keep `referred_by_connector_id = NULL` and remain valid independent (root) connectors.

### Integrity

- **Self-referral / cycles** are rejected by a `saving` guard on `App\Models\Connector` (plus the DB check on MySQL).
- **Referral codes** are unique (existing unique index).
- **Parent is never client-supplied.** Registration resolves the parent from `invite_code` on the server; `referred_by_connector_id` / `parent_id` in a request body are ignored. Suspended/inactive inviters cannot grow a network (the registrant becomes a root).

### Promotion engine (`ConnectorLeadershipService`)

Runs inside the registration transaction. For the new connector it walks all ancestors with **one recursive-CTE query**, then for each ancestor:

1. `UPDATE … SET network_depth = d WHERE network_depth < d` — conditional, so concurrent registrations converge on `MAX` with no read-modify-write race.
2. Only the request whose UPDATE actually changed a row promotes, inserts the history row (`insertOrIgnore` on the unique key) and sends the notification — so promotions and notifications cannot be duplicated.
3. `network_size` is incremented for every ancestor in a single statement.

Notifications (existing `notifications` table / push): *promoted to X*, *network expanded by one generation*, *a new connector joined your team*.

### Backfill / repair

```sh
php artisan connectors:rebuild-network
```

Recomputes depth, size and level for every connector from the referral links alone. Safe to re-run; fabricates no history or notifications. **Run it once after migrating** so connectors that were already referring others get the right designation.

## API

All connector endpoints are under `/api/v1/connectors/network/*` (role `connector`); admin under `/api/v1/super-admin/network/*` (role `super_admin`). Scope is enforced in `ConnectorNetworkService`: a connector can only reach their own downline (anything else is a 404); changing ids in the URL/query cannot cross networks.

| Endpoint | Purpose |
| -------- | ------- |
| `GET connectors/network/overview` | designation, progress, KPIs, referral code/link |
| `GET connectors/network/root` | the viewer's own tree root |
| `GET {scope}/network/children?parent_id=&page=&status=&designation=` | one lazy level of the tree (paginated) |
| `GET {scope}/network/search?search=&designation=&status=&generation=` | search/filter anywhere in the permitted network |
| `GET {scope}/network/members/{id}` / `…/path` | details panel / ancestor path for "reveal in tree" |
| `GET connectors/network/journey` | six levels with real achievement dates |
| `GET {scope}/network/promotions` | promotion history |
| `GET connectors/network/growth?months=` | monthly cumulative size |
| `GET connectors/network/activity` | joins + promotions feed |
| `GET connectors/network/performance` | personal vs network lead metrics, monthly, top performers |
| `GET connectors/network/referral` | code, link, registration tracking |
| `GET super-admin/network/overview` | totals, designation distribution, growth, business |
| `GET connectors/network` (existing) | direct team table, now with designation fields |

Performance endpoints return **aggregates only** (counts, disbursed amount, conversion) — never customer identity or contact data.

## Business rules (decided for v1 — change in one place if policy differs)

| Question | v1 behaviour |
| -------- | ------------ |
| Do inactive connectors count toward depth? | **Yes.** Every registered connector counts; status is shown, not used for promotion. |
| Can designations be downgraded? | **No.** Depth only grows, so levels never drop. |
| Can admins transfer connectors between networks? | **Not implemented.** The model guard already blocks cycles, so a future transfer feature is safe to add, but it would need a policy decision on recalculating depth/size. |
| Is approval required before a member counts? | **No.** A member counts on registration (the OTP-verified/active split is visible in referral tracking). |

## Frontend

- `/connector/network` — My Network (designation, KPIs, interactive tree + details panel, journey, growth, activity, performance, invite).
- `/connector/network/workspace` — full-height tree workspace.
- `/connector/network/team` — paginated direct team.
- `/super-admin/network` — admin console.

The tree (`network-tree.component`) is a custom lazy canvas — no new dependency was added (the project has no graph library, and the tree's lazy-paged layout is specific). It only ever renders expanded nodes and fetches one page of children per expand, so cost scales with what the user opens, not network size. Designation (filled level chip) and generation (dashed outline tag + background lanes) are deliberately styled as different concepts.

## Test & load results (backend)

Verified on SQLite (the suite's engine) **and** on a real MariaDB 10.4 (InnoDB):

| Check | Result |
| ----- | ------ |
| Full suite, SQLite / MariaDB | 450 passed / 450 passed |
| Randomised oracle test (`ConnectorNetworkPropertyTest`, `@group stress`): 12 random forests (random / chain / wide / recent), up to 70 nodes, plus a 120-deep chain | incremental columns == brute-force recompute; promotion history contiguous and unique; one promotion notification per level; `rebuild` is a no-op afterwards |
| Real multi-process concurrency (OS processes released together from a barrier; MariaDB): 25–100 workers × 4 scenarios (same parent, chain tip, mixed levels, independent roots), 75 runs | 0 failures, 0 deadlocks, 0 counter drift, 0 duplicate history/notifications |
| Concurrent duplicate-email/phone registrations (60 processes, half colliding) | exactly the winners are counted; losers leave no row, counter or notification; losers get a 422 (was a raw 500) |
| HTTP mixed traffic (multi-worker PHP server, 4 actors × 15 endpoints, registrations landing continuously): 2,586 requests in 2 runs | 0 server errors, no id outside an actor's own network ever returned, connector → admin endpoints always 403, 0 counter drift |
| Mutation testing: 29 deliberate bugs in the engine, guards, scoping, pagination, filters, rebuild and the 422 handler | 29/29 caught by the suite (first pass caught 17; the 12 that survived exposed missing tests, which were added) |
| 120k-connector network (1,500-deep chain, 20k-child hub, 93k-node subtree) | every endpoint runs a constant 2–11 queries regardless of size; `rebuild` 120k rows: no-op re-run 1.9 s |

Findings fixed during load testing:

- `growth` / admin overview loaded every join row into PHP; they now bucket by month in SQL (admin overview 5.8 s → ~0.5 s on 120k rows).
- `connectors:rebuild-network` committed one row at a time and, run while connectors were registering, could overwrite a live `network_size` increment with a stale value. It now writes in transactional batches, applies size as a delta and guards depth/level on the snapshot value, so it is safe to run on a live system.

Known limits: very large hubs are CTE-bound (e.g. a 93k-node subtree: `overview` ≈ 1 s, `search` ≈ 1.5–2 s, `growth` ≈ 2 s); results are not cached. At 140 simultaneous registration processes latency jumps from ~10 s to ~90 s even for independent roots that share no rows, on a 5.9 GB machine — i.e. the test machine pages, it is not engine contention; correctness held at every size tried. Not a production sizing number.

## Verify

```sh
cd backend
php artisan migrate
php artisan connectors:rebuild-network
php artisan test --filter=ConnectorLeadershipTest
cd ../frontend && npm run build
```
