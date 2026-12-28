=== OPBackup ===
Contributors: openplugwp
Tags: backup, restore, migration, s3, webdav
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backups of files and database, read again and sent to your storage, with a restore from the dashboard.

== Description ==

A copy of your site, made in small steps so that it also works on shared hosting.

= Features =

* Protects the site in one step: how often, and whether a copy goes elsewhere. The choices are already filled in, and the first backup starts at once.
* Copies the database, media, plugins, themes and the rest of wp-content, by hand or every day, week or month. You choose what.
* Reads each backup again after it is made, and then every month, to see that its files are still the ones that were written. It tells you if they are not.
* Sends a copy of each new backup to a storage of yours: S3, with the many services that work in the same way, or WebDAV, as Nextcloud and many network disks. It tries the address when you save it, goes on by itself after an interruption, and keeps there as many copies as here.
* Closes with a password, if you like, the copies that leave the server: those in your storage and those you download.
* Keeps the version there was of a plugin or theme before each update, for 30 days. If the new one breaks something, one button goes back, only for that plugin.
* Restores everything, one part, or one plugin or theme alone. Before that it says what you would lose, such as "Orders: 14, Pages: 2", and backs up the site as it is now, so you can go back.
* Checks a backup before restoring it, and prepares everything aside. Plugins, themes and database then change in one go. If something refuses, or the site worked before and does not open any more, everything goes back as it was. It goes on, or goes back, also when the server stops in the middle.
* Closes the site to visitors for the minutes in which the database is restored, if you leave the choice on: no order arrives in between and gets lost.
* Opens some pages of the restored site before deleting what was there. If some give an error, it asks you whether to keep the site like that or go back.
* Offers for a week, after a restore, one button that puts the site back as it was right before.
* Tries a backup without touching the site: tables and files are prepared and checked as for a restore, then deleted. So you know that it works before you need it.
* Moves a site to a new address: upload its backup there, or paste a code that the old site gives you. Addresses, folders and names of the tables are adapted, also inside the lists that plugins keep.
* Repairs a site that does not open: you upload one small file beside WordPress, and from there you go back from an update or restore a backup.
* Uses the room of the disk once for files that have not changed since the last backup. Each backup is still whole: you can restore, download or delete it without the others.
* Downloads a backup as one ZIP file, and takes it back with an upload of any size. Inside there are normal ZIP and SQL files, that you can open without this plugin.
* Keeps the number of backups you want and deletes the oldest. Those you mark stay forever.
* Tells you when a backup fails, is damaged, does not reach your storage, or lacks something that was there before: by email, on the page, and in Site Health.

= Where backups are =

In a folder with a random name inside wp-content, or in any folder of the server you choose. Apache and similar servers close it to visitors. Others, such as nginx, ignore that rule, and there only the name, impossible to guess, protects it: if you can, choose a folder outside the public one. **A copy on the same server does not help if you lose the server**: connect a storage of yours, or download one regularly. The page tells you when no copy is elsewhere.

= What it leaves out =

* WordPress itself and wp-config.php: the first can be downloaded again, the second belongs to the server.
* Storage that needs the account of another company to connect, such as Google Drive or Dropbox: only S3 and WebDAV. Developers can use `openplug_backup_done`.
* Moving a network of sites, and what is written only in files: styles that a plugin has saved with the old address have to be made again from its page.
* The version of before of plugins made of one file alone.
* Links to files in other places (symbolic links). The backup says which it met.
* Log files (`*.log`) and `.git` folders. This is in the settings, and you can change it.
* Database views, triggers and sequences, which WordPress does not use. Restoring the database removes the triggers of its tables. Tables of another WordPress in the same database are not copied either: the backup lists them. One case it can't tell from a network of yours: a WordPress that shares the users of this one and whose prefix ends with a number, as `wp_2_`.
* The folders `cache` and `upgrade` in wp-content. After a restore, ready-made pages in `cache` are deleted, or visitors would go on seeing those of before.
* Single sites of a network. A network is copied and restored whole, from its main site.

= For developers =

* `openplug_backup_done` fires when a backup is complete, with its manifest and its folder.
* `openplug_backup_failed` fires when a backup could not be made, with the reason.
* `openplug_backup_restored` fires after the database has been restored.

== Frequently Asked Questions ==

= Are backups deleted with the plugin? =

No. Deleting the plugin removes its settings and leaves the backups. If you install it again, it finds them. If you had chosen a folder of your own, write it again in the settings. The copies in your storage stay too.

= I lost the server. How do I go back? =

Install WordPress, at the same address or at another one, and activate OPBackup. Go to OpenPlugWP, Backups, "Bring a backup here". Upload the ZIP file you had downloaded, or connect your storage: its backups are shown in the page. Then restore the one you want from the list.

= The site does not open, and I can't reach the dashboard =

Use the rescue file. You can download it from the page of the backups, before you need it. Upload it with the file manager of your hosting in the folder of WordPress, where wp-config.php is, and open it in the browser with its whole name. It starts WordPress without the other plugins and the theme.

If you never downloaded it, take `wp-content/plugins/openplug-backup/includes/rescue-page.php`, copy it to the folder of WordPress with the name `openplug-rescue.php`, and open that: it asks for the password of the database, which is in wp-config.php. In both cases it works for one day, then deletes itself.

= How do I move a site to a new address? =

Install WordPress and OPBackup at the new address. On the old site press Move under a backup, and copy the code. On the new one open "Bring a backup here", paste it, then press Restore. The old site is not touched. Who has the code can take that backup for one day: send it to nobody. Where the two sites can't reach each other, download the backup and upload it.

= I forgot the password of the copies =

Then nobody can open them. The backups on your server are not closed by it, so from there you can make new copies with another password. If only the keys in wp-config.php changed, write the password again in the settings.

= Can another program open a closed copy? =

The ZIP that you download, yes: it uses the AES encryption that common ZIP programs know. In your storage each file is closed in pieces, in a way that only OPBackup opens.

= Does a restore delete what was added after the backup? =

Plugins and themes come back exactly as they were that day: files added since then go away, except links and what your settings leave out. In media and other folders nothing is deleted: what was added since then stays. The database is that of the backup: what was written in it since then is only in the backup made just before the restore.

= What do visitors see during a restore? =

The site stays open while the backup is checked and prepared. In the moment when plugins and database change, they see a notice that asks to come back shortly. For that moment a small file, whose name ends with `000-openplug-restore.php`, is in the folder `mu-plugins`: if the server stops there, the next visit finishes the work or puts everything back. Where that file cannot be written, the restore does not start, unless you choose so. Caches and other files that WordPress loads first, such as `object-cache.php`, are put aside and come back last.

= How does it know that the restored site works? =

Before and after, it asks your own site for three things: an answer of WordPress, the first page, and the page of the backups as an administrator sees it. For the last one it uses a key that is valid once, for that page only, and for some seconds. If one worked before and does not after, everything goes back. It does not look at the other pages: open them yourself.

= Will everybody be logged out after a restore? =

Who is logged in stays so. If the backup holds another password for that person, they have to log in again with that one.

= I have a copy of the site on the same server, with the same settings =

If you chose a folder of your own, both use it, and both lists show all the backups. Each site deletes only its own old ones.

= Do scheduled backups run on time? =

They start with the first visit after the time you choose, as every scheduled task in WordPress.

== External services ==

None, until you choose them. The plugin sends nothing to us.

* Your storage, S3 or WebDAV, at the address you write in the settings. It receives the copies of the backups, closed with a password if you chose one, and the keys you gave to enter. Its terms and privacy policy are those of the company you chose, or your own if the storage is yours.
* Another site of yours, when you paste the code that brings a backup from there.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.2 =
* Ready for the WordPress.org directory: the file for emergencies says at its start where it may run.
* Its description lists the other services it can contact, what they receive and when.

= 1.0.1 =
* A second independent review of the restore, with its faults corrected. Update before you restore a shop.
* While a restore keeps the site closed, the queue of WooCommerce waits too.
* A dashboard that stops halfway after a restore is noticed, and the site goes back by itself.
* Published pages that are not there any more after a restore are shown, and you choose whether to keep it.
* Going back from an update keeps a copy of the version it takes away, with the files you added to it.
* One plugin alone is brought back only where the site can be repaired if the server stops halfway.
* Another WordPress in the same database is recognised also when it shares its users with this one.
* While a restore waits for your answer, new orders are written with all their lines also in tables newer than the backup.

= 1.0.0 =
* First public version.
