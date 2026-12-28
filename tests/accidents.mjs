// The attacks of an independent review, each on a restore or a backup that seemed to go well.
// Called by test.mjs. It works on files and tables of its own.
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { Browser, check, path, php as run_php, wp, wpAsync } from './lib.mjs';
/** What an administrator gets on the Dashboard. A restore that could not be checked ends there. */
export const dashboard = async (page = '/wp-admin/index.php') => {
  const admin = new Browser();
  await admin.login();
  return (await admin.open(page)).status;
};
export const content = `${path}/wp-content`;
export const php = (code) => run_php(`$b='\\OpenPlug\\Backup'.chr(92);global $wpdb;$p=$wpdb->prefix;${code}`);
// The work in the background may be at it: then we wait for it, or the test would go on with a backup still being made.
export const loop = `$last=null;$turns=0;$began=time();while(call_user_func($b.'job')&&(empty($last['busy'])||!empty($last['stuck'])?$turns++<90:time()-$began<180)){$last=call_user_func($b.'step');if(!empty($last['busy'])&&empty($last['stuck']))sleep(1);}`;
export const write = (name, text) => {
  mkdirSync(`${content}/${name}`.replace(/\/[^/]*$/, ''), { recursive: true });
  writeFileSync(`${content}/${name}`, text);
};
export const read = (name) => (existsSync(`${content}/${name}`) ? readFileSync(`${content}/${name}`, 'utf8') : null);
export const rm = (...names) => names.forEach((n) => rmSync(`${content}/${n}`, { recursive: true, force: true }));
export const wait = (ms = 2500) => new Promise((done) => setTimeout(done, ms)); // PHP keeps the old files for two seconds.
export const get = async (target) => (await new Browser().open(target)).status;
/** What a visitor gets, who reloads the page while the site asks to wait. */
export const visit = async () => {
  for (let i = 0; i < 20; i++) {
    const status = await get('/');
    if (status !== 503) return status;
    await wait(500);
  }
  return 503;
};
/** Runs something after the first plugin has been exchanged, and before the database. */
export const between = (code) => `$hit=0;add_filter('query',function($q)use(&$hit){global $wpdb;if(!$hit&&preg_match('/^SHOW (FULL )?TABLES$/',$q)&&glob(WP_CONTENT_DIR.'/openplug-restore-*/old/plugins/*')){$hit=1;${code}}return $q;});`;
export const kill = 'posix_kill(getmypid(),9);';
export const dies = (code) => {
  try {
    php(code);
  } catch (error) {
    return error.signal ?? error.status;
  }
  return '';
};
export const what = (list) => php(`call_user_func($b.'settings')->update(array('what'=>array(${list})));return 1;`);
export const backup = () => php(`call_user_func($b.'start_backup');${loop}return array(isset($last['error'])?$last['error']:'',call_user_func($b.'backups')[0]['id']);`);
export const restore = (id, list) => `call_user_func($b.'start_restore','${id}',array(${list}));`;
export const mark = (text) => php(`update_option('opb_mark','${text}');return 1;`);
export const marked = () => php(`wp_cache_flush();return get_option('opb_mark');`);
export const last = () => php(`wp_cache_flush();return call_user_func($b.'last')['restore'];`);
/** The file that goes on with a restore. Its name depends on the others of its folder. */
export const rescue = () => (existsSync(`${content}/mu-plugins`) ? readdirSync(`${content}/mu-plugins`) : []).filter((n) => n.includes('openplug-restore')).map((n) => `mu-plugins/${n}`);
export const clean = () => php(`return array($wpdb->get_col("SHOW TABLES LIKE 'openplug\\\\_%'"),call_user_func($b.'job'));`).flat().filter(Boolean).length === 0 && !readdirSync(content).some((n) => n.startsWith('openplug-restore')) && !rescue().length && !existsSync(`${content}/db-error.php`);
export const plugin = (name, code, title = name) => write(`plugins/${name}/${name}.php`, `<?php\n/* Plugin Name: ${title} */\n${code}`);
const clear = () => {
  rm('opb-data', 'uploads/opb', ...['plugins', 'mu-plugins'].flatMap((d) => (existsSync(`${content}/${d}`) ? readdirSync(`${content}/${d}`) : []).filter((n) => n.startsWith('opb')).map((n) => `${d}/${n}`)));
  php(`foreach($wpdb->get_col("SHOW TABLES LIKE '%opb%'") as $t){$wpdb->query('SET foreign_key_checks=0');$wpdb->query("DROP TABLE $t");}update_option('active_plugins',array('openplug-backup/openplug-backup.php'));return 1;`);
};

/** One accident. If it stops the site, the others are tried all the same. ONLY=4 tries that one. */
export const attempt = async (name, work) => {
  if (process.env.ONLY && !process.env.ONLY.split(",").some((one) => name.startsWith(one))) return;
  const from = Date.now();
  try {
    await work();
  } catch (error) {
    check(name, false, `${error} ${error.stderr ?? ''}`);
    rm(...rescue(), 'db-error.php', ...readdirSync(content).filter((n) => n.startsWith('openplug-restore')), ...readdirSync(content).filter((n) => n.startsWith('openplug-backups')).flatMap((n) => readdirSync(`${content}/${n}`).filter((f) => /^job-/.test(f)).map((f) => `${n}/${f}`)));
  }
  clear();
  php(`$wpdb->query('SET foreign_key_checks=0');foreach($wpdb->get_col("SHOW TABLES LIKE 'openplug\\_%'") as $t)$wpdb->query("DROP TABLE $t");return 1;`);
  console.log(`  ${Math.round((Date.now() - from) / 1000)} s  ${name}`);
};

export async function accidents() {
  const saved = php(`return base64_encode(serialize(get_option('openplug_backup')));`);
  const folder = php(`return call_user_func($b.'folder');`);
  clear();
  const skip = ['*.log', ...['plugins', 'uploads', 'themes'].flatMap((d) => readdirSync(`${content}/${d}`).map((n) => `${d}/${n}`)), ...readdirSync(content).filter((n) => !['plugins', 'uploads', 'themes', 'mu-plugins'].includes(n))];
  php(`call_user_func($b.'settings')->update(array('schedule'=>'off','tell'=>'never','keep'=>100,'folder'=>'','skip'=>json_decode('${JSON.stringify(skip)}',true)));return 1;`);

  await attempt('1 plugins come back as they were', async () => {
    // 1. A plugin that loads all the files of a folder, and whose new version has one more.
    plugin('opb-glob', "foreach(glob(__DIR__.'/inc/*.php') as $f) require $f;");
    write('plugins/opb-glob/inc/a.php', '<?php function opb_a(){}');
    wp('plugin', 'activate', 'opb-glob');
    await what("'plugins'");
    const one = backup();
    write('plugins/opb-glob/inc/a.php', '<?php function opb_a(){} function opb_two(){}');
    write('plugins/opb-glob/inc/b.php', '<?php opb_two();');
    write('plugins/opb-glob/debug.log', 'today');
    await wait();
    const newer = await get('/');
    const back = php(`${restore(one[1], "'plugins'")}${loop}return $last;`);
    await wait();
    check('the version of that day, without files of a newer one', newer === 200 && !back.error && (await get('/')) === 200 && (await get('/wp-login.php')) === 200 && read('plugins/opb-glob/inc/b.php') === null, JSON.stringify([newer, back]));
    check('what backups leave out stays', read('plugins/opb-glob/debug.log') === 'today' && last().ok && clean());
  });

  let two;
  const base = async () => {
    plugin('opb-base', '');
    wp('plugin', 'activate', 'opb-base');
    if (two) return;
    mark('that day');
    await what("'database','plugins'");
    two = backup();
  };
  const today = async () => {
    await base();
    plugin('opb-base', 'function opb_new(){}');
    plugin('opb-zaddon', 'opb_new();');
    wp('plugin', 'activate', 'opb-zaddon');
    mark('today');
    await wait();
  };
  await attempt('A the site is checked', async () => {
    // A restore after which the site does not work: only the plugins, with an add-on that needs the newer one.
    await today();
    const alone = php(`${restore(two[1], "'plugins'")}${loop}return $last;`);
    await wait();
    check('a restore that would stop the site goes back', /did not work any more[\s\S]*put back as it was/.test(alone.error) && (await get('/')) === 200 && read('plugins/opb-base/opb-base.php').includes('opb_new') && !last().ok && clean(), JSON.stringify(alone));
  });

  await attempt('4 killed between plugins and database', async () => {
    await today();
    // 4. The same, killed between the plugins and the database. The first visit goes on.
    const dead = dies(`${restore(two[1], "'database','plugins'")}${between(kill)}${loop}return 1;`);
    await wait();
    const visits = [await visit()];
    for (let i = 0; i < 20 && php(`return call_user_func($b.'job');`); i++) await get('/wp-cron.php') && (await wait(500));
    check('killed between plugins and database: a visit finishes it', dead === 'SIGKILL' && visits.at(-1) === 200 && marked() === 'that day' && !read('plugins/opb-base/opb-base.php').includes('opb_new') && (await get('/wp-login.php')) === 200, JSON.stringify([dead, visits]));
    php(`${loop}return 1;`);
    check('and says so', last().ok && clean(), JSON.stringify(last()));
  });

  await attempt('4 killed and without tables', async () => {
    // Killed there, and the new tables are gone: the first visit goes back.
    await today();
    const gone = dies(`${restore(two[1], "'database','plugins'")}${between(`foreach($wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_new\\\\_%'") as $t)mysqli_query($wpdb->dbh,"DROP TABLE $t");${kill}`)}${loop}return 1;`);
    await wait();
    const first = await visit();
    check('killed, and it can only go back: a visit does it', gone === 'SIGKILL' && first === 200 && marked() === 'today' && read('plugins/opb-base/opb-base.php').includes('opb_new') && !last().ok && clean(), JSON.stringify([gone, first, last()]));
  });

  await attempt('4 killed while it checks', async () => {
    await today();
    // Killed while it checks a site that does not work.
    const checking = dies(`${restore(two[1], "'plugins'")}add_filter('pre_http_request',function($r,$a,$u){static $n=0;if(++$n>4)${kill}return $r;},10,3);${loop}return 1;`);
    await wait();
    const seen = await visit();
    check('killed while it checks a site that does not work: a visit goes back', checking === 'SIGKILL' && seen === 200 && read('plugins/opb-base/opb-base.php').includes('opb_new') && !last().ok && clean(), JSON.stringify([checking, seen, last()]));
  });

  await attempt('4 visits during the exchange', async () => {
    await today();
    // During the exchange nobody gets a page made of old and new.
    const slow = wpAsync('eval', `$b='\\OpenPlug\\Backup'.chr(92);global $wpdb;${restore(two[1], "'database','plugins'")}${between('sleep(4);')}${loop}`);
    const during = [];
    for (let i = 0; i < 40 && !during.includes(503); i++) during.push(await get('/')) && (await wait(200));
    await slow;
    await wait();
    check('who comes during the exchange is asked to wait', during.includes(503) && !during.includes(500) && (await get('/')) === 200 && marked() === 'that day' && clean(), during);
  });

  await attempt('A not checked', async () => {
    await today();
    // Where the site can't ask itself, the restore says that it has not been checked.
    const blind = php(`add_filter('pre_http_request',function(){return new WP_Error('x','closed');});${restore(two[1], "'database','plugins'")}${loop}return array($last,call_user_func($b.'job')['phase']);`);
    check('not checked is not said to be fine', !blind[0].done && blind[1] === 'wait' && /could not check[\s\S]*undo\.txt/.test(blind[0].message), JSON.stringify(blind));
    await dashboard();
    php(`${loop}return 1;`);
    check('it ends when an administrator opens the dashboard', last().ok && /could not check/.test(last().message) && marked() === 'that day' && clean(), JSON.stringify(last()));
    await today();
    // A site that did not work before is not a reason to go back.
    const ill = php(`add_filter('pre_http_request',function(){return array('headers'=>array(),'body'=>'','response'=>array('code'=>500,'message'=>''),'cookies'=>array(),'filename'=>'');});${restore(two[1], "'database','plugins'")}${loop}return $last;`);
    await dashboard();
    // The dashboard opens, but the site gives an error: only a person can say that it stays like this.
    const asks = php(`return call_user_func($b.'job')['phase']??null;`);
    php(`call_user_func($b.'answer_restore',true);${loop}return 1;`);
    check('a site that was not working is restored, and it is said', !ill.error && asks === 'wait' && /answers with an error \(500\)/.test(ill.message) && last().ok && marked() === 'that day' && clean(), JSON.stringify([ill, asks, last()]));
  });

  await attempt('3 the exchange is proved', async () => {
    await base();
    // 3. The new tables disappear before the first plugin moves, as when a copy of this site stops its own restore.
    mark('today');
    const lost = php(`$hit=0;add_filter('query',function($q)use(&$hit){global $wpdb;if(!$hit&&preg_match('/SHOW TABLES LIKE .*new/',$q)&&($n=mysqli_fetch_all(mysqli_query($wpdb->dbh,"SHOW TABLES LIKE 'openplug%\\\\_new\\\\_%'")))&&'swap'===(call_user_func('\\OpenPlug\\Backup\\job')['phase']??'')){$hit=1;foreach($n as $t)mysqli_query($wpdb->dbh,"DROP TABLE $t[0]");}elseif(!$hit&&preg_match('/SHOW TABLES LIKE .*old/',$q)&&'swap'===(call_user_func('\\OpenPlug\\Backup\\job')['phase']??'')){$hit=1;foreach(mysqli_fetch_all(mysqli_query($wpdb->dbh,"SHOW TABLES LIKE 'openplug%\\\\_new\\\\_%'")) as $t)mysqli_query($wpdb->dbh,"DROP TABLE $t[0]");}return $q;});${restore(two[1], "'database'")}${loop}return array($hit,$last,call_user_func($b.'last')['restore']);`);
    check('no success when the database was never exchanged', lost[0] === 1 && lost[1].error && !lost[2].ok && marked() === 'today' && clean(), JSON.stringify(lost));
    const prefixes = php(`$t=$b.'temporary';$one=$t('new');$was=$wpdb->base_prefix;$wpdb->base_prefix='copy_';$two=$t('new');$wpdb->base_prefix=$was;return array($one,$two);`);
    check('a copy of the site in the same database has its own tables', prefixes[0] !== prefixes[1], prefixes);
  });

  await attempt('5 files written during a restore', async () => {
    // 5. Files that visitors write while it works.
    write('opb-data/old.txt', 'old');
    write('uploads/opb/1.txt', 'old');
    plugin('opb-three', '');
    await what("'plugins','uploads','others'");
    const three = backup();
    const phases = php(`${restore(three[1], "'plugins','uploads','others'")}$lock=call_user_func($b.'turn',true);$r=array();while($j=call_user_func($b.'job')){$f=$j['phase'];$j['tries']=1;$n=call_user_func($b.$f.'_step',$j,microtime(true)+5);if(!in_array($f,array('swap','check','last','clean'),true))foreach(array('opb-data/%s.txt','uploads/opb/%s.txt','plugins/opb-three/%s.log') as $w)file_put_contents(WP_CONTENT_DIR.'/'.sprintf($w,$f),'of a visitor');$r[]=$f;'done'===$n['phase']?call_user_func($b.'end_job'):call_user_func($b.'write_json',call_user_func($b.'state_file','job'),$n);}return $r;`);
    const visitors = ['verify', 'extract', 'place', 'prepare', 'ask'].flatMap((n) => [`opb-data/${n}.txt`, `uploads/opb/${n}.txt`, `plugins/opb-three/${n}.log`]);
    check('files written during a restore stay', phases.includes('place') && phases.includes('prepare') && visitors.every((n) => read(n) === 'of a visitor') && read('opb-data/old.txt') === 'old' && clean(), JSON.stringify([phases, visitors.filter((n) => read(n) === null)]));
  });

  await attempt('2 going back does not stop', async () => {
    // 2. Something can't be put back: the rest goes back all the same, and it tries again until it can.
    plugin('opb-four', '');
    plugin('opb-three', '');
    write('uploads/opb/2.txt', 'old');
    await what("'database','plugins','uploads'");
    const four = backup();
    plugin('opb-four', '// today');
    plugin('opb-three', '// today');
    write('uploads/opb/2.txt', 'today');
    mark('today');
    const halfway = php(`${restore(four[1], "'database','plugins','uploads'")}${between(`$r=glob(WP_CONTENT_DIR.'/openplug-restore-*')[0];chmod("$r/old/plugins/opb-three",0755);chmod("$r/old/plugins",0555);foreach($wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_new\\\\_%'") as $t)mysqli_query($wpdb->dbh,"DROP TABLE $t");`)}${loop}return array($last,call_user_func($b.'job')['phase']??null);`);
    check('what can go back does not wait for what cannot', halfway[1] === 'undo' && read('uploads/opb/2.txt') === 'today' && marked() === 'today' && (await get('/')) === 200, JSON.stringify(halfway));
    php(`foreach(glob(WP_CONTENT_DIR.'/openplug-restore-*/old/plugins') as $r)chmod($r,0755);return 1;`);
    const repaired = php(`${loop}return call_user_func($b.'last')['restore'];`);
    check('and it comes too, as soon as it can', /put back as it was/.test(repaired.message) && read('plugins/opb-three/opb-three.php').includes('today') && read('plugins/opb-four/opb-four.php').includes('today') && clean(), JSON.stringify(repaired));
  });

  await attempt('T every kind of data', async () => {
    // What does not fit in the rules of the server today, but is in the tables: old dates, numbers at the limit, any byte.
    const refused = php(`$r=array();mysqli_query($wpdb->dbh,"SET sql_mode='', NAMES utf8mb4");foreach(require '${new URL('./types.php', import.meta.url).pathname}' as $q)try{mysqli_query($wpdb->dbh,str_replace('%p',$p,$q))||$r[]=mysqli_error($wpdb->dbh).' '.substr($q,0,50);}catch(Throwable $e){$r[]=$e->getMessage().' '.substr($q,0,50);}return $r;`);
    const sums = () => php(`$r=array();foreach($wpdb->get_col("SHOW TABLES LIKE '{$p}opbt\\_%'") as $t)$r[$t]=$wpdb->get_row("CHECKSUM TABLE $t",ARRAY_N)[1].'/'.$wpdb->get_var("SELECT COUNT(*) FROM $t");return $r;`);
    await what("'database'");
    const then = sums();
    const types = backup();
    php(`foreach($wpdb->get_col("SHOW TABLES LIKE '{$p}opbt\\_%'") as $t)$wpdb->query("DELETE FROM $t LIMIT 1");return 1;`);
    const returned = php(`${restore(types[1], "'database'")}${loop}return $last;`);
    check('every kind of data comes back as it was', refused.length === 0 && Object.keys(then).length === 10 && !types[0] && !returned.error && JSON.stringify(then) === JSON.stringify(sums()), JSON.stringify([refused, types, returned, then, sums()]));
  });

  await attempt('6 and 9 lost connection, tables of others', async () => {
    // 6. The server closes the connection in the middle of the copy.
    await what("'database'");
    mark('that day');
    php(`$wpdb->query("CREATE TABLE {$p}opbts (id INT PRIMARY KEY, t TIMESTAMP NULL, w VARCHAR(20)) DEFAULT CHARSET=utf8mb4");$wpdb->query("INSERT INTO {$p}opbts VALUES (1,'2026-07-01 12:00:00','🙂')");
      $wpdb->query("CREATE TABLE {$p}opbpar (id INT PRIMARY KEY) ENGINE=InnoDB");$wpdb->query("INSERT INTO {$p}opbpar VALUES (1)");
      $wpdb->query("CREATE TABLE opbalien (id INT PRIMARY KEY, par INT, CONSTRAINT opbfk FOREIGN KEY (par) REFERENCES {$p}opbpar (id)) ENGINE=InnoDB");return 1;`);
    const cut = php(`$wpdb->query("SET time_zone='+05:00'");$t=$wpdb->get_var("SELECT t FROM {$p}opbts");$wpdb->query("SET time_zone=DEFAULT");$hit=0;add_filter('query',function($q)use(&$hit){global $wpdb;if(!$hit&&preg_match('/^SHOW COLUMNS FROM .\\w+opbts/',$q)){$hit=1;try{mysqli_query($wpdb->dbh,'KILL CONNECTION_ID()');}catch(Throwable $e){}}return $q;});call_user_func($b.'start_backup');${loop}return array($hit,$last,call_user_func($b.'backups')[0]['id'],$t);`);
    const again = php(`${restore(cut[2], "'database'")}${loop}$wpdb->query("SET time_zone='+05:00'");return array($last,$wpdb->get_row("SELECT t,w FROM {$p}opbts",ARRAY_N));`);
    check('dates and emoji after a lost connection', cut[0] === 1 && !cut[1].error && !again[0].error && again[1].join() === `${cut[3]},🙂`, JSON.stringify([cut, again]));
    // 9. A table without our prefix that points to one of ours.
    const alien = php(`$wpdb->suppress_errors();$r=$wpdb->query("INSERT INTO opbalien VALUES (2,1)");$n=$wpdb->query("INSERT INTO opbalien VALUES (3,77)");return array($r,$n,$wpdb->last_error,$wpdb->get_row('SHOW CREATE TABLE opbalien',ARRAY_N)[1]);`);
    check('tables of others that point to ours go on working', alien[0] === 1 && alien[1] === false && /REFERENCES `\w+opbpar`/.test(alien[3]) && !/openplug_/.test(alien[3]), JSON.stringify(alien));
  });

  await attempt('11 half of the tables', async () => {
    // 11. A server that dies halfway in the exchange of the tables, as some can: one has gone away, nothing has come.
    const half = `$j=json_decode(file_get_contents(call_user_func('\\OpenPlug\\Backup\\state_file','job')),true)['new']['names'];mysqli_query($wpdb->dbh,"RENAME TABLE {$wpdb->prefix}opbpar TO ".str_replace('_new_','_old_',$j[$wpdb->prefix.'opbpar']));${kill}`;
    const halves = [];
    plugin('opb-base', '');
    php(`$wpdb->query("CREATE TABLE {$p}opbpar (id INT PRIMARY KEY) ENGINE=InnoDB");$wpdb->query("INSERT INTO {$p}opbpar VALUES (1)");return 1;`);
    await what("'database','plugins'");
    mark('that day');
    const five = backup();
    for (const stop of [true, false]) {
      mark('today');
      php(`$wpdb->query("INSERT IGNORE INTO {$p}opbpar VALUES (99)");return 1;`);
      const how = dies(`${restore(five[1], "'database','plugins'")}${between(half)}${loop}return 1;`);
      // Without its file no visit goes on with it, so somebody has the time to press Stop.
      if (stop) rm(...rescue());
      php(`${stop ? "call_user_func($b.'stop');" : ''}${loop}return 1;`);
      halves.push(how, marked(), php(`return $wpdb->get_col("SELECT id FROM {$p}opbpar ORDER BY id");`).join(), clean());
    }
    check('half of the tables exchanged: Stop brings back every one', halves.slice(0, 4).join('|') === 'SIGKILL|today|1,99|true', halves);
    check('or it finishes', halves.slice(4).join('|') === 'SIGKILL|that day|1|true', halves);
    // Tables put aside by a restore nobody knows about are not deleted.
    const unknown = php(`$t=call_user_func($b.'temporary','old').'0';$wpdb->query("CREATE TABLE $t (a INT)");${restore(five[1], "'database'")}${loop}$n=$wpdb->get_col("SHOW TABLES LIKE '%\\\\_old\\\\_0'");$wpdb->query("DROP TABLE IF EXISTS $t");return array($last,count($n));`);
    check('what may be the only copy is never deleted', /only copy/.test(unknown[0].error) && unknown[1] === 1, JSON.stringify(unknown));
  });

  await attempt('7 a less strict server', async () => {
    // 7. Tables made when the server was less strict.
    php(`$wpdb->query('SET SESSION innodb_strict_mode=0');$c=implode(',',array_map(function($i){return "c$i VARCHAR(255)";},range(1,14)));$wpdb->query("CREATE TABLE {$p}opbwide (id INT PRIMARY KEY,$c) ENGINE=InnoDB ROW_FORMAT=COMPACT DEFAULT CHARSET=utf8mb4");$wpdb->query("INSERT INTO {$p}opbwide (id,c1) VALUES (1,'x')");$wpdb->query("CREATE TABLE {$p}opbfix (id INT PRIMARY KEY) ENGINE=InnoDB ROW_FORMAT=FIXED");$wpdb->query("INSERT INTO {$p}opbfix VALUES (5)");return 1;`);
    await what("'database'");
    const wide = backup();
    const wider = php(`$wpdb->query("DROP TABLE {$p}opbwide");${restore(wide[1], "'database'")}${loop}return array($last,$wpdb->get_var("SELECT c1 FROM {$p}opbwide"),$wpdb->get_var("SELECT id FROM {$p}opbfix"));`);
    check('tables of a less strict server', !wide[0] && !wider[0].error && wider[1] === 'x' && wider[2] === '5', JSON.stringify([wide, wider]));
  });

  await attempt('8 rows that move', async () => {
    // 8. Rows added and deleted during the copy, in tables whose key can't be followed.
    const rows = php(`$r=array();foreach(array('enum'=>"(k ENUM('b','a') NOT NULL, id INT NOT NULL, PRIMARY KEY (k,id))",'null'=>"(k CHAR(1) NULL, id INT NULL, UNIQUE KEY u (k,id))",'none'=>"(k CHAR(1), id INT)") as $n=>$c){$t="{$p}opb$n";$wpdb->query("CREATE TABLE $t $c");$wpdb->query("INSERT INTO $t VALUES ".implode(',',array_map(function($i){return "('a',$i)";},range(1,1200))));
      $at=array('tables'=>array($t),'table'=>0,'last'=>null,'offset'=>0);$s='';$put=function($x)use(&$s){$s.=$x;};$at=call_user_func($b.'dump_rows',$at,$put);$wpdb->query("INSERT INTO $t VALUES ('b',1)");$wpdb->query("DELETE FROM $t WHERE k='a' AND id<9");while(!$at['table'])$at=call_user_func($b.'dump_rows',$at,$put);$wpdb->query("DROP TABLE $t");
      $wpdb->suppress_errors();foreach(array_filter(explode(";\\n",$s)) as $q)if(false===$wpdb->query($q))$r[$n]=$wpdb->last_error;$r+=array($n=>$wpdb->get_var("SELECT COUNT(*) FROM $t WHERE k='a' AND id>8").'/'.$wpdb->get_var("SELECT COUNT(DISTINCT id) FROM $t WHERE k='a' AND id>8"));$wpdb->query("DROP TABLE $t");}return $r;`);
    check('every row once, whatever comes and goes', Object.values(rows).join() === '1192/1192,1192/1192,1192/1192', JSON.stringify(rows));
    // Backups already made may hold a row twice. The same row is left out, another one is an error.
    php(`$wpdb->query("CREATE TABLE {$p}opbtwice (k CHAR(9) NULL, n INT NULL, UNIQUE KEY u (k))");$wpdb->query("INSERT INTO {$p}opbtwice VALUES ('a',1),('b',2),(NULL,3),(NULL,3)");return 1;`);
    const twice = backup();
    const add = (row) => php(`$f="${folder}/${twice[1]}/database.sql.gz";is_file("$f.keep")||copy($f,"$f.keep");$s=implode('',gzfile("$f.keep"));$t="{$p}opbtwice";$s=str_replace('-- End',"INSERT INTO \`$t\` (\`k\`, \`n\`) VALUES ${row};\\n-- End",$s);file_put_contents($f,gzencode($s));clearstatcache();$m=json_decode(file_get_contents(dirname($f).'/manifest.json'),true);unset($m['sums'],$m['sql']);$m['parts']['database.sql.gz']=filesize($f);file_put_contents(dirname($f).'/manifest.json',json_encode($m));${restore(twice[1], "'database'")}${loop}return array($last,$wpdb->get_var("SELECT GROUP_CONCAT(n ORDER BY n) FROM $t"));`);
    const same = add("('b',2),('c',4)");
    const other = add("('b',7)");
    check('a row copied twice does not stop a restore', !same[0].error && same[1] === '1,2,3,3,4', JSON.stringify(same));
    check('two different rows with the same key do', /Duplicate/.test(other[0].error) && other[1] === '1,2,3,3,4', JSON.stringify(other));
  });

  await attempt('10 sizes that lie', async () => {
    // 10. A ZIP file that holds more than it says.
    const liar = php(`$id='2026-01-01-000000-liarliarliar';$d="${folder}/$id";wp_mkdir_p($d);$f="$d/files-0001.zip";$z=new ZipArchive;$z->open($f,ZipArchive::CREATE|ZipArchive::OVERWRITE);$z->addFromString('uploads/opb/x.txt',str_repeat("\\0",30000000));$z->close();file_put_contents($f,str_replace(pack('V',30000000),pack('V',10),file_get_contents($f)));clearstatcache();
      file_put_contents("$d/manifest.json",json_encode(array('id'=>$id,'created'=>time(),'url'=>home_url(),'prefix'=>$p,'what'=>array('uploads'),'parts'=>array('files-0001.zip'=>filesize($f)),'sums'=>array('files-0001.zip'=>array(hash_file('sha256',$f),hash_file('crc32b',$f))))));$r=${restore('2026-01-01-000000-liarliarliar', "'uploads'")}$max=0;for($i=0;$i<90&&call_user_func($b.'job');$i++){$last=call_user_func($b.'step');}call_user_func($b.'delete_backup',$id);return array($r,$last);`);
    check('a ZIP file that holds more than it says', liar[0] === true && /larger than it says/.test(liar[1].error) && read('uploads/opb/x.txt') === null && clean(), JSON.stringify(liar));
  });

  await attempt('12 it advances', async () => {
    // 12. The server stops the work again and again, and each time some files more are in their place.
    for (let i = 0; i < 300; i++) write(`uploads/opb/many/${i}.txt`, 'old');
    await what("'uploads'");
    const many = backup();
    for (let i = 0; i < 300; i++) write(`uploads/opb/many/${i}.txt`, 'today');
    const patient = php(`${restore(many[1], "'uploads'")}$f=call_user_func($b.'state_file','job');for($i=0;$i<50;$i++){$j=call_user_func($b.'job');$j['tries']=1;if('place'===$j['phase'])break;call_user_func($b.'write_json',$f,call_user_func($b.$j['phase'].'_step',$j,microtime(true)+5));}
      for($i=0;$i<9;$i++){$j=call_user_func($b.'job');if('place'!==$j['phase'])break;call_user_func($b.'place_step',$j,microtime(true)+0.001);$j['tries']=5;$j['journal']=0;call_user_func($b.'write_json',$f,$j);}${loop}return array($i,$last,call_user_func($b.'last')['restore']);`);
    check('stopped many times, but it advances: it goes on', !patient[1].error && patient[2].ok && read('uploads/opb/many/299.txt') === 'old' && clean(), JSON.stringify(patient));
  });

  await attempt('13 what is thrown away', async () => {
    // 13. The settings ask for less than before: the last whole backup stays.
    php(`foreach(call_user_func($b.'backups') as $x)call_user_func($b.'delete_backup',$x['id']);call_user_func($b.'settings')->update(array('keep'=>1));return 1;`);
    await what("'database','uploads'");
    const all = backup();
    await what("'database'");
    const few = [];
    for (let i = 0; i < 3; i++) (await wait(1100), few.push(backup()[1])); // Two in the same second have no order.
    const kept = php(`return array_column(call_user_func($b.'backups'),'id');`);
    check('the last whole backup is not thrown away', kept.length === 2 && kept.includes(all[1]) && kept.includes(few[2]), JSON.stringify([all, few, kept]));
    php(`foreach(call_user_func($b.'backups') as $x)call_user_func($b.'delete_backup',$x['id']);return 1;`);
  });
  await (await import('./attacks.mjs')).attacks();
  // Some of these sites had to stop, and WordPress says when two requests plan a task together: these errors are not ours.
  const log = `${content}/debug.log`;
  if (existsSync(log)) writeFileSync(log, readFileSync(log, 'utf8').split(/^(?=\[\d)/m).filter((entry) => !/opb_new|opb_two|opb-need|could_not_set|Permission denied|_sitemeta/.test(entry)).join(''));
  php(`delete_option('opb_mark');update_option('openplug_backup',unserialize(base64_decode('${saved}')));return 1;`);
}
