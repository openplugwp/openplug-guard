<?php
/**
 * Signing in with a fingerprint, a face or a security key (WebAuthn, "passkeys").
 *
 * CLOSED. This file is loaded only when the constant PASSKEYS, in openplug-guard.php, is true. It stays false until
 * someone independent has reviewed what is written here: a mistake would let strangers in without a password.
 *
 * How it works: the device makes a pair of keys and gives us the public one. At login we send random bytes, the device
 * signs them after it has recognized the person, and we check the signature. The random bytes work once, for five
 * minutes, only in the browser that asked for them; here we keep only their hash.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const KEYS       = 'openplug_guard_keys';
const KEY_HANDLE = 'openplug_guard_key_handle';
const KEY_COOKIE = 'openplug_guard_key';

if ( ! is_off() ) {
	add_action( 'wp_ajax_nopriv_openplug_guard_key_ask', __NAMESPACE__ . '\\ajax_key_ask' );
	add_action( 'wp_ajax_nopriv_openplug_guard_key_login', __NAMESPACE__ . '\\ajax_key_login' );
	add_action( 'wp_ajax_openplug_guard_key_new', __NAMESPACE__ . '\\ajax_key_new' );
	add_action( 'wp_ajax_openplug_guard_key_save', __NAMESPACE__ . '\\ajax_key_save' );
	add_action( 'login_form', __NAMESPACE__ . '\\print_key_button' );
}
add_action( 'edit_user_profile', __NAMESPACE__ . '\\keys_of_others' );
add_action( 'edit_user_profile_update', __NAMESPACE__ . '\\save_keys_of_others' );

/**
 * Bytes as text that can go in an address.
 *
 * @param string $bytes Bytes.
 * @return string
 */
function to_base64url( $bytes ) {
	return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As WebAuthn writes bytes.
}

/**
 * The other way round.
 *
 * @param mixed $text Text.
 * @param int   $most Longest text accepted.
 * @return string Bytes.
 * @throws \UnexpectedValueException When it is not right.
 */
function from_base64url( $text, $most = 16384 ) {
	if ( ! is_string( $text ) || '' === $text || strlen( $text ) > $most || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $text ) ) {
		throw new \UnexpectedValueException( 'base64' );
	}
	$bytes = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As above.
	if ( false === $bytes || to_base64url( $bytes ) !== $text ) {
		throw new \UnexpectedValueException( 'base64' ); // One way only to write the same bytes.
	}
	return $bytes;
}

/**
 * Takes some bytes, and moves on.
 *
 * @param string $bytes  All of them.
 * @param int    $at     Where we are.
 * @param int    $length How many.
 * @return string
 * @throws \UnexpectedValueException When there are not enough.
 */
function take_bytes( $bytes, &$at, $length ) {
	if ( $length < 0 || $length > strlen( $bytes ) - $at ) {
		throw new \UnexpectedValueException( 'length' );
	}
	$part = (string) substr( $bytes, $at, $length );
	$at  += $length;
	return $part;
}

/**
 * Reads one value written in CBOR (RFC 8949): only what authenticators send. Anything else is refused.
 *
 * @param string $bytes Bytes.
 * @param int    $at    Where to start. Ends after the value.
 * @param int    $depth How deep we are.
 * @return mixed
 * @throws \UnexpectedValueException When it is not right.
 */
function read_cbor( $bytes, &$at, $depth = 0 ) {
	$first = ord( take_bytes( $bytes, $at, 1 ) );
	$type  = $first >> 5;
	$size  = $first & 31;
	if ( 7 === $type && in_array( $size, array( 20, 21, 22 ), true ) ) {
		return 22 === $size ? null : 21 === $size;
	}
	if ( $depth > 8 || $type > 5 || $size > 26 ) {
		throw new \UnexpectedValueException( 'cbor' );
	}
	if ( $size >= 24 ) {
		$length = 1 << ( $size - 24 );
		$size   = hexdec( bin2hex( take_bytes( $bytes, $at, $length ) ) );
	}
	if ( 0 === $type ) {
		return $size;
	}
	if ( 1 === $type ) {
		return -1 - $size;
	}
	if ( $type < 4 ) {
		return take_bytes( $bytes, $at, $size );
	}
	if ( $size > strlen( $bytes ) - $at ) {
		throw new \UnexpectedValueException( 'cbor' ); // Each item takes a byte at least.
	}
	$items = array();
	for ( $i = 0; $i < $size; $i++ ) {
		if ( 4 === $type ) {
			$items[] = read_cbor( $bytes, $at, $depth + 1 );
			continue;
		}
		$name = read_cbor( $bytes, $at, $depth + 1 );
		if ( ( ! is_int( $name ) && ! is_string( $name ) ) || array_key_exists( $name, $items ) ) {
			throw new \UnexpectedValueException( 'cbor' );
		}
		$items[ $name ] = read_cbor( $bytes, $at, $depth + 1 );
	}
	return $items;
}

/**
 * One piece of DER, the way keys are written in certificates.
 *
 * @param int    $tag  Kind.
 * @param string $body Content.
 * @return string
 */
function der( $tag, $body ) {
	$length = strlen( $body );
	if ( $length < 128 ) {
		return chr( $tag ) . chr( $length ) . $body;
	}
	$size = ltrim( pack( 'N', $length ), "\0" );
	return chr( $tag ) . chr( 128 | strlen( $size ) ) . $size . $body;
}

/**
 * A public key, from the way authenticators write it (COSE) to the way OpenSSL reads it (PEM).
 * Only the two kinds we ask for: ES256 on P-256, and RS256.
 *
 * @param mixed $key Key, read from CBOR.
 * @return string
 * @throws \UnexpectedValueException When it is not one of them.
 */
function key_to_pem( $key ) {
	$get = function ( $name ) use ( $key ) {
		return is_array( $key ) && isset( $key[ $name ] ) ? $key[ $name ] : null;
	};
	if ( 2 === $get( 1 ) && -7 === $get( 3 ) && 1 === $get( -1 ) && is_string( $get( -2 ) ) && 32 === strlen( $get( -2 ) ) && is_string( $get( -3 ) ) && 32 === strlen( $get( -3 ) ) ) {
		$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . "\x04" . $get( -2 ) . $get( -3 );
	} elseif ( 3 === $get( 1 ) && -257 === $get( 3 ) && is_string( $get( -1 ) ) && is_string( $get( -2 ) ) ) {
		$n = ltrim( $get( -1 ), "\0" );
		$e = ltrim( $get( -2 ), "\0" );
		if ( strlen( $n ) < 256 || strlen( $n ) > 512 || "\x01\x00\x01" !== $e ) {
			throw new \UnexpectedValueException( 'key' );
		}
		$n   = ord( $n[0] ) > 127 ? "\0" . $n : $n;
		$rsa = der( 0x30, der( 0x02, $n ) . der( 0x02, $e ) );
		$der = der( 0x30, hex2bin( '300d06092a864886f70d0101010500' ) . der( 0x03, "\0" . $rsa ) );
	} else {
		throw new \UnexpectedValueException( 'key' );
	}
	$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As PEM is written.
	if ( ! openssl_pkey_get_public( $pem ) ) {
		throw new \UnexpectedValueException( 'key' ); // Such as a point that is not on the curve.
	}
	return $pem;
}

/**
 * Host the keys are for: the one of the login page. A key works on no other site, so it can't be stolen by a copy of it.
 *
 * @return string
 */
function key_host() {
	return strtolower( (string) wp_parse_url( site_url( '', 'login' ), PHP_URL_HOST ) );
}

/**
 * Address the browser must say that it is on.
 *
 * @return string
 */
function key_origin() {
	$parts = wp_parse_url( site_url( '', 'login' ) );
	$port  = isset( $parts['port'] ) && ( 'https' === $parts['scheme'] ? 443 : 80 ) !== $parts['port'] ? ':' . $parts['port'] : '';
	return strtolower( $parts['scheme'] . '://' . $parts['host'] ) . $port;
}

/**
 * Whether browsers allow it here: only with HTTPS, and with a name in place of a number.
 *
 * @return bool
 */
function can_use_keys() {
	return function_exists( 'openssl_verify' ) && is_ssl() && 0 === strpos( key_origin(), 'https://' ) && ! filter_var( trim( key_host(), '[]' ), FILTER_VALIDATE_IP );
}

/**
 * Keys of a user.
 *
 * @param int $user_id User ID.
 * @return array[] ID in base64url => pem, count, name, added, used.
 */
function keys_of( $user_id ) {
	$keys = get_user_meta( $user_id, KEYS, true );
	return is_array( $keys ) ? array_filter( $keys, 'is_array' ) : array();
}

/**
 * Name of the user for the authenticators: random, so that it says nothing about who it is.
 *
 * @param int $user_id User ID.
 * @return string 64 letters and digits.
 */
function key_handle( $user_id ) {
	$handle = (string) get_user_meta( $user_id, KEY_HANDLE, true );
	if ( ! preg_match( '/^[0-9a-f]{64}$/D', $handle ) ) {
		$handle = bin2hex( random_bytes( 32 ) );
		update_user_meta( $user_id, KEY_HANDLE, $handle );
	}
	return $handle;
}

/**
 * Takes all the keys of a user away.
 *
 * @param int $user_id User ID.
 */
function forget_keys( $user_id ) {
	if ( keys_of( $user_id ) ) {
		delete_user_meta( $user_id, KEYS );
		record( 'key_removed', get_userdata( $user_id )->user_login );
	}
	delete_user_meta( $user_id, KEY_HANDLE );
}

/**
 * Takes the keys of everybody away. Each person can add them again.
 */
function forget_all_keys() {
	delete_metadata( 'user', 0, KEYS, '', true );
}

/**
 * Random bytes for the device to sign. The browser gets a ticket in a cookie that scripts can't read:
 * without it, the bytes are worth nothing.
 *
 * @param string $kind    new or login.
 * @param int    $user_id Who asks, or 0 at login.
 * @return string Bytes, in base64url.
 */
function new_challenge( $kind, $user_id = 0 ) {
	$challenge = to_base64url( random_bytes( 32 ) );
	$ticket    = wp_generate_password( 43, false );
	set_transient(
		'openplug_guard_key_' . hash( 'sha256', $ticket ),
		array(
			'kind'      => $kind,
			'user'      => $user_id,
			'session'   => $user_id ? hash( 'sha256', wp_get_session_token() ) : '',
			'challenge' => hash( 'sha256', $challenge ),
			'until'     => time() + 5 * MINUTE_IN_SECONDS,
		),
		5 * MINUTE_IN_SECONDS
	);
	key_cookie( $ticket );
	return $challenge;
}

/**
 * Sets or clears the cookie with the ticket.
 *
 * @param string $ticket Ticket, or empty to clear.
 */
function key_cookie( $ticket ) {
	setcookie(
		KEY_COOKIE,
		$ticket,
		array(
			'expires'  => '' === $ticket ? 1 : 0,
			'path'     => SITECOOKIEPATH ? SITECOOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => true,
			'httponly' => true,
			'samesite' => 'Strict',
		)
	);
}

/**
 * Hash of the bytes this browser was given. They are gone after this, whatever happens next.
 *
 * @param string $kind    new or login.
 * @param int    $user_id Who asks, or 0 at login.
 * @return string
 * @throws \UnexpectedValueException When there is none.
 */
function take_challenge( $kind, $user_id = 0 ) {
	$ticket = isset( $_COOKIE[ KEY_COOKIE ] ) && is_string( $_COOKIE[ KEY_COOKIE ] ) && preg_match( '/^[A-Za-z0-9]{43}$/D', $_COOKIE[ KEY_COOKIE ] ) ? $_COOKIE[ KEY_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Letters and numbers only.
	$name   = 'openplug_guard_key_' . hash( 'sha256', $ticket );
	$saved  = '' === $ticket ? false : get_transient( $name );
	key_cookie( '' );
	if ( ! is_array( $saved ) || ! delete_transient( $name ) ) { // Of two requests together, one deletes it.
		throw new \UnexpectedValueException( 'challenge' );
	}
	$session = $user_id ? hash( 'sha256', wp_get_session_token() ) : '';
	if ( $kind !== $saved['kind'] || $user_id !== $saved['user'] || $saved['until'] < time() || ! hash_equals( $saved['session'], $session ) ) {
		throw new \UnexpectedValueException( 'challenge' );
	}
	return $saved['challenge'];
}

/**
 * Checks what the browser says about the request it answered.
 *
 * @param string $json      What it wrote.
 * @param string $type      webauthn.create or webauthn.get.
 * @param string $challenge Hash of the bytes we had sent.
 * @throws \UnexpectedValueException When something is not right.
 */
function check_client( $json, $type, $challenge ) {
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) || ! isset( $data['type'], $data['challenge'], $data['origin'] ) || $type !== $data['type'] || ! is_string( $data['challenge'] ) || ! hash_equals( $challenge, hash( 'sha256', $data['challenge'] ) ) || key_origin() !== $data['origin'] || ! empty( $data['crossOrigin'] ) || isset( $data['topOrigin'] ) ) {
		throw new \UnexpectedValueException( 'client' );
	}
}

/**
 * Reads what the authenticator says: for which site, whether it recognized the person, and the new key if there is one.
 *
 * @param string $bytes Bytes.
 * @param bool   $new   Whether a new key must be there.
 * @return array{count:int,id:string,pem:string}
 * @throws \UnexpectedValueException When something is not right.
 */
function read_authenticator( $bytes, $new ) {
	$at    = 0;
	$host  = take_bytes( $bytes, $at, 32 );
	$flags = ord( take_bytes( $bytes, $at, 1 ) );
	$count = unpack( 'N', take_bytes( $bytes, $at, 4 ) )[1];
	// 1: someone was there. 4: it was the person, by fingerprint, face or PIN. Both, or it would be less than a password.
	if ( ! hash_equals( hash( 'sha256', key_host(), true ), $host ) || 5 !== ( $flags & 5 ) || (bool) ( $flags & 64 ) !== $new ) {
		throw new \UnexpectedValueException( 'authenticator' );
	}
	$result = array(
		'count' => $count,
		'id'    => '',
		'pem'   => '',
	);
	if ( $new ) {
		take_bytes( $bytes, $at, 16 ); // The model of the device, which we don't look at.
		$length       = unpack( 'n', take_bytes( $bytes, $at, 2 ) )[1];
		$result['id'] = take_bytes( $bytes, $at, $length );
		if ( $length < 16 || $length > 1023 ) {
			throw new \UnexpectedValueException( 'id' );
		}
		$result['pem'] = key_to_pem( read_cbor( $bytes, $at ) );
	}
	if ( $flags & 128 ) {
		read_cbor( $bytes, $at ); // Extensions: read to know where they end, never used.
	}
	if ( strlen( $bytes ) !== $at ) {
		throw new \UnexpectedValueException( 'length' );
	}
	return $result;
}

/**
 * A field of the request.
 *
 * @param string $name Name.
 * @return string
 */
function key_field( $name ) {
	// phpcs:ignore WordPress.Security -- Each one is then read byte by byte, and refused if it is not as it must be.
	return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) && strlen( $_POST[ $name ] ) <= 16384 ? wp_unslash( $_POST[ $name ] ) : '';
}

/**
 * Starts a new key. Asks for the password again, and for the code: who finds a computer left open must not be able
 * to leave a door of their own.
 */
function ajax_key_new() {
	check_ajax_referer( 'openplug_guard_key' );
	$user = wp_get_current_user();
	if ( ! can_use_keys() || ! $user->has_cap( 'read' ) ) {
		wp_send_json_error( __( 'It can’t be used here: the site needs HTTPS.', 'openplug-guard' ), 403 );
	}
	if ( count( keys_of( $user->ID ) ) >= 10 ) {
		wp_send_json_error( __( 'You have ten already. Remove one that you don’t use.', 'openplug-guard' ) );
	}
	$password = isset( $_POST['password'] ) && is_string( $_POST['password'] ) && strlen( $_POST['password'] ) <= 4096 ? $_POST['password'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- A password must not be changed. WordPress checks it with its slashes too.
	if ( ! within( 'key password ' . $user->ID, 10, HOUR_IN_SECONDS ) ) {
		wp_send_json_error( __( 'Too many attempts. Wait an hour, then try again.', 'openplug-guard' ) );
	}
	if ( '' === $password || ! wp_check_password( wp_unslash( $password ), $user->user_pass, $user->ID ) && ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
		wp_send_json_error( __( 'This is not your password, so nothing has changed.', 'openplug-guard' ) );
	}
	if ( '' !== user_secret( $user->ID ) && ! check_code( $user->ID, typed_code( 'code' ) ) ) {
		add_failure( code_counter( $user->ID ), 10, 15 );
		record( 'code_failed', '', $user->user_login );
		wp_send_json_error( __( 'The code of the app is not right, so nothing has changed. Type the one it shows now.', 'openplug-guard' ) );
	}
	wp_send_json_success(
		array(
			'challenge'              => new_challenge( 'new', $user->ID ),
			'rp'                     => array(
				'id'   => key_host(),
				'name' => mb_substr( site_name(), 0, 60 ),
			),
			'user'                   => array(
				'id'          => to_base64url( key_handle( $user->ID ) ),
				'name'        => $user->user_login,
				'displayName' => $user->display_name,
			),
			'pubKeyCredParams'       => array(
				array(
					'type' => 'public-key',
					'alg'  => -7,
				),
				array(
					'type' => 'public-key',
					'alg'  => -257,
				),
			),
			'excludeCredentials'     => array_keys( keys_of( $user->ID ) ),
			'authenticatorSelection' => array(
				'residentKey'        => 'required',
				'requireResidentKey' => true,
				'userVerification'   => 'required',
			),
			'attestation'            => 'none',
			'timeout'                => 5 * MINUTE_IN_SECONDS * 1000,
		)
	);
}

/**
 * Keeps a new key, once everything in the answer is right.
 */
function ajax_key_save() {
	global $wpdb;
	check_ajax_referer( 'openplug_guard_key' );
	$user = wp_get_current_user();
	try {
		$challenge = take_challenge( 'new', $user->ID );
		check_client( from_base64url( key_field( 'client' ) ), 'webauthn.create', $challenge );
		$object = from_base64url( key_field( 'object' ) );
		$at     = 0;
		$object = read_cbor( $object, $at );
		if ( ! is_array( $object ) || ! isset( $object['authData'] ) || ! is_string( $object['authData'] ) ) {
			throw new \UnexpectedValueException( 'object' );
		}
		$new = read_authenticator( $object['authData'], true );
		$id  = to_base64url( $new['id'] );
		// One key, one person.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s LIMIT 1", KEYS, '%"' . $wpdb->esc_like( $id ) . '"%' ) ) ) { // phpcs:ignore WordPress.DB
			wp_send_json_error( __( 'This device is there already.', 'openplug-guard' ) );
		}
	} catch ( \UnexpectedValueException $error ) {
		wp_send_json_error( __( 'The device gave an answer we can’t trust, so nothing has changed. Try again.', 'openplug-guard' ) );
	}
	$keys        = keys_of( $user->ID );
	$keys[ $id ] = array(
		'pem'   => $new['pem'],
		'count' => $new['count'],
		'name'  => device_name(),
		'added' => time(),
		'used'  => 0,
	);
	update_user_meta( $user->ID, KEYS, $keys );
	record( 'key_added', device_name(), $user->user_login );
	/* translators: %s: name of the site. */
	write_to( $user->user_email, sprintf( __( 'A new way to log in to %s', 'openplug-guard' ), site_name() ), '<p>' . esc_html__( 'From now on a fingerprint, a face or a security key opens your account:', 'openplug-guard' ) . ' <strong>' . esc_html( device_name() ) . '</strong>.</p><p>' . esc_html__( 'If it was not you, remove it at once and change your password.', 'openplug-guard' ) . '</p>', two_step_url(), __( 'See your devices', 'openplug-guard' ) );
	wp_send_json_success();
}

/**
 * Starts a login. It is the same for everybody: it does not say who has a key.
 */
function ajax_key_ask() {
	if ( ! can_use_keys() || ! within( 'key ask ' . counter( ip() ), 30, HOUR_IN_SECONDS ) ) {
		wp_send_json_error( __( 'Log in with your password.', 'openplug-guard' ), 403 );
	}
	wp_send_json_success(
		array(
			'challenge'        => new_challenge( 'login' ),
			'rpId'             => key_host(),
			'userVerification' => 'required',
			'timeout'          => 5 * MINUTE_IN_SECONDS * 1000,
		)
	);
}

/**
 * User of a random name, or null.
 *
 * @param string $handle Name.
 * @return \WP_User|null
 */
function user_of_handle( $handle ) {
	$found = preg_match( '/^[0-9a-f]{64}$/D', $handle ) ? get_users(
		array(
			'blog_id'    => 0,
			'meta_key'   => KEY_HANDLE, // phpcs:ignore WordPress.DB.SlowDBQuery -- Once for each login.
			'meta_value' => $handle, // phpcs:ignore WordPress.DB.SlowDBQuery
			'number'     => 2,
		)
	) : array();
	return 1 === count( $found ) && hash_equals( (string) get_user_meta( $found[0]->ID, KEY_HANDLE, true ), $handle ) ? $found[0] : null;
}

/**
 * Checks a signature, and returns whose it is.
 *
 * @return \WP_User
 * @throws \UnexpectedValueException When something is not right.
 */
function check_key() {
	$challenge = take_challenge( 'login' );
	$client    = from_base64url( key_field( 'client' ) );
	$bytes     = from_base64url( key_field( 'authenticator' ) );
	$signature = from_base64url( key_field( 'signature' ), 1400 );
	$id        = to_base64url( from_base64url( key_field( 'id' ), 1400 ) );
	$user      = user_of_handle( from_base64url( key_field( 'user' ), 200 ) );
	check_client( $client, 'webauthn.get', $challenge );
	$said = read_authenticator( $bytes, false );
	if ( ! $user ) {
		throw new \UnexpectedValueException( 'user' );
	}
	$right = in_turn(
		'openplug_guard_key_' . $user->ID,
		function () use ( $user, $id, $bytes, $client, $signature, $said ) {
			wp_cache_delete( $user->ID, 'user_meta' );
			$keys = keys_of( $user->ID );
			if ( ! isset( $keys[ $id ] ) || 1 !== openssl_verify( $bytes . hash( 'sha256', $client, true ), $signature, $keys[ $id ]['pem'], OPENSSL_ALGO_SHA256 ) ) {
				return false;
			}
			// A device that counts must always go up: if not, there is a copy of it. Many never count, and stay at zero.
			if ( ( $said['count'] || $keys[ $id ]['count'] ) && $said['count'] <= $keys[ $id ]['count'] ) {
				record( 'key_refused', $keys[ $id ]['name'], $user->user_login );
				return false;
			}
			$keys[ $id ]['count'] = $said['count'];
			$keys[ $id ]['used']  = time();
			update_user_meta( $user->ID, KEYS, $keys );
			return true;
		}
	);
	if ( true !== $right ) {
		throw new \UnexpectedValueException( 'signature' );
	}
	return $user;
}

/**
 * User who has just shown a key, in this request. The code is not asked: the device is the first step,
 * the fingerprint or the face is the second.
 *
 * @param int|null $user_id User to note, null to read.
 * @return int
 */
function note_key( $user_id = null ) {
	static $id = 0;
	$id = null === $user_id ? $id : $user_id;
	return $id;
}

/**
 * Logs in who has shown a key.
 */
function ajax_key_login() {
	$ip     = ip();
	$sorry  = __( 'It did not work. Try again, or log in with your password.', 'openplug-guard' );
	$locked = is_limited( $ip ) ? locked_until( $ip ) : 0;
	if ( ! can_use_keys() || $locked > time() ) {
		wp_send_json_error( __( 'Too many failed attempts. Try again later.', 'openplug-guard' ), 403 );
	}
	try {
		$user = check_key();
	} catch ( \UnexpectedValueException $error ) {
		if ( is_limited( $ip ) ) {
			add_mistake( $ip, '' );
		}
		wp_send_json_error( $sorry, 403 );
	}
	note_key( $user->ID );
	// The same checks as with a password: blocked addresses, accounts that other plugins keep out.
	$user = apply_filters( 'authenticate', $user, $user->user_login, '' ); // phpcs:ignore WordPress.NamingConventions -- As wp_authenticate() does.
	if ( ! $user instanceof \WP_User || note_key() !== $user->ID ) {
		wp_send_json_error( is_wp_error( $user ) ? wp_strip_all_tags( $user->get_error_message() ) : $sorry, 403 );
	}
	wp_set_auth_cookie( $user->ID, ! empty( $_POST['remember'] ) ); // phpcs:ignore WordPress.Security.NonceVerification -- The signed bytes are the proof.
	wp_set_current_user( $user->ID );
	do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions -- As wp_signon() does.
	$asked = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? esc_url_raw( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$home  = $user->has_cap( 'read' ) ? admin_url() : home_url();
	$to    = apply_filters( 'login_redirect', '' !== $asked ? $asked : $home, $asked, $user ); // phpcs:ignore WordPress.NamingConventions
	wp_send_json_success( array( 'to' => wp_validate_redirect( $to, $home ) ) );
}

/**
 * Loads the script, with its words.
 */
function load_key_script() {
	wp_enqueue_script( 'openplug-guard-passkeys', plugins_url( 'assets/passkeys.js', __DIR__ ), array(), VERSION, true );
	wp_localize_script(
		'openplug-guard-passkeys',
		'openplugKeys',
		array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'nonce'  => is_user_logged_in() ? wp_create_nonce( 'openplug_guard_key' ) : '',
			'back'   => two_step_url(),
			'cancel' => __( 'Nothing was done: the device did not answer, or you closed its window.', 'openplug-guard' ),
			'failed' => __( 'The site did not answer. Check the connection and try again.', 'openplug-guard' ),
		)
	);
}

/**
 * Prints the button on the login page. Without a script, or in a browser that can't do it, it stays hidden.
 */
function print_key_button() {
	if ( ! can_use_keys() || isset( $_REQUEST['interim-login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Only what to show.
		return;
	}
	load_key_script();
	echo '<div data-openplug-key-login hidden style="margin-bottom:16px"><button type="button" class="button button-large" style="float:none;width:100%">' . esc_html__( 'Log in with fingerprint or face', 'openplug-guard' ) . '</button><p role="alert"></p></div>';
}

/**
 * Prints the keys of who is here, on the page of two-step verification.
 *
 * @param \WP_User $user User.
 */
function render_keys( $user ) {
	$keys = keys_of( $user->ID );
	load_key_script();
	settings()->open_panel( __( 'Fingerprint or face', 'openplug-guard' ), __( 'Log in without typing the password or the code. The fingerprint and the face stay in your device: the site never gets them.', 'openplug-guard' ) );
	echo '<ul class="openplug-guard-devices">';
	foreach ( $keys as $id => $key ) {
		/* translators: %s: date. */
		$text = sprintf( __( 'Added on %s.', 'openplug-guard' ), wp_date( get_option( 'date_format' ), $key['added'] ) );
		if ( $key['used'] ) {
			/* translators: %s: date. */
			$text .= ' ' . sprintf( __( 'Last login: %s.', 'openplug-guard' ), wp_date( get_option( 'date_format' ), $key['used'] ) );
		}
		echo '<li><div><strong>' . esc_html( $key['name'] ) . '</strong><p>' . esc_html( $text ) . '</p></div>';
		open_two_step( 'key_remove' );
		/* translators: %s: device, such as Chrome on Mac. */
		echo '<input type="hidden" name="key" value="' . esc_attr( $id ) . '"><button type="submit" class="button" aria-label="' . esc_attr( sprintf( __( 'Remove %s', 'openplug-guard' ), $key['name'] ) ) . '" data-openplug-confirm="' . esc_attr__( 'Remove it? This device will need the password again.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'Remove it', 'openplug-guard' ) . '">' . esc_html__( 'Remove', 'openplug-guard' ) . '</button></form></li>';
	}
	if ( ! $keys ) {
		echo '<li><p>' . esc_html__( 'None yet.', 'openplug-guard' ) . '</p></li>';
	}
	echo '</ul><div class="openplug-body">';
	if ( ! can_use_keys() ) {
		echo '<p>' . esc_html__( 'Browsers allow it only on sites with HTTPS.', 'openplug-guard' ) . '</p>';
	} else {
		echo '<form data-openplug-key-new hidden><p><label for="openplug-key-password">' . esc_html__( 'Your password', 'openplug-guard' ) . '</label><br><input type="password" id="openplug-key-password" name="password" class="regular-text" autocomplete="current-password" required></p>';
		if ( '' !== user_secret( $user->ID ) ) {
			echo '<p><label for="openplug-key-code">' . esc_html__( 'Code from your authenticator app', 'openplug-guard' ) . '</label><br><input type="text" id="openplug-key-code" name="code" class="openplug-guard-code" autocomplete="one-time-code" maxlength="20" required></p>';
		}
		echo '<p role="alert"></p><p><button type="submit" class="button">' . esc_html__( 'Add this device', 'openplug-guard' ) . '</button></p></form>';
	}
	echo '</div>';
	settings()->close_panel();
}

/**
 * Removes one key of who is here.
 *
 * @param int    $user_id User ID.
 * @param string $id      Key.
 */
function remove_key( $user_id, $id ) {
	$keys = keys_of( $user_id );
	if ( isset( $keys[ $id ] ) ) {
		record( 'key_removed', $keys[ $id ]['name'] );
		unset( $keys[ $id ] );
		$keys ? update_user_meta( $user_id, KEYS, $keys ) : delete_user_meta( $user_id, KEYS );
	}
}

/**
 * In the profile of someone else, a way to take their keys away.
 *
 * @param \WP_User $user User being shown.
 */
function keys_of_others( $user ) {
	$count = count( keys_of( $user->ID ) );
	if ( ! $count ) {
		return;
	}
	wp_nonce_field( 'openplug_guard_keys_' . $user->ID, 'openplug_guard_keys_nonce', false );
	/* translators: %s: number of devices. */
	echo '<h2>' . esc_html__( 'Fingerprint or face', 'openplug-guard' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Devices', 'openplug-guard' ) . '</th><td><p>' . esc_html( sprintf( _n( '%s device opens this account.', '%s devices open this account.', $count, 'openplug-guard' ), number_format_i18n( $count ) ) ) . '</p>';
	echo '<p><label><input type="checkbox" name="openplug_guard_keys_off" value="1"> ' . esc_html__( 'Remove them all', 'openplug-guard' ) . '</label></p></td></tr></table>';
}

/**
 * Takes them away.
 *
 * @param int $user_id User ID.
 */
function save_keys_of_others( $user_id ) {
	if ( ! empty( $_POST['openplug_guard_keys_off'] ) && isset( $_POST['openplug_guard_keys_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['openplug_guard_keys_nonce'] ), 'openplug_guard_keys_' . $user_id ) && current_user_can( 'edit_user', $user_id ) ) {
		forget_keys( $user_id );
	}
}
