<?php
/**
 * "I think someone got in": what to do, one step at a time, each with its button. What was done is remembered,
 * so one can leave the page and come back.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_guard_guide', __NAMESPACE__ . '\\handle_guide' );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_way_back' );
add_action( 'profile_update', __NAMESPACE__ . '\\notice_new_password', 10, 2 );

/**
 * Whether who is here can use it: it changes other people's accounts, and all the sites of a network.
 *
 * @return bool
 */
function can_use_guide() {
	return is_keeper() && can_end_all();
}

/**
 * Address of the guide.
 *
 * @return string
 */
function guide_url() {
	return page_url( 'check' ) . '&guide=1';
}

/**
 * The guide in progress, if there is one.
 *
 * @return array|null time, user, done (step => done or skipped), asked (users).
 */
function guide() {
	$guide = get_option( 'openplug_guard_guide' );
	return is_array( $guide ) && isset( $guide['time'], $guide['done'] ) ? $guide : null;
}

/**
 * Notes something in the guide.
 *
 * @param array $values New values.
 */
function update_guide( array $values ) {
	update_option( 'openplug_guard_guide', array_merge( (array) guide(), $values ), false );
}

/**
 * When who follows the guide saves a new password, that step is done.
 *
 * @param int      $user_id User ID.
 * @param \WP_User $before  User as it was.
 */
function notice_new_password( $user_id, $before ) {
	$guide = guide();
	$user  = $guide && $guide['user'] === (int) $user_id ? get_userdata( $user_id ) : false;
	if ( $user && $before instanceof \WP_User && $user->user_pass !== $before->user_pass ) {
		update_guide( array( 'done' => array( 'me' => 'done' ) + $guide['done'] ) );
	}
}

/**
 * The steps, in the order that keeps an intruder out while one works.
 *
 * @return array[] Each with title, text, state (done, skipped or empty) and render, which prints what to press.
 */
function guide_steps() {
	$guide = guide();
	$files = last_files();
	$fresh = $files && $files['time'] > $guide['time'] && ! check_job();
	$holes = is_asking() ? count( holes()['holes'] ) : 0;
	$auto  = array(
		'files'   => $fresh && ! files_wrong( $files ),
		'updates' => ! updates_waiting() && ! $holes,
	);
	$steps = array(
		'out'     => array(
			'title' => __( 'Put everybody out', 'openplug-guard' ),
			'text'  => __( 'Who got in may still be logged in. This logs out everyone but you, and every device asks for the code again. People come back with their password.', 'openplug-guard' ),
		),
		'me'      => array(
			'title' => __( 'Change your own password', 'openplug-guard' ),
			/* translators: %s: email address. */
			'text'  => sprintf( __( 'In your profile press “Set New Password”, keep the one WordPress proposes, and save it. Check that the email address is still yours: %s. Then come back here: we notice by ourselves.', 'openplug-guard' ), wp_get_current_user()->user_email ),
		),
		'admins'  => array(
			'title' => __( 'Look at who can change everything', 'openplug-guard' ),
			'text'  => __( 'Do you know all of them, and their email addresses? An intruder often makes a user, or changes the address of one. Taking the powers away leaves their pages and posts where they are.', 'openplug-guard' ),
		),
		'others'  => array(
			'title' => __( 'New passwords for the others', 'openplug-guard' ),
			'text'  => __( 'We don’t know which password was stolen. Each person who can change the site gets an email with a link to choose a new one, and can’t log in until then.', 'openplug-guard' ),
		),
		'files'   => array(
			'title' => __( 'Check the files', 'openplug-guard' ),
			'text'  => __( 'Who gets in often leaves a program to come back. We compare WordPress, plugins and themes with the ones that were published, and look among the uploads.', 'openplug-guard' ) . ' ' . what_check_sends(),
		),
		'updates' => array(
			'title' => __( 'Close the door they used', 'openplug-guard' ),
			'text'  => __( 'Most of the time it is an old plugin. Update everything, and delete the plugins and themes you don’t use: turned off is not enough.', 'openplug-guard' ),
		),
		'look'    => array(
			'title' => __( 'Look at what changed lately', 'openplug-guard' ),
			'text'  => __( 'Is there something that nobody of you did? A new plugin, a changed address, a page?', 'openplug-guard' ),
		),
		'outside' => array(
			'title' => __( 'Outside the site', 'openplug-guard' ),
			'text'  => __( 'From here we can’t do these. They count as much as the rest.', 'openplug-guard' ),
		),
	);
	foreach ( $steps as $id => $step ) {
		$steps[ $id ]['state'] = isset( $guide['done'][ $id ] ) ? $guide['done'][ $id ] : ( ! empty( $auto[ $id ] ) ? 'done' : '' );
	}
	return $steps;
}

/**
 * How many updates WordPress knows of.
 *
 * @return int
 */
function updates_waiting() {
	require_once ABSPATH . 'wp-admin/includes/update.php';
	$count = 0; // Without translations: they are not a door.
	foreach ( array( 'update_plugins', 'update_themes' ) as $kind ) {
		$updates = get_site_transient( $kind );
		$count  += isset( $updates->response ) ? count( (array) $updates->response ) : 0;
	}
	return $count + count( wp_list_filter( (array) get_core_updates(), array( 'response' => 'upgrade' ) ) );
}

/**
 * On the checkup, the way into the guide, or back to it.
 */
function render_guide_offer() {
	if ( ! can_use_guide() ) {
		return;
	}
	$guide = guide();
	$left  = $guide ? count( wp_list_filter( guide_steps(), array( 'state' => '' ) ) ) : 0;
	echo '<section class="card openplug-panel"><ul class="openplug-guard-devices"><li><div><strong>' . ( $guide ? esc_html__( 'You are following the guide for when someone got in', 'openplug-guard' ) : esc_html__( 'Something strange on the site?', 'openplug-guard' ) ) . '</strong><p>';
	/* translators: %s: number of steps. */
	echo esc_html( $guide ? sprintf( _n( '%s step is left.', '%s steps are left.', $left, 'openplug-guard' ), number_format_i18n( $left ) ) : __( 'Pages you did not write, users you don’t know, a warning from Google. We guide you one step at a time.', 'openplug-guard' ) );
	echo '</p></div><a class="button" href="' . esc_url( guide_url() ) . '">' . ( $guide ? esc_html__( 'Go on', 'openplug-guard' ) : esc_html__( 'I think someone got in', 'openplug-guard' ) ) . '</a></li></ul></section>';
}

/**
 * On the pages of WordPress where a step leads, the way back.
 */
function print_way_back() {
	$screen = get_current_screen();
	if ( $screen && in_array( $screen->id, array( 'profile', 'users', 'user-edit', 'plugins', 'themes', 'update-core' ), true ) && can_use_guide() && guide() ) {
		echo '<div class="notice notice-info"><p>' . esc_html__( 'You are following the guide for when someone got in.', 'openplug-guard' ) . ' <a class="button" href="' . esc_url( guide_url() ) . '">' . esc_html__( 'Back to the guide', 'openplug-guard' ) . '</a></p></div>';
	}
}

/**
 * Opens a form of the guide.
 *
 * @param string $what What it does.
 */
function open_guide_form( $what ) {
	settings()->open_form( 'openplug_guard_guide' );
	echo '<input type="hidden" name="what" value="' . esc_attr( $what ) . '">';
}

/**
 * Prints a button that does one thing.
 *
 * @param string $what   What it does.
 * @param string $button Its text.
 * @param string $ask    Question to ask first, if any.
 * @param string $class  More classes.
 */
function guide_button( $what, $button, $ask = '', $class = '' ) {
	open_guide_form( $what );
	echo '<button type="submit" class="button' . esc_attr( $class ) . '"' . ( '' === $ask ? '' : ' data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr( $button ) . '"' ) . '>' . esc_html( $button ) . '</button></form>';
}

/**
 * Prints the guide.
 */
function render_guide() {
	$guide = guide();
	echo '<p><a href="' . esc_url( page_url() ) . '">&larr; ' . esc_html__( 'The checkup', 'openplug-guard' ) . '</a></p>';
	if ( ! $guide ) {
		settings()->status(
			'warning',
			__( 'Do you think someone got in?', 'openplug-guard' ),
			esc_html__( 'Stay calm: we go one step at a time, and say what each button does before you press it. It takes about half an hour. If you have a backup from before, keep it safe and don’t restore it yet: first the door must be closed. If you prefer, ask your hosting now, and show them this page.', 'openplug-guard' ),
			array(),
			function () {
				guide_button( 'start', __( 'Start the guide', 'openplug-guard' ), '', ' button-primary' );
			}
		);
		return;
	}
	$steps = guide_steps();
	$left  = wp_list_filter( $steps, array( 'state' => '' ) );
	$now   = (string) key( $left );
	settings()->status(
		$left ? 'warning' : 'good',
		/* translators: 1: number of the step, 2: number of steps. */
		$left ? sprintf( __( 'Step %1$s of %2$s', 'openplug-guard' ), number_format_i18n( array_search( $now, array_keys( $steps ), true ) + 1 ), number_format_i18n( count( $steps ) ) ) : __( 'You have been through every step', 'openplug-guard' ),
		$left ? esc_html__( 'You can leave this page and come back: we remember where you were.', 'openplug-guard' ) : esc_html__( 'What can be done from here is done. No tool can promise that nothing is left: if anything strange comes back, ask your hosting to look, or bring the site back from a backup made before it began, then go through these steps again.', 'openplug-guard' ),
		array(),
		function () use ( $left ) {
			guide_button( 'end', __( 'Close the guide', 'openplug-guard' ), $left ? __( 'Close the guide? Some steps are left. What you have done stays.', 'openplug-guard' ) : '', $left ? '' : ' button-primary' );
		}
	);
	$words = array(
		'done'    => __( 'Done', 'openplug-guard' ),
		'skipped' => __( 'Skipped', 'openplug-guard' ),
		'now'     => __( 'Now', 'openplug-guard' ),
		''        => __( 'Later', 'openplug-guard' ),
	);
	$moods = array(
		'done'    => ' openplug-good',
		'skipped' => ' openplug-warning',
		'now'     => ' openplug-bad',
		''        => '',
	);
	echo '<ol class="card openplug-panel openplug-todo openplug-guard-list openplug-guard-guide">';
	foreach ( $steps as $id => $step ) {
		$state = $id === $now ? 'now' : $step['state'];
		echo '<li' . ( 'now' === $state ? ' aria-current="step"' : '' ) . '><span class="openplug-mood' . esc_attr( $moods[ $state ] ) . '">' . esc_html( $words[ $state ] ) . '</span><div><strong>' . esc_html( $step['title'] ) . '</strong>';
		if ( 'now' === $state ) {
			echo '<p>' . esc_html( $step['text'] ) . '</p>';
			call_user_func( __NAMESPACE__ . '\\guide_' . $id );
		}
		echo '</div>';
		if ( 'skipped' === $state ) {
			open_guide_form( 'again' );
			/* translators: %s: name of a step. */
			echo '<input type="hidden" name="step" value="' . esc_attr( $id ) . '"><button type="submit" class="button-link" aria-label="' . esc_attr( sprintf( __( 'Go back to: %s', 'openplug-guard' ), $step['title'] ) ) . '">' . esc_html__( 'Go back to it', 'openplug-guard' ) . '</button></form>';
		}
		echo '</li>';
	}
	echo '</ol>';
}

/**
 * Prints the end of a step: it was done, or it is left out.
 *
 * @param string $id   Step.
 * @param string $done Text of the button that says it is done, or empty when we notice by ourselves.
 */
function guide_next( $id, $done = '' ) {
	open_guide_form( 'step' );
	echo '<input type="hidden" name="step" value="' . esc_attr( $id ) . '">';
	if ( '' !== $done ) {
		echo '<button type="submit" class="button button-primary" name="state" value="done">' . esc_html( $done ) . '</button> ';
	}
	echo '<button type="submit" class="button-link" name="state" value="skipped">' . esc_html__( 'Skip this step', 'openplug-guard' ) . '</button></form>';
}

/**
 * Step: put everybody out.
 */
function guide_out() {
	echo '<div class="openplug-guard-save">';
	guide_button( 'out', __( 'Log out everybody but me', 'openplug-guard' ), '', ' button-primary' );
	guide_next( 'out' );
	echo '</div>';
}

/**
 * Step: your own password.
 */
function guide_me() {
	echo '<div class="openplug-guard-save"><a class="button button-primary" href="' . esc_url( admin_url( 'profile.php#password' ) ) . '">' . esc_html__( 'Open my profile', 'openplug-guard' ) . '</a>';
	guide_next( 'me' );
	echo '</div>';
}

/**
 * Step: the administrators.
 */
function guide_admins() {
	$month = time() - 30 * DAY_IN_SECONDS;
	$last  = last_logins();
	echo '<ul class="openplug-guard-people">';
	foreach ( array_filter( array_map( 'get_userdata', array_slice( administrators(), 0, 100 ) ) ) as $user ) {
		$since = strtotime( $user->user_registered . ' UTC' );
		$mine  = get_current_user_id() === $user->ID;
		/* translators: %s: date. */
		$text = $user->user_email . '. ' . sprintf( __( 'User since %s.', 'openplug-guard' ), wp_date( get_option( 'date_format' ), $since ) );
		if ( isset( $last[ $user->user_login ] ) ) {
			/* translators: %s: date and time. */
			$text .= ' ' . sprintf( __( 'Last login: %s.', 'openplug-guard' ), $last[ $user->user_login ] );
		}
		echo '<li><div><strong>' . esc_html( $user->user_login ) . '</strong>' . ( $mine ? ' <span class="openplug-tag">' . esc_html__( 'You', 'openplug-guard' ) . '</span>' : '' ) . ( $since > $month ? ' <span class="openplug-tag">' . esc_html__( 'New', 'openplug-guard' ) . '</span>' : '' ) . '<p>' . esc_html( $text ) . '</p></div>';
		if ( ! $mine && current_user_can( 'promote_user', $user->ID ) ) {
			open_guide_form( 'powers' );
			/* translators: %s: username. */
			echo '<input type="hidden" name="user" value="' . (int) $user->ID . '"><button type="submit" class="button" data-openplug-confirm="' . esc_attr( sprintf( __( 'Take every power away from %s? This user is logged out and can’t change anything any more. Pages and posts stay. You can give a role back in Users.', 'openplug-guard' ), $user->user_login ) ) . '" data-openplug-yes="' . esc_attr__( 'Take the powers away', 'openplug-guard' ) . '" aria-label="' . esc_attr( sprintf( __( 'Take the powers away from %s', 'openplug-guard' ), $user->user_login ) ) . '">' . esc_html__( 'Take the powers away', 'openplug-guard' ) . '</button></form>';
		}
		echo '</li>';
	}
	echo '</ul>';
	guide_next( 'admins', __( 'I know everybody left here', 'openplug-guard' ) );
}

/**
 * Last login of each administrator, from the list of activity.
 *
 * @return string[] Username => date.
 */
function last_logins() {
	global $wpdb;
	if ( ! get_option( 'openplug_guard_db' ) ) {
		return array();
	}
	$names = array_filter( wp_list_pluck( array_filter( array_map( 'get_userdata', array_slice( administrators(), 0, 100 ) ) ), 'user_login' ) );
	if ( ! $names ) {
		return array();
	}
	// phpcs:ignore WordPress.DB -- One placeholder for each name.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT username, MAX(created) AS created FROM %i WHERE event = %s AND username IN (' . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ') GROUP BY username', array_merge( array( table(), 'login' ), array_values( $names ) ) ) );
	return array_map(
		function ( $date ) {
			return get_date_from_gmt( $date, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		},
		wp_list_pluck( $rows, 'created', 'username' )
	);
}

/**
 * Who still has to be asked for a new password.
 *
 * @return \WP_User[]
 */
function left_to_ask() {
	$guide = guide();
	return array_filter(
		staff( array( 'number' => 2000 ) ),
		function ( $user ) use ( $guide ) {
			return get_current_user_id() !== $user->ID && ! in_array( $user->ID, isset( $guide['asked'] ) ? $guide['asked'] : array(), true ) && current_user_can( 'edit_user', $user->ID );
		}
	);
}

/**
 * Users with application passwords: they go on working after the password is changed.
 *
 * @return int[]
 */
function with_programs() {
	return array_filter(
		get_users(
			array(
				'meta_key'     => \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery -- Only in an emergency.
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => 500,
			)
		),
		function ( $id ) {
			return (bool) \WP_Application_Passwords::get_user_application_passwords( $id );
		}
	);
}

/**
 * Step: the passwords of the others, and those of programs.
 */
function guide_others() {
	$left     = count( left_to_ask() );
	$programs = with_programs();
	if ( ! $left ) {
		echo '<p>' . esc_html__( 'Everybody has been asked, or nobody else can change the site.', 'openplug-guard' ) . '</p>';
	} elseif ( ! is_proven() ) {
		echo '<p>' . esc_html__( 'We have not seen yet that emails from this site arrive. Who gets none can use “Lost your password?” on the login page, or you can set a password for them in Users.', 'openplug-guard' ) . '</p>';
	}
	if ( $programs ) {
		/* translators: %s: number of users. */
		echo '<p>' . esc_html( sprintf( _n( '%s user has application passwords: programs log in with them, and a new password does not stop them.', '%s users have application passwords: programs log in with them, and a new password does not stop them.', count( $programs ), 'openplug-guard' ), number_format_i18n( count( $programs ) ) ) ) . '</p>';
	}
	echo '<div class="openplug-guard-save">';
	if ( $left ) {
		/* translators: %s: number of people. */
		guide_button( 'ask', sprintf( _n( 'Ask %s person for a new password', 'Ask %s people for a new password', $left, 'openplug-guard' ), number_format_i18n( $left ) ), __( 'Their passwords stop working now, and they get an email with a link to choose a new one. Go on?', 'openplug-guard' ), ' button-primary' );
	}
	if ( $programs ) {
		guide_button( 'programs', __( 'Delete the application passwords', 'openplug-guard' ), __( 'Delete all the application passwords? Apps and services that connect to the site with one stop working, until you make a new one for each.', 'openplug-guard' ) );
	}
	guide_next( 'others', $left ? '' : __( 'Go on', 'openplug-guard' ) );
	echo '</div>';
}

/**
 * Step: the files.
 */
function guide_files() {
	$last = last_files();
	echo '<div class="openplug-guard-save">';
	if ( check_job() ) {
		echo '<a class="button button-primary" href="' . esc_url( page_url( 'files' ) . '#openplug-files' ) . '">' . esc_html__( 'It is being done: see how far it is', 'openplug-guard' ) . '</a>';
		guide_next( 'files' );
	} elseif ( $last && $last['time'] > guide()['time'] ) {
		$wrong = files_wrong( $last );
		/* translators: %s: number of files. */
		echo '<a class="button button-primary" href="' . esc_url( page_url( 'files' ) . '#openplug-files' ) . '">' . esc_html( sprintf( _n( 'Look at %s file', 'Look at %s files', $wrong, 'openplug-guard' ), number_format_i18n( $wrong ) ) ) . '</a>';
		guide_next( 'files', __( 'I have looked at them', 'openplug-guard' ) );
	} else {
		echo '<a class="button button-primary" href="' . esc_url( fix_url( 'files' ) ) . '">' . esc_html__( 'Check the files', 'openplug-guard' ) . '</a>';
		guide_next( 'files' );
	}
	echo '</div>';
}

/**
 * Step: updates.
 */
function guide_updates() {
	$waiting = updates_waiting();
	$holes   = is_asking() ? count( holes()['holes'] ) : 0;
	if ( $holes ) {
		/* translators: %s: number of plugins. */
		echo '<p><strong>' . esc_html( sprintf( _n( '%s plugin has a known hole.', '%s plugins have a known hole.', $holes, 'openplug-guard' ), number_format_i18n( $holes ) ) ) . '</strong> <a href="' . esc_url( page_url( 'files' ) . '#openplug-holes' ) . '">' . esc_html__( 'See what to do', 'openplug-guard' ) . '</a></p>';
	}
	echo '<div class="openplug-guard-save"><a class="button button-primary" href="' . esc_url( is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ) ) . '">';
	/* translators: %s: number of updates. */
	echo esc_html( $waiting ? sprintf( _n( 'Do %s update', 'Do %s updates', $waiting, 'openplug-guard' ), number_format_i18n( $waiting ) ) : __( 'Open Updates', 'openplug-guard' ) ) . '</a>';
	echo '<a class="button" href="' . esc_url( self_admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Open the plugins', 'openplug-guard' ) . '</a>';
	guide_next( 'updates', __( 'I have done what I could', 'openplug-guard' ) );
	echo '</div>';
}

/**
 * Step: what changed lately.
 */
function guide_look() {
	$parts = log_parts();
	$rows  = last_events( array_diff( array_merge( $parts['people'][1], $parts['site'][1], array( 'device_new' ) ), array( 'guide_started', 'password_asked', 'programs_out', 'powers_off', 'updated' ) ), 30, 30 );
	if ( $rows ) {
		echo '<ul class="openplug-guard-people">';
		foreach ( $rows as $row ) {
			echo '<li><div><strong>' . esc_html( sentence( $row ) ) . '</strong><p>' . esc_html( implode( ', ', array_filter( array( when( $row->created ), $row->username, $row->ip ) ) ) ) . '</p></div></li>';
		}
		echo '</ul>';
	} else {
		echo '<p>' . ( settings()->get( 'log' ) ? esc_html__( 'Nothing in the list of the last 30 days.', 'openplug-guard' ) : esc_html__( 'The list of activity is turned off, so we don’t know. Turn it on in the settings: next time it helps.', 'openplug-guard' ) ) . '</p>';
	}
	echo '<div class="openplug-guard-save"><a class="button" href="' . esc_url( page_url( 'log' ) ) . '">' . esc_html__( 'See the whole list', 'openplug-guard' ) . '</a>';
	guide_next( 'look', __( 'I have looked', 'openplug-guard' ) );
	echo '</div>';
}

/**
 * Step: what is not on the site.
 */
function guide_outside() {
	$todo = array(
		__( 'Change the password of your hosting, of FTP and of the database. After the one of the database, write the new one in wp-config.php: your hosting can help.', 'openplug-guard' ),
		__( 'Change the password of the email address of each administrator: who reads it can ask for a new password.', 'openplug-guard' ),
		__( 'Look at the computer you use for the site with an antivirus: sometimes the password is stolen there.', 'openplug-guard' ),
		__( 'Tell your hosting: they may see from where it happened.', 'openplug-guard' ),
		__( 'If people’s data may have been seen, such as orders or messages, the law can ask you to tell someone within days. In the European Union it is 72 hours: ask who follows you for privacy.', 'openplug-guard' ),
	);
	echo '<ul class="ul-disc"><li>' . implode( '</li><li>', array_map( 'esc_html', $todo ) ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Each line is escaped.
	guide_next( 'outside', __( 'I have done it', 'openplug-guard' ) );
}

/**
 * Takes every power away from a user, and every way to come in without a password.
 *
 * @param \WP_User $user User.
 */
function take_powers( $user ) {
	if ( is_multisite() && is_super_admin( $user->ID ) ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		revoke_super_admin( $user->ID );
	}
	$user->set_role( '' );
	$user->remove_all_caps(); // Those given one by one too.
	close_doors( $user->ID );
	record( 'powers_off', $user->user_login );
}

/**
 * Ends the logins of a user, and takes away what lets in without the password.
 *
 * @param int $user_id User ID.
 */
function close_doors( $user_id ) {
	\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	\WP_Application_Passwords::delete_all_application_passwords( $user_id );
	forget_trust( $user_id );
	if ( PASSKEYS ) {
		forget_keys( $user_id );
	}
}

/**
 * Makes the password of a user worthless, and sends the link to choose a new one. If the message does not leave,
 * the password stays as it was: nobody is left out without knowing.
 *
 * @param \WP_User $user User.
 * @return bool Whether it left.
 */
function ask_new_password( $user ) {
	global $wpdb;
	$old = $user->user_pass;
	wp_set_password( wp_generate_password( 40, true, true ), $user->ID ); // Before asking for the link, which this would cancel.
	if ( true !== retrieve_password( $user->user_login ) ) {
		$wpdb->update( $wpdb->users, array( 'user_pass' => $old ), array( 'ID' => $user->ID ) ); // phpcs:ignore WordPress.DB -- WordPress would hash it again.
		clean_user_cache( $user->ID );
		return false;
	}
	\WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
	if ( PASSKEYS ) {
		forget_keys( $user->ID );
	}
	record( 'password_asked', $user->user_login );
	return true;
}

/**
 * Goes back to the guide, with a message.
 *
 * @param string $message Message.
 * @param string $type    success, warning or error.
 */
function back_to_guide( $message = '', $type = 'success' ) {
	settings()->finish( 'check', $message, $type, array( 'guide' => 1 ) );
}

/**
 * Does what a button of the guide says.
 */
function handle_guide() {
	settings()->verify( 'openplug_guard_guide' );
	if ( ! can_use_guide() ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'openplug-guard' ), '', array( 'response' => 403 ) );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$what  = isset( $_POST['what'] ) ? sanitize_key( $_POST['what'] ) : '';
	$step  = isset( $_POST['step'] ) ? sanitize_key( $_POST['step'] ) : '';
	$state = isset( $_POST['state'] ) && 'done' === $_POST['state'] ? 'done' : 'skipped';
	$user  = isset( $_POST['user'] ) ? get_userdata( absint( $_POST['user'] ) ) : false;
	// phpcs:enable
	if ( 'start' === $what && ! guide() ) {
		update_guide(
			array(
				'time'  => time(),
				'user'  => get_current_user_id(),
				'done'  => array(),
				'asked' => array(),
			)
		);
		record( 'guide_started' );
		back_to_guide();
	}
	$guide = guide();
	if ( ! $guide ) {
		back_to_guide();
	}
	$done = function ( $id, $as = 'done' ) use ( $guide ) {
		update_guide( array( 'done' => array( $id => $as ) + $guide['done'] ) );
	};
	switch ( $what ) {
		case 'step':
			if ( isset( guide_steps()[ $step ] ) ) {
				$done( $step, $state );
			}
			back_to_guide();
			break;
		case 'again':
			unset( $guide['done'][ $step ] );
			update_guide( array( 'done' => $guide['done'] ) );
			back_to_guide();
			break;
		case 'out':
			end_other_sessions();
			forget_all_trust();
			if ( PASSKEYS ) {
				forget_all_keys(); // One of them can be of who got in.
			}
			record( 'all_logged_out' );
			$done( 'out' );
			back_to_guide( __( 'Done: only you are logged in.', 'openplug-guard' ) );
			break;
		case 'powers':
			if ( ! $user || get_current_user_id() === $user->ID || ! is_boss( $user ) || ! current_user_can( 'promote_user', $user->ID ) ) {
				back_to_guide( __( 'Nothing was changed.', 'openplug-guard' ), 'warning' );
			}
			take_powers( $user );
			/* translators: %s: username. */
			back_to_guide( sprintf( __( 'Done: %s can’t change anything any more.', 'openplug-guard' ), esc_html( $user->user_login ) ) );
			break;
		case 'ask':
			$until = microtime( true ) + 20;
			$sent  = 0;
			$not   = array();
			foreach ( left_to_ask() as $person ) {
				if ( microtime( true ) > $until ) {
					break;
				}
				if ( ask_new_password( $person ) ) {
					++$sent;
				} else {
					$not[] = $person->user_login;
				}
				$guide['asked'][] = $person->ID;
				update_guide( array( 'asked' => $guide['asked'] ) ); // One by one: if the server stops us, nobody is asked twice.
			}
			$left = count( left_to_ask() );
			/* translators: %s: number of people. */
			$say = sprintf( _n( '%s person was asked for a new password.', '%s people were asked for a new password.', $sent, 'openplug-guard' ), number_format_i18n( $sent ) );
			if ( $not ) {
				/* translators: %s: usernames. */
				$say .= ' ' . sprintf( __( 'WordPress could not write to these, so their passwords are still the old ones: %s. Set new ones for them in Users.', 'openplug-guard' ), esc_html( implode( ', ', array_slice( $not, 0, 20 ) ) ) );
			}
			if ( $left ) {
				$say .= ' ' . __( 'Press the button again for the others.', 'openplug-guard' );
			} elseif ( ! $not && ! with_programs() ) {
				$done( 'others' );
			}
			back_to_guide( $say, $not || $left ? 'warning' : 'success' );
			break;
		case 'programs':
			foreach ( with_programs() as $id ) {
				\WP_Application_Passwords::delete_all_application_passwords( (int) $id );
			}
			record( 'programs_out' );
			back_to_guide( __( 'Done: programs need a new password to come in.', 'openplug-guard' ) );
			break;
		case 'end':
			delete_option( 'openplug_guard_guide' );
			settings()->finish( '', __( 'The guide is closed. You can open it again at any time.', 'openplug-guard' ) );
			break;
	}
	back_to_guide( __( 'Nothing was changed.', 'openplug-guard' ), 'warning' );
}
