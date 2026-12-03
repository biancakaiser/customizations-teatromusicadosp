# Customizations - Teatro Musicado SP

[![Project Status: Active – The project has reached a stable, usable state and is being actively developed.](https://www.repostatus.org/badges/latest/active.svg)](https://www.repostatus.org/#active)

A site-specific WordPress plugin that customizes [Tainacan](https://tainacan.org) to
power a digital archive of theatrical presentations ("apresentações") in São Paulo —
plays, companies, productions, venues and people, for academic and cultural-heritage
research use.

For a full architecture reference (module structure, bootstrap/load order, data
model, Tainacan coupling, known caveats) see [`CLAUDE.md`](./CLAUDE.md). This README
covers what a contributor needs to get set up and start developing.

## Requirements

- WordPress, with **Tainacan active**. This is a soft/runtime dependency (checked
  via `function_exists('tainacan_metadata'|'tainacan_items'|'tainacan_collections'|'tainacan_taxonomies')`
  in `classes/Plugin.php`) — if Tainacan isn't active, the plugin shows an admin
  notice and does nothing else.
- PHP 8.0+ (the codebase uses constructor property promotion, e.g.
  `classes/presentations/grouping/grouping-mode.php`).
- Node.js + npm, only if you're working on the Vue components under `components/`.
  No Node version is currently pinned (no `.nvmrc`/`engines` field) — any reasonably
  recent LTS works.

## Installation

Like any other WordPress plugin: place this folder at
`wp-content/plugins/customizations-teatromusicadosp`, then activate it from
wp-admin. Activate **Tainacan first** — activating this plugin before Tainacan is
harmless (you'll just get an admin notice) but nothing will register until Tainacan
is active too.

Activation creates the presentations table (filled with the sample CSV) and adds a
top-level **Espetáculos** admin menu. That page holds the only two optional switches
(the "Como citar" block and the automatic Tainacan sync), the sync status, the
"Fazer a carga inicial a partir do Tainacan" / "Conferir agora" button and
"Limpar cache das consultas". Everything else is always on.

Tainacan collection, taxonomy and metadatum IDs are environment-specific and live
only in `classes/references/tainacan-ids.php` — after a reimport, update them there
(PHP constants; the Vue components read them at runtime, no rebuild needed).

## Developing the Vue components (`components/`)

This folder holds a Vue 3 app built with Webpack 5: `components.js` (entry) →
`PersonViewMode` / `CompanyViewMode` / `PlayViewMode`. These register into Tainacan's
own component system (`tainacan-register-vuejs-component` / `register_vuejs_component()`)
and back the custom view modes for related items on the Pessoa, Companhia and Peça
pages (`person-viewmode`, `company-viewmode`, `play-viewmode`, registered in
`classes/view-modes/register-viewmodes.php`). Which view mode each collection uses is
set in the Customizer (`tainacan-blocksy`), not in code.

`assets/presentations.js` (used by the `[teatro_apresentacoes]` shortcode) is a
separate, hand-written vanilla JS file at the plugin root — it is **not** part of
this build pipeline.

### Build commands

```sh
cd components
npm install
npm run build   # webpack build → build/components.bundle.js
```

This outputs `build/components.bundle.js`, which is exactly what the PHP side enqueues
(`classes/view-modes/register-viewmodes.php`, with the file's mtime as cache buster).
Note that `webpack.config.js` sets `mode: "development"` with `eval-source-map`, so
`npm run build` produces an unminified development bundle, not a production one.

For hot-reloading while developing:

```sh
npm run dev   # webpack serve --mode development --hot, on http://127.0.0.1:8080/
```

`npm run dev` alone doesn't change what WordPress loads. To have PHP load the bundle
straight from the dev server instead of `build/`, add this to `wp-config.php`:

```php
define('TEATRO_COMPONENTS_DEV_SERVER', true);
```

**The built bundle is committed**: `components/build/components.bundle.js` is tracked
in git, so a fresh checkout works without Node. Rebuild and commit it whenever you
change anything under `components/`. (`components/.gitignore` still lists `/dist`, a
leftover — Webpack outputs to `build/`.)

## `classes/` module structure — how to add a module

Every feature in this plugin is a **module**: a class that implements
`Contracts\Module` (a single `register()` method) and uses the `Traits\Singleton`
trait. There's no autoloader — `customizations-teatromusicadosp.php` manually
`require_once`s every class file in a fixed order, so wiring up a new module means:

1. Write your class implementing `Module::register()`, using `Singleton` (copy the
   shape of any existing module, e.g. `classes/related-items/pessoa-related-items-order.php`,
   as a template).
2. `require_once` it from `customizations-teatromusicadosp.php`, positioned after
   anything it depends on (load order is manual and matters).
3. List its class in `classes/settings/features.php`: in `Features::core_modules()`
   if the site needs it (always on — the default), or, only if it can be switched off
   without breaking pages or performance, as an optional feature in
   `Features::definitions()` with its label/description in `SettingsPage::copy()`.
   `Plugin::boot()` (on `plugins_loaded`) instantiates every enabled module and calls
   `register()`. The one exception is metadata-type registration, which hooks
   `tainacan-register-metadata-type` **immediately** at file-load time (outside
   `plugins_loaded`), because Tainacan fires that hook while loading its own main
   file, before `plugins_loaded` runs.

Existing modules, for quick reference:

| Path | Purpose |
|---|---|
| `contracts/` | `Module` interface |
| `traits/` | `Singleton` trait |
| `references/tainacan-ids.php` | The only place with Tainacan collection/taxonomy/metadatum IDs |
| `settings/` | `Features` (core modules + the two optional features) and `SettingsPage` (admin menu "Espetáculos") |
| `metadata-types/slug-id/` | Custom Tainacan metadata type ("Slug/ID") + automatic Slug ID for new items |
| `view-modes/register-viewmodes.php` | Custom Tainacan view modes for related items on Pessoa/Companhia/Peça |
| `related-items/pessoa-related-items-order.php` | Reorders related-item groups on Tainacan item pages |
| `blocks/bibliographic.php` | "Como citar" Gutenberg block querying Tainacan items directly |
| `compat/tainacan-metadata-route-fix.php` | Temporary workaround for a Tainacan 1.5.x REST URL bug (see its docblock for when to remove it) |
| `presentations/` | The `[teatro_apresentacoes]` shortcode — see below |

See [`CLAUDE.md`](./CLAUDE.md) for the full bootstrap load order and the reasoning
behind it.

## The presentations module (`[teatro_apresentacoes]`)

- `PresentationsSchema` / `PresentationColumn` (`classes/presentations/schema/`) is
  the single source of truth for columns and which ones are filterable — add new
  fields there first; filters, facets and renderers all read from it.
- **Data comes from Tainacan through a sync, not live queries.** The shortcode and
  REST routes read a flat projection table (`{$wpdb->prefix}teatro_presentations`):
  one row per published item of the **Espetáculos** collection (joined to its
  Montagem → Peça/Companhia and to its Teatro). Fresh installs start from the sample
  `data/flat-table.csv` (222 records, 1914–1934); the "Fazer a carga inicial a partir
  do Tainacan" button (or `wp tmsp presentations backfill`) replaces it with Tainacan
  data and turns the automatic sync on. From then on, Tainacan edits are applied by
  hooks and a full check runs every 3 days. The code is in
  `classes/presentations/sync/`.
- Bumping `PresentationsRepository::SCHEMA_VERSION` with Tainacan as the source
  never drops data: it schedules a backfill that builds a new table and swaps it in
  atomically. `wp tmsp presentations rollback` goes back to the CSV.
- WP-CLI: `wp tmsp presentations status|backfill|reconcile|verify|rollback`. Run
  `verify` (a dry-run check that exits non-zero on any difference) after changing
  anything in the sync or the schema.
- There are no `wp_ajax_*` handlers. The front end talks to a dedicated REST
  namespace, `teatromusicadosp/v1` (`/presentations`, `/presentations/grouped`),
  consumed by `assets/presentations.js` as progressive enhancement — the page must
  keep working with JS disabled.
- The results table only renders after the visitor submits the filter form once
  (the `tap_go` no-first-load gate in `PresentationsRequest`) — this is intentional
  UX, not a bug.

## Coding conventions & known gaps

- No `composer.json`, PHPCS, ESLint, Prettier or EditorConfig is set up anywhere in
  this plugin. Follow the existing style (namespaced classes under
  `TeatroMusicadoSP\Customizations`, the Module/Singleton pattern) rather than
  introducing new tooling or conventions ad hoc.
- There is no automated test suite (no PHPUnit, no CI). Verify changes manually:
  toggle Tainacan active/inactive and confirm the admin notice / module behavior,
  and exercise the shortcode with JS both on and off.
- Text domain `customizations-teatromusicadosp` is wired up
  (`load_plugin_textdomain()` in `classes/Plugin.php`), but the `languages/` folder
  it points to doesn't exist yet. To generate it (requires [WP-CLI](https://wp-cli.org/)):

  ```sh
  wp i18n make-pot . languages/customizations-teatromusicadosp.pot
  ```

## License

GPLv3 — see [`LICENSE`](./LICENSE).
