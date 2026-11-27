# Valkey Object Cache

A WordPress persistent object cache for [Valkey](https://valkey.io), built on [Valkey GLIDE PHP](https://github.com/valkey-io/valkey-glide-php).

Status: **draft (0.1.0-dev)**. It implements the full object cache contract for standalone and cluster Valkey and passes the contract checks below. Design: [RFC](https://github.com/rlunar/valkey-sandbox/blob/main/valkey-projects/wordpress-valkey-object-cache/rfc.md). Plan: [plan.md](https://github.com/rlunar/valkey-sandbox/blob/main/valkey-projects/wordpress-valkey-object-cache/plan.md).

## What it does

- Every `wp_cache_*` function, and `wp_cache_supports()` for `add_multiple`, `set_multiple`, `get_multiple`, `delete_multiple`, `flush_runtime` and `flush_group`.
- Standalone and **cluster** mode with the same settings. `get_multiple` is one `MGET` and `set_multiple` is one `MSET` (or one pipeline when a TTL is set). `delete_multiple` is one pipeline. GLIDE splits each across slots in cluster mode.
- **AZ-affinity reads** (`WP_VALKEY_READ_FROM=az_affinity` + `WP_VALKEY_CLIENT_AZ`). Admin, WP-CLI, cron and non-GET requests read from primaries so they see their own writes.
- **Numbered databases in cluster mode** (Valkey 9.0, `cluster-databases`) through `WP_VALKEY_DATABASE`.
- Group flush with cluster-wide `SCAN` (`ClusterScanCursor`) and batched `UNLINK`, without Lua or blocking the server.
- Persistent, lazy connections. PHP-FPM workers keep the connection and cluster topology, and a page served from the runtime cache never connects. There's also a circuit breaker.
- TLS, ACL users, IAM authentication (ElastiCache / MemoryDB). Clients identify as `valkey-object-cache(WordPress/x.y.z)` in `CLIENT LIST`.
- Type-preserving values: integers are stored raw so `incr`/`decr` stay atomic. It reads values written by Redis Object Cache, so migrating keeps the cache warm.
- Graceful failure: the first error switches the rest of the request to the runtime cache and logs one line. It never calls `wp_die()`.
- Reads the existing `WP_REDIS_*` settings when no `WP_VALKEY_*` setting is present, and reports the ones it ignores.

Not yet: an admin screen, generation-based group flush, OpenTelemetry settings, Query Monitor panel, and the other milestones in the plan.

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

`wp valkey disable` removes the drop-in. `wp valkey flush [--group=<group>]` flushes everything, or one group.

## Settings

Set them in `wp-config.php` with `define()`, or as environment variables with the same name. Secrets belong in the environment.

| Setting | Default | Meaning |
|---|---|---|
| `WP_VALKEY_MODE` | `standalone` | `standalone` or `cluster` |
| `WP_VALKEY_SERVERS` | `127.0.0.1:6379` | Seed addresses, a list or comma string: `host:port`, `tls://host:port`, `[::1]:6379` |
| `WP_VALKEY_HOST`, `WP_VALKEY_PORT` | | Single server (instead of `SERVERS`) |
| `WP_VALKEY_TLS`, `WP_VALKEY_TLS_VERIFY` | `false`, `true` | TLS, certificate verification |
| `WP_VALKEY_USERNAME`, `WP_VALKEY_PASSWORD` | | ACL user and password |
| `WP_VALKEY_IAM` | | IAM for ElastiCache/MemoryDB: `{"cluster_name":..,"region":..,"service":"elasticache"}` (needs TLS and username) |
| `WP_VALKEY_DATABASE` | `0` | Database number (cluster: Valkey 9.0+ with `cluster-databases > 1`) |
| `WP_VALKEY_PREFIX` | `$table_prefix` without `_` | Key prefix: keys are `{prefix}:{blog or g}:{group}:{key}` |
| `WP_VALKEY_READ_FROM` | `primary` | `primary`, `prefer_replica`, `az_affinity`, `az_affinity_replicas_and_primary`, `az_affinity_all_nodes` |
| `WP_VALKEY_CLIENT_AZ` | | This web server's zone, e.g. `use1-az1` (required for `az_affinity*`) |
| `WP_VALKEY_PERSISTENT` | `true` | Keep the client in the PHP-FPM worker between requests |
| `WP_VALKEY_TIMEOUT_MS`, `WP_VALKEY_CONNECT_TIMEOUT_MS` | `1000`, `1000` | Request and connection timeouts |
| `WP_VALKEY_SERIALIZER` | `php` | `php` or `igbinary` |
| `WP_VALKEY_MAXTTL` | `0` | Upper bound for expirations, seconds |
| `WP_VALKEY_FLUSH` | `database` | `database` (`FLUSHDB`, all primaries in cluster mode) or `prefix` (SCAN + UNLINK of the prefix) |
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
```

Commits need a sign-off: run `git config core.hooksPath .githooks` once per clone.

## License

GPL-2.0-or-later. `tests/stubs/` holds Apache-2.0 GLIDE stubs used only for static analysis.
