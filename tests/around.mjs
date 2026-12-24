// What happens around a restore: while it waits for an answer, while the site is closed, with one plugin alone, and going back.
// The faults of the third review, and kills in the parts that answer them. Alone: npm test backup -- --script /abs/around-run.mjs
import { chmodSync, existsSync, readdirSync, readFileSync, renameSync, statSync, utimesSync, writeFileSync } from 'node:fs';
import { Browser, check, wp } from './lib.mjs';
import { attempt, backup, clean, content, dies, get, kill, last, php, plugin, read, rm, visit, wait, what, write } from './accidents.mjs';

const has = (title) => php(`wp_cache_flush();return (int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_title='${title}' AND post_status='publish'");`);
const order = (title) => php(`return wp_insert_post(array('post_type'=>'post','post_status'=>'publish','post_title'=>'${title}'));`);
const phase = () => php(`$j=call_user_func($b.'job');return $j?$j['phase']:null;`);
// Where a visit or WP-Cron is already at work, it waits for it: on a slow computer that takes its time.
const loop = `$last=null;$i=0;$t=time();while(call_user_func($b.'job')&&(empty($last['busy'])||!empty($last['stuck'])?$i++<90:time()-$t<180)){$last=call_user_func($b.'step');if(!empty($last['busy'])&&empty($last['stuck']))sleep(1);}`;
const until = `$last=null;$i=0;$t=time();while(($j=call_user_func($b.'job'))&&'wait'!==$j['phase']&&(empty($last['busy'])?$i++<90:time()-$t<180)){$last=call_user_func($b.'step');if(!empty($last['busy']))sleep(1);}`;
/** Goes on with visits alone, until it ends or somebody has to answer. */
const visits = async (more = async () => {}) => {
  const from = Date.now();
  for (let i = 0; Date.now() - from < 180000 && ![null, 'wait'].includes(phase()); i++) { await get('/'); await wait(300); await more(i); }
};
/** What the work looks like now, to understand a failure. */
const now = () => php(`$j=call_user_func($b.'job');return $j?array_intersect_key($j,array_flip(array('phase','around','note','why','tries','looks'))):null;`);
const start = (id, list) => `$r=call_user_func($b.'start_restore','${id}',array(${list}),true);`;
const plain = (html) => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
/** Whether a post is in a backup of the database. */
const inside = (id, text) => php(`$f=glob(call_user_func($b.'folder').'/${id}/*.sql.gz');$n=0;foreach($f as $x)$n+=substr_count(implode('',gzfile($x)),'${text}');return $n;`);
const kept = () => php(`return array_values(array_map(function($x){return array($x['id'],$x['kept']??null);},array_filter(call_user_func($b.'backups'),function($x){return 'back'===($x['origin']??'');})));`);
const one = (id, item, more = '') => `${more}$r=call_user_func($b.'restore_one','${id}','plugin:${item}/${item}.php');return is_wp_error($r)?array('error'=>$r->get_error_message()):$r;`;
const rooms = () => readdirSync(content).filter((n) => n.startsWith('openplug-one-'));
const mode = (name) => (existsSync(`${content}/${name}`) ? (statSync(`${content}/${name}`).mode & 0o777).toString(8) : null);

export async function around() {
  const skip = ['*.log', ...['plugins', 'uploads', 'themes'].flatMap((d) => readdirSync(`${content}/${d}`).map((n) => `${d}/${n}`)), ...readdirSync(content).filter((n) => !['plugins', 'uploads', 'themes', 'mu-plugins'].includes(n)), 'mu-plugins/openplug-test.php'];
  php(`call_user_func($b.'settings')->update(array('schedule'=>'off','tell'=>'never','keep'=>100,'folder'=>'','skip'=>json_decode('${JSON.stringify(skip)}',true)));return 1;`);
  const page = php(`return wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Shop','post_content'=>'hello'));`);

  /** A restore that stops and asks: with the plugin of that day, the pages give an error. */
  const waiting = async (code = "add_action('template_redirect',function(){if(is_page())undefined_shop();});") => {
    plugin('opb-shop', code);
    wp('plugin', 'activate', 'opb-shop');
    await what("'database','plugins'");
    const b = backup();
    plugin('opb-shop', '// good now');
    await wait();
    const r = php(`${start(b[1], "'database','plugins'")}${until}return $r;`);
    await wait();
    return [b[1], r, phase()];
  };

  await attempt('R1 an order that arrives while it waits', async () => {
    const w = await waiting();
    check('R1 it waits, with the site open', w[1] === true && w[2] === 'wait' && (await get('/')) === 200, w);
    order('ORDER R1');
    const admin = new Browser();
    await admin.login();
    const html = (await admin.open('/wp-admin/admin.php?page=openplug-backup&tab=backups')).text;
    const link = html.match(/href="([^"]*openplug_backup_answer[^"]*id=back[^"]*)"[^>]*data-openplug-confirm="([^"]*)"/);
    check('R1 the question says that it leaves the site', /something was written on it/.test(plain(html)) && /stays in a backup/.test(link?.[2] ?? ''), link?.[2]);
    await admin.follow(await admin.open(link[1].replace(/&(?:#038|amp);/g, '&')));
    php(`${loop}return 1;`);
    await wait();
    const [copy] = kept();
    check('R1 the site is as it was', has('ORDER R1') === 0 && read('plugins/opb-shop/opb-shop.php').includes('good now') && (await visit()) === 200 && clean(), JSON.stringify(last()));
    check('R1 the order is in a backup that is never deleted by itself', copy?.[1] === true && inside(copy[0], 'ORDER R1') > 0, JSON.stringify(kept()));
    check('R1 and where it is, is said', /meantime is in the backup/.test(last().message ?? ''), JSON.stringify(last()));
  });

  await attempt('R1b killed while it copies', async () => {
    const before = kept().length;
    await waiting();
    order('ORDER R1b');
    // Three times, at the first lines of the copy.
    const dead = [1, 2, 3].map((n) => dies(`$n=0;add_filter('query',function($q)use(&$n){if(0===strpos($q,'SHOW CREATE TABLE')&&++$n>=${n * 2})${kill}return $q;});${n === 1 ? "call_user_func($b.'answer_restore',false);" : ''}${loop}return 1;`));
    const closed = await get('/');
    php(`${loop}return 1;`);
    await wait();
    const now = kept();
    check('R1b the site comes back, and the order is kept', dead.includes('SIGKILL') && has('ORDER R1b') === 0 && (await visit()) === 200 && clean() && now.length === before + 1 && inside(now[0][0], 'ORDER R1b') > 0, JSON.stringify([dead, closed, now, last()]));
  });

  await attempt('R1c the copy can not be made', async () => {
    await waiting();
    order('ORDER R1c');
    const no = `add_filter('query',function($q){return preg_match('/^SHOW CREATE TABLE/',$q)?'NOT A QUERY':$q;});$wpdb->suppress_errors(true);`;
    php(`${no}$r=call_user_func($b.'answer_restore',false);for($i=0;$i<20&&($j=call_user_func($b.'job'))&&'wait'!==$j['phase'];$i++)call_user_func($b.'step');return 1;`);
    check('R1c nothing is lost: it waits and says why', phase() === 'wait' && has('ORDER R1c') === 1 && (await get('/')) === 200 && /could not be copied/.test(php(`return call_user_func($b.'job')['note'];`)), JSON.stringify(php(`return call_user_func($b.'job');`)).slice(0, 400));
    php(`call_user_func($b.'answer_restore',false);${loop}return 1;`);
    await wait();
    check('R1c asked again, it goes back', has('ORDER R1c') === 0 && clean() && (await visit()) === 200, JSON.stringify(last()));
  });

  await attempt('R1d the file undo.txt while it waits', async () => {
    const before = kept().length;
    await waiting();
    order('ORDER R1d');
    writeFileSync(`${content}/${readdirSync(content).find((n) => n.startsWith('openplug-restore'))}/undo.txt`, '');
    for (let i = 0; i < 40 && phase(); i++) { await get('/'); await wait(500); }
    await wait();
    const now = kept();
    check('R1d visits alone take it back, and the order is kept', has('ORDER R1d') === 0 && (await visit()) === 200 && clean() && now.length === before + 1 && inside(now[0][0], 'ORDER R1d') > 0, JSON.stringify([phase(), now, last()]));
  });

  await attempt('R2 one plugin, and the server stops', async () => {
    plugin('opb-form', '/* Version: 1 */');
    await what("'plugins'");
    const b = backup();
    const today = async () => { plugin('opb-form', '/* Version: 2 */ // today'); write('plugins/opb-form/data.log', 'left out'); write('plugins/opb-form/new.php', '<?php // of version 2'); await wait(); };
    const same = () => (read('plugins/opb-form/opb-form.php') ?? '').includes('today') && read('plugins/opb-form/data.log') === 'left out' && read('plugins/opb-form/new.php') !== null;
    wp('plugin', 'activate', 'opb-form');
    for (const at of ['swap', 'look']) {
      await today();
      // Stopped while the site is looked at: the new version is in its place.
      const dead = dies(one(b[1], 'opb-form', `add_filter('pre_http_request',function($r){if(($g=glob(WP_CONTENT_DIR.'/openplug-one-*/note.json'))&&strpos(file_get_contents($g[0]),'"look"'))${kill}return $r;});`));
      const room = `${content}/${rooms()[0]}`;
      const note = JSON.parse(readFileSync(`${room}/note.json`, 'utf8'));
      if (at === 'swap') {
        // As if it had been between the two changes of name: nothing is in the place of the plugin.
        for (const name of note.stay.map(decodeURIComponent)) if (existsSync(`${content}/plugins/opb-form/${name}`)) renameSync(`${content}/plugins/opb-form/${name}`, `${room}/old/plugins/opb-form/${name}`);
        renameSync(`${content}/plugins/opb-form`, `${room}/new/plugins/opb-form`);
        writeFileSync(`${room}/note.json`, JSON.stringify({ ...note, at: 'swap' }));
      }
      const seen = await visit();
      await wait();
      check(`R2 stopped (${at}): a visit puts the plugin back, with its files`, dead === 'SIGKILL' && seen === 200 && same() && rooms().length === 0 && wp('plugin', 'is-active', 'opb-form') === '', JSON.stringify([dead, seen, read('plugins/opb-form/opb-form.php'), read('plugins/opb-form/data.log'), rooms(), note]));
      const admin = new Browser();
      await admin.login();
      check(`R2 stopped (${at}): it is said`, /server stopped while another version/.test((await admin.open('/wp-admin/admin.php?page=openplug-backup')).text));
    }
    // With that version the site breaks: it comes back by itself.
    plugin('opb-form', "/* Version: 1 */if('cli'!==PHP_SAPI)undefined_old();");
    await what("'plugins'");
    const bad = backup();
    await today();
    const r = php(one(bad[1], 'opb-form'));
    await wait();
    check('R2 a version that breaks the site is taken away', /gives an error/.test(r.error ?? '') && same() && (await get('/')) === 200 && rooms().length === 0, JSON.stringify([r, read('plugins/opb-form/opb-form.php'), await get('/')]));
  });

  await attempt('R3 one plugin, and files put there later', async () => {
    plugin('opb-form', '/* Version: 1 */');
    write('plugins/opb-form/secret.php', '<?php // password');
    write('plugins/opb-form/run.sh', '#!/bin/sh');
    chmodSync(`${content}/plugins/opb-form/secret.php`, 0o600);
    chmodSync(`${content}/plugins/opb-form/run.sh`, 0o755);
    await what("'plugins'");
    const b = backup();
    await wait(1000);
    write('plugins/opb-form/uploads/customer.txt', 'sent by a customer');
    let r = php(one(b[1], 'opb-form'));
    check('R3 what a customer sent stays', !r.error && read('plugins/opb-form/uploads/customer.txt') === 'sent by a customer', JSON.stringify(r));
    check('R3 permissions stay', mode('plugins/opb-form/secret.php') === '600' && mode('plugins/opb-form/run.sh') === '755', [mode('plugins/opb-form/secret.php'), mode('plugins/opb-form/run.sh')]);
    // An update later, then back: the files of the new version go, but the version stays for a month.
    plugin('opb-form', '/* Version: 2 */ // two');
    write('plugins/opb-form/of-two.php', '<?php');
    const later = Date.now() / 1000 + 120; // A customer, some time after the update.
    utimesSync(`${content}/plugins/opb-form/uploads/customer.txt`, later, later);
    r = php(one(b[1], 'opb-form'));
    const list = php(`return call_user_func($b.'recent_updates');`);
    check('R3 the version of now is kept for a while', !r.error && read('plugins/opb-form/uploads/customer.txt') === 'sent by a customer' && !read('plugins/opb-form/opb-form.php').includes('two') && JSON.stringify(list).includes('opb-form'), JSON.stringify([r, list]).slice(0, 500));
  });

  await attempt('R4 tasks of others while the site is closed', async () => {
    plugin('opb-renew', "add_action('opb_renew',function(){wp_insert_post(array('post_type'=>'post','post_status'=>'publish','post_title'=>'RENEWAL'));file_put_contents(WP_CONTENT_DIR.'/opb-charged.txt',implode(' ',array(microtime(true),getmypid(),PHP_SAPI,$GLOBALS['doing_wp_cron']??'-',$_SERVER['REQUEST_URI']??'-')).PHP_EOL,FILE_APPEND);});");
    wp('plugin', 'activate', 'opb-renew');
    const due = Date.now() + 30000;
    php("wp_schedule_single_event(time()+30,'opb_renew');return 1;"); // Due once the backup is made.
    await what("'database','plugins'");
    const b = backup();
    await wait(Math.max(0, due + 1000 - Date.now()));
    php(`${start(b[1], "'database','plugins'")}delete_transient('doing_cron');return $r;`);
    const closed = await get('/');
    await get('/wp-cron.php');
    await wait(1500);
    let cli = '';
    try { cli = wp('cron', 'event', 'run', '--due-now'); } catch (error) { cli = String(error.stderr ?? error); }
    check('R4 nobody is charged for an order that would be lost', closed === 503 && read('opb-charged.txt') === null, JSON.stringify([closed, read('opb-charged.txt'), cli]));
    php(`${loop}return 1;`);
    await wait();
    php("delete_transient('doing_cron');return 1;");
    for (let i = 0; i < 20 && read('opb-charged.txt') === null; i++) { await get('/wp-cron.php'); await wait(1000); }
    check('R4 the task runs later, on the restored site, and stays', last().ok && (read('opb-charged.txt') ?? '').trim().split('\n').length === 1 && read('opb-charged.txt') !== null && has('RENEWAL') === 1 && clean(), JSON.stringify([last(), read('opb-charged.txt'), has('RENEWAL'), now()]));
    rm('opb-charged.txt');
  });

  await attempt('R5 pages that stop halfway or do not answer', async () => {
    let w = await waiting("add_action('wp_footer',function(){if(is_page()){echo str_repeat(' ',9000);flush();undefined_shop();}});");
    let around = php(`return call_user_func($b.'job')['around']??null;`);
    check('R5 a page cut in the middle is asked about', w[2] === 'wait' && Object.values(around ?? {}).includes(1), JSON.stringify([w, around, last()]));
    php(`call_user_func($b.'answer_restore',true);${loop}return 1;`);
    check('R5 kept as it is, it ends', clean() && phase() === null, JSON.stringify(last()));
    w = await waiting("add_action('template_redirect',function(){if(is_page())sleep(45);});");
    around = php(`return call_user_func($b.'job')['around']??null;`);
    check('R5 a page that never answers too', w[2] === 'wait' && Object.values(around ?? {}).includes(0), JSON.stringify([w, around, last()]));
    php(`call_user_func($b.'answer_restore',false);${loop}return 1;`);
    await wait();
    check('R5 and it goes back', clean() && read('plugins/opb-shop/opb-shop.php').includes('good now'), JSON.stringify(last()));
  });

  await attempt('R6 the history', async () => {
    const admin = new Browser();
    await admin.login();
    await admin.open('/wp-admin/admin.php?page=openplug-history');
    await what("'database'");
    const b = backup();
    php(`${start(b[1], "'database'")}return $r;`);
    // Ended by visits, and the first to come after is a program.
    await visits();
    const left = now();
    await get('/?rest_route=/');
    const again = new Browser();
    await again.login();
    await again.open('/wp-admin/index.php');
    const html = (await again.open('/wp-admin/admin.php?page=openplug-history')).text;
    const line = [...html.matchAll(/<li[\s\S]*?<\/li>/g)].map((m) => m[0]).find((t) => /brought back|restored/i.test(t)) ?? '';
    check('R6 a restore that visits have ended is written', line !== '' && phase() === null, JSON.stringify([left, last(), line]));
    check('R6 it is not undone with one click', !line.includes('openplug_history_turn') && line.includes(`restore=`), line);
    order('ORDER R6');
    const turn = php(`$l=\\OpenPlug\\Backup\\Actions::run('openplug/list-changes',array(),false);$c=array_values(array_filter($l['changes'],function($x){return isset($x['undo_with']);}));$u=$c?\\OpenPlug\\Backup\\Actions::run('openplug/undo-change',array('id'=>$c[0]['id']),false):null;return array($c?$c[0]:null,is_wp_error($u)?$u->get_error_code():$u);`);
    check('R6 nor by an AI', turn[0]?.can_undo === false && turn[1] === 'openplug_asks' && phase() === null && has('ORDER R6') === 1, JSON.stringify(turn));
  });

  await attempt('R8 going back takes away what the restore had brought', async () => {
    write('mu-plugins/opb-old-host.php', "<?php add_action('wp_head',function(){echo '<!--old host-->';});");
    plugin('opb-gone', '');
    await what("'database','plugins','others'");
    const b = backup();
    rm('mu-plugins/opb-old-host.php', 'plugins/opb-gone');
    await wait();
    const runs = async () => (await new Browser().open('/')).text.includes('old host');
    const go = async (stop) => {
      php(`${start(b[1], "'database','plugins','others'")}${loop}return $r;`);
      await wait();
      const left = now();
      const mid = await runs();
      write('plugins/opb-later/opb-later.php', '<?php /* Plugin Name: Later */'); // Put there after the restore, by a person.
      const dead = stop ? dies(`$r=call_user_func($b.'return_restore');$hit=0;add_filter('query',function($q)use(&$hit){if(!$hit&&glob(WP_CONTENT_DIR.'/openplug-restore-*/old/plugins/opb-gone')){$hit=1;${kill}}return $q;});${loop}return 1;`) : php(`$r=call_user_func($b.'return_restore');${loop}return is_wp_error($r)?$r->get_error_message():'whole';`);
      if (stop) await visits(async (i) => { if (i > 30) php(`call_user_func($b.'step');return 1;`); });
      await wait();
      return [mid, dead, await runs(), read('mu-plugins/opb-old-host.php'), read('plugins/opb-gone/opb-gone.php'), read('plugins/opb-later/opb-later.php') !== null, await get('/'), clean(), phase(), left, now()];
    };
    let r = await go(false);
    check('R8 the must-use plugin and the plugin go away, what came later stays', r[0] === true && r[1] === 'whole' && r[2] === false && r[3] === null && r[4] === null && r[5] && r[6] === 200 && r[7], JSON.stringify([r, last()]));
    r = await go(true);
    check('R8 also when the server stops in the middle', r[1] === 'SIGKILL' && r[6] === 200 && r[7] && (r[3] === null) === (r[4] === null) && (last().ok ? r[2] === false : r[2] === true), JSON.stringify([r, last()]));
  });
  wp('post', 'delete', String(page), '--force');
}
