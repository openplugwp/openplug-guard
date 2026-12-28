<?php
/**
 * Plugin Name:       OPGuard
 * Description:       Says how well your site is protected and what to turn on: login limits, two-step verification, alerts, known holes, changed files.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-guard
 * Update URI:        https://openplugwp.com/plugins/openplug-guard/
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';
const TABLE   = '1.0.0-2'; // Of the tables: it changes only when they do.

/**
 * Logging in with a fingerprint or a face. Written, and closed: it must not become true before someone independent
 * has reviewed includes/passkeys.php. While it is false that file is not even loaded.
 */
const PASSKEYS = false;

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/address.php';
require_once __DIR__ . '/includes/log.php';
require_once __DIR__ . '/includes/attempts.php';
require_once __DIR__ . '/includes/locked.php';
require_once __DIR__ . '/includes/totp.php';
require_once __DIR__ . '/includes/two-step.php';
require_once __DIR__ . '/includes/devices.php';
if ( PASSKEYS ) {
	require_once __DIR__ . '/includes/passkeys.php';
}
require_once __DIR__ . '/includes/sessions.php';
require_once __DIR__ . '/includes/blocked.php';
require_once __DIR__ . '/includes/stolen.php';
require_once __DIR__ . '/includes/harden.php';
require_once __DIR__ . '/includes/alert.php';
require_once __DIR__ . '/includes/files.php';
require_once __DIR__ . '/includes/originals.php';
require_once __DIR__ . '/includes/holes.php';
require_once __DIR__ . '/includes/checkup.php';
require_once __DIR__ . '/includes/privacy.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/two-step-page.php';
	require_once __DIR__ . '/includes/files-page.php';
	require_once __DIR__ . '/includes/setup.php';
	require_once __DIR__ . '/includes/sentences.php';
	require_once __DIR__ . '/includes/guide.php';
	require_once __DIR__ . '/includes/admin.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Way back in for people who lock themselves out: define( 'OPENPLUG_GUARD_OFF', true ) in wp-config.php.
 * Nothing is refused any more, and the pages stay, to put right what was wrong.
 *
 * @return bool
 */
function is_off() {
	return defined( 'OPENPLUG_GUARD_OFF' ) && OPENPLUG_GUARD_OFF;
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_guard',
			array(
				'limit'     => 1,
				'attempts'  => 5,
				'minutes'   => 15,
				'allow'     => array(),
				'block'     => array(),
				'ip_source' => 'REMOTE_ADDR',
				'two_step'  => 1,
				'required'  => array(),
				'remember'  => 1,
				'alerts'    => array(),
				'holes'     => 0,
				'stolen'    => 0,
				'harden'    => array( 'hints', 'users', 'editor', 'version' ),
				'headers'   => array( 'nosniff', 'frame', 'referrer' ),
				'log'       => 1,
				'log_ip'    => 1,
				'days'      => 30,
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

/**
 * Address of our page, also where the dashboard is not loaded, as in an email.
 *
 * @param string $tab Tab, or empty for the first one.
 * @return string
 */
function page_url( $tab = '' ) {
	return admin_url( 'admin.php?page=openplug-guard' . ( '' === $tab ? '' : '&tab=' . $tab ) );
}

register_activation_hook(
	__FILE__,
	function () {
		if ( false === get_option( 'openplug_guard_db' ) ) {
			settings()->begin(); // Only where the plugin was never on.
		}
		install();
	}
);
register_deactivation_hook(
	__FILE__,
	function ( $network ) {
		foreach ( $network && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $site ) {
			$site && switch_to_blog( $site );
			foreach ( array( 'openplug_guard_daily', 'openplug_guard_ask', 'openplug_guard_look', 'openplug_guard_check' ) as $job ) {
				wp_clear_scheduled_hook( $job );
			}
			$site && restore_current_blog();
		}
	}
);
