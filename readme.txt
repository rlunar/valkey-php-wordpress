=== Valkey Object Cache ===
Contributors: valkey
Tags: object cache, valkey, cache, cluster, performance
Requires at least: 6.1
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Persistent object cache for Valkey on Valkey GLIDE PHP: cluster MGET/MSET, same-zone replica reads, cluster-wide scan, O(1) group flush.

== Description ==

Valkey Object Cache stores the WordPress object cache in [Valkey](https://valkey.io), using the official [Valkey GLIDE PHP](https://github.com/valkey-io/valkey-glide-php) client.

* **Standalone and cluster** with the same settings. `wp_cache_get_multiple()` is one `MGET`, `wp_cache_set_multiple()` one `MSET` or pipeline, and GLIDE splits them across cluster slots.
* **Same-zone reads.** With `WP_VALKEY_READ_FROM=az_affinity` and `WP_VALKEY_CLIENT_AZ`, reads go to a replica in the web server's availability zone. Measured on AWS: 43 µs p50 against 611 µs for a primary in another zone. Admin, WP-CLI, cron and non-GET requests read from primaries, so they see their own writes.
* **Group flush without blocking the server.** `WP_VALKEY_FLUSH=generation` makes `wp_cache_flush_group()` and `wp_cache_flush()` one `HINCRBY` each. The default `prefix` mode deletes only this site's keys with a cluster-wide `SCAN` and batched `UNLINK`, so a shared server keeps other sites' and apps' data. Neither mode uses Lua. `FLUSHDB` runs only if you set `WP_VALKEY_FLUSH=database`.
* **Fewer commands per page:** 28% fewer than Redis Object Cache 3.0.1 on a standalone server and 22% fewer on a cluster, measured on the same pages.
* **Failover-safe.** A 250 ms request timeout and a short host-wide backoff keep PHP workers free when a node goes away. A failed request falls back to the runtime cache and never calls `wp_die()`.
* **Locks and compare-and-set** for plugins: `valkey_cache_lock()`, `valkey_cache_unlock()`, `valkey_cache_cas()`.
* TLS with certificate verification (system roots or your own CA: `WP_VALKEY_TLS_CA_FILE`), ACL users, IAM authentication, numbered databases in cluster mode (Valkey 9.0+), OpenTelemetry traces and metrics from GLIDE.
* WP-CLI commands (`wp valkey status|enable|disable|flush|keys|nodes|migrate-from-redis-cache`), an admin page under Tools, Site Health checks, and Query Monitor statistics.

Configuration lives in `wp-config.php` or the environment (`WP_VALKEY_*`). Existing `WP_REDIS_*` settings are read when no `WP_VALKEY_*` setting is present.

The plugin is developed in the open by Valkey contributors: [source and full settings reference](https://github.com/rlunar/valkey-php-wordpress).

== Installation ==

1. Install the `valkey_glide` PHP extension, version 1.2.0 or later (see the FAQ). The plugin shows an admin notice while it is missing.
2. Configure the server in `wp-config.php`, above the "stop editing" line:

    define( 'WP_VALKEY_SERVERS', 'tls://valkey.internal:6379' );
    define( 'WP_VALKEY_TLS', true );
    // define( 'WP_VALKEY_MODE', 'cluster' );

   Put the password in the environment (`WP_VALKEY_PASSWORD`), not in the file.
3. Activate the plugin, then open **Tools > Valkey Object Cache** and click **Enable object cache**, or run `wp valkey enable`.
4. Check `wp valkey status` or **Tools > Site Health**.

Enabling copies `object-cache.php` into `wp-content/`. It never flushes Valkey.

== Frequently Asked Questions ==

= How do I install the valkey_glide extension? =

Valkey GLIDE PHP has a Rust core and no prebuilt binaries yet, so it is compiled once and copied into the PHP image (`pie install valkey-io/valkey-glide-php:1.2.0`, or the Docker build below). The build needs Rust, `cbindgen`, `protoc`, `protobuf-c`, a C compiler, git and network access: `configure` clones the GLIDE core. The runtime needs `libprotobuf-c1` and `libffi8`. Many shared hosts cannot install extensions; ask your host, or use a host that lets you build your own PHP image.

= Is there a Docker example? =

This multi-stage build is the one the plugin is tested with. It keeps the Rust toolchain out of the final image:

    FROM php:8.4-fpm AS glide
    RUN apt-get update && apt-get install -y --no-install-recommends \
          git gcc g++ make autoconf pkg-config curl ca-certificates python3 \
          libssl-dev libffi-dev libprotobuf-c-dev protobuf-c-compiler protobuf-compiler
    ENV RUSTUP_HOME=/opt/rustup CARGO_HOME=/opt/cargo PATH=/opt/cargo/bin:$PATH
    RUN curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y --profile minimal \
     && cargo install cbindgen --locked
    WORKDIR /src
    RUN curl -fsSL https://github.com/valkey-io/valkey-glide-php/releases/download/v1.2.0/valkey_glide-1.2.0.tgz \
          | tar -xz --strip-components=1 \
     && phpize && ./configure --enable-valkey-glide && make -j"$(nproc)" && make install \
     && cp "$(php-config --extension-dir)/valkey_glide.so" /valkey_glide.so

    FROM php:8.4-fpm
    COPY --from=glide /valkey_glide.so /tmp/
    RUN apt-get update && apt-get install -y --no-install-recommends libprotobuf-c1 libffi8 \
     && rm -rf /var/lib/apt/lists/* \
     && mv /tmp/valkey_glide.so "$(php-config --extension-dir)/" && docker-php-ext-enable valkey_glide

Pin the tarball's SHA-256 in your own build. The build takes about 3 minutes on a 16-core ARM64 machine.

= Can I switch from Redis Object Cache? =

Yes. Run `wp valkey migrate-from-redis-cache --dry-run`, then the same command without `--dry-run`. It reuses your `WP_REDIS_*` settings and replaces the drop-in. It deactivates Redis Object Cache without running that plugin's deactivation hook, because the hook runs `FLUSHDB`. The key layouts differ, so the cache starts cold. Add `--delete-old-keys` to remove the old keys.

= Does it work with Redis? =

It targets Valkey 8.0 and later. Some features need newer Valkey: compare-and-set needs 8.1, and numbered databases in cluster mode need 9.0.

= How do same-zone reads work? =

Set `WP_VALKEY_READ_FROM` to `az_affinity` (replicas in the same zone) or `az_affinity_replicas_and_primary` (any node in the same zone), and `WP_VALKEY_CLIENT_AZ` to the zone of the web server, for example `use1-az1`. Each Valkey node needs its `availability-zone` setting. Requests that write, and admin, cron and WP-CLI requests, always read from primaries.

= What happens when Valkey is down? =

The request carries on with the in-memory runtime cache and logs one line. After a connection error every PHP worker on the host skips Valkey for 5 seconds (`WP_VALKEY_BACKOFF_SECONDS`), except 1 request in 20 that checks whether it is back.

= Does the plugin send data anywhere else? =

No. It only connects to the Valkey servers you configure, and to an OpenTelemetry endpoint if you set one.

== Changelog ==

= 0.1.0 =
* First release: standalone and cluster, same-zone reads, generation and scan flushes, locks and compare-and-set, failover backoff, WP-CLI, admin page, Site Health, migration from Redis Object Cache.

== Upgrade Notice ==

= 0.1.0 =
First release.
