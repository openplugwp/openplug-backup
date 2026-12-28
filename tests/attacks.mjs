// The attacks of the second review: where a restore could leave a site that nobody repairs, and where a
// backup said that all was well and it was not. Called by accidents.mjs, with whose helpers it works.
import { spawn } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, readFileSync, readdirSync, renameSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { gunzipSync } from 'node:zlib';
import { attempt, backup, between, clean, content, dies, get, kill, last, loop, mark, marked, php, plugin, read, rescue, restore, rm, visit, wait, what, write, dashboard } from './accidents.mjs';
import { Browser, check, path, url, wp } from './lib.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-backup';
const room = () => readdirSync(content).filter((n) => n.startsWith('openplug-restore'));
const mode = (name) => (statSync(`${content}/${name}`).mode & 0o777).toString(8);
const chmod = (name, to) => existsSync(`${content}/${name}`) && chmodSync(`${content}/${name}`, to);
const activate = (name) => php(`activate_plugin('${name}/${name}.php');return 1;`);
const run = (id, list) => php(`$s=${restore(id, list)}${loop}return array(is_wp_error($s)?$s->get_error_message():'',$last,call_user_func($b.'last')['restore']??null);`);
const state = () => php(`$j=call_user_func($b.'job');return $j?$j['phase']:null;`);
/** The job as it is written. Any command would load WordPress, and so go on with a restore that was killed. */
const jobfile = () => {
  const [file] = readdirSync(content).filter((n) => n.startsWith('openplug-backups')).flatMap((d) => readdirSync(`${content}/${d}`).filter((n) => /^job-.*json$/.test(n)).map((n) => `${content}/${d}/${n}`));
  return file ? JSON.parse(readFileSync(file, 'utf8')) : null;
};
/** Statements of a backup of the database. */
const sql = (id) => gunzipSync(readFileSync(`${php(`return call_user_func($b.'folder');`)}/${id}/database.sql.gz`)).toString();
/** Another connection, as another request. */
const other = `$h=$GLOBALS['wpdb']->parse_db_host(DB_HOST);$c=mysqli_init();mysqli_real_connect($c,$h[0],DB_USER,DB_PASSWORD,DB_NAME,(int)$h[1],(string)$h[2]);`;
/** Kills a restore as soon as something is true, seen from outside. */
const killWhen = async (code, seen, after = 0) => {
  const child = spawn(process.env.WP, [`--path=${path}`, 'eval', `$b='\\OpenPlug\\Backup'.chr(92);global $wpdb;wp_set_current_user(1);${code}`], { stdio: 'ignore' });
  let over = false;
  const closed = new Promise((done) => child.on('close', () => done((over = true))));
  while (!over && !seen()) await wait(1);
  await wait(after);
  child.kill('SIGKILL');
  await closed;
};
/** Reloads the page until the site answers: while a restore is being checked, who comes sees what it has made. */
const settle = async () => {
  let status = 0;
  for (let i = 0; i < 60 && status !== 200; i++) (status = await get('/')) === 200 || (await wait(700));
  return status;
};
const text = (html) => html.replace(/<script[\s\S]*?<\/script>|<style[\s\S]*?<\/style>/g, '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');

export async function attacks() {
  await attempt('B01 what loads before the helper', async () => {
    const config = `${path}/wp-config.php`;
    const was = readFileSync(config, 'utf8');
    try {
      // A must-use file whose name comes first.
      plugin('opb-base', '');
      activate('opb-base');
      await what("'database','plugins'");
      const one = backup();
      plugin('opb-base', 'if(!function_exists("opb_new")){function opb_new(){}}');
      write('mu-plugins/0-opb-loader.php', "<?php if(is_file(WP_PLUGIN_DIR.'/opb-base/opb-base.php')){require_once WP_PLUGIN_DIR.'/opb-base/opb-base.php';opb_new();}");
      await wait();
      const dead = dies(`${restore(one[1], "'database','plugins'")}${between(kill)}${loop}return 1;`);
      await wait();
      // The restored plugin does not work with that file, that no backup knows: it goes back.
      const first = await settle();
      check('killed, with a must-use file that comes before: a visit repairs it', dead === 'SIGKILL' && first === 200 && read('plugins/opb-base/opb-base.php').includes('opb_new') && !last().ok, JSON.stringify([dead, first, last()]));
      rm('mu-plugins/0-opb-loader.php');

      // A drop-in that needs a plugin, and one that needs a folder of data. Both newer than the backup.
      writeFileSync(config, was.replace('<?php', "<?php define('WP_CACHE', true);"));
      const dropin = (v) => `<?php require WP_CONTENT_DIR.'/opb-config/a.php';opb_conf_${v}();if(is_file(WP_CONTENT_DIR.'/plugins/opb-cache/boot.php')){require_once WP_CONTENT_DIR.'/plugins/opb-cache/boot.php';opb_boot_${v}();}`;
      const site = (v) => {
        write('opb-config/a.php', `<?php function opb_conf_${v}(){}`);
        write('plugins/opb-cache/boot.php', `<?php function opb_boot_${v}(){}`);
        write('advanced-cache.php', dropin(v));
      };
      site('one');
      plugin('opb-cache', '');
      plugin('opb-aaa', '');
      for (let i = 0; i < 1500; i++) write(`plugins/opb-aaa/f/${i % 20}/${i}.txt`, 'old');
      for (let i = 0; i < 1500; i++) write(`uploads/opb/${i % 20}/${i}.txt`, 'old');
      php(`$o=get_option('openplug_backup');$o['skip']=array_values(array_diff($o['skip'],array('advanced-cache.php')));update_option('openplug_backup',$o);return 1;`);
      await what("'database','plugins','uploads','others'");
      const two = backup();
      const versions = () => [read('advanced-cache.php'), read('opb-config/a.php'), read('plugins/opb-cache/boot.php')].map((t) => t?.match(/_(one|two)\(/)?.[1]).join();
      const all = `${restore(two[1], "'database','plugins','uploads','others'")}${loop}`;
      const seen = [];
      for (const [stop, after] of [
        [() => !(read('advanced-cache.php') ?? 'opb_conf_two').includes('opb_conf_two') || !(read('opb-config/a.php') ?? '_two').includes('_two') || read('advanced-cache.php') === null, 0],
        [() => existsSync(`${content}/plugins/opb-aaa/f/1/1.txt`) && read('plugins/opb-aaa/f/1/1.txt') === 'old', 40],
      ]) {
        site('two');
        rm('plugins/opb-aaa', 'opb-elsewhere');
        // Its folder is a link, so its files go one by one, and there is the time to stop in the middle.
        for (let i = 0; i < 1500; i++) write(`opb-elsewhere/f/${i % 20}/${i}.txt`, 'new');
        write('opb-elsewhere/opb-aaa.php', '<?php\n/* Plugin Name: opb-aaa */');
        symlinkSync(`${content}/opb-elsewhere`, `${content}/plugins/opb-aaa`);
        await wait();
        const before = await get('/');
        await killWhen(all, stop, after);
        const half = [jobfile()?.phase, versions()];
        await wait();
        const visits = [await settle(), await get('/wp-login.php')];
        php(`${loop}return 1;`);
        await wait();
        seen.push([before, half, visits, await get('/'), versions(), last().ok, clean()]);
      }
      check('killed, with drop-ins that need what is restored: a visit repairs it', seen.every((s) => s[0] === 200 && s[1][0] && s[2].join() === '200,200' && s[3] === 200 && s[4] === 'one,one,one' && s[5] && s[6]), JSON.stringify(seen));
      // The drop-in of the backup does not work here: nobody could open the site any more, so it goes back.
      site('two');
      write('advanced-cache.php', "<?php if(!is_file(WP_CONTENT_DIR.'/opb-lib.log'))throw new Error('opb-need');");
      write('opb-lib.log', '');
      await what("'others'");
      const three = backup();
      write('advanced-cache.php', '<?php // today');
      rm('opb-lib.log');
      await wait();
      const back = run(three[1], "'others'")[1];
      await wait();
      check('a drop-in that stops the site does not stay', back.error && read('advanced-cache.php') === '<?php // today' && (await get('/')) === 200, JSON.stringify(back));
    } finally {
      writeFileSync(config, was);
      rm('advanced-cache.php', 'opb-config', 'opb-elsewhere', 'opb-lib.log', 'mu-plugins/0-opb-loader.php');
    }
  });

  await attempt('B02 no way to write the helper', async () => {
    plugin('opb-base', '// that day');
    await what("'database','plugins'");
    const one = backup();
    plugin('opb-base', '// today');
    chmod('mu-plugins', 0o555);
    try {
      const said = run(one[1], "'database','plugins'");
      check('without the file that repairs the site, nothing starts by itself', /mu-plugins[\s\S]*Nothing was changed/.test(said[0]) && read('plugins/opb-base/opb-base.php').includes('today') && clean(), JSON.stringify(said));
      const admin = new Browser();
      await admin.login();
      const page = (await admin.open(`${PAGE}&restore=${one[1]}`)).text;
      check('and who restores can choose', /name="risk"/.test(page) && text(page).includes('mu-plugins'));
      const all = php(`$s=call_user_func($b.'start_restore','${one[1]}',array('database','plugins'),false,true);${loop}return array($s,$last);`);
      check('all the same, if asked', all[0] === true && !all[1].error && read('plugins/opb-base/opb-base.php').includes('that day') && clean(), JSON.stringify([all, read('plugins/opb-base/opb-base.php'), rescue(), room(), state(), existsSync(`${content}/db-error.php`)]));
    } finally {
      chmod('mu-plugins', 0o755);
    }
  });

  await attempt('B03 a folder that cannot be written', async () => {
    write('uploads/opb/ro/1.txt', 'that day');
    write('uploads/opb/ok.txt', 'that day');
    plugin('opb-a', '// that day');
    await what("'plugins','uploads'");
    const one = backup();
    write('uploads/opb/ok.txt', 'today');
    plugin('opb-a', '// today');
    chmod('uploads/opb/ro', 0o555);
    try {
      const same = run(one[1], "'plugins','uploads'");
      check('a closed folder where nothing changes does not stop a restore', !same[1].error && same[2].ok && read('uploads/opb/ok.txt') === 'that day' && clean(), JSON.stringify(same));
      chmod('uploads/opb/ro', 0o755);
      write('uploads/opb/ro/1.txt', 'today');
      write('uploads/opb/ok.txt', 'today');
      chmod('uploads/opb/ro', 0o555);
      const refused = run(one[1], "'plugins','uploads'");
      check('one where something changes is named, and nothing moves', /uploads\/opb\/ro[\s\S]*Nothing was changed/.test(refused[1].error) && read('uploads/opb/ok.txt') === 'today' && clean(), JSON.stringify(refused));
    } finally {
      chmod('uploads/opb/ro', 0o755);
    }
  });

  await attempt('B04 thirty seconds and no answer', async () => {
    plugin('opb-base', '// that day');
    await what("'plugins'");
    const one = backup();
    plugin('opb-base', '// today');
    php(`${restore(one[1], "'plugins'")}return 1;`);
    // The site never answers itself, and the server stops who works for 30 seconds. Its clock runs, we don't wait.
    const file = `${content}/opb-late.php`;
    writeFileSync(file, `<?php
namespace OpenPlug\\Backup { $GLOBALS['late']=0; function microtime($x=true){return \\microtime(true)+$GLOBALS['late'];} function sleep($s){$GLOBALS['late']+=$s;} }
namespace { WP_CLI::add_wp_hook('pre_http_request',function($r,$a){$GLOBALS['late']+=$a['timeout'];if($GLOBALS['late']>30)${kill}return new WP_Error('http_request_failed','timed out');},10,2); }`);
    const how = [];
    for (let i = 0; i < 14 && jobfile(); i++) {
      try {
        wp(`--require=${file}`, 'eval', `call_user_func('\\OpenPlug\\Backup\\step');`);
        how.push(0);
      } catch (error) {
        how.push(error.signal);
      }
    }
    rm('opb-late.php');
    const waits = state();
    await dashboard();
    php(`${loop}return 1;`);
    check('a good restore is not undone where the site cannot ask itself', waits === 'wait' && last().ok && /could not check/.test(last().message) && read('plugins/opb-base/opb-base.php').includes('that day') && clean(), JSON.stringify([how, last()]));
  });

  await attempt('B05 the preparation has an end', async () => {
    plugin('opb-many', '');
    await what("'plugins'");
    const one = backup();
    php(`for($i=0;$i<3000;$i++){$d=WP_CONTENT_DIR.'/plugins/opb-many/cache/'.($i%30);$i<30&&wp_mkdir_p($d);file_put_contents("$d/$i.html",'x');}return 1;`);
    const steps = php(`${restore(one[1], "'plugins'")}$f=call_user_func($b.'state_file','job');for($i=0;$i<20;$i++){$j=call_user_func($b.'job');$j['tries']=1;if('prepare'===$j['phase'])break;call_user_func($b.'write_json',$f,call_user_func($b.$j['phase'].'_step',$j,microtime(true)+5));}
      for($i=0;$i<8;$i++){$j=call_user_func($b.'job');$j['tries']=1;if('prepare'!==$j['phase'])break;call_user_func($b.'write_json',$f,call_user_func($b.'prepare_step',$j,microtime(true)));}
      $n=0;foreach(glob(WP_CONTENT_DIR.'/openplug-restore-*/extra*') as $x)$n+=count(file($x));$p=call_user_func($b.'job')['phase'];${loop}return array($i,$p,$n,$last);`);
    check('a plugin with many files that the backup does not know', steps[1] !== 'prepare' && steps[2] <= 3000 && !steps[3].error && !existsSync(`${content}/plugins/opb-many/cache/1/1.html`) && clean(), JSON.stringify(steps));
  });

  await attempt('B06 a table born in the middle', async () => {
    write('opb-lib/x.php', '<?php');
    plugin('opb-need', "require WP_CONTENT_DIR.'/opb-lib/x.php';");
    php(`activate_plugin('opb-need/opb-need.php');$wpdb->query("CREATE TABLE {$p}opbx (id INT PRIMARY KEY)");return 1;`);
    await what("'database','plugins'");
    const one = backup();
    plugin('opb-need', '// today');
    rm('opb-lib');
    php(`$wpdb->query("DROP TABLE {$p}opbx");return 1;`);
    mark('today');
    await wait();
    const born = php(`${between(`mysqli_query($wpdb->dbh,"CREATE TABLE {$wpdb->prefix}opbx (id INT PRIMARY KEY, today INT)");`)}${restore(one[1], "'database','plugins'")}for($i=0;$i<20&&call_user_func($b.'job');$i++)$last=call_user_func($b.'step');return array($hit,$last,call_user_func($b.'job')['phase']??null);`);
    await wait();
    check('a table born in the middle of the exchange does not stop the way back', born[0] === 1 && born[2] === null && (await get('/')) === 200 && marked() === 'today' && read('plugins/opb-need/opb-need.php').includes('today') && php(`return $wpdb->get_col("SHOW COLUMNS FROM {$p}opbx");`).join() === 'id,today' && clean(), JSON.stringify(born));
    // The database refuses to give the tables of before back: who gives up has the files, and is told where the tables are.
    const refuses = `add_filter('query',function($q){global $wpdb;static $c=null;if(!$c&&'SHOW TABLES'===$q&&'undo'===(call_user_func('\\OpenPlug\\Backup\\job')['phase']??'')){${other}$t=mysqli_fetch_row(mysqli_query($c,"SHOW TABLES LIKE 'openplug%\\\\_old\\\\_%'"))[0];mysqli_query($c,'START TRANSACTION');mysqli_fetch_all(mysqli_query($c,"SELECT * FROM $t"));}return $q;});`;
    plugin('opb-need', '// today');
    php(`$wpdb->query("DROP TABLE {$p}opbx");return 1;`);
    const stuck = php(`${refuses}${restore(one[1], "'database','plugins'")}for($i=0;$i<20&&($j=call_user_func($b.'job'))&&empty($j['stuck']);$i++)$last=call_user_func($b.'step');$left=(call_user_func($b.'job')['phase']??null);$s=call_user_func($b.'stop');return array($left,$s,call_user_func($b.'job'),count($wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_old\\\\_%'")),call_user_func($b.'problems'));`);
    check('and when they really cannot return, who gives up has the files and is told of the tables', stuck[0] === 'undo' && /names that start with openplug_/.test(stuck[1]) && stuck[2] === null && stuck[3] > 0 && stuck[4].some((t) => JSON.stringify(t).includes('_old_')) && read('plugins/opb-need/opb-need.php').includes('today'), JSON.stringify(stuck));
    // Back to the tables of before, by hand, as told.
    php(`$j=$wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_old\\\\_%'");foreach($j as $t){$c=$wpdb->get_col("SHOW COLUMNS FROM $t");foreach($wpdb->get_col("SHOW TABLES LIKE '$p%'") as $l)if($c===$wpdb->get_col("SHOW COLUMNS FROM $l")){$wpdb->query("DROP TABLE $l");$wpdb->query("RENAME TABLE $t TO $l");break;}}return 1;`);
  });

  await attempt('B07 the dashboard', async () => {
    plugin('opb-base', '');
    activate('opb-base');
    await what("'plugins'");
    const one = backup();
    plugin('opb-base', 'function opb_new(){}');
    plugin('opb-addon', "add_action('admin_menu',function(){opb_new();});");
    activate('opb-addon');
    await wait();
    const result = run(one[1], "'plugins'");
    await wait();
    const admin = new Browser();
    await admin.login();
    check('a restore that would stop the dashboard goes back', /dashboard[\s\S]*put back as it was/.test(result[1].error) && (await admin.open('/wp-admin/')).status === 200 && clean(), JSON.stringify(result));
    // B08. Nobody was looking.
    const seen = [];
    for (const page of [PAGE, '/wp-admin/index.php']) seen.push(/The restore of [^.]* failed/.test(text((await admin.open(page)).text)));
    seen.push(php(`return call_user_func($b.'health_test')['label'];`));
    check('a restore that failed is said until somebody reads it', seen[0] && seen[1] && /restore failed/.test(seen[2]), seen);
    const hide = (await admin.open(PAGE)).text.match(/href="([^"]*openplug_backup_seen[^"]*)"/)?.[1];
    hide && (await admin.open(hide));
    check('and then not any more', hide && !/The restore of/.test(text((await admin.open(PAGE)).text)));
    // The key that lets the question in opens nothing else, and only while there is a question.
    const [door, notes] = php(`${restore(one[1], "'plugins'")}$f=call_user_func($b.'state_file','job');$j=call_user_func($b.'job');$j['door']='opbdoor';call_user_func($b.'write_json',$f,$j);return array(1,base64_encode(json_encode($j)));`);
    const knock = async (phase, page, key) => {
      php(`$f=call_user_func($b.'state_file','job');$j=json_decode(base64_decode('${notes}'),true);$j['phase']='${phase}';call_user_func($b.'write_json',$f,$j);return 1;`);
      return (await new Browser({ 'X-OpenPlug-Door': key }).open(page)).status;
    };
    const doors = [door, await knock('ask', PAGE, 'opbdoor'), await knock('ask', PAGE, 'wrong'), await knock('ask', '/wp-admin/users.php', 'opbdoor'), await knock('ask', '/wp-admin/tools.php', 'opbdoor'), await knock('extract', PAGE, 'opbdoor')];
    check('the key of the question opens only our page', doors.join() === '1,200,302,302,302,302' && php(`$n=0;foreach(get_users() as $u)foreach(WP_Session_Tokens::get_instance($u->ID)->get_all() as $s)$n+=$s['expiration']<time()+120;return $n;`) === 0, doors);
    php(`call_user_func($b.'stop');return 1;`);
  });

  await attempt('B09 half of the exchange of the options', async () => {
    plugin('opb-base', '');
    await what("'database','plugins'");
    mark('that day');
    const one = backup();
    mark('today');
    const dead = dies(`${restore(one[1], "'database','plugins'")}${between(`$j=json_decode(file_get_contents(call_user_func('\\OpenPlug\\Backup\\state_file','job')),true)['new']['names'];mysqli_query($wpdb->dbh,"RENAME TABLE {$wpdb->prefix}options TO ".str_replace('_new_','_old_',$j[$wpdb->prefix.'options']));${kill}`)}${loop}return 1;`);
    const guard = read('db-error.php');
    await wait();
    const seen = [];
    for (let i = 0; i < 12 && seen.at(-1) !== 200; i++) seen.push(await get('/')) && (await wait(400));
    php(`${loop}return 1;`);
    check('the options left without their table: visits repair it', dead === 'SIGKILL' && guard !== null && seen.at(-1) === 200 && ['today', 'that day'].includes(marked()) && clean(), JSON.stringify([dead, seen, last()]));
  });

  await attempt('B10 written during a restore', async () => {
    php(`$o=get_option('openplug_backup');$o['skip'][]='plugins/opb-data/state/*';update_option('openplug_backup',$o);return 1;`);
    plugin('opb-data', '');
    write('plugins/opb-data/state/a.json', 'v1');
    await what("'plugins'");
    const one = backup();
    const put = (v) => `$f=WP_CONTENT_DIR.'/plugins/opb-data/state/a.json';file_put_contents("$f.tmp",'${v}');rename("$f.tmp",$f);`;
    const kept = php(`${restore(one[1], "'plugins'")}sleep(2);${put('v2')}$n=0;add_filter('pre_http_request',function($r)use(&$n){if(!$n++){sleep(2);${put('v3')}}return $r;});${loop}return $last;`);
    check('the last version of a file that backups leave out', !kept.error && read('plugins/opb-data/state/a.json') === 'v3', JSON.stringify([kept, read('plugins/opb-data/state/a.json')]));
  });

  await attempt('B11 old code and new database', async () => {
    plugin('opb-keep', "add_action('init',function(){});");
    activate('opb-keep');
    php(`update_option('opb_state','that day');return 1;`);
    await what("'database','plugins'");
    const one = backup();
    plugin('opb-keep', "$GLOBALS['opb_state']=get_option('opb_state');add_action('shutdown',function(){update_option('opb_state','today');});");
    php(`update_option('opb_state','today');return 1;`);
    await wait();
    const token = php(`${restore(one[1], "'database','plugins'")}return call_user_func($b.'job')['token'];`);
    let answer = {};
    for (let i = 0; i < 40 && !answer.done; i++) {
      const got = await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: token });
      if (got.status !== 503) answer = JSON.parse(got.text).data; // On a slow computer the site may ask to wait: progress.js tries again too.
      await wait(got.status === 503 ? 1000 : 200);
    }
    check('plugins of before write nothing in the restored database', answer.done && !answer.error && php(`return get_option('opb_state');`) === 'that day', JSON.stringify([answer, php(`return get_option('opb_state');`)]));
    php(`delete_option('opb_state');return 1;`);
  });

  await attempt('B12 no room to write how far it is', async () => {
    plugin('opb-base', '// that day');
    await what("'plugins'");
    const one = backup();
    plugin('opb-base', '// today');
    const folder = php(`return basename(call_user_func($b.'folder'));`);
    const dead = dies(`add_filter('wp_delete_file',function($f){if(false!==strpos($f,'moves.txt'))${kill}return $f;});${restore(one[1], "'plugins'")}wp_clear_scheduled_hook('openplug_backup_step');${loop}return 1;`); // WP-Cron would finish it in the meantime.
    const phase = state();
    const was = mode(folder);
    chmod(folder, 0o555);
    try {
      php(`for($i=0;$i<4;$i++)call_user_func($b.'step');return 1;`);
      check('it tidies up also when it cannot write how far it is', dead === 'SIGKILL' && phase === 'clean' && room().every((n) => !existsSync(`${content}/${n}/old`)), JSON.stringify([dead, phase, room()]));
    } finally {
      chmod(folder, parseInt(was, 8));
    }
    php(`${loop}return 1;`);
    check('and it ends', last().ok && clean() && read('plugins/opb-base/opb-base.php').includes('that day'));
  });

  await attempt('B13 two at the same time', async () => {
    plugin('opb-base', '// that day');
    await what("'database','plugins'");
    const one = backup();
    plugin('opb-base', '// today');
    // The second begins to look, and while it does the first one moves everything. It keeps its turn, or WP-Cron would finish it.
    const two = php(`$n=0;$in=0;$lock=null;$get=function()use(&$n,&$in,&$lock,$b){if($n||$in)return;foreach(debug_backtrace() as $t)if(false!==strpos($t['function'],'database_problem')){$n=1;$in=1;call_user_func($b.'start_restore','${one[1]}',array('database','plugins'));for($i=0;$i<90&&'check'!==(call_user_func($b.'job')['phase']??'check');$i++){$lock=$lock?:call_user_func($b.'turn',true);$j=call_user_func($b.'job');$j['tries']=1;call_user_func($b.'write_json',call_user_func($b.'state_file','job'),call_user_func($b.$j['phase'].'_step',$j,microtime(true)+5));}$in=0;return;}};
      add_filter('option_home',function($h)use($get){$get();return $h;});$s=call_user_func($b.'start_restore','${one[1]}',array('database','plugins'));$phase=call_user_func($b.'job')['phase'];$there=(bool)glob(WP_CONTENT_DIR.'/openplug-restore-*/old/plugins/opb-base');$lock=null;$x=call_user_func($b.'stop');return array($n,is_wp_error($s)?$s->get_error_code():$s,$phase,$there,$x);`);
    check('a second request does not take away the files of before', two[0] === 1 && two[1] === 'busy' && two[2] === 'check' && two[3] && read('plugins/opb-base/opb-base.php').includes('today') && clean(), JSON.stringify(two));
    // Somebody takes them away all the same: it does not say that they are back.
    const gone = php(`${restore(one[1], "'plugins'")}for($i=0;$i<90&&'check'!==($p=call_user_func($b.'job')['phase']);$i++){$j=call_user_func($b.'job');$j['tries']=1;$f=call_user_func($b.'moves_file');$j['journal']=is_file($f)?filesize($f):0;$j=call_user_func($b.$p.'_step',$j,microtime(true)+5);$j['journal']=is_file($f)?filesize($f):0;call_user_func($b.'write_json',call_user_func($b.'state_file','job'),$j);}
      $r=glob(WP_CONTENT_DIR.'/openplug-restore-*')[0];rename($r,WP_CONTENT_DIR.'/opb-taken');return array($p,call_user_func($b.'stop'));`);
    check('nor says that they are back when they are not', gone[0] === 'check' && !/put back as it was/.test(gone[1]) && /not in its place/.test(gone[1]), JSON.stringify(gone));
    rm('opb-taken');
  });

  await attempt('B14 as it was', async () => {
    write('uploads/opb/secret.txt', 'x');
    write('uploads/opb/thing', 'x');
    plugin('opb-perm', '');
    write('plugins/opb-perm/keys.php', '<?php');
    mkdirSync(`${content}/plugins/opb-perm/tmp`);
    mkdirSync(`${content}/uploads/opb/empty`);
    chmod('uploads/opb/secret.txt', 0o600);
    chmod('plugins/opb-perm/keys.php', 0o600);
    await what("'plugins','uploads'");
    const one = backup();
    write('plugins/opb-perm/lib/x.php', '<?php');
    chmod('plugins/opb-perm/lib', 0o555);
    rm('uploads/opb/secret.txt', 'uploads/opb/empty');
    const back = run(one[1], "'plugins','uploads'");
    check('files closed to others stay closed', !back[1].error && mode('uploads/opb/secret.txt') === '600' && mode('plugins/opb-perm/keys.php') === '600' && mode('plugins/opb-perm/opb-perm.php') === '644', [mode('uploads/opb/secret.txt'), mode('plugins/opb-perm/keys.php')]);
    check('empty folders come back', existsSync(`${content}/plugins/opb-perm/tmp`) && existsSync(`${content}/uploads/opb/empty`));
    check('a closed folder of before is deleted too', clean(), room());
    rm('uploads/opb/thing');
    write('uploads/opb/thing/new.txt', 'y');
    const folder = run(one[1], "'uploads'");
    check('a file that is now a folder: the reason is said', /is a file, and on the site it is now a folder[\s\S]*Nothing was changed/.test(folder[1].error) && read('uploads/opb/thing/new.txt') === 'y' && clean(), JSON.stringify(folder));
  });

  await attempt('C01 rows made again during the copy', async () => {
    await what("'database'");
    php(`set_transient('opb_hot','one',9999);for($i=0;$i<700;$i++)add_option('opb_fill_'.$i,'x','','no');$wpdb->query("CREATE TABLE {$p}opbs (id INT AUTO_INCREMENT PRIMARY KEY, k VARCHAR(40) UNIQUE, v INT)");$wpdb->query("INSERT INTO {$p}opbs (k,v) VALUES ".implode(',',array_map(function($i){return "('k$i',$i)";},range(1,700))));return 1;`);
    const made = php(`$n=array();add_filter('query',function($q)use(&$n,$p){global $wpdb;foreach(array($wpdb->options=>array("DELETE FROM $wpdb->options WHERE option_name='_transient_opb_hot'","INSERT INTO $wpdb->options (option_name,option_value,autoload) VALUES ('_transient_opb_hot','two','off')"),$p.'opbs'=>array("REPLACE INTO {$p}opbs (k,v) VALUES ('k7',8)")) as $t=>$do)if(0===strpos($q,"SHOW COLUMNS FROM \`$t\`")&&2===($n[$t]=1+($n[$t]??0))){${other}foreach($do as $x)mysqli_query($c,$x);}return $q;});
      call_user_func($b.'start_backup');${loop}return array($last,call_user_func($b.'backups')[0]['id']);`);
    const copies = (sql(made[1]).match(/'_transient_opb_hot'/g) ?? []).length;
    const back = run(made[1], "'database'");
    const now = php(`return array(get_transient('opb_hot'),$wpdb->get_var("SELECT GROUP_CONCAT(v) FROM {$p}opbs WHERE k='k7'"),$wpdb->get_var("SELECT COUNT(*) FROM {$p}opbs"));`);
    check('a value made again during the backup does not stop its restore', copies === 2 && !back[1].error && now.join() === 'two,8,700' && /2 rows/.test(back[2].message), JSON.stringify([copies, back, now]));
    php(`delete_transient('opb_hot');$wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE 'opb_fill%'");return 1;`);
  });

  await attempt('C02 media that are not there', async () => {
    rm('mail.txt');
    write('mu-plugins/opb-mail.php', "<?php add_filter('pre_wp_mail',function($n,$m){file_put_contents(WP_CONTENT_DIR.'/opb-mail.txt',$m['message'],FILE_APPEND);return true;},1,2);");
    write('uploads/opb/photo.jpg', 'the only photo');
    php(`foreach(call_user_func($b.'backups') as $x)call_user_func($b.'delete_backup',$x['id']);call_user_func($b.'settings')->update(array('keep'=>2,'tell'=>'failed','email'=>'me@example.test','what'=>array('database','uploads')));return 1;`);
    const good = backup();
    const night = () => php(`sleep(1);call_user_func($b.'start_backup','auto');${loop}$x=call_user_func($b.'backups')[0];return array($x['what'],call_user_func($b.'last')['backup']['ok'],call_user_func($b.'last')['backup']['message'],count(call_user_func($b.'problems')));`);
    const nights = [];
    chmod('uploads', 0o000);
    try {
      nights.push(night(), night(), night());
    } finally {
      chmod('uploads', 0o755);
    }
    renameSync(`${content}/uploads`, `${content}/opb-away`);
    try {
      nights.push(night(), night());
    } finally {
      rmSync(`${content}/uploads`, { recursive: true, force: true });
      renameSync(`${content}/opb-away`, `${content}/uploads`);
    }
    const kept = php(`return array_column(call_user_func($b.'backups'),'id');`);
    check('a backup without the media does not pass for a whole one', nights.every((n) => n[0].join() === 'database' && n[1] === false && n[2].includes('uploads') && n[3] > 0), JSON.stringify(nights));
    check('it is written to who asked', /without/.test(read('opb-mail.txt') ?? ''), read('opb-mail.txt'));
    check('and the last good one stays', kept.includes(good[1]), JSON.stringify([good, kept]));
    check('with the media back, all is well', backup()[0] === '' && php(`return array(call_user_func($b.'last')['backup']['ok'],call_user_func($b.'backups')[0]['what']);`).flat().join() === 'true,database,uploads');
    rm('opb-mail.txt', 'mu-plugins/opb-mail.php');
    php(`call_user_func($b.'settings')->update(array('keep'=>100,'tell'=>'never'));return 1;`);
  });

  await attempt('C03 a large table without a key', async () => {
    const rows = php(`$wpdb->query("CREATE TABLE {$p}opblog (n INT, t LONGTEXT, KEY n (n))");$wpdb->query("INSERT INTO {$p}opblog VALUES ".implode(',',array_map(function($i){return "($i,REPEAT('x',1000000))";},range(0,79))));$wpdb->query("ANALYZE TABLE {$p}opblog");$size=(int)$wpdb->get_row("SHOW TABLE STATUS LIKE '{$p}opblog'")->Data_length;
      $seen=array();$hit=0;$put=function($x)use(&$seen,&$hit,$p){if(preg_match('/^INSERT/',$x)){preg_match_all("/\\('?(\\d+)'?,'x/",$x,$m);foreach($m[1] as $n)$seen[$n]=1;if(!$hit){$hit=1;${other}mysqli_query($c,"DELETE FROM {$p}opblog WHERE n<8");}}};
      $at=array('tables'=>array("{$p}opblog"),'table'=>0,'last'=>null,'offset'=>0);while(!$at['table'])$at=call_user_func($b.'dump_rows',$at,$put);$left=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}opblog");$lost=0;for($i=8;$i<80;$i++)$lost+=empty($seen[$i]);
      $said=null;if(isset($at['count'])||array_key_exists('count',$at)){$hit=0;$at=array('tables'=>array("{$p}opblog"),'table'=>0,'last'=>null,'offset'=>0,'pieces'=>0,'count'=>99);$at=array('offset'=>72)+$at;$said=call_user_func($b.'dump_rows',$at,function(){})['moved']??null;}$wpdb->query("DROP TABLE {$p}opblog");return array($size,$left,$lost,$said);`);
    check('rows that nobody touched are all there', rows[0] > 64 * 1048576 && rows[1] === 72 && rows[2] === 0, JSON.stringify(rows));
    check('and where it can only be read in pieces, a change is noticed', rows[3]?.length === 1, JSON.stringify(rows));
  });

  await attempt('C04 many files that could not be read', async () => {
    plugin('opb-u', '');
    const names = Array.from({ length: 30 }, (_, i) => `plugins/opb-u/data/${i}.dat`);
    names.forEach((n) => (write(n, 'of the customer'), chmod(n, 0o000)));
    await what("'plugins'");
    const one = backup();
    names.forEach((n) => chmod(n, 0o644));
    const back = run(one[1], "'plugins'");
    check('what could not be read that day stays, however many they are', !back[1].error && names.every((n) => read(n) === 'of the customer'), names.filter((n) => read(n) === null).length);
  });

  await attempt('C05 links and wide rows', async () => {
    // A name of another database in a link, as SHOW CREATE TABLE writes it.
    const link = php(`return array_map(function($x){return preg_match(constant('OpenPlug\\Backup\\LINK'),$x);},array(', CONSTRAINT \`a\` FOREIGN KEY (\`c\`) REFERENCES \`crm\`.\`t\` (\`id\`)',', CONSTRAINT \`a\` FOREIGN KEY (\`c\`) REFERENCES \`t\` (\`id\`) ON DELETE CASCADE'));`);
    check('links to a table of another database are seen', link.join() === '1,1', link);
    await what("'database'");
    php(`$wpdb->query("CREATE TABLE {$p}opbr (id INT PRIMARY KEY, a LONGBLOB, b LONGBLOB, c LONGBLOB)");$wpdb->query("INSERT INTO {$p}opbr VALUES (1,REPEAT(x'ff',1040000),REPEAT(x'fe',1040000),REPEAT(x'fd',1040000)),(2,'','x',NULL)");return 1;`);
    const sum = () => php(`return $wpdb->get_row("CHECKSUM TABLE {$p}opbr",ARRAY_N)[1];`);
    const was = sum();
    const one = backup();
    const longest = sql(one[1]).split('\n').reduce((m, l) => Math.max(m, l.length), 0);
    php(`$wpdb->query("DELETE FROM {$p}opbr");return 1;`);
    const back = run(one[1], "'database'");
    check('a row with many long values fits in a small database', longest < 2.5e6 && !back[1].error && sum() === was, [longest, was, JSON.stringify(back)]);
  });

  await attempt('C06 tables of a neighbour', async () => {
    await what("'database'");
    php(`foreach(array('users','usermeta','options','posts') as $t)$wpdb->query("CREATE TABLE {$p}w$t (id INT PRIMARY KEY)");$wpdb->query("CREATE TABLE {$p}wc_opb (id INT PRIMARY KEY)");return 1;`);
    const one = backup();
    const apart = php(`return call_user_func($b.'backups')[0]['apart']??null;`);
    php(`foreach(array('wusers','wusermeta','woptions','wposts','wc_opb') as $t)$wpdb->query("DROP TABLE {$p}$t");return 1;`);
    check('our tables are not taken for those of a neighbour', sql(one[1]).includes('wc_opb') && !sql(one[1]).includes('wusermeta'));
    check('and those left out are listed', apart?.filter((t) => /w(users|usermeta|options|posts)$/.test(t)).length === 4 && !apart.some((t) => t.includes('wc_opb')), apart);
  });

  await attempt('C07 what comes by default', async () => {
    const saved = php(`$o=base64_encode(serialize(get_option('openplug_backup')));delete_option('openplug_backup');return $o;`);
    check('libraries of plugins are in a backup', php(`$s=call_user_func($b.'skip_pattern',(array)call_user_func($b.'settings')->get('skip'));return array_map(function($n)use($b,$s){return (bool)call_user_func($b.'is_left_out',$n,$s);},array('/plugins/opb-n/node_modules/lib/lib.js','/plugins/opb-n/.git/config'));`).join() === 'false,true');
    php(`update_option('openplug_backup',unserialize(base64_decode('${saved}')));return 1;`);
  });

  await attempt('C08 closed to other accounts', async () => {
    await what("'database'");
    const folder = php(`return basename(call_user_func($b.'folder'));`);
    chmod(folder, 0o755);
    backup();
    check('the folder of the backups is closed to other accounts', mode(folder) === '700', mode(folder));
  });

  await attempt('C09 statements that are not ours', async () => {
    await what("'database'");
    php(`$wpdb->query("CREATE TABLE {$p}opblive (id INT PRIMARY KEY)");return 1;`);
    const one = backup();
    const bad = ['DROP TABLE IF EXISTS `%pjunk`, `%popblive`;', 'INSERT INTO `%popblive` SELECT 7;', 'CREATE TABLE `%popbmore` LIKE `%popblive`;'].map((line) =>
      php(`$f=call_user_func($b.'folder')."/${one[1]}/database.sql.gz";is_file("$f.keep")||copy($f,"$f.keep");$s=implode('',gzfile("$f.keep"));$s=str_replace('-- End',str_replace('%p',$p,'${line}')."\\n-- End",$s);file_put_contents($f,gzencode($s));clearstatcache();$m=json_decode(file_get_contents(dirname($f).'/manifest.json'),true);unset($m['sums'],$m['sql']);$m['parts']['database.sql.gz']=filesize($f);file_put_contents(dirname($f).'/manifest.json',json_encode($m));${restore(one[1], "'database'")}${loop}return array($last['error']??'',$wpdb->get_var("SHOW TABLES LIKE '{$p}opblive'"),(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}opblive"));`));
    check('a backup changed by hand touches no table of the site', bad.every((b) => /is not what a backup says/.test(b[0]) && b[1] && b[2] === 0) && clean(), JSON.stringify(bad));
  });

  await attempt('C10 a backup of others', async () => {
    const seen = php(`$l=call_user_func($b.'backups');$o=$l[0];$o['url']='https://other.example';$o['what']=array('database','uploads','plugins','themes','others');$m=$o;$m['url']=get_option('home');return array(null===call_user_func($b.'newest_whole',array($o)),null!==call_user_func($b.'newest_whole',array($m)));`);
    check('a backup of another site does not make this one safe', seen.join() === 'true,true', seen);
    // Two backups of the same second: the later one is the newer.
    const [one, two] = [backup(), await wait(1100).then(() => backup())];
    const order = php(`foreach(array('${one[1]}','${two[1]}') as $id){$f=call_user_func($b.'folder')."/$id/manifest.json";$m=json_decode(file_get_contents($f),true);$m['created']=1700000000;file_put_contents($f,json_encode($m));}$l=array_column(call_user_func($b.'backups'),'id');return array_search('${two[1]}',$l)<array_search('${one[1]}',$l);`);
    check('of two backups of the same second the later is the newer', order === true);
  });

  await attempt('C11 a network', async () => {
    const config = `${path}/wp-config.php`;
    const was = readFileSync(config, 'utf8');
    const host = new URL(url).host;
    try {
      const made = php(`require_once ABSPATH.'wp-admin/includes/network.php';require_once ABSPATH.'wp-admin/includes/upgrade.php';foreach($wpdb->tables('ms_global') as $t=>$n)$wpdb->$t=$n;install_network();$r=populate_network(1,'${host}','admin@example.test','Net','/',false);return is_wp_error($r)?$r->get_error_message():$r;`);
      for (const [k, v] of Object.entries({ MULTISITE: 'true', SUBDOMAIN_INSTALL: 'false', DOMAIN_CURRENT_SITE: `'${host}'`, PATH_CURRENT_SITE: "'/'", SITE_ID_CURRENT_SITE: '1', BLOG_ID_CURRENT_SITE: '1' })) wp('config', 'set', k, v, '--raw');
      wp('site', 'create', '--slug=opbtwo', '--title=Two', '--email=two@example.test');
      const two = `--url=${url}/opbtwo`;
      const on = (code) => JSON.parse(wp('eval', `$b='\\OpenPlug\\Backup'.chr(92);echo '@@'.json_encode((function()use($b){${code}})());`, two).split('@@')[1]);
      wp('plugin', 'activate', 'openplug-backup', two);
      php(`call_user_func($b.'start_backup');return 1;`);
      const before = state();
      const steps = on(`$r=call_user_func($b.'start_backup');return array(is_wp_error($r)?$r->get_error_code():$r,call_user_func($b.'stop'),call_user_func($b.'step')['done']);`);
      wp('plugin', 'deactivate', 'openplug-backup', two);
      check('a sub-site does not touch the work of the network', made === true && before && state() === before && steps[0] === 'site', JSON.stringify([made, before, steps, state()]));
      // The whole of it goes on from the main site.
      const end = php(`${loop}return array($last,call_user_func($b.'backups')[0]['id']);`);
      const back = run(end[1], "'database','plugins'");
      check('a network is restored', !end[0].error && !back[1].error && back[2].ok && clean(), JSON.stringify([end, back]));
    } finally {
      writeFileSync(config, was);
      php(`foreach($wpdb->get_col("SHOW TABLES LIKE '{$p}2\\_%'") as $t)$wpdb->query("DROP TABLE $t");foreach(array('blogs','blogmeta','site','sitemeta','signups','registration_log') as $t)$wpdb->query("DROP TABLE IF EXISTS $p$t");return 1;`);
    }
  });

  // The restored plugin needs a file that only that day was there: the site does not open, the command line does.
  const lost = async (needs = true) => {
    write('opb-lib.log', '');
    plugin('opb-need', needs ? "if(!is_file(WP_CONTENT_DIR.'/opb-lib.log')&&!defined('WP_CLI'))throw new Error('opb-need');// that day" : '// that day');
    activate('opb-need');
    mark('that day');
    await what("'database','plugins'");
    const id = backup()[1];
    rm('opb-lib.log');
    plugin('opb-need', '// today');
    mark('today');
    await wait();
    return id;
  };
  const day = () => `${read('plugins/opb-need/opb-need.php').includes('today') ? 'today' : 'that day'}/${marked()}`;
  const deaf = "add_filter('pre_http_request',function(){return new WP_Error('http_request_failed','timed out');});";

  await attempt('C01 one lost answer', async () => {
    const id = await lost();
    const seen = [];
    for (const accident of ["return new WP_Error('http_request_failed','timed out');", kill]) {
      const first = dies(`$n=0;add_filter('pre_http_request',function($r)use(&$n){if(1===++$n){${accident}}return $r;});${restore(id, "'database','plugins'")}${loop}return 1;`);
      await wait();
      const status = await settle();
      php(`${loop}return 1;`);
      seen.push([first, status, last().ok, day(), clean()].join());
    }
    check('one lost answer before the exchange does not turn the check off', seen.join('|') === ',200,false,today/today,true|SIGKILL,200,false,today/today,true', JSON.stringify([seen, last()]));
    // The site cannot be asked before, and after it says that it does not work.
    const late = php(`add_filter('pre_http_request',function($r){return 'ask'===call_user_func('\\OpenPlug\\Backup\\job')['phase']?new WP_Error('http_request_failed','timed out'):$r;});${restore(id, "'database','plugins'")}${loop}return $last;`);
    await wait();
    check('an error after the exchange is bad news also where nothing was known', /\(500\)[\s\S]*put back as it was/.test(late.error) && (await get('/')) === 200 && day() === 'today/today' && clean(), JSON.stringify(late));
    // After the exchange, a good site loses an answer too.
    const good = await lost(false);
    const kept = php(`$n=0;add_filter('pre_http_request',function($r)use(&$n){return 'check'===call_user_func('\\OpenPlug\\Backup\\job')['phase']&&!$n++?new WP_Error('http_request_failed','timed out'):$r;});${restore(good, "'database','plugins'")}${loop}return array($n,$last);`);
    check('nor does one after it undo a good restore', kept[0] > 1 && !kept[1].error && last().ok && last().message === '' && day() === 'that day/that day' && clean(), JSON.stringify([kept, last()]));
  });

  await attempt('C02 nothing could be checked', async () => {
    const id = await lost();
    const old = () => php(`return count($wpdb->get_col("SHOW TABLES LIKE 'openplug%\\\\_old\\\\_%'"));`);
    const done = php(`${deaf}${restore(id, "'database','plugins'")}${loop}return array($last,call_user_func($b.'job')['token']);`);
    await wait();
    const doors = [await get('/'), await dashboard().catch(() => 0), await get('/')];
    check('what was there before stays', !done[0].done && state() === 'wait' && doors[0] === 500 && doors[2] === 500 && old() > 0 && room().length === 1, JSON.stringify([done, state(), doors, old()]));
    const page = JSON.parse((await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: done[1] })).text);
    const stranger = (await new Browser().post('/wp-admin/admin-ajax.php', { action: 'openplug_backup_step', _ajax_nonce: 'x' })).text;
    check('who restored reads what to do, also from a site that does not open', page.success === false && !page.data.done && /undo\.txt in the folder \/\S+\/wp-content\/(openplug-restore-\w+) /.exec(page.data.message)?.[1] === room()[0] && !stranger.includes('openplug-restore'), JSON.stringify([page, stranger]));
    write(`${room()[0]}/undo.txt`, '');
    const back = [await settle(), await get('/wp-login.php')];
    php(`${loop}return 1;`);
    check('an empty file is enough to go back', back.join() === '200,200' && !last().ok && /undo\.txt[\s\S]*put back as it was/.test(last().message) && day() === 'today/today' && clean(), JSON.stringify([back, last(), day()]));

    // The database alone has no list of moves.
    php(`${deaf}${restore(id, "'database'")}${loop}return 1;`);
    const half = [state(), marked()];
    write(`${room()[0]}/undo.txt`, '');
    php(`${loop}return 1;`);
    check('and for the database alone', half.join() === 'wait,that day' && marked() === 'today' && clean(), JSON.stringify([half, last()]));

    // The site works. Neither a visit, nor who cannot make backups, nor turning the plugin off closes the way back.
    const good = await lost(false);
    php(`${deaf}${restore(good, "'database','plugins'")}${loop}return 1;`);
    php(`wp_insert_user(array('user_login'=>'opbeditor','user_pass'=>'opbeditor','role'=>'editor'));$o=get_option('openplug_backup');$o['tell']='failed';update_option('openplug_backup',$o);return 1;`);
    const editor = new Browser();
    await editor.post('/wp-login.php', { log: 'opbeditor', pwd: 'opbeditor', testcookie: '1' });
    const seen = [await get('/'), (await editor.open('/wp-admin/index.php')).status, (await editor.open('/wp-admin/index.php')).text.includes('id="wpfooter"')];
    wp('plugin', 'deactivate', 'openplug-backup');
    const left = [existsSync(`${content}/${rescue()[0]}`), jobfile()?.phase];
    wp('plugin', 'activate', 'openplug-backup');
    const planned = php(`touch(call_user_func($b.'state_file','job'),time()-3*DAY_IN_SECONDS);$n=0;add_filter('pre_wp_mail',function()use(&$n){++$n;return true;});for($i=0;$i<2;$i++)do_action('openplug_backup_start');return array($n,call_user_func($b.'last')['backup']['message'],(bool)wp_next_scheduled('openplug_backup_start'));`);
    check('a visit, somebody else or a planned backup do not close the way back', seen.join() === '200,200,true' && left.join() === 'true,wait' && state() === 'wait' && old() > 0, JSON.stringify([seen, left, state(), old()]));
    check('a planned backup that has to wait is said once, and tried again', planned[0] === 1 && /administrator opens the dashboard/.test(planned[1]) && planned[2], JSON.stringify(planned));
    await dashboard(PAGE);
    php(`${loop}wp_delete_user(get_user_by('login','opbeditor')->ID);$l=get_option('openplug_backup_last');unset($l['backup']);update_option('openplug_backup_last',$l);wp_clear_scheduled_hook('openplug_backup_start');return 1;`);
    check('an administrator does', last().ok && day() === 'that day/that day' && clean(), JSON.stringify(last()));
  });

  await attempt('C03 the job cannot be read', async () => {
    plugin('opb-base', '');
    activate('opb-base');
    await what("'database','plugins'");
    const id = backup()[1];
    const folder = php(`return basename(call_user_func($b.'folder'));`);
    const seen = [];
    for (const accident of ['closed', 'away', 'empty']) {
      plugin('opb-base', 'function opb_new(){}');
      plugin('opb-zaddon', 'opb_new();');
      activate('opb-zaddon');
      await wait();
      const dead = dies(`${restore(id, "'database','plugins'")}${between(kill)}${loop}return 1;`);
      const file = readdirSync(`${content}/${folder}`).find((n) => /^job-.*json$/.test(n));
      const job = read(`${folder}/${file}`);
      if (accident === 'closed') chmod(folder, 0o000);
      if (accident === 'away') renameSync(`${content}/${folder}`, `${content}/opb-away`), mkdirSync(`${content}/${folder}`);
      if (accident === 'empty') write(`${folder}/${file}`, '');
      await wait();
      const visits = [await get('/'), await get('/'), await get('/wp-login.php')];
      const there = rescue().length;
      if (accident === 'closed') chmod(folder, 0o700);
      if (accident === 'away') rmSync(`${content}/${folder}`, { recursive: true }), renameSync(`${content}/opb-away`, `${content}/${folder}`);
      if (accident === 'empty') write(`${folder}/${file}`, job);
      const status = await settle();
      php(`${loop}return 1;`);
      seen.push([accident, dead, visits.join(), there, status, last().ok, clean()].join());
    }
    // Closed, it waits. Lost or empty, the second copy of the notes is enough: with the backups it finishes, without them it goes back.
    check('the file that repairs the site waits until the job can be read, or goes on from its copy', seen.join('|') === 'closed,SIGKILL,503,503,503,1,200,true,true|away,SIGKILL,503,200,200,0,200,false,true|empty,SIGKILL,503,200,200,0,200,true,true', seen);
    // With nothing left to do, a forgotten one goes away and the site is open.
    write('mu-plugins/000-openplug-restore.php', `<?php require_once WP_CONTENT_DIR.'/plugins/openplug-backup/openplug-backup.php';\\OpenPlug\\Backup\\rescue();`);
    check('and goes away when nothing is left', (await get('/')) === 200 && !rescue().length);
  });

  await attempt('C04 a site that needs its drop-in', async () => {
    const dropin = (v) => `<?php function opb_cache(){return '${v}';} require_once ABSPATH.WPINC.'/cache.php';`;
    php(`$o=get_option('openplug_backup');$o['skip']=array_values(array_diff($o['skip'],array('object-cache.php')));update_option('openplug_backup',$o);return 1;`);
    const seen = [];
    try {
      for (const groups of ["'plugins'", "'database','plugins','others'"]) {
        write('object-cache.php', dropin('that day'));
        write('mu-plugins/opb-host.php', "<?php add_action('init',function(){opb_cache();});");
        plugin('opb-a', '// that day');
        await what("'database','plugins','others'");
        const id = backup()[1];
        write('object-cache.php', dropin('today'));
        plugin('opb-a', '// today');
        await wait();
        const said = run(id, groups);
        await wait();
        seen.push([said[1].error ?? '', said[2].message, read('plugins/opb-a/opb-a.php').slice(-8), read('object-cache.php').match(/that day|today/)[0], await get('/'), clean()].join());
      }
      check('it is checked with it, and restored', seen.join('|') === ',,that day,today,200,true|,,that day,that day,200,true', seen);
      // The same, with a plugin that does not work: it goes back, drop-in too.
      const id = await lost();
      write('object-cache.php', dropin('today'));
      const said = run(id, "'database','plugins'");
      await wait();
      check('one that does not work goes back all the same', /put back as it was/.test(said[1].error) && day() === 'today/today' && read('object-cache.php').includes('today') && (await get('/')) === 200 && clean(), JSON.stringify(said));
      // Where the server can't write the file that repairs, the drop-ins stay: who goes on needs the site.
      const two = backup()[1];
      plugin('opb-need', '// later');
      chmod('mu-plugins', 0o555);
      const risk = php(`$gone=0;add_filter('query',function($q)use(&$gone){if(!is_file(WP_CONTENT_DIR.'/object-cache.php'))$gone=1;return $q;});$s=call_user_func($b.'start_restore','${two}',array('database','plugins'),false,true);${loop}return array($s,$last,$gone);`);
      check('without the file that repairs, they stay in their place', risk[0] === true && !risk[1].error && risk[2] === 0 && day() === 'today/today', JSON.stringify([risk, day()]));
    } finally {
      chmod('mu-plugins', 0o755);
      rm('object-cache.php');
    }
  });

  await attempt('C05 a table that is a view today', async () => {
    php(`$wpdb->query("CREATE TABLE {$p}opbv (id INT PRIMARY KEY, v VARCHAR(9))");$wpdb->query("INSERT INTO {$p}opbv VALUES (1,'that day')");$wpdb->query("CREATE TABLE {$p}opbp (id INT PRIMARY KEY)");$wpdb->query("CREATE TABLE {$p}opbc (id INT PRIMARY KEY, pid INT, CONSTRAINT opbfk FOREIGN KEY (pid) REFERENCES {$p}opbp (id))");return 1;`);
    await what("'database'");
    const id = backup()[1];
    const view = `$wpdb->query("DROP TABLE {$p}opbv");$wpdb->query("CREATE VIEW {$p}opbv AS SELECT 1 id, 'today' v");`;
    const look = `return array($wpdb->get_var("SELECT v FROM {$p}opbv"),false!==strpos($wpdb->get_row("SHOW CREATE TABLE {$p}opbc",ARRAY_N)[1],'FOREIGN KEY'));`;
    php(`${view}return 1;`);
    const said = run(id, "'database'");
    check('the view goes away, and the links between tables are there', !said[1].error && said[2].message === '' && php(look).join() === 'that day,true' && clean(), JSON.stringify([said, php(look)]));
    // One that really can't be deleted is named, and the rest is done.
    php(`${view}return 1;`);
    const stays = php(`add_filter('query',function($q){global $wpdb;static $n=0;if(preg_match('/SHOW TABLES LIKE .*old/',$q)&&'clean'===(call_user_func('\\OpenPlug\\Backup\\job')['phase']??'')&&4===++$n)mysqli_query($wpdb->dbh,'CREATE TABLE '.call_user_func('\\OpenPlug\\Backup\\temporary','old').'9 (id INT)');return $q;});${restore(id, "'database'")}${loop}return $last;`);
    check('one that stays is named, and the links are there all the same', !stays.error && /could not be deleted: openplug_\w+_old_9\./.test(last().message) && php(look).join() === 'that day,true', JSON.stringify([stays, last()]));
  });

  await attempt('C06 the connection drops while it goes back', async () => {
    const id = await lost();
    const file = `${content}/opb-drop.php`;
    writeFileSync(file, `<?php
namespace OpenPlug\\Backup;
function mysqli_query($c,$q){ static $n=0; if(0===strpos($q,'DROP TABLE')&&'undo'===(job()['phase']??'')&&!$n++)\\mysqli_query($c,'KILL CONNECTION_ID()'); return \\mysqli_query($c,$q); }`);
    wp(`--require=${file}`, 'eval', `$b='\\OpenPlug\\Backup'.chr(92);wp_set_current_user(1);${restore(id, "'database','plugins'")}${loop}`);
    rm('opb-drop.php');
    check('no copy of the tables is left', !last().ok && day() === 'today/today' && clean(), JSON.stringify([last(), php(`return $wpdb->get_col("SHOW TABLES LIKE 'openplug\\\\_%'");`)]));
    // One left by an earlier version goes away with the next backup.
    php(`$wpdb->query('CREATE TABLE '.call_user_func($b.'temporary','new').'0 (id INT)');return 1;`);
    const before = clean();
    backup();
    check('one that was left goes away with the next backup', !before && clean());
  });

  await attempt('C07 names that are hard to write', async () => {
    php(`$wpdb->query("CREATE TABLE {$p}opbn (\`i\`\`d\` INT PRIMARY KEY, \`openplug 0\` INT, \`k\`\`\` CHAR(3), UNIQUE KEY u (\`k\`\`\`))");$wpdb->query("INSERT INTO {$p}opbn VALUES (1,5,'a'),(2,6,'b')");$wpdb->query("CREATE TABLE \`{$p}opb\`\`x\` (id INT)");return 1;`);
    await what("'database'");
    const id = backup();
    // The row of the visitor who made it again during the backup, with another number.
    php(`$f=call_user_func($b.'folder').'/${id[1]}/database.sql.gz';$s=str_replace('-- End',"INSERT INTO \`{$p}opbn\` (\`i\`\`d\`, \`openplug 0\`, \`k\`\`\`) VALUES (3,7,'b');\\n-- End",implode('',gzfile($f)));file_put_contents($f,gzencode($s));clearstatcache();$m=json_decode(file_get_contents(dirname($f).'/manifest.json'),true);unset($m['sums'],$m['sql']);$m['parts']['database.sql.gz']=filesize($f);file_put_contents(dirname($f).'/manifest.json',json_encode($m));$wpdb->query("DELETE FROM {$p}opbn");return 1;`);
    const said = run(id[1], "'database'");
    const rows = php(`$r=array($wpdb->get_results("SELECT * FROM {$p}opbn",ARRAY_N),call_user_func($b.'backup','${id[1]}')['apart'],count($wpdb->get_col("SHOW TABLES LIKE '%opb\`x'")));$wpdb->query("DROP TABLE \`{$p}opb\`\`x\`");return $r;`);
    check('a backtick in the name of a column comes back, in that of a table is said', !id[0] && !said[1].error && JSON.stringify(rows[0]) === '[["1","5","a"],["3","7","b"]]' && rows[1].some((t) => t.endsWith('opb`x')) && rows[2] === 1, JSON.stringify([id, said, rows]));
  });
}
