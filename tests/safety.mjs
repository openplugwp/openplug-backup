// What must hold when something goes wrong: a restore that is stopped, refused or killed, and data that is easy to lose.
// It works on a few files of its own. Called by test.mjs.
import { execFileSync, spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { gunzipSync } from 'node:zlib';
import { Browser, check, path, php as run_php } from './lib.mjs';
const content = `${path}/wp-content`;
const php = (code) => run_php(`$b='\\OpenPlug\\Backup'.chr(92);global $wpdb;${code}`);
// The work in the background may be at it: then we wait for it, or the test would go on with a backup still being made.
const loop = `$last=null;$turns=0;$began=time();while(call_user_func($b.'job')&&(empty($last['busy'])||!empty($last['stuck'])?$turns++<90:time()-$began<180)){$last=call_user_func($b.'step');if(!empty($last['busy'])&&empty($last['stuck']))sleep(1);}`;
const mine = ['plugins/opb-one', 'plugins/opb-new', 'plugins/opb-link', 'uploads/opb', 'opb-only', 'opb-outside', 'cache/opb'];
const clear = () => mine.forEach((n) => rmSync(`${content}/${n}`, { recursive: true, force: true }));
const write = (name, text) => {
  mkdirSync(`${content}/${name}`.replace(/\/[^/]*$/, ''), { recursive: true });
  writeFileSync(`${content}/${name}`, text);
};
const tree = () => execFileSync('sh', ['-c', `find plugins/opb* uploads/opb* opb-* -type f -exec cksum {} + 2>/dev/null | sort -k3; find plugins/opb* -type l`], { cwd: content, encoding: 'utf8' });
/** Runs something between the exchange of the files and that of the tables. */
const between = (code) => `add_filter('query',function($q)use(&$hit){global $wpdb;if('SHOW TABLES'===$q&&!$hit&&glob(WP_CONTENT_DIR.'/openplug-restore-*/old/plugins/*')){$n=mysqli_fetch_row(mysqli_query($wpdb->dbh,"SHOW TABLES LIKE 'openplug%new%'"));$hit=1;${code}}return $q;});`;
const old = { 'plugins/opb-one/a.php': 'old', 'plugins/opb-one/run.sh': 'old', 'plugins/opb-new/n.php': 'old', 'plugins/opb-link/l.php': 'old', 'uploads/opb/1.txt': 'old', 'uploads/opb/gone.txt': 'old', 'opb-only/x.php': 'old' };

export async function safety() {
  const set = php(`return array(get_option('openplug_backup'),call_user_func($b.'folder'));`);
  const folder = set[1];
  const skip = ['*.log', ...readdirSync(`${content}/plugins`).map((n) => `plugins/${n}`), ...readdirSync(`${content}/uploads`).map((n) => `uploads/${n}`), ...readdirSync(`${content}/themes`).map((n) => `themes/${n}`), ...readdirSync(content).filter((n) => !['plugins', 'uploads', 'themes'].includes(n))];
  clear();
  // The site of that day.
  Object.entries(old).forEach(([name, text]) => write(name, text));
  for (let i = 0; i < 1500; i++) write(`uploads/opb/many/${i % 10}/${i}.txt`, `old ${i}`);
  execFileSync('chmod', ['755', `${content}/plugins/opb-one/run.sh`]);
  const day = php(`call_user_func($b.'settings')->update(array('schedule'=>'off','tell'=>'never','keep'=>100,'folder'=>'','what'=>array('database','uploads','plugins','themes','others'),'skip'=>json_decode('${JSON.stringify(skip)}',true)));
    $p=$wpdb->prefix;$many=function($n,$f){return implode(',',array_map($f,range(1,$n)));};
    $wpdb->query("CREATE TABLE {$p}hid (v INT, id INT NOT NULL AUTO_INCREMENT INVISIBLE, PRIMARY KEY (id))");$wpdb->query("INSERT INTO {$p}hid (v) VALUES ".$many(1200,function($i){return "($i)";}));
    $wpdb->query("CREATE TABLE {$p}num (id DECIMAL(30,0) PRIMARY KEY, f FLOAT)");$wpdb->query("INSERT INTO {$p}num VALUES ".$many(1200,function($i){return "(12345678901234567890".(1000+$i).",1234567)";}));
    $wpdb->query("CREATE TABLE {$p}big (id INT PRIMARY KEY, b LONGBLOB, t LONGTEXT) DEFAULT CHARSET=utf8mb4");$wpdb->query($wpdb->prepare("INSERT INTO {$p}big VALUES (1,REPEAT(x'00ff27',900000),%s),(2,'x','y')",str_repeat("è'🙂",300000)));
    $wpdb->query("CREATE TABLE {$p}emo (id INT PRIMARY KEY, t VARCHAR(50)) DEFAULT CHARSET=utf8mb4");$wpdb->query("INSERT INTO {$p}emo VALUES (1,'🙂 è')");
    wp_create_user('opbuser','opbuser','o@example.test');update_option('opb_mark','old');return $wpdb->last_error;`);
  const user = new Browser();
  await user.login('opbuser', 'opbuser');
  const sums = () => php(`$r=array();foreach(array('hid','num','big','emo') as $t)$r[$t]=$wpdb->get_row("CHECKSUM TABLE {$wpdb->prefix}$t",ARRAY_N)[1];return $r;`);
  const before = JSON.stringify(sums());
  // The connection of an old site, that has no emoji.
  const made = php(`mysqli_set_charset($wpdb->dbh,'latin1');call_user_func($b.'start_backup');${loop}$n=mysqli_character_set_name($wpdb->dbh);mysqli_set_charset($wpdb->dbh,'utf8mb4');return array($last,call_user_func($b.'backups')[0],$n);`);
  const { id } = made[1];
  check('a day to go back to', day === '' && !made[0].error && made[2] === 'latin1', JSON.stringify([day, made]));
  const sql = gunzipSync(readFileSync(`${folder}/${id}/database.sql.gz`)).toString();
  check('every row of a table with a hidden key', (sql.match(/INSERT INTO `\w+hid`.*/g) ?? []).join().split('),(').length + (sql.match(/INSERT INTO `\w+hid`/g) ?? []).length - 1 === 1200);
  check('no statement too long for a database', Math.max(...sql.split('\n').map((l) => l.length)) < 4e6);
  check('emoji whatever the connection', sql.includes("'🙂 è'"));

  // The site of today.
  const today = () => {
    clear();
    write('plugins/opb-one/a.php', 'today');
    write('plugins/opb-one/run.sh', 'today');
    write('plugins/opb-one/added.txt', 'today');
    write('plugins/opb-one/in/mine.log', 'today');
    write('uploads/opb/1.txt', 'today');
    write('uploads/opb/added.txt', 'today');
    for (let i = 0; i < 1500; i += 3) write(`uploads/opb/many/${i % 10}/${i}.txt`, `today ${i}`);
    // A folder that can't be moved in one go, because it is elsewhere.
    write('opb-outside/l.php', 'today');
    symlinkSync(`${content}/opb-outside`, `${content}/plugins/opb-link`);
  };
  today();
  const now = tree();
  const restore = (what) => `call_user_func($b.'start_restore','${id}',array(${what}));`;
  const all = "'database','plugins','uploads','others'";
  const clean = () => php(`return array($wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_new\\\\_%'"),$wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_old\\\\_%'"),call_user_func($b.'job'));`).flat().filter(Boolean).length === 0 && !readdirSync(content).some((n) => n.startsWith('openplug-restore'));
  const mark = () => php(`return get_option('opb_mark');`);
  php(`update_option('opb_mark','today');return 1;`);

  const refused = php(`$hit=0;${between('mysqli_query($wpdb->dbh,"DROP TABLE `{$n[0]}`");')}${restore(all)}${loop}return array($hit,$last);`);
  check('refused by the database: everything goes back', refused[0] === 1 && /disappeared from the database[\s\S]*put back as it was/.test(refused[1].error) && tree() === now && mark() === 'today' && clean(), JSON.stringify(refused) + tree());

  const late = php(`add_filter('pre_schedule_event',function($p,$e){if('openplug_backup_start'===$e->hook)throw new Exception('of another plugin');return $p;},10,2);${restore("'database','plugins'")}wp_cache_flush();call_user_func($b.'settings');add_filter('option_openplug_backup',function($o){$o['schedule']='daily';return $o;});${loop}return $last;`);
  check('an error of others after the exchange does not split the site', !late.error && mark() === 'old' && readFileSync(`${content}/plugins/opb-one/a.php`, 'utf8') === 'old' && clean(), JSON.stringify(late));

  // Killed in the middle of the exchange, then stopped by who runs the site.
  today();
  php(`update_option('opb_mark','today');return 1;`);
  let dead = '';
  try {
    php(`$hit=0;${between('posix_kill(getmypid(),9);')}${restore(all)}${loop}return 1;`);
  } catch (error) {
    dead = error.signal ?? error.status;
  }
  // The first visit would finish it at once, see accidents.mjs. Here somebody presses Stop before.
  const rescue = `${content}/mu-plugins/000-openplug-restore.php`;
  const waits = existsSync(rescue);
  rmSync(rescue, { force: true });
  const half = php(`return call_user_func($b.'job')['phase'];`);
  check('killed halfway: the plan to go on is there', dead !== '' && waits && half === 'swap' && readFileSync(`${content}/plugins/opb-one/a.php`, 'utf8') === 'old', JSON.stringify([dead, half]));
  const plan = php(`wp_clear_scheduled_hook('openplug_backup_step');$_SERVER['x']=1;add_filter('wp_doing_cron','__return_true');call_user_func($b.'upgrade');return (bool)wp_next_scheduled('openplug_backup_step');`);
  check('a lost task is planned again', plan === true);
  // Undoing is killed too, move after move.
  for (let i = 0; i < 4; i++) php(`$j=call_user_func($b.'job');call_user_func($b.'fail',$j,'stopped',microtime(true)+0.01);return 1;`);
  check('goes back in steps', php(`return call_user_func($b.'job')['phase'];`) === 'undo');
  php(`call_user_func($b.'stop');return 1;`);
  check('stopped after a kill: everything goes back', tree() === now && mark() === 'today' && clean(), tree());

  // Killed twice in every phase that lasts long enough, some moments after it begins, then left to finish.
  const steps = `$b='\\OpenPlug\\Backup'.chr(92);wp_set_current_user(1);while(call_user_func($b.'job'))call_user_func($b.'step');`;
  php(`${restore(all)}return 1;`);
  const state = readdirSync(folder).find((n) => /^job-.*json$/.test(n));
  const phase = () => {
    try {
      return JSON.parse(readFileSync(`${folder}/${state}`, 'utf8')).phase;
    } catch {
      return null;
    }
  };
  const killed = [];
  const phases = ['verify', 'import', 'extract', 'place', 'prepare', 'ask', 'swap', 'check', 'last', 'clean'];
  for (const target of phases) {
    for (const wait of [1, 15]) {
      if (!phase() || phases.indexOf(phase()) > phases.indexOf(target)) break;
      const [bin, ...rest] = (process.env.WP ?? 'wp').split(' ');
      const child = spawn(bin, [...rest, `--path=${path}`, 'eval', steps], { stdio: 'ignore' });
      const closed = new Promise((done) => child.on('close', done));
      let over = false;
      closed.then(() => (over = true));
      while (!over && phase() && phases.indexOf(phase()) < phases.indexOf(target)) await new Promise((done) => setTimeout(done, 1));
      await new Promise((done) => setTimeout(done, wait));
      if (!over) killed.push(`${target}>${phase()}`);
      child.kill('SIGKILL');
      await closed;
    }
  }
  const end = php(`${loop}return array(isset($last)?$last:array(),call_user_func($b.'last')['restore']);`);
  check('killed at any moment, it finishes', killed.length > 7 && killed.some((k) => /(place|swap)$/.test(k)) && end[1].ok && Object.entries(old).every(([n, text]) => readFileSync(`${content}/${n}`, 'utf8') === text) && Array.from({ length: 1500 }, (_, i) => i).every((i) => readFileSync(`${content}/uploads/opb/many/${i % 10}/${i}.txt`, 'utf8') === `old ${i}`), JSON.stringify([killed, end]));
  check('with what was added to the media, what backups leave out, and the database', existsSync(`${content}/uploads/opb/added.txt`) && existsSync(`${content}/plugins/opb-one/in/mine.log`) && !existsSync(`${content}/plugins/opb-one/added.txt`) && mark() === 'old' && JSON.stringify(sums()) === before && clean(), JSON.stringify([sums(), before]));
  check('programs can still run', (statSync(`${content}/plugins/opb-one/run.sh`).mode & 0o111) === 0o111);

  // When not even going back is possible, it tries again and says it. Who gives up finds the files aside.
  today();
  const lost = php(`$hit=0;${between(`chmod('${content}/plugins/opb-one',0755);$r=glob(WP_CONTENT_DIR.'/openplug-restore-*')[0];chmod("$r/kept/uploads/opb",0555);mysqli_query($wpdb->dbh,"DROP TABLE \`{$n[0]}\`");`)}${restore(all)}${loop}$p=call_user_func($b.'problems');$last=array('error'=>call_user_func($b.'stop'));return array($last,call_user_func($b.'aside'),call_user_func($b.'problems'),$p);`);
  const room = lost[1][0] ?? '';
  check('files that cannot go back are kept', /could not be put back/.test(lost[0].error) && lost[0].error.includes(room) && room !== '' && readFileSync(`${room}/kept/uploads/opb/1.txt`, 'utf8') === 'today' && lost[2].some((t) => JSON.stringify(t).includes('Those of before are in')), JSON.stringify(lost));
  check('and it is said while it tries', lost[3].some((t) => JSON.stringify(t).includes("can't be put back as they were")) || lost[3].some((t) => JSON.stringify(t).includes('put back as they were')), JSON.stringify(lost[3]));
  php(`call_user_func($b.'tidy');return 1;`);
  check('also later', existsSync(`${room}/kept/uploads/opb/1.txt`));
  if (room) execFileSync('sh', ['-c', 'chmod -R u+w "$0" && rm -rf "$0"', room]);
  check('and then the problem is over', php(`return call_user_func($b.'aside');`).length === 0);

  // Who runs it may write files that only it can read.
  today();
  write('cache/opb/index.html', 'a page of before');
  write('cache/opb/config.php', '<?php // settings');
  const masked = php(`umask(0077);${restore("'plugins','others'")}${loop}return $last;`);
  check('files that the web server can read', !masked.error && (statSync(`${content}/plugins/opb-new/n.php`).mode & 0o777) === 0o644 && (statSync(`${content}/plugins/opb-new`).mode & 0o777) === 0o755, (statSync(`${content}/plugins/opb-new/n.php`).mode & 0o777).toString(8));
  check('ready-made pages of before are gone, settings are not', !existsSync(`${content}/cache/opb/index.html`) && existsSync(`${content}/cache/opb/config.php`));

  // Sessions.
  check('who is logged in stays so', (await user.open('/wp-admin/profile.php')).status === 200);
  php(`WP_Session_Tokens::get_instance(get_user_by('login','opbuser')->ID)->destroy_all();${restore("'database'")}${loop}return 1;`);
  check('a closed session does not open again', (await user.open('/wp-admin/profile.php')).status === 302);

  // Other kinds of database, and limits.
  const words = php(`$t=$b.'translate_collations';return array($t('a VARCHAR(9) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin) COLLATE=utf8mb4_uca1400_ai_ci'),$t('COLLATE utf8mb4_0900_as_cs'));`);
  check('words of another database', words[0] === 'a VARCHAR(9) CHARACTER SET utf8 COLLATE utf8_bin) COLLATE=utf8mb4_unicode_520_ci' && words[1] === 'COLLATE utf8mb4_bin', words);
  const other = php(`$f="${folder}/${id}/database.sql.gz";copy($f,"$f.keep");$s=preg_replace('/(CREATE TABLE .\\w+emo.*)COLLATE=\\w+/','$1COLLATE=utf8mb4_uca1400_ai_ci',implode('',gzfile($f)),1,$n);file_put_contents($f,gzencode($s));
    $j=array('id'=>'${id}','tries'=>1,'at'=>array(),'what'=>array('database'),'utc'=>true,'charset'=>'utf8mb4');try{$r=call_user_func($b.'import_step',$j,microtime(true)+30)['phase'];}catch(Throwable $e){$r=$e->getMessage();}call_user_func($b.'drop_tables','new');
    $j['tries']=2;$j['again']=5;try{call_user_func($b.'import_step',$j,0);$g='goes on';}catch(Throwable $e){$g=$e->getMessage();}call_user_func($b.'drop_tables','new');rename("$f.keep",$f);return array($n,$r,$g);`);
  check('backup of another kind of database', other[0] === 1 && other[1] === 'ask', JSON.stringify(other));
  check('starting again has an end', /five times/.test(other[2]), other[2]);
  check('only pieces of values', php(`$t=$b.'is_piece';return array($t("SET @openplug_0 = 0x00ff;\\n"),$t("SET @openplug_0 = CONCAT(@openplug_0, 0x00);"),$t('SET @openplug_0 = NULL;'),$t('SET @openplug_0 = 0x00, GLOBAL x = 1;'),$t('SET @openplug_0 = CONCAT(@openplug_0, 0x00, LOAD_FILE(1));'));`).join() === 'true,true,true,false,false');
  const rows = php(`$t=$wpdb->prefix.'uni';$wpdb->query("CREATE TABLE $t (code VARCHAR(20) NOT NULL, UNIQUE KEY code (code))");$wpdb->query("INSERT INTO $t VALUES ".implode(',',array_map(function($i){return sprintf("('k%05d')",$i);},range(1,1200))));wp_mkdir_p('${folder}/uni');
    $at=array('tables'=>array($t),'table'=>0,'last'=>null,'offset'=>0);$s='';$put=function($x)use(&$s){$s.=$x;};$at=call_user_func($b.'dump_rows',$at,$put);$wpdb->query("INSERT INTO $t VALUES ('a')");while(!$at['table'])$at=call_user_func($b.'dump_rows',$at,$put);call_user_func($b.'delete_tree','${folder}/uni');$wpdb->query("DROP TABLE $t");preg_match_all("/'k\\d+'/",$s,$m);return array(count($m[0]),count(array_unique($m[0])));`);
  check('no row twice without a primary key', rows.join() === '1200,1200', rows);
  check('a dump cut by a full disk is noticed', php(`$f='${folder}/cut.gz';$r=array();foreach(array(0,9) as $cut){$o=gzopen($f,'wb6');gzwrite($o,str_repeat('a b',9999));gzclose($o);$h=fopen($f,'c');ftruncate($h,filesize($f)-$cut);fclose($h);clearstatcache();$o=gzopen("$f.x",'wb');try{call_user_func($b.'close_dump',$o,$f,29997);$r[]='whole';}catch(Exception $e){$r[]='cut';}}unlink($f);unlink("$f.x");return $r;`).join() === 'whole,cut');
  check('paths that climb', php(`$t=$b.'is_safe';return array_map($t,array('a/b.php','.htaccess','a/..b','../x','a/../x','a/..','./plugins/x','a//b','/etc/x','a\\\\b',"a\\nb",''));`).join() === 'true,true,true,false,false,false,false,false,false,false,false,false');

  // A copy of the site on the same server, with the same settings and so the same folder.
  const shared = `${folder}-shared`;
  const clone = php(`call_user_func($b.'settings')->update(array('folder'=>'${shared}','what'=>array('database'),'keep'=>1));call_user_func($b.'start_backup');${loop}$a=call_user_func($b.'backups')[0]['id'];$m='${shared}/'.$a.'/manifest.json';$x=json_decode(file_get_contents($m),true);$x['site']='other';$x['url']='https://other.example';$x['created']-=99;file_put_contents($m,json_encode($x));
    file_put_contents('${shared}/job-'.get_option('openplug_backup_key').'-other123.json','{"phase":"swap"}');$j=call_user_func($b.'job');for($k=0;$k<2;$k++){sleep(1);call_user_func($b.'start_backup');${loop}}return array($j,array_column(call_user_func($b.'backups'),'url'));`);
  check('its backups and its work are its own', clone[0] === null && clone[1].length === 2 && clone[1][1] === 'https://other.example', JSON.stringify(clone));
  rmSync(shared, { recursive: true, force: true });
  php(`call_user_func($b.'settings')->update(array('folder'=>'','what'=>array('plugins')));return 1;`);

  // Anybody can call the step: a very long key must cost nothing.
  php(`call_user_func($b.'start_backup');return 1;`);
  const start = Date.now();
  const long = await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: '<'.repeat(1500000) });
  const list = await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', '_ajax_nonce[]': 'x' });
  check('a very long key costs nothing', long.status === 403 && list.status === 403 && Date.now() - start < 3000, [long.status, list.status, Date.now() - start]);

  // Turned off in the middle of a restore.
  php(`call_user_func($b.'stop');call_user_func($b.'settings')->update(array('what'=>array('database','plugins','uploads','others')));return 1;`);
  today();
  try {
    php(`$hit=0;${between('posix_kill(getmypid(),9);')}${restore(all)}${loop}return 1;`);
  } catch {}
  rmSync(rescue, { force: true });
  php(`deactivate_plugins('openplug-backup/openplug-backup.php');activate_plugin('openplug-backup/openplug-backup.php');return 1;`);
  check('turned off halfway: everything goes back', tree() === now && clean(), tree());
  clear();
  php(`foreach(array('hid','num','big','emo') as $t)$wpdb->query("DROP TABLE {$wpdb->prefix}$t");update_option('openplug_backup',json_decode('${JSON.stringify(set[0]).replaceAll("'", '')}',true));return 1;`);
}
