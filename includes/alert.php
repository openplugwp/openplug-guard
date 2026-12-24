<?php
/**
 * Writes to the owner, only about what can't wait. The rest goes in the summary of the week.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'user_register', __NAMESPACE__ . '\\look_at_user' );
add_action( 'set_user_role', __NAMESPACE__ . '\\look_at_user' );
add_action( 'add_user_role', __NAMESPACE__ . '\\look_at_user' );
add_action( 'remove_user_role', __NAMESPACE__ . '\\look_at_user' );
add_action( 'deleted_user', __NAMESPACE__ . '\\look_at_user' );
add_action( 'granted_super_admin', __NAMESPACE__ . '\\look_at_user' );
add_action( 'shutdown', __NAMESPACE__ . '\\check_users' );
add_action( 'openplug_guard_daily', __NAMESPACE__ . '\\check_administrators' );
add_action( 'add_option_openplug_guard', __NAMESPACE__ . '\\prove_after_save', 10, 0 );
add_action( 'update_option_openplug_guard', __NAMESPACE__ . '\\prove_after_save', 10, 0 );
add_action( 'admin_post_openplug_guard_arrived', __NAMESPACE__ . '\\handle_arrived' );
add_action( 'admin_post_nopriv_openplug_guard_arrived', 'auth_redirect' ); // Log in first, then back here.
add_filter( 'openplug_weekly', __NAMESPACE__ . '\\weekly' );

/**
 * Name of the site, as plain text.
 *
 * @return string
 */
function site_name() {
	$name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
}

/**
 * Sends a message to one person, with the look of those of the suite.
 *
 * @param string $to      Address.
 * @param string $subject Subject.
 * @param string $html    Text, already escaped.
 * @param string $url     Where the button leads.
 * @param string $button  Text of the button.
 * @return bool
 */
function write_to( $to, $subject, $html, $url, $button ) {
	$body = '<div style="max-width:560px;margin:0 auto;padding:24px;font:16px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;color:#1e1e1e"><h1 style="margin:0 0 12px;font-size:20px;line-height:1.3">' . esc_html( $subject ) . '</h1>' . $html
		. '<p style="margin:24px 0"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:10px 18px;border-radius:4px;background:#1e1e1e;color:#fff;text-decoration:none">' . esc_html( $button ) . '</a></p>'
		. '<p style="margin-top:32px;font-size:13px;color:#646970">' . esc_html( home_url() ) . '</p></div>';
	return wp_mail( $to, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/**
 * What we know about the messages: whether they arrive.
 *
 * @return array{to:string,key:string,asked:int,arrived:string,failed:int}
 */
function post() {
	return array_merge(
		array(
			'to'      => '',
			'key'     => '',
			'asked'   => 0,
			'arrived' => '',
			'failed'  => 0,
		),
		(array) get_option( 'openplug_guard_post', array() )
	);
}

/**
 * Changes what we know about the messages.
 *
 * @param array $values New values.
 */
function update_post( array $values ) {
	update_option( 'openplug_guard_post', array_merge( post(), $values ), false );
}

/**
 * Sends an alert, if the owner asked for this kind. Each kind has its own limit for a day,
 * so that nobody can fill the mailbox, nor hide one kind behind many of another.
 *
 * @param string   $kind    admin, device or files.
 * @param string   $subject What happened.
 * @param string[] $text    Paragraphs, plain text.
 * @param string   $url     Where the button leads.
 * @param string   $button  Text of the button.
 */
function alert( $kind, $subject, array $text, $url, $button ) {
	if ( ! in_array( $kind, (array) settings()->get( 'alerts' ), true ) ) {
		return;
	}
	$left = within( 'alert ' . $kind, 10 );
	if ( ! $left ) {
		return;
	}
	if ( 1 === $left ) {
		$text[] = __( 'Many messages like this one left today. The next ones are only in the activity list, until tomorrow.', 'openplug-guard' );
	}
	$text = array_map( 'esc_html', $text );
	$sent = Suite::tell( site_name() . ': ' . $subject, '<p>' . implode( '</p><p>', $text ) . '</p>', $url, $button );
	if ( ! $sent || post()['failed'] ) {
		update_post( array( 'failed' => $sent ? 0 : time() ) );
	}
}

/**
 * Writes to the owner with a button to press: only so we know that our messages arrive.
 *
 * @return bool Whether the message left.
 */
function prove_post() {
	$to    = Suite::address();
	$token = wp_generate_password( 43, false );
	update_post(
		array(
			'to'     => $to,
			'key'    => hash( 'sha256', $token ),
			'asked'  => time(),
			'failed' => 0,
		)
	);
	$html = '<p>' . esc_html__( 'From now on this address gets a message when something important happens on the site: a new administrator, a login of an administrator from a new device, or files that changed.', 'openplug-guard' ) . '</p><p>' . esc_html__( 'Press the button, so we know that the messages arrive.', 'openplug-guard' ) . '</p>';
	/* translators: %s: name of the site. */
	$sent = Suite::tell( sprintf( __( '%s: do our messages arrive?', 'openplug-guard' ), site_name() ), $html, admin_url( 'admin-post.php?action=openplug_guard_arrived&key=' . $token ), __( 'Yes, it arrived', 'openplug-guard' ) );
	if ( ! $sent ) {
		update_post( array( 'failed' => time() ) );
	}
	return $sent;
}

/**
 * Whether our messages were seen to arrive at the address in use.
 *
 * @return bool
 */
function is_proven() {
	$post = post();
	return '' !== $post['arrived'] && Suite::address() === $post['arrived'] && ! $post['failed'];
}

/**
 * When alerts are turned on, in any way, sends the message with the button.
 */
function prove_after_save() {
	if ( ! settings()->get( 'alerts' ) ) {
		return;
	}
	if ( ! is_proven() && ( post()['to'] !== Suite::address() || post()['asked'] < time() - DAY_IN_SECONDS ) ) {
		prove_post();
	}
	// Who turns them on is not a stranger here.
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) && ! this_device( get_current_user_id() ) ) {
		remember_device( get_current_user_id() );
	}
}

/**
 * The button of the message was pressed.
 */
function handle_arrived() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Log in as an administrator, then press the button in the message again.', 'openplug-guard' ), '', array( 'response' => 403 ) );
	}
	$key  = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- The key came by email, and works once.
	$post = post();
	if ( '' !== $key && '' !== $post['key'] && hash_equals( $post['key'], hash( 'sha256', $key ) ) ) {
		update_post(
			array(
				'key'     => '',
				'arrived' => $post['to'],
				'failed'  => 0,
			)
		);
		/* translators: %s: email address. */
		settings()->finish( '', sprintf( __( 'Good: our messages arrive at %s.', 'openplug-guard' ), $post['to'] ) );
	}
	if ( is_proven() ) {
		settings()->finish( '', __( 'We know already: the messages arrive.', 'openplug-guard' ) );
	}
	settings()->finish( '', __( 'This is the button of an older message. Press the one in the last message, or send a new one from here.', 'openplug-guard' ), 'warning' );
}

/**
 * Users whose role changed in this request.
 *
 * @param mixed $id User ID to note, null to read them.
 * @return int[]
 */
function look_at_user( $id = null ) {
	static $seen = array();
	if ( is_numeric( $id ) ) {
		$seen[ (int) $id ] = (int) $id;
	}
	return $seen;
}

/**
 * At the end of a request, sees whether one of them became an administrator.
 */
function check_users() {
	$ids   = look_at_user();
	$known = $ids ? get_option( 'openplug_guard_administrators' ) : null;
	if ( ! is_array( $known ) ) {
		return;
	}
	$now = $known;
	$new = array();
	foreach ( $ids as $id ) {
		$user = get_userdata( $id );
		if ( $user && is_boss( $user ) ) {
			if ( ! in_array( $id, $known, true ) ) {
				$new[] = $user;
				$now[] = $id;
			}
		} else {
			$now = array_values( array_diff( $now, array( $id ) ) );
		}
	}
	if ( $now !== $known ) {
		update_option( 'openplug_guard_administrators', $now, false );
	}
	tell_administrators( $new );
}

/**
 * IDs of who runs the site now.
 *
 * @return int[]
 */
function administrators() {
	$roles = array();
	foreach ( wp_roles()->roles as $name => $role ) {
		if ( ! empty( $role['capabilities']['manage_options'] ) ) {
			$roles[] = $name;
		}
	}
	return $roles ? array_map(
		'intval',
		get_users(
			array(
				'role__in' => $roles,
				'fields'   => 'ID',
				'orderby'  => 'ID',
			)
		)
	) : array();
}

/**
 * Writes down the administrators there are, the first time. Only the next ones are new.
 */
function know_administrators() {
	if ( ! is_array( get_option( 'openplug_guard_administrators' ) ) ) {
		update_option( 'openplug_guard_administrators', administrators(), false );
	}
}

/**
 * Once a day looks at the whole list: who is written straight in the database goes through no function of WordPress.
 */
function check_administrators() {
	$known = get_option( 'openplug_guard_administrators' );
	if ( ! is_array( $known ) ) {
		know_administrators();
		return;
	}
	$now = administrators();
	$new = array_diff( $now, $known );
	if ( $now !== $known ) {
		update_option( 'openplug_guard_administrators', array_values( $now ), false );
	}
	tell_administrators( array_filter( array_map( 'get_userdata', $new ) ) );
}

/**
 * Says who became an administrator.
 *
 * @param \WP_User[] $users Users.
 */
function tell_administrators( array $users ) {
	if ( ! $users ) {
		return;
	}
	$who   = wp_get_current_user();
	$names = array();
	foreach ( $users as $user ) {
		$names[] = $user->user_login . ' (' . $user->user_email . ')';
		record( 'admin_new', $user->user_login );
	}
	$first = reset( $users );
	/* translators: %s: username and email address. */
	$text = array( sprintf( _n( 'New administrator: %s. Administrators can change everything on the site.', 'New administrators: %s. Administrators can change everything on the site.', count( $names ), 'openplug-guard' ), implode( ', ', array_slice( $names, 0, 20 ) ) ) );
	if ( $who->exists() ) {
		/* translators: 1: username, 2: IP address. */
		$text[] = sprintf( __( 'Made by %1$s, from %2$s.', 'openplug-guard' ), $who->user_login, written_ip() );
	} else {
		$text[] = __( 'Nobody who was logged in did it: a plugin, or a program, wrote it. That is rarely normal.', 'openplug-guard' );
	}
	$text[] = __( 'If you expected this, there is nothing to do. If not, delete this user, then change your own password.', 'openplug-guard' );
	/* translators: %s: username. */
	alert( 'admin', 1 === count( $users ) ? sprintf( __( '%s is now an administrator', 'openplug-guard' ), $first->user_login ) : __( 'New administrators', 'openplug-guard' ), $text, admin_url( 'users.php?role=administrator' ), __( 'See the administrators', 'openplug-guard' ) );
}

/**
 * How many events of each kind there were lately.
 *
 * @param int $days Days.
 * @return int[] Event => number.
 */
function counts( $days = 7 ) {
	global $wpdb;
	if ( ! settings()->get( 'log' ) || ! get_option( 'openplug_guard_db' ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB
	return array_map( 'intval', wp_list_pluck( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT event, COUNT(*) AS total FROM %i WHERE created > %s GROUP BY event', table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ), 'total', 'event' ) );
}

/**
 * Adds a few lines to the summary of the week: what is wrong first, then what happened.
 *
 * @param array $parts Parts.
 * @return array
 */
function weekly( $parts ) {
	$lines = array();
	foreach ( problems() as $problem ) {
		$lines[] = $problem['title'] . '. ' . $problem['text'];
	}
	$counts = counts();
	$say    = function ( $event, $one, $many ) use ( $counts, &$lines ) {
		$number = isset( $counts[ $event ] ) ? $counts[ $event ] : 0;
		if ( $number ) {
			$lines[] = sprintf( 1 === $number ? $one : $many, number_format_i18n( $number ) );
		}
	};
	/* translators: %s: number. */
	$say( 'login_failed', __( '%s login failed.', 'openplug-guard' ), __( '%s logins failed.', 'openplug-guard' ) );
	/* translators: %s: number. */
	$say( 'locked', __( '%s address was locked out for a while.', 'openplug-guard' ), __( '%s times an address was locked out for a while.', 'openplug-guard' ) );
	/* translators: %s: number. */
	$say( 'admin_new', __( '%s new administrator.', 'openplug-guard' ), __( '%s new administrators.', 'openplug-guard' ) );
	/* translators: %s: number. */
	$say( 'device_new', __( 'An administrator logged in from %s new device.', 'openplug-guard' ), __( 'Administrators logged in from %s new devices.', 'openplug-guard' ) );
	/* translators: %s: number. */
	$say( 'user_added', __( '%s new user.', 'openplug-guard' ), __( '%s new users.', 'openplug-guard' ) );
	/* translators: %s: number. */
	$say( 'plugin_activated', __( '%s plugin was turned on.', 'openplug-guard' ), __( '%s plugins were turned on.', 'openplug-guard' ) );
	if ( $lines ) {
		$parts['openplug-guard'] = array(
			'name'       => __( 'Security', 'openplug-guard' ),
			'url'        => page_url(),
			'capability' => 'manage_options',
			'lines'      => $lines,
		);
	}
	return $parts;
}
