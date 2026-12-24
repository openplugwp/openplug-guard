<?php
/**
 * Activity log.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Table name.
 *
 * @return string
 */
function table() {
	global $wpdb;
	return $wpdb->prefix . 'openplug_guard_log';
}

/**
 * Creates or updates the table.
 */
function install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = table();
	dbDelta(
		"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			event varchar(40) NOT NULL,
			detail text NOT NULL,
			username varchar(60) NOT NULL,
			ip varchar(45) NOT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY event (event)
		) {$wpdb->get_charset_collate()};"
	);
	if ( ! wp_next_scheduled( 'openplug_guard_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'openplug_guard_daily' );
	}
	know_administrators();
	keep_last_check();
	update_option( 'openplug_guard_db', TABLE );
}

// On every request and not only in the admin: after an automatic update, visitors come first.
add_action(
	'init',
	function () {
		if ( TABLE !== get_option( 'openplug_guard_db' ) ) {
			install();
		}
	},
	0
);
add_filter(
	'wpmu_drop_tables',
	function ( $tables ) {
		$tables[] = table();
		return $tables;
	}
);

/**
 * Names of the events.
 *
 * @return array
 */
function events() {
	return array(
		'login'              => __( 'Logged in', 'openplug-guard' ),
		'login_failed'       => __( 'Login failed', 'openplug-guard' ),
		'locked'             => __( 'Address locked out', 'openplug-guard' ),
		'address_blocked'    => __( 'Address that never gets in', 'openplug-guard' ),
		'unlocked'           => __( 'Address let back in', 'openplug-guard' ),
		'unlock_sent'        => __( 'Link to come back in sent by email', 'openplug-guard' ),
		'logged_out'         => __( 'Logged out by an administrator', 'openplug-guard' ),
		'all_logged_out'     => __( 'Everybody logged out by an administrator', 'openplug-guard' ),
		'password_asked'     => __( 'Asked to choose a new password', 'openplug-guard' ),
		'programs_out'       => __( 'Application passwords deleted', 'openplug-guard' ),
		'powers_off'         => __( 'Powers taken away', 'openplug-guard' ),
		'guide_started'      => __( 'Emergency guide started', 'openplug-guard' ),
		'device_new'         => __( 'Administrator on a new device', 'openplug-guard' ),
		'admin_new'          => __( 'New administrator', 'openplug-guard' ),
		'files_changed'      => __( 'Files that need a look', 'openplug-guard' ),
		'file_repaired'      => __( 'File put back as it was published', 'openplug-guard' ),
		'file_undone'        => __( 'File brought back as it was before', 'openplug-guard' ),
		'code_failed'        => __( 'Wrong verification code', 'openplug-guard' ),
		'code_locked'        => __( 'Too many wrong codes: someone may know the password', 'openplug-guard' ),
		'two_step_on'        => __( 'Two-step verification turned on', 'openplug-guard' ),
		'two_step_off'       => __( 'Two-step verification turned off', 'openplug-guard' ),
		'key_added'          => __( 'Fingerprint or face added to an account', 'openplug-guard' ),
		'key_removed'        => __( 'Fingerprint or face removed from an account', 'openplug-guard' ),
		'key_refused'        => __( 'Device refused: there may be a copy of it', 'openplug-guard' ),
		'password_reset'     => __( 'Password changed', 'openplug-guard' ),
		'user_added'         => __( 'User added', 'openplug-guard' ),
		'user_deleted'       => __( 'User deleted', 'openplug-guard' ),
		'role_changed'       => __( 'Role changed', 'openplug-guard' ),
		'plugin_activated'   => __( 'Plugin activated', 'openplug-guard' ),
		'plugin_deactivated' => __( 'Plugin deactivated', 'openplug-guard' ),
		'plugin_deleted'     => __( 'Plugin deleted', 'openplug-guard' ),
		'theme_changed'      => __( 'Theme changed', 'openplug-guard' ),
		'installed'          => __( 'Installed', 'openplug-guard' ),
		'updated'            => __( 'Installed or updated', 'openplug-guard' ),
		'setting_changed'    => __( 'Setting changed', 'openplug-guard' ),
		'post_deleted'       => __( 'Content deleted', 'openplug-guard' ),
	);
}

/**
 * Writes an event.
 *
 * @param string $event    Event name.
 * @param string $detail   What it is about.
 * @param string $username Who did it. Empty: the current user.
 */
function record( $event, $detail = '', $username = '' ) {
	global $wpdb;
	if ( ! settings()->get( 'log' ) || ! get_option( 'openplug_guard_db' ) ) {
		return;
	}
	if ( '' === $username ) {
		$user     = wp_get_current_user();
		$username = $user->exists() ? $user->user_login : '';
	}
	// phpcs:ignore WordPress.DB
	$wpdb->insert(
		table(),
		array(
			'created'  => current_time( 'mysql', true ),
			'event'    => $event,
			'detail'   => mb_substr( (string) $detail, 0, 1000 ),
			'username' => mb_substr( $username, 0, 60 ),
			'ip'       => written_ip(),
		)
	);
	if ( 1 === wp_rand( 1, 100 ) ) {
		trim_log( $event ); // A program that tries passwords all day must not fill the database before tonight.
	}

	/**
	 * Fires after an event is logged, for example to send an alert.
	 *
	 * @param string $event    Event name.
	 * @param string $detail   What it is about.
	 * @param string $username Who did it.
	 */
	do_action( 'openplug_guard_event', $event, $detail, $username );
}

/**
 * Address of the visitor as it can be kept: whole, or without its last part.
 *
 * @return string
 */
function written_ip() {
	return written( ip() );
}

/**
 * An address as it can be kept.
 *
 * @param string $ip Address.
 * @return string
 */
function written( $ip ) {
	return settings()->get( 'log_ip' ) ? $ip : wp_privacy_anonymize_ip( $ip );
}

/**
 * Keeps the last 50,000 events of a kind. Each kind on its own, so that a flood of one does not hide the others.
 *
 * @param string $event Event name.
 */
function trim_log( $event ) {
	global $wpdb;
	// phpcs:disable WordPress.DB
	$last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE event = %s ORDER BY id DESC LIMIT 1 OFFSET 50000', table(), $event ) );
	if ( $last ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event = %s AND id <= %d', table(), $event, $last ) );
	}
	// phpcs:enable
}

/**
 * Name of a plugin that is being deleted, with its file.
 *
 * @param string $plugin Main file.
 * @return string
 */
function deleted_name( $plugin ) {
	static $names = array();
	if ( ! isset( $names[ $plugin ] ) ) {
		$path             = WP_PLUGIN_DIR . '/' . $plugin;
		$data             = is_file( $path ) ? get_file_data( $path, array( 'name' => 'Plugin Name' ) ) : array( 'name' => '' );
		$names[ $plugin ] = '' === $data['name'] ? $plugin : str_replace( ', ', ' ', $data['name'] ) . ' (' . $plugin . ')';
	}
	return $names[ $plugin ];
}

/**
 * What an upgrader has just installed: it tells only the kind.
 *
 * @param object $upgrader Upgrader.
 * @param string $kind     plugin or theme.
 * @return string File of the plugin, folder of the theme, or empty.
 */
function installed_item( $upgrader, $kind ) {
	if ( 'plugin' === $kind && $upgrader instanceof \Plugin_Upgrader ) {
		return (string) $upgrader->plugin_info();
	}
	$theme = 'theme' === $kind && $upgrader instanceof \Theme_Upgrader ? $upgrader->theme_info() : null;
	return $theme instanceof \WP_Theme ? $theme->get_stylesheet() : '';
}

add_action(
	'wp_login',
	function ( $login ) {
		record( 'login', '', $login );
	}
);
add_action(
	'wp_login_failed',
	function ( $login, $error = null ) {
		// Who is locked out keeps trying: the lock, or the choice of the owner, is already in the list.
		if ( ! is_wp_error( $error ) || ! array_intersect( array( 'openplug_locked', 'openplug_blocked' ), $error->get_error_codes() ) ) {
			record( 'login_failed', '', (string) $login );
		}
	},
	10,
	2
);
add_action(
	'after_password_reset',
	function ( $user ) {
		record( 'password_reset', $user->user_login );
	}
);
add_action(
	'user_register',
	function ( $id ) {
		$user = get_userdata( $id );
		record( 'user_added', $user ? $user->user_login . ' (' . implode( ', ', $user->roles ) . ')' : $id );
	}
);
add_action(
	'delete_user',
	function ( $id ) {
		$user = get_userdata( $id );
		record( 'user_deleted', $user ? $user->user_login : $id );
	}
);
add_action(
	'set_user_role',
	function ( $id, $role, $old ) {
		$user = get_userdata( $id );
		if ( $user && $old && array( $role ) !== $old ) {
			record( 'role_changed', $user->user_login . ': ' . implode( ', ', $old ) . ' > ' . $role );
		}
	},
	10,
	3
);
add_action(
	'activated_plugin',
	function ( $plugin ) {
		record( 'plugin_activated', $plugin );
	}
);
add_action(
	'deactivated_plugin',
	function ( $plugin ) {
		record( 'plugin_deactivated', $plugin );
	}
);
add_action(
	'delete_plugin',
	function ( $plugin ) {
		deleted_name( $plugin ); // Later there is no file to read it from.
	}
);
add_action(
	'deleted_plugin',
	function ( $plugin, $deleted ) {
		if ( $deleted ) {
			record( 'plugin_deleted', deleted_name( $plugin ) );
		}
	},
	10,
	2
);
add_action(
	'switch_theme',
	function ( $name ) {
		record( 'theme_changed', $name );
	}
);
add_action(
	'upgrader_process_complete',
	function ( $upgrader, $data ) {
		$items = array();
		foreach ( array( 'plugins', 'themes', 'plugin', 'theme' ) as $key ) {
			$items = array_merge( $items, isset( $data[ $key ] ) ? (array) $data[ $key ] : array() );
		}
		$kind = isset( $data['type'] ) ? $data['type'] : '';
		$new  = isset( $data['action'] ) && 'install' === $data['action'];
		if ( $new && ! $items ) {
			$items = array_filter( array( installed_item( $upgrader, $kind ) ) );
		}
		record( $new ? 'installed' : 'updated', trim( $kind . ': ' . implode( ', ', $items ), ': ' ) );
	},
	10,
	2
);
add_action(
	'updated_option',
	function ( $option, $old = null, $value = null ) {
		// The ones an intruder would touch, with what they were: to put them back one must know it.
		if ( 'openplug_guard' === $option ) {
			record( 'setting_changed', $option );
		} elseif ( in_array( $option, array( 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'blog_public' ), true ) ) {
			record( 'setting_changed', is_scalar( $old ) && is_scalar( $value ) ? $option . ': ' . mb_substr( (string) $old, 0, 300 ) . ' > ' . mb_substr( (string) $value, 0, 300 ) : $option );
		}
	},
	10,
	3
);
add_action(
	'before_delete_post',
	function ( $id, $post ) {
		if ( ! in_array( $post->post_type, array( 'revision', 'customize_changeset', 'oembed_cache' ), true ) && 'auto-draft' !== $post->post_status ) {
			record( 'post_deleted', $post->post_type . ': ' . $post->post_title );
		}
	},
	10,
	2
);
add_action(
	'openplug_guard_daily',
	function () {
		global $wpdb;
		$days = (int) settings()->get( 'days' );
		if ( $days > 0 ) {
			// phpcs:ignore WordPress.DB
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s', table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}
);
