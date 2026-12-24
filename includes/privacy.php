<?php
/**
 * Connects the activity list and the devices to the WordPress tools that export and erase personal data.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_privacy_personal_data_exporters', __NAMESPACE__ . '\\register_exporter' );
add_filter( 'wp_privacy_personal_data_erasers', __NAMESPACE__ . '\\register_eraser' );
add_action( 'admin_init', __NAMESPACE__ . '\\suggest_policy' );

/**
 * Adds the exporter.
 *
 * @param array $exporters Exporters.
 * @return array
 */
function register_exporter( $exporters ) {
	$exporters['openplug-guard'] = array(
		'exporter_friendly_name' => __( 'Activity list', 'openplug-guard' ),
		'callback'               => __NAMESPACE__ . '\\export_personal_data',
	);
	return $exporters;
}

/**
 * Adds the eraser.
 *
 * @param array $erasers Erasers.
 * @return array
 */
function register_eraser( $erasers ) {
	$erasers['openplug-guard'] = array(
		'eraser_friendly_name' => __( 'Activity list', 'openplug-guard' ),
		'callback'             => __NAMESPACE__ . '\\erase_personal_data',
	);
	return $erasers;
}

/**
 * Names a person can have in the list: the address, and the username.
 *
 * @param string $email Address.
 * @return string[] Two.
 */
function names_of( $email ) {
	$user = get_user_by( 'email', $email );
	return array( $email, $user ? $user->user_login : $email );
}

/**
 * Exports what is written about a person.
 *
 * @param string $email Address.
 * @param int    $page  Page.
 * @return array
 */
function export_personal_data( $email, $page = 1 ) {
	global $wpdb;
	list( $one, $two ) = names_of( $email );
	// phpcs:ignore WordPress.DB
	$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE username IN (%s, %s) ORDER BY id LIMIT 200 OFFSET %d', table(), $one, $two, 200 * ( max( 1, (int) $page ) - 1 ) ) );
	$events = events();
	$items  = array();
	foreach ( $rows as $row ) {
		$items[] = array(
			'group_id'    => 'openplug-guard',
			'group_label' => __( 'Activity on the site', 'openplug-guard' ),
			'item_id'     => 'openplug-guard-' . $row->id,
			'data'        => array(
				array(
					'name'  => __( 'Date', 'openplug-guard' ),
					'value' => $row->created . ' UTC',
				),
				array(
					'name'  => __( 'Event', 'openplug-guard' ),
					'value' => ( isset( $events[ $row->event ] ) ? $events[ $row->event ] : $row->event ) . ( '' === $row->detail ? '' : ': ' . $row->detail ),
				),
				array(
					'name'  => __( 'IP address', 'openplug-guard' ),
					'value' => $row->ip,
				),
			),
		);
	}
	$user = get_user_by( 'email', $email );
	foreach ( $user && 1 === (int) $page ? array_values( devices( $user->ID ) ) : array() as $number => $device ) {
		$items[] = array(
			'group_id'    => 'openplug-guard-devices',
			'group_label' => __( 'Devices used to log in', 'openplug-guard' ),
			'item_id'     => 'openplug-guard-device-' . $number,
			'data'        => array(
				array(
					'name'  => __( 'Device', 'openplug-guard' ),
					'value' => $device['name'],
				),
				array(
					'name'  => __( 'Last login', 'openplug-guard' ),
					'value' => gmdate( 'Y-m-d H:i:s', $device['last'] ) . ' UTC',
				),
			),
		);
	}
	foreach ( PASSKEYS && $user && 1 === (int) $page ? array_values( keys_of( $user->ID ) ) : array() as $number => $key ) {
		$items[] = array(
			'group_id'    => 'openplug-guard-keys',
			'group_label' => __( 'Devices that log in with a fingerprint or a face', 'openplug-guard' ),
			'item_id'     => 'openplug-guard-key-' . $number,
			'data'        => array(
				array(
					'name'  => __( 'Device', 'openplug-guard' ),
					'value' => $key['name'],
				),
				array(
					'name'  => __( 'Added', 'openplug-guard' ),
					'value' => gmdate( 'Y-m-d H:i:s', $key['added'] ) . ' UTC',
				),
			),
		);
	}
	return array(
		'data' => $items,
		'done' => count( $rows ) < 200,
	);
}

/**
 * Deletes what is written about a person. Two-step verification stays: it protects the account.
 *
 * @param string $email Address.
 * @return array
 */
function erase_personal_data( $email ) {
	global $wpdb;
	list( $one, $two ) = names_of( $email );
	$removed           = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE username IN (%s, %s) LIMIT 5000', table(), $one, $two ) ); // phpcs:ignore WordPress.DB
	$user              = get_user_by( 'email', $email );
	$gone              = $user && delete_user_meta( $user->ID, DEVICES );
	return array(
		'items_removed'  => $removed + ( $gone ? 1 : 0 ),
		'items_retained' => 0,
		'messages'       => array(),
		'done'           => $removed < 5000,
	);
}

/**
 * Suggests a text for the privacy policy.
 */
function suggest_policy() {
	$text = array();
	$days = (int) settings()->get( 'days' );
	if ( settings()->get( 'log' ) ) {
		$text[] = settings()->get( 'log_ip' ) ? __( 'To protect the site, we keep a list of logins, failed logins and important changes, with the username and the IP address.', 'openplug-guard' ) : __( 'To protect the site, we keep a list of logins, failed logins and important changes, with the username and the IP address without its last part.', 'openplug-guard' );
		if ( $days ) {
			/* translators: %s: number of days. */
			$text[] = sprintf( _n( 'It is deleted after %s day.', 'It is deleted after %s days.', $days, 'openplug-guard' ), number_format_i18n( $days ) );
		}
	}
	if ( settings()->get( 'stolen' ) ) {
		$text[] = __( 'When someone chooses a password, we ask haveibeenpwned.com whether it was stolen elsewhere. We send only the first five characters of a scrambled copy of it: nobody there can know the password, or whose it is.', 'openplug-guard' );
	}
	if ( settings()->get( 'limit' ) ) {
		$text[] = __( 'After too many wrong passwords, the IP address and the name that was tried are kept until the lock is over.', 'openplug-guard' );
	}
	if ( ( is_two_step() && settings()->get( 'remember' ) ) || in_array( 'device', (array) settings()->get( 'alerts' ), true ) ) {
		$text[] = __( 'For who works on the site, a cookie recognizes the browser at login, for a year at most. We keep the kind of browser and the date of the last login from it.', 'openplug-guard' );
	}
	if ( $text ) {
		wp_add_privacy_policy_content( 'OPGuard', '<p>' . esc_html( implode( ' ', $text ) ) . '</p>' );
	}
}
