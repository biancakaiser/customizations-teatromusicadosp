# Customizations - Teatro Musicado SP

## What this is

A site-specific WordPress plugin (`customizations-teatromusicadosp.php`, v1.0.0,
namespace `TeatroMusicadoSP\Customizations`) built on top of **Tainacan**, a
WordPress-based digital-collections/archive platform. This plugin does not stand
alone — its whole purpose is customizing how Tainacan behaves and renders for one
specific archive.

**Application domain**: an academic/cultural-heritage digital archive of theatrical
presentations ("apresentações") in São Paulo. The data model, expressed as Tainacan
collections, links:

- **Peça** — play (name, genre, nationality, text/music authors and arrangers → Pessoa)
- **Companhia** — theatrical company/troupe (name, nationality)
- **Teatro** — venue
- **Montagens** — a production (intermediate level): relationships to Peça and
  Companhia, plus language (taxonomy), kind, translators and adapters.
- **Espetáculos** — one presentation: relationships to Montagem and Teatro, plus
  date and session count. **One published item = one row** of the
  `[teatro_apresentacoes]` table (Espetáculo → Montagem → Peça/Companhia).
- **Pessoa**, **Membros** (company casts), **Funções**

**Tainacan IDs live in exactly one place:** `classes/references/tainacan-ids.php`
(`References\TainacanIds` — collections, taxonomies, and every metadatum the code
reads). IDs are environment-specific (a reimport renumbers them); the current
environment is the reference. Never write a collection/metadatum ID as a literal
anywhere else: PHP uses the constants; the Vue bundles read
`window.TMSP_TAINACAN_IDS` (printed by `TainacanIds::enqueue_for_js()`, wired in
`RegisterViewModes`) through `components/src/tainacan-ids.js`, lazily. Changing an
ID in PHP needs no JS rebuild. The same object carries the item-URL slug of Pessoa
(`slugs.pessoa`, from `COLLECTION_SLUGS`; read with `itemSlugFromUrl()`), and CSS must
not select by collection ID either (the conception template adds a class to its group).

The audience is researchers and academics using this as a citable archive, not a
general-public consumer site — favor correctness, data provenance, and stable
filtering/sorting semantics over UX polish when the two trade off.

**Tainacan dependency is soft, not declared.** There is no `Requires Plugins:`
header. `classes/Plugin.php` checks `is_tainacan_available()` — literally
`function_exists('tainacan_metadata') && function_exists('tainacan_items') &&
function_exists('tainacan_collections') && function_exists('tainacan_taxonomies')` —
and if Tainacan is inactive, `boot()` shows an admin notice and returns early. Every
other module in this plugin assumes Tainacan is present; don't add code that runs
before that check.

## Ecosystem — relations with other plugins/theme (one-directional)

Nothing else in the install depends on this plugin; it depends on Tainacan and,
loosely, on one Tainacan add-on. Keep these straight, since names are similar:

- **`wp-content/plugins/tainacan/`** — the real, active Tainacan core plugin (v1.5.1 since
  2026-12-03; v1.5.0 from 2026-11-20).
  This plugin hooks into its `Tainacan\Entities\*`, `Tainacan\Repositories\*`,
  `Tainacan\Metadata_Types\Metadata_Type` classes, and its action hooks
  `tainacan-register-metadata-type`, `tainacan-register-admin-hooks`,
  `tainacan-fetch-args`.
- **`wp-content/plugins/tainacan-repo/`** — **not an active plugin.** It's a nested
  dev/reference git checkout of the Tainacan GitHub source (two directories deep, has
  its own `.git`, `tests/`, `docs/`). Do not confuse it with `tainacan/` above, and
  don't expect WordPress to load it.
- **`wp-content/plugins/tainacan-blocksy/`** — official Tainacan↔Blocksy
  compatibility plugin. `classes/related-items/pessoa-related-items-order.php`
  explicitly relies on its template
  `template-parts/tainacan-item-single-items-related-to-this.php` for rendering
  related-item groups it reorders.
- **`wp-content/themes/teatromusicadosp-tema/`** — the active theme, a Blocksy child
  theme (`Template: blocksy`). It carries site CSS targeting Tainacan blocks (e.g.
  `.wp-block-tainacan-dynamic-items-list`) but no PHP integration logic — that lives
  in `tainacan-blocksy` instead.
- `blocksy-companion`, `stackable-ultimate-gutenberg-blocks` (active) and
  `wordpress-importer` (inactive) are generic/off-the-shelf plugins with no code
  relationship to this plugin in either direction.

## Bootstrap & load order

`customizations-teatromusicadosp.php` manually `require_once`s every class file in a
**fixed order that matters** — there's no autoloader:

1. `classes/contracts/module.php` — the `Module` interface (`register()`)
2. `classes/traits/singleton.php` — shared `Singleton` trait, then
   `classes/references/tainacan-ids.php` (the ID reference above)
2b. `classes/settings/` — `Features` (core modules + the two optional features) and
   `SettingsPage`; must load before step 4, which already uses `Features`
3. Presentations: `schema/` → `PresentationFilters`/`PresentationFilterClause` →
   `GroupingMode`/`GroupingModes` → `rendering/presentation-value.php` →
   `PresentationGrouper`/`GroupedPager` → `PresentationsRepository` → `sync/`
   (+ `sync/presentations-sync-cli.php` only under WP-CLI) → `PresentationsFacets` and the
   remaining renderers → `PresentationsRequest` → `PresentationsShortcode`
4. Activation hook: `register_activation_hook(__FILE__, [Features::class, 'on_activation'])`
   (fresh install → "Como citar" on, sync off; always installs the presentations table),
   then `Features::maybe_migrate()` (see "Feature toggles" below)
5. `classes/metadata-types/register-metadatas.php` and
   `metadata-types/slug-id/slug-id-auto-assign.php`, then immediately
   `add_action('tainacan-register-metadata-type', ...)` (unconditional — it's a core
   module) **outside** the
   `plugins_loaded` cycle — this is deliberate: Tainacan fires
   `tainacan-register-metadata-type` while loading its own main file, before
   `plugins_loaded` runs, so registering it later would miss the hook.
6. `view-modes/`, `related-items/`, `blocks/bibliographic.php`, then
   `compat/tainacan-metadata-route-fix.php` (temporary, see below)
7. `classes/Plugin.php`, then `Plugin::get_instance()->register()` — this is what
   defers everything else to `plugins_loaded` → `boot()`.

**Convention**: every feature module implements `Module::register()` and uses the
`Singleton` trait. Follow this pattern for new modules rather than inventing a new
bootstrapping style.

## `classes/` map

| Path | Purpose |
|---|---|
| `contracts/` | `Module` interface all feature classes implement |
| `settings/` | `Features` (core modules + optional-feature registry + saved state) and `SettingsPage` (its own top-level admin menu item "Espetáculos", `add_menu_page`, URL `SettingsPage::url()`: the two toggles, "Limpar cache das consultas", sync status) |
| `traits/` | `Singleton` trait |
| `references/tainacan-ids.php` | Single source of Tainacan collection/taxonomy/metadatum IDs (PHP constants + JS bridge) |
| `metadata-types/slug-id/` | Custom Tainacan metadata type ("Slug/ID"), extends `Tainacan\Metadata_Types\Metadata_Type`. `SlugIdAutoAssign` (core module, like `RegisterMetadatas`): a new item created in the admin (`auto-draft`, `tainacan-insert`) with an empty Slug ID gets the collection's **max Slug ID + 1** (all statuses, trash included; per-collection `GET_LOCK`); on every save (`tainacan-pre-insert-tainacan-item`) a numeric Slug ID is copied to `post_name`. `RegisterMetadatas::filter_post_slug` strips WP's `-2` from numeric slugs when there's no real conflict |
| `view-modes/register-viewmodes.php` | Custom Tainacan "extra view modes" (grouped table) for item-relationship display on Pessoa/Companhia/Peça collections. On a Pessoa page `person-template.vue` routes each related group by collection: Elenco → members, Peça and **Montagens** (Tradutores/Adaptadores; Espetáculos no longer points to Pessoa) → conception, which lists the Peça title (a Montagem's Peça relationship). Groups only receive metadata with `display = yes`, so the relating field's name comes from the group's `.related-items-metadata-label`. On a Peça page (`play-viewmode`, `components/src/play-view-mode/`) `play-template.vue` routes the Montagens group to `settings-template.vue`: an accordion per Companhia (reusing the `company-accordion` markup/CSS of members) listing each Montagem's Idioma and Tipo de Espetáculo by name, sigla stripped; columns found by `metadatumId('montagemCompanhia'|'montagemIdioma'|'montagemTipo')`. Component/file names are English: Peça = play, Montagem = setting. Which view mode each collection uses (and the related-items max count, default 12, max 96) is a Customizer setting of `tainacan-blocksy`, not code |
| `related-items/pessoa-related-items-order.php` | Reorders related-item groups on Tainacan item pages via `tainacan-fetch-args`/`posts_results` filters (Elenco → Peça → Montagens) |
| `blocks/bibliographic.php` | Gutenberg block calling `Tainacan\Repositories\Items::get_instance()->fetch()` directly |
| `compat/tainacan-metadata-route-fix.php` | **Temporary** — TODO(tainacan-metadata-route). Works around a Tainacan 1.5.0 bug, **still present in 1.5.1** (the docblock's grep still matched on 2026-12-03): the Items List block with the "Tainacan view modes" layout (related items on Pessoa/Companhia pages, any view mode) requests `/collection/{id}/metadata/&metakey=…` with no `?` → REST 404 → nothing loads. A `rest_pre_dispatch` filter moves the part after `&` into query params and fixes the route. Registered directly in `Plugin::boot()` (not a feature toggle). Remove it, and every `TODO(tainacan-metadata-route)` marker, once Tainacan builds that URL with `?` again — the file's docblock has the check |
| `presentations/` | The `[teatro_apresentacoes]` feature — largest, most actively developed part of the plugin (see below) |

## Feature toggles (`settings/`)

Since the site left development (2026-12), almost nothing can be switched off from the admin
— turning a module off by accident broke pages or performance. `Plugin::boot()` registers
`SettingsPage` (always, even without Tainacan) and then `Features::enabled_modules()` =
`Features::core_modules()` (**always on**: `RegisterMetadatas`, `SlugIdAutoAssign`,
`RegisterViewModes`, `PessoaRelatedItemsOrder`, `PresentationsRepository`,
`PresentationsReconciler`, `PresentationsShortcode`) + the modules of the optional features
that are on. `Features::definitions()` lists only those optional features (flat, no
sub-options):

- `bibliographic` (`BIBLIOGRAPHIC_KEY`) — Bloco "Como citar" (`Bibliographic`).
- `presentations_sync` (`SYNC_KEY`) — "Sincronização Automática com Tainacan"
  (`Sync\PresentationsSync` hooks). A maintenance switch: off, Tainacan edits don't reach the
  table and the 3-day reconcile is unscheduled (`PresentationsReconciler::sync_active()`, which
  also requires source `tainacan`). Turning it back on (`SettingsPage::on_features_updated()`)
  reschedules the recurring reconcile to run ~1 min later, catching up what was missed.
  `backfill()` turns sync on **only on the first load** (source was `csv`); a schema-bump
  backfill keeps the admin's choice, so it never silently re-enables sync during maintenance.

New optional features should be rare and harmless to turn off; anything the site needs goes in
`core_modules()`. To add one: module class in `definitions()`, label/description in
`SettingsPage::copy()`.

- State is one option, `tmsp_customizations_features` (`key => 0|1`); missing key = off. Keys
  from older versions (`metadata_types`, `presentations_table`, …) are ignored and dropped by
  `sanitize()` on the next save.
- `Features` must stay free of translatable strings: it's read at file load (before `init`),
  and calling `__()` that early triggers WP's just-in-time translation notice. Labels live
  in `SettingsPage`.
- **Defaults**: fresh activation → "Como citar" on, sync off (the initial load turns it on),
  table always installed (`on_activation()`); an install that already had the plugin active but
  no option → both on, once (`maybe_migrate()`). Reactivation keeps the saved choices.
- Table, transient cache and REST routes are always on. The **"Limpar cache das consultas"**
  button (`SettingsPage::handle_clear_cache()`, admin-post `tmsp_presentations_clear_cache`,
  nonce + `manage_options`) is for after large bulk data changes: deletes the `tmsp_pres_*`
  transients and bumps `tmsp_presentations_data_version`; it never touches the table, the
  schema option or the install lock, and caching stays on.

## `presentations/` module — the `[teatro_apresentacoes]` shortcode

Subfolders:
- `schema/` — `PresentationsSchema`/`PresentationColumn`: **single source of truth**
  for the presentations table's columns (which are facetable, numeric, etc.)
- `filters/` — `PresentationFilters` (immutable value object), `PresentationFilterClause`,
  `PresentationsFacets`
- `grouping/` — `GroupingMode`/`GroupingModes`, `PresentationGrouper`, `GroupedPager`
- `rendering/` — `FlatTableRenderer`, `GroupedTableRenderer`, `ResultsContentRenderer`,
  `FilterFormRenderer`, `ResultsViewRenderer`, `PresentationValue`

Core top-level classes: `PresentationsRepository`, `PresentationsShortcode`,
`PresentationsRequest`.

**No-first-load gate**: `PresentationsRequest::QV_SUBMITTED = 'tap_go'`
(`presentation-request.php`) — the results table only renders after the visitor
submits the filter form once (checked via `has_submitted()` in
`presentations-shortcode.php`), and is set client-side in `assets/presentations.js`.
This is intentional UX, not a bug — don't "fix" it into rendering results on first
load.

**Interactivity**: there are **no `wp_ajax_*` actions** in this module. A dedicated
public REST namespace `teatromusicadosp/v1` is registered in
`presentations-repository.php` (`/presentations`, `/presentations/grouped`),
consumed by `assets/presentations.js` as progressive enhancement — the page must keep
working with JS disabled.

**Data source — read before changing anything here**: the shortcode/REST never
query Tainacan live. They read the flat, read-only projection table
`{$wpdb->prefix}teatro_presentations`, whose source is the option
`tmsp_presentations_source` (`PresentationsRepository::source()`):

- `tainacan` — one row per **published** Espetáculos item whose Montagem, Peça,
  Companhia and Teatro are also published (otherwise the row is left out). Column
  mapping lives in `sync/espetaculo-projector.php` (one set-based SQL per batch over
  postmeta keyed by metadatum ID + term_relationships, joining Espetáculo → Montagem →
  Peça/Companhia and Espetáculo → Teatro; Idioma and Tipo (both taxonomies) are read
  from the Montagem;
  `playGenre` is the title of the published item of the **Gênero collection** the Peça
  points to (`META_PECA_GENERO`; it was a taxonomy until 2026-11 — an unpublished Gênero
  leaves it NULL without dropping the row); `presentationKind` stores the Tainacan value
  as is). Technical columns
  (`espetaculo_id` UNIQUE upsert key, `legacy_id` = Slug ID, `montagem_id`/
  `montagem_legacy_id`, `play_id`/`company_id`/`theater_id`, `play_slug`/`company_slug`/
  `theater_slug`, `source_hash`, `synced_at`; the source IDs are listed once in
  `EspetaculoProjector::SOURCE_KEYS`) come from
  `PresentationsSchema::technical_column_definitions()` and are deliberately **not**
  in `columns()` (not displayed, not LIKE-searched).
  **Person columns** (`playTextAuthors`, `playMusicAuthors`, `playArrangers` from the
  Peça; `presentationTranslators`, `presentationAdapters` from the Montagem) are
  `multi_value` columns: the displayed `TEXT` (`"A; B"`, published Pessoas' Nome
  Artístico = post title, alphabetical; unpublished Pessoas are just omitted) plus a
  hidden `{col}_list` JSON array of names and a hidden `{col}_links` JSON array of
  `[post_name, name]` pairs (only for the links). Filters on them OR one `JSON_CONTAINS`
  per value on the list (`PresentationFilterClause`; the value is JSON-encoded with the
  same `JSON_UNESCAPED_UNICODE` flag the projector stores), their distinct values come
  from `JSON_TABLE` (`facet_values()`), and they are excluded from the free-text LIKE
  search (`PresentationsSchema::text_search_keys()`).
  **Database: local is MySQL 8.0, production (Hostinger) is MariaDB 11.8.** Every SQL
  here must run on both: no `CAST(... AS JSON)`, `MEMBER OF`, or `INSERT … AS alias`
  (MySQL-only); `JSON_TABLE` needs MySQL 8.0.4+/MariaDB 10.6+. `$wpdb` swallows SQL
  errors (a bad query looks like "no results"): the repository logs them
  (`[tmsp presentations]` in the PHP error log) and doesn't cache the failed result.
  They are **not displayed on their own** (only their 5 filters are): two **composite
  columns** (`PresentationColumn::$composite_of`, virtual — no DB column, excluded from
  `keys()`, which lists stored columns only) show them: `playConception` "Concepção"
  (A.T = Autoria do Texto, A.M = Autoria da Música, Ar = Arranjadores) and
  `presentationAdaptation` "Adaptação" (Tr = Tradutores, Ad = Adaptadores), formatted
  `A.T: Nome, Nome; A.M: Nome` with `<abbr title>` siglas, roles without people omitted,
  "—" when empty (`PresentationValue::composite_html()/composite_text()`). Flat table:
  end of the Peça / Espetáculo header groups. Grouped: Concepção in the Peça identity
  block in the Companhia mode, a leaf column elsewhere; Adaptação a leaf column in every
  mode (pre-rendered HTML travels in the tree as `l2['html']` / `leaf['html']`).
  **Column order** — flat: `PresentationsSchema::FLAT_LAYOUT`; grouped: modes only pick
  the column *set*, the `GroupingMode` constructor orders `identity`/`leaf_columns` by
  `PresentationGrouper::ROW_FIELDS` + `LEAF_FIELDS` key order, and Sessões + Total are
  always the last two columns (renderer). Leaf-row tiebreak is a separate list,
  `PresentationGrouper::LEAF_TIEBREAK` (Ano before Adaptação, chronological).
  Columns flagged `acronym` (both Nacionalidades, Idioma, Tipo — all Tainacan taxonomies;
  Tipo is the Montagem's `TAX_TIPO` since 2026-11, formerly a selectbox) come from terms
  named `SIGLA | Nome`: the projector splits them (`PresentationValue::split_acronym()`, first
  " | ") — the column stores the **name** (so filters, facets, search and sorting use the
  name) and the hidden `{col}_acronym` column (`PresentationColumn::acronym_key()`,
  `PresentationsSchema::acronym_columns()`, part of the hash) the sigla, NULL without a
  separator. The tables show only the sigla as `<abbr title="Nome">PT</abbr>`
  (`PresentationValue::acronym_html( $name, $acronym )`; no stored sigla → first 2 chars
  uppercased, e.g. CSV rows, "Internacional" → "IN") — in the flat table, grouped cells
  (pre-rendered by the grouper into `l2['html']`/`leaf['html']`) and the grouped band label
  (`l1['label_html']`).

- `csv` — the mock `data/flat-table.csv` (`seed_from_csv()`), kept as the rollback path.

**Links to item pages**: Peça, Companhia, Teatro and person cells render as `<a>` to the
Tainacan item page, `/{collection slug}/{item post_name}/` (`TainacanIds::COLLECTION_SLUGS`
+ `TainacanIds::item_url()`). The item's `post_name` **is** its Slug ID — the WP post ID
(`play_id` etc.) 404s there, which is why the `*_slug` columns exist. Column → collection
map: `PresentationsSchema::ITEM_LINKS`; HTML built by `PresentationValue::item_link()`/
`composite_html()` (plain text fallback when there's no slug, e.g. CSV rows). Grouped
modes carry the slugs in the tree (`l2['links']`, `leaf['links']`). The level-1 band label
itself is never linked (the JS turns `.teatro-apresentacoes__group-label` into the accordion
`<button>`); instead, when the band's column is in `ITEM_LINKS` (Companhia, Peça, Teatro modes),
the grouper sets `l1['url']` and the renderer adds a sibling "Ver Item" link
(`.teatro-apresentacoes__group-link`, `links.svg` icon) inside `.teatro-apresentacoes__group-head`,
outside the button (an `<a>` can't be nested in a `<button>`).

Sync pieces (`classes/presentations/sync/`):
- `PresentationsSync` — hooks (`tainacan-insert`, `tainacan-deleted`,
  `tainacan-deleted-Item_Metadata_Entity`, plus WP `transition_post_status`,
  `untrashed_post`, `deleted_post`, `set_object_terms`, `edited_term`,
  `pre_delete_term`) only mark dirty IDs; `shutdown` resolves term changes to items,
  Pessoa → Peças/Montagens, Gênero → Peças, Peça/Companhia → Montagens → espetáculos and Teatro →
  espetáculos (via
  `EspetaculoProjector::items_referencing()`), and recomputes them (>200 IDs → persistent queue +
  `tmsp_presentations_process_queue` single event). Never throws into Tainacan:
  failures go to the retry option.
- `PresentationsSyncWriter` — always recomputes from source and upserts by
  `espetaculo_id` only rows whose hash changed (idempotent); bumps
  `tmsp_presentations_data_version`, which is part of every transient key.
- `PresentationsReconciler` — full `reconcile()` (cron `tmsp_presentations_reconcile`
  on the custom `tmsp_every_three_days` schedule, "Conferir agora" button, CLI),
  `backfill()` (builds `{table}_next`, atomic `RENAME` swap, previous table kept as
  `{table}_prev`, sets source=tainacan and, on the first load only, turns sync on), `rollback()` (sync off,
  cron cleared, CSV reinstall).
- `SyncState` — log (`tmsp_pres_sync_log`, last 50 runs), queue, retry, lock.
- CLI: `wp tmsp presentations status|backfill|reconcile|verify|rollback`. `verify`
  is a dry-run reconcile that exits non-zero on any divergence — use it after any
  change here.

A schema bump (`SCHEMA_VERSION`) with source `tainacan` never drops data in
`admin_init`: it schedules `tmsp_presentations_backfill` instead. Unpaginated queries
are capped at `PresentationsRepository::MAX_ROWS` (30000; ~25k espetáculos
expected) and results above `CACHE_MAX_ROWS` are not cached.

**Filters**: the form shows them in two cards, "Peça" and "Espetáculo", in the fixed
order of `PresentationsSchema::FILTER_LAYOUT` (`filter_column_groups()`; side by side
from 1025px, 40% / 60%, stacked below). Values within one column are OR'd (`col IN (...)`), different columns
are AND'd, plus a `presentationDate` range (`tap_from`/`tap_to` on the page,
`date_from`/`date_to` over REST). Only columns whitelisted via
`PresentationsSchema::facetable_columns()` are accepted. The same `PresentationFilters`
object is translated three ways — `to_query_args()` (page URL, `tap_f`),
`to_rest_params()` (REST `filters` param), and `cache_fragment()` (sorted, stable key
for transient caching) — keep all three in sync if the filter model changes.

## Testing

No automated test suite exists in this plugin. There is no PHPUnit config, no
`tests/` directory, and no CI wiring found. Treat any change here as needing manual
verification (activate/deactivate with Tainacan on and off, exercise the shortcode
with JS on and off) rather than assuming hidden test coverage.

## README vs this file

`README.md` is the contributor setup guide (requirements, install, Vue build, how to add
a module). This CLAUDE.md is the authoritative architecture reference; when the two
disagree, fix the README.
