# Valkey Object Cache

A WordPress persistent object cache for [Valkey](https://valkey.io), built on [Valkey GLIDE PHP](https://github.com/valkey-io/valkey-glide-php).

Status: **pre-alpha, M0** of the [implementation plan](https://github.com/rlunar/valkey-sandbox/blob/main/valkey-projects/wordpress-valkey-object-cache/plan.md). Design: [RFC](https://github.com/rlunar/valkey-sandbox/blob/main/valkey-projects/wordpress-valkey-object-cache/rfc.md). Nothing here caches yet.

## Requirements

- PHP 8.2+
- WordPress 6.1+
- The `valkey_glide` extension 1.2.0+ (`pie install valkey-io/valkey-glide-php:1.2.0`; it compiles a Rust core, see the GLIDE README)
- Valkey 8.0+ (9.0+ for numbered databases in cluster mode, 9.1+ for `CLUSTERSCAN`)

## Development

The lab one level up (`../../compose.yaml`) builds PHP 8.4 with `valkey_glide` and runs WordPress, MariaDB and Valkey. `../../compose.valkey.yaml` adds Valkey topologies with simulated zones:

```bash
cd ../..
export COMPOSE_FILE=compose.yaml:compose.valkey.yaml
docker compose --profile replicas up -d   # vk-primary (az-a) + vk-replica-b (az-b) + vk-replica-c (az-c)
docker compose --profile cluster up -d    # vk-c1..vk-c6, 3 shards, zones az-a/b/c, 16 databases
```

Checks (Composer runs in a container; tools run on the lab's PHP image):

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 install
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 test   # lint + phpstan + unit tests
```

Commits need a sign-off: run `git config core.hooksPath .githooks` once per clone.

## License

GPL-2.0-or-later. `tests/stubs/` holds Apache-2.0 GLIDE stubs used only for static analysis.
