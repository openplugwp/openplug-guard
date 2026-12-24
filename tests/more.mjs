// Version 1.1: the update of an old site, who is locked out, devices, alerts, the checkup and what it asks outside.
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { Browser, check, form, path, php, url, wp } from './lib.mjs';
import { forget, totp } from './security.mjs';
import { PAGE, TWO, asked, button, clear, mails, set, sleep, wait } from './world.mjs';

const G = 'OpenPlug\\Guard\\';
const secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const CODE = '/wp-login.php?action=openplug_guard';
const LINK = '/wp-login.php?action=openplug_unlock';
const text = (html) => html.replace(/<(script|style)[\s\S]*?<\/\1>/g, '').replace(/<[^>]+>/g, ' ').replace(/&#8217;|&rsquo;/g, '’').replace(/\s+/g, ' ');
const inside = async (browser) => (await browser.open('/wp-admin/profile.php')).status === 200;
const twoStep = (name) => php(`$i=username_exists('${name}');update_user_meta($i,'openplug_guard_secret','${secret}');update_user_meta($i,'openplug_guard_last',1);return $i;`);
const option = (values) => php(`${G}settings()->update(json_decode('${JSON.stringify(values)}',true));return 1;`);
const post = (browser, html, find, extra = {}) => browser.post('/wp-admin/admin-post.php', form(html, find).filter(([k]) => !(k in extra)).concat(Object.entries(extra)));
/** Presses a button of the checkup, and gives the page after it. */
const press = async (admin, what, page = PAGE) => {
  const link = (await admin.open(page)).text.match(new RegExp(`href="([^"]*openplug_guard_fix&#038;what=${what}&#038;[^"]*)"`))?.[1];
  return link ? (await admin.follow(await admin.open(link))).text : '';
};
const line = (html, title) => text(html.match(new RegExp(`<li><span class="openplug-mood[^>]*>[^<]*</span><div><strong>${title}[\\s\\S]*?</li>`))?.[0] ?? '');

/** A site that has 1.0: the update changes nothing that people chose, sends nothing, locks out nobody. */
export async function upgrade() {
  wp('user', 'create', 'olga', 'olga@example.test', '--role=administrator', '--user_pass=olgapass');
  twoStep('olga');
  php(`update_option('openplug_guard',array('limit'=>1,'attempts'=>7,'minutes'=>20,'allow'=>array('192.0.2.200'),'ip_source'=>'REMOTE_ADDR','two_step'=>1,'required'=>array('administrator'),'harden'=>array('hints'),'headers'=>array(),'log'=>1,'log_ip'=>0,'days'=>10));update_option('openplug_guard_db','1.0.0');foreach(array('administrators','post','files','home') as $n)delete_option('openplug_guard_'.$n);set_transient('openplug_guard_check',array('version'=>get_bloginfo('version'),'time'=>time()-60,'changed'=>array(),'missing'=>array(),'extra'=>array('wp-admin/old.txt')),3600);return 1;`);
  await new Browser().open('/');
  const now = php(`$s=${G}settings();return array($s->get('attempts'),$s->get('minutes'),$s->get('allow'),$s->get('required'),$s->get('harden'),$s->get('headers'),$s->get('log_ip'),$s->get('days'),$s->get('alerts'),$s->get('holes'),get_option('openplug_guard_db')===${G}TABLE);`);
  check('the update keeps every choice, and turns on nothing that writes or asks', JSON.stringify(now) === JSON.stringify([7, 20, ['192.0.2.200'], ['administrator'], ['hints'], [], 0, 10, [], 0, true]), JSON.stringify(now));
  check('it knows the administrators there are, so none is new', php(`return in_array(username_exists('olga'),get_option('openplug_guard_administrators'),true);`));
  check('the last check of the files comes along', php(`$f=${G}last_files();return $f&&array('wp-admin/old.txt')===$f['extra']&&false===get_transient('openplug_guard_check');`));
  const olga = new Browser();
  const step = await olga.login('olga', 'olgapass');
  check('two-step verification goes on', step.to?.includes('openplug_guard'));
  await olga.post(CODE, { openplug_code: totp(secret) });
  const page = await olga.open(PAGE);
  check('and nobody who was in is out', page.status === 200);
  check('no first steps for who already uses it', !/openplug-steps/.test(page.text) && /protections in place/.test(page.text));
  check('one checkup, honest about what the old settings leave open', /The site tells who has an account/.test(page.text) && /Browsers have no rules/.test(page.text));
  wp('user', 'delete', 'olga', '--yes');
  php(`delete_option('openplug_guard');delete_option('openplug_guard_files');return 1;`);
  forget();
}

export async function doors(admin) {
  wp('user', 'create', 'ada', 'ada@example.test', '--role=administrator', '--user_pass=adapass');
  forget();
  clear();
  // The list of who is locked out.
  for (let i = 0; i < 5; i++) await new Browser().login('mario', 'x');
  let page = (await admin.open(PAGE)).text;
  check('the page shows who is locked out, and the name that was tried', /Locked out now/.test(page) && /(127\.0\.0\.1|::1)<\/strong>[\s\S]{0,60}You/.test(page) && /Tried the name “mario”/.test(page));
  const editor = new Browser();
  php(`${G}settings();return 1;`);
  check('unlocking needs the nonce', [400, 403].includes((await admin.post('/wp-admin/admin-post.php', { action: 'openplug_guard_unlock', lock: 'x' })).status) && /Too many/.test((await new Browser().login('mario', 'right')).text));
  let done = await admin.follow(await post(admin, page, 'openplug_guard_unlock', { do: 'once' }));
  check('one button lets them try again', /can log in again/.test(done.text) && (await editor.login('mario', 'right')).status === 302, text(done.text).slice(0, 300));
  check('who does not run the site can’t press it', (await editor.post('/wp-admin/admin-post.php', { action: 'openplug_guard_unlock', lock: 'x', _wpnonce: 'x' })).status === 403);
  check('and the list is empty', !/openplug-guard-locked/.test((await admin.open(PAGE)).text));
  forget();
  for (let i = 0; i < 5; i++) await new Browser().login('mario', 'x');
  done = await admin.follow(await post(admin, (await admin.open(PAGE)).text, 'openplug_guard_unlock', { do: 'always' }));
  for (let i = 0; i < 7; i++) await new Browser().login('mario', 'x');
  check('a known place is never locked again', /never locked/.test(done.text) && (await new Browser().login('mario', 'right')).status === 302);
  option({ allow: [], log_ip: 0 });
  for (let i = 0; i < 5; i++) await new Browser().login('mario', 'x');
  page = (await admin.open(PAGE)).text;
  check('short addresses stay short in the list', !/(127\.0\.0\.1|::1)<\/strong>/.test(page) && !/Never lock this address/.test(page) && /Locked out now/.test(page));
  option({ log_ip: 1 });
  forget();

  // The link by email.
  check('no link for who is not locked out', /not locked/.test((await new Browser().open(LINK)).text) && mails().length === 0);
  for (let i = 0; i < 5; i++) await new Browser().login('ada', 'x');
  const stop = (await new Browser().login('ada', 'adapass')).text;
  check('who is locked out finds the way back in', stop.includes('action=openplug_unlock'));
  const ask = async (who) => { const at = performance.now(); const r = await new Browser().post(LINK, { openplug_who: who }); return { say: `${r.status} ${r.to}`, ms: performance.now() - at }; };
  const answers = [await ask('nobody'), await ask('mario'), await ask('nobody@example.test'), await ask('ada@example.test')];
  check('the same answer for everybody', new Set(answers.map((a) => a.say)).size === 1 && answers[0].say.startsWith('302'), answers.map((a) => a.say).join(' | '));
  let box = await wait(1);
  await sleep(500);
  box = mails();
  check('the link goes only to an administrator, at their own address', box.length === 1 && [box[0].to].flat().join() === 'ada@example.test', JSON.stringify(box.map((m) => m.to)));
  const link = button(box[0]);
  const key = new URL(link || url).searchParams.get('openplug_key') ?? '';
  check('only its hash is kept', key.length === 43 && php(`global $wpdb;return (int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE '%${key}%' OR option_value LIKE '%${key}%'");`) === 0);
  await new Browser().open(link);
  const show = (await new Browser().open(link)).text;
  check('opening it does nothing yet: mail programs do it too', /Let it try again/.test(show) && /Too many/.test((await new Browser().login('ada', 'adapass')).text));
  const used = await Promise.all(Array.from({ length: 5 }, () => new Browser().post(LINK, { openplug_key: key })));
  check('it works once, also for five together', used.filter((r) => /Done\. That connection/.test(r.text)).length === 1 && used.filter((r) => /does not work any more/.test(r.text)).length === 4, used.map((r) => text(r.text).slice(0, 80)).join('|'));
  check('it does not log in', !used.some((r) => r.headers.getSetCookie().some((c) => c.startsWith('wordpress_logged_in'))));
  check('then the password opens again', (await new Browser().login('ada', 'adapass')).status === 302);
  check('a made-up link says what to do', /does not work any more/.test((await new Browser().open(`${LINK}&openplug_key=${'a'.repeat(43)}`)).text) && (await new Browser().open(`${LINK}&openplug_key[]=x`)).status === 200);
  // Its limits.
  const lock = async (name = 'ada') => { for (let i = 0; i < 5; i++) await new Browser().login(name, 'x'); };
  forget();
  clear();
  await lock();
  await ask('ada');
  const [first] = await wait(1);
  wp('user', 'update', 'ada', '--user_pass=adanew', '--skip-email');
  check('a new password ends it', /does not work any more/.test((await new Browser().post(LINK, { openplug_key: new URL(button(first)).searchParams.get('openplug_key') })).text));
  wp('user', 'update', 'ada', '--user_pass=adapass', '--skip-email');
  await ask('ada');
  const second = (await wait(2))[1];
  php(`global $wpdb;$wpdb->query("UPDATE $wpdb->options SET option_value=1 WHERE option_name LIKE '_transient_timeout_openplug_guard_unlock_%'");wp_cache_flush();return 1;`);
  check('so does half an hour', /does not work any more/.test((await new Browser().post(LINK, { openplug_key: new URL(button(second)).searchParams.get('openplug_key') })).text));
  for (let i = 0; i < 4; i++) await ask('ada');
  await sleep(1500);
  check('three a day for each address that is locked', mails().length === 3, mails().length);
  php(`for($i=0;$i<6;$i++)${G}send_link('ada','openplug_guard_fake'.$i,'203.0.113.'.$i);return 1;`);
  check('five a day for each administrator, wherever they are asked from', mails().length === 5, mails().length);
  forget();

  // Devices that don't need the code.
  const ada = twoStep('ada');
  const again = () => php(`update_user_meta(${ada},'openplug_guard_last',1);return 1;`);
  const enter = async (browser, trust) => {
    const step = await browser.login('ada', 'adapass');
    if (!step.to?.includes('openplug_guard')) return false;
    again();
    await browser.post(CODE, { openplug_code: totp(secret), ...(trust ? { openplug_trust: '1' } : {}) });
    return inside(browser);
  };
  const out = (browser) => { for (const name of Object.keys(browser.cookies)) if (!name.startsWith('openplug_guard_device')) delete browser.cookies[name]; };
  const free = async (browser) => { out(browser); return !(await browser.login('ada', 'adapass')).to?.includes('openplug_guard') && inside(browser); };
  const plain = new Browser();
  check('the code page asks whether to remember, and does not choose', /name="openplug_trust"(?![^>]*checked)/.test((await (async () => { await plain.login('ada', 'adapass'); return plain.open(CODE); })()).text));
  await enter(plain, false);
  check('not chosen: asked again', !(await free(plain)));
  const home = new Browser();
  check('chosen: in', await enter(home, true));
  const cookie = Object.entries(home.cookies).find(([k]) => k.startsWith('openplug_guard_device'));
  check('its token is random, and only its hash is kept', /^[A-Za-z0-9]{43}$/.test(cookie?.[1] ?? '') && !php(`return wp_json_encode(get_user_meta(${ada},'openplug_guard_devices',true));`).includes(cookie[1]));
  const copy = new Browser();
  copy.cookies = Object.fromEntries([cookie]);
  check('no code here for 30 days', await free(home));
  check('the token is new at each login: an old copy is worth nothing', !(await free(copy)) && home.cookies[cookie[0]] !== cookie[1]);
  check('the password is still asked', /not right/.test((await (async () => { const b = new Browser(); b.cookies = Object.fromEntries([[cookie[0], home.cookies[cookie[0]]]]); return b.login('ada', 'wrong'); })()).text));
  wp('user', 'create', 'bea', 'bea@example.test', '--role=administrator', '--user_pass=beapass');
  const bea = twoStep('bea');
  const thief = new Browser();
  thief.cookies = { [php(`return ${G}device_cookie(${bea});`)]: home.cookies[cookie[0]] };
  check('it is worth nothing for another person', (await thief.login('bea', 'beapass')).to?.includes('openplug_guard'));
  php(`$d=get_user_meta(${ada},'openplug_guard_devices',true);foreach($d as &$x)if($x['trust'])$x['trust']=time()-1;update_user_meta(${ada},'openplug_guard_devices',$d);return 1;`);
  check('after 30 days the code is asked again', !(await free(home)));
  await enter(home, true);
  page = (await home.open(TWO)).text;
  check('the page lists the devices', /Your devices/.test(page) && /This one/.test(page) && /No code until/.test(page));
  await home.post(TWO, form(page, 'value="forget"'));
  check('and forgets one', !(await free(home)));
  await enter(home, true);
  wp('user', 'update', 'ada', '--user_pass=adapass2', '--skip-email');
  wp('user', 'update', 'ada', '--user_pass=adapass', '--skip-email');
  check('a new password forgets them all', !(await free(home)));
  await enter(home, true);
  const other = new Browser();
  forget();
  await enter(other, true);
  const nonce = (await other.open('/wp-admin/profile.php')).text.match(/id="_wpnonce" name="_wpnonce" value="(\w+)"/)?.[1];
  await other.post('/wp-admin/admin-ajax.php', { action: 'destroy-sessions', nonce, user_id: String(ada) });
  check('“Log out everywhere else” is for them too', !(await free(home)) && await free(other));
  await enter(home, true);
  option({ remember: 0 });
  check('and the owner can say no for everybody', !(await free(home)));
  option({ remember: 1 });
  const boss = await admin.open(`/wp-admin/user-edit.php?user_id=${ada}`);
  await admin.post(`/wp-admin/user-edit.php?user_id=${ada}`, form(boss.text, 'openplug_guard_nonce').concat([['openplug_guard_forget', '1']]));
  check('another administrator can ask the code again everywhere', !(await free(other)) && php(`return ''!==${G}user_secret(${ada});`));
  await admin.post(`/wp-admin/user-edit.php?user_id=${ada}`, form((await admin.open(`/wp-admin/user-edit.php?user_id=${ada}`)).text, 'openplug_guard_nonce').concat([['openplug_guard_off', '1']]));
  check('or let in who has lost the phone', php(`return ''===${G}user_secret(${ada});`) && (await new Browser().login('ada', 'adapass')).to?.includes('/wp-admin/'));
  forget();

  // Addresses behind a proxy.
  const ip = (server, set = {}) => php(`foreach(array('HTTP_X_FORWARDED_FOR','HTTP_CF_CONNECTING_IP') as $k)unset($_SERVER[$k]);$s=${G}settings();$s->update(json_decode('${JSON.stringify({ ip_source: 'REMOTE_ADDR', ...set })}',true));foreach(json_decode('${JSON.stringify(server)}',true) as $k=>$v)$_SERVER[$k]=$v;$r=array(${G}ip(),${G}is_unsure());$s->update(array('ip_source'=>'REMOTE_ADDR'));return $r;`);
  check('Cloudflare is recognized without a setting', ip({ REMOTE_ADDR: '104.16.5.5', HTTP_CF_CONNECTING_IP: '8.8.4.4' }).join() === '8.8.4.4,false' && ip({ REMOTE_ADDR: '2606:4700::1', HTTP_CF_CONNECTING_IP: '8.8.4.4' })[0] === '8.8.4.4');
  check('who only says to be Cloudflare is not', ip({ REMOTE_ADDR: '203.0.113.5', HTTP_CF_CONNECTING_IP: '8.8.4.4' })[0] === '203.0.113.5');
  php(`update_option('openplug_guard_proxies',array('cloudflare'));return 1;`);
  check('nor with the setting, once the real one was seen', ip({ REMOTE_ADDR: '203.0.113.5', HTTP_CF_CONNECTING_IP: '8.8.4.4' }, { ip_source: 'HTTP_CF_CONNECTING_IP' })[0] === '203.0.113.5');
  php(`update_option('openplug_guard_proxies',array('198.51.100.1'));return 1;`);
  check('a proxy an administrator came through is known', ip({ REMOTE_ADDR: '198.51.100.1', HTTP_X_FORWARDED_FOR: '8.8.4.4' }, { ip_source: 'HTTP_X_FORWARDED_FOR' }).join() === '8.8.4.4,false');
  forget();
  const forged = php(`$s=${G}settings();$s->update(array('ip_source'=>'HTTP_X_FORWARDED_FOR'));$_SERVER['REMOTE_ADDR']='203.0.113.66';$n=0;for($i=0;$i<120;$i++){$_SERVER['HTTP_X_FORWARDED_FOR']='8.8.'.$i.'.4';if('refused'!==${G}add_mistake(${G}ip(),'ada'))$n++;}$s->update(array('ip_source'=>'REMOTE_ADDR'));delete_option('openplug_guard_proxies');return $n;`);
  check('a new made-up address each time does not get past the limit', forged === 50, forged);
  forget();
}

export async function checkup(admin) {
  const ada = php(`return username_exists('ada');`);
  wp('user', 'delete', 'vic', '--yes');
  wp('user', 'delete', 'bea', '--yes');
  forget();
  clear();
  const say = async (title) => line((await admin.open(PAGE)).text, title);

  // Each protection, with its button.
  option({ limit: 0, harden: [], headers: [], alerts: [], holes: 0 });
  await admin.login();
  const bare = (await admin.open(PAGE)).text;
  check('it counts what is missing', /[0-3] of 10 protections in place/.test(bare), bare.match(/\d of 10[^<]*/)?.[0]);
  check('it says what it does not see', /What this checkup does not see/.test(bare) && /Malware in plugins/.test(bare));
  check('the two risky ones carry a warning, and ask', /Careful:[^<]*WordPress app/.test(bare) && /what=xmlrpc[^>]*data-openplug-confirm="[^"]*stop working/.test(bare));
  const link = bare.match(/href="([^"]*what=limit&#038;[^"]*)"/)[1].replace(/&#038;/g, '&');
  check('a button needs its nonce', [400, 403].includes((await admin.open(link.replace(/_wpnonce=\w+/, '_wpnonce=0'))).status) && php(`return (int)${G}settings()->get('limit');`) === 0);
  const editor = new Browser();
  await editor.login('mario', 'right');
  check('and an administrator', (await editor.open(link)).status !== 200 && php(`return (int)${G}settings()->get('limit');`) === 0);
  await press(admin, 'limit');
  await press(admin, 'names');
  await press(admin, 'editor');
  await press(admin, 'headers');
  let page = (await admin.open(PAGE)).text;
  check('one by one, they are in place', ['Nobody can guess passwords without end', 'Usernames are not given away', 'Code can’t be changed from the dashboard', 'Browsers know how to protect your visitors'].every((t) => /In place/.test(line(page, t))), text(page).slice(0, 900));
  option({ limit: 0, harden: [], headers: [] });
  await admin.login();
  check('together, the four that need nothing', /4 protections turned on/.test(text(await press(admin, 'easy'))));
  const kept = php(`$s=${G}settings();return array($s->get('harden'),$s->get('headers'),$s->get('alerts'),$s->get('holes'),$s->get('required'));`);
  check('never XML-RPC, HTTPS for a year, messages or questions outside', !JSON.stringify(kept).match(/xmlrpc|hsts/) && kept[2].length === 0 && kept[3] === 0 && kept[4].length === 0, JSON.stringify(kept));
  await press(admin, 'xmlrpc');
  check('XML-RPC closes by itself', /xmlrpc/.test(php(`return ${G}settings()->get('harden');`).join()));
  const nonce = php(`wp_set_current_user(1);return 1;`) && (await admin.open(PAGE)).text;
  check('without HTTPS, no year of HTTPS is offered', !/what=hsts/.test(nonce) && /Use HTTPS on the whole site/.test(nonce));
  set({ bare: true });
  await sleep(100);
  await press(admin, 'headers');
  php(`${G}look_at_home();return 1;`);
  check('rules that do not arrive are not said to be there', /arrives without the rules/.test((await admin.open(PAGE)).text));
  set({});
  await press(admin, 'look');
  check('and then they are', /In place/.test(await say('Browsers know how')));
  php(`update_option('users_can_register',1);update_option('default_role','administrator');return 1;`);
  check('strangers as administrators: now', /^\s*Now/.test(await say('Who registers gets powers')) && /Who registers gets powers/.test((await admin.open('/wp-admin/index.php')).text));
  check('Site Health says so too', php(`return ${G}health_test()['status'];`) === 'critical');
  await press(admin, 'register');
  check('one button makes them subscribers', php(`return get_option('default_role');`) === 'subscriber' && /In place/.test(await say('Strangers get no powers')) && !/Who registers gets powers/.test((await admin.open('/wp-admin/index.php')).text));
  php(`update_option('users_can_register',0);return 1;`);
  // Two-step verification of the administrators.
  check('it starts from who is looking', /Your password alone opens the site/.test((await admin.open(PAGE)).text) && php(`return array()===${G}settings()->get('required');`));
  twoStep('admin');
  page = (await admin.open(PAGE)).text;
  check('then says who is missing', /administrators have two-step verification/.test(page) && /Missing: [^<]*ada/.test(page) && /what=required[^>]*data-openplug-confirm/.test(page));
  await press(admin, 'required');
  check('and asks them', php(`return ${G}settings()->get('required');`).includes('administrator') && (await (async () => { const b = new Browser(); await b.login('ada', 'adapass'); return b.open('/wp-admin/'); })()).to?.includes('openplug-two-step'));
  option({ required: [] });
  php(`foreach(${G}administrators() as $i){update_user_meta($i,'openplug_guard_secret','x');}return 1;`);
  check('all of them: in place', /In place/.test(await say('Administrators need their phone')));
  php(`foreach(${G}administrators() as $i){delete_user_meta($i,'openplug_guard_secret');}return 1;`);

  // Messages.
  forget();
  clear();
  check('nobody gets a message before saying yes', (await (async () => { wp('user', 'create', 'zed', 'zed@example.test', '--role=administrator', '--user_pass=zedpass'); return mails(); })()).filter((m) => /administrator/.test(m.subject)).length === 0);
  wp('user', 'delete', 'zed', '--yes');
  const told = text(await press(admin, 'alerts'));
  let box = mails();
  check('one button turns them on, and sends a message to try', /We wrote to/.test(told) && box.length === 1 && /do our messages arrive/.test(box[0].subject), `${told.slice(0, 200)} ${box.length}`);
  check('not in place until it arrives', /^\s*Soon/.test(await say('Do our messages arrive')));
  check('the button is for administrators', (await editor.open(button(box[0]))).status === 403 && /wp-login/.test((await new Browser().open(button(box[0]))).to ?? ''));
  check('pressed: in place', /our messages arrive at/.test(text((await admin.follow(await admin.open(button(box[0])))).text)) && /In place/.test(await say('You hear about what matters')));
  check('it works once', /already/.test(text((await admin.follow(await admin.open(button(box[0])))).text)));
  clear();
  wp('user', 'create', 'zed', 'zed@example.test', '--role=administrator', '--user_pass=zedpass');
  box = mails().filter((m) => /zed is now an administrator/.test(m.subject));
  check('a new administrator: one message', box.length === 1 && /Nobody who was logged in/.test(box[0].message), JSON.stringify(mails().map((m) => m.subject)));
  wp('user', 'set-role', 'mario', 'administrator');
  check('also when the role changes', mails().some((m) => /mario is now an administrator/.test(m.subject)));
  wp('user', 'set-role', 'mario', 'editor');
  clear();
  php(`global $wpdb;$wpdb->insert($wpdb->users,array('user_login'=>'ghost','user_pass'=>'x','user_email'=>'ghost@example.test','user_nicename'=>'ghost','user_registered'=>'2020-01-01'));$wpdb->insert($wpdb->usermeta,array('user_id'=>$wpdb->insert_id,'meta_key'=>$wpdb->prefix.'capabilities','meta_value'=>serialize(array('administrator'=>true))));wp_cache_flush();return 1;`);
  php(`${G}check_administrators();${G}check_administrators();return 1;`);
  check('and when someone writes it in the database', mails().filter((m) => /ghost is now an administrator/.test(m.subject)).length === 1);
  wp('user', 'delete', 'ghost', '--yes');
  clear();
  const laptop = new Browser({ 'user-agent': 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit Chrome/130 Safari/537' });
  await laptop.login('ada', 'adapass');
  box = mails();
  check('an administrator on a new device: one message', box.length === 1 && /ada logged in from a new device/.test(box[0].subject) && /Chrome on Windows/.test(box[0].message), JSON.stringify(box.map((m) => m.subject)));
  for (const name of Object.keys(laptop.cookies)) if (!name.startsWith('openplug_guard_device')) delete laptop.cookies[name];
  await laptop.login('ada', 'adapass');
  await new Browser().login('mario', 'right');
  for (let i = 0; i < 3; i++) await new Browser().login('mario', 'x');
  check('the second time, an editor, wrong passwords: none', mails().length === 1, mails().length);
  for (let i = 0; i < 8; i++) await new Browser().login('ada', 'adapass');
  check('five a day about a user, and the last one says so', mails().length === 5 && /last message of today/.test(mails()[4].message), mails().length);
  php(`for($i=0;$i<30;$i++)${G}alert('admin','x'.$i,array('y'),home_url(),'z');return 1;`);
  check('and an end for each kind', mails().filter((m) => /: x\d+$/.test(m.subject)).length <= 10 && mails().filter((m) => /: x\d+$/.test(m.subject)).length > 0);
  forget();
  set({ mail: true });
  php(`${G}alert('admin','lost',array('y'),home_url(),'z');return 1;`);
  check('a message that did not leave is not kept quiet', /Our messages do not leave/.test((await admin.open(PAGE)).text));
  set({});
  await press(admin, 'alerts');
  await admin.open(button(mails().at(-1)));
  check('until one arrives again', /In place/.test(await say('You hear about what matters')));
  php(`update_option('openplug_suite',array('email'=>'other@example.test','weekly'=>0));return 1;`);
  check('another address has to be tried too', /go to a new address/.test((await admin.open(PAGE)).text));
  php(`delete_option('openplug_suite');return 1;`);

  // The files of WordPress.
  const files = `${PAGE}&tab=files`;
  clear();
  set({ files: { 'wp-admin/about.php': 'x', 'wp-admin/gone.php': 'x', 'wp-includes/version.php': null } });
  // It goes on in the background: here, at once.
  const go = () => php(`while('more'===${G}run_check(20));return 1;`);
  const lookNow = async () => { await press(admin, 'files', files); go(); return (await admin.open(files)).text; };
  set({ files: { 'wp-admin/about.php': 'x', 'wp-admin/gone.php': 'x', 'wp-includes/version.php': null } });
  let looked = await lookNow();
  check('file check finds what is wrong', /3 files need a look/.test(looked) && ['wp-admin/about.php', 'wp-admin/gone.php', 'wp-includes/version.php'].every((f) => looked.includes(`<code>${f}</code>`)), text(looked).slice(0, 380) + JSON.stringify(php(`return array(get_option('openplug_guard_files'),${G}check_job(true));`)).slice(0, 300));
  check('it leads to the page that puts them back', looked.includes('update-core.php'));
  check('wordpress.org is not told which site asks', asked().every((r) => !JSON.stringify(r.args['user-agent'] ?? '').includes('openplug.local') || !r.url.includes('checksums')) && asked().some((r) => r.url.includes('checksums')), JSON.stringify(asked().map((r) => r.args['user-agent'])));
  check('the checkup and the Dashboard say so', /^\s*Now/.test(await say('3 files need a look')) && /3 files need a look/.test((await admin.open('/wp-admin/index.php')).text));
  await press(admin, 'known', files);
  check('files the owner knows are not shown again', /as it was published/.test((await admin.open(files)).text));
  const old = () => php(`$r=get_option('openplug_guard_files');$r['time']=time()-8*DAY_IN_SECONDS;update_option('openplug_guard_files',$r);${G}check_files_weekly();while('more'===${G}run_check(20));return 1;`);
  clear();
  old();
  check('nor written about', mails().length === 0);
  set({ files: { 'wp-admin/about.php': 'x', 'wp-admin/gone.php': 'x', 'wp-includes/version.php': null, 'wp-admin/admin.php': 'x' } });
  old();
  old();
  check('a new one is, once', mails().length === 1 && /file needs a look/.test(mails()[0].subject) && mails()[0].message.includes('wp-admin/admin.php') && !mails()[0].message.includes('gone.php'), JSON.stringify(mails().map((m) => m.subject)));
  set({});
  looked = await lookNow();
  check('and says when all is well', /Every file we compared is as it was published/.test(looked));
  set({ down: true });
  looked = await lookNow();
  check('no list, no answer', /did not send the list|could not be compared/.test(looked));
  php("$r=get_option('openplug_guard_files');$r['version']='1.0';update_option('openplug_guard_files',$r);return 1;");
  check('nothing said about another version', /not checked lately/.test((await admin.open(files)).text));
  set({});
  await lookNow();
  option({ alerts: [] });
  clear();
  old();
  check('every week only for who asked for it', asked().length === 0);

  // Known holes. Two plugins as if from WordPress.org, one made for a customer.
  const plugins = `${path}/wp-content/plugins`;
  const make = (slug, readme, version = '2.0') => { mkdirSync(`${plugins}/${slug}`, { recursive: true }); writeFileSync(`${plugins}/${slug}/${slug}.php`, `<?php\n/* Plugin Name: ${slug}\nVersion: ${version} */`); if (readme) writeFileSync(`${plugins}/${slug}/readme.txt`, `=== ${slug} ===\nStable tag: ${version}\n`); };
  make('zz-gallery', true);
  make('zz-slider', true);
  make('zz-client-rossi', false);
  const offer = (version) => php(`wp_clean_plugins_cache(false);$t=get_site_transient('update_plugins');$t=is_object($t)?$t:new stdClass;$t->last_checked=time();$t->response=array('zz-gallery/zz-gallery.php'=>(object)array('slug'=>'zz-gallery','plugin'=>'zz-gallery/zz-gallery.php','new_version'=>'${version}','package'=>'x','url'=>''));set_site_transient('update_plugins',$t);return 1;`);
  offer('2.4');
  const hole = (max, more = {}) => ({ operator: { min_version: null, min_operator: null, max_version: max, max_operator: 'lt', unfixed: '0', closed: '0', ...more }, name: 'x', source: [] });
  set({ holes: { 'zz-gallery': { vulnerability: [hole('1.5'), hole('2.4')] } } });
  clear();
  page = (await admin.open(files)).text;
  php(`${G}ask_holes();do_action('openplug_guard_daily');return 1;`);
  check('no question leaves before a yes', !asked().some((r) => r.url.includes('wpvulnerability')) && /Nothing leaves until you say yes/.test(page));
  check('it shows exactly the names, and those that never leave', /<code>zz-gallery<\/code>/.test(page) && !/<code>zz-client-rossi/.test(page) && /Never sent[^<]*zz-client-rossi/.test(page));
  looked = await press(admin, 'ask_on', files);
  const sent = asked().filter((r) => r.url.includes('wpvulnerability'));
  check('it asks about those, and says nothing else', sent.length > 1 && sent.every((r) => /^https:\/\/www\.wpvulnerability\.net\/plugin\/[a-z0-9._-]+\/$/.test(r.url)) && !JSON.stringify(sent).match(/openplug\.local|rossi|2\.0|example\.test/), JSON.stringify(sent.map((r) => [r.url, r.args['user-agent'], r.args.body])).slice(0, 600));
  check('“Solved in 2.4”, with “Update now”', /zz-gallery 2\.0 has a known hole/.test(looked) && /Solved in 2\.4/.test(looked) && /update\.php\?action=upgrade-plugin&#038;plugin=zz-gallery(%2F|\/)zz-gallery\.php&#038;_wpnonce=\w+"[^>]*>Update now/.test(looked), looked.match(/openplug-status[\s\S]{0,900}/)?.[0]);
  check('it shows when the answer came', /Oldest answer/.test(looked));
  check('and the checkup says: now', /^\s*Now/.test(await say('zz-gallery 2\\.0 has a known hole')));
  check('the hole goes in the summary of the week', JSON.stringify(php(`return apply_filters('openplug_weekly',array());`)).includes('zz-gallery 2.0 has a known hole'));
  offer('2.3');
  check('an update that does not solve it is not offered as the solution', !/>Update now/.test((await admin.open(files)).text) && /Look for updates/.test((await admin.open(files)).text));
  const about = (answer) => { set({ holes: { 'zz-slider': answer } }); return php(`delete_option('openplug_guard_holes');${G}ask_holes(true);$h=${G}holes();$w=array_values(array_filter($h['holes'],function($p){return 'zz-slider'===$p['slug'];}));return array($w?array($w[0]['open'],$w[0]['fixed'],$w[0]['after'],$w[0]['ready']):null,in_array('zz-slider',$h['silent'],true),(bool)wp_list_filter($h['gone'],array('slug'=>'zz-slider')),in_array('zz-slider',$h['unknown'],true));`); };
  const cases = [
    [{ vulnerability: [hole('2.0')] }, [null, false, false, false], 'solved in the version there is'],
    [{ vulnerability: [hole('2.0', { max_operator: 'le' })] }, [[false, '', '2.0', false], false, false, false], 'up to and with this version'],
    [{ vulnerability: [hole('3.0', { min_version: '2.5', min_operator: 'ge' })] }, [null, false, false, false], 'only in later versions'],
    [{ vulnerability: [hole('3.0', { min_version: '1.0', min_operator: 'ge' }), hole('2.2')] }, [[false, '3.0', '', false], false, false, false], 'the version that solves all of them'],
    [{ vulnerability: [hole(null, { unfixed: '1' })] }, [[true, '', '', false], false, false, false], 'nobody has solved it'],
    [{ closed: 1 }, [null, false, true, false], 'removed from WordPress.org'],
    [{ name: null }, [null, false, false, true], 'not in the list'],
    [{ raw: '<html>busy</html>' }, [null, true, false, false], 'an answer that makes no sense'],
    [{ raw: { error: 0, data: { name: 'x', plugin: 'another', vulnerability: null } } }, [null, true, false, false], 'an answer about another plugin'],
  ];
  for (const [answer, expected, name] of cases) { const got = about(answer); check(`holes: ${name}`, JSON.stringify(got) === JSON.stringify(expected), JSON.stringify(got)); }
  // Without an answer it never says that all is well.
  set({});
  php(`${G}ask_holes(true);return 1;`);
  const total = php(`$h=${G}holes();return array(count($h['holes']),count($h['silent']));`);
  page = (await admin.open(files)).text;
  check('all answered: it says so', total.join() === '0,0' && /No known hole in \d+ plugins?/.test(page) && /In place/.test(await say('No known hole in your plugins')), total);
  php(`$o=get_option('openplug_guard_holes');foreach($o['answers'] as &$a)$a['time']-=4*DAY_IN_SECONDS;update_option('openplug_guard_holes',$o);return 1;`);
  set({ down: true });
  clear();
  page = await press(admin, 'ask', files);
  check('silent for days: it says that it does not know', /No answer about your plugins yet/.test(page) && !/No known hole/.test(page) && /^\s*Soon/.test(await say('Some of your plugins could not be checked')), text(page).slice(0, 600));
  check('it stops after three, and tries later', asked().filter((r) => r.url.includes('wpvulnerability')).length <= 3 && php(`return wp_next_scheduled('openplug_guard_ask')>time()+HOUR_IN_SECONDS;`));
  set({});
  await press(admin, 'ask', files);
  make('zz-slider', true, '1.0');
  php(`wp_clean_plugins_cache(false);return 1;`);
  check('an answer about a later version does not count for an older one', php(`return in_array('zz-slider',${G}holes()['silent'],true);`));
  await press(admin, 'ask_off', files);
  clear();
  php(`do_action('openplug_guard_daily');return 1;`);
  check('stopped: nothing asked, nothing kept', !asked().some((r) => r.url.includes('wpvulnerability')) && php(`return get_option('openplug_guard_holes');`) === false);
  for (const slug of ['zz-gallery', 'zz-slider', 'zz-client-rossi']) rmSync(`${plugins}/${slug}`, { recursive: true });
  php(`delete_site_transient('update_plugins');wp_clean_plugins_cache(false);return 1;`);

  // The first steps of a new site.
  forget();
  clear();
  php(`foreach(array('openplug_guard','openplug_guard_post','openplug_suite') as $n)delete_option($n);${G}settings()->begin();return 1;`);
  page = (await admin.open(PAGE)).text;
  check('a new site starts with three steps', /openplug-steps/.test(page) && /Where can we write to you/.test(page));
  const step = async (html, extra) => (await admin.follow(await post(admin, html, 'openplug-guard-setup', extra))).text;
  page = await step(page, { email: 'not an address' });
  check('a wrong address is said, and stays there', /not an email address/.test(page) && /Where can we write/.test(page) && mails().length === 0);
  set({ mail: true });
  page = await step(page, { email: 'me@example.test' });
  check('so is a message that can’t leave', /could not send the message/.test(page) && php(`return ${G}settings()->get('alerts');`).length === 0);
  set({});
  page = await step(page, { email: 'me@example.test', weekly: '1' });
  box = mails();
  check('the message leaves, the choices are kept', box.length === 1 && [box[0].to].flat().join() === 'me@example.test' && php(`return array(get_option('openplug_suite')['email'],get_option('openplug_suite')['weekly'],count(${G}settings()->get('alerts')));`).join() === 'me@example.test,1,3', JSON.stringify(box.map((m) => [m.to, m.subject])));
  check('then the plugins, with what would be sent', /Shall we check your plugins/.test(page) && /We wrote to me@example\.test/.test(page) && /It sends the name of the folder/.test(page));
  page = await step(page, { skip: '1' });
  check('a no asks nothing', /your phone/.test(page) && !asked().some((r) => r.url.includes('wpvulnerability')) && php(`return (int)${G}settings()->get('holes');`) === 0);
  const end = await admin.follow(await post(admin, page, 'openplug-guard-setup'));
  check('the last step leads to the code to scan', /Scan this with your phone/.test(end.text) && /protections in place/.test((await admin.open(PAGE)).text));
  php(`foreach(array('openplug_guard','openplug_suite') as $n)delete_option($n);return 1;`);

  // Personal data.
  wp('user', 'update', 'ada', '--user_pass=adapass', '--skip-email');
  option({ alerts: ['device'] });
  await new Browser().login('ada', 'adapass');
  const data = php(`$e=${G}export_personal_data('ada@example.test');return array(count($e['data']),wp_json_encode($e['data']));`);
  check('a person can have what is written about them', data[0] > 1 && /Devices used to log in/.test(data[1]) && !/"mario"/.test(data[1]), data[0]);
  const gone = php(`global $wpdb;$r=${G}erase_personal_data('ada@example.test');return array($r['items_removed'],(int)$wpdb->get_var("SELECT COUNT(*) FROM ".${G}table()." WHERE username='ada'"),get_user_meta(${ada},'openplug_guard_devices',true));`);
  check('and have it deleted', gone[0] > 1 && gone[1] === 0 && gone[2] === '', JSON.stringify(gone));
  option({ alerts: [] });
  await admin.login();
  await admin.open('/wp-admin/'); // The summary of the week is not wanted any more, so it is not planned.
  rmSync(`${path}/wp-content/mu-plugins/guard-world.php`);
  await sleep(2100);
}
