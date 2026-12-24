<?php
/**
 * The page where people set up two-step verification for themselves, in three steps, and look after it.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', __NAMESPACE__ . '\\add_two_step_page' );

/**
 * Adds the page, without a menu item: the profile, the checkup and the messages lead to it.
 */
function add_two_step_page() {
	$hook = add_submenu_page( '', __( 'Two-step verification', 'openplug-guard' ), '', 'read', 'openplug-two-step', __NAMESPACE__ . '\\render_two_step' );
	add_action( 'load-' . $hook, __NAMESPACE__ . '\\handle_two_step' );
}

/**
 * Does what the page asks. The new backup codes are kept only for this request: they are never stored in clear.
 */
function handle_two_step() {
	$GLOBALS['title'] = __( 'Two-step verification', 'openplug-guard' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- WordPress finds none for a page out of the menu.
	nocache_headers();
	settings()->assets();
	wp_enqueue_style( 'openplug-guard', plugins_url( 'assets/admin.css', __DIR__ ), array(), VERSION );
	wp_enqueue_script( 'openplug-guard-qr', plugins_url( 'assets/qr.js', __DIR__ ), array(), VERSION, true );
	wp_enqueue_script( 'openplug-guard-two-step', plugins_url( 'assets/two-step.js', __DIR__ ), array(), VERSION, true );
	$id = get_current_user_id();
	if ( ! isset( $_POST['openplug_do'] ) ) {
		return;
	}
	check_admin_referer( 'openplug_guard_two_step' );
	$do = sanitize_key( $_POST['openplug_do'] );
	if ( 'on' === $do && is_two_step() && '' === user_secret( $id ) ) {
		$codes = turn_on( $id, typed_code( 'openplug_guard_code' ) );
		two_step_answer( $codes ? array( 'codes' => $codes, 'first' => true ) : array( 'error' => __( 'This code is not right, so nothing has changed. It changes every 30 seconds: type the one the app shows now. If it is never right, set the clock of the phone to automatic.', 'openplug-guard' ) ) );
	} elseif ( 'renew' === $do && '' !== user_secret( $id ) ) {
		two_step_answer( array( 'codes' => renew_backup_codes( $id ) ) );
	} elseif ( 'off' === $do ) {
		turn_off( $id );
		two_step_answer( array( 'done' => __( 'Two-step verification is off. The password alone is enough again.', 'openplug-guard' ) ) );
	} elseif ( 'forget' === $do ) {
		$one = isset( $_POST['device'] ) && is_string( $_POST['device'] ) ? sanitize_key( $_POST['device'] ) : '';
		if ( '' !== $one ) {
			forget_trust( $id, $one );
			two_step_answer( array( 'done' => __( 'Done. The code is asked there at the next login.', 'openplug-guard' ) ) );
		}
	} elseif ( 'key_remove' === $do && PASSKEYS ) {
		remove_key( $id, key_field( 'key' ) );
		two_step_answer( array( 'done' => __( 'Removed. That device needs the password again.', 'openplug-guard' ) ) );
	} elseif ( 'forget_all' === $do ) {
		forget_trust( $id );
		two_step_answer( array( 'done' => __( 'Done. The code is asked everywhere at the next login.', 'openplug-guard' ) ) );
	}
}

/**
 * What happened, from the handler to the page.
 *
 * @param array|null $answer To note it, or null to read.
 * @return array
 */
function two_step_answer( $answer = null ) {
	static $noted = array();
	$noted = null === $answer ? $noted : $answer;
	return $noted;
}

/**
 * Opens a form of this page.
 *
 * @param string $action What it does.
 */
function open_two_step( $action ) {
	echo '<form method="post" action="' . esc_url( two_step_url() ) . '"><input type="hidden" name="openplug_do" value="' . esc_attr( $action ) . '">';
	wp_nonce_field( 'openplug_guard_two_step' );
}

/**
 * Prints the page.
 */
function render_two_step() {
	$user   = wp_get_current_user();
	$answer = two_step_answer();
	$on     = '' !== user_secret( $user->ID );
	echo '<div class="wrap openplug openplug-guard-two-step"><header class="openplug-top"><div class="openplug-name"><div><h1>' . esc_html__( 'Two-step verification', 'openplug-guard' ) . '</h1><p class="openplug-intro">' . esc_html__( 'After your password, a code that only your phone knows. A stolen password is not enough any more.', 'openplug-guard' ) . '</p></div></div></header><hr class="wp-header-end">';
	if ( isset( $answer['error'] ) ) {
		echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $answer['error'] ) . '</p></div>';
	} elseif ( isset( $answer['done'] ) ) {
		echo '<div class="notice notice-success"><p>' . esc_html( $answer['done'] ) . '</p></div>';
	} elseif ( must_set_up( $user ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'This site asks it of everybody with your role. Set it up here to go on: it takes two minutes.', 'openplug-guard' ) . '</p></div>';
	}
	if ( ! empty( $answer['codes'] ) ) {
		render_backup_codes( $answer['codes'], ! empty( $answer['first'] ) );
	} elseif ( $on ) {
		render_two_step_on( $user );
	} elseif ( ! is_two_step() ) {
		$boss = current_user_can( 'manage_options' );
		settings()->status(
			'off',
			__( 'Two-step verification is turned off on this site', 'openplug-guard' ),
			$boss ? esc_html__( 'Turn it on, then set it up here for you.', 'openplug-guard' ) : esc_html__( 'Ask an administrator to turn it on.', 'openplug-guard' ),
			array(),
			$boss ? function () {
				echo '<a class="button button-primary" href="' . esc_url( page_url( 'settings' ) . '#openplug-group-two-step' ) . '">' . esc_html__( 'Open the setting', 'openplug-guard' ) . '</a>';
			} : null
		);
	} else {
		render_scan( $user );
	}
	if ( PASSKEYS && empty( $answer['codes'] ) && ! must_set_up( $user ) ) {
		render_keys( $user );
	}
	echo '</div>';
}

/**
 * Prints the three steps, with the one being done.
 *
 * @param int $now Number of the step, from 1.
 */
function render_steps( $now ) {
	echo '<ol class="openplug-steps">';
	foreach ( array( __( 'Scan', 'openplug-guard' ), __( 'Type the code', 'openplug-guard' ), __( 'Save the backup codes', 'openplug-guard' ) ) as $place => $name ) {
		$number = $place + 1;
		printf( '<li%s><span>%s</span>%s</li>', $number === $now ? ' aria-current="step"' : ( $number < $now ? ' class="is-done"' : '' ), $number < $now ? '&#10003;' : esc_html( number_format_i18n( $number ) ), esc_html( $name ) );
	}
	echo '</ol>';
}

/**
 * Prints the first two steps: the code to scan, and the field to prove that it worked.
 *
 * @param \WP_User $user User.
 */
function render_scan( $user ) {
	$secret = (string) get_user_meta( $user->ID, 'openplug_guard_pending', true );
	if ( '' === $secret ) {
		$secret = new_secret();
		update_user_meta( $user->ID, 'openplug_guard_pending', $secret );
	}
	$site = mb_substr( site_name(), 0, 30 );
	$uri  = 'otpauth://totp/' . rawurlencode( $site . ':' . $user->user_login ) . '?secret=' . $secret . '&issuer=' . rawurlencode( $site );
	echo '<section class="card openplug-panel openplug-setup">';
	render_steps( 1 );
	echo '<div class="openplug-step"><h2>' . esc_html__( '1. Scan this with your phone', 'openplug-guard' ) . '</h2>';
	echo '<p class="openplug-lead">' . esc_html__( 'Use an authenticator app: the Passwords app of the iPhone, Google Authenticator, or any other. In the app choose to add an account, then point the camera here.', 'openplug-guard' ) . '</p>';
	echo '<div class="openplug-guard-scan"><div data-openplug-qr="' . esc_attr( $uri ) . '" role="img" aria-label="' . esc_attr__( 'QR code. The same key is written beside it.', 'openplug-guard' ) . '"></div><div>';
	echo '<p><a class="button openplug-guard-phone" href="' . esc_url( $uri, array( 'otpauth' ) ) . '">' . esc_html__( 'I am on the phone: open the app', 'openplug-guard' ) . '</a></p>';
	echo '<p>' . esc_html__( 'You can’t scan it? Type this key in the app:', 'openplug-guard' ) . '</p>';
	settings()->copy( trim( chunk_split( $secret, 4, ' ' ) ), __( 'Copy the key', 'openplug-guard' ) );
	echo '</div></div>';
	open_two_step( 'on' );
	echo '<h2><label for="openplug_guard_code">' . esc_html__( '2. Type the six digits the app shows', 'openplug-guard' ) . '</label></h2>';
	echo '<p class="openplug-lead" id="openplug_guard_code_help">' . esc_html__( 'So we know that it works before we ask for it. Until then, nothing changes.', 'openplug-guard' ) . '</p>';
	echo '<p><input type="text" inputmode="numeric" autocomplete="one-time-code" class="openplug-guard-code" id="openplug_guard_code" name="openplug_guard_code" maxlength="12" aria-describedby="openplug_guard_code_help" required></p>';
	echo '<div class="openplug-step-buttons"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Turn it on', 'openplug-guard' ) . '</button></div></form></div></section>';
}

/**
 * Prints new backup codes, once.
 *
 * @param string[] $codes Codes.
 * @param bool     $first Whether it was just turned on.
 */
function render_backup_codes( array $codes, $first ) {
	$file = site_name() . "\n" . home_url() . "\n" . __( 'Backup codes. Each one works once, in place of the code of the phone.', 'openplug-guard' ) . "\n\n" . implode( "\n", $codes ) . "\n";
	echo '<section class="card openplug-panel openplug-setup">';
	if ( $first ) {
		render_steps( 3 );
	}
	echo '<div class="openplug-step"><h2>' . ( $first ? esc_html__( '3. Save your backup codes', 'openplug-guard' ) : esc_html__( 'Your new backup codes', 'openplug-guard' ) ) . '</h2>';
	echo '<p class="openplug-lead">' . ( $first ? esc_html__( 'Two-step verification is on. If you lose the phone, one of these lets you in.', 'openplug-guard' ) : esc_html__( 'The old ones do not work any more.', 'openplug-guard' ) ) . ' <strong>' . esc_html__( 'You see them only now.', 'openplug-guard' ) . '</strong> ' . esc_html__( 'Keep them where the phone is not.', 'openplug-guard' ) . '</p>';
	echo '<ul class="openplug-guard-codes">';
	foreach ( $codes as $code ) {
		echo '<li><code>' . esc_html( $code ) . '</code></li>';
	}
	echo '</ul><p class="openplug-guard-save hide-if-no-js"><button type="button" class="button" data-openplug-download="' . esc_attr( $file ) . '" data-openplug-name="' . esc_attr( 'backup-codes-' . wp_parse_url( home_url(), PHP_URL_HOST ) . '.txt' ) . '">' . esc_html__( 'Download', 'openplug-guard' ) . '</button> ';
	echo '<button type="button" class="button" data-openplug-copy="' . esc_attr( implode( "\n", $codes ) ) . '">' . esc_html__( 'Copy', 'openplug-guard' ) . '</button> ';
	echo '<button type="button" class="button" data-openplug-print>' . esc_html__( 'Print', 'openplug-guard' ) . '</button></p>';
	echo '<div class="openplug-step-buttons"><a class="button button-primary button-hero" href="' . esc_url( $first && current_user_can( 'manage_options' ) ? page_url() : two_step_url() ) . '">' . esc_html__( 'I have saved them', 'openplug-guard' ) . '</a></div></div></section>';
}

/**
 * Prints how it is, when it is on: the codes left and the devices.
 *
 * @param \WP_User $user User.
 */
function render_two_step_on( $user ) {
	$left    = backup_left( $user->ID );
	$devices = array_reverse( devices( $user->ID ), true );
	$here    = this_device( $user->ID );
	$trusted = array_filter(
		array_keys( $devices ),
		function ( $hash ) use ( $user ) {
			return trusted_until( $user->ID, $hash );
		}
	);
	settings()->status(
		$left > 2 ? 'good' : 'warning',
		$left > 2 ? __( 'Your account asks for a code too', 'openplug-guard' ) : __( 'You have few backup codes left', 'openplug-guard' ),
		$left > 2 ? esc_html__( 'At each login you type the code of your app, or a backup code.', 'openplug-guard' ) : esc_html__( 'Without the phone and without these codes you could not get in. Make new ones, and save them.', 'openplug-guard' ),
		array(
			__( 'Backup codes left', 'openplug-guard' )          => number_format_i18n( $left ),
			__( 'Devices that don’t need a code', 'openplug-guard' ) => number_format_i18n( count( $trusted ) ),
		),
		function () use ( $left ) {
			open_two_step( 'renew' );
			echo '<button type="submit" class="button' . ( $left > 2 ? '' : ' button-primary' ) . '" data-openplug-confirm="' . esc_attr__( 'Make ten new backup codes? The old ones stop working.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'Make new codes', 'openplug-guard' ) . '">' . esc_html__( 'Make new backup codes', 'openplug-guard' ) . '</button></form>';
		}
	);
	settings()->open_panel( __( 'Your devices', 'openplug-guard' ), settings()->get( 'remember' ) ? __( 'At login you can choose not to be asked for the code again on a device for 30 days. Changing the password, or “Log out everywhere” in your profile, ends it.', 'openplug-guard' ) : __( 'This site asks for the code at every login.', 'openplug-guard' ) );
	echo '<ul class="openplug-guard-devices">';
	foreach ( $devices as $hash => $device ) {
		$until = trusted_until( $user->ID, $hash );
		echo '<li><div><strong>' . esc_html( $device['name'] ) . '</strong>' . ( $here === $hash ? ' <span class="openplug-tag">' . esc_html__( 'This one', 'openplug-guard' ) . '</span>' : '' );
		/* translators: %s: date. */
		echo '<p>' . esc_html( sprintf( __( 'Last login: %s.', 'openplug-guard' ), wp_date( get_option( 'date_format' ), $device['last'] ) ) ) . ' ' . esc_html( $until ? sprintf( __( 'No code until %s.', 'openplug-guard' ), wp_date( get_option( 'date_format' ), $until ) ) : __( 'It asks for the code.', 'openplug-guard' ) ) . '</p></div>'; // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Above.
		if ( $until ) {
			open_two_step( 'forget' );
			/* translators: %s: device, such as Chrome on Mac. */
			echo '<input type="hidden" name="device" value="' . esc_attr( $hash ) . '"><button type="submit" class="button" aria-label="' . esc_attr( sprintf( __( 'Ask for the code again on %s', 'openplug-guard' ), $device['name'] ) ) . '">' . esc_html__( 'Ask again', 'openplug-guard' ) . '</button></form>';
		}
		echo '</li>';
	}
	if ( ! $devices ) {
		echo '<li><p>' . esc_html__( 'None yet. The ones you choose at login will be here.', 'openplug-guard' ) . '</p></li>';
	}
	echo '</ul>';
	if ( count( $trusted ) > 1 ) {
		echo '<div class="openplug-body">';
		open_two_step( 'forget_all' );
		echo '<button type="submit" class="button">' . esc_html__( 'Ask again on all of them', 'openplug-guard' ) . '</button></form></div>';
	}
	settings()->close_panel();
	settings()->open_panel( __( 'Turn it off', 'openplug-guard' ), __( 'The password alone will be enough again.', 'openplug-guard' ), true );
	echo '<div class="openplug-body">';
	open_two_step( 'off' );
	echo '<button type="submit" class="button" data-openplug-confirm="' . esc_attr__( 'Turn off two-step verification? Who knows your password will be able to get in. The backup codes stop working.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'Turn it off', 'openplug-guard' ) . '">' . esc_html__( 'Turn off two-step verification', 'openplug-guard' ) . '</button></form></div>';
	settings()->close_panel( true );
}
