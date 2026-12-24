<?php
/**
 * Asks for a code from an authenticator app after the password.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const COOKIE = 'openplug_guard_step';

if ( ! is_off() ) {
	// wp_signon() fires this action; plain wp_authenticate(), used by other programs, does not.
	add_action( 'wp_authenticate', __NAMESPACE__ . '\\note_signon' );
	add_filter( 'authenticate', __NAMESPACE__ . '\\forget_application_password', 1 );
	add_action( 'application_password_did_authenticate', __NAMESPACE__ . '\\note_application_password' );
	add_filter( 'authenticate', __NAMESPACE__ . '\\ask_for_code', 99, 3 );
	add_action( 'login_form_openplug_guard', __NAMESPACE__ . '\\code_page' );
	add_action( 'admin_init', __NAMESPACE__ . '\\require_setup' );
}
add_action( 'show_user_profile', __NAMESPACE__ . '\\profile_section' );
add_action( 'edit_user_profile', __NAMESPACE__ . '\\profile_section' );
add_action( 'edit_user_profile_update', __NAMESPACE__ . '\\save_profile' );

/**
 * Whether two-step verification is on. When the plugin works for a whole network, a site can't turn it off:
 * who logs in there is logged in everywhere.
 *
 * @return bool
 */
function is_two_step() {
	if ( settings()->get( 'two_step' ) || ! is_multisite() || is_main_site() ) {
		return (bool) settings()->get( 'two_step' );
	}
	$network = (array) get_site_option( 'active_sitewide_plugins', array() );
	$main    = (array) get_blog_option( get_main_site_id(), 'openplug_guard', array() );
	return isset( $network[ plugin_basename( dirname( __DIR__ ) . '/openplug-guard.php' ) ] ) && ( ! isset( $main['two_step'] ) || $main['two_step'] );
}

/**
 * Secret of a user, or empty when two-step verification is off.
 *
 * @param int $user_id User ID.
 * @return string
 */
function user_secret( $user_id ) {
	return is_two_step() ? (string) get_user_meta( $user_id, 'openplug_guard_secret', true ) : '';
}

/**
 * Notes that someone is logging in through a form.
 *
 * @param mixed $ask Pass false to only read the note.
 * @return bool
 */
function note_signon( $ask = true ) {
	static $signon = false;
	if ( false !== $ask ) {
		$signon = true;
	}
	return $signon;
}

/**
 * User who has just shown an application password. It counts for that login only:
 * a request can hold many, and the next one can be for somebody else.
 *
 * @param \WP_User|int|null $user User to note, 0 to forget, null to read.
 * @return int User ID, or 0.
 */
function note_application_password( $user = null ) {
	static $id = 0;
	if ( null !== $user ) {
		$id = $user instanceof \WP_User ? $user->ID : 0;
	}
	return $id;
}

/**
 * Forgets it when another login starts.
 *
 * @param mixed $user Result so far.
 * @return mixed
 */
function forget_application_password( $user ) {
	note_application_password( 0 );
	return $user;
}

/**
 * Stops the login of users with two-step verification and asks for the code.
 *
 * The password is right at this point, but no cookie has been sent yet.
 *
 * @param \WP_User|\WP_Error|null $user     Result so far.
 * @param string                  $login    Username.
 * @param string                  $password Password.
 * @return \WP_User|\WP_Error|null
 */
function ask_for_code( $user, $login = '', $password = '' ) {
	if ( ! $user instanceof \WP_User || '' === user_secret( $user->ID ) || note_application_password() === $user->ID ) {
		return $user;
	}
	if ( PASSKEYS && note_key() === $user->ID ) {
		return $user; // The device, and the fingerprint or the face: two steps already.
	}
	if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
		return new \WP_Error( 'openplug_code', __( 'This account uses two-step verification. Use an application password.', 'openplug-guard' ) );
	}
	if ( get_current_user_id() === $user->ID && ( ! note_signon( false ) || ( '' === $login && '' === $password ) ) ) {
		return $user; // Already in: a page asks for the password again, or the login page was opened once more.
	}
	if ( note_signon( false ) && ! headers_sent() && trusted_until( $user->ID, this_device( $user->ID ) ) ) {
		remember_device( $user->ID ); // The password is right, and the code was typed here not long ago.
		return $user;
	}
	if ( ! note_signon( false ) || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || headers_sent() ) {
		return new \WP_Error( 'openplug_code', __( 'This account uses two-step verification. Log in from the WordPress login page.', 'openplug-guard' ) );
	}

	$token = wp_generate_password( 43, false );
	// A form on a page of the site, such as the one of a shop: afterwards, back there.
	$from = did_action( 'login_init' ) ? '' : (string) wp_get_raw_referer();
	// phpcs:disable WordPress.Security.NonceVerification -- The login form has no nonce.
	set_transient(
		'openplug_guard_step_' . hash( 'sha256', $token ),
		array(
			'user'     => $user->ID,
			'pass'     => wp_hash( get_userdata( $user->ID )->user_pass ), // Read again: WordPress may have just renewed an old hash.
			'remember' => ! empty( $_POST['rememberme'] ),
			'to'       => isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : esc_url_raw( $from ),
			'interim'  => isset( $_REQUEST['interim-login'] ),
			'tries'    => 0,
		),
		10 * MINUTE_IN_SECONDS
	);
	// phpcs:enable
	step_cookie( $token );
	wp_redirect( site_url( 'wp-login.php?action=openplug_guard', 'login' ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- Our own, on the address of WordPress even when it is not the one of the site.
	exit;
}

/**
 * Sets or clears the cookie that links the two steps.
 *
 * @param string $token Token, or empty to clear.
 */
function step_cookie( $token ) {
	setcookie(
		COOKIE,
		$token,
		array(
			'expires'  => '' === $token ? 1 : 0,
			'path'     => SITECOOKIEPATH ? SITECOOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
}

/**
 * Checks a code from the app or one of the backup codes.
 *
 * @param int    $user_id User ID.
 * @param string $typed   Code.
 * @return bool
 */
function check_code( $user_id, $typed ) {
	$typed = strtolower( preg_replace( '/[\s-]/', '', $typed ) );
	if ( preg_match( '/^\d{6}$/', $typed ) ) {
		$last = get_user_meta( $user_id, 'openplug_guard_last', true );
		$step = code_locked( $user_id ) ? 0 : matching_step( user_secret( $user_id ), $typed, (int) $last );
		// The old value is part of the question to the database: of two requests with the same code, one finds it.
		return $step && update_user_meta( $user_id, 'openplug_guard_last', $step, $last );
	}
	$saved = get_user_meta( $user_id, 'openplug_guard_backup', true );
	$codes = array_diff( (array) $saved, array( backup_hash( $user_id, $typed ), hash_hmac( 'sha256', $typed, wp_salt() ) ) ); // The second is how it was before 1.1.
	if ( count( $codes ) === count( (array) $saved ) ) {
		return false;
	}
	return (bool) update_user_meta( $user_id, 'openplug_guard_backup', array_values( $codes ), $saved );
}

/**
 * Tries a code and counts the mistake, one at a time for each user: codes sent all together would be looked at
 * before the first one is counted.
 *
 * @param \WP_User $user  User.
 * @param string   $typed Code.
 * @return bool
 */
function try_code( $user, $typed ) {
	$key = code_counter( $user->ID );
	return (bool) in_turn(
		$key . '_turn',
		function () use ( $user, $typed, $key ) {
			if ( check_code( $user->ID, $typed ) ) {
				return true;
			}
			record( 'code_failed', '', $user->user_login );
			if ( 'locked' === add_failure( $key, 10, 15 ) ) {
				remember_lock( $key, '', $user->user_login );
				record( 'code_locked', '', $user->user_login );
			}
			return false;
		}
	);
}

/**
 * Name of the counter of wrong codes. It is about the user and not the address: who gets here knows the password,
 * and may have many addresses. With a new password, it starts from zero.
 *
 * @param int $user_id User ID.
 * @return string
 */
function code_counter( $user_id ) {
	return 'openplug_guard_' . md5( 'code ' . $user_id . ' ' . get_userdata( $user_id )->user_pass );
}

/**
 * Until when the codes of the app are refused. Backup codes, too long to guess, always work.
 *
 * @param int $user_id User ID.
 * @return int 0 if they are not.
 */
function code_locked( $user_id ) {
	$until = failures( code_counter( $user_id ) )['until'];
	return $until > time() ? $until : 0;
}

/**
 * After a right code, the wrong ones don't count any more. The locks of the day stay:
 * whoever caused them knows the password, and must not get new attempts each time the owner logs in.
 *
 * @param int $user_id User ID.
 */
function forgive_codes( $user_id ) {
	$key = code_counter( $user_id );
	if ( ! failures( $key )['since'] ) {
		return;
	}
	change_failures(
		$key,
		function ( $data ) {
			$data['failed'] = 0;
			$data['names']  = array();
			return $data['locks'] ? $data : null;
		}
	);
}

/**
 * What was typed as a code. Longer texts are not worth cleaning.
 *
 * @param string $field Name of the field.
 * @return string
 */
function typed_code( $field ) {
	// phpcs:ignore WordPress.Security -- Cleaned here, once the length is known. The callers check where it comes from.
	$typed = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? $_POST[ $field ] : '';
	return strlen( $typed ) > 100 ? 'x' : sanitize_text_field( wp_unslash( $typed ) );
}

/**
 * Second page of the login.
 */
function code_page() {
	$token = isset( $_COOKIE[ COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ COOKIE ] ) ) : '';
	$name  = 'openplug_guard_step_' . hash( 'sha256', $token );
	$step  = '' !== $token ? get_transient( $name ) : false;
	$user  = is_array( $step ) ? get_userdata( $step['user'] ) : false;
	if ( ! $user || ! isset( $step['pass'] ) || ! hash_equals( $step['pass'], wp_hash( $user->user_pass ) ) ) {
		step_cookie( '' );
		wp_redirect( wp_login_url() ); // phpcs:ignore WordPress.Security.SafeRedirect -- Our own, on the address of WordPress even when it is not the one of the site.
		exit;
	}

	$errors = new \WP_Error();
	// phpcs:ignore WordPress.Security.NonceVerification -- The random token in the cookie does the same job.
	if ( isset( $_POST['openplug_code'] ) ) {
		if ( try_code( $user, typed_code( 'openplug_code' ) ) ) {
			delete_transient( $name );
			forgive_codes( $user->ID );
			step_cookie( '' );
			// phpcs:ignore WordPress.Security.NonceVerification -- As above.
			trust_wanted( settings()->get( 'remember' ) && ! empty( $_POST['openplug_trust'] ) );
			wp_set_auth_cookie( $user->ID, $step['remember'] );
			wp_set_current_user( $user->ID );
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions -- As wp_signon() does.
			if ( $step['interim'] ) {
				// Login window that opens over the editor when a session expires.
				$GLOBALS['interim_login'] = 'success'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully.', 'openplug-guard' ) . '</p>' );
				echo '</div>';
				do_action( 'login_footer' ); // phpcs:ignore WordPress.NamingConventions
				echo '</body></html>';
				exit;
			}
			$to = $step['to'] ? $step['to'] : ( $user->has_cap( 'read' ) ? admin_url() : home_url() );
			wp_safe_redirect( apply_filters( 'login_redirect', $to, $step['to'], $user ) ); // phpcs:ignore WordPress.NamingConventions
			exit;
		}
		++$step['tries'];
		if ( $step['tries'] >= 5 ) {
			delete_transient( $name );
			step_cookie( '' );
			do_action( 'wp_login_failed', $user->user_login, new \WP_Error( 'openplug_code_wrong' ) ); // phpcs:ignore WordPress.NamingConventions -- Counts for the lock too.
			wp_redirect( wp_login_url() ); // phpcs:ignore WordPress.Security.SafeRedirect
			exit;
		}
		set_transient( $name, $step, 10 * MINUTE_IN_SECONDS );
		$until = code_locked( $user->ID );
		$errors->add(
			'openplug_code',
			$until
				/* translators: %s: length of time, such as 15 minutes. */
				? sprintf( __( 'Too many wrong codes for this account. Type a backup code, or try again in %s.', 'openplug-guard' ), human_time_diff( time(), $until ) )
				: __( 'This code is not right. Codes change every 30 seconds: try the one showing now.', 'openplug-guard' )
		);
	}

	if ( $step['interim'] ) {
		$GLOBALS['interim_login'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	}
	login_header( __( 'Two-step verification', 'openplug-guard' ), '', $errors );
	echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=openplug_guard', 'login_post' ) ) . '">';
	echo '<p><label for="openplug_code">' . esc_html__( 'Code from your authenticator app', 'openplug-guard' ) . '</label>';
	echo '<input type="text" name="openplug_code" id="openplug_code" class="input" size="20" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required autofocus></p>';
	echo '<p class="description" style="margin-bottom:16px">' . esc_html__( 'Without your phone, type one of your backup codes.', 'openplug-guard' ) . '</p>';
	if ( settings()->get( 'remember' ) ) {
		echo '<p class="forgetmenot" style="float:none;margin-bottom:16px"><input name="openplug_trust" type="checkbox" id="openplug_trust" value="1"> <label for="openplug_trust">' . esc_html__( 'Don’t ask again on this device for 30 days', 'openplug-guard' ) . '</label></p>';
	}
	echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Log In', 'openplug-guard' ) . '"></p>';
	echo '</form>';
	login_footer( 'openplug_code' );
	exit;
}

/**
 * Address of the page where people set it up for themselves.
 *
 * @return string
 */
function two_step_url() {
	return admin_url( 'admin.php?page=openplug-two-step' );
}

/**
 * How many backup codes a user still has.
 *
 * @param int $user_id User ID.
 * @return int
 */
function backup_left( $user_id ) {
	return count( array_filter( (array) get_user_meta( $user_id, 'openplug_guard_backup', true ) ) );
}

/**
 * Two-step verification in the profile: your own leads to its page, the one of others can be turned off.
 *
 * @param \WP_User $user User being shown.
 */
function profile_section( $user ) {
	if ( ! is_two_step() ) {
		return;
	}
	$own = get_current_user_id() === $user->ID;
	$on  = '' !== user_secret( $user->ID );
	if ( ! $own && ! $on ) {
		return;
	}
	echo '<h2 id="openplug-two-step">' . esc_html__( 'Two-step verification', 'openplug-guard' ) . '</h2><table class="form-table" role="presentation">';
	if ( $own ) {
		echo '<tr><th scope="row">' . esc_html__( 'After the password', 'openplug-guard' ) . '</th><td><p>' . ( $on ? esc_html__( 'On: a code from your phone is asked too.', 'openplug-guard' ) : esc_html__( 'Off. With it, a stolen password is not enough to get in. It takes two minutes and a phone.', 'openplug-guard' ) ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( two_step_url() ) . '">' . ( $on ? esc_html__( 'Backup codes and devices', 'openplug-guard' ) : esc_html__( 'Set it up', 'openplug-guard' ) ) . '</a></p></td></tr></table>';
		return;
	}
	wp_nonce_field( 'openplug_guard_profile_' . $user->ID, 'openplug_guard_nonce', false );
	/* translators: %s: number of codes. */
	echo '<tr><th scope="row">' . esc_html__( 'Status', 'openplug-guard' ) . '</th><td><p>' . esc_html__( 'On.', 'openplug-guard' ) . ' ' . esc_html( sprintf( _n( '%s backup code left.', '%s backup codes left.', backup_left( $user->ID ), 'openplug-guard' ), number_format_i18n( backup_left( $user->ID ) ) ) ) . '</p>';
	echo '<p><label><input type="checkbox" name="openplug_guard_forget" value="1"> ' . esc_html__( 'Ask for the code again on every device', 'openplug-guard' ) . '</label></p>';
	echo '<p><label><input type="checkbox" name="openplug_guard_off" value="1"> ' . esc_html__( 'Turn off two-step verification', 'openplug-guard' ) . '</label></p>';
	echo '<p class="description">' . esc_html__( 'For who has lost the phone and the backup codes. Make sure that it is really them who ask.', 'openplug-guard' ) . '</p></td></tr></table>';
}

/**
 * How a backup code is kept. It is tied to the secret of the user and not to the keys of wp-config.php: after an attack
 * people change those, and the codes must still open.
 *
 * @param int    $user_id User ID.
 * @param string $code    Code.
 * @return string
 */
function backup_hash( $user_id, $code ) {
	return hash_hmac( 'sha256', $code, 'backup ' . get_user_meta( $user_id, 'openplug_guard_secret', true ) );
}

/**
 * Makes backup codes. Only their hashes are stored.
 *
 * @param int $user_id User ID.
 * @return string[] The codes, to show now or never.
 */
function renew_backup_codes( $user_id ) {
	$codes = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$codes[] = bin2hex( random_bytes( 5 ) );
	}
	update_user_meta(
		$user_id,
		'openplug_guard_backup',
		array_map(
			function ( $code ) use ( $user_id ) {
				return backup_hash( $user_id, $code );
			},
			$codes
		)
	);
	return $codes;
}

/**
 * Turns it off for a user.
 *
 * @param int $user_id User ID.
 */
function turn_off( $user_id ) {
	foreach ( array( 'secret', 'backup', 'last', 'pending' ) as $key ) {
		delete_user_meta( $user_id, 'openplug_guard_' . $key );
	}
	forget_trust( $user_id );
	record( 'two_step_off', get_userdata( $user_id )->user_login );
}

/**
 * Saves the part of the profile of someone else.
 *
 * @param int $user_id User ID.
 */
function save_profile( $user_id ) {
	if ( ! isset( $_POST['openplug_guard_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['openplug_guard_nonce'] ), 'openplug_guard_profile_' . $user_id ) || ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}
	if ( ! empty( $_POST['openplug_guard_off'] ) ) {
		turn_off( $user_id );
	} elseif ( ! empty( $_POST['openplug_guard_forget'] ) ) {
		forget_trust( $user_id );
	}
}

/**
 * Turns it on, once a code of the app is right.
 *
 * @param int    $user_id User ID.
 * @param string $typed   Code.
 * @return string[] The backup codes, or empty if the code is wrong.
 */
function turn_on( $user_id, $typed ) {
	$pending = (string) get_user_meta( $user_id, 'openplug_guard_pending', true );
	$step    = '' === $pending ? 0 : matching_step( $pending, $typed );
	if ( ! $step ) {
		return array();
	}
	update_user_meta( $user_id, 'openplug_guard_secret', $pending );
	update_user_meta( $user_id, 'openplug_guard_last', $step );
	delete_user_meta( $user_id, 'openplug_guard_pending' );
	record( 'two_step_on', get_userdata( $user_id )->user_login );
	return renew_backup_codes( $user_id );
}

/**
 * Whether the site asks a user to set it up before anything else.
 *
 * @param \WP_User $user User.
 * @return bool
 */
function must_set_up( $user ) {
	return is_two_step() && array_intersect( (array) settings()->get( 'required' ), $user->roles ) && '' === user_secret( $user->ID );
}

/**
 * Leads users of the chosen roles to that page until they set it up.
 */
function require_setup() {
	global $pagenow;
	if ( wp_doing_ajax() || ! must_set_up( wp_get_current_user() ) || 'admin-post.php' === $pagenow ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the page being opened.
	if ( 'admin.php' === $pagenow && isset( $_GET['page'] ) && 'openplug-two-step' === $_GET['page'] ) {
		return;
	}
	wp_safe_redirect( two_step_url() );
	exit;
}
