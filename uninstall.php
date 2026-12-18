<?php
/**
 * Uninstall: remove our wp-content/object-cache.php if it is still there (deactivation normally
 * already did). Valkey is not flushed, and the plugin stores no options or database tables.
 *
 * @package Valkey\ObjectCache
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

\Valkey\ObjectCache\DropIn::on_deactivate( true );
