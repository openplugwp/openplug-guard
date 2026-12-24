<?php
/**
 * Asks a public list whether the plugins of the site have known holes. Off until the owner has read what is sent, and said yes.
 *
 * The list is WPVulnerability (wpvulnerability.com): free, without a key, its data in the public domain.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

const HOLES_SERVICE = 'www.wpvulnerability.net';

add_action( 'openplug_guard_daily', __NAMESPACE__ . '\\ask_holes' );
add_action( 'openplug_guard_ask', __NAMESPACE__ . '\\ask_holes' );
add_action( 'upgrader_process_complete', __NAMESPACE__ . '\\ask_soon', 20, 0 );

/**
 * Whether the owner wants it.
 *
 * @return bool
 */
function is_asking() {
	return settings()->get( 'holes' ) && is_keeper();
}

/**
 * Plugins of the site: those we ask about, and those we don't, because they do not seem to come from
 * WordPress.org. The name of a plugin made for one customer says who the customer is.
 *
 * @return array{ask:array[],not:string[]} ask: file => slug, name, version, update.
 */
function plugins() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$updates = get_site_transient( 'update_plugins' );
	$result  = array(
		'ask' => array(),
		'not' => array(),
	);
	foreach ( get_plugins() as $file => $data ) {
		$new    = isset( $updates->response[ $file ] ) ? (object) $updates->response[ $file ] : null;
		$known  = $new ? $new : ( isset( $updates->no_update[ $file ] ) ? (object) $updates->no_update[ $file ] : null );
		$slug   = $known && ! empty( $known->slug ) ? (string) $known->slug : ( '.' === dirname( $file ) ? '' : dirname( $file ) );
		$own    = isset( $data['UpdateURI'] ) ? trim( $data['UpdateURI'] ) : '';
		$others = '' !== $own && ! preg_match( '#^(?:https?://)?(?:www\.)?(?:wordpress\.org|w\.org)/#i', $own );
		if ( $others || ! preg_match( '/^[a-z0-9][a-z0-9._-]{0,150}$/i', $slug ) || ( ! $known && ! has_readme( $file ) ) ) {
			$result['not'][] = $data['Name'];
			continue;
		}
		$result['ask'][ $file ] = array(
			'slug'    => strtolower( $slug ),
			'name'    => $data['Name'],
			'version' => (string) $data['Version'],
			'update'  => $new && isset( $new->new_version ) ? (string) $new->new_version : '',
		);
	}
	return $result;
}

/**
 * Whether a plugin has the file every plugin of WordPress.org has. The ones removed from there have nothing else that tells.
 *
 * @param string $file Main file.
 * @return bool
 */
function has_readme( $file ) {
	$readme = WP_PLUGIN_DIR . '/' . dirname( $file ) . '/readme.txt';
	return '.' !== dirname( $file ) && is_readable( $readme ) && false !== stripos( (string) file_get_contents( $readme, false, null, 0, 8192 ), 'stable tag:' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
}

/**
 * Answers there are, by slug.
 *
 * @return array{answers:array[],failed:int}
 */
function answers() {
	$saved = get_option( 'openplug_guard_holes' );
	return array(
		'answers' => is_array( $saved ) && isset( $saved['answers'] ) ? (array) $saved['answers'] : array(),
		'failed'  => is_array( $saved ) && isset( $saved['failed'] ) ? (int) $saved['failed'] : 0,
	);
}

/**
 * The answer about a plugin, if it still counts: three days old at most, and not about a later version.
 *
 * @param array $plugin  One of plugins()['ask'].
 * @param array $answers Answers.
 * @return array|null
 */
function answer_about( array $plugin, array $answers ) {
	$answer = isset( $answers[ $plugin['slug'] ] ) ? $answers[ $plugin['slug'] ] : null;
	return $answer && $answer['time'] > time() - 3 * DAY_IN_SECONDS && version_compare( $plugin['version'], $answer['version'], '>=' ) ? $answer : null;
}

/**
 * Asks about one plugin. Sends its slug, in the address, and nothing else.
 *
 * @param string $slug    Slug.
 * @param string $version Version on this site: it is not sent, only used to drop the holes of the past.
 * @return array|null Answer, or null if there was none that makes sense.
 */
function ask_about( $slug, $version ) {
	$response = wp_remote_get(
		'https://' . HOLES_SERVICE . '/plugin/' . rawurlencode( $slug ) . '/',
		array(
			'timeout'             => 8,
			'user-agent'          => our_name(),
			'limit_response_size' => 8 * MB_IN_BYTES,
		)
	);
	$data     = 200 === wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
	if ( ! is_array( $data ) || ! empty( $data['error'] ) || ! isset( $data['data']['plugin'] ) || strtolower( (string) $data['data']['plugin'] ) !== $slug || ! array_key_exists( 'vulnerability', $data['data'] ) ) {
		return null;
	}
	$number = function ( $value ) {
		return is_string( $value ) && preg_match( '/^[\w.+-]{1,40}$/', $value ) ? $value : '';
	};
	$answer = array(
		'time'    => time(),
		'version' => $version,
		'unknown' => empty( $data['data']['name'] ), // The list has never heard of it: that is not an "all is well".
		'closed'  => ! empty( $data['data']['closed'] ),
		'holes'   => array(),
	);
	foreach ( is_array( $data['data']['vulnerability'] ) ? $data['data']['vulnerability'] : array() as $hole ) {
		if ( ! is_array( $hole ) || ! isset( $hole['operator'] ) || ! is_array( $hole['operator'] ) ) {
			continue;
		}
		$rule = $hole['operator'] + array_fill_keys( array( 'min_version', 'min_operator', 'max_version', 'max_operator', 'unfixed', 'closed' ), null );
		$max  = $number( $rule['max_version'] );
		$open = ! empty( $rule['unfixed'] ) || ! empty( $rule['closed'] );
		if ( ( '' === $max && ! $open ) || ( '' !== $max && ! $open && version_compare( $max, $version, '<' ) ) ) {
			continue; // Solved before the version there is here.
		}
		$answer['holes'][] = array(
			'min'  => $number( $rule['min_version'] ),
			'from' => 'gt' === $rule['min_operator'] ? 'gt' : 'ge',
			'max'  => $max,
			'to'   => 'le' === $rule['max_operator'] ? 'le' : 'lt',
			'open' => $open,
		);
		if ( count( $answer['holes'] ) >= 100 ) {
			break;
		}
	}
	return $answer;
}

/**
 * Asks about the plugins whose answer is old, for a while. What is left goes on by itself.
 *
 * @param bool $again Whether to ask again also about those with a fresh answer.
 * @return bool Whether the service answered.
 */
function ask_holes( $again = false ) {
	if ( ! is_asking() ) {
		return false;
	}
	$start  = microtime( true );
	$saved  = answers();
	$fresh  = array();
	$silent = 0;
	$left   = false;
	foreach ( plugins()['ask'] as $plugin ) {
		$slug = $plugin['slug'];
		$old  = isset( $saved['answers'][ $slug ] ) ? $saved['answers'][ $slug ] : null;
		if ( $old ) {
			$fresh[ $slug ] = $old; // Until there is a new one. Those of plugins that are gone are dropped.
		}
		if ( ! $again && $old && $old['time'] > time() - 20 * HOUR_IN_SECONDS && $old['version'] === $plugin['version'] ) {
			continue;
		}
		if ( $silent > 2 || microtime( true ) - $start > 20 ) {
			$left = true;
			continue;
		}
		$answer = ask_about( $slug, $plugin['version'] );
		if ( $answer ) {
			$fresh[ $slug ] = $answer;
			$silent         = 0;
		} else {
			++$silent;
			$left = true;
		}
		usleep( 100000 );
	}
	$failed = $silent ? time() : 0;
	update_option(
		'openplug_guard_holes',
		array(
			'answers' => $fresh,
			'failed'  => $failed,
		),
		false
	);
	if ( $left && ! wp_next_scheduled( 'openplug_guard_ask' ) ) {
		wp_schedule_single_event( time() + ( $silent ? 6 * HOUR_IN_SECONDS : MINUTE_IN_SECONDS ), 'openplug_guard_ask' );
	}
	return ! $silent;
}

/**
 * After something was installed or updated, asks again.
 */
function ask_soon() {
	if ( is_asking() && ! wp_next_scheduled( 'openplug_guard_ask' ) ) {
		wp_schedule_single_event( time() + 5, 'openplug_guard_ask' );
	}
}

/**
 * What the last answers say about the plugins as they are now.
 *
 * @return array{holes:array[],gone:array[],silent:string[],unknown:string[],not:string[],total:int,time:int,failed:int}
 */
function holes() {
	$plugins = plugins();
	$saved   = answers();
	$result  = array(
		'holes'   => array(),
		'gone'    => array(),
		'silent'  => array(),
		'unknown' => array(),
		'not'     => $plugins['not'],
		'total'   => count( $plugins['ask'] ),
		'time'    => 0,
		'failed'  => $saved['failed'],
	);
	foreach ( $plugins['ask'] as $file => $plugin ) {
		$plugin['file'] = $file;
		$answer         = answer_about( $plugin, $saved['answers'] );
		if ( ! $answer ) {
			$result['silent'][] = $plugin['name'];
			continue;
		}
		$result['time'] = $result['time'] ? min( $result['time'], $answer['time'] ) : $answer['time'];
		$fixed          = '';
		$after          = '';
		$open           = false;
		$hit            = false;
		foreach ( $answer['holes'] as $hole ) {
			if ( ( '' !== $hole['min'] && ! version_compare( $plugin['version'], $hole['min'], $hole['from'] ) ) || ( '' !== $hole['max'] && ! version_compare( $plugin['version'], $hole['max'], $hole['to'] ) ) ) {
				continue;
			}
			$hit = true;
			if ( $hole['open'] || '' === $hole['max'] ) {
				$open = true;
			} elseif ( 'lt' === $hole['to'] ) {
				$fixed = '' === $fixed || version_compare( $hole['max'], $fixed, '>' ) ? $hole['max'] : $fixed;
			} else {
				$after = '' === $after || version_compare( $hole['max'], $after, '>' ) ? $hole['max'] : $after;
			}
		}
		if ( $hit ) {
			$plugin['open']  = $open;
			$plugin['fixed'] = $fixed;
			$plugin['after'] = $after;
			// Whether the update WordPress offers solves all of them.
			$plugin['ready']   = ! $open && '' !== $plugin['update'] && ( '' === $fixed || version_compare( $plugin['update'], $fixed, '>=' ) ) && ( '' === $after || version_compare( $plugin['update'], $after, '>' ) );
			$plugin['closed']  = $answer['closed'];
			$result['holes'][] = $plugin;
		} elseif ( $answer['closed'] ) {
			$result['gone'][] = $plugin;
		} elseif ( $answer['unknown'] ) {
			$result['unknown'][] = $plugin['name'];
		}
	}
	return $result;
}

/**
 * Says what is known about a plugin with a hole, and the button that solves it.
 *
 * @param array $plugin One of holes()['holes'].
 * @return array{title:string,text:string,url:string,button:string}
 */
function about_hole( array $plugin ) {
	$list = self_admin_url( 'plugins.php?s=' . rawurlencode( $plugin['name'] ) );
	$say  = array(
		/* translators: 1: name of a plugin, 2: version. */
		'title'  => sprintf( __( '%1$s %2$s has a known hole', 'openplug-guard' ), $plugin['name'], $plugin['version'] ),
		'url'    => $list,
		'button' => __( 'Go to the plugin', 'openplug-guard' ),
	);
	$file = is_multisite() ? network_admin_url( 'update.php' ) : self_admin_url( 'update.php' );
	if ( $plugin['open'] ) {
		$say['text'] = $plugin['closed'] ? __( 'Nobody has solved it, and WordPress.org has removed the plugin. Deactivate it and delete it, then look for another one.', 'openplug-guard' ) : __( 'Nobody has solved it yet. Deactivate the plugin until there is a new version, or look for another one.', 'openplug-guard' );
		return $say;
	}
	/* translators: %s: version. */
	$solved = '' !== $plugin['fixed'] ? sprintf( __( 'Solved in %s.', 'openplug-guard' ), $plugin['fixed'] ) : sprintf( __( 'Solved after %s.', 'openplug-guard' ), $plugin['after'] );
	if ( ! current_user_can( 'update_plugins' ) && ! wp_doing_cron() ) {
		$say['text'] = $solved . ' ' . __( 'Plugins can’t be updated from here: ask who looks after the site to do it.', 'openplug-guard' );
	} elseif ( $plugin['ready'] ) {
		$say['text']   = $solved;
		$say['url']    = wp_nonce_url( add_query_arg( array( 'action' => 'upgrade-plugin', 'plugin' => rawurlencode( $plugin['file'] ) ), $file ), 'upgrade-plugin_' . $plugin['file'] );
		$say['button'] = __( 'Update now', 'openplug-guard' );
	} else {
		$say['text']   = $solved . ' ' . __( 'WordPress does not offer that version yet. Look for updates; if there is none, deactivate the plugin until it comes.', 'openplug-guard' );
		$say['url']    = is_multisite() ? network_admin_url( 'update-core.php?force-check=1' ) : self_admin_url( 'update-core.php?force-check=1' );
		$say['button'] = __( 'Look for updates', 'openplug-guard' );
	}
	return $say;
}
