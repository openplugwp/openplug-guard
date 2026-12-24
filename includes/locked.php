<?php
/**
 * Who is locked out now, and the ways to let them back in: a button for the owner, a link by email for an administrator.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

if ( ! is_off() ) {
	add_action( 'login_form_openplug_unlock', __NAMESPACE__ . '\\unlock_page' );
}

/**
 * Changes the list of who is locked out, one request at a time. What is over leaves it by itself.
 *
 * @param callable $change Gets the list, returns the new one.
 */
function change_locked( $change ) {
	in_turn(
		'openplug_guard_locked_' . md5( DB_NAME . $GLOBALS['wpdb']->base_prefix ),
		function () use ( $change ) {
			on_main_site(
				function () use ( $change ) {
					wp_cache_delete( 'openplug_guard_locked', 'options' );
					$list = array_filter(
						(array) get_option( 'openplug_guard_locked', array() ),
						function ( $lock ) {
							return is_array( $lock ) && $lock['until'] > time();
						}
					);
					update_option( 'openplug_guard_locked', array_slice( $change( $list ), -200, null, true ), false ); // During an attack, the last ones.
				}
			);
		}
	);
}

/**
 * Notes who was locked out, until the lock is over.
 *
 * @param string $key  Counter that locked.
 * @param string $ip   Address, or empty when the lock is of an account.
 * @param string $name Name that was tried.
 */
function remember_lock( $key, $ip, $name ) {
	$lock = array(
		'ip'    => '' === $ip ? '' : written( $ip ),
		'name'  => mb_substr( sanitize_text_field( mb_substr( $name, 0, 200 ) ), 0, 60 ),
		'until' => failures( $key )['until'],
	);
	change_locked(
		function ( $list ) use ( $key, $lock ) {
			unset( $list[ $key ] ); // Back at the end.
			return $list + array( $key => $lock );
		}
	);
}

/**
 * Who is locked out now, the last first.
 *
 * @return array[] Counter => ip, name, until.
 */
function locked() {
	return array_reverse(
		array_filter(
			(array) on_main_site(
				function () {
					return get_option( 'openplug_guard_locked', array() );
				}
			),
			function ( $lock, $key ) {
				return is_array( $lock ) && $lock['until'] > time() && failures( $key )['until'] > time();
			},
			ARRAY_FILTER_USE_BOTH
		),
		true
	);
}

/**
 * Ends a lock.
 *
 * @param string $key Counter.
 */
function unlock( $key ) {
	change_failures( $key, '__return_null' );
	change_locked(
		function ( $list ) use ( $key ) {
			unset( $list[ $key ] );
			return $list;
		}
	);
}

/**
 * Whether someone runs the site.
 *
 * @param \WP_User $user User.
 * @return bool
 */
function is_boss( $user ) {
	return user_can( $user, 'manage_options' ) || ( is_multisite() && is_super_admin( $user->ID ) );
}

/**
 * Address of the page that asks for a link, or that uses one.
 *
 * @param array $args More of the address.
 * @return string
 */
function unlock_url( array $args = array() ) {
	return add_query_arg( $args, site_url( 'wp-login.php?action=openplug_unlock', 'login' ) );
}

/**
 * Page to come back in: asks who you are, or uses the link that arrived by email.
 */
function unlock_page() {
	nocache_headers();
	// phpcs:disable WordPress.Security.NonceVerification -- Nobody is logged in here. The link is the proof.
	$post  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
	$sent  = isset( $_GET['sent'] );
	$typed = isset( $_POST['openplug_who'] ) && is_string( $_POST['openplug_who'] ) ? sanitize_text_field( wp_unslash( $_POST['openplug_who'] ) ) : '';
	$typed = strlen( $typed ) < 200 ? $typed : '';
	if ( isset( $_REQUEST['openplug_key'] ) ) { // Not "key": WordPress would take it for a new password.
		$token = is_string( $_REQUEST['openplug_key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['openplug_key'] ) ) : '';
		use_link( preg_match( '/^[A-Za-z0-9]{43}$/', $token ) ? $token : '', $post );
	}
	// phpcs:enable
	$ip     = ip();
	$locked = is_limited( $ip ) ? locked_until( $ip ) : 0;
	if ( $post && '' !== $typed && $locked > time() ) {
		answer_unlock( $typed, $ip );
	}
	if ( $sent ) {
		login_header( __( 'Come back in', 'openplug-guard' ), '<p class="message">' . esc_html__( 'If this is an administrator, a link is on its way. It works once, for 30 minutes, and can take some minutes to arrive: look in the spam folder too.', 'openplug-guard' ) . '</p>' );
		/* translators: %s: length of time, such as 15 minutes. */
		echo '<p style="margin-top:16px">' . esc_html( $locked > time() ? sprintf( __( 'Nothing arrives? You can log in again in %s, or now from another connection, such as a phone without Wi-Fi.', 'openplug-guard' ), human_time_diff( time(), $locked ) ) : __( 'This connection is not locked any more: you can log in.', 'openplug-guard' ) ) . '</p>';
		finish_login_page();
	}
	if ( $locked <= time() ) {
		login_header( __( 'Come back in', 'openplug-guard' ), '<p class="message">' . esc_html__( 'This connection is not locked: you can log in.', 'openplug-guard' ) . '</p>' );
		finish_login_page();
	}
	login_header( __( 'Come back in', 'openplug-guard' ), '<p class="message">' . esc_html__( 'Do you run this site? Write who you are, and we send a link to your address. It ends the wait on this connection. Your password stays the same, and you still need it.', 'openplug-guard' ) . '</p>' );
	echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=openplug_unlock', 'login_post' ) ) . '">';
	echo '<p><label for="openplug_who">' . esc_html__( 'Username or email address', 'openplug-guard' ) . '</label>';
	echo '<input type="text" name="openplug_who" id="openplug_who" class="input" size="20" maxlength="190" autocomplete="username" autocapitalize="off" required autofocus></p>';
	echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Send me the link', 'openplug-guard' ) . '"></p></form>';
	finish_login_page();
}

/**
 * Ends a page of the login: the way back, and nothing after.
 */
function finish_login_page() {
	echo '<p id="nav"><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Go to the login page', 'openplug-guard' ) . '</a></p>';
	login_footer();
	exit;
}

/**
 * Takes a request for a link. The answer is the same for everybody, and leaves before we look for the user:
 * neither its words nor its time say who exists.
 *
 * @param string $typed Username or email address.
 * @param string $ip    Address to unlock.
 */
function answer_unlock( $typed, $ip ) {
	$start = microtime( true );
	$key   = failures( counter( $ip ) )['until'] > time() ? counter( $ip ) : connection_counter();
	$free  = function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );
	ignore_user_abort( true );
	if ( $free ) {
		wp_redirect( unlock_url( array( 'sent' => 1 ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- Our own, on the address of WordPress even when it is not the one of the site.
		function_exists( 'fastcgi_finish_request' ) ? fastcgi_finish_request() : litespeed_finish_request();
	}
	send_link( $typed, $key, $ip );
	if ( ! $free ) {
		// On these servers the answer can't leave first: it always takes the same time.
		usleep( (int) max( 0, 4000000 - ( microtime( true ) - $start ) * 1000000 ) );
		wp_redirect( unlock_url( array( 'sent' => 1 ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect
	}
	exit;
}

/**
 * Sends the link, if this is an administrator and it was not asked too many times.
 *
 * @param string $typed Username or email address.
 * @param string $key   Counter to unlock.
 * @param string $ip    Its address.
 */
function send_link( $typed, $key, $ip ) {
	$user = get_user_by( 'login', $typed );
	$user = $user ? $user : get_user_by( 'email', $typed );
	// Only who runs the site: anyone with an account could otherwise unlock themselves, and go on guessing.
	if ( ! $user || ! is_boss( $user ) || ! is_email( $user->user_email ) || ! within( 'link from ' . $key, 3 ) || ! within( 'link to ' . $user->ID, 5 ) ) {
		return;
	}
	$token = wp_generate_password( 43, false );
	on_main_site(
		function () use ( $token, $key, $ip, $user ) {
			set_transient(
				'openplug_guard_unlock_' . hash( 'sha256', $token ),
				array(
					'key'  => $key,
					'ip'   => written( $ip ),
					'user' => $user->ID,
					'pass' => wp_hash( $user->user_pass ),
				),
				30 * MINUTE_IN_SECONDS
			);
		}
	);
	/* translators: %s: name of the site. */
	$subject = sprintf( __( 'Come back in to %s', 'openplug-guard' ), site_name() );
	$html    = '<p>' . esc_html__( 'After too many wrong passwords, this connection has to wait. The button lets it try again at once:', 'openplug-guard' ) . '</p><p><strong>' . esc_html( written( $ip ) ) . '</strong><br>' . esc_html( device_name() ) . '</p>'
		. '<p>' . esc_html__( 'It works once, for 30 minutes. It does not log anybody in: the password is still needed.', 'openplug-guard' ) . '</p>'
		. '<p><strong>' . esc_html__( 'If you did not ask for it, do nothing:', 'openplug-guard' ) . '</strong> ' . esc_html__( 'someone else is trying to get in, and stays locked out.', 'openplug-guard' ) . '</p>';
	if ( write_to( $user->user_email, $subject, $html, unlock_url( array( 'openplug_key' => $token ) ), __( 'Let this connection try again', 'openplug-guard' ) ) ) {
		record( 'unlock_sent', written( $ip ), $user->user_login );
	}
}

/**
 * Uses a link. Opening it only shows a button: some mail programs open every link to look at it.
 *
 * @param string $token Token of the link.
 * @param bool   $post  Whether the button was pressed.
 */
function use_link( $token, $post ) {
	$name = 'openplug_guard_unlock_' . hash( 'sha256', $token );
	$link = '' === $token ? false : on_main_site(
		function () use ( $name ) {
			return get_transient( $name );
		}
	);
	$user = is_array( $link ) ? get_userdata( $link['user'] ) : false;
	if ( $user && ( ! is_boss( $user ) || ! hash_equals( $link['pass'], wp_hash( $user->user_pass ) ) ) ) {
		$user = false; // Another password since then, or not an administrator any more.
	}
	if ( $user && $post ) {
		// Of two requests together, one deletes it.
		$first = on_main_site(
			function () use ( $name ) {
				return delete_transient( $name );
			}
		);
		if ( $first ) {
			unlock( $link['key'] );
			record( 'unlocked', $link['ip'], $user->user_login );
			login_header( __( 'Come back in', 'openplug-guard' ), '<p class="message">' . esc_html__( 'Done. That connection can log in again, with the right password.', 'openplug-guard' ) . '</p>' );
			finish_login_page();
		}
		$user = false;
	}
	if ( ! $user ) {
		login_header( __( 'Come back in', 'openplug-guard' ), '', new \WP_Error( 'openplug_link', __( 'This link does not work any more. Each one works once, for 30 minutes. If you still can’t log in, the login page gives you a new one.', 'openplug-guard' ) ) );
		finish_login_page();
	}
	$here = written_ip() === $link['ip'];
	login_header( __( 'Come back in', 'openplug-guard' ), '<p class="message">' . esc_html__( 'This lets one connection try to log in again:', 'openplug-guard' ) . ' <strong>' . esc_html( $link['ip'] ) . '</strong>. ' . ( $here ? esc_html__( 'It is the one you are using now.', 'openplug-guard' ) : '<br><br>' . esc_html__( 'You are on another one now. Go on only if you asked for this link yourself.', 'openplug-guard' ) ) . '</p>' );
	echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=openplug_unlock', 'login_post' ) ) . '"><input type="hidden" name="openplug_key" value="' . esc_attr( $token ) . '">';
	echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Let it try again', 'openplug-guard' ) . '"></p></form>';
	finish_login_page();
}
