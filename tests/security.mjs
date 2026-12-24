// What an attacker would try. Called by test.mjs, with the plugin active and its first settings.
import { createHmac } from 'node:crypto';
import { Browser, check, php, wp } from './lib.mjs';

export const totp = (secret, shift = 0) => {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + shift));
  const hash = createHmac('sha1', key).update(counter).digest();
  const at = hash[19] & 15;
  return String((hash.readUInt32BE(at) & 0x7fffffff) % 1e6).padStart(6, '0');
};
export const forget = () => php(`global $wpdb;$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE '%transient%openplug_guard%' OR option_name='openplug_guard_locked'");wp_cache_flush();return 1;`);
const PAGE = '/wp-login.php?action=openplug_guard';
const inside = async (browser) => (await browser.open('/wp-admin/profile.php')).status === 200;
const told = (text) => (text.match(/id="login_error"[\s\S]*?<\/div>/)?.[0] ?? '').replace(/<[^>]+>/g, '').trim();
const wrong = 'The username or the password is not right.';
const call = (name, ...params) => `<struct><member><name>methodName</name><value>${name}</value></member><member><name>params</name><value><array><data>${params.map((p) => `<value>${p}</value>`).join('')}</data></array></value></member></struct>`;
const rpc = (browser, ...calls) => browser.post('/xmlrpc.php', '', { body: `<?xml version="1.0"?><methodCall><methodName>system.multicall</methodName><params><param><value><array><data>${calls.map((c) => `<value>${c}</value>`).join('')}</data></array></value></param></params></methodCall>` });

export async function attacks() {
  forget();
  wp('user', 'create', 'eve', 'eve@example.test', '--role=subscriber', '--user_pass=evepass');
  wp('user', 'create', 'vic', 'vic@example.test', '--role=administrator', '--user_pass=vicpass');
  // Codes are made here, so the secret is known.
  const secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
  const reset = () => php(`$i=username_exists('vic');update_user_meta($i,'openplug_guard_secret','${secret}');update_user_meta($i,'openplug_guard_last',1);return OpenPlug\\Guard\\renew_backup_codes($i);`);
  let codes = reset();
  const eve = new Browser();

  // Ways around the code.
  const key = php(`return WP_Application_Passwords::create_new_application_password(username_exists('eve'),['name'=>'t'])[0];`);
  const mine = await rpc(eve, call('wp.getUsersBlogs', 'eve', key));
  const both = await rpc(eve, call('wp.getUsersBlogs', 'eve', key), call('wp.getUsersBlogs', 'vic', 'vicpass'));
  check('an application password does not open the account of someone else', mine.text.includes('blogid') && both.text.split('<name>blogid').length === 2 && both.text.includes('faultCode'), both.text.slice(0, 1500));
  check('a login made by code does not skip the code', php(`wp_set_current_user(0);$u=wp_authenticate('vic','vicpass');return is_wp_error($u)?$u->get_error_code():'in';`) === 'openplug_code');
  check('who is already in can confirm the password', php(`wp_set_current_user(username_exists('vic'));return wp_authenticate('vic','vicpass') instanceof WP_User;`));
  forget();
  for (let i = 0; i < 6; i++) await rpc(new Browser(), call('wp.getUsersBlogs', 'vic', 'vicpass'));
  check('a program with the right password does not lock the address', (await new Browser().login('vic', 'vicpass')).to?.includes('openplug_guard'));
  const early = new Browser();
  await early.login('vic', 'vicpass');
  wp('user', 'update', 'vic', '--user_pass=changed', '--skip-email');
  await early.post(PAGE, { openplug_code: totp(secret) });
  check('a new password stops who was waiting at the code', !(await inside(early)));
  wp('user', 'update', 'vic', '--user_pass=vicpass', '--skip-email');
  codes = reset();
  forget();

  // WordPress renews old hashes at the first login: the code must still be asked, and work.
  php(`global $wpdb;$wpdb->update($wpdb->users,array('user_pass'=>md5('vicpass')),array('user_login'=>'vic'));clean_user_cache(username_exists('vic'));return 1;`);
  const old = new Browser();
  await old.login('vic', 'vicpass');
  await old.post(PAGE, { openplug_code: totp(secret) });
  check('the code works while an old password is renewed', await inside(old));
  codes = reset();
  forget();

  // The code: too long, used twice at once, guessed.
  const slow = new Browser();
  await slow.login('vic', 'vicpass');
  const from = Date.now();
  const long = await slow.post(PAGE, { openplug_code: '%'.repeat(40000) + '25'.repeat(40000) });
  check('a huge code costs nothing', long.text.includes('not right') && Date.now() - from < 1500, Date.now() - from);
  const twins = await Promise.all(Array.from({ length: 6 }, async () => { const b = new Browser(); await b.login('vic', 'vicpass'); return b; }));
  await Promise.all(twins.map((b) => b.post(PAGE, { openplug_code: codes[0] })));
  check('a backup code used by many at once works once', (await Promise.all(twins.map(inside))).filter(Boolean).length === 1);
  const same = totp(secret);
  const more = await Promise.all(Array.from({ length: 6 }, async () => { const b = new Browser(); await b.login('vic', 'vicpass'); return b; }));
  await Promise.all(more.map((b) => b.post(PAGE, { openplug_code: same })));
  check('a code used by many at once works once', (await Promise.all(more.map(inside))).filter(Boolean).length === 1);
  forget();
  php(`update_user_meta(username_exists('vic'),'openplug_guard_last',1);return 1;`);
  // Four sessions ready before the first guess, so that the lock of the address never comes in.
  const ready = await Promise.all(Array.from({ length: 5 }, async () => { const b = new Browser(); await b.login('vic', 'vicpass'); return b; }));
  for (const b of ready.slice(0, 3)) for (let i = 0; i < 4; i++) await b.post(PAGE, { openplug_code: '000000' });
  const stopped = await ready[3].post(PAGE, { openplug_code: totp(secret) });
  check('after many wrong codes, even the right one waits', !(await inside(ready[3])) && /backup code/.test(stopped.text), told(stopped.text));
  await ready[4].post(PAGE, { openplug_code: codes[1] });
  check('but a backup code still lets the owner in', await inside(ready[4]));

  // Counting the wrong passwords.
  forget();
  for (let i = 0; i < 4; i++) await eve.login('vic', 'x');
  await new Browser().login('eve', 'evepass');
  await eve.login('vic', 'x');
  check('logging in with another account does not clear the count', /Too many/.test(told((await eve.login('vic', 'x')).text)));
  forget();
  let fine = true;
  for (let turn = 0; turn < 2; turn++) {
    for (let i = 0; i < 4; i++) await new Browser().login('eve@example.test', 'x');
    fine = fine && (await new Browser().login('eve', 'evepass')).status === 302;
  }
  check('own mistakes are forgiven after the login', fine);
  forget();
  const burst = await Promise.all(Array.from({ length: 30 }, () => new Browser().login('vic', 'x')));
  const answers = burst.map((r) => told(r.text));
  check('thirty at once get no more than five answers', answers.filter((t) => t === wrong).length <= 5 && answers.filter((t) => /Too many/.test(t)).length >= 25, answers.filter((t) => t === wrong).length);
  const rows = () => Number(php(`global $wpdb;return $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}openplug_guard_log");`));
  const before = rows();
  for (let i = 0; i < 3; i++) await new Browser().login('vic', 'x');
  check('who is locked out does not fill the log', rows() === before, `${before} ${rows()}`);
  forget();

  // Who exists.
  // As WordPress does it, on the sites where the user is known early enough for this answer.
  const basic = (user) => php(`define('REST_REQUEST',true);wp_set_current_user(0);wp_authenticate_application_password(null,'${user}','x');$e=apply_filters('rest_authentication_errors',null);return is_wp_error($e)?array($e->get_error_code(),$e->get_error_message(),$e->get_error_data()):$e;`);
  const [real, fake, mail] = ['vic', 'nobody', 'no@example.test'].map((user) => JSON.stringify(basic(user)));
  check('the REST API does not say who exists', real === fake && fake === mail && real.includes('401'), [real, fake, mail].join('\n'));
  const lost = async (user) => { const r = await new Browser().post('/wp-login.php?action=lostpassword', { user_login: user }); return `${r.status} ${r.to} ${told(r.text)}`; };
  check('the lost password page does not say who exists', (await lost('nobody')) === (await lost('eve')) && (await lost('no@example.test')) === (await lost('eve')), [await lost('nobody'), await lost('eve')].join('\n'));
  check('and still says when the field is empty', /^200 .*\w/.test(await lost('')), await lost(''));
  php(`wp_insert_post(array('post_title'=>'By admin','post_status'=>'publish','post_author'=>1));return 1;`);
  const guest = new Browser();
  const seen = await Promise.all([guest.open('/?author=1'), guest.open('/?author=1,'), guest.open('/?author=1,&feed=rss2'), guest.post('/', { author: '1' })]);
  check('author numbers do not show names', seen.every((r) => r.status === 301 && !/admin/.test(r.to)), seen.map((r) => `${r.status} ${r.to}`).join(' | '));
  check('the sitemap does not list the authors', !(await guest.open('/wp-sitemap-users-1.xml')).text.includes('<urlset') && !(await guest.open('/wp-sitemap.xml')).text.includes('sitemap-users') && (await guest.open('/wp-sitemap.xml')).text.includes('<sitemapindex'));
  check('the page of an author still opens', (await guest.open('/author/admin/')).status === 200);

  const median = async (user) => { const t = []; for (let i = 0; i < 5; i++) { forget(); const at = performance.now(); await new Browser().post('/wp-login.php', { log: user, pwd: 'x' }); t.push(performance.now() - at); } return t.sort((a, b) => a - b)[2]; };
  const [there, gone] = [await median('vic'), await median('nobody')];
  check('the time of the answer does not say who exists', gone > there * 0.7, `${there} ${gone}`);
  forget();

  // Addresses.
  const ip = (server) => php(`foreach(array('HTTP_X_FORWARDED_FOR','HTTP_CF_CONNECTING_IP') as $k)unset($_SERVER[$k]);foreach(json_decode('${JSON.stringify(server)}',true) as $k=>$v)$_SERVER[$k]=$v;return array(OpenPlug\\Guard\\ip(),OpenPlug\\Guard\\counter(OpenPlug\\Guard\\ip()));`);
  check('IPv4 written as IPv6 is one address each', ip({ REMOTE_ADDR: '::ffff:192.0.2.1' })[0] === '192.0.2.1');
  check('IPv6 counts by /64', ip({ REMOTE_ADDR: '2001:db8:1:2::1' })[1] === ip({ REMOTE_ADDR: '2001:db8:1:2:ffff::9' })[1] && ip({ REMOTE_ADDR: '2001:db8:1:2::1' })[1] !== ip({ REMOTE_ADDR: '2001:db8:1:3::1' })[1]);
  check('nobody chooses their address', ip({ REMOTE_ADDR: '192.0.2.1', HTTP_X_FORWARDED_FOR: '198.51.100.7', HTTP_CF_CONNECTING_IP: '198.51.100.7' })[0] === '192.0.2.1');
  check('visitors behind a proxy of the hosting are told apart', ip({ REMOTE_ADDR: '10.0.0.5', HTTP_X_FORWARDED_FOR: '9.9.9.9, 8.8.4.4' })[0] === '8.8.4.4' && ip({ REMOTE_ADDR: '10.0.0.5', HTTP_X_FORWARDED_FOR: '1.1.1.1, 9.9.9.9, 10.0.0.9' })[0] === '9.9.9.9' && ip({ REMOTE_ADDR: '10.0.0.5' })[0] === '10.0.0.5');
  check('an address with a port', php(`OpenPlug\\Guard\\settings()->update(array('ip_source'=>'HTTP_X_FORWARDED_FOR'));$_SERVER['HTTP_X_FORWARDED_FOR']='9.9.9.9, 8.8.4.4:5123';$a=OpenPlug\\Guard\\ip();$_SERVER['HTTP_X_FORWARDED_FOR']='[2001:db8::1]:443';$b=OpenPlug\\Guard\\ip();OpenPlug\\Guard\\settings()->update(array('ip_source'=>'REMOTE_ADDR'));return array($a,$b);`).join() === '8.8.4.4,2001:db8::1');
  check('an allowed IPv6 address counts with its /64', php(`$s=OpenPlug\\Guard\\settings();$s->update(array('allow'=>array('2001:DB8:1:2::1','not an address')));$r=array(OpenPlug\\Guard\\is_limited('2001:db8:1:2::77'),OpenPlug\\Guard\\is_limited('2001:db8:1:3::1'));$s->update(array('allow'=>array()));return array_map('boolval',$r);`).join() === 'false,true');

  // The log.
  await new Browser().login('<img src=x onerror=alert(1)>"\'', 'x');
  php(`OpenPlug\\Guard\\record('user_added','<script>alert(2)</script>','<b>bold</b>');OpenPlug\\Guard\\settings()->update(array('log_ip'=>0));$_SERVER['REMOTE_ADDR']='203.0.113.77';for($i=0;$i<5;$i++)OpenPlug\\Guard\\count_failure('zoe');OpenPlug\\Guard\\settings()->update(array('log_ip'=>1));return 1;`);
  const log = php(`global $wpdb;return $wpdb->get_results("SELECT * FROM {$wpdb->prefix}openplug_guard_log WHERE username='zoe'");`);
  check('short addresses are short everywhere', log.length === 1 && log[0].event === 'locked' && !JSON.stringify(log).includes('203.0.113.77'), JSON.stringify(log));
  const admin = new Browser();
  forget();
  await admin.login();
  const list = (await admin.open('/wp-admin/admin.php?page=openplug-guard&tab=log')).text;
  check('what others write is shown as text', !/<img src=x|<script>alert\(2|<b>bold/.test(list) && list.includes('&lt;script&gt;alert(2)'));
  const kept = php(`global $wpdb;$t=OpenPlug\\Guard\\table();$wpdb->query("SET SESSION cte_max_recursion_depth=60000");$wpdb->query("INSERT INTO $t (created,event,detail,username,ip) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<51000) SELECT '2026-01-01','code_failed','','bot','192.0.2.9' FROM n");$n=(int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE event<>'code_failed'");OpenPlug\\Guard\\trim_log('code_failed');return array((int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE event='code_failed'"),$n===(int)$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE event<>'code_failed'"));`);
  check('the log has an end, and a flood hides nothing else', kept[0] === 50000 && kept[1], kept);
  php(`global $wpdb;$wpdb->query('DELETE FROM '.OpenPlug\\Guard\\table());return 1;`);
  forget();

  // After an automatic update, visitors come first.
  php(`global $wpdb;$wpdb->query('DROP TABLE '.OpenPlug\\Guard\\table());update_option('openplug_guard_db','0.1.0');wp_clear_scheduled_hook('openplug_guard_daily');return 1;`);
  await guest.open('/');
  check('an update is complete at the first visit', php(`global $wpdb;return array((bool)$wpdb->get_var("SHOW TABLES LIKE '".OpenPlug\\Guard\\table()."'"),(bool)wp_next_scheduled('openplug_guard_daily'),get_option('openplug_guard_db')===OpenPlug\\Guard\\TABLE);`).every(Boolean));
  const embed = await guest.open('/hello-world/embed/');
  check('posts can still be embedded elsewhere', embed.status === 200 && !embed.headers.get('x-frame-options') && (await guest.open('/')).headers.get('x-frame-options') === 'SAMEORIGIN', embed.status);
}
