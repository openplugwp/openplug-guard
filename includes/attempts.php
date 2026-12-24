<?php
/**
 * Locks out addresses that keep guessing passwords.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

if ( ! is_off() ) {
	// After WordPress has checked the password (20), so that a locked address learns nothing from the answer.
	add_filter( 'authenticate', __NAMESPACE__ . '\\refuse_locked', 90, 2 );
	add_action( 'wp_login_failed', __NAMESPACE__ . '\\count_failure', 5, 2 );
	add_action( 'wp_login', __NAMESPACE__ . '\\forget_failures', 5 );
	add_filter( 'shake_error_codes', __NAMESPACE__ . '\\shake' );
}

/**
 * Name of the counter for an address. IPv6 users own a whole /64, so it counts as one.
 *
 * @param string $ip Address.
 * @return string
 */
function counter( $ip ) {
	$packed = inet_pton( $ip );
	return 'openplug_guard_' . md5( 16 === strlen( $packed ) ? substr( $packed, 0, 8 ) : $packed );
}

/**
 * Runs something on the main site of a network, where the counters are: with one for each site,
 * the attempts allowed would be as many as the sites.
 *
 * @param callable $job What to do.
 * @return mixed What it returns.
 */
function on_main_site( $job ) {
	if ( ! is_multisite() || is_main_site() ) {
		return $job();
	}
	switch_to_blog( get_main_site_id() );
	$result = $job();
	restore_current_blog();
	return $result;
}

/**
 * State of a counter, as it is now and not as this request found it at the start.
 *
 * @param string $key Name of the counter.
 * @return array{failed:int,locks:int,until:int,since:int,names:array}
 */
function failures( $key ) {
	$data = on_main_site(
		function () use ( $key ) {
			if ( wp_using_ext_object_cache() ) {
				return wp_cache_get( $key, 'transient', true );
			}
			foreach ( array( '_transient_' . $key, '_transient_timeout_' . $key, 'notoptions' ) as $name ) {
				wp_cache_delete( $name, 'options' );
			}
			return get_transient( $key );
		}
	);
	return array_merge(
		array(
			'failed' => 0,
			'locks'  => 0,
			'until'  => 0,
			'since'  => 0,
			'names'  => array(),
		),
		is_array( $data ) ? $data : array()
	);
}

/**
 * Does something one request at a time.
 *
 * @param string   $name Name of the turn.
 * @param callable $job  What to do.
 * @return mixed What it returns, or false if the turn never came.
 */
function in_turn( $name, $job ) {
	global $wpdb;
	$quiet = $wpdb->suppress_errors();
	$turn  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ); // phpcs:ignore WordPress.DB
	$wpdb->suppress_errors( $quiet );
	if ( '0' === $turn ) {
		return false;
	}
	$result = $job();
	if ( '1' === $turn ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB
	}
	return $result;
}

/**
 * Changes a counter, one request at a time: passwords tried together would all read the same count.
 *
 * @param string   $key    Name of the counter.
 * @param callable $change Gets the state, returns the new one. Null: start from zero.
 * @return array|null What $change returned, or false if the turn never came.
 */
function change_failures( $key, $change ) {
	return in_turn(
		$key,
		function () use ( $key, $change ) {
			$data = $change( failures( $key ) );
			on_main_site(
				function () use ( $key, $data ) {
					return null === $data ? delete_transient( $key ) : set_transient( $key, $data, max( DAY_IN_SECONDS, $data['until'] - time() ) );
				}
			);
			return $data;
		}
	);
}

/**
 * Whether something can happen once more, for what must not be repeated without end.
 *
 * @param string $what    What it is, and about whom.
 * @param int    $times   How many times.
 * @param int    $seconds In how long, a day at most.
 * @return int How many times were left, this one included. 0: not now.
 */
function within( $what, $times, $seconds = DAY_IN_SECONDS ) {
	$left = 0;
	change_failures(
		'openplug_guard_' . md5( 'within ' . $what ),
		function ( $data ) use ( $times, $seconds, &$left ) {
			$data['times'] = array_filter(
				isset( $data['times'] ) ? (array) $data['times'] : array(),
				function ( $time ) use ( $seconds ) {
					return $time > time() - $seconds;
				}
			);
			$left          = max( 0, $times - count( $data['times'] ) );
			if ( $left ) {
				$data['times'][] = time();
			}
			return $data;
		}
	);
	return $left;
}

/**
 * Adds a mistake, and locks when there are too many.
 *
 * @param string $key     Name of the counter.
 * @param int    $allowed Mistakes allowed.
 * @param int    $minutes Length of the lock.
 * @param string $name    Name that was tried.
 * @return string counted, locked by this mistake, or refused because it was locked already.
 */
function add_failure( $key, $allowed, $minutes, $name = '' ) {
	$result = 'refused';
	change_failures(
		$key,
		function ( $data ) use ( $allowed, $minutes, $name, &$result ) {
			if ( $data['until'] > time() ) {
				return $data;
			}
			if ( $data['since'] < time() - 6 * HOUR_IN_SECONDS ) {
				$data = array_merge( $data, array( 'failed' => 0, 'names' => array(), 'since' => time() ) );
			}
			$result = 'counted';
			$name   = md5( strtolower( $name ) );
			++$data['failed'];
			$data['names'][ $name ] = ( isset( $data['names'][ $name ] ) ? $data['names'][ $name ] : 0 ) + 1;
			if ( $data['failed'] >= max( 1, $allowed ) ) {
				$result         = 'locked';
				$data['failed'] = 0;
				$data['names']  = array();
				++$data['locks'];
				// From the fourth lock in a day on, a whole day.
				$data['until'] = time() + ( $data['locks'] > 3 ? DAY_IN_SECONDS : max( 1, $minutes ) * MINUTE_IN_SECONDS );
			}
			return $data;
		}
	);
	return $result;
}

/**
 * Whether the limit applies to an address.
 *
 * @param string $ip Address.
 * @return bool
 */
function is_limited( $ip ) {
	if ( ! settings()->get( 'limit' ) || '0.0.0.0' === $ip ) {
		return false; // Without an address, one mistake would count for everybody.
	}
	foreach ( (array) settings()->get( 'allow' ) as $allowed ) {
		if ( filter_var( $allowed, FILTER_VALIDATE_IP ) && counter( $allowed ) === counter( $ip ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Notes that the mistake of this login is already counted.
 *
 * @param bool|null $counted True or false to note it, null to read.
 * @return bool
 */
function is_counted( $counted = null ) {
	static $noted = false;
	$noted = null === $counted ? $noted : $counted;
	return $noted;
}

/**
 * Refuses a login while the address is locked. A mistake is counted here, before the answer:
 * so, however many arrive together, only the allowed ones learn whether the password was right.
 *
 * @param \WP_User|\WP_Error|null $user     Result so far.
 * @param string                  $username Name that was tried.
 * @return \WP_User|\WP_Error|null
 */
function refuse_locked( $user, $username = '' ) {
	$ip = ip();
	is_counted( false );
	if ( null === $user || ! is_limited( $ip ) || ( is_wp_error( $user ) && 'openplug_blocked' === $user->get_error_code() ) ) {
		return $user;
	}
	$empty = is_wp_error( $user ) && in_array( $user->get_error_code(), array( 'empty_username', 'empty_password' ), true );
	if ( is_wp_error( $user ) && ! $empty ) {
		is_counted( true );
		if ( 'refused' !== add_mistake( $ip, (string) $username ) ) {
			return $user;
		}
	}
	$until = locked_until( $ip );
	if ( $until <= time() && ( $empty || ! is_wp_error( $user ) ) ) {
		return $user;
	}
	/* translators: %s: length of time, such as 15 minutes. */
	$text = sprintf( __( 'Too many failed attempts. Try again in %s.', 'openplug-guard' ), human_time_diff( time(), max( $until, time() + 1 ) ) );
	if ( did_action( 'login_init' ) ) { // Not in the forms of a shop, whose customers can't use it.
		$text .= ' <a href="' . esc_url( unlock_url() ) . '">' . __( 'Administrators can get a link by email to come back in now', 'openplug-guard' ) . '</a>';
	}
	return new \WP_Error( 'openplug_locked', $text );
}

/**
 * Name of the counter of a connection whose visitors could be making up their addresses.
 *
 * @return string
 */
function connection_counter() {
	return 'openplug_guard_' . md5( 'via ' . counter( connection() ) );
}

/**
 * Until when an address has to wait.
 *
 * @param string $ip Address.
 * @return int
 */
function locked_until( $ip ) {
	$until = failures( counter( $ip ) )['until'];
	return is_unsure() ? max( $until, failures( connection_counter() )['until'] ) : $until;
}

/**
 * Counts a mistake of an address.
 *
 * @param string $ip       Address.
 * @param string $username Name that was tried.
 * @return string As add_failure().
 */
function add_mistake( $ip, $username ) {
	$allowed = (int) settings()->get( 'attempts' );
	$minutes = (int) settings()->get( 'minutes' );
	if ( is_unsure() ) {
		// The address may be made up, a new one each time. The connection can't, but it can be the proxy of many: it gets more.
		$via = add_failure( connection_counter(), max( 50, 10 * $allowed ), $minutes, $username );
		if ( 'counted' !== $via ) {
			if ( 'locked' === $via ) {
				remember_lock( connection_counter(), connection(), $username );
				record( 'locked', written( connection() ), $username );
			}
			return $via;
		}
	}
	$result = add_failure( counter( $ip ), $allowed, $minutes, $username );
	if ( 'locked' === $result ) {
		remember_lock( counter( $ip ), $ip, $username );
		record( 'locked', written_ip(), $username );
	}
	return $result;
}

/**
 * Counts the failures that refuse_locked() has not seen.
 *
 * @param string         $username Name that was tried.
 * @param \WP_Error|null $error    What went wrong.
 */
function count_failure( $username, $error = null ) {
	$codes = is_wp_error( $error ) ? $error->get_error_codes() : array();
	if ( ! is_counted() && ! array_intersect( $codes, array( 'openplug_locked', 'openplug_code', 'openplug_blocked' ) ) && is_limited( ip() ) ) {
		add_mistake( ip(), (string) $username );
	}
	is_counted( false );
}

/**
 * Forgives the mistakes of who logs in. Those made with other names stay:
 * otherwise anyone with an account could clear the count and go on guessing.
 *
 * @param string $login Username.
 */
function forget_failures( $login = '' ) {
	$user = get_user_by( 'login', $login );
	$key  = counter( ip() );
	if ( ! $user || ! failures( $key )['since'] ) {
		return;
	}
	change_failures(
		$key,
		function ( $data ) use ( $user ) {
			foreach ( array_unique( array( strtolower( $user->user_login ), strtolower( $user->user_email ) ) ) as $name ) {
				$name = md5( $name );
				if ( isset( $data['names'][ $name ] ) ) {
					$data['failed'] -= $data['names'][ $name ];
					unset( $data['names'][ $name ] );
				}
			}
			$data['locks'] = 0;
			return $data['failed'] > 0 || $data['until'] > time() ? $data : null;
		}
	);
}

/**
 * Shakes the login form for our error too, as WordPress does for its own.
 *
 * @param string[] $codes Error codes.
 * @return string[]
 */
function shake( $codes ) {
	$codes[] = 'openplug_locked';
	$codes[] = 'openplug_blocked';
	return $codes;
}
