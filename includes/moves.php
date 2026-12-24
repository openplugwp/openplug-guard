<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins that protect the login.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	return Move::same(
		array(
			'Wordfence' => array( 'wordfence/wordfence.php' ),
			'Solid Security' => array( 'better-wp-security/better-wp-security.php' ),
			'All-In-One Security' => array( 'all-in-one-wp-security-and-firewall/wp-security.php' ),
			'Limit Login Attempts Reloaded' => array( 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' ),
			'Loginizer' => array( 'loginizer/loginizer.php' ),
			'WPS Hide Login' => array( 'wps-hide-login/wps-hide-login.php' ),
			'Sucuri Security' => array( 'sucuri-scanner/sucuri.php' ),
		),
		__( 'It may do more, such as a firewall in front of the site, or a login page at another address. Look at what you use before turning it off. Who has a code on the phone sets it up again here.', 'openplug-guard' )
	);
}
