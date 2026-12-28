=== OPGuard ===
Contributors: openplugwp
Tags: security, two-factor, login
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Says how well your site is protected and turns on what is missing: login limits, two-step verification, alerts, known holes.

== Description ==

Most break-ins come from guessed passwords, old plugins and settings left open. OPGuard looks at those, and puts a button beside each thing to do.

= Features =

* A checkup: "6 of 10 protections in place", each with its own button. It also says what it does not see.
* Stops an address after too many wrong passwords, and for a day if it goes on. You see who is locked out, and let them back in.
* Two-step verification in three steps, with any authenticator app and backup codes. Each person can choose not to be asked again on their own device for 30 days. You can make it required for some roles.
* Known holes in your plugins, only if you say yes: "Solved in 2.4", with "Update now".
* An email only when it matters: a new administrator, a login of an administrator from a new device, files that changed.
* Compares WordPress, and the plugins and themes that come from WordPress.org, with the files that were published, and looks for programs among your uploads. It shows what is different and puts the right file back, when you ask or every week.
* Who is logged in, with a button to log them out. And "I think someone got in": a guide, one step at a time.
* Refuses passwords that were stolen elsewhere, only if you say yes. And addresses that never get in, chosen by you.
* Hides usernames, turns off the file editor, adds security headers. Each one is a checkbox.
* A list of what happened that reads as sentences: "Anna made Marco an administrator", "Today at 10:42".

= If you get locked out =

* "Too many failed attempts": press the link under that message. An administrator gets an email with a button that lets this connection try again. You can also wait, 15 minutes the first times, or use another connection.
* You don't have your phone: type one of your backup codes, or ask another administrator to turn off two-step verification in your user.
* Nothing else works: add `define( 'OPENPLUG_GUARD_OFF', true );` to wp-config.php, after `<?php`. It stops every protection. Log in, change what kept you out in your profile or in OpenPlugWP > Security, then remove the line.

= What it leaves out =

* It is not a firewall. It compares files with the published ones, and does not look for malware in what WordPress.org did not publish, nor in the database.
* It does not delete files: one that the server needs could close the site. It shows them, and you take them away with the file manager of your hosting.
* It does not block by country: addresses say it badly, and it leaves out people who have done nothing.
* It knows only the holes that others have reported, and not those of themes.
* It does not change the login address: hiding it stops nobody for long.
* Plugins that let people in without a password, and application passwords, don't ask for the two-step code.
* Who has no access to the dashboard, such as the customers of a shop, can't turn on two-step verification.
* Who is already logged in can turn off two-step verification for their own account without a code, as they can change the password. Log out on computers that are not yours.
* The keys of two-step verification can be read by who can read the database, or a copy of it. Keep your backups in a safe place.

= For developers =

* `openplug_guard_headers` filters the security headers.
* `openplug_guard_event` fires for everything recorded in the log.

== Frequently Asked Questions ==

= Can someone fill my mailbox? =

No. Failed logins never send an email. Each kind of message has a limit for a day, and so do the links to come back in.

= My site is behind Cloudflare or a proxy =

Cloudflare, and the proxy of your hosting, are recognized by themselves. For others, choose where the address of visitors comes from in Settings, under Advanced. Otherwise many of them can look like one, and be locked out together. The checkup says so when it notices.

== External services ==

None by itself: each works only when you press its button or turn it on.

* wordpress.org, when you check the files, and once a week if you asked to hear about files that change. It gets the version and the language of WordPress, and the names and versions of the plugins and themes that come from there, not the address of the site. When you look at a file that changed, or put it back, it is asked for that file. [About WordPress.org](https://wordpress.org/about/), [privacy](https://wordpress.org/about/privacy/).
* haveibeenpwned.com, when someone chooses a password, and about once a month when who works on the site logs in, only after you say yes. It gets the first five of the forty characters of the SHA-1 of the password, which many passwords share: it can't know which one it is. Nothing about the person or the site. The service is free and run by others: [what it is](https://haveibeenpwned.com/Passwords), [its privacy policy](https://haveibeenpwned.com/Privacy).
* wpvulnerability.net, once a day, only after you say yes. It gets the names of the folders of the plugins that come from WordPress.org, one at a time, and nothing else. As with any connection, it sees the internet address of your server. The service is free and run by others: [what it is](https://www.wpvulnerability.com/), [its privacy policy](https://www.wpvulnerability.com/privacy/).
* Your own home page, once a day, to see whether the security headers really arrive.

The QR code for two-step verification is drawn in your browser.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.1 =
* Ready for the WordPress.org directory: the actions for AI tools are offered only where WordPress knows them.
* Its description lists the other services it can contact, what they receive and when.

= 1.0.0 =
* First public version.
