<?php
/**
 * The files as wordpress.org published them: their sums, what is different, and how to put one back.
 *
 * Nothing that comes from there is used before its sum is checked, and what is replaced is kept for 30 days.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Asks wordpress.org for something. It gets our name and version, not the address of the site.
 *
 * @param string $url     Address.
 * @param int    $timeout Seconds.
 * @return array{0:int,1:string} Code, or 0 when there was no answer, and body.
 */
function ask_wordpress_org( $url, $timeout = 10 ) {
	$answer = wp_remote_get(
		$url,
		array(
			'timeout'             => $timeout,
			'user-agent'          => our_name(),
			'limit_response_size' => 30 * MB_IN_BYTES,
		)
	);
	return array( (int) wp_remote_retrieve_response_code( $answer ), (string) wp_remote_retrieve_body( $answer ) );
}

/**
 * The files of WordPress, of a plugin or of a theme, with their sums.
 *
 * @param array $area One of areas().
 * @return string[]|string File => MD5, more than one with spaces between. Or unknown when there is no list, silent when there was no answer.
 */
function fetch_sums( array $area ) {
	if ( 'core' === $area['kind'] ) {
		$sums = core_sums( $area['version'] );
		return $sums ? $sums : 'silent';
	}
	if ( ! preg_match( '/^[\w.+-]{1,60}$/D', $area['version'] ) ) {
		return 'unknown';
	}
	if ( 'theme' === $area['kind'] ) {
		return fetch_theme_sums( $area );
	}
	list( $code, $body ) = ask_wordpress_org( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $area['slug'] ) . '/' . rawurlencode( $area['version'] ) . '.json' );
	if ( 200 !== $code ) {
		return 404 === $code ? 'unknown' : 'silent';
	}
	$data = json_decode( $body, true );
	if ( ! isset( $data['files'] ) || ! is_array( $data['files'] ) || ! $data['files'] ) {
		return 'unknown';
	}
	$sums = array();
	foreach ( $data['files'] as $file => $file_sums ) {
		$right = array_filter(
			isset( $file_sums['md5'] ) ? (array) $file_sums['md5'] : array(),
			function ( $sum ) {
				return is_string( $sum ) && preg_match( '/^[0-9a-f]{32}$/D', $sum );
			}
		);
		if ( $right && is_plain_name( (string) $file ) ) {
			$sums[ $file ] = implode( ' ', $right );
		}
	}
	return $sums ? $sums : 'unknown';
}

/**
 * The files WordPress is published with, its themes included.
 *
 * @param string $version Version of WordPress.
 * @return string[] File => MD5. Empty when there was no answer.
 */
function core_sums( $version ) {
	require_once ABSPATH . 'wp-admin/includes/update.php';
	add_filter( 'http_headers_useragent', __NAMESPACE__ . '\\our_name' );
	$sums = get_core_checksums( $version, isset( $GLOBALS['wp_local_package'] ) ? $GLOBALS['wp_local_package'] : 'en_US' );
	if ( ! is_array( $sums ) ) {
		$sums = get_core_checksums( $version, 'en_US' );
	}
	remove_filter( 'http_headers_useragent', __NAMESPACE__ . '\\our_name' );
	return is_array( $sums ) && count( $sums ) > 99 ? array_filter( $sums, 'is_string' ) : array();
}

/**
 * Whether a file of a theme is the one that comes with WordPress. The same version of a theme can have small
 * differences between the package of WordPress and its own.
 *
 * @param array  $area One of areas().
 * @param string $file Name, from the folder of the theme.
 * @param string $sum  MD5 of the one that is here.
 * @return bool
 */
function came_with_wordpress( array $area, $file, $sum ) {
	static $sums = null;
	if ( 'theme' !== $area['kind'] ) {
		return false;
	}
	$sums = null === $sums ? core_sums( get_bloginfo( 'version' ) ) : $sums; // Asked only when a theme has something different.
	$name = 'wp-content/themes/' . $area['slug'] . '/' . $file;
	return isset( $sums[ $name ] ) && $sums[ $name ] === $sum;
}

/**
 * Whether a name stays inside its folder.
 *
 * @param string $file Name.
 * @return bool
 */
function is_plain_name( $file ) {
	return '' !== $file && 0 === validate_file( $file ) && '/' !== $file[0] && false === strpos( $file, '\\' );
}

/**
 * The files of a theme. There is no list of them: we make it from the package.
 *
 * @param array $area One of areas().
 * @return string[]|string As fetch_sums().
 */
function fetch_theme_sums( array $area ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return 'unknown';
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	list( $code, $body ) = ask_wordpress_org( 'https://downloads.wordpress.org/theme/' . rawurlencode( $area['slug'] ) . '.' . rawurlencode( $area['version'] ) . '.zip', 20 );
	if ( 200 !== $code ) {
		return 404 === $code ? 'unknown' : 'silent';
	}
	$temp = wp_tempnam( 'openplug-guard' );
	$zip  = new \ZipArchive();
	$sums = array();
	if ( $temp && strlen( $body ) === file_put_contents( $temp, $body ) && true === $zip->open( $temp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A temporary file, never run.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
			$about = $zip->statIndex( $i );
			$file  = is_array( $about ) ? (string) substr( (string) strstr( $about['name'], '/' ), 1 ) : '';
			if ( ! is_plain_name( $file ) || '/' === substr( $file, -1 ) || $about['size'] > 20 * MB_IN_BYTES ) {
				continue;
			}
			$content = $zip->getFromIndex( $i );
			if ( is_string( $content ) ) {
				$sums[ $file ] = md5( $content );
			}
		}
		$zip->close();
	}
	$temp && wp_delete_file( $temp );
	return $sums ? $sums : 'silent';
}

/**
 * The files of the last result, each with what we know about it.
 *
 * @return array[] Code => name, kind (changed, missing, extra), right, area.
 */
function found_files() {
	$last  = last_files();
	$found = array();
	foreach ( $last ? array( 'changed', 'missing', 'extra' ) : array() as $kind ) {
		foreach ( $last[ $kind ] as $name ) {
			$found[ file_code( $name ) ] = array(
				'name'  => $name,
				'kind'  => $kind,
				'right' => isset( $last['right'][ $name ] ) ? $last['right'][ $name ] : '',
				'area'  => $last['areas'][ $last['in'][ $name ] ],
			);
		}
	}
	return $found;
}

/**
 * One of them, from the short code its links carry. Only what is there can be opened or changed.
 *
 * @param string $code Code, see file_code().
 * @return array|null
 */
function find_file( $code ) {
	$found = found_files();
	return isset( $found[ $code ] ) ? $found[ $code ] : null;
}

/**
 * Short code of a file.
 *
 * @param string $name Name.
 * @return string
 */
function file_code( $name ) {
	return md5( $name );
}

/**
 * Whether who is here can put back files of a kind. WordPress says no by itself where files must not be changed.
 *
 * @param array $file As find_file().
 * @return bool
 */
function can_repair( array $file ) {
	$powers = array(
		'core'   => 'update_core',
		'plugin' => 'update_plugins',
		'theme'  => 'update_themes',
	);
	return 'extra' !== $file['kind'] && '' !== $file['right'] && isset( $powers[ $file['area']['kind'] ] ) && current_user_can( $powers[ $file['area']['kind'] ] );
}

/**
 * Whether who is here can read files of the server. In a network, only who runs it.
 *
 * @return bool
 */
function can_see_files() {
	return is_keeper() && current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
}

/**
 * A file as it was published. Asks for that one only.
 *
 * @param array $file As find_file().
 * @return string|null Null when it did not come, or is not the right one.
 */
function original_of( array $file ) {
	$area = $file['area'];
	$name = (string) substr( $file['name'], strlen( short_name( trailingslashit( $area['folder'] ) ) ) );
	$path = implode( '/', array_map( 'rawurlencode', explode( '/', $name ) ) );
	$slug = rawurlencode( $area['slug'] );
	$tag  = rawurlencode( $area['version'] );
	$from = array(
		'core'   => array( 'https://core.svn.wordpress.org/tags/' . $tag . '/' ),
		'plugin' => array( 'https://plugins.svn.wordpress.org/' . $slug . '/tags/' . $tag . '/', 'https://plugins.svn.wordpress.org/' . $slug . '/trunk/' ),
		'theme'  => array( 'https://themes.svn.wordpress.org/' . $slug . '/' . $tag . '/' ),
	);
	foreach ( '' !== $file['right'] && isset( $from[ $area['kind'] ] ) ? $from[ $area['kind'] ] : array() as $address ) {
		list( $code, $body ) = ask_wordpress_org( $address . $path );
		if ( 200 === $code && in_array( md5( $body ), explode( ' ', $file['right'] ), true ) ) {
			return $body;
		}
	}
	return null;
}

/**
 * Puts a file back as it was published.
 *
 * @param array $file As find_file().
 * @return true|\WP_Error
 */
function repair_file( array $file ) {
	$path = full_path( $file['name'] );
	if ( ! can_repair( $file ) ) {
		return new \WP_Error( 'openplug', __( 'Files can’t be changed from here: ask who looks after the site.', 'openplug-guard' ) );
	}
	if ( is_link( $path ) || is_dir( $path ) ) {
		return new \WP_Error( 'openplug', __( 'It is not a plain file, but a link to another place. Look at it with the file manager of your hosting.', 'openplug-guard' ) );
	}
	$original = original_of( $file );
	if ( null === $original ) {
		return new \WP_Error( 'openplug', __( 'wordpress.org did not send the right file, so nothing was changed. Try again later, or install the same version again.', 'openplug-guard' ) );
	}
	if ( is_file( $path ) && ! put_aside( $file['name'], $path, md5( $original ) ) ) {
		return new \WP_Error( 'openplug', __( 'The file that is there now is too big to keep a copy of it, so nothing was changed. Install the same version again.', 'openplug-guard' ) );
	}
	if ( ! write_file( $path, $original ) ) {
		drop_aside( file_code( $file['name'] ) );
		return new \WP_Error( 'openplug', __( 'Your hosting does not let WordPress write this file, so nothing was changed. Install the same version again, or use the file manager of your hosting.', 'openplug-guard' ) );
	}
	forget_file( $file['name'] );
	record( 'file_repaired', $file['name'] );
	$aside = (array) get_option( 'openplug_guard_aside', array() );
	$code  = file_code( $file['name'] );
	History::way( isset( $aside[ $code ] ) ? 'openplug-guard/undo-repair' : '', array( 'file' => $code ), array(), array( 'file-' . $code => $file['name'] ) );
	return true;
}

/**
 * Writes a file in one go: whoever opens the site in that moment finds the old one or the new one, never half of it.
 *
 * @param string $path    Path.
 * @param string $content Content.
 * @return bool
 */
function write_file( $path, $content ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Only where PHP can write by itself. What matters is checked after.
	clearstatcache( true, $path );
	$mode = is_file( $path ) ? fileperms( $path ) & 0777 : ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
	if ( ! wp_mkdir_p( dirname( $path ) ) ) {
		return false;
	}
	$temp = $path . '.openplug-' . strtolower( wp_generate_password( 8, false ) );
	if ( @file_put_contents( $temp, $content ) === strlen( $content ) ) {
		@chmod( $temp, $mode );
		@rename( $temp, $path );
	} elseif ( is_file( $path ) && is_writable( $path ) ) {
		@file_put_contents( $path, $content, LOCK_EX );
	}
	is_file( $temp ) && wp_delete_file( $temp );
	// phpcs:enable
	clearstatcache( true, $path );
	if ( function_exists( 'wp_opcache_invalidate' ) ) {
		wp_opcache_invalidate( $path, true );
	}
	return is_file( $path ) && md5_file( $path ) === md5( $content );
}

/**
 * Keeps the file that is about to be replaced, in the database: on the disk it could still be run.
 *
 * @param string $name  Name.
 * @param string $path  Path.
 * @param string $right MD5 of the one that takes its place.
 * @return bool
 */
function put_aside( $name, $path, $right ) {
	if ( filesize( $path ) > 2 * MB_IN_BYTES ) {
		return false;
	}
	$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
	if ( ! is_string( $content ) ) {
		return false;
	}
	$code  = file_code( $name );
	$small = function_exists( 'gzcompress' );
	$aside = (array) get_option( 'openplug_guard_aside', array() );
	while ( count( $aside ) >= 100 ) {
		$first = (string) array_key_first( $aside );
		drop_aside( $first );
		unset( $aside[ $first ] );
	}
	unset( $aside[ $code ] );
	$aside[ $code ] = array(
		'name'  => $name,
		'time'  => time(),
		'right' => $right,
		'sum'   => md5( $content ),
		'small' => $small,
	);
	delete_option( 'openplug_guard_aside_' . $code );
	if ( ! add_option( 'openplug_guard_aside_' . $code, base64_encode( $small ? gzcompress( $content ) : $content ), '', false ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- To keep any byte in the database.
		return false;
	}
	update_option( 'openplug_guard_aside', $aside, false );
	return true;
}

/**
 * Forgets a file that was kept.
 *
 * @param string $code Its code.
 */
function drop_aside( $code ) {
	$aside = (array) get_option( 'openplug_guard_aside', array() );
	unset( $aside[ $code ] );
	update_option( 'openplug_guard_aside', $aside, false );
	delete_option( 'openplug_guard_aside_' . $code );
}

/**
 * Takes a repair back: the file is again as it was before.
 *
 * @param string $code Its code.
 * @return true|\WP_Error
 */
function undo_repair( $code ) {
	$aside = (array) get_option( 'openplug_guard_aside', array() );
	$file  = isset( $aside[ $code ] ) ? $aside[ $code ] : null;
	$kept  = $file ? base64_decode( (string) get_option( 'openplug_guard_aside_' . $code ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- See put_aside().
	$kept  = is_string( $kept ) && $file['small'] ? gzuncompress( $kept ) : $kept;
	if ( ! is_string( $kept ) || md5( $kept ) !== $file['sum'] ) {
		return new \WP_Error( 'openplug', __( 'The old version is not here any more, so nothing was changed.', 'openplug-guard' ) );
	}
	$path = full_path( $file['name'] );
	if ( is_link( $path ) || ! is_file( $path ) || ! in_array( md5_file( $path ), explode( ' ', $file['right'] ), true ) ) {
		return new \WP_Error( 'openplug', __( 'This file has changed again since then, perhaps with an update. Nothing was done.', 'openplug-guard' ) );
	}
	if ( ! write_file( $path, $kept ) ) {
		return new \WP_Error( 'openplug', __( 'Your hosting does not let WordPress write this file, so nothing was changed.', 'openplug-guard' ) );
	}
	drop_aside( $code );
	record( 'file_undone', $file['name'] );
	History::settle( 'file-' . $code );
	return true;
}

/**
 * Takes a file that is right again out of the last result.
 *
 * @param string $name Name.
 */
function forget_file( $name ) {
	$saved = get_option( 'openplug_guard_files' );
	foreach ( isset( $saved['areas'] ) ? array_keys( $saved['areas'] ) : array() as $id ) {
		unset( $saved['areas'][ $id ]['changed'][ $name ], $saved['areas'][ $id ]['missing'][ $name ] );
	}
	if ( isset( $saved['areas'] ) ) {
		update_option( 'openplug_guard_files', $saved, false );
	}
}

/**
 * Puts back as many files as there is time for.
 *
 * @return array{done:int,left:int,error:string}
 */
function repair_files() {
	$until  = microtime( true ) + 20;
	$result = array(
		'done'  => 0,
		'left'  => 0,
		'error' => '',
	);
	foreach ( array_filter( found_files(), __NAMESPACE__ . '\\can_repair' ) as $file ) {
		if ( microtime( true ) > $until || '' !== $result['error'] ) {
			++$result['left'];
			continue;
		}
		$state = repair_file( $file );
		if ( is_wp_error( $state ) ) {
			$result['error'] = $state->get_error_message();
			++$result['left'];
		} else {
			++$result['done'];
		}
	}
	return $result;
}
