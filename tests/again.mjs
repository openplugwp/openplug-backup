// The faults of the fourth review: what counts as a site that works, what runs while it is closed, one plugin alone.
import { chmodSync, cpSync, existsSync, readdirSync, utimesSync } from 'node:fs';
import { homedir } from 'node:os';
import { spawn } from 'node:child_process';
import { Browser, check, path, wp } from './lib.mjs';
import { attempt, backup, clean, content, dies, get, kill, last, loop, php, plugin, read, restore, rm, wait, what, write } from './accidents.mjs';

const phase = () => php(`$j=call_user_func($b.'job');return $j?$j['phase']:null;`);
const until = `for($i=0;$i<90&&($j=call_user_func($b.'job'))&&'wait'!==$j['phase'];$i++)$last=call_user_func($b.'step');`;
const answer = (keep) => php(`call_user_func($b.'answer_restore',${keep});${loop}return 1;`);
const one = (id, item) => `$r=call_user_func($b.'restore_one','${id}','plugin:${item}/${item}.php');return is_wp_error($r)?array('error'=>$r->get_error_message()):$r;`;
const undo = (item) => php(`$r=call_user_func($b.'undo_update',call_user_func($b.'update_id','plugin','${item}/${item}.php'));return is_wp_error($r)?array('error'=>$r->get_error_message()):$r;`);
const rooms = () => readdirSync(content).filter((n) => n.startsWith('openplug-one-'));
const on = (...names) => names.forEach((n) => wp('plugin', 'activate', n));

export async function again() {
  const skip = ['*.log', ...['plugins', 'uploads', 'themes'].flatMap((d) => readdirSync(`${content}/${d}`).map((n) => `${d}/${n}`)), ...readdirSync(content).filter((n) => !['plugins', 'uploads', 'themes', 'mu-plugins'].includes(n)), 'mu-plugins/openplug-test.php'];
  php(`call_user_func($b.'settings')->update(array('schedule'=>'off','tell'=>'never','keep'=>100,'folder'=>'','skip'=>json_decode('${JSON.stringify(skip)}',true)));return 1;`);

  await attempt('F1 the queue of WooCommerce waits', async () => {
    const real = `${homedir()}/Library/Caches/openplug-with/woocommerce/packages/action-scheduler`;
    plugin('opb-renew', "add_action('opb_charge',function($n){file_put_contents(WP_CONTENT_DIR.'/opb-charged.txt',$n.PHP_EOL,FILE_APPEND);});add_action('wp_ajax_opb_work',function(){file_put_contents(WP_CONTENT_DIR.'/opb-charged.txt','ajax'.PHP_EOL,FILE_APPEND);});");
    on('opb-renew');
    if (existsSync(real)) { cpSync(real, `${content}/plugins/opb-queue`, { recursive: true }); on('opb-queue/action-scheduler.php'); }
    else console.log('  (without WooCommerce at hand: only the switches are looked at)');
    await get('/');
    await what("'database'");
    const b = backup();
    const admin = new Browser();
    await admin.login();
    const now = (n) => existsSync(real) && php(`$id=as_schedule_single_action(time()-10,'opb_charge',array('${n}'));delete_option('action_scheduler_lock_async-request-runner');return $id;`);
    const command = (...a) => { try { return wp('action-scheduler', ...a); } catch (error) { return String(error.stderr ?? error); } };
    rm('opb-charged.txt');
    now('one');
    php(`return call_user_func($b.'start_restore','${b[1]}',array('database'),false,false,true);`);
    const ready = php(`return array(apply_filters('action_scheduler_allow_async_request_runner',true),apply_filters('action_scheduler_queue_runner_concurrent_batches',5),apply_filters('action_scheduler_maximum_execution_time_likely_to_be_exceeded',false),call_user_func($b.'waits_now'));`);
    check('F1 the switches are off', JSON.stringify(ready) === '[false,0,true,true]', JSON.stringify(ready));
    const page = await admin.open('/wp-admin/admin.php?page=openplug-backup');
    const ajax = await admin.open('/wp-admin/admin-ajax.php?action=opb_work');
    await wait(3000);
    const id = now('two');
    if (existsSync(real)) { command('run'); command('run', '--force'); command('action', 'run', String(id)); }
    check('F1 nobody is charged with the page open, nor from the command line', page.status === 200 && ajax.status === 503 && read('opb-charged.txt') === null, JSON.stringify([page.status, ajax.status, read('opb-charged.txt')]));
    php(`${loop}return 1;`);
    check('F1 the restore ends', last().ok && clean(), JSON.stringify(last()));
    if (existsSync(real)) {
      // One that was already at work on the command line when the site closes: it ends the action it is doing, and no other.
      plugin('opb-renew', "add_action('opb_charge',function($n){file_put_contents(WP_CONTENT_DIR.'/opb-charged.txt',$n.PHP_EOL,FILE_APPEND);sleep(3);});");
      rm('opb-charged.txt');
      php("as_unschedule_all_actions('opb_charge');for($i=1;$i<4;$i++)as_schedule_single_action(time()-10,'opb_charge',array('n'.$i));return 1;");
      const [bin, ...rest] = process.env.WP.split(' ');
      const busy = spawn(bin, [...rest, `--path=${path}`, 'action-scheduler', 'run', '--hooks=opb_charge'], { stdio: 'ignore' });
      const ended = new Promise((done) => busy.on('close', done));
      for (let i = 0; i < 100 && !read('opb-charged.txt'); i++) await wait(100);
      php(`return call_user_func($b.'start_restore','${b[1]}',array('database'),false,false,true);`);
      await ended;
      const states = php("return array(count(as_get_scheduled_actions(array('hook'=>'opb_charge','status'=>'pending'),'ids')),count(as_get_scheduled_actions(array('hook'=>'opb_charge','status'=>'failed'),'ids')));");
      check('F1 one already at work stops after its action, and the others stay to be done', read('opb-charged.txt') === 'n1\n' && states[0] === 2 && states[1] === 0, JSON.stringify([read('opb-charged.txt'), states]));
      php(`${loop}return 1;`);
      rm('opb-charged.txt');
      now('three'); command('run'); check('F1 then it works again', /three/.test(read('opb-charged.txt') ?? ''), read('opb-charged.txt')); }
    rm('opb-charged.txt');
  });

  await attempt('F2 files added by hand, and going back from an update', async () => {
    plugin('opb-theme', '/* Version: 1 */');
    on('opb-theme');
    php("call_user_func($b.'list_version',call_user_func($b.'copy_version','plugin','opb-theme/opb-theme.php'));return 1;");
    plugin('opb-theme', '/* Version: 2 */ // edited by the owner');
    write('plugins/opb-theme/landing.php', '<?php // by the owner');
    const old = Date.now() / 1000 - 10 * 86400;
    utimesSync(`${content}/plugins/opb-theme/landing.php`, old, old);
    let r = undo('opb-theme');
    check('F2 it goes back, and says that the other is kept', typeof r === 'string' && /kept for 30 days/.test(r) && read('plugins/opb-theme/opb-theme.php').includes('Version: 1'), JSON.stringify(r));
    r = undo('opb-theme');
    check('F2 and all comes back, edits and files', typeof r === 'string' && read('plugins/opb-theme/opb-theme.php').includes('edited by the owner') && read('plugins/opb-theme/landing.php')?.includes('by the owner'), JSON.stringify([r, read('plugins/opb-theme/landing.php')]));
    const zips = php("return array(count(glob(call_user_func($b.'folder').'/update-*.zip')),count(call_user_func($b.'kept_updates')));");
    check('F2 no copy is left that nobody knows of', zips[0] === zips[1], zips);
    // No room for that copy: nothing may change.
    r = php(`add_filter('query',function($q){return $q;});$f=call_user_func($b.'folder');chmod($f,0555);$r=call_user_func($b.'undo_update',call_user_func($b.'update_id','plugin','opb-theme/opb-theme.php'));chmod($f,0755);return is_wp_error($r)?$r->get_error_message():array($r);`);
    check('F2 without that copy nothing changes', typeof r === 'string' && read('plugins/opb-theme/landing.php') !== null && !rooms().length, JSON.stringify(r));
    // But from the rescue file, where the site does not open, the way back comes first. A file that PHP can't read stops the copy.
    chmodSync(`${content}/plugins/opb-theme/landing.php`, 0o000);
    r = php("$GLOBALS['openplug_rescue_only']=true;$r=call_user_func($b.'undo_update',call_user_func($b.'update_id','plugin','opb-theme/opb-theme.php'));return is_wp_error($r)?array($r->get_error_message()):$r;");
    check('F2 from the rescue file it goes back all the same, and says so', typeof r === 'string' && /could not be kept/.test(r) && read('plugins/opb-theme/opb-theme.php').includes('Version: 1') && !rooms().length, JSON.stringify(r));
  });

  await attempt('F3 one plugin alone, without the file that repairs', async () => {
    plugin('opa-form', "/* Version: 1 */ if('cli'!==PHP_SAPI) undefined_old();");
    on('opa-form');
    await what("'plugins'");
    const b = backup();
    plugin('opa-form', '/* Version: 2 */ // good');
    await wait();
    try {
      chmodSync(`${content}/mu-plugins`, 0o555);
      const r = php(one(b[1], 'opa-form'));
      check('F3 it does not begin', /mu-plugins/.test(r.error ?? '') && /Nothing was changed/.test(r.error) && read('plugins/opa-form/opa-form.php').includes('good') && !rooms().length && (await get('/')) === 200, JSON.stringify(r));
      // Also where the first page gives an error on purpose.
      write('plugins/opa-soon/opa-soon.php', "<?php\n/* Plugin Name: opa-soon */ add_action('template_redirect',function(){status_header(503);exit('<html>soon</html>');});");
      on('opa-soon');
      await wait();
      const soon = php(one(b[1], 'opa-form'));
      check('F3 nor on a site that is coming soon', (await get('/')) === 503 && /mu-plugins/.test(soon.error ?? ''), JSON.stringify(soon));
      wp('plugin', 'deactivate', 'opa-soon');
      // A site that is already broken can be repaired all the same.
      plugin('opa-form', "/* Version: 3 */ if('cli'!==PHP_SAPI) undefined_new();");
      await wait();
      php("$e=call_user_func($b.'copy_version','plugin','opa-form/opa-form.php');$z=new ZipArchive;$z->open(call_user_func($b.'folder').'/'.$e['zip']);$z->addFromString('opa-form/opa-form.php','<?php /* Plugin Name: opa-form */ /* Version: 2 */ // good');$z->close();$e['from']='2';call_user_func($b.'list_version',$e);return 1;");
      const back = undo('opa-form');
      await wait();
      check('F3 but a broken site can be repaired', typeof back === 'string' && (await get('/')) === 200 && !rooms().length, JSON.stringify(back));
    } finally {
      chmodSync(`${content}/mu-plugins`, 0o755);
      rm('plugins/opa-form', 'plugins/opa-soon');
    }
  });

  await attempt('F4 a file that disappears does not block the way back', async () => {
    plugin('opa-form', "/* Version: 1 */ if('cli'!==PHP_SAPI) undefined_old();");
    on('opa-form');
    await what("'plugins'");
    const b = backup();
    plugin('opa-form', "/* Version: 2 */ // good\ntouch(__DIR__.'/working.log');register_shutdown_function(function(){@unlink(__DIR__.'/working.log');});");
    write('plugins/opa-form/of-a-customer.txt', 'keep me');
    const later = Date.now() / 1000 + 120;
    utimesSync(`${content}/plugins/opa-form/of-a-customer.txt`, later, later);
    await wait();
    const r = php(one(b[1], 'opa-form'));
    await wait();
    check('F4 the good one is back', /taken away again/.test(r.error ?? '') && (await get('/')) === 200 && read('plugins/opa-form/opa-form.php').includes('good') && read('plugins/opa-form/of-a-customer.txt') === 'keep me' && !rooms().length, JSON.stringify([r, rooms()]));
    // The same, with PHP killed while the site is looked at.
    dies(`add_filter('pre_http_request',function($r){if(($g=glob(WP_CONTENT_DIR.'/openplug-one-*/note.json'))&&strpos(file_get_contents($g[0]),'"look"'))${kill}return $r;});${one(b[1], 'opa-form')}`);
    await wait();
    await get('/');
    await wait();
    check('F4 also when the server stops', (await get('/')) === 200 && read('plugins/opa-form/opa-form.php').includes('good') && read('plugins/opa-form/of-a-customer.txt') === 'keep me' && !rooms().length, JSON.stringify(rooms()));
    rm('plugins/opa-form');
  });

  for (const [name, code] of [['F5 a dashboard that stops halfway', "add_action('admin_notices',function(){undefined_in_dashboard();});"], ['F5b one that stops at its end', "add_action('admin_footer',function(){undefined_in_footer();});"]]) {
    await attempt(name, async () => {
      plugin('opb-dash', code);
      on('opb-dash');
      await what("'database','plugins'");
      const b = backup();
      plugin('opb-dash', '// good now');
      await wait();
      php(`${restore(b[1], "'database','plugins'")}${loop}return 1;`);
      await wait();
      check(`${name}: the site goes back`, last().ok === false && /dashboard/.test(last().message) && read('plugins/opb-dash/opb-dash.php').includes('good now') && clean(), JSON.stringify(last()));
    });
  }

  await attempt('F6 other sites in the same database', async () => {
    const r = php(`$core=array('options','posts','postmeta','comments','commentmeta','terms','term_taxonomy','term_relationships');
      $ask=function($more)use($b,$p,$core){$l=array();foreach(array_merge($core,array('users','usermeta','wc_orders')) as $t)$l[]=$p.$t;return array_values(array_map(function($t)use($p){return substr($t,strlen($p));},call_user_func($b.'foreign',array_merge($l,array_map(function($t)use($p){return $p.$t;},$more)))));};
      $of=function($x,$more=array())use($core){return array_map(function($t)use($x){return $x.$t;},array_merge($core,$more));};
      return array(count($ask($of('shop_',array('wc_orders')))),count($ask($of('2_',array('wc_orders')))),count($ask($of('b',array('users','usermeta','wc_orders')))),$ask($of('w',array('users','usermeta')))===$of('w',array('users','usermeta')),$ask(array('shop_options','shop_posts','shop_postmeta')),$ask(array('2_options','2_posts','2_users','2_usermeta')));`);
    check('F6 a neighbour that shares our users is of others, orders too', r[0] === 9, JSON.stringify(r));
    check('F6 a site of our network is ours', r[1] === 0, r[1]);
    check('F6 without underscore, what both have is of others', r[2] === 11, r[2]);
    check('F6 but not our tables that look like theirs', r[3] === true, r[3]);
    check('F6 three tables of a plugin are not a WordPress', r[4].length === 0, JSON.stringify(r[4]));
    // A whole turn: the neighbour does not go back in time with us.
    php(`foreach(array('options','posts','postmeta','comments','commentmeta','terms','term_taxonomy','term_relationships') as $t)$wpdb->query("CREATE TABLE {$p}opb_$t LIKE {$p}$t");$wpdb->query("CREATE TABLE {$p}opb_wc_orders (id INT PRIMARY KEY)");return 1;`);
    await what("'database'");
    const b = backup();
    php(`$wpdb->query("INSERT INTO {$p}opb_wc_orders VALUES (7)");${restore(b[1], "'database'")}${loop}return 1;`);
    check('F6 its new order stays', last().ok && php('return $wpdb->get_var("SELECT id FROM {$p}opb_wc_orders");') === '7', JSON.stringify(last()));
  });

  await attempt('F7 pages that are not there any more', async () => {
    plugin('opb-lost', "add_action('template_redirect',function(){if(is_singular()){global $wp_query;$wp_query->set_404();status_header(404);}});");
    on('opb-lost');
    await what("'database','plugins'");
    const b = backup();
    plugin('opb-lost', '// good');
    await wait();
    php(`call_user_func($b.'start_restore','${b[1]}',array('database','plugins'),true);${until}return 1;`);
    check('F7 somebody is asked', phase() === 'wait' && php("$j=call_user_func($b.'job');return count(call_user_func($b.'broken_pages',$j));") > 0, phase());
    answer('false');
    await wait();
    check('F7 and can go back', read('plugins/opb-lost/opb-lost.php').includes('good') && clean(), JSON.stringify(last()));
    const r = php(`return array(call_user_func($b.'broken_pages',array('asked'=>array('page'=>401),'around'=>array('a'=>401,'b'=>404))),call_user_func($b.'broken_pages',array('asked'=>array('page'=>200),'around'=>array('a'=>200,'b'=>503,'c'=>null,'d'=>403))));`);
    check('F7 a site behind a password is not broken', JSON.stringify(r) === '[["b"],["d"]]', JSON.stringify(r));
  });

  for (const keep of [true, false]) {
    await attempt(`F8 a new order with its lines while it waits, then ${keep ? 'keep' : 'go back'}`, async () => {
      plugin('opb-shop', "add_action('template_redirect',function(){if(is_page())undefined_shop();});");
      on('opb-shop');
      php(`$wpdb->query("CREATE TABLE {$p}opbpar (id INT PRIMARY KEY AUTO_INCREMENT) ENGINE=InnoDB");wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'P'));return 1;`);
      await what("'database','plugins'");
      const b = backup();
      plugin('opb-shop', '// good');
      php('$wpdb->query("CREATE TABLE {$p}opbkid (id INT PRIMARY KEY AUTO_INCREMENT, par INT, CONSTRAINT opbkfk FOREIGN KEY (par) REFERENCES {$p}opbpar (id)) ENGINE=InnoDB");return 1;');
      await wait();
      php(`call_user_func($b.'start_restore','${b[1]}',array('database','plugins'),true);${until}return 1;`);
      const line = `$wpdb->suppress_errors();$wpdb->query("INSERT INTO {$p}opbpar () VALUES ()");$n=$wpdb->insert_id;return array($wpdb->query("INSERT INTO {$p}opbkid (par) VALUES ($n)"),$wpdb->last_error,$wpdb->query("INSERT INTO {$p}opbkid (par) VALUES (999)"));`;
      const was = phase();
      let r = php(line);
      check('F8 it is written whole, and a wrong one is refused', was === 'wait' && r[0] === 1 && r[2] === false, JSON.stringify([was, r]));
      // Going back, somebody reads that table for a while, right after the others have their names again.
      if (!keep) php(`$n=0;$c=null;add_filter('query',function($q)use(&$n,&$c,$p){if(strpos($q,'CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL')){$n++;if(1===$n){$c=mysqli_init();$h=$GLOBALS['wpdb']->parse_db_host(DB_HOST);mysqli_real_connect($c,$h[0],DB_USER,DB_PASSWORD,DB_NAME,(int)$h[1],(string)$h[2]);mysqli_begin_transaction($c);mysqli_query($c,"SELECT * FROM {$p}opbkid");mysqli_store_result($c);}if(3===$n)mysqli_close($c);}return $q;});call_user_func($b.'answer_restore',false);for($i=0;$i<20&&call_user_func($b.'job');$i++){call_user_func($b.'step');$n>2||sleep(1);}update_option('opb_times',$n);return 1;`);
      else answer(keep);
      await wait();
      if (!keep) check('F8 it waited for who was reading', php("wp_cache_flush();return (int)get_option('opb_times');") > 2, php("return get_option('opb_times');"));
      r = php(line);
      const to = php(`return $wpdb->get_col("SELECT REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='opbkfk'")===array($p.'opbpar');`);
      check('F8 and also afterwards', to && r[0] === 1 && r[2] === false && clean(), JSON.stringify([to, r, last()]));
    });
  }
}
