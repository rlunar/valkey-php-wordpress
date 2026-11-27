<?php
/**
 * Tools > Valkey Object Cache (Network Admin > Settings on multisite): status, nodes,
 * findings, and enable / disable / flush actions. Configuration stays in wp-config.php
 * or the environment; this page has no settings form.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Admin screen and drop-in lifecycle hooks.
 */
final class Admin {

	private const SLUG   = 'valkey-object-cache';
	private const ACTION = 'valkey_object_cache';

	/**
	 * Transient holding the last action result for the current user.
	 */
	private static function notice_key(): string {
		return 'valkey_object_cache_notice_' . get_current_user_id();
	}

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_init', array( self::class, 'update_dropin' ) );
		add_action( is_multisite() ? 'network_admin_notices' : 'admin_notices', array( self::class, 'notices' ) );
	}

	/**
	 * Capability needed for every action.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'valkey_object_cache_capability', is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * URL of the screen.
	 */
	public static function url(): string {
		return is_multisite() ? network_admin_url( 'settings.php?page=' . self::SLUG ) : admin_url( 'tools.php?page=' . self::SLUG );
	}

	/**
	 * Menu entry.
	 */
	public static function menu(): void {
		$parent = is_multisite() ? 'settings.php' : 'tools.php';
		add_submenu_page( $parent, 'Valkey Object Cache', 'Valkey Object Cache', self::capability(), self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Keep the installed drop-in in step with the plugin version (only our own drop-in).
	 */
	public static function update_dropin(): void {
		if ( wp_doing_ajax() || ! current_user_can( self::capability() ) || ! wp_is_file_mod_allowed( 'valkey_object_cache_dropin' ) ) {
			return;
		}
		$dropin = DropIn::create();
		if ( DropIn::STATUS_OUTDATED === $dropin->status() ) {
			try {
				$dropin->install();
			} catch ( \RuntimeException $e ) {
				set_transient( self::notice_key(), array( 'error', $e->getMessage() ), 60 );
			}
		}
	}

	/**
	 * Notices: action results, and a missing or foreign drop-in (plugins screen and ours only).
	 */
	public static function notices(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$notice = get_transient( self::notice_key() );
		if ( is_array( $notice ) ) {
			delete_transient( self::notice_key() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'error' === $notice[0] ? 'error' : 'success' ), esc_html( (string) $notice[1] ) );
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->base, array( 'plugins', 'plugins-network' ), true ) ) {
			return;
		}
		$dropin = DropIn::create();
		$status = $dropin->status();
		if ( DropIn::STATUS_FOREIGN === $status ) {
			$message = sprintf( 'Valkey Object Cache is inactive: wp-content/object-cache.php belongs to "%s".', $dropin->installed_name() );
		} elseif ( DropIn::STATUS_MISSING === $status ) {
			$message = 'Valkey Object Cache is installed but not enabled.';
		} else {
			return;
		}
		printf( '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>', esc_html( $message ), esc_url( self::url() ), esc_html__( 'Open Valkey Object Cache', 'valkey-object-cache' ) );
	}

	/**
	 * Handle enable / disable / flush (POST, nonce and capability checked).
	 */
	public static function handle(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the object cache.', 'valkey-object-cache' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$dropin    = DropIn::create();
		try {
			switch ( $operation ) {
				case 'enable':
					$dropin->install( isset( $_POST['force'] ) );
					$notice = array( 'success', 'Object cache enabled.' );
					break;
				case 'disable':
					$dropin->remove();
					$notice = array( 'success', 'Object cache disabled.' );
					break;
				case 'flush':
					$notice = wp_cache_flush() ? array( 'success', 'Cache flushed.' ) : array( 'error', 'Flush failed.' );
					break;
				default:
					$notice = array( 'error', 'Unknown action.' );
			}
		} catch ( \RuntimeException $e ) {
			$notice = array( 'error', $e->getMessage() );
		}
		set_transient( self::notice_key(), $notice, 60 );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * The screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$dropin   = DropIn::create();
		$status   = $dropin->status();
		$cache    = $GLOBALS['wp_object_cache'] ?? null;
		$cache    = $cache instanceof ObjectCache ? $cache : null;
		$nodes    = $cache?->nodes();
		$findings = Health::findings( $cache, $nodes );
		$info     = null === $cache ? array() : $cache->info();

		echo '<div class="wrap"><h1>Valkey Object Cache</h1>';

		foreach ( $findings as $finding ) {
			$class = Health::GOOD === $finding['status'] ? 'notice-success' : ( Health::CRITICAL === $finding['status'] ? 'notice-error' : 'notice-warning' );
			printf( '<div class="notice inline %s"><p>%s</p></div>', esc_attr( $class ), esc_html( $finding['message'] ) );
		}

		echo '<h2>Status</h2><table class="widefat striped" style="max-width:60em"><tbody>';
		$rows = array(
			'Drop-in'          => DropIn::STATUS_FOREIGN === $status ? $status . ' (' . $dropin->installed_name() . ')' : $status,
			'Connection'       => (string) ( $info['status'] ?? 'not active' ),
			'Server'           => trim( (string) ( $info['server'] ?? '' ) . ' ' . (string) ( $info['version'] ?? '' ) ),
			'Mode'             => (string) ( $info['mode'] ?? '' ),
			'Keys'             => null === ( $info['keys'] ?? null ) ? '' : number_format_i18n( (int) $info['keys'] ),
			'Reads'            => trim( (string) ( $info['read_from'] ?? '' ) . ( empty( $info['client_az'] ) ? '' : ' (client zone ' . $info['client_az'] . ')' ) ),
			'Flush'            => (string) ( $info['flush'] ?? '' ),
			'Valkey GLIDE PHP' => (string) phpversion( 'valkey_glide' ),
			'This request'     => null === $cache ? '' : sprintf( '%d hits, %d misses, %d Valkey calls, %s ms', $info['hits'], $info['misses'], $info['calls'], $info['time_ms'] ),
		);
		foreach ( $rows as $label => $value ) {
			printf( '<tr><th scope="row" style="width:14em">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</tbody></table>';

		if ( is_array( $nodes ) && array() !== $nodes ) {
			echo '<h2>Nodes</h2><table class="widefat striped" style="max-width:60em"><thead><tr><th>Address</th><th>Role</th><th>Zone</th><th>Version</th><th>Memory</th><th>Eviction</th><th>Evicted</th></tr></thead><tbody>';
			foreach ( $nodes as $node ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s / %s</td><td>%s</td><td>%s</td></tr>',
					esc_html( $node['address'] ),
					esc_html( $node['role'] ),
					esc_html( '' === $node['zone'] ? '-' : $node['zone'] ),
					esc_html( $node['version'] ),
					esc_html( (string) size_format( $node['used_memory'] ) ),
					esc_html( $node['maxmemory'] > 0 ? (string) size_format( $node['maxmemory'] ) : 'no limit' ),
					esc_html( $node['maxmemory_policy'] ),
					esc_html( number_format_i18n( $node['evicted_keys'] ) )
				);
			}
			echo '</tbody></table>';
		}

		echo '<h2>Actions</h2><p>';
		if ( DropIn::STATUS_VALID !== $status ) {
			self::button( 'enable', DropIn::STATUS_FOREIGN === $status ? 'Replace the other drop-in and enable' : 'Enable object cache', DropIn::STATUS_FOREIGN === $status, 'button-primary' );
		} else {
			self::button( 'flush', 'Flush cache', false, 'button' );
			self::button( 'disable', 'Disable object cache', false, 'button' );
		}
		echo '</p><p class="description">Settings live in wp-config.php or the environment (WP_VALKEY_*). See the plugin README.</p></div>';
	}

	/**
	 * One POST button.
	 *
	 * @param string $operation Operation.
	 * @param string $label     Label.
	 * @param bool   $force     Send force=1.
	 * @param string $css_class Button class.
	 */
	private static function button( string $operation, string $label, bool $force, string $css_class ): void {
		printf( '<form method="post" action="%s" style="display:inline-block;margin-right:.5em">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::ACTION );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="operation" value="%s">', esc_attr( self::ACTION ), esc_attr( $operation ) );
		if ( $force ) {
			echo '<input type="hidden" name="force" value="1">';
		}
		printf( '<button type="submit" class="button %s">%s</button></form>', esc_attr( $css_class ), esc_html( $label ) );
	}
}
