<?php
/**
 * Finds the address of a visitor, also behind a proxy, without believing what anyone can write.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_init', __NAMESPACE__ . '\\learn_proxy' );

/**
 * Addresses Cloudflare connects from, as it publishes them at cloudflare.com/ips.
 */
const CLOUDFLARE = array(
	'173.245.48.0/20',
	'103.21.244.0/22',
	'103.22.200.0/22',
	'103.31.4.0/22',
	'141.101.64.0/18',
	'108.162.192.0/18',
	'190.93.240.0/20',
	'188.114.96.0/20',
	'197.234.240.0/22',
	'198.41.128.0/17',
	'162.158.0.0/15',
	'104.16.0.0/13',
	'104.24.0.0/14',
	'172.64.0.0/13',
	'131.0.72.0/22',
	'2400:cb00::/32',
	'2606:4700::/32',
	'2803:f800::/32',
	'2405:b500::/32',
	'2405:8100::/32',
	'2a06:98c0::/29',
	'2c0f:f248::/32',
);

/**
 * Addresses in one of the values the server gives us, the nearest first.
 *
 * @param string $source Name in $_SERVER.
 * @return string[]
 */
function addresses_in( $source ) {
	$found = array();
	$value = isset( $_SERVER[ $source ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $source ] ) ) : '';
	foreach ( array_slice( array_reverse( explode( ',', $value ) ), 0, 20 ) as $part ) {
		$part = preg_replace( '/^(?:\[(.+)\]|([\d.]+))(?::\d+)?$/', '$1$2', trim( $part ) ); // Some add the port.
		$part = preg_replace( '/^::ffff:(?=[\d.]+$)/i', '', $part ); // IPv4 written as IPv6: all of them would share one /64.
		if ( ! filter_var( $part, FILTER_VALIDATE_IP ) ) {
			break;
		}
		$found[] = $part;
	}
	return $found;
}

/**
 * Address of the visitor in one of those values. Each proxy adds at the end who it is talking to, so the right one
 * is the last that is not inside the network of the site. Those before it can be made up.
 *
 * @param string $source Name in $_SERVER.
 * @return string Empty if there is none.
 */
function address_in( $source ) {
	$found  = addresses_in( $source );
	$public = array_values( array_filter( $found, __NAMESPACE__ . '\\is_public' ) );
	return $public ? $public[0] : ( $found ? $found[0] : '' );
}

/**
 * Whether an address can be the one of a visitor from the internet.
 *
 * @param string $ip Address.
 * @return bool
 */
function is_public( $ip ) {
	return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/**
 * Whether an address is one Cloudflare connects from.
 *
 * @param string $ip Address.
 * @return bool
 */
function is_cloudflare( $ip ) {
	foreach ( CLOUDFLARE as $range ) {
		if ( in_range( $ip, $range ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Who is connected to the site: the visitor, or the last proxy before it. This one can't be made up.
 * A connection from inside the network of the site is the proxy of the hosting: we look through it, because
 * without its header one visitor could lock out everybody.
 *
 * @return string
 */
function connection() {
	$ip = address_in( 'REMOTE_ADDR' );
	if ( ! is_public( $ip ) ) {
		$sent = address_in( 'HTTP_X_FORWARDED_FOR' );
		$ip   = is_public( $sent ) ? $sent : $ip;
	}
	return '' !== $ip ? $ip : '0.0.0.0';
}

/**
 * Proxies through which an administrator has reached the dashboard. Whoever writes a false address
 * straight to the server does not come from there.
 *
 * @return string[] Addresses, or "cloudflare".
 */
function proxies() {
	return array_filter( (array) get_option( 'openplug_guard_proxies', array() ), 'is_string' );
}

/**
 * Notes the proxy an administrator came through, when the settings say that there is one.
 */
function learn_proxy() {
	$source = settings()->get( 'ip_source' );
	if ( 'REMOTE_ADDR' === $source || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$near = connection();
	$sent = address_in( $source );
	$name = is_cloudflare( $near ) ? 'cloudflare' : $near;
	if ( '' !== $sent && $sent !== $near && is_public( $near ) && ! in_array( $name, proxies(), true ) ) {
		update_option( 'openplug_guard_proxies', array_slice( array_merge( proxies(), array( $name ) ), -50 ) );
	}
}

/**
 * Whether the address of the visitor comes from a header that someone could have made up:
 * the settings name a proxy, and this connection is not known to be it.
 *
 * @return bool
 */
function is_unsure() {
	$source = settings()->get( 'ip_source' );
	$near   = connection();
	return 'REMOTE_ADDR' !== $source && ip() !== $near && is_public( $near ) && ! in_array( $near, proxies(), true ) && ! ( 'HTTP_CF_CONNECTING_IP' === $source && is_cloudflare( $near ) );
}

/**
 * Address of the visitor. Headers sent by a proxy count only if the user chose them, or if the
 * connection comes from Cloudflare, which writes the address of the visitor itself.
 *
 * @return string
 */
function ip() {
	$source = settings()->get( 'ip_source' );
	$near   = connection();
	$cloud  = is_cloudflare( $near );
	if ( 'HTTP_X_FORWARDED_FOR' !== $source ) {
		$sent = address_in( 'HTTP_CF_CONNECTING_IP' );
		$known = proxies();
		// Once we have seen that Cloudflare is really there, whoever comes another way does not choose an address.
		$trust = $cloud || ( 'HTTP_CF_CONNECTING_IP' === $source && ( in_array( $near, $known, true ) || ! in_array( 'cloudflare', $known, true ) ) );
		return '' !== $sent && $trust ? $sent : $near;
	}
	$sent = address_in( $source );
	return '' !== $sent ? $sent : $near;
}

/**
 * Whether the address we see is the one of a proxy, judging by the request of who opens the page.
 *
 * @return bool
 */
function seems_shared() {
	if ( ! settings()->get( 'limit' ) || 'REMOTE_ADDR' !== settings()->get( 'ip_source' ) ) {
		return false;
	}
	if ( is_cloudflare( connection() ) && '' !== address_in( 'HTTP_CF_CONNECTING_IP' ) ) {
		return false; // Told apart without any setting.
	}
	foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR' ) as $source ) {
		if ( array_diff( array_filter( addresses_in( $source ), __NAMESPACE__ . '\\is_public' ), array( ip() ) ) ) {
			return true;
		}
	}
	return false;
}
