<?php
/**
 * Computers and phones people log in from: those that don't need the code for a while, and the ones never seen before.
 *
 * Each has a random token in a cookie of its own. The site keeps only its hash.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const DEVICES = 'openplug_guard_devices';

if ( ! is_off() ) {
	add_action( 'wp_login', __NAMESPACE__ . '\\notice_device', 20, 2 );
}
// Before WordPress answers and stops.
add_action( 'wp_ajax_destroy-sessions', __NAMESPACE__ . '\\forget_on_logout', 0 );

/**
 * Browser and system, in a few words. Only names from this list, never what the browser wrote.
 *
 * @param string|null $agent What the browser wrote about itself, or null for the one of who is here.
 * @return string
 */
function device_name( $agent = null ) {
	$agent = null === $agent && isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : $agent; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- In the next line.
	$agent = substr( sanitize_text_field( (string) $agent ), 0, 500 );
	$find  = function ( $names ) use ( $agent ) {
		foreach ( $names as $mark => $name ) {
			if ( false !== strpos( $agent, $mark ) ) {
				return $name;
			}
		}
		return '';
	};
	$browser = $find( array( 'Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari' ) );
	$system  = $find( array( 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'CrOS' => 'Chromebook', 'Mac OS X' => 'Mac', 'Linux' => 'Linux' ) );
	if ( $browser && $system ) {
		/* translators: 1: browser, 2: device or system, as in Chrome on Mac. */
		return sprintf( __( '%1$s on %2$s', 'openplug-guard' ), $browser, $system );
	}
	return $browser . $system ? $browser . $system : __( 'Another program', 'openplug-guard' );
}

/**
 * Name of the cookie, one for each person who uses the same browser.
 *
 * @param int $user_id User ID.
 * @return string
 */
function device_cookie( $user_id ) {
	return 'openplug_guard_device_' . substr( wp_hash( 'device ' . $user_id ), 0, 12 );
}

/**
 * Devices of a user, but those not seen for a year.
 *
 * @param int $user_id User ID.
 * @return array[] Hash => name, first, last, trust, pass, key.
 */
function devices( $user_id ) {
	$devices = get_user_meta( $user_id, DEVICES, true );
	return array_filter(
		is_array( $devices ) ? $devices : array(),
		function ( $device ) {
			return is_array( $device ) && isset( $device['last'] ) && $device['last'] > time() - YEAR_IN_SECONDS;
		}
	);
}

/**
 * The device being used, if it was seen before.
 *
 * @param int $user_id User ID.
 * @return string Its hash, or empty.
 */
function this_device( $user_id ) {
	$name  = device_cookie( $user_id );
	$token = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) && preg_match( '/^[A-Za-z0-9]{43}$/', $_COOKIE[ $name ] ) ? $_COOKIE[ $name ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Letters and numbers only.
	$hash  = hash( 'sha256', $token );
	return '' !== $token && isset( devices( $user_id )[ $hash ] ) ? $hash : '';
}

/**
 * What ties the trust in a device to the password and to the key of two-step verification: when one of them changes, it is over.
 *
 * @param int $user_id User ID.
 * @return string
 */
function device_seal( $user_id ) {
	return wp_hash( 'trust ' . $user_id . ' ' . get_userdata( $user_id )->user_pass . ' ' . user_secret( $user_id ) );
}

/**
 * Writes down the device being used, with a new token each time: a copy of an old cookie is worth nothing.
 *
 * @param int  $user_id User ID.
 * @param bool $trust   Whether not to ask for the code here for 30 days.
 */
function remember_device( $user_id, $trust = false ) {
	if ( headers_sent() ) {
		return;
	}
	$devices = devices( $user_id );
	$before  = this_device( $user_id );
	$device  = $before ? $devices[ $before ] : array(
		'first' => time(),
		'trust' => 0,
		'seal'  => '',
	);
	unset( $devices[ $before ] );
	$device['name'] = device_name();
	$device['last'] = time();
	if ( $trust ) {
		$device['trust'] = time() + 30 * DAY_IN_SECONDS; // trusted_until() counts back from here.
		$device['seal']  = device_seal( $user_id );
	}
	$token                               = wp_generate_password( 43, false );
	$devices[ hash( 'sha256', $token ) ] = $device;
	update_user_meta( $user_id, DEVICES, array_slice( $devices, -20, null, true ) );
	$_COOKIE[ device_cookie( $user_id ) ] = $token;
	setcookie(
		device_cookie( $user_id ),
		$token,
		array(
			'expires'  => time() + YEAR_IN_SECONDS,
			'path'     => SITECOOKIEPATH ? SITECOOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
}

/**
 * Until when a device is not asked for the code.
 *
 * @param int    $user_id User ID.
 * @param string $hash    Device.
 * @return int 0 if it is.
 */
function trusted_until( $user_id, $hash ) {
	$devices = devices( $user_id );
	$device  = isset( $devices[ $hash ] ) ? $devices[ $hash ] : null;
	$from    = (int) on_main_site(
		function () {
			return get_option( 'openplug_guard_trust_from', 0 );
		}
	);
	if ( ! $device || ( ! empty( $device['trust'] ) && $device['trust'] - 30 * DAY_IN_SECONDS < $from ) || ! settings()->get( 'remember' ) || empty( $device['trust'] ) || $device['trust'] <= time() || '' === user_secret( $user_id ) || ! hash_equals( device_seal( $user_id ), (string) $device['seal'] ) ) {
		return 0;
	}
	return (int) $device['trust'];
}

/**
 * Asks for the code again on the devices of a user.
 *
 * @param int    $user_id User ID.
 * @param string $only    One device, or empty for all.
 * @param string $keep    A device to leave as it is.
 */
function forget_trust( $user_id, $only = '', $keep = '' ) {
	$devices = devices( $user_id );
	foreach ( $devices as $hash => $device ) {
		if ( ( '' === $only || $only === $hash ) && $keep !== $hash ) {
			$devices[ $hash ]['trust'] = 0;
			$devices[ $hash ]['seal']  = '';
		}
	}
	if ( $devices ) {
		update_user_meta( $user_id, DEVICES, $devices );
	}
}

/**
 * "Log out everywhere", in the profile, is also for the devices that don't need the code.
 */
function forget_on_logout() {
	$id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
	if ( $id && isset( $_POST['nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['nonce'] ), 'update-user_' . $id ) && current_user_can( 'edit_user', $id ) ) {
		forget_trust( $id, '', get_current_user_id() === $id ? this_device( $id ) : '' );
	}
}

/**
 * Whether the person asked not to type the code here again. Noted by the page of the code, read after the login.
 *
 * @param bool|null $wanted True to note it, null to read.
 * @return bool
 */
function trust_wanted( $wanted = null ) {
	static $noted = false;
	$noted = null === $wanted ? $noted : $wanted;
	return $noted;
}

/**
 * After a login, recognizes the device. If an administrator was never here from it, says so.
 *
 * @param string        $login Username.
 * @param \WP_User|null $user  User.
 */
function notice_device( $login, $user = null ) {
	$user = $user instanceof \WP_User ? $user : get_user_by( 'login', $login );
	if ( ! $user ) {
		return;
	}
	$known = this_device( $user->ID );
	$watch = in_array( 'device', (array) settings()->get( 'alerts' ), true ) && is_boss( $user );
	if ( $watch && ! $known ) {
		record( 'device_new', device_name(), $user->user_login );
		$left = within( 'device of ' . $user->ID, 5 );
		if ( $left ) {
			$text = array(
				/* translators: %s: username. */
				sprintf( __( '%s logged in from a device that was never used before.', 'openplug-guard' ), $user->user_login ),
				device_name() . ', ' . written_ip() . ', ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				__( 'If it was you, or someone you know, there is nothing to do. After you clear the cookies, the same computer counts as new.', 'openplug-guard' ),
				__( 'If not, someone knows the password: open this user, set a new one, and press “Log out everywhere”.', 'openplug-guard' ),
			);
			if ( 1 === $left ) {
				$text[] = __( 'This is the last message of today about this user. The rest is in the activity list.', 'openplug-guard' );
			}
			/* translators: %s: username. */
			alert( 'device', sprintf( __( '%s logged in from a new device', 'openplug-guard' ), $user->user_login ), $text, admin_url( 'user-edit.php?user_id=' . $user->ID ), __( 'Open this user', 'openplug-guard' ) );
		}
	}
	if ( $known || $watch || trust_wanted() ) {
		remember_device( $user->ID, trust_wanted() );
	}
	trust_wanted( false );
}
