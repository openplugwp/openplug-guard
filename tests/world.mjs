// What the site would send out, kept in files, and what others would answer. Nothing leaves while testing.
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { path } from './lib.mjs';

export const PAGE = '/wp-admin/admin.php?page=openplug-guard';
export const TWO = '/wp-admin/admin.php?page=openplug-two-step';
const folder = `${path}/wp-content`;
const read = (name) => (existsSync(`${folder}/${name}`) ? readFileSync(`${folder}/${name}`, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
/** Messages: to, subject, message. */
export const mails = () => read('mails.log');
/** Requests to other servers: url, args. */
export const asked = () => read('asked.log');
export const clear = () => ['mails.log', 'asked.log'].forEach((n) => rmSync(`${folder}/${n}`, { force: true }));
/** Address of the button of a message. */
export const button = (mail) => mail?.message.match(/<a href="([^"]+)"/)?.[1].replace(/&#038;|&amp;/g, '&') ?? '';
/** Waits for a message that leaves after the answer. */
export const wait = async (number, ms = 6000) => { for (let i = 0; i < ms / 100 && mails().length < number; i++) await sleep(100); return mails(); };
/** What is wrong with the world: mail (does not leave), files (PHP that changes the sums $s), holes (slug => answer), down (the service is silent),
 * originals (end of the address => content in base64), stolen (passwords in the public lists). */
export const set = (state) => writeFileSync(`${folder}/world.json`, JSON.stringify(state));

export async function world() {
  mkdirSync(`${folder}/mu-plugins`, { recursive: true });
  set({});
  writeFileSync(`${folder}/mu-plugins/guard-world.php`, `<?php
function guard_world(){return json_decode(file_get_contents(WP_CONTENT_DIR.'/world.json'),true);}
add_filter('pre_wp_mail',function($r,$m){if(!empty(guard_world()['mail']))return false;file_put_contents(WP_CONTENT_DIR.'/mails.log',wp_json_encode($m)."\\n",FILE_APPEND|LOCK_EX);return true;},10,2);
add_filter('pre_http_request',function($r,$a,$u){
  $w=guard_world();
  if(0===strpos($u,home_url())){return empty($w['bare'])?$r:array('response'=>array('code'=>200),'headers'=>array(),'cookies'=>array(),'body'=>'');}
  file_put_contents(WP_CONTENT_DIR.'/asked.log',wp_json_encode(array('url'=>$u,'args'=>$a))."\\n",FILE_APPEND|LOCK_EX);
  $say=function($d,$c=200){return array('response'=>array('code'=>$c),'headers'=>array(),'cookies'=>array(),'body'=>is_string($d)?$d:json_encode($d));};
  if(false!==strpos($u,'core/checksums')&&empty($w['down'])){
    $s=array();foreach(array('wp-admin','wp-includes') as $d)foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH.$d,FilesystemIterator::SKIP_DOTS)) as $f)$s[substr($f->getPathname(),strlen(ABSPATH))]=md5_file($f->getPathname());
    foreach(glob(ABSPATH.'*.php') as $f)if('wp-config.php'!==basename($f))$s[basename($f)]=md5_file($f);
    foreach(isset($w['files'])?$w['files']:array() as $f=>$v){if(null===$v)unset($s[$f]);else $s[$f]=$v;}
    return $say(array('checksums'=>$s));
  }
  if(preg_match('#^https://www\\.wpvulnerability\\.net/plugin/([^/]+)/$#',$u,$m)&&empty($w['down'])){
    $h=isset($w['holes'][$m[1]])?$w['holes'][$m[1]]:array();
    if(isset($h['raw']))return $say($h['raw']);
    return $say(array('error'=>0,'message'=>null,'data'=>$h+array('name'=>$m[1],'plugin'=>$m[1],'closed'=>null,'vulnerability'=>null)));
  }
  foreach(isset($w['originals'])?$w['originals']:array() as $f=>$b)if(false!==strpos($u,'svn.wordpress.org/')&&substr($u,-strlen($f))===$f)return $say(base64_decode($b));
  if(isset($w['stolen'])&&preg_match('#^https://api\\.pwnedpasswords\\.com/range/(\\w{5})$#',$u,$m)){
    $b="0018A45C4D1DEF81644B54AB7F969B88D65:0\\r\\n";
    foreach($w['stolen'] as $p){$s=strtoupper(sha1($p));if(0===strpos($s,$m[1]))$b.=substr($s,5).":42\\r\\n";}
    return $say($b);
  }
  return new WP_Error('off','off');
},10,3);
add_filter('wp_is_application_passwords_available','__return_true');
`);
  await sleep(2200);
  clear();
}
