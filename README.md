# OPBackup

**Copies of files and database, also away from your server, with a restore you can go back from.**

A copy of your site, made in small steps so that it also works on shared hosting.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![The Backups page: how the last backup went, what is still missing to be safe, and the list below](.github/screenshot.png)

## What it does

- Protects the site in one step: how often, and whether a copy goes elsewhere. The choices are already filled in, and the first backup starts at once.
- Copies the database, media, plugins, themes and the rest of wp-content, by hand or every day, week or month. You choose what.
- Reads each backup again after it is made, and then every month, to see that its files are still the ones that were written. It tells you if they are not.
- Sends a copy of each new backup to a storage of yours: S3, with the many services that work in the same way, or WebDAV, as Nextcloud and many network disks. It tries the address when you save it, goes on by itself after an interruption, and keeps there as many copies as here.
- Closes with a password, if you like, the copies that leave the server: those in your storage and those you download.
- Keeps the version there was of a plugin or theme before each update, for 30 days. If the new one breaks something, one button goes back, only for that plugin.
- Restores everything, one part, or one plugin or theme alone. Before that it says what you would lose, such as "Orders: 14, Pages: 2", and backs up the site as it is now, so you can go back.
- Checks a backup before restoring it, and prepares everything aside. Plugins, themes and database then change in one go. If something refuses, or the site worked before and does not open any more, everything goes back as it was. It goes on, or goes back, also when the server stops in the middle.
- Moves a site to a new address: upload its backup there, or paste a code that the old site gives you. Addresses, folders and names of the tables are adapted, also inside the lists that plugins keep.
- Closes the site to visitors for the minutes in which the database is restored, if you leave the choice on: no order arrives in between and gets lost.
- Opens some pages of the restored site before deleting what was there. If some give an error, it asks you whether to keep the site like that or go back.
- Offers for a week, after a restore, one button that puts the site back as it was right before.
- Tries a backup without touching the site: tables and files are prepared and checked as for a restore, then deleted. So you know that it works before you need it.
- Repairs a site that does not open: you upload one small file beside WordPress, and from there you go back from an update or restore a backup.
- Uses the room of the disk once for files that have not changed since the last backup. Each backup is still whole: you can restore, download or delete it without the others.
- Downloads a backup as one ZIP file, and takes it back with an upload of any size. Inside there are normal ZIP and SQL files, that you can open without this plugin.
- Keeps the number of backups you want and deletes the oldest. Those you mark stay forever.
- Tells you when a backup fails, is damaged, does not reach your storage, or lacks something that was there before: by email, on the page, and in Site Health.

## Where backups are

In a folder with a random name inside wp-content, or in any folder of the server you choose. Apache and similar servers close it to visitors. Others, such as nginx, ignore that rule, and there only the name, impossible to guess, protects it: if you can, choose a folder outside the public one. **A copy on the same server does not help if you lose the server**: connect a storage of yours, or download one regularly. The page tells you when no copy is elsewhere.

## Install

Clone the repository into the plugins folder of your site, then activate OPBackup from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-backup.git wp-content/plugins/openplug-backup
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-backup` and copy it to `wp-content/plugins`.

## First steps

1. Go to **Backups** in the menu of WordPress and press **Start protecting**. The first backup starts at once, and you can leave the page: it goes on by itself, only more slowly.
2. For a copy away from your server, choose your storage in the same step or later in **Settings**. Without one, press **Download** under a backup and keep the file somewhere else.
3. Download the rescue file from the end of the page and keep it on your computer, for the day the site does not open.

To go back, press **Restore** under a backup: it says what you would lose. If only one plugin is the trouble, go back with that one alone, from the same page. If you lost the server or change address: install WordPress and OPBackup there, open **Bring a backup here** and choose a file, a code or your storage.

## Your data

- Three options hold the settings, the name of the folder and how the last job went. The work in progress, the list of the copies in your storage and the versions kept before the updates are files in the folder of the backups.
- The keys of your storage and the password of the copies are kept encrypted with the keys of wp-config.php. Those of the storage work only with the address and the user they were written for.
- Only during a restore there are also a folder `openplug-restore-…` in wp-content, tables whose names start with `openplug_`, an option that proves the exchange of the database and, while plugins and database change, a file in `mu-plugins` whose name ends with `000-openplug-restore.php` and the file `db-error.php` in wp-content. The empty file `.openplug-closed` in wp-content says that the site is closed to visitors. The one in `mu-plugins` repairs the site if the server stops halfway, `db-error.php` gives a table of WordPress its name back if the database stopped halfway. They go away at the end.
- The rescue file and a code to move a site open your site to who has them. Both end after one day. The code can be ended before.
- Backups hold everything your site knows, personal data included. Treat the files like the site itself.
- For its work it talks to your storage, only if you set it up, and to another site of yours, only when you paste its code. Before and after a restore it asks your own site for its first page and for the page of the backups, and after it for some other pages too, to see that they work. To see the second as an administrator does, it uses a key that is valid once, for that page only, and for some seconds.
- Deleting the plugin removes its options. **Your backups stay**, on purpose, here and in your storage. Delete them from the Backups page first if you don't want them.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- WordPress itself and wp-config.php: the first can be downloaded again, the second belongs to the server.
- Storage that needs the account of another company to connect, such as Google Drive or Dropbox: only S3 and WebDAV. Developers can use `openplug_backup_done`.
- Moving a network of sites, and what is written only in files: styles that a plugin has saved with the old address have to be made again from its page.
- The version of before of plugins made of one file alone.
- Links to files in other places (symbolic links). The backup says which it met.
- Log files (`*.log`) and `.git` folders. This is in the settings, and you can change it.
- Database views, triggers and sequences, which WordPress does not use. Restoring the database removes the triggers of its tables. Tables of another WordPress in the same database are not copied either: the backup lists them. One case it can't tell from a network of yours: a WordPress that shares the users of this one and whose prefix ends with a number, as `wp_2_`.
- The folders `cache` and `upgrade` in wp-content. After a restore, ready-made pages in `cache` are deleted, or visitors would go on seeing those of before.
- Single sites of a network. A network is copied and restored whole, from its main site.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-backup/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- `openplug_backup_done` fires when a backup is complete, with its manifest and its folder.
- `openplug_backup_failed` fires when a backup could not be made, with the reason.
- `openplug_backup_restored` fires after the database has been restored.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

`tests/accidents.mjs`, called by the first, stops restores in the worst moments, loses the connection, breaks the site and looks at what is left. `tests/again.mjs` tries what an independent review found in 1.0.0. `tests/attacks.mjs`, called by that one, does the same with what loads before the plugins, with closed folders, and with sites in use while they are copied. `ONLY=B07 …` runs the attacks whose name starts so.

Two more need no WordPress. `tests/moves.php` stops a restore at every operation on files, and checks that the site can always go on or go back. `tests/disks.php` does it on disks that are different or full: its first lines say how to run it.

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/settings.php`, `includes/settings.css`, `includes/settings.js`, `includes/progress.js`, `includes/suite.php`, `includes/actions.php`, `includes/leave.php` and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
