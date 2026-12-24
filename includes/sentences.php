<?php
/**
 * The list of activity, written as sentences: who did what, and when.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Parts of the list, each with its events.
 *
 * @return array[] Name => title, events (empty: all of them).
 */
function log_parts() {
	$logins = array( 'login', 'logged_out', 'all_logged_out', 'address_blocked', 'unlocked', 'unlock_sent', 'device_new', 'code_locked', 'key_refused' );
	$people = array( 'admin_new', 'user_added', 'user_deleted', 'role_changed', 'powers_off', 'password_reset', 'password_asked', 'two_step_on', 'two_step_off', 'key_added', 'key_removed', 'programs_out', 'guide_started' );
	$site   = array( 'plugin_activated', 'plugin_deactivated', 'plugin_deleted', 'installed', 'updated', 'theme_changed', 'setting_changed', 'post_deleted', 'files_changed', 'file_repaired', 'file_undone' );
	return array(
		''         => array( __( 'What people did', 'openplug-guard' ), array_merge( $logins, $people, $site ) ),
		'logins'   => array( __( 'Logins', 'openplug-guard' ), $logins ),
		'people'   => array( __( 'Users and passwords', 'openplug-guard' ), $people ),
		'site'     => array( __( 'Plugins, files and settings', 'openplug-guard' ), $site ),
		'attempts' => array( __( 'Who could not get in', 'openplug-guard' ), array( 'login_failed', 'locked', 'code_failed', 'code_locked' ) ),
		'all'      => array( __( 'Everything', 'openplug-guard' ), array() ),
	);
}

/**
 * Condition of a query for some events. The names are ours.
 *
 * @param string[] $events Events, or empty for all.
 * @return string
 */
function where_events( array $events ) {
	return $events ? "event IN ('" . implode( "', '", array_map( 'sanitize_key', $events ) ) . "')" : '1=1';
}

/**
 * The last events of some kinds.
 *
 * @param string[] $events Events.
 * @param int      $days   How far back.
 * @param int      $most   How many.
 * @return object[]
 */
function last_events( array $events, $days, $most ) {
	global $wpdb;
	if ( ! get_option( 'openplug_guard_db' ) ) {
		return array();
	}
	$where = where_events( $events );
	// phpcs:ignore WordPress.DB -- See where_events().
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where AND created > %s ORDER BY id DESC LIMIT %d", table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), $most ) );
}

/**
 * How a person is called on the site. The username is beside it in the list: anyone can choose the name of someone else.
 *
 * @param string $login Username, or an address someone typed.
 * @return string
 */
function called( $login ) {
	$user = '' === $login ? false : get_user_by( 'login', $login );
	return $user && '' !== trim( $user->display_name ) ? $user->display_name : $login;
}

/**
 * Name of a plugin or a theme, from what the list has: its file, or its folder when it is not here any more.
 *
 * @param string $item File, folder or name.
 * @return string
 */
function item_name( $item ) {
	static $plugins = null;
	if ( null === $plugins ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins = get_plugins();
	}
	if ( isset( $plugins[ $item ] ) ) {
		return $plugins[ $item ]['Name'];
	}
	if ( preg_match( '#^([^/\s]+)/[^/]+\.php$#', $item, $parts ) ) {
		return $parts[1];
	}
	$theme = preg_match( '/^[\w-]+$/', $item ) ? wp_get_theme( $item ) : null;
	return $theme && $theme->exists() ? $theme->get( 'Name' ) : $item;
}

/**
 * Names of a list of plugins or themes, in quotes.
 *
 * @param string $items Separated by commas.
 * @return string
 */
function item_names( $items ) {
	return '“' . implode( '”, “', array_map( __NAMESPACE__ . '\\item_name', array_filter( array_map( 'trim', explode( ', ', $items ) ), 'strlen' ) ) ) . '”';
}

/**
 * What a user became, as the end of a sentence.
 *
 * @param string $role Role, or a list of them.
 * @return string
 */
function role_words( $role ) {
	$words = array(
		'administrator' => __( 'an administrator', 'openplug-guard' ),
		'editor'        => __( 'an editor', 'openplug-guard' ),
		'author'        => __( 'an author', 'openplug-guard' ),
		'contributor'   => __( 'a contributor', 'openplug-guard' ),
		'subscriber'    => __( 'a subscriber', 'openplug-guard' ),
		''              => __( 'a user without a role', 'openplug-guard' ),
	);
	if ( isset( $words[ $role ] ) ) {
		return $words[ $role ];
	}
	$names = wp_roles()->get_names();
	return implode(
		', ',
		array_map(
			function ( $one ) use ( $names ) {
				return isset( $names[ $one ] ) ? translate_user_role( $names[ $one ] ) : $one;
			},
			explode( ', ', $role )
		)
	);
}

/**
 * Name of a setting, as the middle of a sentence.
 *
 * @param string $option Option.
 * @return string
 */
function option_words( $option ) {
	$words = array(
		'siteurl'             => __( 'the address of WordPress', 'openplug-guard' ),
		'home'                => __( 'the address of the site', 'openplug-guard' ),
		'admin_email'         => __( 'the email address of the administration', 'openplug-guard' ),
		'users_can_register'  => __( 'whether strangers can register', 'openplug-guard' ),
		'default_role'        => __( 'what new users can do', 'openplug-guard' ),
		'permalink_structure' => __( 'the form of the addresses of pages', 'openplug-guard' ),
		'blog_public'         => __( 'whether search engines can see the site', 'openplug-guard' ),
		'openplug_guard'      => __( 'the settings of this plugin', 'openplug-guard' ),
	);
	return isset( $words[ $option ] ) ? $words[ $option ] : $option;
}

/**
 * A row of the list as a sentence. The rows written by older versions can be read too.
 *
 * @param object $row Row: event, detail, username, ip.
 * @return string Plain text.
 */
function sentence( $row ) {
	$who  = called( $row->username );
	$what = (string) $row->detail;
	// %1$s is who did it, %2$s and %3$s what it is about. The second text is for when nobody was logged in.
	$say = function ( $with, $without, $about = '', $more = '' ) use ( $who ) {
		return sprintf( '' === $who ? $without : $with, $who, $about, $more );
	};
	// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- 1: person, 2 and 3: what it is about. Each sentence says it.
	switch ( $row->event ) {
		case 'login':
			return $say( __( '%1$s logged in', 'openplug-guard' ), __( 'Someone logged in', 'openplug-guard' ) );
		case 'login_failed':
			return '' === $row->username ? __( 'Someone tried to log in, without a name', 'openplug-guard' ) : sprintf( __( 'Someone tried to log in as “%s”, and could not', 'openplug-guard' ), $row->username );
		case 'locked':
			return '' === $row->username ? sprintf( __( 'After too many mistakes, %s has to wait', 'openplug-guard' ), $what ) : sprintf( __( 'After too many mistakes, the last as “%1$s”, %2$s has to wait', 'openplug-guard' ), $row->username, $what );
		case 'unlocked':
			return $say( __( '%1$s let %2$s try to log in again', 'openplug-guard' ), __( '%2$s can try to log in again', 'openplug-guard' ), $what );
		case 'unlock_sent':
			return $say( __( '%1$s was sent a link by email, to come back in from %2$s', 'openplug-guard' ), __( 'A link to come back in from %2$s was sent', 'openplug-guard' ), $what );
		case 'address_blocked':
			return $say( __( '%1$s decided that %2$s never gets in', 'openplug-guard' ), __( '%2$s never gets in', 'openplug-guard' ), $what );
		case 'logged_out':
			return $say( __( '%1$s logged %2$s out of a device', 'openplug-guard' ), __( '%2$s was logged out of a device', 'openplug-guard' ), called( $what ) );
		case 'all_logged_out':
			return $say( __( '%1$s logged everybody else out', 'openplug-guard' ), __( 'Everybody was logged out', 'openplug-guard' ) );
		case 'password_asked':
			return $say( __( '%1$s asked %2$s to choose a new password', 'openplug-guard' ), __( '%2$s was asked to choose a new password', 'openplug-guard' ), called( $what ) );
		case 'programs_out':
			return $say( __( '%1$s deleted all the application passwords', 'openplug-guard' ), __( 'All the application passwords were deleted', 'openplug-guard' ) );
		case 'powers_off':
			return $say( __( '%1$s took every power away from %2$s', 'openplug-guard' ), __( '%2$s has no powers any more', 'openplug-guard' ), called( $what ) );
		case 'guide_started':
			return $say( __( '%1$s started the guide for when someone got in', 'openplug-guard' ), __( 'The guide for when someone got in was started', 'openplug-guard' ) );
		case 'device_new':
			return $say( __( '%1$s, an administrator, logged in from a new device: %2$s', 'openplug-guard' ), __( 'An administrator logged in from a new device: %2$s', 'openplug-guard' ), $what );
		case 'admin_new':
			return $say( __( '%2$s is a new administrator, while %1$s was logged in', 'openplug-guard' ), __( '%2$s is a new administrator, and nobody who was logged in did it', 'openplug-guard' ), called( $what ) );
		case 'files_changed':
			return sprintf( __( 'Files that need a look were found: %s', 'openplug-guard' ), $what );
		case 'file_repaired':
			return $say( __( '%1$s put a file back as it was published: %2$s', 'openplug-guard' ), __( 'A file was put back as it was published: %2$s', 'openplug-guard' ), $what );
		case 'file_undone':
			return $say( __( '%1$s brought a file back as it was before: %2$s', 'openplug-guard' ), __( 'A file was brought back as it was before: %2$s', 'openplug-guard' ), $what );
		case 'code_failed':
			return $say( __( 'Someone typed the right password of %1$s, and then a wrong code', 'openplug-guard' ), __( 'Someone typed a wrong code', 'openplug-guard' ) );
		case 'code_locked':
			return $say( __( 'Too many wrong codes for %1$s: someone may know the password', 'openplug-guard' ), __( 'Too many wrong codes: someone may know a password', 'openplug-guard' ) );
		case 'two_step_on':
			return sprintf( __( '%s turned on two-step verification', 'openplug-guard' ), called( $what ) );
		case 'two_step_off':
			return $say( $row->username === $what ? __( '%1$s turned off two-step verification', 'openplug-guard' ) : __( '%1$s turned off two-step verification for %2$s', 'openplug-guard' ), __( 'Two-step verification was turned off for %2$s', 'openplug-guard' ), called( $what ) );
		case 'key_added':
			return $say( __( '%1$s added a fingerprint or a face: %2$s', 'openplug-guard' ), __( 'A fingerprint or a face was added: %2$s', 'openplug-guard' ), $what );
		case 'key_removed':
			return $say( __( '%1$s removed a fingerprint or a face: %2$s', 'openplug-guard' ), __( 'A fingerprint or a face was removed: %2$s', 'openplug-guard' ), $what );
		case 'key_refused':
			return $say( __( 'A device of %1$s was refused, because there may be a copy of it: %2$s', 'openplug-guard' ), __( 'A device was refused, because there may be a copy of it: %2$s', 'openplug-guard' ), $what );
		case 'password_reset':
			return sprintf( __( '%s chose a new password, with the link that arrives by email', 'openplug-guard' ), called( $what ) );
		case 'user_added':
			$parts = preg_match( '/^(.+) \((.*)\)$/', $what, $found ) ? array( called( $found[1] ), role_words( $found[2] ) ) : array( called( $what ), role_words( '' ) );
			return $say( __( '%1$s added a user: %2$s, %3$s', 'openplug-guard' ), __( '%2$s registered, and is %3$s', 'openplug-guard' ), $parts[0], $parts[1] );
		case 'user_deleted':
			return $say( __( '%1$s deleted the user %2$s', 'openplug-guard' ), __( 'The user %2$s was deleted', 'openplug-guard' ), called( $what ) );
		case 'role_changed':
			if ( ! preg_match( '/^(.+): (.*) > (.*)$/', $what, $found ) ) {
				break;
			}
			return $say( __( '%1$s made %2$s %3$s', 'openplug-guard' ), __( '%2$s became %3$s, and nobody was logged in', 'openplug-guard' ), called( $found[1] ), role_words( $found[3] ) );
		case 'plugin_activated':
			return $say( __( '%1$s turned on the plugin %2$s', 'openplug-guard' ), __( 'The plugin %2$s was turned on', 'openplug-guard' ), item_names( $what ) );
		case 'plugin_deactivated':
			return $say( __( '%1$s turned off the plugin %2$s', 'openplug-guard' ), __( 'The plugin %2$s was turned off', 'openplug-guard' ), item_names( $what ) );
		case 'plugin_deleted':
			return $say( __( '%1$s deleted the plugin %2$s', 'openplug-guard' ), __( 'The plugin %2$s was deleted', 'openplug-guard' ), item_names( $what ) );
		case 'theme_changed':
			return $say( __( '%1$s changed the theme to “%2$s”', 'openplug-guard' ), __( 'The theme became “%2$s”', 'openplug-guard' ), $what );
		case 'installed':
		case 'updated':
			return sentence_of_update( $row->event, $what, $say );
		case 'setting_changed':
			if ( preg_match( '/^(\w+): (.*) > (.*)$/s', $what, $found ) ) {
				return $say( __( '%1$s changed %2$s: %3$s', 'openplug-guard' ), __( 'A plugin or a program changed %2$s: %3$s', 'openplug-guard' ), option_words( $found[1] ), sprintf( __( 'from “%1$s” to “%2$s”', 'openplug-guard' ), option_value( $found[1], $found[2] ), option_value( $found[1], $found[3] ) ) );
			}
			return $say( __( '%1$s changed %2$s', 'openplug-guard' ), __( 'A plugin or a program changed %2$s', 'openplug-guard' ), option_words( $what ) );
		case 'post_deleted':
			list( $type, $title ) = array_pad( explode( ': ', $what, 2 ), 2, '' );
			$kind                 = get_post_type_object( $type );
			return $say( __( '%1$s deleted for good “%2$s” (%3$s)', 'openplug-guard' ), __( '“%2$s” was deleted for good (%3$s)', 'openplug-guard' ), '' === $title ? __( 'no title', 'openplug-guard' ) : $title, $kind ? $kind->labels->singular_name : $type );
	}
	// phpcs:enable
	$names = events();
	$name  = isset( $names[ $row->event ] ) ? $names[ $row->event ] : $row->event;
	return trim( ( '' === $who ? '' : $who . ': ' ) . $name . ( '' === $what ? '' : ': ' . $what ) );
}

/**
 * Sentence for what was installed or updated.
 *
 * @param string   $event installed or updated.
 * @param string   $what  Kind, and which ones: "plugin: a/a.php, b/b.php".
 * @param callable $say   See sentence().
 * @return string
 */
function sentence_of_update( $event, $what, $say ) {
	list( $kind, $items ) = array_pad( explode( ': ', $what, 2 ), 2, '' );
	$names                = '' === $items ? '' : item_names( $items );
	// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- As in sentence().
	if ( 'core' === $kind ) {
		return $say( __( '%1$s updated WordPress', 'openplug-guard' ), __( 'WordPress updated itself', 'openplug-guard' ) );
	}
	if ( 'translation' === $kind ) {
		return __( 'The translations were updated', 'openplug-guard' );
	}
	if ( 'theme' === $kind ) {
		return 'installed' === $event ? $say( __( '%1$s installed the theme %2$s', 'openplug-guard' ), __( 'The theme %2$s was installed', 'openplug-guard' ), $names ) : $say( __( '%1$s updated the theme %2$s', 'openplug-guard' ), __( 'The theme %2$s was updated by itself', 'openplug-guard' ), $names );
	}
	if ( '' === $names ) {
		return $say( __( '%1$s installed or updated something', 'openplug-guard' ), __( 'Something was installed or updated', 'openplug-guard' ) );
	}
	return 'installed' === $event ? $say( __( '%1$s installed the plugin %2$s', 'openplug-guard' ), __( 'The plugin %2$s was installed', 'openplug-guard' ), $names ) : $say( __( '%1$s updated the plugin %2$s', 'openplug-guard' ), __( 'The plugin %2$s was updated by itself', 'openplug-guard' ), $names );
	// phpcs:enable
}

/**
 * Value of a setting in words.
 *
 * @param string $option Option.
 * @param string $value  Value.
 * @return string
 */
function option_value( $option, $value ) {
	if ( in_array( $option, array( 'users_can_register', 'blog_public' ), true ) ) {
		return $value ? __( 'yes', 'openplug-guard' ) : __( 'no', 'openplug-guard' );
	}
	return 'default_role' === $option ? role_words( $value ) : $value;
}

/**
 * When something happened, as one says it: "Today at 10:42".
 *
 * @param string $utc Date from the database.
 * @return string
 */
function when( $utc ) {
	$date = get_date_from_gmt( $utc, 'Y-m-d' );
	$time = get_date_from_gmt( $utc, get_option( 'time_format' ) );
	if ( wp_date( 'Y-m-d' ) === $date ) {
		/* translators: %s: time, such as 10:42. */
		return sprintf( __( 'Today at %s', 'openplug-guard' ), $time );
	}
	if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $date ) {
		/* translators: %s: time, such as 10:42. */
		return sprintf( __( 'Yesterday at %s', 'openplug-guard' ), $time );
	}
	/* translators: 1: date, 2: time. */
	return sprintf( __( '%1$s at %2$s', 'openplug-guard' ), get_date_from_gmt( $utc, get_option( 'date_format' ) ), $time );
}
