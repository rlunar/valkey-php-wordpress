<?php
/**
 * PHPUnit bootstrap. Unit tests run without WordPress or a Valkey server.
 *
 * @package Valkey\ObjectCache
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
require dirname( __DIR__ ) . '/vendor/autoload.php';
