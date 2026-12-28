import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { Browser, check, finish, form, path, php, settingsPages, suite, uninstall, wp } from './lib.mjs';
import { attacks, forget, totp } from './security.mjs';
import { upgrade, doors, checkup } from './more.mjs';
import { PAGE, TWO, world } from './world.mjs';
import { files, guided, ways } from './after.mjs';
const admin = new Browser();
check('login works', (await admin.login()).to?.includes('/wp-admin/'));
await upgrade();
await world();
await settingsPages(admin, PAGE, 'openplug_guard');
await suite(admin, 'openplug-guard');

wp('user', 'create', 'mario', 'mario@example.test', '--role=editor', '--user_pass=right');
const guest = new Browser();
const wrongName = (await guest.login('nobody', 'x')).text.match(/id="login_error"[\s\S]*?<\/div>/)?.[0];
const wrongPass = (await guest.login('mario', 'x')).text.match(/id="login_error"[\s\S]*?<\/div>/)?.[0];
check('same answer for wrong name and password', wrongName && wrongName === wrongPass, wrongName);
check('users hidden from guests', (await guest.open('/wp-json/wp/v2/users')).status === 404);
check('author number hidden', (await guest.open('/?author=1')).to?.replace(/\/$/, '') === process.env.SITE_URL);
const home = await guest.open('/');
check('headers', home.headers.get('x-content-type-options') === 'nosniff' && home.headers.get('x-frame-options') === 'SAMEORIGIN');
check('version hidden', !/name="generator"/.test(home.text));
check('no file editor', (await admin.open('/wp-admin/plugin-editor.php')).status !== 200);

for (let i = 0; i < 3; i++) await guest.login('mario', 'x');
const locked = await guest.login('mario', 'right');
check('locked even with the right password', /Too many failed attempts/.test(locked.text));
check('lock recorded', (await admin.open(`${PAGE}&tab=log`)).text.includes('127.0.0.1') || (await admin.open(`${PAGE}&tab=log`)).text.includes('::1'));
forget();

const mario = new Browser();
check('login again', (await mario.login('mario', 'right')).status === 302);
let page = (await mario.open(TWO)).text;
const secret = page.match(/secret=([A-Z2-7]+)/)?.[1];
check('secret shown', /^[A-Z2-7]{32}$/.test(secret ?? ''), secret);
check('the profile leads to it', (await mario.open('/wp-admin/profile.php')).text.includes('admin.php?page=openplug-two-step'));
const turn = (browser, html, action, extra = {}) => browser.post(TWO, form(html, `name="openplug_do" value="${action}"`).filter(([k]) => !(k in extra)).concat(Object.entries(extra)));
check('wrong code refused, with a way on', /This code is not right/.test((await turn(mario, page, 'on', { openplug_guard_code: '000000' })).text) && php(`return get_user_meta(username_exists('mario'),'openplug_guard_secret',true);`) === '');
check('nor without the nonce', [400, 403].includes((await mario.post(TWO, { openplug_do: 'on', openplug_guard_code: totp(secret) })).status));
const used = totp(secret); // Kept: half a minute later it would be another one, and right.
page = (await turn(mario, page, 'on', { openplug_guard_code: used })).text;
const backup = php(`return get_user_meta(username_exists('mario'),'openplug_guard_backup',true);`);
const seen = [...page.matchAll(/<li><code>([0-9a-f]{10})<\/code>/g)].map((m) => m[1]);
check('two-step on, codes stored as hashes', seen.length === 10 && backup.length === 10 && backup.every((c) => c.length === 64));
check('the codes are nowhere in clear', php(`global $wpdb;$n=0;foreach(json_decode('${JSON.stringify(seen)}') as $c)$n+=(int)$wpdb->get_var($wpdb->prepare("SELECT (SELECT COUNT(*) FROM $wpdb->options WHERE option_value LIKE %s)+(SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_value LIKE %s)","%$c%","%$c%"));return $n;`) === 0);
page = (await mario.open(TWO)).text;
check('codes shown once', !seen.some((c) => page.includes(c)) && page.includes('Your account asks for a code too'));

const phone = new Browser();
let step = await phone.login('mario', 'right');
check('asks for the code', step.to?.includes('action=openplug_guard'), step.to);
check('not logged in yet', !Object.keys(phone.cookies).some((c) => c.startsWith('wordpress_logged_in')) && (await phone.open('/wp-admin/')).status === 302);
const ask = await phone.open(step.to);
check('code page', ask.text.includes('name="openplug_code"'));
check('used code refused', /not right/.test((await phone.post(step.to, { openplug_code: used })).text));
step = await phone.post(step.to, { openplug_code: totp(secret, 1) });
check('right code lets in', step.status === 302 && (await phone.open('/wp-admin/')).status === 200, step.to);
const [one] = [...(await turn(mario, page, 'renew')).text.matchAll(/<li><code>([0-9a-f]{10})<\/code>/g)].map((m) => m[1]);
const spare = new Browser();
await spare.login('mario', 'right');
check('backup code lets in', (await spare.post('/wp-login.php?action=openplug_guard', { openplug_code: one })).status === 302 && (await spare.open('/wp-admin/')).status === 200);
check('code page complete', ask.text.includes('type="submit"') && ask.text.includes('</html>'));
const again = new Browser();
await again.login('mario', 'right');
check('backup code works once', /not right/.test((await again.post('/wp-login.php?action=openplug_guard', { openplug_code: one })).text));
for (let i = 0; i < 4; i++) await again.post('/wp-login.php?action=openplug_guard', { openplug_code: '111111' });
check('five wrong codes start over', !(await again.open('/wp-login.php?action=openplug_guard')).text.includes('name="openplug_code"'));
const xml = await guest.post('/xmlrpc.php', '', { body: '<?xml version="1.0"?><methodCall><methodName>wp.getUsersBlogs</methodName><params><param><value>mario</value></param><param><value>right</value></param></params></methodCall>' });
check('XML-RPC does not skip the code', xml.text.includes('<fault>') && !xml.text.includes('blogid'), xml.text.slice(0, 300));
const token = php(`return WP_Application_Passwords::create_new_application_password(username_exists('mario'),['name'=>'t'])[0];`);
check('application password works', (await guest.open('/wp-json/wp/v2/users/me', { headers: { authorization: `Basic ${Buffer.from(`mario:${token}`).toString('base64')}` } })).status !== 401);
wp('user', 'create', 'cleo', 'cleo@example.test', '--role=subscriber', '--user_pass=cleopass');
const asWho = (name) => { const key = php(`return WP_Application_Passwords::create_new_application_password(username_exists('${name}'),['name'=>'list'])[0];`); return async (route) => (await new Browser().open(`/wp-json/wp/v2/users${route}`, { headers: { authorization: `Basic ${Buffer.from(`${name}:${key}`).toString('base64')}` } })).status; };
const cleo = asWho('cleo');
const reads = [await cleo(''), await cleo('/1'), await cleo('/me'), await cleo('/me/application-passwords'), await asWho('mario')('')];
check('who only has an account does not see the list of users, who writes does', reads.join() === '404,404,200,200,200', reads.join());
wp('user', 'delete', 'cleo', '--yes');

await admin.save(`${PAGE}&tab=settings`, 'openplug_guard', { required: ['administrator'] });
check('required role is sent to the page', (await admin.open('/wp-admin/')).to?.includes('page=openplug-two-step') && /This site asks it of everybody/.test((await admin.open(TWO)).text));
php(`$o=get_option('openplug_guard');$o['required']=[];update_option('openplug_guard',$o);return 1;`);
const config = readFileSync(`${path}/wp-config.php`, 'utf8');
writeFileSync(`${path}/wp-config.php`, config.replace('<?php', "<?php define( 'OPENPLUG_GUARD_OFF', true );"));
await new Promise((done) => setTimeout(done, 3000)); // PHP may keep the old file for two seconds.
const saved = new Browser();
await saved.login('mario', 'right');
check('way back in', (await saved.open('/wp-admin/')).status === 200);
// Back in without the phone: what kept them out can be turned off, and the page says that nothing is protected.
const offPage = await admin.open(PAGE);
check('the page works while everything is off', offPage.status === 200 && /All protections are off/.test(offPage.text), offPage.status);
const lost = (await saved.open(TWO)).text;
check('two-step verification can be turned off from there', /name="openplug_do" value="off"/.test(lost));
if (/name="openplug_do" value="off"/.test(lost)) await turn(saved, lost, 'off');
check('and it is', php(`return get_user_meta(username_exists('mario'),'openplug_guard_secret',true);`) === '');
writeFileSync(`${path}/wp-config.php`, config);

await attacks();
await admin.login();
const proxied = new Browser({ 'cf-connecting-ip': '8.8.4.4' });
proxied.cookies = admin.cookies;
check('a proxy that hides the visitors is noticed', /seem to share one address/.test((await proxied.open(PAGE)).text) && /Nobody can guess passwords without end/.test((await admin.open(PAGE)).text));

await admin.login();
await doors(admin);
await checkup(admin);
await world(); // The checkup took it away.
await ways(admin);
await files(admin);
await guided(admin);
rmSync(`${path}/wp-content/mu-plugins/guard-world.php`);
const left = uninstall('openplug-guard');
check('nothing left', left.length === 0, left);
finish('guard');
