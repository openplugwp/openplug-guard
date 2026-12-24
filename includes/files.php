<?php
/**
 * Compares the files of WordPress, plugins and themes with the ones wordpress.org published, and looks for programs
 * among the uploads. When asked, and every week if the owner wants. In short steps, that go on if the page is closed.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const CHECK_JOB  = 'openplug_guard_job';
const CHECK_SUMS = 'openplug_guard_sums';

add_action( 'openplug_guard_daily', __NAMESPACE__ . '\\check_files_weekly' );
add_action( 'openplug_guard_check', __NAMESPACE__ . '\\go_on_checking' );

/**
 * Whether this site looks after the files and the plugins: in a network, only the main one.
 *
 * @return bool
 */
function is_keeper() {
	return ! is_multisite() || is_main_site();
}

/**
 * Takes over the result of versions before 1.1, which was kept for a week.
 */
function keep_last_check() {
	$old = get_transient( 'openplug_guard_check' );
	if ( is_array( $old ) && isset( $old['version'], $old['time'] ) && ! get_option( 'openplug_guard_files' ) ) {
		update_option( 'openplug_guard_files', $old, false );
	}
	delete_transient( 'openplug_guard_check' );
}

/**
 * Folders whose names we shorten, the inner ones first. They can be outside the one of WordPress.
 *
 * @return string[] Mark => folder.
 */
function roots() {
	$inside = trailingslashit( wp_normalize_path( ABSPATH ) );
	$roots  = array( '' => $inside );
	foreach ( array( ':plugins/' => WP_PLUGIN_DIR, ':content/' => WP_CONTENT_DIR ) as $mark => $folder ) {
		$folder = trailingslashit( wp_normalize_path( $folder ) );
		if ( 0 !== strpos( $folder, $inside ) ) {
			$roots = array( $mark => $folder ) + $roots;
		}
	}
	return $roots;
}

/**
 * Name of a file, from the folder of WordPress.
 *
 * @param string $path Path.
 * @return string
 */
function short_name( $path ) {
	$path = wp_normalize_path( $path );
	foreach ( roots() as $mark => $root ) {
		if ( 0 === strpos( $path, $root ) ) {
			return $mark . substr( $path, strlen( $root ) );
		}
	}
	// The same folder can have two names, when a link leads to it: a visit and the command line may not use the same one.
	$real = real_place( $path ) . ( '/' === substr( $path, -1 ) ? '/' : '' );
	foreach ( roots() as $mark => $root ) {
		$root = trailingslashit( real_place( $root ) );
		if ( 0 === strpos( $real, $root ) ) {
			return $mark . substr( $real, strlen( $root ) );
		}
	}
	return $path;
}

/**
 * Where a file or a folder really is, also when it is not there any more: then its nearest folder says it.
 *
 * @param string $path Path.
 * @return string
 */
function real_place( $path ) {
	$rest = '';
	$from = untrailingslashit( wp_normalize_path( $path ) );
	while ( false === realpath( $from ) && dirname( $from ) !== $from ) {
		$rest = '/' . basename( $from ) . $rest;
		$from = dirname( $from );
	}
	$real = realpath( $from );
	return false === $real ? $path : untrailingslashit( wp_normalize_path( $real ) ) . $rest;
}

/**
 * Where a file is, from its short name. The names come from our own results, never from a request.
 *
 * @param string $name Name.
 * @return string
 */
function full_path( $name ) {
	foreach ( array_filter( roots(), 'strlen', ARRAY_FILTER_USE_KEY ) as $mark => $root ) {
		if ( 0 === strpos( $name, $mark ) ) {
			return $root . substr( $name, strlen( $mark ) );
		}
	}
	return preg_match( '#^(?:/|[a-z]:/)#i', $name ) ? $name : ABSPATH . $name;
}

/**
 * Whether the server could run a file, or take orders from it.
 *
 * @param string $file Name.
 * @return bool
 */
function can_run( $file ) {
	return (bool) preg_match( '/(?:\.(?:ph(?:p\d*|tml?|ps|ar|t)|cgi|pl|py|sh|so|asp|aspx|jsp)|(?:^|\/)(?:\.user|php)\.ini)$/iD', $file );
}

/**
 * What a known file looks like. If it changes later, it is news again. Files that can't run, such as
 * a list of errors that grows, are known by name.
 *
 * @param string $file Name.
 * @param string $kind changed, missing or extra.
 * @return string
 */
function file_mark( $file, $kind ) {
	if ( 'missing' === $kind ) {
		return 'missing';
	}
	if ( 'extra' === $kind && ! can_run( $file ) && ! preg_match( '/\.(?:js|html?|htaccess|ini)$/iD', $file ) ) {
		return 'name';
	}
	return is_file( full_path( $file ) ) ? (string) md5_file( full_path( $file ) ) : '';
}

/**
 * What there is to compare: WordPress, and the plugins and the themes that seem to come from wordpress.org.
 * The others are named, because who reads the result must know what was not seen.
 *
 * @return array{areas:array[],not:string[]} areas: ID => kind, name, version, slug, folder, only.
 */
function areas() {
	$plugins = plugins();
	$areas   = array(
		'core' => array(
			'kind'    => 'core',
			'name'    => 'WordPress',
			'version' => get_bloginfo( 'version' ),
			'slug'    => '',
			'folder'  => untrailingslashit( ABSPATH ),
			'only'    => '',
		),
	);
	foreach ( $plugins['ask'] as $file => $plugin ) {
		$alone = '.' === dirname( $file );

		$areas[ 'plugin ' . $file ] = array(
			'kind'    => 'plugin',
			'name'    => $plugin['name'],
			'version' => $plugin['version'],
			'slug'    => $plugin['slug'],
			'folder'  => $alone ? WP_PLUGIN_DIR : WP_PLUGIN_DIR . '/' . dirname( $file ),
			'only'    => $alone ? $file : '',
		);
	}
	$not     = $plugins['not'];
	$updates = get_site_transient( 'update_themes' );
	foreach ( wp_get_themes( array( 'errors' => null ) ) as $slug => $theme ) { // Also those that don't work, such as one without its parent.
		if ( $theme->errors() && in_array( 'theme_no_stylesheet', $theme->errors()->get_error_codes(), true ) ) {
			continue; // Only a folder: see beside().
		}
		$own   = trim( (string) $theme->get( 'UpdateURI' ) );
		$known = isset( $updates->response[ $slug ] ) || isset( $updates->no_update[ $slug ] );
		if ( ! $known || '' !== $own || ! preg_match( '/^[a-z0-9][a-z0-9._-]{0,150}$/iD', $slug ) ) {
			$not[] = $theme->get( 'Name' );
			continue;
		}
		$areas[ 'theme ' . $slug ] = array(
			'kind'    => 'theme',
			'name'    => $theme->get( 'Name' ),
			'version' => (string) $theme->get( 'Version' ),
			'slug'    => $slug,
			'folder'  => $theme->get_stylesheet_directory(),
			'only'    => '',
		);
	}
	$uploads = wp_get_upload_dir();
	if ( empty( $uploads['error'] ) && is_dir( $uploads['basedir'] ) ) {
		$areas['uploads'] = array(
			'kind'    => 'uploads',
			'name'    => __( 'Uploads', 'openplug-guard' ),
			'version' => '',
			'slug'    => '',
			'folder'  => $uploads['basedir'],
			'only'    => '',
		);
	}
	foreach ( array_merge( get_mu_plugins(), get_dropins() ) as $file => $data ) {
		$not[] = is_array( $data ) && ! empty( $data['Name'] ) ? $data['Name'] : $file;
	}
	foreach ( array_filter( (array) glob( WPMU_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) ) as $folder ) {
		$not[] = 'mu-plugins/' . basename( $folder );
	}
	$areas += beside();
	return array(
		'areas' => $areas,
		'not'   => array_values( array_unique( $not ) ),
	);
}

/**
 * What is beside the plugins and the themes and is none of them: WordPress never shows it, so a program can hide there.
 *
 * @return array[] As areas(), with the folders to look in, and the files that are known.
 */
function beside() {
	$first  = function ( $names ) {
		return array_map(
			function ( $name ) {
				return explode( '/', (string) $name )[0];
			},
			array_keys( (array) $names )
		);
	};
	$themes = array_filter(
		(array) search_theme_directories(),
		function ( $theme ) {
			return is_file( $theme['theme_root'] . '/' . $theme['theme_file'] );
		}
	);
	$places = array(
		'plugins' => array( __( 'Beside the plugins', 'openplug-guard' ), WP_PLUGIN_DIR, $first( get_plugins() ) ),
		'themes'  => array( __( 'Beside the themes', 'openplug-guard' ), get_theme_root(), $first( $themes ) ),
		'content' => array( 'wp-content', WP_CONTENT_DIR, array_merge( array_keys( get_dropins() ), array( 'wp-cache-config.php' ) ) ), // The last one is the settings of a cache.
	);
	$areas  = array();
	foreach ( $places as $id => list( $name, $folder, $known ) ) {
		$look = array( '.' );
		foreach ( 'content' !== $id && is_readable( $folder ) ? array_diff( scandir( $folder ), array( '.', '..' ), $known ) : array() as $inside ) {
			if ( is_dir( $folder . '/' . $inside ) ) {
				$look[] = $inside;
			}
		}
		$areas[ 'beside ' . $id ] = array(
			'kind'    => 'beside',
			'name'    => $name,
			'version' => '',
			'slug'    => '',
			'folder'  => untrailingslashit( $folder ),
			'only'    => '',
			'look'    => $look,
			'known'   => $known,
		);
	}
	return $areas;
}

/**
 * Whether what was compared is still there, at the same version.
 *
 * @param string $id   Which one.
 * @param array  $area What was written about it.
 * @return bool
 */
function is_current( $id, array $area ) {
	if ( 'plugin' === $area['kind'] ) {
		$plugins = get_plugins();
		$file    = substr( $id, strlen( 'plugin ' ) );
		return isset( $plugins[ $file ] ) && $plugins[ $file ]['Version'] === $area['version'];
	}
	if ( 'theme' === $area['kind'] ) {
		$theme = wp_get_theme( substr( $id, strlen( 'theme ' ) ) );
		return $theme->exists() && (string) $theme->get( 'Version' ) === $area['version'];
	}
	return in_array( $area['kind'], array( 'uploads', 'beside' ), true ) || get_bloginfo( 'version' ) === $area['version'];
}

/**
 * Result of the last check, without the files the owner knows. Null when there is none for this version of WordPress.
 *
 * @return array|null changed, missing, extra (names); right (name => what it should be, as MD5), in (name => area);
 *                    areas; stale, other, unknown, silent, not (names of what was not compared); time, version.
 */
function last_files() {
	$saved = get_option( 'openplug_guard_files' );
	if ( ! is_array( $saved ) || ! isset( $saved['version'], $saved['time'] ) || get_bloginfo( 'version' ) !== $saved['version'] ) {
		return null; // After an update, it says nothing any more.
	}
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! isset( $saved['areas'] ) ) { // As versions before this one wrote it.
		$old = array_fill_keys( array( 'changed', 'missing' ), array() );
		foreach ( array_keys( $old ) as $kind ) {
			$old[ $kind ] = array_fill_keys( isset( $saved[ $kind ] ) ? (array) $saved[ $kind ] : array(), '' );
		}
		$saved['areas'] = array(
			'core' => $old + array(
				'kind'    => 'core',
				'name'    => 'WordPress',
				'version' => $saved['version'],
				'slug'    => '',
				'folder'  => ABSPATH,
				'state'   => 'seen',
				'time'    => $saved['time'],
				'extra'   => isset( $saved['extra'] ) ? (array) $saved['extra'] : array(),
			),
		);
	}
	$known  = (array) get_option( 'openplug_guard_known', array() );
	$result = array(
		'version' => $saved['version'],
		'time'    => $saved['time'],
		'areas'   => array(),
		'not'     => isset( $saved['not'] ) ? $saved['not'] : array(),
	) + array_fill_keys( array( 'changed', 'missing', 'extra', 'right', 'in', 'stale', 'other', 'unknown', 'silent' ), array() );
	foreach ( $saved['areas'] as $id => $area ) {
		if ( ! is_current( $id, $area ) ) {
			$result['stale'][] = $area['name'];
			continue;
		}
		if ( 'seen' !== $area['state'] ) {
			$result[ $area['state'] ][] = $area['name'];
			continue;
		}
		foreach ( array( 'changed', 'missing', 'extra' ) as $kind ) {
			$names = 'extra' === $kind ? $area[ $kind ] : array_map( 'strval', array_keys( $area[ $kind ] ) );
			foreach ( $names as $name ) {
				if ( isset( $known[ $name ] ) && file_mark( $name, $kind ) === $known[ $name ] ) {
					continue;
				}
				$result[ $kind ][]      = $name;
				$result['in'][ $name ]  = $id;
				if ( 'extra' !== $kind && '' !== $area[ $kind ][ $name ] ) {
					$result['right'][ $name ] = $area[ $kind ][ $name ];
				}
			}
		}
		unset( $area['changed'], $area['missing'], $area['extra'] );
		$result['areas'][ $id ] = $area;
	}
	return $result;
}

/**
 * How many files need a look.
 *
 * @param array $result Result.
 * @return int
 */
function files_wrong( array $result ) {
	return count( $result['changed'] ) + count( $result['missing'] ) + count( $result['extra'] );
}

/**
 * The name we give to other servers. WordPress would add the address of the site.
 *
 * @return string
 */
function our_name() {
	return 'OPGuard/' . VERSION;
}

/**
 * An option as it is now in the database, and not as this request found it at the start.
 *
 * @param string $name Name.
 * @return mixed
 */
function fresh_option( $name ) {
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return get_option( $name );
}

/**
 * What the check asks outside, in one sentence. Written wherever it can be started.
 *
 * @return string
 */
function what_check_sends() {
	return __( 'The site asks wordpress.org for the lists of the right files, with the version and the language of WordPress, and the names and versions of the plugins and themes that come from there.', 'openplug-guard' );
}

/**
 * The check being done, if there is one.
 *
 * @param bool $fresh Whether to read it again from the database.
 * @return array|null
 */
function check_job( $fresh = false ) {
	$job = $fresh ? fresh_option( CHECK_JOB ) : get_option( CHECK_JOB );
	return is_array( $job ) && isset( $job['id'], $job['queue'] ) ? $job : null;
}

/**
 * Starts a check, if there is none going on.
 *
 * @param bool $quiet Whether nobody is looking: then what it finds is told by email.
 */
function start_check( $quiet = false ) {
	if ( check_job() ) {
		plan_check( 5 );
		return;
	}
	$all = areas();
	update_option(
		CHECK_JOB,
		array(
			'id'    => wp_generate_password( 12, false ),
			'quiet' => $quiet,
			'queue' => $all['areas'],
			'total' => count( $all['areas'] ),
			'not'   => $all['not'],
			'now'   => '',
			'area'  => array(),
			'done'  => array(),
			'tries' => 0,
		),
		false
	);
	plan_check( $quiet ? 1 : 30 ); // With the page open, the page does the work.
}

/**
 * Asks WordPress to go on by itself.
 *
 * @param int $seconds In how long.
 */
function plan_check( $seconds ) {
	if ( ! wp_next_scheduled( 'openplug_guard_check' ) ) {
		wp_schedule_single_event( time() + $seconds, 'openplug_guard_check' );
	}
}

/**
 * Stops the check. The result of the one before stays.
 */
function stop_check() {
	delete_option( CHECK_JOB );
	delete_option( CHECK_SUMS );
	wp_clear_scheduled_hook( 'openplug_guard_check' );
}

/**
 * Goes on in the background.
 */
function go_on_checking() {
	if ( 'more' === run_check( 20 ) ) {
		plan_check( 10 );
	}
}

/**
 * Does a part of the check.
 *
 * @param int $seconds For how long.
 * @return string more, done, or empty when there is nothing to do.
 */
function run_check( $seconds ) {
	global $wpdb;
	$quiet  = false;
	$answer = in_turn(
		'openplug_guard_job_' . md5( DB_NAME . $wpdb->prefix ),
		function () use ( $seconds, &$quiet ) {
			$job = check_job( true );
			if ( ! $job ) {
				return '';
			}
			$quiet = $job['quiet'];
			$until = microtime( true ) + $seconds;
			if ( $job['tries'] > 3 && $job['now'] ) { // Something in it stops the server each time.
				end_area( $job, 'silent' );
			}
			++$job['tries'];
			update_option( CHECK_JOB, $job, false );
			while ( microtime( true ) < $until ) {
				if ( '' === $job['now'] ) {
					if ( ! $job['queue'] ) {
						if ( ! still_wanted( $job ) ) {
							return '';
						}
						update_option(
							'openplug_guard_files',
							array(
								'version' => get_bloginfo( 'version' ),
								'time'    => time(),
								'areas'   => $job['done'],
								'not'     => $job['not'],
							),
							false
						);
						stop_check();
						return 'done';
					}
					$job['now']  = (string) array_key_first( $job['queue'] );
					$job['area'] = array_shift( $job['queue'] ) + array(
						'stage'   => 'sums',
						'place'   => 0,
						'count'   => 0,
						'folders' => array(),
						'changed' => array(),
						'missing' => array(),
						'extra'   => array(),
						'more'    => 0,
					);
				}
				$state = check_some( $job['area'], $until );
				if ( '' !== $state ) {
					end_area( $job, $state );
				}
			}
			$job['tries'] = 0;
			if ( ! still_wanted( $job ) ) {
				return '';
			}
			update_option( CHECK_JOB, $job, false );
			return 'more';
		}
	);
	if ( 'done' === $answer ) {
		tell_files( $quiet ); // Out of the turn: old databases keep one at a time.
	}
	return false === $answer ? 'more' : (string) $answer;
}

/**
 * Whether nobody has stopped the check in the meantime.
 *
 * @param array $job The one being done.
 * @return bool
 */
function still_wanted( array $job ) {
	$now = check_job( true );
	return $now && $now['id'] === $job['id'];
}

/**
 * Writes down how one part ended. When wordpress.org did not answer, what we knew about the same version stays.
 *
 * @param array  $job   Check, changed.
 * @param string $state seen, other (not the version of wordpress.org), unknown (no list there) or silent (no answer).
 */
function end_area( array &$job, $state ) {
	$area = $job['area'];
	$id   = $job['now'];
	$bad  = count( $area['changed'] ) + count( $area['missing'] );
	if ( 'seen' === $state && 'plugin' === $area['kind'] && $area['count'] > 9 && $bad > $area['count'] / 2 ) {
		$state = 'other'; // Such as the paid version, with the same name.
	}
	$saved = get_option( 'openplug_guard_files' );
	if ( 'silent' === $state && isset( $saved['areas'][ $id ] ) && $saved['areas'][ $id ]['version'] === $area['version'] ) {
		$job['done'][ $id ] = $saved['areas'][ $id ];
	} else {
		$area['state'] = $state;
		$area['time']  = time();
		if ( 'seen' !== $state ) {
			$area['changed'] = array();
			$area['missing'] = array();
			$area['extra']   = array();
		}
		unset( $area['stage'], $area['place'], $area['folders'], $area['only'], $area['look'], $area['known'] );
		$job['done'][ $id ] = $area;
	}
	$job['now']   = '';
	$job['area']  = array();
	$job['tries'] = 0;
	delete_option( CHECK_SUMS );
}

/**
 * Goes on with one part, until it is over or the time is.
 *
 * @param array $area  Part, changed.
 * @param float $until When to stop.
 * @return string How it ended, or empty to go on later.
 */
function check_some( array &$area, $until ) {
	static $sums = array(), $of = '';
	if ( 'sums' === $area['stage'] ) {
		$list = in_array( $area['kind'], array( 'uploads', 'beside' ), true ) ? array() : fetch_sums( $area );
		if ( ! is_array( $list ) ) {
			return $list;
		}
		if ( '' !== $area['only'] ) {
			$list = array_intersect_key( $list, array( $area['only'] => 1 ) );
		}
		update_option( CHECK_SUMS, $list, false );
		$area['stage']   = 'files';
		$area['count']   = count( $list );
		$area['folders'] = 'core' === $area['kind'] ? array( 'wp-admin', 'wp-includes', '.' ) : ( '' === $area['only'] ? array( '' ) : array() );
		$area['folders'] = isset( $area['look'] ) ? $area['look'] : $area['folders'];
		$sums            = $list;
		$of              = $area['folder'] . $area['slug'];
	}
	if ( $of !== $area['folder'] . $area['slug'] ) {
		$sums = (array) fresh_option( CHECK_SUMS );
		$of   = $area['folder'] . $area['slug'];
	}
	if ( 'files' === $area['stage'] ) {
		foreach ( array_slice( $sums, $area['place'], null, true ) as $file => $sum ) {
			if ( microtime( true ) > $until ) {
				return '';
			}
			++$area['place'];
			$file = (string) $file;
			if ( is_minor( $area['kind'], $file ) ) {
				continue;
			}
			$path = $area['folder'] . '/' . $file;
			if ( ! is_file( $path ) ) {
				if ( 'core' !== $area['kind'] || ! in_array( $file, array( 'readme.html', 'license.txt', 'wp-config-sample.php' ), true ) ) { // Many people delete these on purpose.
					note_file( $area, 'missing', $path, $sum );
				}
			} else {
				$here = (string) md5_file( $path );
				if ( ! in_array( $here, explode( ' ', $sum ), true ) && ! came_with_wordpress( $area, $file, $here ) ) {
					note_file( $area, 'changed', $path, $sum );
				}
			}
		}
		$area['stage'] = 'folders';
	}
	while ( $area['folders'] ) {
		if ( microtime( true ) > $until ) {
			return '';
		}
		look_in_folder( $area, array_pop( $area['folders'] ), $sums );
	}
	return 'seen';
}

/**
 * Whether a file of the list says nothing: texts to read, that some correct after publishing, and what is not of WordPress itself.
 *
 * @param string $kind Kind of area.
 * @param string $file Name.
 * @return bool
 */
function is_minor( $kind, $file ) {
	return 'core' === $kind ? 0 === strpos( $file, 'wp-content/' ) : (bool) preg_match( '/\.(?:txt|md)$/iD', $file );
}

/**
 * Writes a file down: 300 for each part, then only how many.
 *
 * @param array  $area Part, changed.
 * @param string $kind changed, missing or extra.
 * @param string $path Path.
 * @param string $sum  What it should be.
 */
function note_file( array &$area, $kind, $path, $sum = '' ) {
	if ( count( $area[ $kind ] ) >= 300 ) {
		++$area['more'];
	} elseif ( 'extra' === $kind ) {
		$area['extra'][] = short_name( $path );
	} else {
		$area[ $kind ][ short_name( $path ) ] = $sum;
	}
}

/**
 * Looks for files that nobody published, in one folder. In the folders of WordPress, any file. Elsewhere only those
 * that the server could run: plugins write lists, pictures and copies among theirs.
 *
 * @param array  $area   Part, changed: the folders inside this one are added.
 * @param string $folder Folder, from the one of the part. "." is the first one, without the others.
 * @param array  $sums   Files that were published.
 */
function look_in_folder( array &$area, $folder, array $sums ) {
	$top   = '.' === $folder;
	$from  = $top || '' === $folder ? '' : $folder . '/';
	$place = $area['folder'] . '/' . $from;
	$names = is_readable( $place ) ? scandir( $place ) : array(); // One that can't be read is skipped, or it would stop the whole check.
	foreach ( array_diff( $names ? $names : array(), array( '.', '..' ) ) as $name ) {
		$file = $from . $name;
		$path = $place . $name;
		if ( is_dir( $path ) ) {
			if ( ! $top && ! is_link( $path ) ) {
				$area['folders'][] = $file;
			}
			continue;
		}
		if ( isset( $sums[ $file ] ) || ( $top && in_array( $name, isset( $area['known'] ) ? $area['known'] : array( 'wp-config.php' ), true ) ) ) {
			continue;
		}
		if ( 'core' === $area['kind'] && ! $top ) {
			note_file( $area, 'extra', $path );
		} elseif ( $top ? preg_match( '/\.php$/iD', $name ) : ( can_run( $file ) || ( 'uploads' === $area['kind'] && '.htaccess' === strtolower( $name ) && lets_run( $path ) ) ) ) {
			if ( ! is_silent( $path, $name ) ) {
				note_file( $area, 'extra', $path );
			}
		}
	}
}

/**
 * Whether a file with rules for the server makes it run what it should not.
 *
 * @param string $path Path.
 * @return bool
 */
function lets_run( $path ) {
	$rules = (string) file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
	return (bool) preg_match( '/^\s*(?:AddHandler\s+(?!cgi-script)|SetHandler\s+(?!none|default-handler)|AddType\s+\S*(?:php|httpd)|php_value\s+auto_)/im', $rules );
}

/**
 * Whether it is one of the empty files that plugins put to hide what is in a folder: nothing in it but one comment.
 *
 * @param string $path Path.
 * @param string $name Name.
 * @return bool
 */
function is_silent( $path, $name ) {
	if ( 'index.php' !== $name || ! is_file( $path ) || filesize( $path ) > 500 ) {
		return false;
	}
	// A comment of one line also ends where PHP ends, and one of more lines at its first end: both would hide what comes next.
	return (bool) preg_match( '~^\s*(?:<\?php\s*(?:(?://|#)[^\r\n?<]*(?:[\r\n]\s*|$)|/\*(?:(?!\*/)[^?<])*+\*/\s*)*)?$~D', (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
}

/**
 * How far the check is.
 *
 * @param array $job Check.
 * @return array{progress:int,message:string}
 */
function check_progress( array $job ) {
	$weight = function ( $area ) {
		return in_array( $area['kind'], array( 'core', 'uploads' ), true ) ? 5 : 1;
	};
	$done   = array_sum( array_map( $weight, $job['done'] ) );
	$area   = $job['area'];
	$left   = array_sum( array_map( $weight, $job['queue'] ) ) + ( $area ? $weight( $area ) : 0 );
	$part   = $area && $area['count'] ? $weight( $area ) * 0.9 * $area['place'] / $area['count'] : 0;
	return array(
		'progress' => (int) min( 99, 100 * ( $done + $part ) / max( 1, $done + $left ) ),
		/* translators: %s: name of a plugin or a theme, or WordPress. */
		'message'  => $area ? sprintf( __( 'Looking at: %s', 'openplug-guard' ), $area['name'] ) : __( 'Going on', 'openplug-guard' ),
	);
}

/**
 * Whether the files are checked every week: when the owner wants to hear about them.
 *
 * @return bool
 */
function is_watching() {
	return is_keeper() && in_array( 'files', (array) settings()->get( 'alerts' ), true );
}

/**
 * Once a week, and after each update of WordPress, if the owner asked for it.
 */
function check_files_weekly() {
	$aside = (array) get_option( 'openplug_guard_aside', array() );
	foreach ( $aside as $key => $file ) {
		if ( $file['time'] < time() - 30 * DAY_IN_SECONDS ) {
			drop_aside( $key );
		}
	}
	if ( ! is_watching() ) {
		return;
	}
	$last = last_files();
	if ( ! $last || $last['time'] <= time() - WEEK_IN_SECONDS + HOUR_IN_SECONDS ) {
		start_check( true );
	}
}

/**
 * At the end of a check that nobody was looking at, writes to the owner. Only about what is new.
 *
 * @param bool $quiet Whether nobody was looking.
 */
function tell_files( $quiet ) {
	$now   = last_files();
	$files = $now ? array_merge( $now['changed'], $now['missing'], $now['extra'] ) : array();
	$marks = md5( implode( "\n", $files ) );
	if ( ! $files || get_option( 'openplug_guard_files_told' ) === $marks ) {
		return;
	}
	update_option( 'openplug_guard_files_told', $marks, false );
	record( 'files_changed', implode( ', ', array_slice( $files, 0, 20 ) ), '' );
	if ( ! $quiet ) {
		return;
	}
	alert(
		'files',
		/* translators: %s: number of files. */
		sprintf( _n( '%s file needs a look', '%s files need a look', count( $files ), 'openplug-guard' ), number_format_i18n( count( $files ) ) ),
		array(
			__( 'These are not as they were published:', 'openplug-guard' ) . ' ' . implode( ', ', array_slice( $files, 0, 10 ) ) . ( count( $files ) > 10 ? '…' : '' ),
			__( 'If you, or your hosting, changed them on purpose, say on the page that you know them. If not, someone may have got in: the page shows what changed, and puts the right ones back.', 'openplug-guard' ),
		),
		page_url( 'files' ),
		__( 'See the files', 'openplug-guard' )
	);
}
