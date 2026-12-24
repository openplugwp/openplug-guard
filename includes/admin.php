<?php
/**
 * The page: checkup, activity, checks and settings.
 *
 * @package OpenPlug\Guard
 */

namespace OpenPlug\Guard;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_guard_unlock', __NAMESPACE__ . '\\handle_unlock' );
add_action( 'admin_post_openplug_guard_log_out', __NAMESPACE__ . '\\handle_log_out' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue' );

/**
 * Loads the style of the page, and the script that shows how far a check is.
 */
function enqueue() {
	if ( settings()->is_here() ) {
		wp_enqueue_style( 'openplug-guard', plugins_url( 'assets/admin.css', __DIR__ ), array(), VERSION );
		wp_enqueue_script( 'openplug-guard-progress', plugins_url( 'includes/progress.js', __DIR__ ), array(), VERSION, true );
	}
}

/**
 * Describes the settings page.
 *
 * @return array
 */
function settings_page() {
	$limit = array( 'limit' => array( 1 ) );
	$log   = array( 'log' => array( 1 ) );
	return array(
		'name'     => 'OPGuard',
		'title'    => __( 'Security', 'openplug-guard' ),
		'menu'     => __( 'Security', 'openplug-guard' ),
		'intro'    => esc_html__( 'Says how well your site is protected, and turns on what is missing.', 'openplug-guard' ),
		'load'     => __NAMESPACE__ . '\\open_page',
		'overview' => __NAMESPACE__ . '\\overview',
		'setup'    => setup_steps(),
		'tabs'     => array(
			'check'    => array(
				'title'  => __( 'Checkup', 'openplug-guard' ),
				'render' => __NAMESPACE__ . '\\render_checkup',
			),
			'log'      => array(
				'title'  => __( 'Activity', 'openplug-guard' ),
				'render' => __NAMESPACE__ . '\\render_log',
			),
			'files'    => array(
				'title'  => __( 'Plugins and files', 'openplug-guard' ),
				'render' => __NAMESPACE__ . '\\render_checks',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-guard' ),
				'sections' => array(
					array(
						'id'     => 'limit',
						'title'  => __( 'Wrong passwords', 'openplug-guard' ),
						'text'   => __( 'Programs try thousands of passwords. After a few mistakes, their address has to wait.', 'openplug-guard' ),
						'fields' => array(
							'limit'    => array(
								'type'  => 'checkbox',
								'label' => __( 'Lock out', 'openplug-guard' ),
								'text'  => __( 'Stop addresses that keep getting the password wrong', 'openplug-guard' ),
							),
							'attempts' => array(
								'type'  => 'number',
								'label' => __( 'Mistakes allowed', 'openplug-guard' ),
								'after' => __( 'attempts', 'openplug-guard' ),
								'min'   => 2,
								'max'   => 50,
								'when'  => $limit,
							),
							'minutes'  => array(
								'type'  => 'number',
								'label' => __( 'Length of the lock', 'openplug-guard' ),
								'after' => __( 'minutes', 'openplug-guard' ),
								'min'   => 1,
								'max'   => 1440,
								'help'  => __( 'After three locks in a day, it becomes 24 hours.', 'openplug-guard' ),
								'when'  => $limit,
							),
							'allow'    => array(
								'type'  => 'lines',
								'label' => __( 'Addresses never locked', 'openplug-guard' ),
								/* translators: %s: IP address. */
								'help'  => sprintf( __( 'One IP address per line. Yours is %s.', 'openplug-guard' ), '<code>' . esc_html( ip() ) . '</code>' ),
								'when'  => $limit,
							),
							'block'    => array(
								'type'     => 'lines',
								'label'    => __( 'Addresses that never get in', 'openplug-guard' ),
								'sanitize' => __NAMESPACE__ . '\\clean_blocked',
								/* translators: %s: example of a range of addresses. */
								'help'     => sprintf( __( 'One per line. They can read the site, but not log in. For a group of them write %s. You can add one with a button from the list of activity.', 'openplug-guard' ), '<code>203.0.113.0/24</code>' ),
							),
						),
					),
					array(
						'id'     => 'stolen',
						'title'  => __( 'Stolen passwords', 'openplug-guard' ),
						'text'   => esc_html( __( 'Passwords stolen from other sites are in public lists, and programs try them first. This refuses them.', 'openplug-guard' ) ),
						'fields' => array(
							'stolen' => array(
								'type'  => 'checkbox',
								'local' => true, // A yes is for one site.
								'label' => __( 'Refuse stolen passwords', 'openplug-guard' ),
								'text'  => __( 'Look for each new password in the public list of haveibeenpwned.com', 'openplug-guard' ),
								'help'  => esc_html( what_passwords_send() . ' ' . __( 'The passwords there are now are looked at when who works on the site logs in. If the service does not answer, the password is accepted.', 'openplug-guard' ) ),
							),
						),
					),
					array(
						'id'     => 'two-step',
						'title'  => __( 'Two-step verification', 'openplug-guard' ),
						'text'   => __( 'After the password, a code from an app on the phone. A stolen password is not enough any more.', 'openplug-guard' ),
						'fields' => array(
							'two_step' => array(
								'type'  => 'checkbox',
								'label' => __( 'Two-step verification', 'openplug-guard' ),
								'text'  => __( 'Let users turn it on in their own profile', 'openplug-guard' ),
							),
							'remember' => array(
								'type'  => 'checkbox',
								'label' => __( 'Known devices', 'openplug-guard' ),
								'text'  => __( 'Let people choose not to be asked for the code again on a device for 30 days', 'openplug-guard' ),
								'help'  => __( 'They choose at login, and can change their mind in their profile. A new password ends it. Turn it off if people use shared computers.', 'openplug-guard' ),
								'when'  => array( 'two_step' => array( 1 ) ),
							),
							'required' => array(
								'type'    => 'checks',
								'label'   => __( 'Required for', 'openplug-guard' ),
								'options' => array_map( 'translate_user_role', wp_roles()->get_names() ),
								'help'    => __( 'Until they set it up, they can’t open the rest of the dashboard. A good choice for administrators.', 'openplug-guard' ),
								'when'    => array( 'two_step' => array( 1 ) ),
							),
						),
					),
					array(
						'id'     => 'tell',
						'title'  => __( 'Write to me', 'openplug-guard' ),
						/* translators: 1: email address, 2: address of Home. */
						'text'   => sprintf( __( 'An email only when it matters, to %1$s. The address is the same for all these plugins: <a href="%2$s">change it in Home</a>, where you can also ask for a summary every week.', 'openplug-guard' ), '<strong>' . esc_html( Suite::address() ) . '</strong>', esc_url( admin_url( 'admin.php?page=openplug' ) ) ),
						'fields' => array(
							'alerts' => array(
								'type'    => 'checks',
								'local'   => true, // On another site the messages must be seen to arrive again.
								'label'   => __( 'Write when there is', 'openplug-guard' ),
								'options' => array(
									'admin'  => array( __( 'A new administrator', 'openplug-guard' ), __( 'Also when a plugin, or someone in the database, made it.', 'openplug-guard' ) ),
									'device' => array( __( 'A login of an administrator from a new device', 'openplug-guard' ), __( 'Each browser is new once. To recognize it, it gets a cookie.', 'openplug-guard' ) ),
									'files'  => array( __( 'Files that changed', 'openplug-guard' ), __( 'Of WordPress, plugins and themes, once a week.', 'openplug-guard' ) . ' ' . what_check_sends() ),
								),
								'help'    => __( 'When you turn them on, we send a message with a button to press, so we know that they arrive. Failed logins never send an email.', 'openplug-guard' ),
							),
						),
					),
					array(
						'id'     => 'holes',
						'title'  => __( 'Known holes in plugins', 'openplug-guard' ),
						/* translators: %s: address of the tab. */
						'text'   => sprintf( __( 'Tells you when a plugin has a hole that everybody knows, and which version solves it. <a href="%s">Read exactly what is sent</a>', 'openplug-guard' ), esc_url( page_url( 'files' ) . '#openplug-holes' ) ),
						'fields' => array(
							'holes' => array(
								'type'  => 'checkbox',
								'local' => true, // A yes is for one site.
								'label' => __( 'Ask about my plugins', 'openplug-guard' ),
								'text'  => __( 'Once a day, send the names of the folders of my plugins to wpvulnerability.net', 'openplug-guard' ),
								'help'  => __( 'Not the address of the site, nor the versions. A free service, not ours.', 'openplug-guard' ),
							),
						),
					),
					array(
						'id'     => 'doors',
						'title'  => __( 'Doors to close', 'openplug-guard' ),
						'text'   => __( 'What WordPress leaves open and most sites don\'t need.', 'openplug-guard' ),
						'fields' => array(
							'harden' => array(
								'type'    => 'checks',
								'label'   => __( 'In WordPress', 'openplug-guard' ),
								'options' => array(
									'hints'         => array( __( 'Don\'t say whether the username or the password was wrong', 'openplug-guard' ), __( 'Who asks for a new password always gets the same answer too.', 'openplug-guard' ) ),
									'users'         => array( __( 'Don\'t list usernames to people who don\'t work on the site', 'openplug-guard' ), __( 'The WordPress sitemap goes on without the pages of the authors.', 'openplug-guard' ) ),
									'editor'        => __( 'Turn off the theme and plugin file editor', 'openplug-guard' ),
									'version'       => __( 'Don\'t show the WordPress version', 'openplug-guard' ),
									'xmlrpc'        => array( __( 'Turn off XML-RPC and pingbacks', 'openplug-guard' ), __( 'Some apps and plugins use it. If one stops working, leave it on.', 'openplug-guard' ) ),
									'app_passwords' => array( __( 'Turn off application passwords', 'openplug-guard' ), __( 'Other programs use them to connect to the site.', 'openplug-guard' ) ),
								),
							),
						),
					),
					array(
						'id'     => 'headers',
						'title'  => __( 'Rules for browsers', 'openplug-guard' ),
						'text'   => __( 'Sent with every page, to protect who visits it.', 'openplug-guard' ),
						'fields' => array(
							'headers' => array(
								'type'    => 'checks',
								'label'   => __( 'Security headers', 'openplug-guard' ),
								'options' => array(
									'nosniff'     => __( 'Browsers must not guess file types', 'openplug-guard' ),
									'frame'       => array( __( 'Other sites cannot show yours in a frame', 'openplug-guard' ), __( 'Posts can still be embedded the WordPress way.', 'openplug-guard' ) ),
									'referrer'    => __( 'Other sites see only your domain in the referrer', 'openplug-guard' ),
									'permissions' => array( __( 'No camera, microphone or location', 'openplug-guard' ), __( 'Not if a page of yours asks for them, as some maps do.', 'openplug-guard' ) ),
									'hsts'        => array( __( 'Always HTTPS, for a year', 'openplug-guard' ), __( 'Browsers remember it even if you turn it off. Only if HTTPS already works everywhere.', 'openplug-guard' ) ),
								),
							),
						),
					),
					array(
						'id'     => 'log',
						'title'  => __( 'Activity list', 'openplug-guard' ),
						'text'   => __( 'Logins and important changes, to understand what happened.', 'openplug-guard' ),
						'fields' => array(
							'log'    => array(
								'type'  => 'checkbox',
								'label' => __( 'Keep the list', 'openplug-guard' ),
								'text'  => __( 'Write down logins and important changes', 'openplug-guard' ),
							),
							'log_ip' => array(
								'type'  => 'checkbox',
								'label' => __( 'Full IP addresses', 'openplug-guard' ),
								'text'  => __( 'Keep them whole', 'openplug-guard' ),
								'help'  => __( 'They are personal data. If off, the last part is removed.', 'openplug-guard' ),
								'when'  => $log,
							),
							'days'   => array(
								'type'  => 'number',
								'label' => __( 'Delete events after', 'openplug-guard' ),
								'after' => __( 'days', 'openplug-guard' ),
								'min'   => 0,
								'max'   => 3650,
								'help'  => __( '0: they stay for good. In any case, no more than 50,000 for each kind of event.', 'openplug-guard' ),
								'when'  => $log,
							),
						),
					),
					array(
						'id'     => 'advanced',
						'title'  => __( 'Advanced', 'openplug-guard' ),
						'text'   => __( 'For sites behind a proxy. Cloudflare is recognized by itself.', 'openplug-guard' ),
						'closed' => true,
						'fields' => array(
							'ip_source' => array(
								'type'    => 'radio',
								'local'   => true, // Another site can have another hosting.
								'label'   => __( 'Address of the visitor', 'openplug-guard' ),
								'options' => array(
									'REMOTE_ADDR'           => array( __( 'From the connection', 'openplug-guard' ), __( 'Right for most sites. We look through Cloudflare, and through the proxy of the hosting.', 'openplug-guard' ) ),
									'HTTP_CF_CONNECTING_IP' => array( __( 'From Cloudflare, always', 'openplug-guard' ), __( 'For when there is one more proxy between Cloudflare and the site.', 'openplug-guard' ) ),
									'HTTP_X_FORWARDED_FOR'  => __( 'From another proxy (X-Forwarded-For)', 'openplug-guard' ),
								),
								'help'    => __( 'Change it only if your site is behind that service. Otherwise people could write a false address, and lock out others.', 'openplug-guard' ),
							),
						),
					),
				),
			),
		),
	);
}

/**
 * Deletes rows of the log.
 */
function handle_log() {
	global $wpdb;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! isset( $_GET['tab'] ) || 'log' !== $_GET['tab'] ) {
		return;
	}
	require_once __DIR__ . '/table.php';
	$request = Table::bulk_request();
	if ( ! $request || 'delete' !== $request[0] ) {
		return;
	}
	foreach ( $request[1] as $id ) {
		$wpdb->delete( table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
	}
	settings()->finish( 'log', __( 'Deleted.', 'openplug-guard' ) );
}

/**
 * Before the page is printed: what the list of activity asks, and a look at the home page when the last one is old.
 */
function open_page() {
	if ( last_look()['time'] < time() - DAY_IN_SECONDS && ! is_off() && has( 'frame', 'headers' ) ) {
		look_at_home();
	}
	handle_log();
}

/**
 * Prints one line of the checkup: how it is, why, and the button that solves it.
 *
 * @param array $item One of protections() or extras().
 */
function render_line( array $item ) {
	$words = array(
		'bad'     => __( 'Now', 'openplug-guard' ),
		'warning' => __( 'Soon', 'openplug-guard' ),
		'off'     => __( 'If you like', 'openplug-guard' ),
	);
	$state = isset( $item['state'] ) ? $item['state'] : 'off';
	echo '<li><span class="openplug-mood openplug-' . esc_attr( $item['on'] ? 'good' : $state ) . '">' . esc_html( $item['on'] ? __( 'In place', 'openplug-guard' ) : $words[ $state ] ) . '</span><div><strong>' . esc_html( $item['title'] ) . '</strong><p>' . esc_html( $item['text'] ) . '</p></div>';
	if ( ! $item['on'] ) {
		render_button( $item );
	}
	echo '</li>';
}

/**
 * Prints the button of a line. What must be asked first is asked.
 *
 * @param array  $item  See render_line().
 * @param string $class More classes.
 */
function render_button( array $item, $class = '' ) {
	echo '<a class="button' . esc_attr( $class ) . '" href="' . esc_url( $item['url'] ) . '"' . ( isset( $item['ask'] ) ? ' data-openplug-confirm="' . esc_attr( $item['ask'] ) . '" data-openplug-yes="' . esc_attr( $item['yes'] ) . '"' : '' ) . '>' . esc_html( $item['button'] ) . '</a>';
}

/**
 * Prints the checkup: how many protections there are, what to do first, then each one.
 */
function render_checkup() {
	// phpcs:ignore WordPress.Security.NonceVerification -- Only what to show.
	if ( isset( $_GET['guide'] ) && can_use_guide() ) {
		render_guide();
		return;
	}
	$now     = overview();
	$missing = missing();
	$first   = $missing ? reset( $missing ) : null;
	$easy    = wp_list_filter( $missing, array( 'easy' => true ) );
	$counts  = counts();
	$admins  = administrators();
	$with    = count( array_filter( $admins, __NAMESPACE__ . '\\user_secret' ) );
	$locked  = can_see_locked() ? locked() : array();
	$count   = function ( $event ) use ( $counts ) {
		return settings()->get( 'log' ) ? number_format_i18n( isset( $counts[ $event ] ) ? $counts[ $event ] : 0 ) : __( 'Not recorded', 'openplug-guard' );
	};
	$facts   = array(
		__( 'Failed logins in 7 days', 'openplug-guard' ) => $count( 'login_failed' ),
		__( 'Locked out now', 'openplug-guard' )          => number_format_i18n( count( $locked ) ),
		/* translators: 1: administrators with it, 2: all administrators. */
		__( 'Administrators with two-step verification', 'openplug-guard' ) => is_two_step() ? sprintf( __( '%1$s of %2$s', 'openplug-guard' ), number_format_i18n( $with ), number_format_i18n( count( $admins ) ) ) : __( 'Turned off', 'openplug-guard' ),
	);
	if ( ! can_see_locked() ) {
		unset( $facts[ __( 'Locked out now', 'openplug-guard' ) ] );
	}
	if ( is_off() ) {
		settings()->status(
			'warning',
			$now['title'],
			__( 'The line <code>OPENPLUG_GUARD_OFF</code> in wp-config.php stops them, to let you back in. Put right what kept you out, then take the line out: until then nothing protects the login.', 'openplug-guard' ),
			$facts,
			function () {
				echo '<a class="button button-primary" href="' . esc_url( two_step_url() ) . '">' . esc_html__( 'Open two-step verification', 'openplug-guard' ) . '</a>';
			}
		);
		render_guide_offer();
		return;
	}
	if ( $first ) {
		/* translators: %s: what is missing. */
		$text = esc_html( sprintf( __( 'Start with this one: “%s”.', 'openplug-guard' ), $first['title'] ) );
	} else {
		$text = esc_html__( 'Nothing is missing from this list. What it does not see is written under it.', 'openplug-guard' );
	}
	settings()->status(
		$now['state'],
		$now['title'],
		$text,
		$facts,
		$first ? function () use ( $first, $easy ) {
			render_button( $first, ' button-primary' );
			if ( count( $easy ) > 1 ) {
				/* translators: %s: number of protections. */
				echo '<a class="button" href="' . esc_url( fix_url( 'easy' ) ) . '">' . esc_html( sprintf( __( 'Turn on the %s that need nothing from you', 'openplug-guard' ), number_format_i18n( count( $easy ) ) ) ) . '</a>';
			}
		} : null
	);
	render_guide_offer();
	if ( $locked ) {
		render_locked( $locked );
	}
	echo '<h2 class="openplug-list-title">' . esc_html__( 'Your protections', 'openplug-guard' ) . '</h2><ul class="card openplug-panel openplug-todo openplug-guard-list">';
	array_map( __NAMESPACE__ . '\\render_line', $missing + protections() );
	echo '</ul>';
	settings()->open_panel( __( 'What this checkup does not see', 'openplug-guard' ), __( 'Malware in plugins and themes that do not come from wordpress.org, and in the database. Holes nobody has reported yet, and those of themes. The security of your hosting and of your email. Passwords you use elsewhere too. Backups: without a recent one, nothing here can bring the site back.', 'openplug-guard' ) );
	settings()->close_panel();
	echo '<h2 class="openplug-list-title">' . esc_html__( 'Good for some sites, not for all', 'openplug-guard' ) . '</h2><ul class="card openplug-panel openplug-todo openplug-guard-list">';
	array_map( __NAMESPACE__ . '\\render_line', extras() );
	echo '</ul>';
}

/**
 * Who can see and end the locks. In a network they are of all the sites.
 *
 * @return bool
 */
function can_see_locked() {
	return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
}

/**
 * Prints who is locked out now.
 *
 * @param array[] $locked As locked().
 */
function render_locked( array $locked ) {
	settings()->open_panel( __( 'Locked out now', 'openplug-guard' ), __( 'After too many wrong passwords, they have to wait. If it is someone you know, let them try again.', 'openplug-guard' ) );
	echo '<ul class="openplug-guard-locked">';
	foreach ( array_slice( $locked, 0, 50, true ) as $key => $lock ) {
		$code = '' === $lock['ip'];
		$who  = $code ? $lock['name'] : $lock['ip'];
		/* translators: %s: length of time, such as 15 minutes. */
		$wait = sprintf( __( 'For %s more.', 'openplug-guard' ), human_time_diff( time(), $lock['until'] ) );
		if ( $code ) {
			$about = __( 'Too many wrong codes. The backup codes still work. If it was not this person, someone knows the password.', 'openplug-guard' );
		} else {
			/* translators: %s: username. */
			$about = '' === $lock['name'] ? '' : sprintf( __( 'Tried the name “%s”.', 'openplug-guard' ), $lock['name'] );
		}
		echo '<li><div><strong>' . esc_html( $who ) . '</strong>' . ( ! $code && counter_of( $lock['ip'] ) === counter( ip() ) ? ' <span class="openplug-tag">' . esc_html__( 'You', 'openplug-guard' ) . '</span>' : '' ) . '<p>' . esc_html( trim( $about . ' ' . $wait ) ) . '</p></div>';
		settings()->open_form( 'openplug_guard_unlock' );
		/* translators: %s: address or username. */
		echo '<input type="hidden" name="lock" value="' . esc_attr( $key ) . '"><button type="submit" class="button" name="do" value="once" aria-label="' . esc_attr( sprintf( __( 'Unlock %s', 'openplug-guard' ), $who ) ) . '">' . esc_html__( 'Unlock', 'openplug-guard' ) . '</button> ';
		if ( ! $code && settings()->get( 'log_ip' ) ) {
			/* translators: %s: IP address. */
			echo '<button type="submit" class="button-link" name="do" value="always" data-openplug-confirm="' . esc_attr( sprintf( __( 'Never lock %s again? Whoever is on that connection can try passwords without end. Do it only for a place you know, such as your office.', 'openplug-guard' ), $who ) ) . '" data-openplug-yes="' . esc_attr__( 'Never lock it', 'openplug-guard' ) . '">' . esc_html__( 'Never lock this address', 'openplug-guard' ) . '</button>';
		}
		if ( ! $code && '' === why_not_block( $lock['ip'] ) && settings()->get( 'log_ip' ) ) {
			echo ' <button type="submit" class="button-link" name="do" value="never" data-openplug-confirm="' . esc_attr( block_question( $who ) ) . '" data-openplug-yes="' . esc_attr__( 'Never let it in', 'openplug-guard' ) . '">' . esc_html__( 'Never let it in', 'openplug-guard' ) . '</button>';
		}
		echo '</form></li>';
	}
	if ( count( $locked ) > 50 ) {
		/* translators: %s: number. */
		echo '<li><p>' . esc_html( sprintf( __( 'And %s more, locked before these. It looks like an attack: they are being stopped.', 'openplug-guard' ), number_format_i18n( count( $locked ) - 50 ) ) ) . '</p></li>';
	}
	echo '</ul>';
	settings()->close_panel();
}

/**
 * What we ask before an address is blocked.
 *
 * @param string $ip Address.
 * @return string
 */
function block_question( $ip ) {
	/* translators: %s: IP address. */
	return sprintf( __( 'Never let %s in? Whoever is on that connection can’t log in any more, until you take it off the list in the settings. Addresses change hands: do it for one that insists, not for each one you see.', 'openplug-guard' ), $ip );
}

/**
 * Counter of a written address, which can be short.
 *
 * @param string $ip Address.
 * @return string
 */
function counter_of( $ip ) {
	return filter_var( $ip, FILTER_VALIDATE_IP ) ? counter( $ip ) : '';
}

/**
 * Blocks an address, and says what happened.
 *
 * @param string $ip  Address.
 * @param string $tab Where to go back.
 */
function finish_block( $ip, $tab ) {
	$why = block_address( $ip );
	/* translators: %s: IP address. */
	settings()->finish( $tab, '' !== $why ? esc_html( $why ) : sprintf( __( 'Done: nobody can log in from %s. You find it in the settings, under “Wrong passwords”.', 'openplug-guard' ), esc_html( $ip ) ), '' !== $why ? 'warning' : 'success' );
}

/**
 * Lets someone try again, once or always. Or never.
 */
function handle_unlock() {
	settings()->verify( 'openplug_guard_unlock' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$key    = isset( $_POST['lock'] ) ? sanitize_key( $_POST['lock'] ) : '';
	$always = isset( $_POST['do'] ) && 'always' === $_POST['do'];
	$never  = isset( $_POST['do'] ) && 'never' === $_POST['do'];
	// phpcs:enable
	$locked = can_see_locked() ? locked() : array();
	if ( ! isset( $locked[ $key ] ) ) {
		settings()->finish( '', __( 'This lock is over already.', 'openplug-guard' ) );
	}
	$lock = $locked[ $key ];
	if ( $never && settings()->get( 'log_ip' ) ) {
		finish_block( $lock['ip'], '' );
	}
	unlock( $key );
	History::way();
	record( 'unlocked', '' !== $lock['ip'] ? $lock['ip'] : $lock['name'] );
	if ( $always && settings()->get( 'log_ip' ) && filter_var( $lock['ip'], FILTER_VALIDATE_IP ) ) {
		settings()->update( array( 'allow' => array_values( array_unique( array_merge( (array) settings()->get( 'allow' ), array( $lock['ip'] ) ) ) ) ) );
		/* translators: %s: IP address. */
		settings()->finish( '', sprintf( __( '%s is never locked from now on. You can change it in the settings.', 'openplug-guard' ), esc_html( $lock['ip'] ) ) );
	}
	/* translators: %s: address or username. */
	settings()->finish( '', sprintf( __( 'Done: %s can log in again, with the right password.', 'openplug-guard' ), esc_html( '' !== $lock['ip'] ? $lock['ip'] : $lock['name'] ) ) );
}

/**
 * Prints who is logged in and can change the site.
 */
function render_logged_in() {
	if ( ! current_user_can( 'list_users' ) ) {
		return;
	}
	$list = logged_in();
	settings()->open_panel( __( 'Logged in now', 'openplug-guard' ), can_see_sessions() ? __( 'Who can change the site. WordPress keeps people logged in for two days, or two weeks if they ask, so not all of them are in front of the screen. If you don’t know a device, log it out and change that password.', 'openplug-guard' ) : __( 'Another plugin keeps the logins in its own place, so we can’t list them.', 'openplug-guard' ) );
	echo '<ul class="openplug-guard-devices">';
	foreach ( array_slice( $list, 0, 50 ) as $place => $session ) {
		if ( 6 === $place ) {
			/* translators: %s: number. */
			echo '</ul><details class="openplug-guard-names openplug-guard-more"><summary>' . esc_html( sprintf( __( 'Show %s more', 'openplug-guard' ), number_format_i18n( count( $list ) - 6 ) ) ) . '</summary><ul class="openplug-guard-devices">';
		}
		$user = $session['user'];
		$text = array( $session['device'], $session['ip'] );
		if ( $session['login'] ) {
			/* translators: %s: time, such as "2 hours". */
			$text[] = sprintf( __( 'since %s ago', 'openplug-guard' ), human_time_diff( $session['login'] ) );
		}
		echo '<li><div><strong>' . esc_html( $user->display_name ) . '</strong> (' . esc_html( $user->user_login ) . ')' . ( is_boss( $user ) ? ' <span class="openplug-tag">' . esc_html__( 'Administrator', 'openplug-guard' ) . '</span>' : '' ) . ( $session['here'] ? ' <span class="openplug-tag">' . esc_html__( 'You, here', 'openplug-guard' ) . '</span>' : '' ) . '<p>' . esc_html( implode( ', ', array_filter( $text ) ) ) . '</p></div>';
		if ( ! $session['here'] && current_user_can( 'edit_user', $user->ID ) ) {
			settings()->open_form( 'openplug_guard_log_out' );
			/* translators: 1: username, 2: device, such as Chrome on Mac. */
			echo '<input type="hidden" name="user" value="' . (int) $user->ID . '"><input type="hidden" name="session" value="' . esc_attr( $session['key'] ) . '"><button type="submit" class="button" aria-label="' . esc_attr( sprintf( __( 'Log out %1$s, %2$s', 'openplug-guard' ), $user->user_login, $session['device'] ) ) . '">' . esc_html__( 'Log out', 'openplug-guard' ) . '</button></form>';
		}
		echo '</li>';
	}
	if ( ! $list && can_see_sessions() ) {
		echo '<li><p>' . esc_html__( 'Nobody that WordPress knows of.', 'openplug-guard' ) . '</p></li>';
	}
	echo '</ul>' . ( count( $list ) > 6 ? '</details>' : '' );
	if ( can_end_all() ) {
		echo '<div class="openplug-body openplug-guard-save">';
		settings()->open_form( 'openplug_guard_log_out' );
		echo '<button type="submit" class="button" name="user" value="all" data-openplug-confirm="' . esc_attr__( 'Log out everybody but you? Customers and readers with an account too. They can log in again with their password; what they were writing and had not saved can be lost.', 'openplug-guard' ) . '" data-openplug-yes="' . esc_attr__( 'Log them out', 'openplug-guard' ) . '">' . esc_html__( 'Log out everybody but me', 'openplug-guard' ) . '</button></form>';
		if ( can_use_guide() ) {
			echo '<a class="button" href="' . esc_url( guide_url() ) . '">' . esc_html__( 'I think someone got in', 'openplug-guard' ) . '</a>';
		}
		echo '</div>';
	}
	settings()->close_panel();
}

/**
 * Logs someone out, or everybody.
 */
function handle_log_out() {
	settings()->verify( 'openplug_guard_log_out' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$all = isset( $_POST['user'] ) && 'all' === $_POST['user'];
	$id  = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
	$key = isset( $_POST['session'] ) ? sanitize_key( $_POST['session'] ) : '';
	// phpcs:enable
	if ( $all && can_end_all() ) {
		end_other_sessions();
		History::way();
		record( 'all_logged_out' );
		settings()->finish( 'log', __( 'Done: only you are logged in.', 'openplug-guard' ) );
	}
	$user = $id && current_user_can( 'edit_user', $id ) ? get_userdata( $id ) : false;
	if ( ! $user || ! end_session( $id, $key ) ) {
		settings()->finish( 'log', __( 'This login is over already.', 'openplug-guard' ) );
	}
	record( 'logged_out', $user->user_login );
	History::way();
	/* translators: %s: username. */
	settings()->finish( 'log', sprintf( __( 'Done: %s has to type the password again there. If it was not this person, set a new password too.', 'openplug-guard' ), esc_html( $user->user_login ) ) );
}

/**
 * Prints the list of what happened.
 */
function render_log() {
	require_once __DIR__ . '/table.php';
	render_logged_in();
	echo '<h2 class="openplug-list-title">' . esc_html__( 'What happened', 'openplug-guard' ) . '</h2>';
	if ( ! settings()->get( 'log' ) ) {
		/* translators: %s: address of the settings. */
		echo '<p>' . wp_kses_post( sprintf( __( 'Nothing new is written down. <a href="%s">Turn the list on in the settings</a>', 'openplug-guard' ), esc_url( settings()->url( 'settings' ) ) ) ) . '</p>';
	}
	$parts = log_parts();
	$part  = isset( $_GET['show'] ) ? sanitize_key( $_GET['show'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Only what to show.
	$part  = isset( $parts[ $part ] ) ? $part : '';
	$pills = '';
	foreach ( $parts as $name => $about ) {
		$pills .= sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( settings()->url( 'log', '' === $name ? array() : array( 'show' => $name ) ) ), $name === $part ? ' aria-current="page"' : '', esc_html( $about[0] ) );
	}
	$table = new Table(
		array(
			'table'    => table(),
			'url'      => settings()->url( 'log', '' === $part ? array() : array( 'show' => $part ) ),
			'where'    => where_events( $parts[ $part ][1] ),
			'columns'  => array(
				'event'    => __( 'What', 'openplug-guard' ),
				'created'  => __( 'When', 'openplug-guard' ),
				'username' => __( 'Username', 'openplug-guard' ),
				'ip'       => __( 'From', 'openplug-guard' ),
			),
			'sortable' => array( 'username', 'ip', 'created' ),
			'search'   => array( 'detail', 'username', 'ip' ),
			'views'    => '<ul class="openplug-pills">' . $pills . '</ul>',
			'order'    => 'created',
			'bulk'     => array( 'delete' => __( 'Delete', 'openplug-guard' ) ),
			'empty'    => 'attempts' === $part ? __( 'Nobody was kept out. Wrong passwords will be here.', 'openplug-guard' ) : __( 'Nothing yet. Logins and important changes will be here.', 'openplug-guard' ),
			'cell'     => function ( $row, $column ) {
				if ( 'event' === $column ) {
					$text = esc_html( sentence( $row ) );
					if ( ! in_array( $row->event, array( 'login', 'login_failed', 'locked', 'code_failed', 'code_locked', 'device_new' ), true ) || ! settings()->get( 'log_ip' ) || ! filter_var( $row->ip, FILTER_VALIDATE_IP ) ) {
						return $text;
					}
					if ( is_blocked( $row->ip ) ) {
						return $text . ' <span class="openplug-tag">' . esc_html__( 'Never gets in now', 'openplug-guard' ) . '</span>';
					}
					return '' !== why_not_block( $row->ip ) ? $text : array(
						$text,
						array( 'block' => '<a href="' . esc_url( fix_url( 'block', array( 'ip' => rawurlencode( $row->ip ) ) ) ) . '" data-openplug-confirm="' . esc_attr( block_question( $row->ip ) ) . '" data-openplug-yes="' . esc_attr__( 'Never let it in', 'openplug-guard' ) . '">' . esc_html__( 'Never let this address in', 'openplug-guard' ) . '</a>' ),
					);
				}
				return 'created' === $column ? esc_html( when( $row->created ) ) : null;
			},
		)
	);
	$table->show();
}

/**
 * Prints what is known about plugins and files.
 */
function render_checks() {
	if ( ! is_keeper() ) {
		settings()->status( 'off', __( 'Checked from the main site', 'openplug-guard' ), esc_html__( 'Plugins and files are the same for all the sites of this network. Who runs it checks them from the main one.', 'openplug-guard' ) );
		return;
	}
	$file = isset( $_GET['file'] ) && can_see_files() ? find_file( sanitize_key( $_GET['file'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification -- Only what to show, among what the last check found.
	if ( $file ) {
		render_file( $file );
		return;
	}
	echo '<div id="openplug-holes">';
	is_asking() ? render_holes() : render_offer();
	echo '</div><div id="openplug-files">';
	render_files();
	echo '</div>';
}

/**
 * Says exactly what would be sent, before asking for a yes. Also in the first steps.
 */
function render_what_is_sent() {
	$plugins = plugins();
	echo '<ul class="ul-disc"><li>' . esc_html__( 'Once a day the site asks wpvulnerability.net, one plugin at a time: what is known about this one?', 'openplug-guard' ) . '</li>';
	echo '<li><strong>' . esc_html__( 'It sends the name of the folder of the plugin, and nothing else:', 'openplug-guard' ) . '</strong> ' . esc_html__( 'not the address of the site, not the version, not who you are. Like any site you open, they see the internet address of your server.', 'openplug-guard' ) . '</li>';
	echo '<li>' . esc_html__( 'It is a free service of others, with public data. It can be late, or wrong: we show when each answer came.', 'openplug-guard' ) . '</li></ul>';
	if ( $plugins['ask'] ) {
		/* translators: %s: number of plugins. */
		echo '<details class="openplug-guard-names" open><summary>' . esc_html( sprintf( _n( 'What it would send today: %s name', 'What it would send today: %s names', count( $plugins['ask'] ), 'openplug-guard' ), number_format_i18n( count( $plugins['ask'] ) ) ) ) . '</summary><p><code>' . implode( '</code> <code>', array_map( 'esc_html', wp_list_pluck( $plugins['ask'], 'slug' ) ) ) . '</code></p><p>' . esc_html__( 'And those of the plugins you install later.', 'openplug-guard' ) . '</p></details>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Each name is escaped.
	}
	if ( $plugins['not'] ) {
		/* translators: %s: names of plugins. */
		echo '<p>' . esc_html( sprintf( __( 'Never sent, because they do not come from WordPress.org: %s.', 'openplug-guard' ), implode( ', ', $plugins['not'] ) ) ) . '</p>';
	}
}

/**
 * Prints the offer to ask about the plugins.
 */
function render_offer() {
	settings()->status( 'off', __( 'Nobody checks your plugins for known holes', 'openplug-guard' ), esc_html__( 'Old plugins are a main way in. Here you would read, for example: “Solved in 2.4”, with the button to update.', 'openplug-guard' ) );
	settings()->open_panel( __( 'What we would send', 'openplug-guard' ), __( 'To know it, the site has to ask outside. Nothing leaves until you say yes.', 'openplug-guard' ) );
	echo '<div class="openplug-body">';
	render_what_is_sent();
	echo '<p><a class="button button-primary" href="' . esc_url( fix_url( 'ask_on' ) ) . '">' . esc_html__( 'Yes, ask about my plugins', 'openplug-guard' ) . '</a></p></div>';
	settings()->close_panel();
}

/**
 * Prints the answers about the plugins.
 */
function render_holes() {
	$now   = holes();
	$bad   = count( $now['holes'] );
	$known = $now['total'] - count( $now['silent'] ) - count( $now['unknown'] );
	$last  = $now['time'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $now['time'] ) : __( 'None yet', 'openplug-guard' );
	if ( $bad ) {
		$state = 'bad';
		/* translators: %s: number of plugins. */
		$title = sprintf( _n( '%s plugin has a known hole', '%s plugins have a known hole', $bad, 'openplug-guard' ), number_format_i18n( $bad ) );
		$text  = __( 'Everybody can read how to use it, so do not wait. If the plugin matters to your site, make a backup first.', 'openplug-guard' );
	} elseif ( $now['silent'] ) {
		$state = 'warning';
		/* translators: 1: number of plugins, 2: number of plugins. */
		$title = $known ? sprintf( __( 'No answer about %1$s of %2$s plugins', 'openplug-guard' ), number_format_i18n( count( $now['silent'] ) ), number_format_i18n( $now['total'] ) ) : __( 'No answer about your plugins yet', 'openplug-guard' );
		$text  = __( 'So we can’t say how they are. We try again by ourselves.', 'openplug-guard' );
	} elseif ( $now['gone'] ) {
		$state = 'warning';
		$title = __( 'A plugin is not on WordPress.org any more', 'openplug-guard' );
		$text  = __( 'No known hole, but nobody will solve the next one.', 'openplug-guard' );
	} elseif ( ! $known ) {
		$state = 'off';
		$title = __( 'The public list knows none of your plugins', 'openplug-guard' );
		$text  = __( 'So it can’t say anything about them.', 'openplug-guard' );
	} else {
		$state = 'good';
		/* translators: %s: number of plugins. */
		$title = sprintf( _n( 'No known hole in %s plugin', 'No known hole in %s plugins', $known, 'openplug-guard' ), number_format_i18n( $known ) );
		$text  = __( 'As far as the public list knows. A hole nobody has reported is not there.', 'openplug-guard' );
	}
	settings()->status(
		$state,
		$title,
		esc_html( $text ),
		array(
			__( 'Oldest answer', 'openplug-guard' )   => $last,
			__( 'Plugins checked', 'openplug-guard' ) => number_format_i18n( $known ),
			__( 'Can’t be checked', 'openplug-guard' ) => number_format_i18n( count( $now['not'] ) + count( $now['unknown'] ) ),
		),
		function () use ( $bad, $now ) {
			if ( 1 === $bad ) {
				render_button( about_hole( $now['holes'][0] ), ' button-primary' );
			}
			echo '<a class="button" href="' . esc_url( fix_url( 'ask' ) ) . '">' . esc_html__( 'Ask again', 'openplug-guard' ) . '</a>';
		}
	);
	$lines = array_map( __NAMESPACE__ . '\\about_hole', $now['holes'] );
	foreach ( $now['gone'] as $plugin ) {
		$lines[] = array(
			'state'  => 'warning',
			/* translators: %s: name of a plugin. */
			'title'  => sprintf( __( '%s was removed from WordPress.org', 'openplug-guard' ), $plugin['name'] ),
			'text'   => __( 'It gets no more updates, not even for its security. Look for another one, then deactivate this and delete it.', 'openplug-guard' ),
			'url'    => self_admin_url( 'plugins.php?s=' . rawurlencode( $plugin['name'] ) ),
			'button' => __( 'Go to the plugin', 'openplug-guard' ),
		);
	}
	if ( $lines ) {
		echo '<ul class="card openplug-panel openplug-todo openplug-guard-list">';
		foreach ( $lines as $line ) {
			render_line(
				$line + array(
					'on'    => false,
					'state' => 'bad',
				)
			);
		}
		echo '</ul>';
	}
	settings()->open_panel( __( 'What is sent, and which plugins can’t be checked', 'openplug-guard' ), __( 'The answers come from wpvulnerability.com, a free public list.', 'openplug-guard' ), true );
	echo '<div class="openplug-body">';
	render_what_is_sent();
	if ( $now['unknown'] ) {
		/* translators: %s: names of plugins. */
		echo '<p>' . esc_html( sprintf( __( 'Asked, but the list does not know them: %s.', 'openplug-guard' ), implode( ', ', $now['unknown'] ) ) ) . '</p>';
	}
	if ( $now['silent'] ) {
		/* translators: %s: names of plugins. */
		echo '<p>' . esc_html( sprintf( __( 'Without a recent answer: %s.', 'openplug-guard' ), implode( ', ', $now['silent'] ) ) ) . '</p>';
	}
	echo '<p><a class="button" href="' . esc_url( fix_url( 'ask_off' ) ) . '">' . esc_html__( 'Stop asking', 'openplug-guard' ) . '</a></p></div>';
	settings()->close_panel( true );
}
