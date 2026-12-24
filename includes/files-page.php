<?php
/**
 * The files on the page: how the check goes, what it found, what is different in one of them, and the way back.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_openplug_guard_check', __NAMESPACE__ . '\\ajax_check' );

/**
 * Does a part of the check, for the page that is showing how far it is.
 */
function ajax_check() {
	check_ajax_referer( 'openplug_guard_check' );
	if ( ! current_user_can( 'manage_options' ) || ! is_keeper() ) {
		wp_send_json_error(
			array(
				'done'     => false,
				'progress' => 0,
				'message'  => __( 'You are not allowed to do this.', 'openplug-guard' ),
			),
			403
		);
	}
	$state = run_check( 4 );
	$job   = 'more' === $state ? check_job( true ) : null;
	wp_send_json_success(
		array( 'done' => ! $job ) + ( $job ? check_progress( $job ) : array(
			'progress' => 100,
			'message'  => __( 'Done.', 'openplug-guard' ),
		) )
	);
}

/**
 * Prints how far the check is.
 *
 * @param array $job Check.
 */
function render_check_job( array $job ) {
	$now  = check_progress( $job );
	$data = array(
		'url'     => admin_url( 'admin-ajax.php' ),
		'action'  => 'openplug_guard_check',
		'nonce'   => wp_create_nonce( 'openplug_guard_check' ),
		'back'    => page_url( 'files' ),
		'button'  => '#openplug-no-button',
		'stopped' => __( 'The site does not answer. The check goes on by itself: come back in some minutes.', 'openplug-guard' ),
	);
	settings()->status(
		'off',
		__( 'Checking the files', 'openplug-guard' ),
		esc_html__( 'It only looks, and changes nothing. You can close the page: it goes on by itself.', 'openplug-guard' ),
		array(),
		function () {
			echo '<a class="button" href="' . esc_url( fix_url( 'files_stop' ) ) . '">' . esc_html__( 'Stop', 'openplug-guard' ) . '</a>';
		}
	);
	echo '<section class="card openplug-panel"><div class="openplug-body openplug-guard-progress" data-openplug-job="' . esc_attr( wp_json_encode( $data ) ) . '"><p><progress max="100" value="' . (int) $now['progress'] . '" aria-label="' . esc_attr__( 'Checking the files', 'openplug-guard' ) . '"></progress></p><p role="status">' . esc_html( $now['message'] ) . '</p></div></section>';
}

/**
 * Prints the files: the check being done, or what the last one found.
 */
function render_files() {
	$job = check_job();
	if ( $job ) {
		render_check_job( $job );
		return;
	}
	$result = last_files();
	$total  = $result ? files_wrong( $result ) : 0;
	$bad    = $result && ( $result['changed'] || $result['missing'] );
	$facts  = array();
	if ( ! $result ) {
		$state = 'off';
		$title = __( 'The files were not checked lately', 'openplug-guard' );
		$text  = __( 'Compares WordPress, plugins and themes with the ones that were published, and looks for programs among your uploads. It takes some minutes and changes nothing.', 'openplug-guard' ) . ' ' . what_check_sends();
	} elseif ( $total ) {
		$state = $bad ? 'bad' : 'warning';
		/* translators: %s: number of files. */
		$title = sprintf( _n( '%s file needs a look', '%s files need a look', $total, 'openplug-guard' ), number_format_i18n( $total ) );
		$text  = $bad ? __( 'If you did not expect this, someone may have got in. See what is different, then put the right files back. Your content is not touched.', 'openplug-guard' ) : __( 'Nobody published them. If neither you nor your hosting put them there, someone may have got in.', 'openplug-guard' );
	} elseif ( ! isset( $result['areas']['core'] ) ) {
		$state = 'warning';
		$title = __( 'WordPress could not be compared', 'openplug-guard' );
		$text  = __( 'wordpress.org did not send the list of its files. Try again later.', 'openplug-guard' );
	} else {
		$state = 'good';
		$title = __( 'Every file we compared is as it was published', 'openplug-guard' );
		$text  = isset( $result['areas']['uploads'] ) ? __( 'And there are no programs among your uploads. What could not be compared is written below.', 'openplug-guard' ) : __( 'What could not be compared is written below.', 'openplug-guard' );
	}
	if ( $result ) {
		$kinds = array_count_values( wp_list_pluck( $result['areas'], 'kind' ) ) + array(
			'plugin' => 0,
			'theme'  => 0,
		);
		$facts = array(
			/* translators: %s: time, such as "2 hours". */
			__( 'Checked', 'openplug-guard' )    => sprintf( __( '%s ago', 'openplug-guard' ), human_time_diff( $result['time'] ) ),
			/* translators: 1: number of plugins, 2: number of themes. */
			__( 'Compared', 'openplug-guard' )   => sprintf( __( 'Plugins: %1$s, themes: %2$s', 'openplug-guard' ), number_format_i18n( $kinds['plugin'] ), number_format_i18n( $kinds['theme'] ) ) . ( isset( $result['areas']['core'] ) ? ' + WordPress' : '' ),
			__( 'Next check', 'openplug-guard' ) => is_watching() ? __( 'Every week, by itself', 'openplug-guard' ) : __( 'When you press the button', 'openplug-guard' ),
		);
	}
	$files  = $total ? found_files() : array();
	$repair = can_see_files() ? count( array_filter( $files, __NAMESPACE__ . '\\can_repair' ) ) : 0;
	settings()->status(
		$state,
		$title,
		esc_html( $text ),
		$facts,
		function () use ( $result, $repair, $bad, $total ) {
			if ( $repair ) {
				/* translators: %s: number of files. */
				echo '<a class="button button-primary" href="' . esc_url( fix_url( 'repair_all' ) ) . '" data-openplug-confirm="' . esc_attr( sprintf( _n( 'Put back %s file as it was published? If someone changed it on purpose, the change goes away. We keep the version of now for 30 days, and you can take this back.', 'Put back %s files as they were published? If someone changed them on purpose, the changes go away. We keep the versions of now for 30 days, and you can take this back.', $repair, 'openplug-guard' ), number_format_i18n( $repair ) ) ) . '" data-openplug-yes="' . esc_attr__( 'Put them back', 'openplug-guard' ) . '">' . esc_html__( 'Put the right files back', 'openplug-guard' ) . '</a>';
			} elseif ( $bad && current_user_can( 'update_core' ) ) {
				echo '<a class="button button-primary" href="' . esc_url( is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ) ) . '">' . esc_html__( 'Open Updates, to install again', 'openplug-guard' ) . '</a>';
			}
			echo '<a class="button' . ( $result ? '' : ' button-primary' ) . '" href="' . esc_url( fix_url( 'files' ) ) . '">' . ( $result ? esc_html__( 'Check again', 'openplug-guard' ) : esc_html__( 'Check the files', 'openplug-guard' ) ) . '</a>';
			if ( $total ) {
				echo '<a class="button" href="' . esc_url( fix_url( 'known' ) ) . '" data-openplug-confirm="' . esc_attr__( 'Do you know why each of these files is there, or is different? They will not be shown again, unless they change.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'I know them', 'openplug-guard' ) . '">' . esc_html__( 'I know these files', 'openplug-guard' ) . '</a>';
			}
		}
	);
	if ( ! $result ) {
		render_aside();
		return;
	}
	foreach ( $result['areas'] as $id => $area ) {
		$found = array_filter(
			$files,
			function ( $file ) use ( $result, $id ) {
				return $result['in'][ $file['name'] ] === $id;
			}
		);
		if ( $found ) {
			render_found( $area, $found );
		}
	}
	render_aside();
	render_not_compared( $result );
}

/**
 * Prints the files of one part that need a look.
 *
 * @param array   $area  Part.
 * @param array[] $found As found_files().
 */
function render_found( array $area, array $found ) {
	$about = array(
		'changed' => __( 'Its content is not the one that was published.', 'openplug-guard' ),
		'missing' => __( 'It is not there any more, and something may not work without it.', 'openplug-guard' ),
		'extra'   => 'uploads' === $area['kind'] ? __( 'A program among pictures and documents. Some plugins put one here; an intruder too.', 'openplug-guard' ) : __( 'Nobody published it here. Some hosting companies add their own.', 'openplug-guard' ),
	);
	$text = wp_list_filter( $found, array( 'kind' => 'extra' ) ) ? __( 'To take away a file that should not be there, use the file manager of your hosting: if it is a part of how the server works, taking it away from here could close the site.', 'openplug-guard' ) : '';
	settings()->open_panel( trim( $area['name'] . ' ' . $area['version'] ), $text );
	echo '<ul class="openplug-guard-devices">';
	foreach ( array_slice( $found, 0, 200, true ) as $code => $file ) {
		$name = $file['name'];
		$kind = $file['kind'];
		echo '<li><div><strong><code>' . esc_html( $name ) . '</code></strong><p>' . esc_html( $about[ $kind ] ) . '</p></div>';
		if ( 'missing' !== $kind && can_see_files() ) {
			/* translators: %s: name of a file. */
			echo '<a class="button" href="' . esc_url( file_url( $name ) ) . '" aria-label="' . esc_attr( sprintf( 'extra' === $kind ? __( 'Look inside %s', 'openplug-guard' ) : __( 'See what is different in %s', 'openplug-guard' ), $name ) ) . '">' . ( 'extra' === $kind ? esc_html__( 'Look inside', 'openplug-guard' ) : esc_html__( 'See what is different', 'openplug-guard' ) ) . '</a>';
		} elseif ( 'missing' === $kind && can_see_files() && can_repair( $file ) ) {
			/* translators: %s: name of a file. */
			echo '<a class="button" href="' . esc_url( fix_url( 'repair', array( 'file' => $code ) ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Put %s back', 'openplug-guard' ), $name ) ) . '">' . esc_html__( 'Put it back', 'openplug-guard' ) . '</a>';
		}
		echo '</li>';
	}
	$more = count( $found ) - min( 200, count( $found ) ) + ( isset( $area['more'] ) ? $area['more'] : 0 );
	if ( $more ) {
		/* translators: %s: number of files. */
		echo '<li><p>' . esc_html( sprintf( __( 'And %s more. With so many, install the same version again.', 'openplug-guard' ), number_format_i18n( $more ) ) ) . '</p></li>';
	}
	echo '</ul>';
	settings()->close_panel();
}

/**
 * Prints what the check did not see, and what it asks outside.
 *
 * @param array $result As last_files().
 */
function render_not_compared( array $result ) {
	$lines = array(
		/* translators: %s: names of plugins and themes. */
		'not'     => __( 'Not from wordpress.org, so there is nothing to compare them with: %s.', 'openplug-guard' ),
		/* translators: %s: names of plugins and themes. */
		'unknown' => __( 'wordpress.org has no list for this version: %s.', 'openplug-guard' ),
		/* translators: %s: names of plugins. */
		'other'   => __( 'Nearly every file is different, so it is another edition with the same name, or an update that did not end well. If you have it from wordpress.org, install it again: %s.', 'openplug-guard' ),
		/* translators: %s: names of plugins and themes. */
		'silent'  => __( 'No answer this time: %s.', 'openplug-guard' ),
		/* translators: %s: names of plugins and themes. */
		'stale'   => __( 'Updated or removed since the check: %s.', 'openplug-guard' ),
	);
	$count = 0;
	foreach ( array_keys( $lines ) as $kind ) {
		$count += count( $result[ $kind ] );
	}
	/* translators: %s: number of plugins and themes. */
	settings()->open_panel( $count ? sprintf( __( 'Not compared: %s', 'openplug-guard' ), number_format_i18n( $count ) ) : __( 'What this check asks outside', 'openplug-guard' ), __( 'What we could not see, and what is asked outside.', 'openplug-guard' ), true );
	echo '<div class="openplug-body">';
	foreach ( $lines as $kind => $line ) {
		if ( $result[ $kind ] ) {
			echo '<p>' . esc_html( sprintf( $line, implode( ', ', $result[ $kind ] ) ) ) . '</p>';
		}
	}
	echo '<p>' . esc_html__( 'In plugins, themes and uploads we look for programs that nobody published, not for every other file. Code hidden in the database, and in the plugins above, is not seen.', 'openplug-guard' ) . '</p>';
	echo '<p>' . esc_html( what_check_sends() . ' ' . __( 'To show what is different in a file, or to put it back, it asks for that file.', 'openplug-guard' ) ) . '</p></div>';
	settings()->close_panel( true );
}

/**
 * Prints the files put back lately, each with the way to undo it.
 */
function render_aside() {
	$aside = array_reverse( (array) get_option( 'openplug_guard_aside', array() ), true );
	if ( ! $aside || ! can_see_files() ) {
		return;
	}
	settings()->open_panel( __( 'Put back in the last 30 days', 'openplug-guard' ), __( 'If something does not work as before, take it back here.', 'openplug-guard' ), true );
	echo '<ul class="openplug-guard-devices">';
	foreach ( $aside as $code => $file ) {
		/* translators: %s: time, such as "2 hours". */
		echo '<li><div><strong><code>' . esc_html( $file['name'] ) . '</code></strong><p>' . esc_html( sprintf( __( '%s ago', 'openplug-guard' ), human_time_diff( $file['time'] ) ) ) . '</p></div>';
		/* translators: %s: name of a file. */
		echo '<a class="button" href="' . esc_url( fix_url( 'undo', array( 'file' => $code ) ) ) . '" data-openplug-confirm="' . esc_attr( sprintf( __( 'Bring back %s as it was before? If the change in it was made by an intruder, it comes back too.', 'openplug-guard' ), $file['name'] ) ) . '" data-openplug-yes="' . esc_attr__( 'Bring it back', 'openplug-guard' ) . '">' . esc_html__( 'Bring the old one back', 'openplug-guard' ) . '</a></li>';
	}
	echo '</ul>';
	settings()->close_panel( true );
}

/**
 * Address that shows one file.
 *
 * @param string $name Name.
 * @return string
 */
function file_url( $name ) {
	return page_url( 'files' ) . '&file=' . file_code( $name );
}

/**
 * Shows one file: what is different from the published one, or what is in it.
 *
 * @param array $file As find_file().
 */
function render_file( array $file ) {
	$path  = full_path( $file['name'] );
	$small = is_file( $path ) && is_readable( $path ) && filesize( $path ) <= 300 * KB_IN_BYTES;
	$now   = $small ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
	$text  = $small && false === strpos( $now, "\0" );
	$right = 'changed' === $file['kind'] && $text ? original_of( $file ) : null;
	$diff  = '';
	$facts = array(
		__( 'Part of', 'openplug-guard' )       => trim( $file['area']['name'] . ' ' . $file['area']['version'] ),
		__( 'Last written', 'openplug-guard' )  => is_file( $path ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), filemtime( $path ) ) : __( 'It is not there', 'openplug-guard' ),
		__( 'Size', 'openplug-guard' )          => is_file( $path ) ? size_format( filesize( $path ) ) : '0',
	);
	if ( 'extra' === $file['kind'] ) {
		$say = __( 'Nobody published this file here. If the name of your hosting, or of something you use, is in it, it is probably theirs. If it is unreadable, one very long line of letters, or it runs what comes from the address, ask your hosting to look at it.', 'openplug-guard' );
	} elseif ( null !== $right ) {
		$diff = strlen( $now ) > 300 * KB_IN_BYTES || longest_line( $now . "\n" . $right ) > 5000 ? '' : wp_text_diff(
			$right,
			$now,
			array(
				'title_left'  => esc_html__( 'As it was published', 'openplug-guard' ),
				'title_right' => esc_html__( 'As it is now', 'openplug-guard' ),
			)
		);
		if ( longest_line( $now . "\n" . $right ) > 5000 ) {
			$say = __( 'Its lines are too long to compare them here. If you did not change it, put the right one back.', 'openplug-guard' );
		} elseif ( ! $diff ) {
			$say = __( 'Only spaces or line endings are different. A program that copies files often does it, and it is harmless.', 'openplug-guard' );
		} else {
			$say = __( 'On the right, what is on your site. If you did not write it, put the right file back.', 'openplug-guard' );
		}
	} elseif ( ! $text ) {
		$say = __( 'It is too big, or not a text, so it can’t be shown here.', 'openplug-guard' );
	} else {
		$say = __( 'wordpress.org did not send the right file, so there is nothing to compare it with now. Try again later.', 'openplug-guard' );
	}
	echo '<p><a href="' . esc_url( page_url( 'files' ) . '#openplug-files' ) . '">&larr; ' . esc_html__( 'All the files', 'openplug-guard' ) . '</a></p>';
	settings()->status(
		'changed' === $file['kind'] ? 'bad' : 'warning',
		$file['name'],
		esc_html( $say ),
		$facts,
		function () use ( $file ) {
			$code = file_code( $file['name'] );
			if ( can_repair( $file ) ) {
				echo '<a class="button button-primary" href="' . esc_url( fix_url( 'repair', array( 'file' => $code ) ) ) . '" data-openplug-confirm="' . esc_attr__( 'Put back the file as it was published? What was changed in it goes away. We keep the version of now for 30 days, and you can take this back.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'Put it back', 'openplug-guard' ) . '">' . esc_html__( 'Put the right one back', 'openplug-guard' ) . '</a>';
			}
			echo '<a class="button" href="' . esc_url( fix_url( 'known', array( 'file' => $code ) ) ) . '">' . esc_html__( 'I know this file', 'openplug-guard' ) . '</a>';
		}
	);
	if ( $diff ) {
		echo '<section class="card openplug-panel openplug-guard-diff" tabindex="0">' . $diff . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_text_diff() escapes each line.
	} elseif ( 'extra' === $file['kind'] && $text ) {
		echo '<section class="card openplug-panel openplug-guard-diff" tabindex="0"><pre>' . htmlspecialchars( $now, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</pre></section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped here: esc_html() prints nothing at all when one letter is broken.
	}
}

/**
 * Length of the longest line of a text.
 *
 * @param string $text Text.
 * @return int
 */
function longest_line( $text ) {
	return max( array_map( 'strlen', explode( "\n", $text ) ) );
}
