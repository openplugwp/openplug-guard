<?php
/**
 * Codes that change every 30 seconds (RFC 6238), as authenticator apps make them.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * New secret: 160 bits, written with the letters authenticator apps accept.
 *
 * @return string
 */
function new_secret() {
	$secret = '';
	foreach ( str_split( random_bytes( 32 ) ) as $byte ) {
		$secret .= ALPHABET[ ord( $byte ) & 31 ];
	}
	return $secret;
}

/**
 * Bytes of a secret.
 *
 * @param string $secret Secret in base 32.
 * @return string
 */
function secret_bytes( $secret ) {
	$bits = '';
	foreach ( str_split( $secret ) as $letter ) {
		$bits .= str_pad( decbin( (int) strpos( ALPHABET, $letter ) ), 5, '0', STR_PAD_LEFT );
	}
	$bytes = '';
	foreach ( str_split( $bits, 8 ) as $group ) {
		$bytes .= 8 === strlen( $group ) ? chr( bindec( $group ) ) : '';
	}
	return $bytes;
}

/**
 * Code for one 30-second step.
 *
 * @param string $secret Secret in base 32.
 * @param int    $step   Unix time divided by 30.
 * @return string Six digits.
 */
function code( $secret, $step ) {
	$hash   = hash_hmac( 'sha1', pack( 'J', $step ), secret_bytes( $secret ), true );
	$offset = ord( $hash[19] ) & 15;
	$number = unpack( 'N', substr( $hash, $offset, 4 ) )[1] & 0x7fffffff;
	return str_pad( (string) ( $number % 1000000 ), 6, '0', STR_PAD_LEFT );
}

/**
 * Step that matches a code, allowing for clocks half a minute apart.
 *
 * @param string $secret Secret in base 32.
 * @param string $typed  Code typed by the user.
 * @param int    $after  Last step already used: a code works once.
 * @return int 0 if the code is wrong.
 */
function matching_step( $secret, $typed, $after = 0 ) {
	$typed = preg_replace( '/\D/', '', $typed );
	$now   = intdiv( time(), 30 );
	foreach ( array( $now, $now - 1, $now + 1 ) as $step ) {
		if ( $step > $after && hash_equals( code( $secret, $step ), $typed ) ) {
			return $step;
		}
	}
	return 0;
}
