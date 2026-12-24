<?php
/**
 * Refuses passwords that are in the public lists of stolen ones. Off until the owner has read what is sent, and said yes.
 *
 * The list is Pwned Passwords (haveibeenpwned.com): free, without a key. It gets the first five characters of the SHA-1
 * of the password, answers with hundreds of endings, and we look for ours here: it never knows which one it was.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const STOLEN = 'openplug_guard_stolen';

add_action( 'user_profile_update_errors', __NAMESPACE__ . '\\check_profile_password', 10, 3 );
add_action( 'validate_password_reset', __NAMESPACE__ . '\\check_reset_password', 10, 2 );
add_filter( 'rest_dispatch_request', __NAMESPACE__ . '\\check_rest_password', 10, 3 );
add_filter( 'authenticate', __NAMESPACE__ . '\\look_at_password', 96, 3 );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_stolen_notice' );

/**
 * What is sent, in one sentence. Written wherever it can be turned on.
 *
 * @return string
 */
function what_passwords_send() {
	return __( 'For this the site asks haveibeenpwned.com, a free service of others. It sends the first five of the forty characters of a scrambled copy of the password: many passwords share them, so nobody there can know which one it is. Not who you are, nor the address of the site.', 'openplug-guard' );
}

/**
 * Whether a password is in the list.
 *
 * @param string $password Password.
 * @return bool|null Null when it is turned off, or there was no answer.
 */
function is_stolen( $password ) {
	static $known = array();
	if ( ! settings()->get( 'stolen' ) || '' === $password ) {
		return null;
	}
	$sum = strtoupper( sha1( $password ) );
	if ( array_key_exists( $sum, $known ) ) {
		return $known[ $sum ];
	}
	$answer = wp_remote_get(
		'https://api.pwnedpasswords.com/range/' . substr( $sum, 0, 5 ),
		array(
			'timeout'             => 4,
			'user-agent'          => our_name(),
			'headers'             => array( 'Add-Padding' => 'true' ), // Every answer is as long as the others: its length tells nothing.
			'limit_response_size' => MB_IN_BYTES,
		)
	);
	$body   = 200 === wp_remote_retrieve_response_code( $answer ) ? (string) wp_remote_retrieve_body( $answer ) : '';
	if ( ! preg_match( '/^[0-9A-F]{35}:\d+/m', $body ) ) {
		$known[ $sum ] = null;
	} else {
		$known[ $sum ] = 1 === preg_match( '/^' . substr( $sum, 5 ) . ':0*[1-9]/m', $body ); // Those with 0 are only there to make it longer.
	}
	return $known[ $sum ];
}

/**
 * What we answer to one of them.
 *
 * @return string
 */
function stolen_words() {
	return __( 'This password is in the public lists of stolen ones, and programs try those first. Choose another: the one WordPress proposes is good. If you use this one elsewhere, change it there too.', 'openplug-guard' );
}

/**
 * A new password in a profile, or of a new user.
 *
 * @param \WP_Error $errors Errors so far.
 * @param bool      $update Whether the user exists.
 * @param object    $user   User being saved.
 */
function check_profile_password( $errors, $update, $user ) {
	if ( ! $errors->has_errors() && isset( $user->user_pass ) && is_string( $user->user_pass ) && is_stolen( wp_unslash( $user->user_pass ) ) ) {
		$errors->add( 'pass', '<strong>' . esc_html__( 'Error:', 'openplug-guard' ) . '</strong> ' . esc_html( stolen_words() ), array( 'form-field' => 'pass1' ) );
	}
}

/**
 * A new password chosen with the link that arrives by email.
 *
 * @param \WP_Error          $errors Errors so far.
 * @param \WP_User|\WP_Error $user   User.
 */
function check_reset_password( $errors, $user ) {
	// phpcs:ignore WordPress.Security -- Checked by the page that calls us. A password must not be changed.
	$password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) && strlen( $_POST['pass1'] ) <= 4096 ? wp_unslash( $_POST['pass1'] ) : '';
	if ( $user instanceof \WP_User && ! $errors->has_errors() && is_stolen( $password ) ) {
		$errors->add( 'openplug_stolen', esc_html( stolen_words() ) );
	}
}

/**
 * A new password sent by a program. Only after WordPress has checked that it may change it.
 *
 * @param mixed            $result  Result so far.
 * @param \WP_REST_Request $request Request.
 * @param string           $route   Route.
 * @return mixed
 */
function check_rest_password( $result, $request, $route ) {
	if ( null === $result && 0 === strpos( (string) $route, '/wp/v2/users' ) && in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) && is_string( $request['password'] ) && is_stolen( $request['password'] ) ) {
		return new \WP_Error( 'openplug_stolen', stolen_words(), array( 'status' => 400 ) );
	}
	return $result;
}

/**
 * Ties what we know to one password: when it changes, it says nothing any more.
 *
 * @param int $user_id User ID.
 * @return string
 */
function stolen_seal( $user_id ) {
	return wp_hash( 'stolen ' . $user_id . ' ' . get_userdata( $user_id )->user_pass );
}

/**
 * What we know about the password in use of a user, if it is still that one.
 *
 * @param int $user_id User ID.
 * @return array|null stolen, time.
 */
function known_password( $user_id ) {
	$known = get_user_meta( $user_id, STOLEN, true );
	return is_array( $known ) && isset( $known['seal'], $known['stolen'], $known['time'] ) && hash_equals( $known['seal'], stolen_seal( $user_id ) ) ? $known : null;
}

/**
 * The passwords there are already: only at login we can see one. Those of who works on the site, once a month.
 * It never stops a login: it would leave people out without a warning. It is told in the dashboard, and on the checkup.
 *
 * @param \WP_User|\WP_Error|null $user     Result so far.
 * @param string                  $login    Username.
 * @param string                  $password Password.
 * @return \WP_User|\WP_Error|null The same.
 */
function look_at_password( $user, $login = '', $password = '' ) {
	if ( ! settings()->get( 'stolen' ) || ! $user instanceof \WP_User || ! is_string( $password ) || '' === $password || note_application_password() === $user->ID || ( ! user_can( $user, 'edit_posts' ) && ! is_boss( $user ) ) ) {
		return $user;
	}
	$known = known_password( $user->ID );
	if ( $known && ( $known['stolen'] || $known['time'] > time() - 30 * DAY_IN_SECONDS ) ) {
		return $user;
	}
	$stolen = is_stolen( wp_unslash( $password ) ); // WordPress hands it over as the form sent it, with a slash before each quote.
	if ( null !== $stolen ) {
		update_user_meta(
			$user->ID,
			STOLEN,
			array(
				'seal'   => stolen_seal( $user->ID ),
				'stolen' => $stolen,
				'time'   => time(),
			)
		);
	}
	return $user;
}

/**
 * Who works on the site with a password that was stolen.
 *
 * @return \WP_User[]
 */
function with_stolen_password() {
	return settings()->get( 'stolen' ) ? array_values(
		array_filter(
			staff( array( 'meta_key' => STOLEN, 'meta_compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Only among who works on the site.
			function ( $user ) {
				$known = known_password( $user->ID );
				return $known && $known['stolen'];
			}
		)
	) : array();
}

/**
 * Tells the person, on every page of the dashboard, until the password is another.
 */
function print_stolen_notice() {
	$known = settings()->get( 'stolen' ) ? known_password( get_current_user_id() ) : null;
	if ( $known && $known['stolen'] ) {
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Your password was stolen somewhere', 'openplug-guard' ) . '</strong><br>' . esc_html__( 'It is in the public lists that programs try first, so it does not protect you any more. It may not have been stolen here.', 'openplug-guard' ) . ' <a href="' . esc_url( admin_url( 'profile.php#password' ) ) . '">' . esc_html__( 'Choose a new one', 'openplug-guard' ) . '</a></p></div>';
	}
}
