<?php
/**
 * The checkup: what protects the site, what is missing, and the button for each.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_guard_fix', __NAMESPACE__ . '\\handle_fix' );
add_action( 'openplug_guard_daily', __NAMESPACE__ . '\\look_at_home' );
add_action( 'openplug_guard_look', __NAMESPACE__ . '\\look_at_home' );
add_filter( 'site_status_tests', __NAMESPACE__ . '\\register_health_test' );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_notice' );

/**
 * Address that does one thing. It works from Home too.
 *
 * @param string $what See handle_fix().
 * @param array  $args More of the address, such as which file.
 * @return string
 */
function fix_url( $what, array $args = array() ) {
	return add_query_arg(
		array(
			'action'   => 'openplug_guard_fix',
			'what'     => $what,
			'_wpnonce' => wp_create_nonce( 'openplug_guard_fix_' . $what ),
		) + $args,
		admin_url( 'admin-post.php' )
	);
}

/**
 * The protections that matter for every site, each checked now.
 *
 * Each one has: on; title and text, for how it is now; and, when it is not on, state (bad, warning, off),
 * url and button; ask and yes when it must be asked first; easy when it can be turned on with the others.
 *
 * @return array[]
 */
function protections() {
	$items = array(
		'two_step' => check_two_step(),
		'limit'    => check_limit(),
		'stolen'   => check_passwords(),
		'names'    => check_names(),
		'register' => check_register(),
		'editor'   => check_editor(),
		'headers'  => check_headers(),
		'alerts'   => check_alerts(),
	);
	return is_keeper() ? $items + array(
		'holes' => check_holes(),
		'files' => check_last_files(),
	) : $items;
}

/**
 * Two-step verification of the administrators.
 *
 * @return array
 */
function check_two_step() {
	$all  = administrators();
	$with = array_filter( $all, __NAMESPACE__ . '\\user_secret' );
	$me   = get_current_user_id();
	$item = array(
		'on'    => $all && count( $with ) === count( $all ),
		'state' => 'warning',
		'title' => __( 'Administrators need their phone to get in', 'openplug-guard' ),
		'text'  => 1 === count( $all ) ? __( 'You have two-step verification: a stolen password is not enough.', 'openplug-guard' ) : __( 'All of them have two-step verification: a stolen password is not enough.', 'openplug-guard' ),
	);
	if ( $item['on'] ) {
		return $item;
	}
	if ( ! is_two_step() ) {
		$item['title']  = __( 'Two-step verification is turned off', 'openplug-guard' );
		$item['text']   = __( 'Nobody can use it. Turn it on, then set it up for you: it is the protection that counts most.', 'openplug-guard' );
		$item['url']    = fix_url( 'two_step' );
		$item['button'] = __( 'Turn it on', 'openplug-guard' );
		return $item;
	}
	if ( in_array( $me, $all, true ) && ! in_array( $me, $with, true ) ) {
		$item['title']  = __( 'Your password alone opens the site', 'openplug-guard' );
		$item['text']   = __( 'Add a code from your phone: a stolen password is not enough any more. It counts more than all the rest, and takes two minutes.', 'openplug-guard' );
		$item['url']    = two_step_url();
		$item['button'] = __( 'Set up two-step verification', 'openplug-guard' );
		return $item;
	}
	$names = array();
	foreach ( array_slice( array_diff( $all, $with ), 0, 5 ) as $id ) {
		$names[] = get_userdata( $id )->user_login;
	}
	$more = count( $all ) - count( $with ) - count( $names );
	/* translators: 1: number of administrators with it, 2: number of administrators. */
	$item['title'] = sprintf( __( '%1$s of %2$s administrators have two-step verification', 'openplug-guard' ), number_format_i18n( count( $with ) ), number_format_i18n( count( $all ) ) );
	/* translators: %s: usernames. */
	$item['text'] = sprintf( __( 'Missing: %s.', 'openplug-guard' ), implode( ', ', $names ) . ( $more ? '…' : '' ) );
	if ( in_array( 'administrator', (array) settings()->get( 'required' ), true ) ) {
		$item['text']  .= ' ' . __( 'The site asks them at their next visit to the dashboard. If one is not used any more, delete it.', 'openplug-guard' );
		$item['url']    = admin_url( 'users.php?role=administrator' );
		$item['button'] = __( 'See the administrators', 'openplug-guard' );
		return $item;
	}
	$item['url']    = fix_url( 'required' );
	$item['button'] = __( 'Ask them to set it up', 'openplug-guard' );
	$item['ask']    = __( 'Ask every administrator for two-step verification? Who does not have it yet will have to set it up at the next visit to the dashboard, before anything else. They need a phone.', 'openplug-guard' );
	$item['yes']    = __( 'Ask them', 'openplug-guard' );
	return $item;
}

/**
 * The limit to wrong passwords.
 *
 * @return array
 */
function check_limit() {
	$item = array(
		'on'     => (bool) settings()->get( 'limit' ),
		'state'  => 'warning',
		'title'  => __( 'Nobody can guess passwords without end', 'openplug-guard' ),
		/* translators: 1: number of mistakes, 2: number of minutes. */
		'text'   => sprintf( __( 'After %1$s wrong passwords, an address has to wait %2$s minutes.', 'openplug-guard' ), number_format_i18n( (int) settings()->get( 'attempts' ) ), number_format_i18n( (int) settings()->get( 'minutes' ) ) ),
		'url'    => fix_url( 'limit' ),
		'button' => __( 'Turn it on', 'openplug-guard' ),
		'easy'   => true,
	);
	if ( ! $item['on'] ) {
		$item['title'] = __( 'Anyone can try as many passwords as they like', 'openplug-guard' );
		$item['text']  = __( 'Programs try thousands of them. After a few mistakes, their address should have to wait.', 'openplug-guard' );
	} elseif ( seems_shared() ) {
		$item = array(
			'on'     => false,
			'state'  => 'warning',
			'title'  => __( 'Your visitors seem to share one address', 'openplug-guard' ),
			'text'   => __( 'The site is behind a proxy, so the mistakes of one person can lock out everybody. Say where the address comes from: if you don’t know, ask your hosting.', 'openplug-guard' ),
			'url'    => page_url( 'settings' ) . '#openplug-group-advanced',
			'button' => __( 'Choose it', 'openplug-guard' ),
		);
	}
	return $item;
}

/**
 * Whether stolen passwords are refused, and who still has one.
 *
 * @return array
 */
function check_passwords() {
	$item = array(
		'on'     => (bool) settings()->get( 'stolen' ),
		'state'  => 'off',
		'title'  => __( 'Stolen passwords are refused', 'openplug-guard' ),
		'text'   => __( 'Each new password is looked for in a public list. Those there were already, when who works on the site logs in.', 'openplug-guard' ),
		'url'    => fix_url( 'stolen_on' ),
		'button' => __( 'Refuse them', 'openplug-guard' ),
	);
	if ( ! $item['on'] ) {
		$item['title'] = __( 'A password stolen elsewhere can be used here', 'openplug-guard' );
		$item['text']  = __( 'They are in public lists, and programs try them first. We can refuse them.', 'openplug-guard' ) . ' ' . what_passwords_send();
		return $item;
	}
	$who = with_stolen_password();
	if ( ! $who ) {
		return $item;
	}
	$item['on']    = false;
	$item['state'] = array_filter( $who, __NAMESPACE__ . '\\is_boss' ) ? 'bad' : 'warning';
	/* translators: %s: number of people. */
	$item['title'] = sprintf( _n( '%s person who works on the site has a stolen password', '%s people who work on the site have a stolen password', count( $who ), 'openplug-guard' ), number_format_i18n( count( $who ) ) );
	/* translators: %s: usernames. */
	$item['text'] = sprintf( __( 'It is in the public lists, so anyone can try it: %s.', 'openplug-guard' ), implode( ', ', array_slice( wp_list_pluck( $who, 'user_login' ), 0, 5 ) ) . ( count( $who ) > 5 ? '…' : '' ) );
	if ( in_array( get_current_user_id(), wp_list_pluck( $who, 'ID' ), true ) ) {
		$item['title']  = __( 'Your password was stolen somewhere', 'openplug-guard' );
		$item['url']    = admin_url( 'profile.php#password' );
		$item['button'] = __( 'Choose a new one', 'openplug-guard' );
		return $item;
	}
	$item['url']    = fix_url( 'stolen_ask' );
	$item['button'] = __( 'Ask for a new one', 'openplug-guard' );
	$item['ask']    = __( 'Ask them for a new password? The one they have stops working now, and they get an email with a link to choose another.', 'openplug-guard' );
	$item['yes']    = __( 'Ask them', 'openplug-guard' );
	return $item;
}

/**
 * Whether usernames are given away.
 *
 * @return array
 */
function check_names() {
	$on = has( 'hints' ) && has( 'users' );
	return array(
		'on'     => $on,
		'state'  => 'off',
		'title'  => $on ? __( 'Usernames are not given away', 'openplug-guard' ) : __( 'The site tells who has an account', 'openplug-guard' ),
		'text'   => $on ? __( 'The login page does not say which ones exist, and WordPress does not list them to strangers.', 'openplug-guard' ) : __( 'With the right username, half of the work of who guesses is done.', 'openplug-guard' ),
		'url'    => fix_url( 'names' ),
		'button' => __( 'Hide them', 'openplug-guard' ),
		'easy'   => true,
	);
}

/**
 * What strangers get by registering.
 *
 * @return array
 */
function check_register() {
	$open  = (bool) get_option( 'users_can_register' );
	$name  = (string) get_option( 'default_role' );
	$role  = get_role( $name );
	$can   = function ( $power ) use ( $role ) {
		return $role && $role->has_cap( $power );
	};
	$worst = $can( 'manage_options' ) || $can( 'promote_users' ) || $can( 'edit_users' );
	$some  = $worst || $can( 'publish_posts' ) || $can( 'edit_others_posts' ) || $can( 'edit_pages' );
	$names = wp_roles()->get_names();
	$label = isset( $names[ $name ] ) ? translate_user_role( $names[ $name ] ) : $name;
	return array(
		'on'     => ! $open || ! $some,
		'state'  => $worst ? 'bad' : 'warning',
		'title'  => $open && $some ? __( 'Who registers gets powers on the site', 'openplug-guard' ) : __( 'Strangers get no powers', 'openplug-guard' ),
		/* translators: %s: name of a role. */
		'text'   => $open ? sprintf( __( 'Anyone can register, and becomes: %s.', 'openplug-guard' ), $label ) . ( $some ? ' ' . __( 'That is enough to change what visitors read, or more.', 'openplug-guard' ) : '' ) : __( 'Nobody can register by themselves.', 'openplug-guard' ),
		'url'    => fix_url( 'register' ),
		'button' => __( 'Make them subscribers', 'openplug-guard' ),
		'ask'    => __( 'From now on, make who registers a subscriber, who can only read? People who registered already keep the role they have: look at them in Users.', 'openplug-guard' ),
		'yes'    => __( 'Make them subscribers', 'openplug-guard' ),
	);
}

/**
 * The editor of the files in the dashboard.
 *
 * @return array
 */
function check_editor() {
	$off  = ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
	$item = array(
		'on'     => $off,
		'state'  => 'off',
		'title'  => $off ? __( 'Code can’t be changed from the dashboard', 'openplug-guard' ) : __( 'Code can be changed from the dashboard', 'openplug-guard' ),
		'text'   => $off ? __( 'The editor of theme and plugin files is off.', 'openplug-guard' ) : __( 'It is the first thing an intruder looks for. You hardly ever need it.', 'openplug-guard' ),
		'url'    => fix_url( 'editor' ),
		'button' => __( 'Turn the editor off', 'openplug-guard' ),
		'easy'   => true,
	);
	if ( ! $off && defined( 'DISALLOW_FILE_EDIT' ) && has( 'editor' ) && ! is_off() ) {
		$item['text']   = __( 'It is off in our settings, but a line in wp-config.php keeps it on: take out DISALLOW_FILE_EDIT.', 'openplug-guard' );
		$item['url']    = 'https://developer.wordpress.org/advanced-administration/wordpress/wp-config/#disable-the-plugin-and-theme-file-editor';
		$item['button'] = __( 'About that line', 'openplug-guard' );
		$item['easy']   = false;
	}
	return $item;
}

/**
 * The rules for browsers: chosen, and really seen on the home page.
 *
 * @return array
 */
function check_headers() {
	$on   = has( 'nosniff', 'headers' ) && has( 'frame', 'headers' );
	$home = last_look();
	$item = array(
		'on'     => $on && 'yes' === $home['seen'],
		'state'  => 'off',
		'title'  => __( 'Browsers know how to protect your visitors', 'openplug-guard' ),
		'text'   => __( 'Other sites can’t put yours in a frame to steal clicks. We looked at your home page, and the rules are there.', 'openplug-guard' ),
		'url'    => fix_url( 'headers' ),
		'button' => __( 'Turn it on', 'openplug-guard' ),
		'easy'   => ! $on,
	);
	if ( $item['on'] ) {
		return $item;
	}
	if ( ! $on ) {
		$item['title'] = __( 'Browsers have no rules to protect your visitors', 'openplug-guard' );
		$item['text']  = __( 'Another site could show yours in a frame, and steal the clicks.', 'openplug-guard' );
		return $item;
	}
	$item['url']    = fix_url( 'look' );
	$item['button'] = __( 'Look again', 'openplug-guard' );
	if ( 'no' === $home['seen'] ) {
		$item['title'] = __( 'Your home page arrives without the rules for browsers', 'openplug-guard' );
		$item['text']  = __( 'They are on, but something takes them away, often a page cache. Empty the cache, then look again.', 'openplug-guard' );
	} else {
		$item['title'] = __( 'We could not see whether the rules for browsers arrive', 'openplug-guard' );
		$item['text']  = __( 'They are on, but the site could not open its own home page to look. Some hosting companies do not allow it: then there is nothing to do.', 'openplug-guard' );
	}
	return $item;
}

/**
 * What the last look at the home page saw, if it still counts.
 *
 * @return array{seen:string,time:int}
 */
function last_look() {
	$home = get_option( 'openplug_guard_home' );
	return is_array( $home ) && isset( $home['seen'], $home['time'] ) && $home['time'] > time() - 3 * DAY_IN_SECONDS ? $home : array(
		'seen' => '',
		'time' => 0,
	);
}

/**
 * Whether the owner hears about what matters.
 *
 * @return array
 */
function check_alerts() {
	$chosen = (array) settings()->get( 'alerts' );
	$post   = post();
	$to     = Suite::address();
	$item   = array(
		'on'     => $chosen && is_proven(),
		'state'  => 'off',
		'title'  => __( 'You hear about what matters', 'openplug-guard' ),
		/* translators: %s: email address. */
		'text'   => sprintf( __( 'We write to %s, only about: ', 'openplug-guard' ), $to ) . implode( ', ', array_intersect_key( alert_names(), array_flip( $chosen ) ) ) . '.',
		'url'    => fix_url( 'alerts' ),
		'button' => __( 'Write to me', 'openplug-guard' ),
	);
	if ( $item['on'] ) {
		return $item;
	}
	if ( ! $chosen ) {
		$item['title'] = __( 'Nobody tells you when something happens', 'openplug-guard' );
		/* translators: %s: email address. */
		$item['text'] = sprintf( __( 'We can write to %s when there is a new administrator, a login of an administrator from a new device, or files that changed. Nothing else.', 'openplug-guard' ), $to ) . ' ' . __( 'The files are checked once a week.', 'openplug-guard' ) . ' ' . what_check_sends();
		return $item;
	}
	$item['state']  = 'warning';
	$item['button'] = __( 'Send it again', 'openplug-guard' );
	if ( $post['failed'] ) {
		$item['title'] = __( 'Our messages do not leave', 'openplug-guard' );
		/* translators: %s: email address. */
		$item['text'] = sprintf( __( 'WordPress could not send the last one to %s, so an alert would not reach you. Check that the site can send email, then try again.', 'openplug-guard' ), $to );
	} else {
		$item['title'] = __( 'Do our messages arrive?', 'openplug-guard' );
		/* translators: %s: email address. */
		$item['text'] = sprintf( __( 'We wrote to %s: press the button in that message, and we know. Nothing there, not even in the spam folder? Then an alert would not reach you.', 'openplug-guard' ), '' !== $post['to'] ? $post['to'] : $to );
		if ( '' !== $post['to'] && $post['to'] !== $to ) {
			/* translators: %s: email address. */
			$item['text'] = sprintf( __( 'The messages go to a new address now, %s. Try it once.', 'openplug-guard' ), $to );
		}
	}
	return $item;
}

/**
 * What we can write about.
 *
 * @return string[]
 */
function alert_names() {
	return array(
		'admin'  => __( 'a new administrator', 'openplug-guard' ),
		'device' => __( 'a login of an administrator from a new device', 'openplug-guard' ),
		'files'  => __( 'files that changed', 'openplug-guard' ),
	);
}

/**
 * Plugins with known holes.
 *
 * @return array
 */
function check_holes() {
	$item = array(
		'on'     => false,
		'state'  => 'off',
		'title'  => __( 'Nobody checks your plugins for known holes', 'openplug-guard' ),
		'text'   => __( 'Old plugins are a main way in. We can ask a public list about yours: first read what is sent.', 'openplug-guard' ),
		'url'    => page_url( 'files' ) . '#openplug-holes',
		'button' => __( 'Read, then choose', 'openplug-guard' ),
	);
	if ( ! is_asking() ) {
		return $item;
	}
	$now = holes();
	if ( $now['holes'] ) {
		$say            = about_hole( $now['holes'][0] );
		$item['state']  = 'bad';
		$item['title']  = $say['title'];
		$item['text']   = $say['text'];
		$item['url']    = $say['url'];
		$item['button'] = $say['button'];
		if ( count( $now['holes'] ) > 1 ) {
			/* translators: %s: number of plugins. */
			$item['title']  = sprintf( __( '%s plugins have a known hole', 'openplug-guard' ), number_format_i18n( count( $now['holes'] ) ) );
			$item['text']   = implode( ', ', wp_list_pluck( $now['holes'], 'name' ) ) . '.';
			$item['url']    = page_url( 'files' ) . '#openplug-holes';
			$item['button'] = __( 'See what to do', 'openplug-guard' );
		}
		return $item;
	}
	$item['button'] = __( 'Ask again', 'openplug-guard' );
	$item['url']    = fix_url( 'ask' );
	if ( $now['silent'] ) {
		$item['state'] = 'warning';
		$item['title'] = __( 'Some of your plugins could not be checked', 'openplug-guard' );
		/* translators: 1: number of plugins without an answer, 2: number of plugins. */
		$item['text'] = sprintf( __( 'No answer lately about %1$s of %2$s plugins, so we can’t say how they are. We try again by ourselves.', 'openplug-guard' ), number_format_i18n( count( $now['silent'] ) ), number_format_i18n( $now['total'] ) );
		return $item;
	}
	if ( $now['gone'] ) {
		$item['state'] = 'warning';
		/* translators: %s: name of a plugin. */
		$item['title']  = sprintf( __( '%s is not on WordPress.org any more', 'openplug-guard' ), $now['gone'][0]['name'] );
		$item['text']   = __( 'It was removed, so it gets no more updates, not even for its security. Look for another one.', 'openplug-guard' );
		$item['url']    = page_url( 'files' ) . '#openplug-holes';
		$item['button'] = __( 'See what to do', 'openplug-guard' );
		return $item;
	}
	$item['on']    = $now['total'] > 0;
	$item['title'] = $item['on'] ? __( 'No known hole in your plugins', 'openplug-guard' ) : __( 'None of your plugins is on WordPress.org', 'openplug-guard' );
	/* translators: 1: number of plugins, 2: time, such as 2 hours. */
	$item['text'] = $item['on'] ? sprintf( __( '%1$s plugins checked. The oldest answer is of %2$s ago.', 'openplug-guard' ), number_format_i18n( $now['total'] - count( $now['unknown'] ) ), human_time_diff( $now['time'] ) ) : __( 'So the public list can’t say anything about them.', 'openplug-guard' );
	$others       = count( $now['not'] ) + count( $now['unknown'] );
	if ( $others && $item['on'] ) {
		/* translators: %s: number of plugins. */
		$item['text'] .= ' ' . sprintf( _n( '%s more can’t be checked.', '%s more can’t be checked.', $others, 'openplug-guard' ), number_format_i18n( $others ) );
	}
	return $item;
}

/**
 * The files, at the last check.
 *
 * @return array
 */
function check_last_files() {
	$last = last_files();
	$item = array(
		'on'     => false,
		'state'  => 'off',
		'title'  => __( 'The files were not checked lately', 'openplug-guard' ),
		'text'   => __( 'Who gets in often changes them, to come back. We compare WordPress, plugins and themes with the ones that were published. It takes some minutes and changes nothing.', 'openplug-guard' ) . ' ' . what_check_sends(),
		'url'    => fix_url( 'files' ),
		'button' => __( 'Check them now', 'openplug-guard' ),
	);
	if ( ! $last && check_job() ) {
		$item['title']  = __( 'The files are being checked', 'openplug-guard' );
		$item['text']   = __( 'It goes on by itself, also with the page closed.', 'openplug-guard' );
		$item['url']    = page_url( 'files' ) . '#openplug-files';
		$item['button'] = __( 'See how far it is', 'openplug-guard' );
		return $item;
	}
	if ( ! $last ) {
		return $item;
	}
	$wrong = files_wrong( $last );
	if ( $wrong ) {
		$item['state'] = $last['changed'] || $last['missing'] ? 'bad' : 'warning';
		/* translators: %s: number of files. */
		$item['title']  = sprintf( _n( '%s file needs a look', '%s files need a look', $wrong, 'openplug-guard' ), number_format_i18n( $wrong ) );
		$item['text']   = __( 'They are not as they were published, or nobody published them.', 'openplug-guard' );
		$item['url']    = page_url( 'files' ) . '#openplug-files';
		$item['button'] = __( 'See which', 'openplug-guard' );
		return $item;
	}
	if ( $last['time'] < time() - 30 * DAY_IN_SECONDS || ! isset( $last['areas']['core'] ) ) {
		return $item;
	}
	$item['on']    = true;
	$item['title'] = __( 'The files are as they were published', 'openplug-guard' );
	/* translators: %s: time, such as 2 hours. */
	$item['text'] = sprintf( __( 'Checked %s ago.', 'openplug-guard' ), human_time_diff( $last['time'] ) ) . ' ' . ( is_watching() ? __( 'We check again every week.', 'openplug-guard' ) : __( 'It counts for 30 days. If you let us write to you, we check every week.', 'openplug-guard' ) );
	return $item;
}

/**
 * Two more, good for some sites and bad for others. They are not counted, and never turned on together with the rest.
 *
 * @return array[]
 */
function extras() {
	$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && 'https' === wp_parse_url( site_url(), PHP_URL_SCHEME ) && is_ssl();
	$items = array(
		'xmlrpc' => array(
			'on'     => has( 'xmlrpc' ),
			'title'  => __( 'Close XML-RPC, an old door for programs', 'openplug-guard' ),
			'text'   => has( 'xmlrpc' ) ? __( 'It is closed. If an app or a plugin that connects to the site stops working, open it again in the settings.', 'openplug-guard' ) : __( 'Careful: some apps and plugins still come in from there, such as the WordPress app on a phone. If one stops working, open it again in the settings.', 'openplug-guard' ),
			'url'    => fix_url( 'xmlrpc' ),
			'button' => __( 'Close it', 'openplug-guard' ),
			'ask'    => __( 'Close XML-RPC? Apps and plugins that connect to the site that way will stop working. You can open it again in the settings.', 'openplug-guard' ),
			'yes'    => __( 'Close it', 'openplug-guard' ),
		),
		'hsts'   => array(
			'on'     => has( 'hsts', 'headers' ) && $https,
			'title'  => __( 'Tell browsers to use only HTTPS, for a year', 'openplug-guard' ),
			'text'   => __( 'Careful: browsers remember it even if you turn it off. If one day HTTPS stops working, for a year who was here before can’t open the site.', 'openplug-guard' ),
			'url'    => fix_url( 'hsts' ),
			'button' => __( 'Turn it on', 'openplug-guard' ),
			'ask'    => __( 'Use only HTTPS for a year? You can’t take it back: browsers remember it even after you turn it off. Go on only if every page already opens with HTTPS, and you will keep it.', 'openplug-guard' ),
			'yes'    => __( 'Turn it on for a year', 'openplug-guard' ),
		),
	);
	if ( $items['hsts']['on'] ) {
		$items['hsts']['text'] = __( 'It is on. Keep HTTPS working: browsers remember this for a year.', 'openplug-guard' );
	} elseif ( ! $https ) {
		$items['hsts']['state']  = 'warning';
		$items['hsts']['title']  = __( 'Use HTTPS on the whole site', 'openplug-guard' );
		$items['hsts']['text']   = __( 'Without it, passwords travel in the open. Your hosting can turn it on, often for free. Site Health says how the site is.', 'openplug-guard' );
		$items['hsts']['url']    = admin_url( 'site-health.php' );
		$items['hsts']['button'] = __( 'Open Site Health', 'openplug-guard' );
		unset( $items['hsts']['ask'] );
	}
	return $items;
}

/**
 * Protections that are missing, the most important first.
 *
 * @return array[]
 */
function missing() {
	$weight  = array(
		'bad'     => 0,
		'warning' => 1,
		'off'     => 2,
	);
	$missing = wp_list_filter( protections(), array( 'on' => false ) );
	uasort(
		$missing,
		function ( $a, $b ) use ( $weight ) {
			return $weight[ $a['state'] ] <=> $weight[ $b['state'] ];
		}
	);
	return $missing;
}

/**
 * What is wrong, without what is only a good idea.
 *
 * @return array[]
 */
function problems() {
	return is_off() ? array(
		array(
			'state' => 'warning',
			'title' => __( 'All protections are off', 'openplug-guard' ),
			'text'  => __( 'The line OPENPLUG_GUARD_OFF in wp-config.php stops them. When you are back in, take it out.', 'openplug-guard' ),
		),
	) : array_values(
		array_filter(
			missing(),
			function ( $item ) {
				return 'off' !== $item['state'];
			}
		)
	);
}

/**
 * How the site is, for Home and for the page.
 *
 * @return array
 */
function overview() {
	$counts  = counts();
	$missing = missing();
	$total   = count( protections() );
	$now     = array(
		'state'  => 'good',
		/* translators: 1: number of protections in place, 2: number of protections. */
		'title'  => sprintf( __( '%1$s of %2$s protections in place', 'openplug-guard' ), number_format_i18n( $total - count( $missing ) ), number_format_i18n( $total ) ),
		'text'   => '',
		'number' => settings()->get( 'log' ) ? number_format_i18n( isset( $counts['login_failed'] ) ? $counts['login_failed'] : 0 ) : '',
		'label'  => __( 'failed logins in 7 days', 'openplug-guard' ),
		'todo'   => array(),
	);
	if ( is_off() ) {
		$now['state'] = 'warning';
		$now['title'] = __( 'All protections are off', 'openplug-guard' );
		$now['todo']  = array(
			array(
				'state'  => 'warning',
				'title'  => $now['title'],
				'text'   => problems()[0]['text'],
				'url'    => page_url(),
				'button' => __( 'See why', 'openplug-guard' ),
			),
		);
		return $now;
	}
	foreach ( $missing as $id => $item ) {
		// What must be asked first is asked on our page, beside its reason.
		$now['todo'][ $id ] = array(
			'state'  => $item['state'],
			'title'  => $item['title'],
			'text'   => $item['text'],
			'url'    => isset( $item['ask'] ) ? page_url() : $item['url'],
			'button' => isset( $item['ask'] ) ? __( 'See what to do', 'openplug-guard' ) : $item['button'],
		);
	}
	if ( $missing ) {
		$now['state'] = reset( $missing )['state'];
	}
	return $now;
}

/**
 * Does what a button says, and says what happened.
 */
function handle_fix() {
	$what = isset( $_GET['what'] ) ? sanitize_key( $_GET['what'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- It is the name of the nonce, checked in the next line.
	settings()->verify( 'openplug_guard_fix_' . $what );
	$add  = function ( $group, array $names ) {
		settings()->update( array( $group => array_values( array_unique( array_merge( (array) settings()->get( $group ), $names ) ) ) ) );
	};
	$easy = array(
		'limit'   => function () {
			settings()->update( array( 'limit' => 1 ) );
		},
		'names'   => function () use ( $add ) {
			$add( 'harden', array( 'hints', 'users' ) );
		},
		'editor'  => function () use ( $add ) {
			$add( 'harden', array( 'editor' ) );
		},
		'headers' => function () use ( $add ) {
			$add( 'headers', array( 'nosniff', 'frame', 'referrer' ) );
		},
	);
	if ( isset( $easy[ $what ] ) ) {
		$easy[ $what ]();
		'headers' === $what && look_at_home();
		settings()->finish( '', __( 'Done.', 'openplug-guard' ) );
	}
	switch ( $what ) {
		case 'easy':
			$done = wp_list_filter( missing(), array( 'easy' => true ) );
			foreach ( array_intersect_key( $easy, $done ) as $job ) {
				$job();
			}
			isset( $done['headers'] ) && look_at_home();
			/* translators: %s: number of protections. */
			settings()->finish( '', sprintf( _n( '%s protection turned on.', '%s protections turned on.', count( $done ), 'openplug-guard' ), number_format_i18n( count( $done ) ) ) );
			break;
		case 'two_step':
			settings()->update( array( 'two_step' => 1 ) );
			settings()->finish( '', __( 'Done. Now set it up for you.', 'openplug-guard' ) );
			break;
		case 'required':
			if ( '' === user_secret( get_current_user_id() ) ) {
				settings()->finish( '', __( 'First set it up for you.', 'openplug-guard' ), 'warning' );
			}
			$add( 'required', array( 'administrator' ) );
			settings()->finish( '', __( 'Done. The other administrators are asked at their next visit to the dashboard.', 'openplug-guard' ) );
			break;
		case 'stolen_on':
			settings()->update( array( 'stolen' => 1 ) );
			settings()->finish( '', __( 'Done. New passwords are looked at from now on, and those of who works on the site at their next login.', 'openplug-guard' ) );
			break;
		case 'stolen_ask':
			$sent = 0;
			$not  = array();
			foreach ( array_slice( with_stolen_password(), 0, 20 ) as $user ) {
				if ( get_current_user_id() === $user->ID || ! current_user_can( 'edit_user', $user->ID ) ) {
					continue;
				}
				if ( ask_new_password( $user ) ) {
					++$sent;
					History::way();
				} else {
					$not[] = $user->user_login;
				}
			}
			/* translators: %s: number of people. */
			$say = sprintf( _n( '%s person was asked for a new password.', '%s people were asked for a new password.', $sent, 'openplug-guard' ), number_format_i18n( $sent ) );
			if ( $not ) {
				/* translators: %s: usernames. */
				$say .= ' ' . sprintf( __( 'WordPress could not write to these, so their passwords are still the old ones: %s. Set new ones for them in Users.', 'openplug-guard' ), esc_html( implode( ', ', $not ) ) );
			}
			settings()->finish( '', $say, $not ? 'warning' : 'success' );
			break;
		case 'block':
			$ip = isset( $_GET['ip'] ) && is_string( $_GET['ip'] ) ? sanitize_text_field( wp_unslash( $_GET['ip'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
			finish_block( $ip, 'log' );
			break;
		case 'register':
			update_option( 'default_role', 'subscriber' );
			History::way();
			settings()->finish( '', __( 'Done. Who registers from now on can only read.', 'openplug-guard' ) );
			break;
		case 'xmlrpc':
			$add( 'harden', array( 'xmlrpc' ) );
			settings()->finish( '', __( 'XML-RPC is closed.', 'openplug-guard' ) );
			break;
		case 'hsts':
			if ( ! is_ssl() || 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
				settings()->finish( '', __( 'The site does not use HTTPS everywhere yet, so nothing was changed.', 'openplug-guard' ), 'warning' );
			}
			$add( 'headers', array( 'hsts' ) );
			settings()->finish( '', __( 'Browsers will use only HTTPS for your site.', 'openplug-guard' ) );
			break;
		case 'look':
			$seen = look_at_home();
			if ( 'yes' === $seen ) {
				settings()->finish( '', __( 'The rules are there now.', 'openplug-guard' ) );
			}
			settings()->finish( '', 'no' === $seen ? __( 'The home page still arrives without the rules.', 'openplug-guard' ) : __( 'The site could not open its own home page, so we can’t tell. Your hosting may not allow it.', 'openplug-guard' ), 'warning' );
			break;
		case 'alerts':
			if ( ! within( 'proofs', 10, HOUR_IN_SECONDS ) ) {
				settings()->finish( '', __( 'Many messages left already. Wait an hour, then try again.', 'openplug-guard' ), 'warning' );
			}
			$asked = post()['asked'];
			if ( ! settings()->get( 'alerts' ) ) {
				settings()->update( array( 'alerts' => array_keys( alert_names() ) ) );
			}
			if ( post()['asked'] === $asked ) {
				prove_post(); // Not sent by the change of the settings.
			}
			if ( post()['failed'] ) {
				settings()->finish( '', __( 'WordPress could not send the message, so alerts would not reach you. Check that the site can send email, then try again.', 'openplug-guard' ), 'error' );
			}
			/* translators: %s: email address. */
			settings()->finish( '', sprintf( __( 'We wrote to %s. Press the button in that message, so we know that it arrives.', 'openplug-guard' ), Suite::address() ) );
			break;
		case 'files':
			if ( ! is_keeper() ) {
				settings()->finish( '' );
			}
			start_check();
			settings()->finish( 'files' );
			break;
		case 'files_stop':
			if ( is_keeper() ) {
				stop_check();
			}
			settings()->finish( 'files', __( 'Stopped. The result of the check before stays.', 'openplug-guard' ) );
			break;
		case 'known':
			$last  = last_files();
			$one   = isset( $_GET['file'] ) ? sanitize_key( $_GET['file'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
			$known = (array) get_option( 'openplug_guard_known', array() );
			foreach ( $last ? array( 'changed', 'missing', 'extra' ) : array() as $kind ) {
				foreach ( $last[ $kind ] as $file ) {
					if ( '' === $one || file_code( $file ) === $one ) {
						$known[ $file ] = file_mark( $file, $kind );
					}
				}
			}
			update_option( 'openplug_guard_known', array_slice( $known, -2000, null, true ), false );
			settings()->finish( 'files', __( 'Noted. We tell you only if one of them changes again, or if there are others.', 'openplug-guard' ) );
			break;
		case 'repair':
		case 'undo':
			$code = isset( $_GET['file'] ) ? sanitize_key( $_GET['file'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
			if ( ! can_see_files() || ! wp_is_file_mod_allowed( 'openplug_guard' ) ) {
				settings()->finish( 'files', __( 'Files can’t be changed from here: ask who looks after the site.', 'openplug-guard' ), 'error' );
			}
			$file = 'repair' === $what ? find_file( $code ) : null;
			if ( 'undo' === $what ) {
				$state = undo_repair( $code );
				settings()->finish( 'files', is_wp_error( $state ) ? $state->get_error_message() : __( 'The old file is back.', 'openplug-guard' ), is_wp_error( $state ) ? 'error' : 'success' );
			}
			if ( ! $file ) {
				settings()->finish( 'files', __( 'This file is not in the last check any more. Check again.', 'openplug-guard' ), 'warning' );
			}
			$state = repair_file( $file );
			/* translators: %s: name of a file. */
			settings()->finish( 'files', is_wp_error( $state ) ? $state->get_error_message() : sprintf( __( '%s is as it was published. The version there was before is kept for 30 days.', 'openplug-guard' ), esc_html( $file['name'] ) ), is_wp_error( $state ) ? 'error' : 'success' );
			break;
		case 'repair_all':
			$state = can_see_files() ? repair_files() : array(
				'done'  => 0,
				'left'  => 0,
				'error' => '',
			);
			/* translators: %s: number of files. */
			$say = sprintf( _n( '%s file is as it was published again.', '%s files are as they were published again.', $state['done'], 'openplug-guard' ), number_format_i18n( $state['done'] ) );
			if ( $state['left'] ) {
				/* translators: %s: number of files. */
				$say .= ' ' . sprintf( _n( '%s is left.', '%s are left.', $state['left'], 'openplug-guard' ), number_format_i18n( $state['left'] ) ) . ' ' . ( '' !== $state['error'] ? $state['error'] : __( 'Press the button again to go on.', 'openplug-guard' ) );
			}
			settings()->finish( 'files', $say, $state['left'] ? 'warning' : 'success' );
			break;
		case 'ask':
		case 'ask_on':
			if ( ! is_keeper() ) {
				settings()->finish( '' );
			}
			if ( 'ask_on' === $what ) {
				settings()->update( array( 'holes' => 1 ) );
			}
			$came = ask_holes( 'ask' === $what );
			$now  = holes();
			if ( $now['holes'] ) {
				/* translators: %s: number of plugins. */
				settings()->finish( 'files', sprintf( _n( '%s plugin has a known hole.', '%s plugins have a known hole.', count( $now['holes'] ), 'openplug-guard' ), number_format_i18n( count( $now['holes'] ) ) ), 'warning' );
			}
			if ( ! $came || $now['silent'] ) {
				settings()->finish( 'files', $came ? __( 'The first answers are here. The others arrive in the next minutes.', 'openplug-guard' ) : __( 'The service did not answer about all the plugins. We try again by ourselves in some hours.', 'openplug-guard' ), 'warning' );
			}
			settings()->finish( 'files', __( 'Asked. No known hole in the plugins the list knows.', 'openplug-guard' ) );
			break;
		case 'ask_off':
			settings()->update( array( 'holes' => 0 ) );
			delete_option( 'openplug_guard_holes' );
			settings()->finish( 'files', __( 'Turned off. Nothing is asked any more, and the answers are deleted.', 'openplug-guard' ) );
			break;
	}
	settings()->finish( '', __( 'Nothing was changed.', 'openplug-guard' ), 'warning' );
}

/**
 * Opens the home page as a visitor, on this same site, to see whether the rules for browsers arrive. A page cache can lose them.
 *
 * @return string yes, no, or empty when the page did not open.
 */
function look_at_home() {
	$answer = wp_remote_get(
		home_url( '/' ),
		array(
			'timeout'    => 5,
			'user-agent' => our_name(),
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'  => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions
		)
	);
	$header = function ( $name ) use ( $answer ) {
		return implode( ' ', (array) wp_remote_retrieve_header( $answer, $name ) );
	};
	$seen   = '';
	if ( 200 === wp_remote_retrieve_response_code( $answer ) ) {
		$frame = '' !== $header( 'x-frame-options' ) || false !== strpos( $header( 'content-security-policy' ), 'frame-ancestors' );
		$seen  = $frame && '' !== $header( 'x-content-type-options' ) ? 'yes' : 'no';
	}
	update_option(
		'openplug_guard_home',
		array(
			'seen' => $seen,
			'time' => time(),
		),
		false
	);
	return $seen;
}

/**
 * Tells on the Dashboard what can't wait. It goes away when it is solved.
 */
function print_notice() {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	foreach ( wp_list_filter( problems(), array( 'state' => 'bad' ) ) as $problem ) {
		printf( '<div class="notice notice-error"><p><strong>%s</strong><br>%s <a href="%s">%s</a></p></div>', esc_html( $problem['title'] ), esc_html( $problem['text'] ), esc_url( isset( $problem['ask'] ) ? page_url() : $problem['url'] ), esc_html( isset( $problem['ask'] ) ? __( 'See what to do', 'openplug-guard' ) : $problem['button'] ) );
	}
}

/**
 * Adds a test to Site Health.
 *
 * @param array $tests Tests.
 * @return array
 */
function register_health_test( $tests ) {
	$tests['direct']['openplug_guard'] = array(
		'label' => __( 'Security', 'openplug-guard' ),
		'test'  => __NAMESPACE__ . '\\health_test',
	);
	return $tests;
}

/**
 * Test of Site Health.
 *
 * @return array
 */
function health_test() {
	$problems = problems();
	$first    = $problems ? $problems[0] : null;
	return array(
		'label'       => $first ? $first['title'] : overview()['title'],
		'status'      => ! $first ? 'good' : ( 'bad' === $first['state'] ? 'critical' : 'recommended' ),
		'badge'       => array(
			'label' => __( 'Security', 'openplug-guard' ),
			'color' => 'blue',
		),
		'description' => $first ? '<p>' . implode( '</p><p>', array_map( 'esc_html', wp_list_pluck( $problems, 'text' ) ) ) . '</p>' : '<p>' . esc_html__( 'The checkup of the login, the files and the plugins found nothing that can’t wait.', 'openplug-guard' ) . '</p>',
		'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( page_url() ), esc_html__( 'See the checkup', 'openplug-guard' ) ),
		'test'        => 'openplug_guard',
	);
}
