# Valkey Object Cache

A WordPress persistent object cache for [Valkey](https://valkey.io), built on [Valkey GLIDE PHP](https://github.com/valkey-io/valkey-glide-php).

Status: **0.1.0**, not yet on WordPress.org. It implements the full object cache contract for standalone and cluster Valkey and passes the contract checks below.

## What it does

- Every `wp_cache_*` function, and `wp_cache_supports()` for `add_multiple`, `set_multiple`, `get_multiple`, `delete_multiple`, `flush_runtime` and `flush_group`.
- Standalone and **cluster** mode with the same settings. `get_multiple` is one `MGET` and `set_multiple` is one `MSET` (or one pipeline when a TTL is set). `delete_multiple` is one pipeline. GLIDE splits each across slots in cluster mode.
- **AZ-affinity reads** (`WP_VALKEY_READ_FROM=az_affinity` + `WP_VALKEY_CLIENT_AZ`). Admin, WP-CLI, cron and non-GET requests read from primaries so they see their own writes.
- **Numbered databases in cluster mode** (Valkey 9.0, `cluster-databases`) through `WP_VALKEY_DATABASE`.
- Group flush in two styles:
  - **Generation counters** (`WP_VALKEY_FLUSH=generation`): `flush_group()` and `flush()` are one `HINCRBY` each. Old keys are never read again and expire through `WP_VALKEY_ORPHAN_TTL`. No `SCAN`, `FLUSHDB` or Lua, so it works on shared clusters and with prefix-restricted ACLs.
  - **Cluster-wide `SCAN`** (`ClusterScanCursor`) with batched `UNLINK`, without Lua or blocking the server.
- Persistent, lazy connections. PHP-FPM workers keep the connection and cluster topology, and a page served from the runtime cache never connects. There's also a circuit breaker.
- **Locks and compare-and-set** for plugins: `valkey_cache_lock()` / `valkey_cache_unlock()` (`SET NX EX` + `DELIFEQ`, with a Lua fallback before Valkey 9.0) and `valkey_cache_cas()` (`SET IFEQ`, Valkey 8.1+). Locks live outside groups, so flushes never release them.
- **OpenTelemetry** traces and metrics from GLIDE (`WP_VALKEY_OTEL_*`).
- TLS, ACL users, IAM authentication (ElastiCache / MemoryDB). Clients identify as `valkey-object-cache(WordPress/x.y.z)` in `CLIENT LIST`.
- Type-preserving values: integers are stored raw so `incr`/`decr` stay atomic. Values written by Redis Object Cache decode correctly. Its key layout differs, though, so the cache starts cold after migrating.
- Graceful failure: the first error switches the rest of the request to the runtime cache and logs one line. It never calls `wp_die()`. After a connection error, every worker on the host backs off for a few seconds, so a failover doesn't tie up the PHP pool on timeouts. Measured in a 5-minute soak with a hard primary loss: 0 errors, p99 310 ms, against 6.8 s without the backoff.
- Reads the existing `WP_REDIS_*` settings when no `WP_VALKEY_*` setting is present, and reports the ones it ignores.

Benchmarks: on AWS, same-zone replica reads took 43 µs p50 against 611 µs for a primary in another zone.

## Requirements

- PHP 8.2+, WordPress 6.1+
- The `valkey_glide` extension 1.2.0+. It has no prebuilt binaries: `pie install valkey-io/valkey-glide-php:1.2.0` compiles a Rust core, so build it into your PHP image. `../../docker/php/Dockerfile` shows a multi-stage build.
- Valkey 8.0+ (9.0+ for numbered databases in cluster mode)

## Install

```bash
wp plugin activate valkey-object-cache
wp valkey enable          # copies drop-in/object-cache.php to wp-content/ (never flushes Valkey)
wp valkey status
```

`wp valkey disable` removes the drop-in. `wp valkey flush [--group=<group>]` flushes everything, or one group. `wp valkey keys [--group=<group>]` counts keys with a cluster-wide scan. `wp valkey nodes` lists servers with role, zone, version, memory and eviction, plus findings.

The admin page is **Tools > Valkey Object Cache** (Network Admin > Settings on multisite). It shows status, nodes and findings, with enable, disable and flush buttons. Site Health gets a test (zone match, eviction policy, evictions, version skew, ignored settings) and an Info section.

### From Redis Object Cache

```bash
wp valkey migrate-from-redis-cache --dry-run
wp valkey migrate-from-redis-cache --delete-old-keys
```

This reuses the `WP_REDIS_*` settings. It deactivates Redis Object Cache without its deactivation hook, which runs `FLUSHDB`, and replaces its drop-in. `--delete-old-keys` removes the keys Redis Object Cache wrote (they have no TTL by default). The cache starts cold because the key layouts differ.

## Settings

Set them in `wp-config.php` with `define()`, or as environment variables with the same name. Secrets belong in the environment.

| Setting | Default | Meaning |
|---|---|---|
| `WP_VALKEY_MODE` | `standalone` | `standalone` or `cluster` |
| `WP_VALKEY_SERVERS` | `127.0.0.1:6379` | Seed addresses, a list or comma string: `host:port`, `tls://host:port`, `[::1]:6379` |
| `WP_VALKEY_HOST`, `WP_VALKEY_PORT` | | Single server (instead of `SERVERS`) |
| `WP_VALKEY_TLS`, `WP_VALKEY_TLS_VERIFY` | `false`, `true` | TLS, certificate verification |
| `WP_VALKEY_TLS_CA_FILE` | system roots | PEM file with the CA that signed the server certificate (private CAs). Falls back to `cafile` in `WP_REDIS_SSL_CONTEXT` |
| `WP_VALKEY_USERNAME`, `WP_VALKEY_PASSWORD` | | ACL user and password |
| `WP_VALKEY_IAM` | | IAM for ElastiCache/MemoryDB: `{"cluster_name":..,"region":..,"service":"elasticache"}` (needs TLS and username) |
| `WP_VALKEY_DATABASE` | `0` | Database number (cluster: Valkey 9.0+ with `cluster-databases > 1`) |
| `WP_VALKEY_PREFIX` | `WP_CACHE_KEY_SALT` + `$table_prefix` without `_` | Key prefix: keys are `{prefix}:{blog or g}:{group}:{key}`. Sites that share a Valkey database need different prefixes: set this, or `WP_CACHE_KEY_SALT` |
| `WP_VALKEY_READ_FROM` | `primary` | `primary`, `prefer_replica`, `az_affinity`, `az_affinity_replicas_and_primary`, `az_affinity_all_nodes` |
| `WP_VALKEY_CLIENT_AZ` | | This web server's zone, e.g. `use1-az1` (required for `az_affinity*`) |
| `WP_VALKEY_PERSISTENT` | `true` | Keep the client in the PHP-FPM worker between requests |
| `WP_VALKEY_TIMEOUT_MS`, `WP_VALKEY_CONNECT_TIMEOUT_MS` | `250`, `1000` | Request and connection timeouts. Keep the request timeout short: during a failover each waiting request holds a PHP worker |
| `WP_VALKEY_BACKOFF_SECONDS`, `WP_VALKEY_BACKOFF_PROBE` | `5`, `20` | After a connection error or timeout, requests on this host skip Valkey for this many seconds, except 1 in N that probe it. Prevents PHP worker starvation during failovers (0 disables) |
| `WP_VALKEY_SERIALIZER` | `php` | `php` or `igbinary` |
| `WP_VALKEY_MAXTTL` | `0` | Upper bound for expirations, seconds |
| `WP_VALKEY_FLUSH` | `prefix` | `prefix` (SCAN + UNLINK of this site's prefix; safe on a shared server), `generation` (counters; O(1) flushes) or `database` (`FLUSHDB`, all primaries in cluster mode: only for a database this site owns) |
| `WP_VALKEY_ORPHAN_TTL` | `86400` | Generation mode: TTL for values written without one, so old generations expire |
| `WP_VALKEY_OTEL_ENDPOINT` | | OpenTelemetry endpoint for traces and metrics: `grpc://host:4317`, `http://host:4318/...`, `file:///path` |
| `WP_VALKEY_OTEL_TRACES_ENDPOINT`, `WP_VALKEY_OTEL_METRICS_ENDPOINT` | | Separate endpoints |
| `WP_VALKEY_OTEL_SAMPLE`, `WP_VALKEY_OTEL_FLUSH_INTERVAL_MS` | `1`, `5000` | Percent of commands traced, export interval |
| `WP_VALKEY_GLOBAL_GROUPS`, `WP_VALKEY_IGNORED_GROUPS` | | Extra global groups, groups kept in the runtime cache only |
| `WP_VALKEY_DISABLED` | `false` | The drop-in defines nothing and WordPress uses its runtime cache |
| `WP_VALKEY_PLUGIN_DIR` | `wp-content/plugins/valkey-object-cache` | Where the drop-in finds the plugin |

## Development

The lab one level up builds PHP 8.4 with `valkey_glide` and mounts this folder into WordPress. `compose.valkey.yaml` adds Valkey topologies with zones:

```bash
cd ../..
export COMPOSE_FILE=compose.yaml:compose.valkey.yaml
docker compose --profile replicas --profile cluster up -d
```

The `cluster` profile has 3 shards with 1 primary and 2 replicas each, and every shard has one node in each of `az-a`, `az-b` and `az-c`. Measured with the plugin's factory: `az_affinity` + `client_az=az-c` sent 300/300 reads to the az-c replicas, and `az_affinity_replicas_and_primary` + `az-b` sent 300/300 to the in-zone primaries.

Checks:

```bash
# Lint (WPCS), PHPStan level 8, unit tests (no server needed)
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$PWD":/app -w /app composer:2 test

# Contract checks inside WordPress against real servers (from ../..)
T=wp-content/plugins/valkey-object-cache/tests/integration/contract.php
W() { docker compose exec -T -u www-data -e HOME=/tmp "$@" php wp eval-file $T; }
W                                                               # standalone
W -e WP_VALKEY_MODE=cluster -e WP_VALKEY_SERVERS=vk-c1:6379    # 3-shard cluster
W -e WP_VALKEY_MODE=cluster -e WP_VALKEY_SERVERS=vk-c1:6379 -e WP_VALKEY_DATABASE=3
W -e WP_VALKEY_MODE=cluster -e WP_VALKEY_SERVERS=vk-c1:6379 -e WP_VALKEY_FLUSH=generation -e WP_VALKEY_READ_FROM=az_affinity -e WP_VALKEY_CLIENT_AZ=az-c
```

Commits need a sign-off: run `git config core.hooksPath .githooks` once per clone.

Release zip: `bin/build-zip.sh` builds `build/valkey-object-cache-<version>.zip` from HEAD with `git archive`. `.gitattributes` leaves out tests, tooling and CI; `readme.txt` is the WordPress.org readme.

## License

GPL-2.0-or-later. `tests/stubs/` holds Apache-2.0 GLIDE stubs used only for static analysis.
