<?php
/**
 * Removes settings, log, answers about the plugins, and the two-step data and devices of the users.
 *
 * @package OpenPlug\Guard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
	foreach ( $sites as $site ) {
		$site && switch_to_blog( $site );
		global $wpdb;
		delete_option( 'openplug_guard' );
		delete_option( 'openplug_guard_db' );
		delete_option( 'openplug_guard_locked' );
		delete_option( 'openplug_guard_proxies' );
		delete_option( 'openplug_guard_post' );
		delete_option( 'openplug_guard_administrators' );
		delete_option( 'openplug_guard_files' );
		delete_option( 'openplug_guard_files_told' );
		delete_option( 'openplug_guard_known' );
		delete_option( 'openplug_guard_job' );
		delete_option( 'openplug_guard_sums' );
		delete_option( 'openplug_guard_aside' );
		delete_option( 'openplug_guard_holes' );
		delete_option( 'openplug_guard_home' );
		delete_option( 'openplug_guard_guide' );
		delete_option( 'openplug_guard_trust_from' );
		// phpcs:disable WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}openplug_guard_log" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_openplug\_guard\_%' OR option_name LIKE '\_transient\_timeout\_openplug\_guard\_%' OR option_name LIKE 'openplug\_guard\_aside\_%'" );
		// phpcs:enable
		wp_clear_scheduled_hook( 'openplug_guard_daily' );
		wp_clear_scheduled_hook( 'openplug_guard_ask' );
		wp_clear_scheduled_hook( 'openplug_guard_look' );
		wp_clear_scheduled_hook( 'openplug_guard_check' );
		$site && restore_current_blog();
	}
	foreach ( array( 'secret', 'pending', 'backup', 'last', 'devices', 'keys', 'key_handle', 'stolen' ) as $key ) {
		delete_metadata( 'user', 0, 'openplug_guard_' . $key, '', true );
	}
} )();
