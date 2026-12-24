<?php
/**
 * The first steps: where to write, whether to ask about the plugins, a phone for the login.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the first steps. See Settings::render_setup().
 *
 * @return array
 */
function setup_steps() {
	$steps = array(
		'tell'  => array(
			'short'  => __( 'Your address', 'openplug-guard' ),
			'title'  => __( 'Where can we write to you when something matters?', 'openplug-guard' ),
			'text'   => esc_html__( 'Only for three things: a new administrator, a login of an administrator from a new device, files that changed. Never for a failed login.', 'openplug-guard' ),
			'render' => __NAMESPACE__ . '\\render_tell',
			'save'   => __NAMESPACE__ . '\\save_tell',
			'button' => __( 'Send me a test message', 'openplug-guard' ),
			'skip'   => __( 'Not now', 'openplug-guard' ),
		),
		'holes' => array(
			'short'  => __( 'Your plugins', 'openplug-guard' ),
			'title'  => __( 'Shall we check your plugins for known holes?', 'openplug-guard' ),
			'text'   => esc_html__( 'Old plugins are a main way in. To know which ones have a hole, the site has to ask outside. This is all that would leave:', 'openplug-guard' ),
			'before' => __NAMESPACE__ . '\\render_sent_trial',
			'render' => __NAMESPACE__ . '\\render_what_is_sent',
			'save'   => __NAMESPACE__ . '\\save_holes',
			'button' => __( 'Yes, ask about my plugins', 'openplug-guard' ),
			'skip'   => __( 'No, thanks', 'openplug-guard' ),
		),
		'phone' => array(
			'short'  => __( 'Your phone', 'openplug-guard' ),
			'title'  => __( 'The protection that counts most: your phone', 'openplug-guard' ),
			'text'   => esc_html__( 'After the password, the site asks for a code that only your phone knows. A stolen password is not enough any more. It takes two minutes, and on your own computer you can be asked only every 30 days.', 'openplug-guard' ),
			'save'   => __NAMESPACE__ . '\\save_phone',
			'button' => __( 'Set it up now', 'openplug-guard' ),
			'skip'   => __( 'Later', 'openplug-guard' ),
		),
	);
	if ( ! is_keeper() ) {
		unset( $steps['holes'] );
	}
	return $steps;
}

/**
 * Prints the address to write to.
 */
function render_tell() {
	echo '<p><label for="openplug-guard-email"><strong>' . esc_html__( 'Your email address', 'openplug-guard' ) . '</strong></label><br><input type="email" class="regular-text" id="openplug-guard-email" name="email" autocomplete="email" value="' . esc_attr( Suite::address() ) . '" required></p>';
	echo '<p class="description">' . esc_html__( 'All the OpenPlugWP plugins on this site write here.', 'openplug-guard' ) . '</p>';
	echo '<p><label><input type="checkbox" name="weekly" value="1"' . checked( (bool) Suite::options()['weekly'], true, false ) . '> ' . esc_html__( 'Every Monday, also a short summary of the week', 'openplug-guard' ) . '</label></p>';
	echo '<p class="description">' . esc_html( __( 'The files are checked once a week.', 'openplug-guard' ) . ' ' . what_check_sends() ) . '</p>';
}

/**
 * First step: keeps the address, and tries it.
 *
 * @return array|\WP_Error
 */
function save_tell() {
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by handle_setup().
	$email  = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	$weekly = empty( $_POST['weekly'] ) ? 0 : 1;
	// phpcs:enable
	if ( ! is_email( $email ) ) {
		return new \WP_Error( 'email', __( 'This is not an email address. It looks like name@example.com.', 'openplug-guard' ) );
	}
	if ( ! within( 'proofs', 10, HOUR_IN_SECONDS ) ) {
		return new \WP_Error( 'email', __( 'Many messages left already. Wait an hour, or go on with “Not now”.', 'openplug-guard' ) );
	}
	update_option(
		Suite::OPTION,
		array(
			'email'  => get_option( 'admin_email' ) === $email ? '' : $email,
			'weekly' => $weekly,
		) + (array) get_option( Suite::OPTION, array() )
	);
	Suite::plan();
	if ( ! prove_post() ) {
		return new \WP_Error( 'email', __( 'WordPress could not send the message, so alerts would not reach you. Go on with “Not now”: the checkup reminds you when email works.', 'openplug-guard' ) );
	}
	return array( 'alerts' => array_keys( alert_names() ) );
}

/**
 * Says that a message left, on the next step.
 */
function render_sent_trial() {
	if ( settings()->get( 'alerts' ) && ! is_proven() && ! post()['failed'] ) {
		/* translators: %s: email address. */
		echo '<div class="openplug-found"><span class="openplug-mood"></span><p>' . esc_html( sprintf( __( 'We wrote to %s. When it arrives, press the button in the message: so we know that alerts reach you.', 'openplug-guard' ), post()['to'] ) ) . '</p></div>';
	}
}

/**
 * Second step: a yes. Asks at once.
 *
 * @return array
 */
function save_holes() {
	settings()->update( array( 'holes' => 1 ) );
	ask_holes();
	return array( 'holes' => 1 );
}

/**
 * Third step: leads to the page of two-step verification. The first steps are over.
 *
 * @return array
 */
function save_phone() {
	if ( '' !== user_secret( get_current_user_id() ) ) {
		return array();
	}
	settings()->update(
		array(
			'_setup'   => 'done',
			'_draft'   => array(),
			'two_step' => 1,
		)
	);
	wp_safe_redirect( two_step_url() );
	exit;
}
