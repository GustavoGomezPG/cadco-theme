# CADCO theme

A batteries-included WordPress block-theme starter built for [Proto-Blocks](https://github.com/GustavoGomez092/Proto-Blocks) development. It ships with a clean, brand-free foundation: neutral Tailwind tokens, vendored animation libraries (GSAP, SplitText, Lottie, Lenis), a builder-canvas page editor, and CI deploy workflows for WP Engine.

Proto-theme is designed to be forked once per project. Swap the colors in `tailwind-theme.css`, drop your blocks into `proto-blocks/`, replace the intro animation and favicon, wire up the deploy workflows, and you have a production-ready block theme.

---

## Requirements

- WordPress 6.9+
- PHP 8.0+
- Proto-Blocks plugin (auto-prompted on activation via TGMPA)

---

## Activation and Required Plugins

When you activate Proto-theme, WordPress will display a **"Install Required Plugins"** notice at the top of the dashboard (powered by TGM Plugin Activation). Install all flagged plugins before building:

| Plugin | Source | Required |
|---|---|---|
| **Safe SVG** | WordPress.org | Yes |
| **Yoast SEO** | WordPress.org | Yes |
| **Proto-Blocks** | GitHub (latest release) | Yes |
| **Wordfence Security** | WordPress.org | Recommended |

Click "Begin installing plugins", check all items, and choose "Install". After installation the notice will resolve automatically.

> **Note on Wordfence:** It is marked recommended rather than required. You can safely skip it during local development and install it only on staging/production environments.

---

## The Builder Canvas (Default Page Editor)

Proto-theme configures all **Pages** to use the builder canvas by default (`page.html`). This means:

- The default WordPress post-title input is **hidden from the editing canvas** so blocks fill the full viewport edge-to-edge.
- The page title is not gone — it is moved to the **"Page Title" panel** in the document sidebar (right side, under the "Summary" section). Edit it there; it continues to power the URL slug, navigation menus, browser tab, SEO title, and breadcrumbs.
- All other post types (posts, custom post types) are unaffected and render normally with a visible title.

If you want to disable the builder canvas for a specific page, open the page, go to the document sidebar, and switch its template to a different one.

---

## Page Transitions (Taxi.js)

Proto-theme ships [Taxi.js](https://taxi.js.org/) 1.9.1 (with its `@unseenco/e`
2.5.0 event-emitter dependency), vendored as UMD builds so the theme stays
build-free. Same-origin links swap the page's `<main>` in place; the header,
footer, Lenis scroll instance and intro overlay persist. The default
transition is a GSAP fade, and `prefers-reduced-motion: reduce` makes it an
instant swap.

### Markup requirement

Every front-end template must wrap its `<main>` group:

```html
<div data-taxi>
  <div data-taxi-view>
    <!-- wp:group {"tagName":"main", …} --> … <!-- /wp:group -->
  </div>
</div>
```

Header and footer template parts stay **outside** the wrapper. `templates/index.html`,
`templates/page.html` and `templates/single.html` already do this. If the
wrapper is missing, transitions are disabled and a warning is logged to the
console.

### Writing blocks that survive a swap

A block's `view.js` is re-executed automatically on every navigation — the
theme stamps `data-taxi-reload` onto any enqueued `<script>` tag whose handle
starts with `proto-blocks-` (Proto-Blocks' per-block script prefix), and
Taxi's default `reloadJsFilter` re-runs any script tagged that way. Plain
IIFE blocks need no changes.

Two cases need the lifecycle event instead:

- Blocks declaring `viewScriptModule` in `block.json`. These are registered
  through WordPress's Script Modules API rather than `wp_enqueue_script()`, so
  they're printed outside the `script_loader_tag` filter entirely — the theme
  never gets a chance to tag them — and even if it could, an ES module only
  evaluates once per resolved URL, so re-appending the tag would not re-run
  it anyway. **This is not just a Proto-Blocks concern**: it's a general
  WordPress limitation that also affects *core* blocks. WordPress's own
  Interactivity API (`@wordpress/block-library/navigation/view-js-module`,
  and plugins that hook into it — e.g. WooCommerce's `customer-account.js`)
  ships as `type="module"` and hydrates `data-wp-interactive` regions once
  at load, with no observer for DOM inserted later by a Taxi swap. Core
  blocks that depend on it — the image lightbox, the query loop's enhanced
  pagination, the file block — go inert inside `<main>` after a client-side
  navigation. There is no `data-taxi-reload`-style fix for these; if a page
  needs one of them, either add it to `proto_taxi_ignore_urls` (full page
  loads that route) or accept the degradation.
- Code that must react to a navigation without owning a block script.

```js
document.addEventListener('proto:page-ready', (e) => {
  // fires on initial load AND after every navigation
  init(e.detail.container) // the [data-taxi-view] element
  // e.detail.url is also available (the new page's URL)
})

document.addEventListener('proto:page-leave', (e) => {
  teardown(e.detail.container) // only { container } is provided here
})
```

### Custom transitions

```js
window.protoTaxi.addTransition('slide', class extends window.protoTaxi.Transition {
  onLeave({ from, done }) { /* animate out, then */ done() }
  onEnter({ to, done })   { /* animate in, then */  done() }
})
```

```html
<a href="/about" data-transition="slide">About</a>
```

`window.protoTaxi` exposes:

| Property | What it is |
|---|---|
| `core` | The Taxi `Core` instance — `navigateTo()`, `preload()`, `addRoute()`, cache control |
| `Transition` | Alias for `window.taxi.Transition`, the base class custom transitions extend |
| `addTransition(name, TransitionClass)` | Registers a transition usable via `<a data-transition="name">` |

### Which links are intercepted

Same-origin links, excluding: links inside the admin bar (`#wpadminbar`), links
to `/wp-admin` or `wp-login`, `mailto:` and `tel:` links, `[download]` links,
hash-only links (`href="#…"`), `[target]` links, `[data-taxi-ignore]` links,
and the two WooCommerce add-to-cart triggers (`.add_to_cart_button` and
`.wc-block-components-product-button a`). Links to the WooCommerce cart,
checkout and my-account pages are marked `data-taxi-ignore` server-side.
Forms always submit with a full page load — Taxi only intercepts `<a>` clicks.

### Routes this integration doesn't cover

The `[data-taxi]` / `[data-taxi-view]` wrapper only exists because this
theme's own templates (`templates/index.html`, `templates/page.html`,
`templates/single.html`) put it there. Any route rendered by a **plugin-
supplied** block template never gets it — WooCommerce, for example, ships
its own `archive-product`, `single-product` and `taxonomy-product_cat`
templates, so `/shop/` and every product page have zero `[data-taxi-view]`
elements. Clicking into one still works — Taxi's `createCacheEntry` throws
on the missing wrapper, the `.catch` falls through to a real
`window.location` navigation — but it wastes a full WordPress render on
every click, and, because `enablePrefetch` defaults to `true`, on every
hover/focus too (`preload()`'s catch logs a console warning each time).

If a fork adds a plugin whose templates aren't wrapped, either:

- add the wrapper to that plugin's templates (override them in the theme), or
- add the route's URL(s) to `proto_taxi_ignore_urls` so links to it stay full
  page loads and skip the wasted prefetch/click round-trip.

The WooCommerce shop page is handled in code already — `wc_get_page_id('shop')`
is included in the theme's `proto_taxi_ignore_urls` default alongside cart,
checkout and my-account, since it's the one plugin-supplied route linked from
the default navigation. Other WooCommerce routes (individual products,
product categories) are not — add them via the filter if needed.

### Known behaviour: Back/Forward during a transition

The fade transition takes ~0.9s (0.4s out, 0.5s in). If the user presses
Back or Forward **while one is still running**, Taxi does not queue or
interrupt it — `allowInterruption` is `false` — it silently restores the
previous history entry, logs `A transition is currently in progress` to the
console, and the popstate navigation is dropped. This is stock Taxi
behaviour, not a bug in this integration.

To shrink the window, shorten the tween durations in the `ProtoFade`
transition in `scripts/proto-taxi.js` — 0.25s out and 0.3s in roughly halves
it and reads as snappier anyway.

**Do not reach for Taxi's `allowInterruption: true` to solve this.** The
synchronisation layer in `scripts/proto-taxi.js` assumes one navigation at a
time. With interruption enabled two navigations overlap, each emitting its own
`NAVIGATE_IN`, and the order is decided by which fetch finishes first rather
than which link was clicked first. The visible content comes from whichever
renderer updated last; the head tags come from whichever `NAVIGATE_IN` emitted
last. Those can disagree, leaving the document advertising one page's
`canonical` and `og:url` while displaying another — wrong for crawlers, share
sheets and analytics, and with nothing visibly broken on screen to reveal it.
The announcer would also read the wrong title. Making the option safe requires
threading a per-navigation token through `syncBodyClass`, `syncHead`,
`syncNavState` and `syncAdminBar` so each can check whether it still belongs to
the current navigation before touching the document.

### PHP filters

| Filter | Purpose |
|---|---|
| `proto_taxi_enabled` | Master switch. `add_filter('proto_taxi_enabled', '__return_false');`. Always `false` in `wp-admin` and on JSON requests, regardless of the filter. |
| `proto_taxi_reload_handles` | Extra script handles (beyond the `proto-blocks-` prefix) to mark `data-taxi-reload`. Empty by default. |
| `proto_taxi_denied_handles` | Handles that must never be re-run. Defaults to the theme's own animation/runtime scripts (`proto-gsap`, `proto-split-text`, `proto-scroll-trigger`, `proto-lottie`, `proto-lenis`, `proto-taxi-e`, `proto-taxi`, `proto-taxi-init`, `proto-init`, `proto-intro`) — re-running any of these would create a second Lenis instance, RAF loop or Taxi Core. The deny list wins over the `proto-blocks-` prefix. |
| `proto_taxi_ignore_urls` | Extra URLs whose links get `data-taxi-ignore`. Defaults to the WooCommerce cart/checkout/my-account/shop permalinks when WooCommerce is active, otherwise empty. See "Routes this integration doesn't cover" above for why `shop` is included. |

### Upgrading Taxi

`taxi.umd.js` externalizes its dependency and reads `window.E` at runtime,
which `e.umd.js` provides — the two must always be upgraded together. Run
this from a scratch directory (not inside the theme):

```bash
npm pack @unseenco/taxi@<version> @unseenco/e@<version>

mkdir -p taxi-upgrade e-upgrade
tar -xzf unseenco-taxi-<version>.tgz -C taxi-upgrade --strip-components=1
tar -xzf unseenco-e-<version>.tgz -C e-upgrade --strip-components=1

# copy only the UMD builds — never the .map files, which reference sources
# the theme doesn't ship and would leave broken sourcemap references
cp taxi-upgrade/dist/taxi.umd.js e-upgrade/dist/e.umd.js /path/to/proto-theme/scripts/

rm -rf unseenco-taxi-<version>.tgz unseenco-e-<version>.tgz taxi-upgrade e-upgrade
```

`npm pack` only writes `.tgz` tarballs to the current directory — it does not
extract them, so the `tar` step above is required before there is a `dist/`
to copy from. Vendored files must stay byte-identical to the npm package's
`dist/` originals; do not hand-edit them.

Then bump the two `version` values in the `$libs` map in `functions.php`
(the `taxi-e` and `taxi` entries) to match, and keep the `'taxi' => [...,
'deps' => ['proto-taxi-e']]` dependency in place so `e.umd.js` always loads
first.

### Running the E2E suite

**Prerequisite:** the site must use pretty permalinks (Settings → Permalinks
→ "Post name", i.e. `/%postname%/`), not "Plain". Under plain permalinks
every page resolves to a `/?page_id=…` (or `/?p=…`) URL whose path is just
`/`, and `proto_taxi_mark_ignored_links()` in `inc/proto-taxi.php`
deliberately skips a bare `/` (it would otherwise substring-match every
internal href on the site) — so the ignore-URL marking it tests never fires.
Several assertions in `tests/e2e/php-integration.spec.js` depend on real
paths being present.

```bash
npm install && npx playwright install chromium
./tests/fixtures/setup.sh          # creates /taxi-test-a/ and /taxi-test-b/
npm test
```

Point at another site with `PROTO_BASE_URL=https://example.test npm test`.
The `tests/`, `playwright.config.js`, `package.json` and `package-lock.json`
paths are all `export-ignore`d — none of this ships in the release zip built
by `git archive`.

---

## WooCommerce: catalogue only

WooCommerce is installed for its product post type, its admin editing
experience and its product URL structure. The site does not sell anything.

`inc/cadco-woocommerce.php` turns commerce off. WooCommerce core has no setting
for this — verified against 10.9.4, and the official Cart and Checkout FAQ
documents no supported way to disable purchasing — so it is done with hooks:
`woocommerce_is_purchasable` returns false, the add-to-cart template actions are
removed, `woocommerce_payment_gateways` returns an empty array, the
cart-fragments script is dequeued, and cart / checkout / my-account redirect to
the catalogue.

Everything is behind one filter, so selling can be switched back on without
unpicking the file:

```php
add_filter('cadco_commerce_disabled', '__return_false');
```

Products deliberately stay **public**. Making the post type non-public would
destroy the product URLs below.

### Required site configuration

These are database settings, not code — a fresh environment needs them set or
product URLs will differ from production:

| Setting | Value | Where |
|---|---|---|
| Shop page slug | `products` | Pages → the WooCommerce "Shop" page |
| Product permalink | Custom base `/products/%product_cat%/` | Settings → Permalinks → Product permalinks |
| Site visibility | Live (not "Coming soon") | WooCommerce → Settings → Site visibility |

That yields:

```
/products/                                   catalogue archive
/products/widgets/test-widget/               product in a top-level category
/products/widgets/gadgets/nested-widget/     product in a sub-category
```

Category nesting is handled by WooCommerce itself: it walks the full ancestor
chain of the deepest assigned category, so arbitrarily deep hierarchies work.
`woocommerce_product_post_type_link_parent_category_only` flattens it to the
top-level parent if that is ever wanted.

**Do not set the product base to a bare `/%product_cat%/`.** It reads like the
tidier URL, but a product base starting at the site root is a greedy catch-all
that swallows every page and post — the entire site 404s except the front page.
WooCommerce only enables the verbose page rules that could disambiguate it when
the base contains the shop slug (`class-wc-admin-permalink-settings.php:205`),
which is exactly why the `/products/` prefix is used here.

### Admin cleanup

The commerce-only admin surfaces are removed too, so the WooCommerce menu shows
only what this site can actually manage.

| Removed | How |
|---|---|
| Analytics, Marketing, Home, Coupons, store setup flows, payment/shipping upsells | `woocommerce_admin_features` filter |
| Settings tabs: Payments, Shipping, Tax, Accounts & Privacy, Emails, Point of Sale | `woocommerce_get_settings_pages` filter |
| Orders, Reports, Extensions | `remove_submenu_page()` |

What remains: **Products** with all its screens (All Products, Add new, Brands,
Categories, Tags, Attributes, Reviews), and **WooCommerce → Settings / Status**.
Settings keeps General, Products, Site visibility, Advanced and any Integration
tabs.

### Blocked, not just hidden

Removing a menu item is cosmetic — WordPress still serves the screen to anyone
who types the URL. An `admin_init` guard refuses the commerce screens outright:

| Request | Result |
|---|---|
| `admin.php?page=wc-orders`, `wc-reports`, `wc-addons` | 403 |
| `admin.php?page=wc-admin&path=/analytics\|/extensions\|/marketing\|/customers` | 403 |
| `edit.php?post_type=shop_coupon` | 403 |
| `admin.php?page=wc-settings&tab=<removed tab>` | 302 → settings root |

Removed tabs redirect rather than dying: the tab is a query arg on a page that
is legitimately available, so bouncing a stale bookmark to General beats an
error page.

This is deliberately a list of explicit matches rather than a capability change.
Stripping `manage_woocommerce` would be the blunt route and would take
WooCommerce → Settings and Status with it. `wc-admin` paths are matched by
**prefix**, never by blocking the `wc-admin` page wholesale, because that page
is the root of the WooCommerce Admin app.

Three things worth knowing:

- `launch-your-store` is deliberately left enabled. WooCommerce only registers
  the Site visibility settings tab when that feature is on
  (`class-wc-admin-settings.php:62`), so disabling it as "store setup cruft"
  silently removes a legitimate setting.
- Settings tabs must be removed via `woocommerce_settings_tabs_array`, not
  `woocommerce_get_settings_pages`. Each settings page registers its own tab
  from its constructor, so filtering the pages array afterwards leaves the tab
  in the nav. `WC_Admin_Settings::get_settings_pages()` also memoises into a
  static and may build its list before this theme loads.
- **Known limitation:** with this layer active, `admin.php?page=wc-admin`
  returns 403 — disabling the WooCommerce Admin features unregisters the app
  root. Nothing the site uses depends on it today: "Add new product" uses the
  classic `post-new.php?post_type=product` editor, which works in full
  (General, Inventory, Shipping, Linked Products, Attributes, Variations,
  Advanced, gallery, categories). But WooCommerce's newer **block-based product
  editor** is served from `wc-admin&path=/add-product`, so it would not load
  while this is on. If that editor is ever wanted, re-enable the relevant
  features:

  ```php
  add_filter('cadco_disabled_wc_admin_features', function ($features) {
      return array_diff($features, ['analytics']); // find the one that re-registers wc-admin
  });
  ```

Both lists are filterable — `cadco_disabled_wc_admin_features` and
`cadco_disabled_wc_settings_tabs` — and everything is behind
`cadco_commerce_disabled`.

### Product templates

`templates/single-product.html` and `templates/archive-product.html` override
WooCommerce's blockified templates. Both are wrapped in the `[data-taxi]` /
`[data-taxi-view]` structure, so product pages transition like every other route
instead of falling back to full page loads.

Because those templates carry the wrapper, `inc/cadco-woocommerce.php` also
removes the shop page from `proto_taxi_ignore_urls()` — the upstream theme
excludes it precisely because stock WooCommerce templates have no wrapper, and
that reasoning does not apply here.

**single-product.html** is still WooCommerce's own markup, with the add-to-cart
form and loop button removed. **If WooCommerce's templates change upstream, this
copy does not.** Re-diff it against
`plugins/woocommerce/templates/templates/blockified/` after a major WooCommerce
upgrade.

**archive-product.html** is no longer WooCommerce's markup. It is the designed
catalogue listing: one `proto-blocks/cadco-product-archive` block above the
closing `cadco-intro` call to action. That one block serves the shop page and
every category and sub-category under it — the breadcrumb, title, rail and grid
are all read from the query, so there is nothing per-category to author and
nothing to keep in sync when a category is added.

It runs **its own `WP_Query`** rather than the loop the archive already ran, so
the same block also works on the shop page and on the editor canvas, where there
is no loop to read. Paging therefore travels in `?ppage=`, not `paged`:
borrowing the main query's parameter would mean every page link had to be a URL
the main query could satisfy too. The refinement select travels in `?psize=`.

The rail is headed by the category whose family it lists, which is not always
the category being viewed: a leaf with no children of its own borrows its
parent's family and highlights itself inside it, because that is the same
picture one level down rather than an empty rail. **View All is drawn only when
those two differ** — it is the way back out to the whole category, so on the
category the rail is already headed by it would link to the page you are on. It
carries no query string, so it clears the size refinement along with the
sub-category.

The rail's refinement select is driven by a product attribute taxonomy — by
default `pa_size`, set by the **Refine by attribute** control. It is left out
entirely when that attribute does not exist, or when no product in the category
carries it, so it never offers a choice that would return nothing.

Three deliberate departures from the Figma frame, all because the frame draws
one fixed case and the block renders every case:

- **It uses the 1440 site shell, not the 1140 column the page sections use.**
  The archive sits directly under the header and above the footer, and both of
  those cap at 1440; held to 1140 it read as pinched on any screen wider than
  1440, where the chrome keeps growing and the listing would not. The cards
  therefore run wider than the frame's 234px — the frame leaves ~200px of page
  empty to the right of its last column, which reads as composition at one fixed
  width and as a pinched listing at every other. The column count is still the
  frame's three; the **Columns** control goes to four, which lands the cards back
  on 234 at 1440.
- **Product photographs are contained, not cropped.** The design's slot is
  186×116 (1.6:1) with an image cut to fit; the real catalogue runs from 1:1 to
  3.2:1, and `cover` would take the top and bottom off every square one.
- **There is pagination.** The frame draws fifteen cards above a count of 28, so
  it is already showing one page of a longer list without drawing the control
  that reaches the rest.

One known-stale setting it works around: `woocommerce_shop_page_id` currently
names a post that no longer exists on this install, and
`wc_get_page_permalink( 'shop' )` answers that with the **home page**. The block
falls back to the page named by the product permalink base (`/products/`) so the
first breadcrumb still points at the catalogue. Pointing the option at the real
Products page would be the tidier fix, but it would also make `is_shop()` true
there, which hands `/products/` to this template instead of its built page — so
it is deliberately left alone.

### The single product page

`templates/single-product.html` is no longer WooCommerce's markup either. It is
four blocks above the closing call to action:

| Block | What it shows |
|---|---|
| `cadco-product-hero` | Breadcrumb, photograph, name, introduction, the short description as bullets, list price, call to action |
| `cadco-product-specs` | The tinted band: specifications grouped under tags, features, the warranty note, spec sheet and manual |
| `cadco-product-resources` | The documents tagged to the product, then a scrollable strip of video stills |
| `cadco-related-products` | A scrollable row of the catalogue's own product cards |

Each reads the product being viewed, so there is nothing per-product to author.
On the editor canvas there is no product, so each falls back to a real one —
the resources block picks the most recent product that actually *has*
resources, because an empty section teaches an editor nothing.

**Specifications are parsed back out of the product description**, because that
is where the catalogue puts them: a `<h3>Specifications</h3>` list of
label/value pairs and a `<h3>Features</h3>` list, which is also the shape an
editor produces in the block editor. The design groups them — Size, Power,
Freight Class — and that grouping is stated once in `inc/cadco-products.php`.
A label no group claims lands in a trailing **Details** group rather than being
silently dropped. If a future import carries them as real WooCommerce
attributes, filter `cadco_product_spec_rows` and `cadco_product_features` and
nothing above that file has to change.

**Documents and videos come from the `resource` post type**, matched through
`resource_product` — the same taxonomy the resource centre filters on, whose
term slug matches the product's own slug. One document shared by a dozen ovens
is one resource carrying a dozen product tags, not twelve copies. A consequence
worth knowing: everything tagged to a product also appears in the resource
centre's listing, because that page lists all resources.

Three things are deliberately shared rather than copied, each with the same
reasoning — a second copy is a second copy to get wrong:

- **The product card** (`inc/cadco-products.php` + `assets/css/cadco-product-card.css`)
  is drawn by both the catalogue grid and the related-products row.
- **The video dialog** (`assets/js/cadco-video-modal.js` + its stylesheet) is
  opened by both the resource centre and the product page. It was the resource
  library's own and moved out when the product page needed it.
- **The rails** (`assets/js/cadco-rail.js` + its stylesheet) drive the video
  strip and the related-products row, which are the same control drawn twice.

> **The card is styled in CSS, not Tailwind, and must stay that way.**
> Proto-Blocks' Tailwind scanner only reads files inside a block's own folder
> (`template.php`, `{block}.php`, `style.css`). A partial shared between two
> blocks has no folder it could live in, so utilities written there compile to
> nothing at all — which is how the card first shipped with no border, no shadow
> and no padding. Anything shared between blocks needs real CSS.

#### Vertical rhythm, and the "flush" call to action

Every gap on these two templates is a measurement off the 1440 frames, and each
one is owned by exactly one block — the section **above** the gap carries it in
its bottom padding. That is why `cadco-product-resources` drops its bottom
padding when it draws the closing rule (the rule is then the section's own
bottom edge, full bleed like the tinted band above it), and why the two
catalogue blocks end on an unusually large floor:

| Boundary | Frame |
|---|---|
| Header → breadcrumb | 118 |
| Hero call to action → specifications band | 129 |
| Specifications band → *Resources & Downloads* | 119 |
| Video arrows → closing rule | 105 |
| Closing rule → *Related Products* | 95 |
| Related cards → arrows | 62 |
| Related arrows → closing call to action | 109 |
| Catalogue grid → closing call to action | 160 |

The frames run paper straight from the last rail into the closing call to
action, so that band adds **no top space of its own**. `cadco-intro` has a
`density` of `flush` for exactly that: no top padding, no dead margin above the
heading from an eyebrow those instances leave empty, and the frame's own
heading-to-button and button-to-footer distances. Every other density is
untouched, so the six instances on the other pages render what they always did.

### Test catalogue content

`scripts/test-data/` holds throwaway catalogue content, so the archive has
something real to lay out before the client's own import exists. Everything it
writes carries a flag, and the removal script takes all of it back out again
without touching anything hand-made — the six demo products and the four
top-level categories that predate it survive.

```bash
# 50 products scraped from the live cadco-ltd.com catalogue
wp eval-file scripts/test-data/import-test-products.php <products.json> [sync]

# derive a Size attribute from what those products say about themselves
wp eval-file scripts/test-data/assign-size-attribute.php        # dry run
wp eval-file scripts/test-data/assign-size-attribute.php go

# their documents and videos, as resources, plus the freight class
wp eval-file scripts/test-data/import-test-resources.php <extras.json> <products.json>

# take it all back out: products, resources, images and the terms they created
wp eval-file scripts/test-data/remove-test-products.php         # dry run
wp eval-file scripts/test-data/remove-test-products.php go
```

| Flag | On | Set by |
|---|---|---|
| `_cadco_test_product` | the product or resource, and any image sideloaded for it | import, resources |
| `_cadco_test_source` | the product (the URL it was scraped from) | import |
| `_cadco_test_term` | only the `product_cat`, `pa_size`, `resource_media` and `resource_product` terms the scripts had to **create** | import, size, resources |

The import is idempotent: a product whose SKU is already in the catalogue is
skipped, so an interrupted run can simply be repeated. `sync` pushes a changed
JSON onto the products already imported, rewriting the name, price and
descriptions and touching nothing else. Removal is permanent rather than to the
trash — this is throwaway content, and leaving a hundred and fifty posts in the
trash would only be a second cleanup.

**The resource import grows the resource centre.** It adds ~100 resources, which
the resource centre lists along with everything else, and ~50 more options to
its "Show All Products" filter. That is the data model working as designed — the
product page is the filtered view of the same set — but it does change a page
that was signed off with 26 resources. The removal script takes them back out.

---

## Scaffolding a Block

All custom blocks live in `proto-blocks/`. Each block is a folder containing at minimum a `block.json` and a `template.php`. Proto-Blocks discovers all folders in this directory automatically — no registration code needed.

**The fastest way to scaffold:**

```bash
wp proto-blocks create my-block --title="My Block" --fields="heading:text,body:wysiwyg"
```

This creates `proto-blocks/my-block/block.json` and `proto-blocks/my-block/template.php` with the declared fields pre-wired.

**Manual scaffold — minimum viable block:**

1. Create `proto-blocks/my-block/block.json` with a `protoBlocks` key defining fields and controls.
2. Create `proto-blocks/my-block/template.php` with PHP/HTML markup. Mark editable elements with `data-proto-field="fieldName"` attributes.
3. Save. The block appears in the "Proto Blocks" inserter category immediately (no build step).

If the block does not appear after saving, clear the Proto-Blocks template cache:

```bash
wp proto-blocks cache clear
```

For a complete field/control reference see the Proto-Blocks plugin documentation.

---

## Customizing Design Tokens

All Tailwind utility tokens are declared in `tailwind-theme.css` under a single `@theme {}` block. This file is read by Proto-Blocks' server-side Tailwind compiler — any token you define here becomes a Tailwind utility class available in every block.

The starter ships with a neutral grayscale ramp and one placeholder accent:

```css
--color-accent: #2563eb; /* placeholder accent — change me */
```

Replace these values with your brand colors. Token names become utility class suffixes: `--color-accent` → `bg-accent`, `text-accent`; `--font-display` → `font-display`; `--text-h1` → `text-h1`; and so on.

After editing `tailwind-theme.css`, reload any open editor tabs to pick up the new classes in block previews.

---

## Animation Globals

Proto-theme enqueues all animation libraries as self-hosted scripts and exposes them as window globals so blocks and inline scripts can use them without bundling:

| Global | Library | Version |
|---|---|---|
| `window.gsap` | GSAP Core | 3.15.0 |
| `window.SplitText` | GSAP SplitText | 3.15.0 |
| `window.ScrollTrigger` | GSAP ScrollTrigger | 3.15.0 |
| `window.lottie` | lottie-web (light) | 5.13.0 |
| `window.Lenis` | Lenis smooth scroll | 1.1.13 |

Lenis is initialized automatically by `scripts/proto-init.js` and exposed as `window.__protoLenis`. To pause smooth scroll during a transition (e.g., while a modal is open), call `window.__protoLenis.stop()` and `window.__protoLenis.start()`.

All library files live in `scripts/` and are versioned by their `filemtime`, so browsers bust the cache on update automatically.

---

## Intro Animation and Favicon

### Intro overlay

The intro overlay plays once per browser session and fades out before the page is visible. It is powered by `scripts/proto-intro.js` and reads a Lottie JSON file pointed to by the `data-lottie-url` attribute.

To swap the animation, replace `assets/lottie/intro.json` with your own Lottie file. The overlay dimensions are controlled by `.proto-intro__lottie` in `style.css`, currently `clamp(260px, 80vw, 420px)` with `aspect-ratio: 520 / 200` to match the shipped composition. If your replacement has a different aspect ratio, update that `aspect-ratio` to match its `w`/`h` or the animation will letterbox inside the container.

The shipped intro is the Cadco wordmark (520×200, 110f @60fps, 1.83s): the **C** outline draws on with a trim path while its fill cross-fades in underneath, and `a`,`d`,`c`,`o` stagger in to complete the word. The stroke layer is clipped by a track matte (`td`/`tt`) of the same glyph — Lottie strokes are centre-aligned, so without the matte the stroke straddles the outline and the C visibly deflates when the stroke fades out.

`proto-intro.js` ends the overlay on the Lottie `complete` event, so the overlay's lifetime is driven by the animation's `op` — a longer animation delays the site becoming interactive (capped by the 8 s safety timeout).

To disable the intro entirely, remove the `wp_body_open` hook and the `wp_head` script in `functions.php` (the two blocks near the bottom of the file).

### Favicon

The theme registers its own site icons from `assets/img/`, bypassing the WordPress Customizer setting. Every URL includes a `filemtime` cache-buster so browsers pick up changes immediately.

| File | Emitted as | Purpose |
| --- | --- | --- |
| `favicon.svg` | `rel="icon"` (`image/svg+xml`) | Primary icon; scales to any size |
| `favicon-32.png` | `rel="icon"` `32x32` | Raster fallback |
| `favicon-16.png` | `rel="icon"` `16x16` | Raster fallback |
| `apple-touch-icon.png` | `rel="apple-touch-icon"` `180x180` | iOS home screen (opaque; iOS masks its own corners) |

Each file is emitted only if it exists, so you can drop any of them without touching `functions.php`. Replace the set to rebrand.

`favicon.ico` (16/32/48) and `apple-touch-icon.png` also live at the **web root**, because browsers and iOS request those paths directly without reading the markup. Keep them in sync with the theme copies when you rebrand — `assets/img/favicon.ico` is the source.

---

## Updating Proto-Blocks

Proto-theme automatically resolves the **latest Proto-Blocks release** at install time. The function `proto_protoblocks_zip_url()` in `inc/proto-required-plugins.php` calls the GitHub Releases API (`/releases/latest`) to fetch the current release's `.zip` download URL, then caches it in a 12-hour WordPress transient.

**How it works:**

1. On first load (or after the transient expires), the theme queries `https://api.github.com/repos/GustavoGomez092/Proto-Blocks/releases/latest`.
2. It extracts the first `.zip` asset URL from the response and stores it as the `proto_protoblocks_zip_url` transient (TTL: 12 hours).
3. TGMPA reads this URL as the plugin `source` when offering installation.
4. If the API is unreachable (rate limit, no network), the function returns a **pinned fallback URL** hard-coded in the file.

**Refreshing the cached URL** — if you need the latest release URL to resolve immediately (e.g., after a new Proto-Blocks release), delete the transient from the WordPress admin under Tools → Scheduled Tasks, or run:

```bash
wp transient delete proto_protoblocks_zip_url
```

The next page load will re-query the API and cache the new URL.

**Updating the pinned fallback** — open `inc/proto-required-plugins.php` and update the `$fallback` variable to the latest release zip URL:

```php
$fallback = 'https://github.com/GustavoGomez092/Proto-Blocks/releases/download/vX.Y.Z/proto-blocks-X.Y.Z.zip';
```

**Pinning a specific version** — to freeze the theme to a particular Proto-Blocks release (useful for stability on production), replace the `source` value in `proto_register_required_plugins()` with a direct, version-pinned URL:

```php
'source' => 'https://github.com/GustavoGomez092/Proto-Blocks/releases/download/v2.3.1/proto-blocks-2.3.1.zip',
```

With a hard-coded URL the `proto_protoblocks_zip_url()` resolver is bypassed entirely for that entry. Remove this pinning and restore `proto_protoblocks_zip_url()` to resume auto-resolution.

---

## Deploy Workflows (WP Engine)

Proto-theme ships two GitHub Actions workflows in `.github/workflows/`:

- `deploy-wpengine-development.yml` — triggers on every push to the `development` branch.
- `deploy-wpengine-production.yml` — **manual only** (`workflow_dispatch`); never auto-deploys to production.

Both workflows strip development files (`docs/`, `README.md`, `.gitignore`, `.git/`, `.github/`) before the rsync transfer, so the server receives only theme files.

### Setup steps

1. **Add the SSH key secret.** In your GitHub repository go to Settings → Secrets and variables → Actions and add a secret named `WPE_SSHG_KEY_PRIVATE` containing your WP Engine SSH gateway private key.

2. **Set the install names.** In each workflow file, replace the placeholder values:

   In `deploy-wpengine-development.yml`:
   ```yaml
   WPE_ENV: YOUR_DEV_INSTALL_NAME
   ```

   In `deploy-wpengine-production.yml`:
   ```yaml
   WPE_ENV: YOUR_PROD_INSTALL_NAME
   ```

   The install name is the short identifier for your WP Engine environment (the subdomain part of `*.wpengine.com`).

3. **Set the trigger branch.** The development workflow triggers on pushes to `development`. If your branch is named differently (e.g., `staging`), update the `branches:` value in the workflow file.

4. **Trigger a deployment.** Push to `development` to deploy to the dev environment. To deploy to production, go to Actions → "Deploy to WP Engine Production" → "Run workflow".

---

## Product import

The catalogue is driven by a single Excel workbook — it is the single source of
truth. `inc/import/` parses it, reports every inconsistency, previews exactly
what it would change, and applies nothing until the whole workbook is clean.

Run it from **Products → Import**.

### The pipeline

```
Reader → Normaliser → Validator → Planner → Applier → Reporter
```

Reader, Normaliser, Validator and Planner are pure PHP with no WordPress
dependency, and are unit-tested directly (`composer test`). The Reporter is
the admin screen and archive layer (`CADCO_Import_Admin`, `CADCO_Import_View`,
`CADCO_Import_Archive`) that renders the Validator's report and the Planner's
plan to the browser and writes them to the run archive; the Applier is the
only unit that touches the database.

A **dry run is not a separate mode** — it is this same pipeline stopping after
the Planner, so the preview shown on Review and the result of clicking Apply
come from one code path and cannot drift apart. Whatever Review shows is
exactly what Apply will do.

`Model #` is the primary key: it becomes the SKU, the slug, and the identity
every later run matches a product by. `UPC#` never identifies a product on its
own — it only corroborates a row whose `Model #` doesn't match anything, so a
row can be recognised as a *rename* of an existing product rather than a new
one.

### Validation: blocking issues and held rows

Every row is checked against three tiers. **A Tier A or B issue blocks the
entire import** — nothing is written until the workbook is fixed. A **Tier C**
issue (a blank cell) is local to its row, so that row is **held back** instead
and the rest of the workbook imports:

| Tier | Checks | Example |
|---|---|---|
| A — Identity | `Model #` and `UPC#` are present, well-formed and unique; `Parent Product` names a model that exists in the workbook | A duplicated `Model #`, a UPC not in `NNNNNN-NNNNN-N` format |
| B — Consistency | The same real-world value isn't spelled several different ways across rows | `MET (=UL & CSA)` vs `MET (= UL & CSA)`, `Grey` vs `Gray` |
| C — Completeness | Required columns are filled in | A blank `Product Name` |

A held row is neither created nor updated. If it describes a product already
on the site, that product is left exactly as it is: it is not trashed for
being "missing", and its documents keep their links. Held rows are listed on
the Review screen and by `wp cadco-import check|run`, and stay in the
report CSV so the sheet still gets fixed at source. While any Tier A or B
issue is present nothing is held, so the report lists every problem together.

`Model #` also carries its own character rule under Tier A: only letters,
digits, spaces and `. ( ) + - /` are allowed. This exists because `Model #`
becomes the WooCommerce SKU, and WooCommerce's block-based product templates
render the SKU into their markup **unescaped** — so a bad character in a model
number is a good reason to reject the row outright, not something to quietly
sanitise on the way in.

### Untrusted input

Workbook text that becomes site content — product name, short description,
`Model #`/SKU — is run through `wp_strip_all_tags()` before it is written.
That means markup is **stripped outright**, not merely escaped on output: a
product name containing a `<script>` tag has the tag removed from the stored
value itself, because a product name is never legitimately HTML.

### The three-stage wizard

The admin screen is a wizard with three stages — **Upload → Review → Apply** —
shown as a stage bar across the top of the screen, each stage carrying its own
status and a subtitle of real figures (rows read, issues found), never static
copy. The primary action button sits beside the stage bar and is only ever
real and clickable once Review is clean; on every other state it's a disabled
button that says why, not a greyed-out one with no explanation.

Review has a change-navigator sidebar — every section, its count, always on
screen, with a muted (zero-count) section still present but not linked as
live — and eight sections:

| Section | Shows |
|---|---|
| Workbook | The uploaded file, rows read, and the validation report if there is one |
| Categories | New product categories/tags/brands as a tree (parents, children, and how many products land in each child); removed terms; and a loud in-use warning for any term the workbook no longer implies but which still holds products — that term is never listed as a removal, because the Applier will not remove it |
| Products | Products being created |
| Updates | Products being updated, with a per-field diff for each |
| Renames | Rows matched to an existing product by `UPC#` rather than `Model #` |
| Removals | Products being trashed because no row in the workbook matches them |
| Cleaned up | Normalisation changes made to the data on the way in |
| Redirects | The full redirect map that will exist after applying, keyed by path, with a download link |

### History, archiving and restore

Every uploaded workbook — including one that fails validation — is archived
under `wp-content/uploads/cadco-imports/<run-id>/` as `workbook.xlsx`,
`report.csv`, `plan.json` and `manifest.json` (the manifest records what the
run was and whether it was ever applied). The directory is locked down with
its own `index.php` and `.htaccess` so the archive — real SKUs, UPCs and
supplier data — can't be browsed or listed. Retention keeps the **20** most
recent runs; older ones are pruned automatically, except that a run less than
an hour old is never pruned regardless of count.

The **History** tab lists every retained run, newest first, each with an
editable free-text label that persists across page loads.

**Restore** re-applies an archived workbook. It is **not a replay of the saved
`plan.json`** — the archived workbook is re-read, re-validated and re-planned
against the catalogue exactly as it stands right now, through the same
pipeline as any other upload. That is what lets Review show the operator
precisely what the restore will do before they commit to it, including
picking up any product changes made since the run being restored. Restore is
implemented as Post/Redirect/Get: the restore request creates a brand-new
archived run (with its own id, linked back to the run it restores from) and
redirects to a read-only Review of that new run, carrying a banner naming the
original run and its date so a restore can never be mistaken for a fresh
import.

In restore mode only, a workbook row that matches no live product is looked
up among **trashed** products — by `Model #`/SKU first, then by `UPC#` — and
if found, that trashed product is **untrashed and reused in place**, keeping
its original post ID and attachments, rather than being recreated as a new
product. Outside of a restore, a product a human trashed on purpose stays
trashed on the next ordinary import.

Products are always trashed rather than deleted, so a removal is recoverable
even without a formal restore.

### Rules worth knowing

- **Columns are read by header name, never by position.** Two sheets in the
  same workbook disagree about column order, and the previous revision had
  different sheets entirely. Reordering columns is safe; renaming them is not.
- **Sheets beginning with `_` are ignored,** so the workbook can carry its own
  correction log. Any other unrecognised sheet is an error.
- **Re-running an unchanged workbook writes nothing.** Each product stores a
  content hash of its source row (`_cadco_import_hash`); per-field diffs shown
  on Review come from a stored snapshot of the previous import
  (`_cadco_import_snapshot`).
- **Categories are fully derived** from the sheet name and the `Type` column.
  A comma-separated `Type` places a product in several sub-categories.
- **Redirects have two independent sources.** The legacy half of the map is
  derived at export time from each product's `_cadco_legacy_url` meta; the
  rename half is persisted across runs in the `cadco_import_redirects` option.
  The exported CSV is keyed by path, never by model number.

### Rewrite rules

`inc/cadco-woocommerce.php` registers one literal rewrite rule per category
term and flushes on term changes. The applier does all taxonomy work for a
batch first, so a batch that touches 30 terms flushes once rather than 30
times — but it is not one flush for the whole run: the AJAX handler
deliberately re-arms the flush after every incomplete batch as a safety net
(an abandoned run must not leave category permalinks 404ing), so a 236-row
run at the default batch size flushes once per batch.

### Media: images, spec sheets, manuals and videos

After the product jobs, the same Apply run imports what the media columns link
to and puts it where the site reads it:

| Column | Becomes |
|---|---|
| `Images URL` | The product's featured image (first link) and gallery (the rest) |
| `Spec Sheet URL` | A `resource` filed under Spec Sheet, tagged to every product citing it |
| `Manual URL` | A `resource` filed under Manual |
| `Video URL` | A video `resource` (YouTube/Vimeo, embedded, with the provider's still) |

A cell can hold several links, comma- or line-separated. Most cells show a
file name with the real link as a **hyperlink behind it**; the reader appends
that hyperlink to the cell's value (only in these four columns), so a
re-pointed link is an ordinary update.

`CADCO_Import_Media::resolve()` turns each link into something downloadable:

- SharePoint sharing links, short (`/:b:/s/<site>/<token>`) or the long library
  form (`.../AllItems.aspx?id=...&share=<token>`), download anonymously through
  `/_layouts/15/download.aspx?share=<token>` — no sign-in, no cookies.
- **Relative** links (`../../../:i:/r/sites/...`, which Excel writes when the
  workbook is saved inside the same SharePoint tenant) are completed with the
  tenant most of the workbook's absolute links use.
- Links wrapped by a mail gateway (Check Point `protect.checkpoint.com`,
  Microsoft Safe Links, Proofpoint URL Defense) are unwrapped.
- Dropbox links are asked for the file (`dl=1`), Google Drive links go through
  its export address, YouTube and Vimeo links are recognised in every form.

What cannot be used is reported, never fetched, and **never blocks the
import** — a product with a broken image link is still worth publishing.
Review lists every such link with its sheet, row, column and the fix
(downloadable as CSV for CADCO): folder links, paths on someone's PC
(`file:///C:/...`), library paths only signed-in staff can open, bare file
names with no link, and files on `cadco-ltd.com`, which are imported today but
flagged because that site disappears at launch.

A download is accepted only when its first bytes say it is a PDF, image or
video (SVG never) — SharePoint answers a locked or throttled request with
`200` and an HTML page, and the refusal reason is reported in words. CMYK JPEGs
are converted to sRGB before entering the media library. Files are
deduplicated by content hash, so two links to one PDF are one attachment and
one resource.

Ownership is recorded, which is what keeps re-runs safe:

- an attachment remembers every link it came from (`_cadco_media_source`) —
  a link is downloaded **once**; tick *Download every file again* on Review
  (or `--refresh-media`) to pick up a file CADCO replaced behind the same link;
- a product remembers which images the importer set (`_cadco_import_images`)
  — only those are replaced or removed, so an image an editor adds survives;
- a resource the importer made carries `_cadco_import_resource` — only those
  are retitled (unless an editor renamed it), retagged or trashed when no
  product cites them any more. Hand-made resources are never touched.

A failed download never removes anything: the product keeps what it had.
Only an emptied cell removes the importer's media for it. An unchanged
workbook downloads and writes nothing.

Apply batches stop after ~20 seconds, so downloads never run a request past
the host's limit; the screen resumes from where the batch stopped.

### Command line

The same pipeline runs from WP-CLI — useful for a large first media download,
a server shell, or scripting:

```bash
wp cadco-import check <workbook.xlsx> [--notices]     # validate + plan + media preview; writes nothing
wp cadco-import run   <workbook.xlsx> [--approve-renames=<upc,...>|all] [--refresh-media] [--skip-media] [--yes]
wp cadco-import media <workbook.xlsx> [--refresh]     # media stage only, e.g. to retry downloads
```

A `run` is archived exactly like one from the screen and appears in History.
Renames are never applied without `--approve-renames`.

### The `vendor/` directory is committed on purpose

`composer.json` requires `phpoffice/phpspreadsheet` (the Reader's dependency)
as a real, non-dev requirement, and `vendor/` is checked into this repository
— not gitignored — because the WP Engine deploy has **no build step**: it
rsyncs the theme directory as-is, so anything the import needs at runtime has
to already be sitting in the tree it deploys from.

That makes it your responsibility, whenever you touch `composer.json` or
`composer.lock`, to install with dev dependencies excluded and the autoloader
optimised before committing:

```bash
composer install --no-dev -o
```

Running a plain `composer install` (or `composer update`) pulls in
`phpunit/phpunit` and its dependencies under `vendor/`, since they're declared
in `require-dev` for local testing. **Never commit those** — PHPUnit has no
business shipping to production. Concretely: **`git add -A` (or `git add
vendor`) is unsafe in this repo whenever dev dependencies are installed
locally** — it will happily stage `vendor/phpunit/`, `vendor/sebastian/`, and
the rest alongside your change. Stage `vendor/` paths individually, or run
`composer install --no-dev -o` immediately before staging so the dev packages
simply aren't on disk to be added.

### Running the tests

```bash
composer test                         # PHP units, no WordPress required
tests/integration/run-media.sh        # Media stage against real WordPress, network mocked
npm run test:e2e                      # Browser: wizard, review, apply, history, restore (~6 minutes)
```

`tests/integration/run-media.sh` runs the media stage's whole lifecycle —
first import, unchanged re-run, editor edits, changed and emptied cells,
failed downloads, refresh, product renames and removals — against the real
WordPress with every HTTP request answered from a table. The stage's
clean-up is catalogue-wide, so the suite runs inside one database transaction
it never commits (it refuses to start unless the tables involved are InnoDB)
and deletes the files it wrote; the site is left exactly as it was, even if
the run is killed. Set `WP` to the site's WP-CLI command if `wp` is not it.

`composer test` covers the pure pipeline units — Reader, Normaliser,
Validator, Planner, Plan and Report — plus the Archive and its run-id
security boundary, with no WordPress loaded. It cannot
see the parts of the system that only exist inside a real HTTP request — file
uploads, nonces travelling through a real cookie session, the capability gate,
whether the admin screen's JS actually gets enqueued, or whether the browser
escapes what it renders. `npm run test:e2e` drives the real admin screen at
`https://cadco.local/wp-admin/edit.php?post_type=product&page=cadco-import`
with Playwright to cover exactly that gap, including:

- a real multipart upload through `handle_upload()`, not a call to `read()`
  with a path already on disk;
- the capability gate's *refusal* path — a logged-in administrator who has
  just had `manage_woocommerce` removed is denied by both the page and the
  AJAX handler, not only the "allowed" path every other test exercises;
- that `admin_enqueue_scripts` actually matches this screen's hook suffix and
  localizes `window.cadcoImport` — if the `str_contains($hook, 'cadco-import')`
  check ever stops matching, the page still renders and the Apply button still
  appears, but clicking it silently does nothing;
- the batching JS end to end against a real 236-product apply, plus the
  failure-list rendering and network-error branches (provoked deterministically
  by intercepting the one AJAX call the Apply button makes, since forcing a
  real WooCommerce write failure or a dropped connection inside the big apply
  would be slow and hard to aim reliably);
- rename approval specifically — the checkbox's `value` is the UPC, and the
  server matches renames to approve by that UPC string, not by array index;
- that a product name containing a `<script>` tag is stripped on import
  rather than escaped — a product name is never legitimately HTML, so the
  markup is removed outright, not merely rendered inert.

The suite resets the catalogue before and after running (`resetCatalogue()` in
`tests/e2e/helpers.js`), and deletes every run archive it leaves under
`wp-content/uploads/cadco-imports/` when it finishes. Do not point it at
anything but a development site — it deletes all products and terms.

**The suite also mutates the target site's admin account.**
`global-setup.js` overwrites the first administrator's password with a
random value generated for the run, so it can log in without a shared secret
committed to the repo. `global-teardown.js` restores the original password
hash afterwards — including when a test fails, since Playwright always runs
global teardown once setup has completed — but a run that is killed hard
enough to skip teardown (e.g. `kill -9`, a crashed CI runner) leaves that
account's password set to the run's random value, recoverable only from
`tests/e2e/.password-restore.json` (gitignored) if it still exists, or via
`wp user update` otherwise. Point `CADCO_BASE_URL` at a site whose admin
credential you are prepared to reset by hand in that scenario.

Point the suite at your own copy of the CADCO workbooks with
`CADCO_WORKBOOKS=/path/to/workbooks` if they are not at the path
`tests/e2e/helpers.js` defaults to.

Install once, then run:

```bash
npm install && npx playwright install chromium
npm run test:e2e
```

The suite runs serially (`workers: 1`) — every test shares one WordPress
database, and the apply test in particular takes a few minutes because it
imports 236 real products through the same batching the browser uses. Override
the target site with `CADCO_BASE_URL=https://example.test npm run test:e2e`.

`package.json`, `package-lock.json`, `playwright.config.js`, `node_modules/`
and `tests/` are all `export-ignore`d — none of this ships in the release zip
built by `git archive`.
