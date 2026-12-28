import { execFileSync } from 'node:child_process';
import { appendFileSync, cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { gunzipSync, gzipSync } from 'node:zlib';
import { Browser, check, finish, form, path, php, settingsPages, uninstall, url, wp } from './lib.mjs';
import { accidents } from './accidents.mjs';
import { around } from './around.mjs';
import { safety } from './safety.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-backup';
const content = `${path}/wp-content`;
// A folder of its own: the backups that this site already has are not touched.
php(`update_option('openplug_backup_key','testtesttesttesttest');return 1;`);
rmSync(`${content}/openplug-backups-testtesttesttesttest`, { recursive: true, force: true });
const admin = new Browser();
await admin.login();
await settingsPages(admin, PAGE, 'openplug_backup');
// Messages are written in a file instead of being sent.
mkdirSync(`${content}/mu-plugins`, { recursive: true });
writeFileSync(`${content}/mu-plugins/mail.php`, "<?php add_filter('pre_wp_mail',function($n,$m){file_put_contents(WP_CONTENT_DIR.'/mail.txt',json_encode(array($m['to'],$m['subject'],$m['message'])).\"\\n\",FILE_APPEND);return true;},10,2);");
const mails = () => (existsSync(`${content}/mail.txt`) ? readFileSync(`${content}/mail.txt`, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const run = `for($i=0;$i<60&&\\OpenPlug\\Backup\\job();$i++)$last=\\OpenPlug\\Backup\\step();`;

const empty = (await admin.open(PAGE)).text;
check('empty page explains', empty.includes('No backup yet') && empty.includes('Your backups will be listed here') && empty.includes('settings.css'));

mkdirSync(`${content}/uploads/2026/12`, { recursive: true });
mkdirSync(`${content}/uploads/.git`, { recursive: true });
writeFileSync(`${content}/uploads/2026/12/café à la crème.txt`, 'original');
writeFileSync(`${content}/uploads/.git/x.js`, 'x');
mkdirSync(`${content}/themes/opb-theme`, { recursive: true });
writeFileSync(`${content}/themes/opb-theme/style.css`, '/* Theme Name: Test */');
symlinkSync('/etc/hosts', `${content}/uploads/link.txt`);
const nasty = "a'b\\\"c\n;\r\n-- INSERT\t\u0000 🙂 è";
php(`global $wpdb;$wpdb->query("CREATE TABLE {$wpdb->prefix}sample (a VARCHAR(20), b BLOB, c DECIMAL(10,4), d DATETIME NULL, KEY a (a))");
  $wpdb->query("INSERT INTO {$wpdb->prefix}sample VALUES ('x',0x00ff27,1.5000,NULL),('0010',NULL,NULL,'0000-00-00 00:00:00')");
  $wpdb->query("CREATE TABLE {$wpdb->prefix}parent (id INT PRIMARY KEY) ENGINE=InnoDB");
  $wpdb->query("CREATE TABLE {$wpdb->prefix}child (id INT PRIMARY KEY, parent INT, twice INT GENERATED ALWAYS AS (id*14) VIRTUAL, CONSTRAINT fk_child FOREIGN KEY (parent) REFERENCES {$wpdb->prefix}parent (id) ON DELETE CASCADE) ENGINE=InnoDB");
  $wpdb->query("INSERT INTO {$wpdb->prefix}parent VALUES (0),(7)");$wpdb->query("INSERT INTO {$wpdb->prefix}child (id,parent) VALUES (1,7)");
  $wpdb->query("CREATE TABLE {$wpdb->prefix}flags (a INT, b BIT(1), c BIT(8), n INT, t TIMESTAMP NULL, CONSTRAINT my_check CHECK (n > 0), PRIMARY KEY (a,n))");
  $wpdb->query("INSERT INTO {$wpdb->prefix}flags VALUES (1,b'0',b'101',1,'2026-01-01 10:00:00'),(2,b'1',b'11001000',1,NULL)");
  foreach(array('users','usermeta','options','posts') as $t)$wpdb->query("CREATE TABLE {$wpdb->prefix}shop_$t (a INT)");
  update_option('sample',json_decode('${JSON.stringify(nasty).replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'));
  for($i=0;$i<1300;$i++)$wpdb->insert($wpdb->postmeta,['post_id'=>1,'meta_key'=>'row','meta_value'=>str_repeat('à',50).$i]);return 1;`);
const sums = () => php(`global $wpdb;$r=[];foreach($wpdb->get_col('SHOW TABLES') as $t)if(!preg_match('/options|usermeta|openplug_history/',$t))$r[$t]=$wpdb->get_row("CHECKSUM TABLE \`$t\`",ARRAY_N)[1];$r['sample_opt']=get_option('sample');return $r;`);

/** Presses the button and keeps calling the step, as the page does. */
const work = async (html) => {
  const box = html.match(/data-openplug-job=("[^"]*"|'[^']*')/)?.[1];
  if (!box) return { message: 'no job on the page' };
  const data = JSON.parse(box.slice(1, -1).replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&'));
  const from = Date.now();
  let answer;
  for (let i = 0; i < 60 && Date.now() - from < 180000; i++) {
    const reply = await admin.post(data.url, { action: data.action, _ajax_nonce: data.nonce });
    if (reply.status === 503) { await new Promise((done) => setTimeout(done, 500)); continue; } // This request went on with the work itself, as the page expects.
    answer = JSON.parse(reply.text);
    if (!answer.success || answer.data.done) return { ...answer.data, back: data.back };
    if (answer.data.waits) break;
    if (answer.data.busy) { i--; await new Promise((done) => setTimeout(done, 500)); } // A visit or WP-Cron is on it.
  }
  return { message: `never ends: ${JSON.stringify(answer?.data)} ${JSON.stringify(php(`$j=\\OpenPlug\\Backup\\job();return $j?array_intersect_key($j,array_flip(array('phase','around','note','asked','seen','tries'))):null;`))}` };
};
const start = async (html, find, extra = []) => admin.follow(await admin.post('/wp-admin/admin-post.php', [...form(html, find), ...extra]));

const one = sums();
// The button is a link, with its key inside.
const now = (await admin.open(PAGE)).text.match(/href="([^"]*action=openplug_backup_now[^"]*)"/)?.[1];
const done = await work((await admin.follow(await admin.open(now))).text);
check('backup finishes', done.done && !done.error, JSON.stringify(done));
const [backup] = php(`return \\OpenPlug\\Backup\\backups();`);
const folder = php(`return \\OpenPlug\\Backup\\folder();`);
check('listed', backup && Object.keys(backup.parts).includes('database.sql.gz'), JSON.stringify(backup));
const sql = gunzipSync(readFileSync(`${folder}/${backup.id}/database.sql.gz`)).toString();
check('dump complete', sql.endsWith('-- End of the backup\n'));
const names = Object.keys(backup.parts).filter((n) => n.endsWith('.zip')).flatMap((n) => execFileSync('zipinfo', ['-1', `${folder}/${backup.id}/${n}`], { encoding: 'utf8' }).split('\n'));
check('files inside', names.includes('plugins/openplug-backup/openplug-backup.php') && names.some((n) => n.startsWith('themes/')) && names.some((n) => n.startsWith('uploads/2026/12/')), names.length);
check('skipped files are not', !names.some((n) => n.includes('.git/') || n.includes('openplug-backups')));
check('job file gone', !readdirSync(folder).some((n) => n.startsWith('job-')));
check('another WordPress in the database is not copied', !sql.includes('shop_options') && sql.includes('parent'));
check('links are not copied, and it says so', backup.left_all === 1 && backup.left[0] === 'uploads/link.txt', JSON.stringify(backup.left));
check('sums', Object.keys(backup.sums).length === Object.keys(backup.parts).length && backup.sql === Buffer.byteLength(sql));
const said = (await admin.open(done.back)).text;
check('success is said', said.includes('Backup finished.') && said.includes('Automatic backups are off') && said.includes('Everything') && said.includes('1 item could not be read'));

const list = (await admin.open(PAGE)).text;
const link = (html, action, id, more = '') => html.match(new RegExp(`href="([^"]*action=openplug_backup_${action}[^"]*id=${id}${more}[^"]*)"`))?.[1];
const download = link(list, 'download', backup.id, '[^"]*part=database');
const got = await admin.open(download);
check('download', got.body.equals(readFileSync(`${folder}/${backup.id}/database.sql.gz`)), got.status);
// The whole backup in one ZIP, that any program can open.
const temp = mkdtempSync(`${tmpdir()}/openplug-backup-`);
const whole1 = await admin.open(link(list, 'download', backup.id, '&#038;_wpnonce'));
writeFileSync(`${temp}/backup.zip`, whole1.body);
let tested = '';
try {
  tested = execFileSync('unzip', ['-t', `${temp}/backup.zip`], { encoding: 'utf8' });
  execFileSync('unzip', ['-q', `${temp}/backup.zip`, '-d', `${temp}/open`]);
} catch (error) {
  tested = String(error);
}
check('one ZIP', whole1.status === 200 && Number(whole1.headers.get('content-length')) === whole1.body.length && /No errors detected/.test(tested), tested);
check('same files inside', Object.keys(backup.parts).every((n) => readFileSync(`${temp}/open/${n}`).equals(readFileSync(`${folder}/${backup.id}/${n}`))));
check('download needs a login', (await new Browser().open(download)).body.length < 20000 && (await new Browser().open(download)).status !== 200);

// A plugin that would stop the site if half of its files were old and half new.
const parts2 = Array.from({ length: 2300 }, (_, i) => i);
const plugin = (version, extra) => {
  mkdirSync(`${content}/plugins/big/parts`, { recursive: true });
  writeFileSync(`${content}/plugins/big/big.php`, `<?php\n/* Plugin Name: Big */\nfor($i=0;$i<2300;$i+=100)if('${version}'!==(include __DIR__."/parts/$i.php"))throw new Error('half');`);
  parts2.forEach((i) => writeFileSync(`${content}/plugins/big/parts/${i}.php`, `<?php return '${version}';`));
  if (extra) writeFileSync(`${content}/plugins/big/${extra}`, 'mine');
};
plugin('one');
wp('plugin', 'activate', 'big');
php(`\\OpenPlug\\Backup\\settings()->update(array('what'=>array('plugins')));\\OpenPlug\\Backup\\start_backup();${run}\\OpenPlug\\Backup\\settings()->update(array('what'=>array('database','uploads','plugins','themes','others')));return 1;`);
const big = php(`return \\OpenPlug\\Backup\\backups()[0];`);
check('partial backup does not make the site safe', php(`return \\OpenPlug\\Backup\\newest_whole(\\OpenPlug\\Backup\\backups())['id'];`) === backup.id);
plugin('two', 'added.txt');
php(`\\OpenPlug\\Backup\\start_restore('${big.id}',array('plugins'));return 1;`);
let health = [];
for (let i = 0; i < 60; i++) {
  const phase = php(`$b='\\OpenPlug\\Backup'.chr(92);$l=call_user_func($b.'turn',true);$j=call_user_func($b.'job');if(!$j)return null;$j['tries']=1;$f=$b.$j['phase'].'_step';$n=call_user_func($f,$j,microtime(true)+5);'done'===$n['phase']?call_user_func($b.'end_job'):call_user_func($b.'write_json',call_user_func($b.'state_file','job'),$n);return $j['phase'];`);
  if (!phase) break;
  let status = (await new Browser().open('/')).status;
  // The step ran on the command line: the web server may need two seconds to notice the new files.
  for (let j = 0; j < 6 && status !== 200 && ['swap', 'check', 'last', 'around', 'clean'].includes(phase); j++) {
    await new Promise((done) => setTimeout(done, 500));
    status = (await new Browser().open('/')).status;
  }
  health.push([phase, status]);
}
check('site alive at every step of a restore', health.filter((h) => h[0] === 'extract').length > 1 && health.every((h) => h[1] === 200), JSON.stringify(health));
check('plugin back, whole, without what was added', readFileSync(`${content}/plugins/big/parts/7.php`, 'utf8').includes('one') && !existsSync(`${content}/plugins/big/added.txt`) && !readdirSync(content).some((n) => n.startsWith('openplug-restore')));
wp('plugin', 'deactivate', 'big');
rmSync(`${content}/plugins/big`, { recursive: true });
php(`\\OpenPlug\\Backup\\delete_backup('${big.id}');return 1;`);

php(`global $wpdb;wp_delete_post(1,true);update_option('sample','changed');$wpdb->query("DROP TABLE {$wpdb->prefix}sample");$wpdb->query("CREATE TABLE {$wpdb->prefix}later (id INT PRIMARY KEY, parent INT, CONSTRAINT fk_later FOREIGN KEY (parent) REFERENCES {$wpdb->prefix}parent (id))");wp_create_user('intruder','x','i@example.test');return 1;`);
writeFileSync(`${content}/uploads/2026/12/café à la crème.txt`, 'changed');
rmSync(`${content}/themes/opb-theme/style.css`);
writeFileSync(`${content}/uploads/added.txt`, 'after');
const restorePage = list.match(/href="([^"]*restore=[^"]*)"/)[1];
php(`$o=(array)get_option('openplug_backup');$o['schedule']='weekly';$o['tell']='always';$o['keep']=1;$o['email']='me@example.test';update_option('openplug_backup',$o);return 1;`);
// Only one group: the rest does not move.
check('one group', php(`$r=\\OpenPlug\\Backup\\start_restore('${backup.id}',array('themes'));${run}return $r;`) === true && existsSync(`${content}/themes/opb-theme/style.css`) && readFileSync(`${content}/uploads/2026/12/café à la crème.txt`, 'utf8') === 'changed' && php("return get_option('sample');") === 'changed');
rmSync(`${content}/themes/opb-theme/style.css`);
await admin.login();
const restored = await work((await start((await admin.open(restorePage)).text, 'openplug_backup_restore')).text);
check('restore finishes', restored.done && !restored.error, JSON.stringify(restored));
check('later table still linked', php(`global $wpdb;$r=$wpdb->get_row("SHOW CREATE TABLE {$wpdb->prefix}later",ARRAY_N)[1];$ok=$wpdb->query("INSERT INTO {$wpdb->prefix}later VALUES (1,7)");$wpdb->query("DROP TABLE {$wpdb->prefix}later");return array($r,$ok);`).join().match(/REFERENCES `\w+parent`[\s\S]*,1$/) !== null);
const two = sums();
check('bits and dates', php(`global $wpdb;return $wpdb->get_results("SELECT b+0,c+0,t FROM {$wpdb->prefix}flags ORDER BY a",ARRAY_N);`).join('|') === '0,5,2026-01-01 10:00:00|1,200,');
const made = php(`return \\OpenPlug\\Backup\\backups();`);
check('site saved before the restore', made.length === 2 && made[0].origin === 'restore' && made[1].id === backup.id, JSON.stringify(made.map((b) => [b.id, b.origin])));
check('our settings survive', php(`$s=\\OpenPlug\\Backup\\settings();return array($s->get('schedule'),$s->get('keep'),wp_next_scheduled('openplug_backup_start')>time(),\\OpenPlug\\Backup\\folder());`).join() === `weekly,1,true,${folder}`);
check('links between tables are back', php(`global $wpdb;return $wpdb->get_row("SHOW CREATE TABLE {$wpdb->prefix}child",ARRAY_N)[1];`).match(/CONSTRAINT `fk_child` FOREIGN KEY \(`parent`\) REFERENCES `\w+parent` \(`id`\) ON DELETE CASCADE/) !== null);
check('computed columns are back', php(`global $wpdb;return $wpdb->get_var("SELECT twice FROM {$wpdb->prefix}child");`) === '14');
check('database as before', JSON.stringify(one) === JSON.stringify(two), Object.keys(one).filter((k) => one[k] !== two[k]));
check('difficult text survives', two.sample_opt === nasty);
check('users as before', php(`return username_exists('intruder');`) === false);
check('files as before', readFileSync(`${content}/uploads/2026/12/café à la crème.txt`, 'utf8') === 'original' && existsSync(`${content}/themes/opb-theme/style.css`));
check('later files stay', existsSync(`${content}/uploads/added.txt`));
const noTables = () => php(`global $wpdb;return $wpdb->get_col("SHOW TABLES LIKE 'openplug%'");`).length === 0;
check('no temporary tables', noTables());
check('site works', (await new Browser().open('/')).status === 200);

// A broken backup must change nothing, and nobody must read "finished".
await admin.login();
const file = `${folder}/${backup.id}/database.sql.gz`;
const whole = readFileSync(file);
const before = sums();
const manifest = readFileSync(`${folder}/${backup.id}/manifest.json`, 'utf8');
const attempt = async () => {
  const page = (await admin.open(restorePage)).text;
  const answer = await start(page, 'openplug_backup_restore');
  const result = answer.text.includes('data-openplug-job') ? await work(answer.text) : { error: answer.text.match(/notice-error[\s\S]{0,300}/)?.[0] };
  return result;
};
const bytes = Buffer.from(whole);
bytes[bytes.length >> 1] ^= 255;
writeFileSync(file, bytes);
const damaged = await attempt();
check('damaged backup refused', /damaged/.test(damaged.error) && JSON.stringify(before) === JSON.stringify(sums()), JSON.stringify(damaged));
check('failure is said', /The restore of [^<]* failed\.<\/strong>[^<]*damaged/.test((await admin.open(damaged.back)).text));
const cut = gzipSync(sql.slice(0, -4000));
writeFileSync(file, cut);
check('missing piece refused', /missing or not whole/.test((await attempt()).error) && (await admin.open(PAGE)).text.includes('Damaged.'));
writeFileSync(`${folder}/${backup.id}/manifest.json`, JSON.stringify({ ...JSON.parse(manifest), sums: {}, parts: { ...backup.parts, 'database.sql.gz': cut.length } }));
const broken = await attempt();
// Another request, such as a visit, may be the one that finds the error: the page must not say that all went well.
const ended = (ok) => php(`$b='\\OpenPlug\\Backup'.chr(92);call_user_func($b.'remember','restore','manual',${ok},'It broke.','x','opb-token');return 1;`);
const says = async () => (await admin.post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: 'opb-token' })).text;
const [nothing, wrong, right] = [await says(), ended(0) && (await says()), ended(1) && (await says())];
check('who comes when it has ended hears how', !nothing.includes('Finished') && /"success":false.*It broke/.test(wrong) && /"success":true.*Finished/.test(right), nothing + wrong + right);
check('incomplete dump refused', /nothing was changed/.test(broken.error) && JSON.stringify(before) === JSON.stringify(sums()) && noTables(), JSON.stringify(broken));
writeFileSync(file, whole);
writeFileSync(`${folder}/${backup.id}/manifest.json`, manifest);

// Rows that come and go during the copy don't move the others.
const moving = php(`global $wpdb;$b='\\OpenPlug\\Backup'.chr(92);$t="{$wpdb->prefix}moving";$wpdb->query("CREATE TABLE $t (a VARCHAR(20), b INT, c VARCHAR(600), PRIMARY KEY (a,b))");
  $v=array();for($i=0;$i<2000;$i++)$v[]=sprintf("('k%04d',%d,'x')",intdiv($i,3),$i);$wpdb->query("INSERT INTO $t VALUES ".implode(',',$v));
  $f=call_user_func($b.'folder').'/moving';wp_mkdir_p($f);$j=array('id'=>'moving','what'=>array('database'),'parts'=>array(),'sums'=>array(),'at'=>array('tables'=>array($t)));$n=0;
  do{$j=call_user_func($b.'dump_step',$j,microtime(true)+0.005);++$n;if(empty($did)&&!empty($j['at']['last'])){$did=true;$wpdb->query("INSERT INTO $t VALUES ('a',0,'x')");$wpdb->query("DELETE FROM $t WHERE b<5");}}while('database'===($j['phase']??'database'));
  $s=implode("",gzfile("$f/database.sql.gz"));$wpdb->query("DROP TABLE $t");call_user_func($b.'delete_tree',$f);preg_match_all("/'k\\d+','(\\d+)'/",$s,$m);return array($n,count($m[1]),count(array_unique($m[1])),in_array('1999',$m[1],true));`);
check('paging by key', moving[0] > 1 && moving[1] === 2000 && moving[2] === 2000 && moving[3], JSON.stringify(moving));
// A table that can't be read must not disappear in silence.
check('unreadable table stops the backup', /cannot be read/.test(php(`global $wpdb;$b='\\OpenPlug\\Backup'.chr(92);$wpdb->suppress_errors();$wpdb->query("CREATE TABLE {$wpdb->prefix}base (a INT)");$wpdb->query("CREATE VIEW {$wpdb->prefix}view AS SELECT a FROM {$wpdb->prefix}base");$wpdb->query("DROP TABLE {$wpdb->prefix}base");
  $f=call_user_func($b.'folder').'/broken';wp_mkdir_p($f);try{call_user_func($b.'dump_step',array('id'=>'broken','what'=>array('database'),'parts'=>array(),'sums'=>array(),'at'=>array('tables'=>array($wpdb->prefix.'view'))),microtime(true)+5);$r='no error';}catch(Exception $e){$r=$e->getMessage();}
  $wpdb->query("DROP VIEW {$wpdb->prefix}view");call_user_func($b.'delete_tree',$f);return $r;`)));
// Errors of others don't touch the backup.
const others = php(`add_action('openplug_backup_done',function(){throw new Exception('cloud is down');});$b='\\OpenPlug\\Backup'.chr(92);call_user_func($b.'start_backup');${run}return array($last,call_user_func($b.'backups')[0]['id'],call_user_func($b.'last')['backup']);`);
check('error of another plugin', !others[0].error && others[1] === others[2].id && others[2].ok && /cloud is down/.test(others[2].message), JSON.stringify(others));

// Steps killed by the server leave half of their work behind.
const killed = php(`$b='\\OpenPlug\\Backup'.chr(92);call_user_func($b.'start_backup');$j=call_user_func($b.'job');
  $f=call_user_func($b.'folder').'/'.$j['id'].'/database.sql.gz';for($k=0;$k<999&&'database'===$j['phase']&&empty($j['at']['table']);$k++)$j=call_user_func($b.'dump_step',$j,0);
  call_user_func($b.'write_json',call_user_func($b.'state_file','job'),$j);$half='database'===$j['phase'];file_put_contents($f,'half of a step',FILE_APPEND);
  ${run}$l=call_user_func($b.'backups');return array($half,$l[0],isset($last['error'])?$last['error']:'');`);
// The restore of before has written its line in the history, and that table was not there yet.
const tables = (text) => (text.match(/CREATE TABLE (?!`\w*openplug_history`)/g) ?? []).length;
const again = existsSync(`${folder}/${killed[1].id}/database.sql.gz`) ? gunzipSync(readFileSync(`${folder}/${killed[1].id}/database.sql.gz`)).toString() : '';
check('killed copy goes on without mess', killed[0] && killed[2] === '' && again.endsWith('-- End of the backup\n') && tables(again) === tables(sql), JSON.stringify(killed));
const twice = php(`$b='\\OpenPlug\\Backup'.chr(92);$r=call_user_func($b.'start_restore','${killed[1].id}',array('database'));$f=call_user_func($b.'state_file','job');
  for($i=0;$i<9;$i++){$j=call_user_func($b.'job');if('import'===$j['phase'])break;$j['tries']=1;$j=call_user_func($b.'verify_step',$j,microtime(true)+5);call_user_func($b.'write_json',$f,$j);}
  $j['tries']=1;call_user_func($b.'write_json',$f,$j);call_user_func($b.'import_step',$j,microtime(true)+0.05);
  ${run}return array($r,isset($last['error'])?$last['error']:'');`);
check('killed restore goes on without mess', twice[0] === true && twice[1] === '' && JSON.stringify(Object.keys(before)) === JSON.stringify(Object.keys(sums())) && noTables(), JSON.stringify(twice));
const forever = php(`$b='\\OpenPlug\\Backup'.chr(92);call_user_func($b.'start_backup');$j=call_user_func($b.'job');$j['tries']=5;call_user_func($b.'write_json',call_user_func($b.'state_file','job'),$j);$r=call_user_func($b.'step');return array($r,call_user_func($b.'job'),is_dir(call_user_func($b.'folder').'/'.$j['id']));`);
check('a step that always dies ends', /five times/.test(forever[0].error) && forever[1] === null && forever[2] === false, JSON.stringify(forever));
await admin.login();
const alarm = (await admin.open(PAGE)).text;
check('failed backup is shown', alarm.includes('The last backup failed') && alarm.includes('five times'));
check('and on the Dashboard', (await admin.open('/wp-admin/')).text.includes('Your site is not being backed up.'));
check('and in Site Health', php(`return \\OpenPlug\\Backup\\health_test()['status'];`) === 'critical');
const sent = mails();
check('messages', sent.some((m) => m[0] === 'me@example.test' && /finished/.test(m[1])) && /failed/.test(sent.at(-1)[1]) && /five times/.test(sent.at(-1)[2]), JSON.stringify(sent.slice(-2)));

// A downloaded backup comes back on a site that has lost it.
const list2 = (await admin.open(PAGE)).text;
check('delete', (await admin.follow(await admin.open(link(list2, 'delete', killed[1].id)))).text.includes('Backup deleted.') && !existsSync(`${folder}/${killed[1].id}`));
php(`\\OpenPlug\\Backup\\delete_backup('${backup.id}');return 1;`);
const upload = async (path, browser = admin, size = 5e6) => {
  const nonce = JSON.parse((await admin.open(PAGE)).text.match(/data-openplug-upload="([^"]*)"/)[1].replace(/&quot;/g, '"')).nonce;
  const all = readFileSync(path);
  let answer;
  for (let offset = 0; offset < all.length;) {
    const body = new FormData();
    for (const [k, v] of Object.entries({ action: 'openplug_backup_upload', _ajax_nonce: nonce, offset, total: all.length })) body.append(k, v);
    body.append('piece', new Blob([all.subarray(offset, offset + size)]), 'piece');
    const response = await browser.post('/wp-admin/admin-ajax.php', body);
    answer = response.text[0] === '{' ? JSON.parse(response.text) : { status: response.status };
    if (!answer.success) return answer;
    offset = answer.data.received;
  }
  return answer.data.go ? work((await admin.open(answer.data.go)).text) : answer;
};
const up = await upload(`${temp}/backup.zip`);
const [back] = php(`return \\OpenPlug\\Backup\\backups();`).filter((b) => b.id === backup.id);
check('upload', up.done && !up.error && back?.origin === 'upload' && back.kept && readFileSync(file).equals(whole), JSON.stringify(up));
check('not twice', /already in the list/.test((await upload(`${temp}/backup.zip`)).error));
php(`\\OpenPlug\\Backup\\delete_backup('${backup.id}');return 1;`);
const forge = async (name, change) => {
  cpSync(`${temp}/open`, `${temp}/${name}`, { recursive: true });
  change(`${temp}/${name}`);
  execFileSync('zip', ['-qr', `../${name}.zip`, '.'], { cwd: `${temp}/${name}` });
  return upload(`${temp}/${name}.zip`);
};
const rewrite = (dir, change) => writeFileSync(`${dir}/manifest.json`, JSON.stringify({ ...JSON.parse(readFileSync(`${dir}/manifest.json`, 'utf8')), ...change }));
check('altered upload refused', /damaged or missing/.test((await forge('altered', (d) => appendFileSync(`${d}/database.sql.gz`, 'x'))).error));
check('names that climb refused', /not a backup/.test((await forge('climb', (d) => rewrite(d, { parts: { '../../evil.php': 3 } }))).error));
check('identifiers that climb refused', /not a backup/.test((await forge('ids', (d) => rewrite(d, { id: '../../../uploads' }))).error));
writeFileSync(`${temp}/no.zip`, 'not a zip');
check('other files refused', /not a backup/.test((await upload(`${temp}/no.zip`)).error));
const extra = await forge('extra', (d) => writeFileSync(`${d}/evil.php`, '<?php'));
check('only its own files are taken', extra.done && !extra.error && readdirSync(`${folder}/${backup.id}`).sort().join() === [...Object.keys(backup.parts), 'manifest.json'].sort().join(), JSON.stringify(extra));
check('nothing left of refused uploads', !readdirSync(folder).some((n) => n.startsWith('upload-')));

// Some browsers open what they download.
execFileSync('zip', ['-qr', `${temp}/again.zip`, 'open'], { cwd: temp });
php(`\\OpenPlug\\Backup\\delete_backup('${backup.id}');return 1;`);
const refolded = await upload(`${temp}/again.zip`);
check('zipped again inside a folder', refolded.done && !refolded.error, JSON.stringify(refolded));
// Older backups had no sums, and could hold another WordPress.
php(`$b='\\OpenPlug\\Backup'.chr(92);$f=call_user_func($b.'folder').'/${backup.id}';$s=implode("",gzfile("$f/database.sql.gz"));$p=$GLOBALS['wpdb']->prefix;$x='';foreach(array('users','usermeta','options','posts') as $t)$x.="DROP TABLE IF EXISTS \`{$p}shop_$t\`;\nCREATE TABLE \`{$p}shop_$t\` (a INT);\n";
  $s=str_replace('-- End',$x.'-- End',$s);file_put_contents("$f/database.sql.gz",gzencode($s));clearstatcache();$m=json_decode(file_get_contents("$f/manifest.json"),true);unset($m['sums'],$m['sql'],$m['utc']);$m['parts']['database.sql.gz']=filesize("$f/database.sql.gz");file_put_contents("$f/manifest.json",json_encode($m));return 1;`);
const old = php(`global $wpdb;$wpdb->query("INSERT INTO {$wpdb->prefix}shop_users VALUES (5)");$r=\\OpenPlug\\Backup\\start_restore('${backup.id}',array('database'));${run}return array($r,$last,$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}shop_users"));`);
check('backup of an earlier version', old[0] === true && !old[1].error && old[2] === '1' && noTables(), JSON.stringify(old));
await admin.login();
writeFileSync(`${temp}/old.zip`, (await admin.open(link((await admin.open(PAGE)).text, 'download', backup.id, '&#038;_wpnonce'))).body);
php(`\\OpenPlug\\Backup\\delete_backup('${backup.id}');return 1;`);
const oldUp = await upload(`${temp}/old.zip`);
check('and its upload', oldUp.done && !oldUp.error, JSON.stringify(oldUp));

// Who can do what.
php(`wp_create_user('reader','reader','r@example.test');return 1;`);
const reader = new Browser();
await reader.login('reader', 'reader');
check('others see nothing', (await reader.open(PAGE)).status === 403 && (await reader.open(link((await admin.open(PAGE)).text, 'download', backup.id, '&#038;_wpnonce'))).status === 403 && (await upload(`${temp}/backup.zip`, reader)).status === 403);
php(`\\OpenPlug\\Backup\\start_backup();return 1;`);
check('steps need the key of the job', (await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: 'x' })).status === 403);
const stopped = await start((await admin.open(PAGE)).text, 'openplug_backup_cancel');
check('stop', stopped.text.includes('Stopped. Nothing on the site has changed.') && php(`return \\OpenPlug\\Backup\\job();`) === null);

// The folder is closed to visitors: it can't be one that holds something else.
const settingsTab = `${PAGE}&tab=settings`;
const saved = await admin.save(settingsTab, 'openplug_backup', { folder: `${path}/wp-content/uploads` });
check('folder with other files refused', saved.text.includes('holds other files') && php(`return \\OpenPlug\\Backup\\settings()->get('folder');`) === '' && !existsSync(`${content}/uploads/.htaccess`));
mkdirSync(`${content}/uploads/tool/x`, { recursive: true });
writeFileSync(`${content}/uploads/tool/x/manifest.json`, '{"name":"x"}');
check('folder of others refused', (await admin.save(settingsTab, 'openplug_backup', { folder: `${content}/uploads/tool` })).text.includes('holds other files'));
check('relative folder refused', (await admin.save(settingsTab, 'openplug_backup', { folder: `${path}/../x` })).text.includes('Write the full path'));
await admin.save(settingsTab, 'openplug_backup', { folder: `${temp}/backups`, what: ['database'] });
check('own folder', php(`$r=\\OpenPlug\\Backup\\start_backup();${run}return array($r,\\OpenPlug\\Backup\\folder(),count(\\OpenPlug\\Backup\\backups()));`).join() === `true,${temp}/backups,1`);
await admin.save(settingsTab, 'openplug_backup', { folder: '' });

// Automatic backups.
const when = php(`$s=\\OpenPlug\\Backup\\settings();$o=$s->get();$r=array();$z=wp_timezone();$from=(new DateTime('2027-01-30 12:00',$z))->getTimestamp();
  foreach(array(array('daily',3,0,1),array('daily',13,0,1),array('weekly',3,6,1),array('monthly',3,0,28),array('monthly',3,0,1)) as $c){$s->update(array('schedule'=>$c[0],'hour'=>$c[1],'weekday'=>$c[2],'monthday'=>$c[3]));$r[]=(new DateTime('@'.\\OpenPlug\\Backup\\next_start($from)))->setTimezone($z)->format('m-d H:i');}
  update_option('openplug_backup',$o);return $r;`);
check('dates', when.join() === '01-31 03:00,01-30 13:00,02-06 03:00,02-28 03:00,02-01 03:00', when);
php(`foreach(\\OpenPlug\\Backup\\backups() as $b)if($b['id']!=='${backup.id}')\\OpenPlug\\Backup\\delete_backup($b['id']);$o=(array)get_option('openplug_backup');$o['schedule']='daily';$o['keep']=1;$o['tell']='failed';update_option('openplug_backup',$o);return 1;`);
check('planned', php(`$d=wp_next_scheduled('openplug_backup_start');return $d>time()&&$d<=time()+DAY_IN_SECONDS+HOUR_IN_SECONDS;`));
const count = mails().length;
const auto = `do_action('openplug_backup_start');for($i=0;$i<20&&\\OpenPlug\\Backup\\job();$i++)do_action('openplug_backup_step');`;
php(`${auto}return 1;`);
const first = php(`return \\OpenPlug\\Backup\\backups();`);
php(`${auto}return 1;`);
const after = php(`return \\OpenPlug\\Backup\\backups();`);
check('a new one replaces the oldest, not the kept one', first.length === 2 && after.length === 2 && after[0].id !== first[0].id && after[0].origin === 'auto' && after[1].id === backup.id, after.map((b) => b.id));
check('no message when it goes well', mails().length === count);
check('next one planned', php(`$e=wp_get_scheduled_event('openplug_backup_start');return $e&&$e->timestamp>time()&&!$e->schedule;`));
const list3 = (await admin.open(PAGE)).text;
check('good state', list3.includes('Your site is backed up') && list3.includes('Always kept') && list3.includes('Automatic'));
await admin.open(link(list3, 'keep', backup.id));
check('keep turned off', php(`return \\OpenPlug\\Backup\\backup('${backup.id}')['kept'];`) === false);

// Settings of the first versions go on working.
php(`remove_all_actions('update_option_openplug_backup');update_option('openplug_backup',array('schedule'=>'weekly','email'=>'me@example.test'));wp_clear_scheduled_hook('openplug_backup_start');wp_schedule_event(time()+999,'weekly','openplug_backup_start');return 1;`);
await admin.open(PAGE);
check('old settings', php(`$e=wp_get_scheduled_event('openplug_backup_start');return array(\\OpenPlug\\Backup\\settings()->get('tell'),$e&&!$e->schedule);`).join() === 'always,true');
rmSync(temp, { recursive: true, force: true });
rmSync(`${content}/mu-plugins/mail.php`);
check('closed to visitors', existsSync(`${folder}/.htaccess`) && /openplug-backups-[a-z0-9]{20}$/.test(folder));
// Alone, one after the other, they take more than fifteen minutes: parts.sh runs them side by side.
if (!process.env.PART) {
  await safety();
  await accidents();
  await around();
}
const moves = execFileSync('php', [new URL('./moves.php', import.meta.url).pathname], { encoding: 'utf8' });
check('a restore stopped at every operation', /^[1-9]\d\d+ 0 $/.test(moves), moves);
const stays = php(`\\OpenPlug\\Backup\\start_backup();${run}return \\OpenPlug\\Backup\\backups()[0]['id'];`);
// An upload that never finished.
const half = `upload-testtesttesttesttest-${php(`return \\OpenPlug\\Backup\\site();`)}.part`;
writeFileSync(`${folder}/${half}`, 'x');
const table = php(`global $wpdb;$t=\\OpenPlug\\Backup\\temporary('new').'0';$wpdb->query("CREATE TABLE $t (id INT)");return $t;`);
const left = uninstall('openplug-backup');
check('settings gone, backups stay', left.length === 0 && readdirSync(folder).includes(stays), left);
check('nor a table that a restore did not use', php(`global $wpdb;return $wpdb->get_col("SHOW TABLES LIKE '${table}'");`).length === 0, table);
check('nothing halfway beside them', !readdirSync(folder).some((n) => n === half || /^job/.test(n)), readdirSync(folder));
for (const name of [folder.split('/').pop(), 'mail.txt', 'themes/opb-theme', 'uploads/link.txt', 'uploads/added.txt', 'uploads/tool', 'uploads/.git', 'uploads/2026/12/café à la crème.txt']) rmSync(`${content}/${name}`, { recursive: true, force: true });
finish('backup');
