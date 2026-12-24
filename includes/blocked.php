<?php
/**
 * Addresses that never get in, chosen one by one by the owner. They can read the site, and not log in.
 *
 * There is nothing here by country: addresses say it badly, and it leaves out people who have done nothing.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

if ( ! is_off() ) {
	add_filter( 'authenticate', __NAMESPACE__ . '\\refuse_blocked', 89 );
	add_action( 'wp_authenticate_application_password_errors', __NAMESPACE__ . '\\refuse_blocked_program' );
	add_action( 'login_init', __NAMESPACE__ . '\\close_login', 0 );
	add_action( 'init', __NAMESPACE__ . '\\put_out_blocked', 1 );
}

/**
 * Whether an address is one of a range, or that one.
 *
 * @param string $ip    Address.
 * @param string $range Address, or range such as 203.0.113.0/24.
 * @return bool
 */
function in_range( $ip, $range ) {
	list( $start, $bits ) = array_pad( explode( '/', $range, 2 ), 2, null );
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || ! filter_var( $start, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	if ( null === $bits ) {
		return counter( $ip ) === counter( $start ); // With IPv6, one connection has many: they count as one.
	}
	$address = inet_pton( $ip );
	$start   = inet_pton( $start );
	if ( strlen( $start ) !== strlen( $address ) ) {
		return false;
	}
	$bytes = intdiv( (int) $bits, 8 );
	$rest  = (int) $bits % 8;
	return substr( $address, 0, $bytes ) === substr( $start, 0, $bytes ) && ( ! $rest || ord( $address[ $bytes ] ) >> ( 8 - $rest ) === ord( $start[ $bytes ] ) >> ( 8 - $rest ) );
}

/**
 * Whether an address never gets in.
 *
 * @param string $ip Address.
 * @return bool
 */
function is_blocked( $ip ) {
	foreach ( (array) settings()->get( 'block' ) as $range ) {
		if ( in_range( $ip, (string) $range ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Why an address must not be blocked, if there is a reason: it would close the door to who runs the site, or to everybody.
 *
 * @param string $range Address or range.
 * @return string Empty when there is none.
 */
function why_not_block( $range ) {
	list( $start, $bits ) = array_pad( explode( '/', $range, 2 ), 2, null );
	$six                  = false !== strpos( $start, ':' );
	if ( ! filter_var( $start, FILTER_VALIDATE_IP ) || ( null !== $bits && ( ! preg_match( '/^\d{1,3}$/D', $bits ) || (int) $bits > ( $six ? 128 : 32 ) ) ) ) {
		/* translators: %s: what was typed. */
		return sprintf( __( '“%s” is not an address. It looks like 203.0.113.7, or 203.0.113.0/24 for a group of them.', 'openplug-guard' ), $range );
	}
	if ( null !== $bits && (int) $bits < ( $six ? 20 : 12 ) ) {
		/* translators: %s: range of addresses. */
		return sprintf( __( '%s is too large: millions of people would be left out.', 'openplug-guard' ), $range );
	}
	if ( in_range( ip(), $range ) || in_range( connection(), $range ) ) {
		/* translators: %s: address. */
		return sprintf( __( '%s is where you are now: you would close yourself out.', 'openplug-guard' ), $range );
	}
	$proxies = array_filter(
		proxies(),
		function ( $proxy ) use ( $range ) {
			return in_range( $proxy, $range );
		}
	);
	if ( $proxies || ! is_public( $start ) || is_cloudflare( $start ) ) {
		/* translators: %s: address. */
		return sprintf( __( '%s belongs to a service between the site and its visitors: everybody would be left out.', 'openplug-guard' ), $range );
	}
	return '';
}

/**
 * Cleans the list typed in the settings. What can't be there is left out, and we say why.
 *
 * @param mixed $value What was typed.
 * @return string[]
 */
function clean_blocked( $value ) {
	$lines = is_array( $value ) ? $value : explode( "\n", is_scalar( $value ) ? (string) $value : '' );
	$clean = array();
	foreach ( array_slice( $lines, 0, 2000 ) as $line ) {
		$line = is_scalar( $line ) ? strtolower( trim( sanitize_text_field( (string) $line ) ) ) : '';
		if ( '' === $line ) {
			continue;
		}
		$why = why_not_block( $line );
		if ( '' === $why ) {
			$clean[] = $line;
		} elseif ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'openplug_guard', 'openplug_block_' . md5( $line ), esc_html( $why ), 'warning' );
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * Adds an address to those that never get in. It is no longer among those never locked.
 *
 * @param string $ip Address.
 * @return string Why not, or empty when it is done.
 */
function block_address( $ip ) {
	$why = why_not_block( $ip );
	if ( '' !== $why ) {
		return $why;
	}
	$allow = array_filter(
		(array) settings()->get( 'allow' ),
		function ( $allowed ) use ( $ip ) {
			return ! in_range( (string) $allowed, $ip );
		}
	);
	settings()->update(
		array(
			'block' => array_values( array_unique( array_merge( (array) settings()->get( 'block' ), array( $ip ) ) ) ),
			'allow' => array_values( $allow ),
		)
	);
	record( 'address_blocked', $ip );
	return '';
}

/**
 * What a blocked address reads.
 *
 * @return string
 */
function blocked_words() {
	return __( 'Who runs this site does not allow logging in from this connection. If it is a mistake, use another one, such as a phone without Wi-Fi, or write to them.', 'openplug-guard' );
}

/**
 * Refuses a login, before anything is counted or said about the password.
 *
 * @param \WP_User|\WP_Error|null $user Result so far.
 * @return \WP_User|\WP_Error|null
 */
function refuse_blocked( $user ) {
	return is_blocked( ip() ) ? new \WP_Error( 'openplug_blocked', blocked_words() ) : $user;
}

/**
 * Refuses an application password too: the REST API looks at it by itself, after we have looked at who is in.
 *
 * @param \WP_Error $error What is wrong so far.
 */
function refuse_blocked_program( $error ) {
	if ( is_blocked( ip() ) ) {
		$error->add( 'openplug_blocked', blocked_words(), array( 'status' => 403 ) );
	}
}

/**
 * Closes the login page, with what is on it: new passwords, registrations. Not what readers use, such as the password of a page.
 */
function close_login() {
	$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Only which page it is.
	if ( ! in_array( $action, array( 'postpass', 'logout', 'confirmaction' ), true ) && is_blocked( ip() ) ) {
		nocache_headers();
		wp_die( esc_html( blocked_words() ), esc_html__( 'You can’t log in from here', 'openplug-guard' ), array( 'response' => 403 ) );
	}
}

/**
 * Ends the login of who is already in from there.
 */
function put_out_blocked() {
	if ( settings()->get( 'block' ) && is_user_logged_in() && is_blocked( ip() ) ) {
		wp_destroy_current_session();
		if ( ! headers_sent() ) {
			wp_clear_auth_cookie();
		}
		wp_set_current_user( 0 );
	}
}
