# Bili Media Dedupler

Free WordPress plugin for wordpress.org. Requires WordPress 6.6 and PHP 7.4. Text domain and slug: `bili-media-dedupler`.

## Commands

```bash
pnpm install && composer install --no-dev
pnpm run start        # watch, and sync build/ to assets/
pnpm run build        # build, then copy to assets/ and minify the CSS
pnpm run lint:js
pnpm run lint:css
phpcs                 # needs WPCS 3 and PHPCompatibilityWP installed globally
pnpm run plugin-zip   # ../bili-media-dedupler.zip, without the paths in .zipignore
```

There are no automated tests. PHP loads `assets/`, not `build/`: run `pnpm run build` before committing JS or CSS changes. `assets/admin.js` is written by hand.

## Structure

One flat file per feature, no subfolders. Classes load through a Composer classmap, so run `composer dump-autoload` after adding or renaming one.

| File | Contents |
|---|---|
| `src/class-dedupler.php` | Scan, find, remove, trash, restore, delete, exclusion, WooCommerce, jobs |
| `src/class-rest.php` | The REST routes |
| `src/class-cli.php` | The `wp bili-dedupler` commands |
| `src/class-duplicates-table.php` | The Media → Duplicates list |
| `src/class-admin.php` | Admin pages, scripts, media library button |
| `src/class-queue.php` | Background queues: `register()`, `add()`, `start()`, `clear()` |
| `src/class-utils.php` | Settings, permissions, stored data |
| `admin-ui/` | React source |


## Conventions

- Prefixes: `bilimd_` (options, meta, hooks, queue groups), `BILIMD_` (constants), `bilimd-` (handles, DOM IDs, CSS).
- Read and write settings only through `Utils`. The form in `admin-ui/index.js` auto-saves changed fields.
- Every REST route is POST, has a capability check and validated arguments. Library-wide actions need `manage_options`.
- Queue workers throw `\Exception` on failure, so Action Scheduler marks the task as failed.
- Full `WordPress` PHPCS ruleset. Use `phpcs:ignore` only for one sniff, with a reason.
- Keep comments to one short sentence.
- The version is in the plugin header, `BILIMD_VERSION`, `package.json` and the readme's stable tag.

## Rules to keep

- Replace IDs only in known media keys (`bilimd_media_id_keys`); URLs can be replaced anywhere.
- Never replace a valid hash when the local file is missing.
- Bili Media Offload connects only through hooks: `bilimd_attachment_variant_url_sets`, `bilimd_attachment_stored_variant_urls`, `bilimd_protected_meta_keys`, `bilimo_protected_meta_keys`, `bilimo_local_files_restored`.
