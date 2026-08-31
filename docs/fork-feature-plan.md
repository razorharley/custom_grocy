# Fork feature plan: upload compression, row density, PWA/mobile modernization

This document tracks the plan for three quality-of-life improvements to this fork, aimed at
making the app nicer to use as a phone PWA:

1. Compress/resize photos at upload time (they currently come from smartphones at multi-MB,
   4000px+ resolutions and are stored raw).
2. Modernize the UI/PWA experience on mobile (add real offline-shell support, polish touch
   targets, refresh the visual theme).
3. Make list-view row height / thumbnail size configurable per table, so pictures are easier to
   use for identifying items at a glance.

None of these require a framework change or a full rewrite — the existing architecture already
has the building blocks (see "Why incremental works" below). This plan captures the concrete
approach, the files involved, and the phasing, so implementation can proceed feature by feature.

## Why incremental works

- `gumlet/php-image-resize` (GD-based) is already a dependency and already used for on-demand
  thumbnail downscaling (`services/FilesService.php::DownscaleImage`) — it's just never applied
  at upload time.
- A generic `Setting()` (global, `config.php`/env/override-file cascade, defined in
  `helpers/extensions.php:154`) and `DefaultUserSetting()` (per-user, backed by the existing
  `user_settings` key/value table, `helpers/extensions.php:179`) mechanism already exists and is
  used for dozens of settings — no new config subsystem or DB migration is needed for any of the
  three features below.
- List rows are server-rendered static HTML (`@foreach` in Blade views), not an opaque AJAX/JSON
  DataTables source — templating image sizes and CSS is a direct, mechanical edit. The existing
  per-table `datatables_state_<tableId>` user-setting pattern
  (`public/js/grocy_datatables.js`) is a direct template for a new per-table density setting.

## Scope decisions

- **Row density is per-table** (mirrors `datatables_state_<tableId>`), not one global setting.
- **UI modernization scope**: add a service worker for app-shell/offline caching, mobile CSS
  polish (touch targets, safe-area insets), a CSS custom-properties refactor of the theme
  (including a rebuilt night mode), and a DataTables Responsive/card view for narrow viewports.
  **Bootstrap 4→5 is explicitly out of scope for now** — it's flagged as high-risk because of
  BS4-pinned plugins (`tempusdominus-bootstrap-4`, a custom-forked `bootstrap-combobox`,
  `bootstrap-select`, the `datatables.net-*-bs4` package family) and would touch
  `data-toggle`/`data-target` attributes across all ~97 views. Worth a dedicated future effort,
  not bundled here.
- **Upload compression defaults**: max dimension 2000px (long edge, best-fit, never upscale),
  JPEG quality 85, PNG compression level 6, all overridable via `config.php`/env, with a master
  on/off switch.

---

## Feature 1: Upload-time image compression/resize

### Current state
- `controllers/Api/FilesApiController.php::UploadFile` (lines 82-120) streams the raw PUT body
  straight to disk via `fopen(..., 'xb')` in 1MB chunks — zero validation, zero processing.
- `services/FilesService.php::DownscaleImage` (lines 39-76) already uses `Gumlet\ImageResize` to
  produce cached `<name>__downscaledto<H>x<W>.<ext>` variants, but only on demand at *serve* time.
- Storage: `GROCY_DATAPATH/storage/<group>/<fileName>` (e.g. `productpictures/`), managed by
  `FilesService::GetFilePath`.
- Frontend upload: `Grocy.Api.UploadFile` in `public/js/grocy.js` (~line 153), raw XHR PUT,
  called from `productform.js`, `recipeform.js`, `equipmentform.js`, `userform.js`,
  `userfieldsform.js`.

### Implementation
1. **New global settings** in `config-dist.php`, next to other `Setting()` calls:
   - `Setting('FILES_IMAGE_UPLOAD_PROCESSING_ENABLED', true);`
   - `Setting('FILES_IMAGE_UPLOAD_MAX_DIMENSION', 2000);`
   - `Setting('FILES_IMAGE_UPLOAD_JPEG_QUALITY', 85);`
   - `Setting('FILES_IMAGE_UPLOAD_PNG_COMPRESSION', 6);`
   - `Setting('FILES_IMAGE_UPLOAD_MAX_FILESIZE_MB', 15);` — hard cap on the *raw* uploaded size
     before GD decode, to bound memory use for huge/corrupt files.

   All follow the existing `Setting()` idiom, so env var (`GROCY_FILES_IMAGE_UPLOAD_MAX_DIMENSION`)
   and settingoverride-file overrides work automatically with no extra code.

2. **`services/FilesService.php`**: add `ProcessUploadedImage(string $filePath)`:
   - If `getimagesize($filePath) === false` (not an image, e.g. a non-picture file group),
     return untouched — preserve raw-passthrough for non-image groups.
   - If raw file size on disk exceeds `FILES_IMAGE_UPLOAD_MAX_FILESIZE_MB`, delete it and throw
     (caught by the controller, returned as a 4xx) before ever loading into GD.
   - Otherwise `new ImageResize($filePath)`; only call `resizeToBestFit($max, $max)` if source
     width/height exceeds `FILES_IMAGE_UPLOAD_MAX_DIMENSION` (Gumlet's best-fit does not upscale,
     so small images pass through untouched — skip re-encoding entirely when no resize is
     needed, to avoid a pointless quality-85 re-compression of already-small images).
   - Set `$image->quality_jpg` / `$image->quality_png` from config, then
     `$image->save($filePath)` (overwrite in place — keeps the on-disk contract identical, no
     changes needed elsewhere).
   - Wrap in try/catch for `ImageResizeException`; on failure, log and leave the raw file as
     uploaded (fail open, matching today's zero-validation behavior).

3. **`controllers/Api/FilesApiController.php::UploadFile`**: after `fclose($fileHandle)`, if
   `GROCY_FILES_IMAGE_UPLOAD_PROCESSING_ENABLED`, call
   `FilesService::GetInstance()->ProcessUploadedImage($filePath)`. Also delete any stale
   `__downscaledto*` cached variants for this filename first (reuse the glob logic already in
   `FilesService::DeleteFile`, lines 89-98) — needed because product-picture filenames are
   client-generated and a re-upload can silently overwrite a filename, otherwise leaving a stale
   cached thumbnail referencing old image data.

4. **Basic image-type allow-list**: while touching this path, add an extension +
   `getimagesize()` sanity check for the known image file groups (`productpictures`,
   `recipepictures`, `userpictures`, `batterypictures`, etc. — check `grocy.openapi.json`'s
   `FileGroups` enum to confirm which groups are image-only vs. also used for other file types)
   restricting to `jpg/jpeg/png/webp/gif`. Natural to fix while already validating "is this an
   image" for compression purposes.

### Verification
- Upload a >2000px JPEG via the product picture form; confirm the stored file is ≤2000px on its
  long edge and meaningfully smaller in bytes.
- Upload a small (e.g. 200×200) image; confirm it is not upscaled/re-encoded.
- Re-upload (overwrite) a product's picture with a different image; confirm previously-cached
  thumbnails reflect the new image.
- Attempt an upload above `FILES_IMAGE_UPLOAD_MAX_FILESIZE_MB`; confirm a clean 4xx, not a PHP
  memory fatal.
- Toggle `FILES_IMAGE_UPLOAD_PROCESSING_ENABLED=false` via env; confirm raw-passthrough behavior
  returns.

---

## Feature 2: PWA/mobile UI modernization

### Current state
- Bootstrap 4.5.2, jQuery 3.6, DataTables 1.10.22 + bs4 plugins, no build tool (`package.json`
  deps land straight in `public/packages`).
- A web app manifest is generated dynamically (`controllers/SystemController.php::Manifest()`,
  route `/manifest`), but **no service worker exists anywhere** — installable, but not
  offline-capable.
- No SCSS/CSS variables: `public/css/grocy.css` (555 lines), `grocy_menu_layout.css` (503 lines),
  `grocy_night_mode.css` (376 lines, hardcoded per-selector color overrides).
- Rows are server-rendered static `<tbody>` markup with DataTables enhancing the existing DOM
  (not an AJAX/JSON source) — confirmed in `public/viewjs/stockoverview.js`.

### Implementation
1. **Service worker for app-shell/asset caching** (installable-offline PWA, not offline-data):
   - New `public/sw.js` — hand-written, no build step needed at this scale.
   - Register from `views/layout/default.blade.php` guarded by
     `if ('serviceWorker' in navigator)`, using the layout's existing `$version` variable as a
     cache-name suffix so a new release busts the cache (mirrors the existing `?v=` asset
     cache-busting already used for `public/packages`/`css`/`js` includes).
   - Strategy: cache-first for static assets (`/packages/*`, `/css/*`, `/js/*`, `/img/*` —
     already versioned via `?v=`, so cache-first is safe); network-only for `/api/*` and page
     navigation (a live household-data app should never serve stale stock/shopping-list data
     offline) with a simple "you're offline" fallback for failed navigation requests.
   - Use `skipWaiting()` + `clients.claim()` and delete old-versioned caches in the `activate`
     handler to avoid the classic "stale service worker after update" PWA footgun.

2. **Mobile-responsive CSS polish**: audit `grocy.css`/`grocy_menu_layout.css` for undersized tap
   targets (icon-only buttons, dropdown carets, DataTables toggle controls) and bump to ~44px
   minimum on mobile via media queries; add `env(safe-area-inset-*)` padding for notched phones
   when running as an installed PWA. Pure CSS, no markup/JS changes.

3. **CSS custom-properties refactor + night mode rebuild**: introduce a new
   `public/css/grocy_theme_vars.css` with a `:root { --grocy-color-bg; --grocy-color-text;
   --grocy-color-border; --grocy-row-padding; ... }` token set, loaded before `grocy.css`.
   Progressively replace hardcoded colors/spacing in `grocy.css`/`grocy_menu_layout.css` with
   `var(--grocy-*)`, file by file, verifying visually after each. Rewrite
   `grocy_night_mode.css` to redefine the tokens under `.night-mode { --grocy-color-bg: ...; }`
   instead of the current ~376 lines of per-component overrides — a real simplification and a
   systematic dark theme. **Do this together with Feature 3's row-density CSS**, since both
   touch row padding/spacing tokens in the same files — build the variables first, then have
   Feature 3 consume them.

4. **DataTables Responsive extension for a mobile card/list view**: add
   `datatables.net-responsive` (+ `-bs4`) to `package.json`, enable `responsive: true` in the
   relevant table initializations (`public/viewjs/stockoverview.js`, `products.js`,
   `shoppinglist.js`, etc.), and use `columns.responsivePriority` per column so the picture +
   name + primary action stay visible on narrow viewports while secondary columns collapse into
   an expandable row detail. This works with the existing server-rendered, non-AJAX rows without
   any markup rewrite. Verify no conflicts with the already-used `colReorder`/`rowGroup`/`select`
   plugins and the existing "Table options" popup (`grocy_datatables.js`).

### Verification
- DevTools → Application → Service Workers: confirm registration/activation; go offline and
  confirm the app shell (layout/CSS/JS) still loads with a friendly fallback instead of a
  browser error; re-check after bumping `$version` that old caches are purged.
- Manual mobile-viewport testing (DevTools emulation + a real phone) across stock overview,
  shopping list, and a form view, light and night mode.
- Visual diff of major views in both themes before/after the CSS-variable refactor.
- On a narrow viewport, confirm DataTables Responsive correctly collapses secondary columns and
  the expand/collapse row detail works, and that sort/search/column-visibility/row-grouping
  still function.

---

## Feature 3: Per-table configurable row density / thumbnail size

### Current state
- Picture `<img>` tags have no shared CSS class and a hardcoded
  `best_fit_width=64&best_fit_height=64` baked into the query string in
  `views/stockoverview.blade.php:443` and `views/products.blade.php:220`. `views/recipes.blade.php`
  uses `best_fit_width=400` for its card grid (separate use case). Single-item preview images in
  `productform.blade.php`/`recipeform.blade.php`/`userform.blade.php` (`best_fit_width=400`) are
  **out of scope** — those are single-picture previews, not list rows.
- `views/shoppinglist.blade.php` has **no picture column at all**, even though `$product` is
  already resolved per-row in the loop (`$product->picture_file_name` is trivially available) —
  small, low-risk related win to add.
- Existing per-table user-setting pattern to mirror: `datatables_state_<tableId>` and
  `datatables_rowGroup_<tableId>` in `public/js/grocy_datatables.js` (lines ~10-64, ~367-404),
  backed by `Grocy.FrontendHelpers.SaveUserSetting`/`DeleteUserSetting`
  (`public/js/grocy.js:421,444`) → `UsersService::SaveUserSetting`/`GetUserSetting`
  (`services/UsersService.php:71-157`) → generic `user_settings` key/value table. **No
  schema/migration needed.**
- The existing "Table options" popup (`.change-table-columns-visibility-button` handler,
  `grocy_datatables.js` ~lines 190-355, a `bootbox.dialog`) is the natural UI extension point —
  it already manages per-table state the same way this feature needs to.

### Implementation
1. **Per-table density setting**, key pattern `list_row_density_<tableId>` (mirrors
   `datatables_state_<tableId>`), three presets: `compact` / `normal` (default — matches today's
   64×64 exactly, zero visual change for non-adopters) / `large`. Define the pixel sizes and row
   padding per preset once, centrally (a small static helper, e.g. on `UsersService` or a new
   function in `helpers/extensions.php`), so every controller/view resolves density the same way
   instead of duplicating the mapping.

2. **Shared CSS class + templated dimensions**: add `class="list-row-picture"` to the picture
   `<img>` in `stockoverview.blade.php:443`, `products.blade.php:220`, and add a new picture
   `<td>`/`<img>` to `shoppinglist.blade.php` (near the existing barcode `<td>`, guarded the same
   way as stockoverview's `@if(!empty(...))`). Replace hardcoded
   `best_fit_width=64&best_fit_height=64` with PHP-interpolated values resolved once per request
   from the table's current density setting, passed down from the relevant page controller (same
   pattern already used for other per-view `$userSettings[...]` values).

3. **Row CSS keyed to density**: add a density class per table container (e.g.
   `<table id="stock-overview-table" class="row-density-normal">`) and matching CSS rules built
   on the Feature 2 CSS-variable groundwork (`.row-density-compact { --grocy-row-padding: ...; }`
   etc.) rather than duplicating full rule sets per tier.

4. **Settings UI**: extend the existing "Table options" `bootbox.dialog` in
   `grocy_datatables.js` with a "Row density" radio group (Compact/Normal/Large) alongside the
   existing column-visibility/row-grouping controls, calling
   `Grocy.FrontendHelpers.SaveUserSetting('list_row_density_' + tableId, value)` on change.
   Since image dimensions are baked server-side into the row markup, changing density requires a
   reload — call `location.reload()` after saving.

5. **Shopping list picture column**: register the new column in
   `public/viewjs/shoppinglist.js`'s DataTables `columnDefs` (careful — inserting a column shifts
   subsequent column indices in that config, same care needed in `stockoverview.js`/`products.js`
   if column defs reference indices there too).

### Is a full redesign needed?
No. Rows are already server-rendered static HTML (not opaque AJAX/JSON), the generic
`user_settings` store already provides exactly the persistence layer needed with zero schema
change, and the "Table options" popup is an already-built, already-wired UI extension point that
already manages per-table state the same way. It's a mechanical, incremental change.

### Verification
- Set density to each of compact/normal/large per-table (confirm each table remembers its own
  setting independently); reload stock overview, products, and shopping list; confirm thumbnail
  size and row spacing change consistently.
- Confirm default (`normal`, no setting saved yet) renders identically to current production
  behavior — regression check.
- Confirm shopping list now shows correct per-row product pictures, gracefully empty when a
  product has no picture.
- Confirm DataTables sort/search/column-visibility/row-grouping still work on shopping list after
  the new column is inserted.
- Confirm the setting persists across logout/login via the `user_settings` table.

---

## Cross-feature notes
- Feature 3's per-table density presets (serve-time thumbnail sizes, e.g. 40/64/96-128px) are
  independent of Feature 1's upload-time max-dimension cap (2000px) — the former bounds what's
  served/cached, the latter bounds what's stored as the original. Keep the upload cap comfortably
  above the largest density preset and the 400px form-preview size so there's never a stored
  original smaller than a requested thumbnail.
- Feature 2's CSS-variable/night-mode work and Feature 3's row-density CSS touch the same files
  (`grocy.css`, spacing/color tokens) — implement Feature 2's variable groundwork first (or in
  the same session), then build Feature 3's density CSS on top of it.
- No DB migration is needed for any of the three features — `migrations/` (numbered `.sql`/`.php`
  files) is untouched.

## Recommended phasing
1. **Feature 1** (upload compression) — smallest, fully self-contained, no CSS/UI entanglement.
2. **Feature 2, items 1-2** (service worker + mobile CSS polish) — independent quick wins.
3. **Feature 2 item 3 (CSS variables + night mode) together with Feature 3** (per-table row
   density, incl. shopping list picture column) — shared CSS surface, build together.
4. **Feature 2 item 4** (DataTables Responsive/card view) — do last, since it benefits from
   Feature 3's already-added `list-row-picture` class and density groundwork being in place, and
   needs its own dedicated testing pass against `colReorder`/`rowGroup`/`select`/Table-options
   interactions.

## Critical files
- `controllers/Api/FilesApiController.php`, `services/FilesService.php`, `config-dist.php`,
  `helpers/extensions.php`
- `views/stockoverview.blade.php`, `views/products.blade.php`, `views/shoppinglist.blade.php`,
  `views/layout/default.blade.php`
- `public/js/grocy_datatables.js`, `public/js/grocy.js`, `public/viewjs/stockoverview.js`,
  `public/viewjs/shoppinglist.js`
- `public/css/grocy.css`, `public/css/grocy_menu_layout.css`, `public/css/grocy_night_mode.css`
  (+ new `grocy_theme_vars.css`)
- New: `public/sw.js`
