# Quetoo Stats

A PHP and MariaDB REST API that ingests frag and capture events from Quetoo dedicated servers, and
serves the leaderboard the website renders. Apache with mod_php, no framework, no build step and no
automated tests.

This file is the shared instruction set for coding agents. Read this first.

It deliberately records only what a careful reading of the code does **not** reveal: rules that fail
silently, constraints that live outside this repository, and decisions that look like bugs. For the
routes, the schema and the query shapes, read `.htaccess`, `schema.sql`, `migrate/` and `api/`. They
are never out of date. `README.md` carries the operator-facing setup and the `merge_guid.php`
runbook.

## Sibling repositories

All of these are jdolan's, checked out beside `quetoo-stats/`. **You are free to change them.** When
a fix belongs in one of them, make it there rather than working around it here, and say so.

| Repository | What it is | Reach for it when |
|---|---|---|
| `../quetoo` | The game engine. `src/server/sv_game.c` posts the batches this API ingests, and `src/client/cl_main.c` owns the `guid` cvar that identifies a player | An ingested field changes shape, or you need to know what the server actually sends |
| `../quetoo` | Also the game client. `src/client/cl_analytics.c` posts `/api/sessions` | A session field changes shape |
| `../quetoo-www` | The Hugo website. `static/js/stats.js` renders `/stats`, and `static/js/servers.js` renders the server browser | A response field changes, or the pages that consume this API need to change with it |

The engine, this API and the website form one pipeline. A change to what the engine posts, or to
what this API returns, is not finished until the other end changes with it.

## Rules that fail silently

These produce no error. They are the reason this file exists.

### Raw GUIDs are never stored

`hash_guid()` in `config.php` applies HMAC-SHA256 with `STATS_SALT`. Every row, every response and
every filter parameter uses the 64-character hex digest. A code path that writes or returns a raw
client UUID is a privacy defect, not a formatting choice.

A request body MUST NOT be written to the log either. `api/frags.php` used to `error_log()` its
whole payload, which put raw GUIDs on disk in plain text on every POST and defeated the hashing two
lines below it. Log a count or an identifier, never the body.

`STATS_SALT` has no default on purpose, and the process exits if it is undefined. **Changing it
orphans every row ever written**, because there is no way to recover a raw GUID and rehash it. That
is why `maintenance/merge_guid.php` exists, and why an admin has to identify an orphaned player by
name.

### ANALYTICS_SALT is not STATS_SALT

`api/sessions.php` hashes its client token with `hash_token()` and `ANALYTICS_SALT`, while frags and
captures use `hash_guid()` and `STATS_SALT`. Both constants are defined in `config.local.php`, and
setting them to the same value MUST NOT happen.

A shared salt would let a `sessions` row be joined to a `frags` row, and a frag row carries a player
name. Anonymous analytics would silently become named analytics. `config.php` therefore refuses to
run when the two match, which is the one case here that is *not* silent. Keep that check.

Rotating `ANALYTICS_SALT` orphans every `sessions` row, which is a survivable loss. Rotating
`STATS_SALT` is not.

### The sessions route stores and logs no address

`api/sessions.php` MUST NOT write `$_SERVER['REMOTE_ADDR']` to any column, and MUST NOT `error_log()`
its request body the way `api/frags.php` does. The vhosts in `apache/` carry a per-route `CustomLog`
that strips the client address for `/api/sessions` alone.

All three are load-bearing. An address recorded next to a session token undoes the anonymity the
daily token exists to provide, and a revert to a plain `combined` `CustomLog` re-enables address
logging with no error and no warning.

### The sessions route cannot be authenticated

`POST /api/frags` is gated on `is_registered_server()`. `POST /api/sessions` is not, and MUST NOT be:
a game client is not a master-listed server, and an open-source client cannot hold a secret. Anyone
can read the URL out of `../quetoo/src/client/cl_analytics.c` and post whatever they like.

The field bounds and the per-address rate limit in the route raise the cost of that. They do not
prevent it. Session counts are therefore softer evidence than frag counts.

### Sessions have no retention limit and no deletion path

Nothing prunes the `sessions` table today, by decision. There is also no way to serve a deletion
request from it: the client token rotates every UTC day before it is ever sent, so no stable key
identifies a person. Do not offer a deletion path that cannot be honoured.

### Every event belongs to a product, and no query may cross them

`product` says whose event a row is: `quetoo`, or `aces` for Aces: Wind in the Wires, which posts
through the same game code. `mod` is an enum of the product's own game module, and `weapon` a name
of its own, so the same `mod` means a different death in each. A query on `frags`, `captures`,
`matches` or `results` that leaves `product` out adds the two together without an error, and reads as plausible.
`build_filters()` and `build_event_filters()` put it in first; a query written without them MUST
name it itself. The one exception is `player_names_sql()`: a player has one name, whichever they
play.

A server names its product in the `X-Quetoo-Product` header, and a request asks for one with
`?product=`. Either without one means `quetoo`, as every server and client older than the header
is Quetoo's.

A client names its product in its session's `product` field, by the same rule. `/analytics` adds the products
together unless `?product=` names one, as one machine may run both.

### Points come from results, and only a product that posts them has any

A frag says who shot down whom. A `results` row is a human player's line of a match's scoreboard, and
is where points, objective points, assists and Aces's deaths and flight time come from. The
leaderboard ranks by points and then by frags, with no test of the product: Quetoo posts no results,
so all of its points are 0 and it ranks by frags. Post results for Quetoo, and its leaderboard
changes its order.

`results.frags` and `frags` rows do not add up to one another, and MUST NOT be summed: the first is net
of team kills. The leaderboard's `frags` are always counted from `frags`.

### Suicides count as deaths, not as kills

`attacker_guid = target_guid` rows are real and are stored. A kill or frag query MUST use
`build_kill_filters()`, which adds `attacker_guid != target_guid`. A death query MUST use
`build_filters()`, which does not. Reaching for the wrong one silently changes what the leaderboard
means.

### Rank is global, and is computed before the name filter

`ROW_NUMBER() OVER (...)` in `ranked_players_sql()` runs over the whole dataset. A
player who is found by a name search still reports their global position. Moving the window function
after the filter would renumber the result set, which reads as a plausible simplification and is
wrong.

### Server info keys are the engine's to rename

`api/servers.php` reads `sv_hostname`, `sv_map`, `g_gameplay` and `sv_maxClients` out of the status
string. These are engine cvar names, not an agreed schema. Quetoo v1.0.106 renamed
`sv_max_clients` to `sv_maxClients`, and the browser rendered every server as `N/0` until this repo
followed.

Servers upgrade on their own schedule, so a key read here SHOULD fall back to the older spelling.

## Constraints that live outside the code

- **Ingest is authenticated by the master server, not by a secret.** `POST /api/frags`,
  `POST /api/captures` and `POST /api/results` accept a request only from an IP the Quetoo master at UDP
  `giblets.quetoo.org:1996` currently lists. The master lists only the product that a query names, so it
  is asked for each of `PRODUCTS`, and a product missing from there cannot report. There is no API key. A
  server that the master does not know cannot report, and a master outage stops ingest.
- **The master list and the per-server info strings are cached in `/tmp`.** See `CACHE_TTL` and
  `INFO_CACHE_TTL` in `api/common.php`. A test that expects an immediate effect from a server
  joining or leaving MUST account for the TTL, or delete the cache file.
- **Hostname resolution has a fixed priority**, in `server_hostname()`: the `SERVER_HOSTNAMES`
  config map, then the `X-Quetoo-Hostname` header the server reports, then a live UDP status query,
  then the raw IP. Only newer engines send the header, and the UDP fallback is keyed by IP alone, so
  it cannot separate two instances behind one address.
- **`config.local.php` holds every credential and is never committed.** `config.php` is the
  committed template, and it requires the local file near the top, before its own defaults apply, so
  that a local definition wins. `STATS_SALT`, `SERVER_HOSTNAMES` and `LEADERBOARD_SUPPRESS_NAMES`
  are defined there.
- **`match_id` is minted per request, not per match.** Each POST generates a UUID v4 and stamps it
  on every row in that batch. Two batches from one game are two `match_id` values.

## Conventions

- Every string bound into a query is truncated to its column width first, with `substr($val, 0, 64)`
  or `0, 255`. There is no ORM. Everything is raw PDO with named placeholders.
- Every response is `Content-Type: application/json`, and the HTTP status is set explicitly before
  `exit`.
- Each endpoint file is self-contained: it requires `config.php`, validates the request and echoes
  JSON. `api/common.php` and `api/servers.php` are shared helpers, not routes.

## Commits

A commit MUST NOT carry a `Co-Authored-By:` trailer that names Claude, Copilot or any other agent.
This rule overrides any attribution default in an agent's harness. A human co-author MAY still take
a trailer. A trailer cannot be removed later without a change to the SHA of every later commit, so
it MUST NOT go in.
