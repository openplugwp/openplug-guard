# OPGuard

**Says how well your site is protected, and turns on what is missing.**

Most break-ins come from guessed passwords, old plugins and settings left open. OPGuard looks at those, and puts a button beside each thing to do.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![The Security page: seven of nine protections in place, each with its state](.github/screenshot.png)

## What it does

- **A checkup**: "6 of 10 protections in place", each one with its own button. It also says what it does not see. The two choices that can break something, closing XML-RPC and HTTPS for a year, carry a warning and are never turned on together with the rest.
- **Limits wrong passwords**: an address waits after a few mistakes, and a day if it goes on. You see who is locked out, and let them back in with a button.
- **Two-step verification** in three steps, with any authenticator app and backup codes. Each person can choose not to be asked again on their own device for 30 days. You can require it for some roles.
- **Known holes in your plugins**, if you say yes: "Solved in 2.4", with **Update now**. It is off until you have read exactly what is sent.
- **An email only when it matters**: a new administrator, a login of an administrator from a new device, files that changed. You choose which. The rest goes in the weekly summary, if you want it.
- **Checks the files**, when you ask or every week: WordPress, and the plugins and themes that come from WordPress.org, against the ones that were published, and programs among your uploads. It shows what is different, puts the right file back, and can undo it for 30 days. It works in the background, and says what it could not compare.
- **Who is logged in**: which device, from where, since when, with **Log out** for one or for everybody but you.
- **"I think someone got in"**: a guide in eight steps, from logging everybody out to what to do outside the site. It remembers where you were.
- **Refuses stolen passwords**, if you say yes: the ones in public lists, which programs try first. Who works on the site with one of them is told.
- **Addresses that never get in**: with a button from the list, or a range in the settings.
- Hides usernames, turns off the file editor, adds security headers. Each one is a checkbox.
- **A list that reads as sentences**: "Anna made Marco an administrator", "Today at 10:42". Logins, users, plugins, themes, and what important settings were before.

## If you get locked out

Your data and settings stay in every case.

- **"Too many failed attempts"**: press the link under that message, and write your username. An administrator gets an email with a button that lets this connection try again. It works once, for 30 minutes, and the password is still needed. You can also wait, 15 minutes the first times, or use another connection, such as the phone without Wi-Fi.
- **Another person is locked out**: the first tab of **OpenPlugWP → Security** shows who, with **Unlock**.
- **You don't have your phone**: type one of your backup codes in place of the code. Without them, another administrator can open your user and choose **Turn off two-step verification**.
- **"Who runs this site does not allow logging in from this connection"**: your address is among those that never get in. Use another connection, and take it off the list in **Settings → Wrong passwords**.
- **Nothing else works**: with FTP or the file manager of your hosting, open `wp-config.php` and add this line after `<?php`:

```
define( 'OPENPLUG_GUARD_OFF', true );
```

It stops every protection and leaves the pages of OPGuard open. Log in, turn off two-step verification from your **profile** or change what kept you out in **OpenPlugWP → Security**, then remove the line. With WP-CLI, `wp user meta delete <user> openplug_guard_secret` turns off two-step verification for one user.

If **everybody** gets locked out together, the site is behind a proxy and all visitors seem to have one address: choose where it comes from in **Settings → Advanced**. The checkup says so when it notices. Cloudflare is recognized by itself.

## Install

Clone the repository into the plugins folder of your site, then activate OPGuard from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-guard.git wp-content/plugins/openplug-guard
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-guard` and copy it to `wp-content/plugins`.

## First steps

1. It works as soon as you activate it: wrong passwords are limited and the most common leaks are closed.
2. Open **OpenPlugWP → Security**. Three questions, and you can skip each one: where to write to you, whether to ask about your plugins, your phone for the login.
3. The checkup shows what is left, the most important first.

## Your data

- A log of logins and important changes, with the user name and the full IP address. For failed logins, the name is written as it was typed. Deleted after 30 days, or the time you set, and never more than 50,000 events of each kind. You can cut the addresses short, or turn the log off.
- The two-step verification keys, in the data of each user. Backup codes are kept only as hashes, tied to the keys in `wp-config.php`: if you change those, make new codes.
- The devices of who chose not to be asked for the code, and those of administrators if you want an email about new ones: kind of browser, first and last login, for a year. The browser has a cookie with a random token, new at each login; the site keeps only its hash. A new password, **Log out everywhere** or a new key ends the 30 days.
- With each login, which WordPress keeps by itself, the address seen by OPGuard.
- In the list, for some settings such as the address of the site or the email of the administration, the old and the new value.
- The result of the last check of the files. The files you put back, as they were before, for 30 days, in the database.
- For who works on the site, whether the password in use was found in the list of stolen ones, if you turned that on. Never the password.
- The steps done in the guide, until you close it.
- Who is locked out now, with the address and the name that was tried, until the lock is over. The count of wrong passwords, for a day, without the address in clear.
- The links to come back in, only as hashes, for 30 minutes.
- One database table and some options.
- WordPress can export and erase what is written about a person, from **Tools**.
- Deleting the plugin removes all of this. Two-step verification stops for everyone.

It contacts other servers only in these cases:

- **wordpress.org**, when you check the files, and once a week if you asked to hear about files that change. It gets the version and the language of WordPress, and the names and versions of the plugins and themes that come from there, not the address of the site. When you look at a file that changed, or put it back, it is asked for that file.
- **haveibeenpwned.com**, when someone chooses a password, and about once a month when who works on the site logs in, only after you say yes. It gets the first five of the forty characters of the SHA-1 of the password, which many passwords share: it can't know which one it is. If it does not answer, the password is accepted. The service is free and [run by others](https://haveibeenpwned.com/Passwords).
- **wpvulnerability.net**, once a day, only after you say yes. It gets the names of the folders of the plugins that come from WordPress.org, one at a time: not the versions, not the address of the site, not the plugins made for you. As with any connection, it sees the internet address of your server. The service is free and [run by others](https://www.wpvulnerability.com/).
- **Your own home page**, once a day, to see whether the headers really arrive.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- It is not a firewall. It compares files with the published ones: malware in plugins and themes that do not come from WordPress.org, in `mu-plugins` and in the database is not seen.
- It does not delete files that nobody published: one that the server needs could close the site. It shows what is in them, and you take them away with the file manager of your hosting.
- It does not block by country: addresses say it badly, and it leaves out people who have done nothing.
- Stolen passwords are refused in the profile, in new users, in the page for a new password and in the REST API. The registration forms of other plugins are not checked.
- Logging in with a fingerprint or a face is not available. The code is in `includes/passkeys.php`, closed by the constant `PASSKEYS` and not even loaded: it must not be opened before an independent review of its security.
- It knows only the holes that others have reported, and not those of themes. It does not update anything by itself.
- It does not change the login address: hiding it stops nobody for long.
- Two-step verification follows the password. Plugins that let people in without one, such as links by email or social accounts, don't ask for the code, and neither do application passwords: they are made for programs.
- Who has no access to the dashboard, such as the customers of a shop, can't turn it on.
- The link by email is only for administrators. There is no way to turn off two-step verification by email: who reads your mail would need only the password.
- Who is already logged in can turn off two-step verification for their own account without a code, as they can change the password. Log out on computers that are not yours.
- The keys of two-step verification can be read by who can read the database, or a copy of it. Keep your backups in a safe place.
- Registration forms, and the lost password forms of other plugins, can still tell that an account exists.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-guard/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- `openplug_guard_headers` filters the security headers.
- `openplug_guard_event` fires for everything recorded in the log.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/suite.php`, `includes/actions.php`, `includes/leave.php`, `includes/settings.php`, `includes/settings.css`, `includes/settings.js`, `includes/icon.svg`, `includes/table.php`, `includes/progress.js` and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
