<?php
/**
 * Who is logged in, and ways to send people out.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_filter( 'attach_session_information', __NAMESPACE__ . '\\note_session' );

/**
 * Writes the address of the visitor in the login itself: behind a proxy, WordPress writes the one of the proxy.
 *
 * @param array $info What is kept of the login.
 * @return array
 */
function note_session( $info ) {
	$info['openplug_ip'] = written_ip();
	return $info;
}

/**
 * Roles that can change something on the site.
 *
 * @return string[]
 */
function staff_roles() {
	return array_keys(
		array_filter(
			wp_roles()->roles,
			function ( $role ) {
				return ! empty( $role['capabilities']['edit_posts'] ) || ! empty( $role['capabilities']['manage_options'] ) || ! empty( $role['capabilities']['edit_users'] );
			}
		)
	);
}

/**
 * Users who can change something on the site.
 *
 * @param array $more More of the question, see get_users().
 * @return \WP_User[]
 */
function staff( array $more = array() ) {
	return staff_roles() ? get_users(
		$more + array(
			'role__in' => staff_roles(),
			'number'   => 200,
			'orderby'  => 'ID',
		)
	) : array();
}

/**
 * Whether WordPress keeps the logins where it usually does. Some plugins keep them elsewhere, and there we can't see them.
 *
 * @return bool
 */
function can_see_sessions() {
	return 'WP_User_Meta_Session_Tokens' === ltrim( (string) apply_filters( 'session_token_manager', 'WP_User_Meta_Session_Tokens' ), '\\' ); // phpcs:ignore WordPress.NamingConventions -- As WP_Session_Tokens does.
}

/**
 * Logins of a user that are still good.
 *
 * @param int $user_id User ID.
 * @return array[] Key => device, ip, login, here.
 */
function sessions_of( $user_id ) {
	$saved = can_see_sessions() ? get_user_meta( $user_id, 'session_tokens', true ) : array();
	$here  = get_current_user_id() === $user_id ? hash( 'sha256', wp_get_session_token() ) : '';
	$list  = array();
	foreach ( is_array( $saved ) ? $saved : array() as $key => $session ) {
		if ( ! is_array( $session ) || ! isset( $session['expiration'] ) || $session['expiration'] < time() ) {
			continue;
		}
		$ip           = isset( $session['openplug_ip'] ) ? $session['openplug_ip'] : ( isset( $session['ip'] ) ? written( $session['ip'] ) : '' );
		$list[ $key ] = array(
			'device' => device_name( isset( $session['ua'] ) ? (string) $session['ua'] : '' ),
			'ip'     => is_string( $ip ) ? $ip : '',
			'login'  => isset( $session['login'] ) ? (int) $session['login'] : 0,
			'here'   => (string) $key === $here,
		);
	}
	return $list;
}

/**
 * Who can change the site and is logged in, the last first.
 *
 * @return array[] Each with user, key, device, ip, login, here.
 */
function logged_in() {
	$list = array();
	foreach ( can_see_sessions() ? staff( array( 'meta_key' => 'session_tokens', 'meta_compare' => 'EXISTS' ) ) : array() as $user ) { // phpcs:ignore WordPress.DB.SlowDBQuery -- Only among who works on the site.
		foreach ( sessions_of( $user->ID ) as $key => $session ) {
			$list[] = $session + array(
				'user' => $user,
				'key'  => (string) $key,
			);
		}
	}
	usort(
		$list,
		function ( $a, $b ) {
			return array( $b['here'], $b['login'] ) <=> array( $a['here'], $a['login'] );
		}
	);
	return $list;
}

/**
 * Ends one login.
 *
 * @param int    $user_id User ID.
 * @param string $key     Its key, see sessions_of().
 * @return bool Whether it was there.
 */
function end_session( $user_id, $key ) {
	$saved = can_see_sessions() ? get_user_meta( $user_id, 'session_tokens', true ) : array();
	if ( ! is_array( $saved ) || ! isset( $saved[ $key ] ) ) {
		return false;
	}
	unset( $saved[ $key ] );
	$saved ? update_user_meta( $user_id, 'session_tokens', $saved ) : delete_user_meta( $user_id, 'session_tokens' );
	return true;
}

/**
 * Ends every login on the site but the one of who asks. In a network, on all its sites.
 */
function end_other_sessions() {
	$token   = wp_get_session_token();
	$mine    = \WP_Session_Tokens::get_instance( get_current_user_id() );
	$session = '' !== $token ? $mine->get( $token ) : null;
	\WP_Session_Tokens::destroy_all_for_all_users();
	if ( $session ) {
		$mine->update( $token, $session );
	}
}

/**
 * Whether who is here can send everybody out.
 *
 * @return bool
 */
function can_end_all() {
	return current_user_can( 'manage_options' ) && current_user_can( 'edit_users' ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
}

/**
 * From now on, every device asks for the code again, whoever it belongs to.
 */
function forget_all_trust() {
	on_main_site(
		function () {
			update_option( 'openplug_guard_trust_from', time() );
		}
	);
}
