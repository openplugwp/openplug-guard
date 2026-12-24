<?php
/**
 * Closes doors that most sites don't use.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

if ( ! is_off() ) {
	add_action( 'plugins_loaded', __NAMESPACE__ . '\\harden' );
	add_action( 'send_headers', __NAMESPACE__ . '\\headers' );
	add_action( 'login_init', __NAMESPACE__ . '\\headers' );
	add_action( 'admin_init', __NAMESPACE__ . '\\headers' );
}

/**
 * Whether a protection is on.
 *
 * @param string $name  Name.
 * @param string $group harden or headers.
 * @return bool
 */
function has( $name, $group = 'harden' ) {
	return in_array( $name, (array) settings()->get( $group ), true );
}

/**
 * Applies the protections.
 */
function harden() {
	if ( has( 'editor' ) && ! defined( 'DISALLOW_FILE_EDIT' ) ) {
		define( 'DISALLOW_FILE_EDIT', true );
	}
	if ( has( 'xmlrpc' ) ) {
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'xmlrpc_methods', '__return_empty_array' );
		add_filter( 'pings_open', '__return_false' );
		remove_action( 'wp_head', 'rsd_link' );
	}
	if ( has( 'app_passwords' ) ) {
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
	}
	if ( has( 'version' ) ) {
		remove_action( 'wp_head', 'wp_generator' );
		add_filter( 'the_generator', '__return_empty_string' );
	}
	if ( has( 'hints' ) ) {
		add_filter( 'authenticate', __NAMESPACE__ . '\\hide_hints', 95 );
		add_filter( 'rest_authentication_errors', __NAMESPACE__ . '\\hide_rest_hints', 95 );
		add_action( 'lostpassword_post', __NAMESPACE__ . '\\hide_lost_password', 999, 2 );
	}
	if ( has( 'users' ) ) {
		add_filter( 'rest_endpoints', __NAMESPACE__ . '\\hide_users_api' );
		add_action( 'template_redirect', __NAMESPACE__ . '\\hide_author_numbers', 1 );
		add_filter( 'oembed_response_data', __NAMESPACE__ . '\\hide_oembed_author' );
		add_filter( 'wp_sitemaps_add_provider', __NAMESPACE__ . '\\hide_users_sitemap', 10, 2 );
	}
}

/**
 * Gives the same answer to a wrong name and a wrong password.
 *
 * @param mixed $user Result so far.
 * @return mixed
 */
function hide_hints( $user ) {
	if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
		if ( ! in_array( 'incorrect_password', $user->get_error_codes(), true ) ) {
			wp_hash_password( 'x' ); // Without a user no password is checked, and the quicker answer would tell.
		}
		return new \WP_Error( 'incorrect_password', __( 'The username or the password is not right.', 'openplug-guard' ) );
	}
	return $user;
}

/**
 * The same for the REST API, which checks application passwords on its own.
 *
 * @param mixed $result Result so far.
 * @return mixed
 */
function hide_rest_hints( $result ) {
	if ( is_wp_error( $result ) && array_intersect( $result->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password', 'application_passwords_disabled_for_user' ) ) ) {
		return new \WP_Error( 'incorrect_password', __( 'The username or the password is not right.', 'openplug-guard' ), array( 'status' => 401 ) );
	}
	return $result;
}

/**
 * Gives who asks for a new password the same answer, whether the user exists or not.
 * Only on the page of WordPress: the forms of other plugins have their own answers.
 *
 * @param \WP_Error      $errors Errors so far.
 * @param \WP_User|false $user   User that was found.
 */
function hide_lost_password( $errors, $user = null ) {
	if ( false !== $user || ! did_action( 'login_init' ) || array_diff( $errors->get_error_codes(), array( 'invalid_email', 'invalidcombo' ) ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification -- As wp-login.php does after sending the message.
	$to = empty( $_REQUEST['redirect_to'] ) ? 'wp-login.php?checkemail=confirm' : sanitize_url( wp_unslash( $_REQUEST['redirect_to'] ) );
	wp_safe_redirect( $to );
	exit;
}

/**
 * Takes the list of authors, with their usernames, out of the sitemap.
 *
 * @param \WP_Sitemaps_Provider|false $provider Part of the sitemap.
 * @param string                      $name     Its name.
 * @return \WP_Sitemaps_Provider|false
 */
function hide_users_sitemap( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}

/**
 * Closes the list of users to who does not work on the site: visitors, and people who only have an account, such as the
 * customers of a shop. These still reach what is their own, which their profile needs.
 *
 * @param array $endpoints REST endpoints.
 * @return array
 */
function hide_users_api( $endpoints ) {
	if ( current_user_can( 'edit_posts' ) || current_user_can( 'list_users' ) ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		$own = is_user_logged_in() && ( '/wp/v2/users/me' === $route || false !== strpos( $route, '/application-passwords' ) ); // WordPress lets nobody touch those of another.
		if ( 0 === strpos( $route, '/wp/v2/users' ) && ! $own ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
}

/**
 * Stops /?author=1, which reveals the login name in the address it leads to, or in the page.
 * It looks at what WordPress understood: the number can also be "1," or come with a form.
 */
function hide_author_numbers() {
	global $wp;
	if ( ! empty( $wp->query_vars['author'] ) && ! is_user_logged_in() ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}

/**
 * Takes the author out of the embed data.
 *
 * @param array $data Embed data.
 * @return array
 */
function hide_oembed_author( $data ) {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
}

/**
 * Sends the security headers.
 */
function headers() {
	if ( headers_sent() ) {
		return;
	}
	$lines = array(
		'nosniff'     => 'X-Content-Type-Options: nosniff',
		'frame'       => is_embed() ? '' : 'X-Frame-Options: SAMEORIGIN', // Embeds are made to be shown by other sites.
		'referrer'    => 'Referrer-Policy: strict-origin-when-cross-origin',
		'permissions' => 'Permissions-Policy: camera=(), microphone=(), geolocation=()',
		'hsts'        => is_ssl() ? 'Strict-Transport-Security: max-age=31536000' : '',
	);

	/**
	 * Filters the security headers.
	 *
	 * @param array $lines Name => header.
	 */
	foreach ( apply_filters( 'openplug_guard_headers', $lines ) as $name => $line ) {
		if ( $line && ( ! isset( $lines[ $name ] ) || has( $name, 'headers' ) ) ) {
			header( $line );
		}
	}
}
