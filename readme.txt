=== Bili Plugins Media Dedupler ===
Contributors: biliplugins
Tags: duplicate images, media library, duplicate files, media cleaner, storage
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find duplicate images and files, remove them without breaking your posts, and restore them if you change your mind.

== Description ==

**Bili Plugins Media Dedupler** finds files that were uploaded more than once and removes the extra copies. Posts that used a removed copy switch to the file you keep.

**Features:**

* Finds exact duplicates by comparing file contents (SHA-256), not file names.
* Updates image blocks, classic content, featured images, WooCommerce product galleries and URLs in custom fields. Drafts, scheduled and private posts, synced patterns and templates are included.
* Moves removed copies to the plugin's own trash first. Restore them, or delete them for good.
* Leaves out files that match keywords you choose.
* Works in the background, so large libraries don't time out.
* WP-CLI commands: `wp bili-dedupler scan`, `list-duplicates`, `remove-duplicates`, `empty-trash` and `config`.

This plugin does not contact any external service.

= Using Media Library Manager? =

This plugin does not import data from Media Library Manager, such as its scan results, trash or settings. Before you switch, restore or delete the files in its trash, then deactivate it. While Media Library Manager is active, this plugin only shows a notice and does nothing else.

== Installation ==

1. In WordPress, go to **Plugins → Add New Plugin**, search for "Bili Plugins Media Dedupler", then install and activate it.
2. Go to **Media → Media Dedupler** and start a scan.
3. Review the files found under **Media → Duplicates**.
4. Remove the duplicates you don't need. Make a backup first if this is a live site.

== Frequently Asked Questions ==

= Will removing duplicates break my posts? =

Before a copy is moved to the trash, the plugin changes the posts that use it to the file you keep: the image ID, the URLs of every image size, and the featured image. Two places are not changed: site options such as widgets and theme settings, and custom fields that store PHP objects. Make a backup before you remove many files.

= Can I undo it? =

Yes. Restore the file from the Trash view under **Media → Duplicates**. The posts that used it switch back to it, and other edits you made to them stay.

= Are files deleted at once? =

No. They stay on your server until you delete them from the plugin's trash or empty it. Permanent deletion can't be undone.

= Who can use it? =

Scanning, removing and restoring files changes posts across the site, so these actions need an administrator.

= What happens when I delete the plugin? =

Its settings, scan results and records are removed. No media files are deleted. Files still in the plugin's trash become normal media files again, so empty the trash first if you want them gone.

== Source code and building ==

The admin screen is built from the files in `admin-ui/`, which are included in this plugin with the build configuration and lock files. The built files are in `assets/`. `assets/admin.js` is written by hand and is not built.

To build it yourself you need Node.js 20 or later, pnpm and Composer. In the plugin folder, run:

1. `pnpm install`
2. `composer install --no-dev`
3. `pnpm run build`

The built files are copied to `assets/`. The admin screen uses React Hook Form, TanStack Query, React Hot Toast, wouter, Framer Motion and React Icons (all MIT licensed or GPL compatible). Background jobs use [Action Scheduler](https://actionscheduler.org/) (GPLv3 or later), in `vendor/`.

== Changelog ==

= 1.0.0 =

* First release.
