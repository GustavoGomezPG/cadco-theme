<?php
/**
 * Proto-theme functions.
 */

require_once get_stylesheet_directory() . '/inc/proto-required-plugins.php';
require_once get_stylesheet_directory() . '/inc/proto-taxi.php';
require_once get_stylesheet_directory() . '/inc/cadco-nav.php';
require_once get_stylesheet_directory() . '/inc/cadco-resources.php';
require_once get_stylesheet_directory() . '/inc/cadco-woocommerce.php';
require_once get_stylesheet_directory() . '/inc/cadco-display-settings.php'; // Products > Display Settings; read on the front end too.
require_once get_stylesheet_directory() . '/inc/cadco-products.php';   // What the product blocks read.
require_once get_stylesheet_directory() . '/inc/cadco-search.php';     // Ranked product search (search results block).
require_once get_stylesheet_directory() . '/inc/cadco-card-image.php'; // The product card's re-framed image size.
require_once get_stylesheet_directory() . '/inc/cadco-card-framing-admin.php'; // Product screen: "Card image" box and framing dialog.
require_once get_stylesheet_directory() . '/inc/proto-yoast-jsonld.php'; // Inert unless Yoast SEO is active.
require_once get_stylesheet_directory() . '/inc/cadco-seo.php';           // Category share images (Yoast).
require_once get_stylesheet_directory() . '/inc/import/bootstrap.php';   // Products > Import; registers only in wp-admin.

add_action('after_setup_theme', function () {
    // Navigation is managed via the block-editor Navigation block in the Site
    // Editor (not classic register_nav_menus locations, which a block theme's
    // header ignores).
    add_editor_style('style.css');
});

// Proto-Blocks inserter category.
add_filter('proto_blocks_category_slug', fn() => 'proto');
add_filter('proto_blocks_category_title', fn() => __('Proto Blocks', 'cadco-theme'));

// Site icons (theme-owned, survives Customizer changes).
add_action('wp_head', function () {
    $dir = get_stylesheet_directory() . '/assets/img';
    $uri = get_stylesheet_directory_uri() . '/assets/img';
    $icons = [
        ['favicon.svg',          '<link rel="icon" type="image/svg+xml" href="%s?v=%s">'],
        ['favicon-32.png',       '<link rel="icon" type="image/png" sizes="32x32" href="%s?v=%s">'],
        ['favicon-16.png',       '<link rel="icon" type="image/png" sizes="16x16" href="%s?v=%s">'],
        ['apple-touch-icon.png', '<link rel="apple-touch-icon" sizes="180x180" href="%s?v=%s">'],
    ];
    foreach ($icons as [$file, $tag]) {
        $path = $dir . '/' . $file;
        if (!file_exists($path)) { continue; }
        printf($tag . "\n", esc_url($uri . '/' . $file), esc_attr(filemtime($path)));
    }
}, 1);

/**
 * Web fonts are self-hosted — front end AND the block-editor canvas iframe.
 *
 * Inter carries body/UI, Barlow is the display face the Figma file uses for
 * headings, eyebrows and buttons (Tailwind `font-display`).
 *
 * The woff2 files live in assets/fonts/ and are declared as theme.json
 * fontFace entries, so WordPress prints the @font-face rules itself for both
 * the front end and the editor canvas. Nothing is fetched from Google: a
 * third-party stylesheet on the critical path would stall every page load,
 * and visual QA renders correctly with the font host unreachable.
 *
 * Regenerate with the tokens pipeline, never by hand:
 *   tokens.mjs apply "$THEME" "$THEME/.protoblocks/tokens.json"
 */

// Theme stylesheet for front end AND the block-editor canvas iframe.
add_action('enqueue_block_assets', function () {
    $style = get_stylesheet_directory() . '/style.css';
    wp_enqueue_style('cadco-theme', get_stylesheet_uri(), [], file_exists($style) ? filemtime($style) : false);
});

// Builder-canvas editor CSS (inside the iframe) — admin only.
add_action('enqueue_block_assets', function () {
    if (!is_admin()) { return; }
    $css = get_stylesheet_directory() . '/assets/editor/builder-canvas.css';
    if (!file_exists($css)) { return; }
    wp_enqueue_style('proto-builder-canvas', get_stylesheet_directory_uri() . '/assets/editor/builder-canvas.css', [], filemtime($css));
});

/*
 * The Navigation editor canvas, dressed as the site header (assets/editor/
 * menu-editor.css explains). The logo and the button label are read from the
 * cadco-header block in the header template part, the Site Editor's saved copy
 * if there is one, so the editor shows the same ones the site does.
 */
add_action('enqueue_block_assets', function () {
    if (!is_admin()) { return; }
    $css = get_stylesheet_directory() . '/assets/editor/menu-editor.css';
    if (!file_exists($css)) { return; }

    wp_enqueue_style('cadco-menu-editor', get_stylesheet_directory_uri() . '/assets/editor/menu-editor.css', [], filemtime($css));

    $markup = '';
    $part   = function_exists('get_block_template') ? get_block_template(get_stylesheet() . '//header', 'wp_template_part') : null;
    if ($part && !empty($part->content)) {
        $markup = (string) $part->content;
    } elseif (file_exists(get_stylesheet_directory() . '/parts/header.html')) {
        $markup = (string) file_get_contents(get_stylesheet_directory() . '/parts/header.html');
    }

    $attrs = [];
    foreach (parse_blocks($markup) as $block) {
        if (($block['blockName'] ?? '') === 'proto-blocks/cadco-header') {
            $attrs = $block['attrs'] ?? [];
            break;
        }
    }

    $vars = [];
    $logoId = (int) ($attrs['logo']['id'] ?? 0);
    $logo   = esc_url_raw(($logoId ? (string) wp_get_attachment_url($logoId) : '') ?: (string) ($attrs['logo']['url'] ?? ''));
    if ($logo !== '') {
        $vars[] = '--cadco-menu-logo:url("' . str_replace(['"', '\\'], ['%22', '%5C'], $logo) . '")';
    }
    $cta = trim(wp_strip_all_tags((string) ($attrs['cta']['text'] ?? '')));
    if ($cta !== '') {
        // A CSS string: escape the backslash and the quote, drop line breaks.
        $vars[] = '--cadco-menu-cta:"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', ' ', ''], $cta) . '"';
    }
    if ($vars) {
        wp_add_inline_style('cadco-menu-editor', '.editor-styles-wrapper .is-root-container > .wp-block-navigation{' . implode(';', $vars) . '}');
    }
});

// Builder-canvas editor JS (outer chrome — sidebar Page Title panel).
add_action('enqueue_block_editor_assets', function () {
    $js = get_stylesheet_directory() . '/assets/editor/builder-canvas.js';
    if (!file_exists($js)) { return; }
    wp_enqueue_script(
        'proto-builder-canvas',
        get_stylesheet_directory_uri() . '/assets/editor/builder-canvas.js',
        ['wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n'],
        filemtime($js),
        true
    );
});

// Front-end animation libraries (self-hosted; expose window globals).
add_action('wp_enqueue_scripts', function () {
    $dir = get_stylesheet_directory() . '/scripts';
    $url = get_stylesheet_directory_uri() . '/scripts';
    $libs = [
        'gsap'           => ['file' => 'gsap.min.js',          'version' => '3.15.0', 'deps' => []],
        'split-text'     => ['file' => 'SplitText.min.js',     'version' => '3.15.0', 'deps' => ['proto-gsap']],
        'scroll-trigger' => ['file' => 'ScrollTrigger.min.js', 'version' => '3.15.0', 'deps' => ['proto-gsap']],
        'lottie'         => ['file' => 'lottie_light.min.js',  'version' => '5.13.0', 'deps' => []],
        'lenis'          => ['file' => 'lenis.min.js',         'version' => '1.1.13', 'deps' => []],
        'taxi-e'         => ['file' => 'e.umd.js',      'version' => '2.5.0',  'deps' => []],
        'taxi'           => ['file' => 'taxi.umd.js',   'version' => '1.9.1',  'deps' => ['proto-taxi-e']],
        'init'           => ['file' => 'proto-init.js',        'version' => '1.0.0',  'deps' => ['proto-lenis']],
        'intro'          => ['file' => 'proto-intro.js',       'version' => '1.0.0',  'deps' => ['proto-init', 'proto-lottie']],
        'taxi-init'      => ['file' => 'proto-taxi.js', 'version' => '1.0.0',  'deps' => ['proto-taxi', 'proto-init']],
    ];
    if (!proto_taxi_is_enabled()) {
        unset($libs['taxi-e'], $libs['taxi'], $libs['taxi-init']);
    }
    $enqueued = [];
    foreach ($libs as $handle => $lib) {
        $path = $dir . '/' . $lib['file'];
        if (!file_exists($path)) { continue; }
        wp_enqueue_script('proto-' . $handle, $url . '/' . $lib['file'], $lib['deps'], $lib['version'] . '.' . filemtime($path), true);
        $enqueued[$handle] = true;
    }
    // Unwrap the @unseenco/e default export so window.E is the emitter directly.
    // Gated on the handle actually being enqueued: attaching inline script to a
    // handle that was skipped (file missing, or Taxi disabled) is a silent no-op
    // that would leave window.E wrapped and proto-taxi.js's E.on() throwing.
    if (!empty($enqueued['taxi-e'])) {
        wp_add_inline_script('proto-taxi-e', "if(window.E&&window.E.__esModule&&window.E.default){window.E=window.E.default}");
    }
});

/**
 * Section reveal animations, shared by every block that has one.
 *
 * A theme-level script rather than a per-block view.js: the sections
 * deliberately share one motion vocabulary, and four copies of the same
 * timeline would drift apart the first time one of them was tuned. The blocks
 * declare what they want in markup (`data-cadco-reveal`); this owns how it
 * moves.
 *
 * Depends on the vendored GSAP trio. Registered after them in this file, so
 * the handles exist to depend on -- and the script degrades to showing every
 * section outright if any of them is missing.
 */
add_action('wp_enqueue_scripts', function () {
    $path = get_stylesheet_directory() . '/assets/js/cadco-reveal.js';

    if (! file_exists($path)) {
        return;
    }

    // Only depend on what actually exists. A dependency on an unregistered
    // handle makes WordPress drop the script silently, so a missing vendored
    // library would take the reveals down with it rather than degrading to
    // "every section simply shows", which is what the script is written to do.
    $deps = array_values(array_filter(
        ['proto-gsap', 'proto-scroll-trigger', 'proto-split-text'],
        static fn(string $handle): bool => wp_script_is($handle, 'registered')
    ));

    wp_enqueue_script(
        'cadco-reveal',
        get_stylesheet_directory_uri() . '/assets/js/cadco-reveal.js',
        $deps,
        filemtime($path),
        true
    );
}, 20);

/**
 * Layout-change notifier.
 *
 * Lenis caches the document's length and ScrollTrigger caches every trigger
 * against it, and neither notices a block changing its own height -- a tab
 * switch, an accordion, an image arriving late. Without a nudge the pinned
 * sections release at the wrong point and the page's scrollable length is
 * wrong until the next window resize.
 *
 * Exposes window.cadcoLayoutChanged() for any block that resizes itself.
 * Registered after the vendored libraries so it can depend on what exists;
 * with neither present it simply does nothing.
 */
add_action('wp_enqueue_scripts', function () {
    $path = get_stylesheet_directory() . '/assets/js/cadco-layout.js';

    if (! file_exists($path)) {
        return;
    }

    $deps = array_values(array_filter(
        ['proto-gsap', 'proto-scroll-trigger', 'proto-init'],
        static fn(string $handle): bool => wp_script_is($handle, 'registered')
    ));

    wp_enqueue_script(
        'cadco-layout',
        get_stylesheet_directory_uri() . '/assets/js/cadco-layout.js',
        $deps,
        filemtime($path),
        true
    );
}, 20);

/**
 * The video dialog.
 *
 * Shared by the resource centre's library and the single product page, which
 * show the same resources. Loaded for every page rather than per block: both
 * blocks render the same markup, and a second copy of a focus trap is a second
 * copy to get wrong.
 */
add_action('wp_enqueue_scripts', function () {
    $path = get_stylesheet_directory() . '/assets/js/cadco-video-modal.js';

    if (! file_exists($path)) {
        return;
    }

    wp_enqueue_script(
        'cadco-video-modal',
        get_stylesheet_directory_uri() . '/assets/js/cadco-video-modal.js',
        [],
        filemtime($path),
        true
    );

    $css = get_stylesheet_directory() . '/assets/css/cadco-video-modal.css';

    if (file_exists($css)) {
        wp_enqueue_style(
            'cadco-video-modal',
            get_stylesheet_directory_uri() . '/assets/css/cadco-video-modal.css',
            [],
            filemtime($css)
        );
    }
}, 20);

/**
 * The product card.
 *
 * Shared by the catalogue grid and the related-products row, so its styles are
 * shared too. See the note at the top of the stylesheet for why it is written
 * as CSS rather than as Tailwind utilities.
 */
add_action('wp_enqueue_scripts', function () {
    $css = get_stylesheet_directory() . '/assets/css/cadco-product-card.css';

    if (! file_exists($css)) {
        return;
    }

    wp_enqueue_style(
        'cadco-product-card',
        get_stylesheet_directory_uri() . '/assets/css/cadco-product-card.css',
        [],
        filemtime($css)
    );
}, 20);

/**
 * Horizontal rails.
 *
 * Shared by the single product page's video strip and its related-products
 * row, which are the same control drawn twice. No dependencies: the track is a
 * native scroll container and the script only drives the arrow buttons, so it
 * is safe to load everywhere and does nothing on a page with no rail.
 */
add_action('wp_enqueue_scripts', function () {
    $path = get_stylesheet_directory() . '/assets/js/cadco-rail.js';

    if (! file_exists($path)) {
        return;
    }

    wp_enqueue_script(
        'cadco-rail',
        get_stylesheet_directory_uri() . '/assets/js/cadco-rail.js',
        [],
        filemtime($path),
        true
    );

    $css = get_stylesheet_directory() . '/assets/css/cadco-rail.css';

    if (file_exists($css)) {
        wp_enqueue_style(
            'cadco-rail',
            get_stylesheet_directory_uri() . '/assets/css/cadco-rail.css',
            [],
            filemtime($css)
        );
    }
}, 20);

/**
 * Page-transition curtain.
 *
 * Only with Taxi on: without it every navigation is a full document load, the
 * browser holds the old page until the new one is ready, and there is no gap to
 * cover. GSAP is a soft dependency -- the script falls back to an instant
 * cover without it, so a missing library degrades to a plain curtain rather
 * than to no curtain at all.
 */
add_action('wp_enqueue_scripts', function () {
    if (! function_exists('proto_taxi_is_enabled') || ! proto_taxi_is_enabled()) {
        return;
    }

    $path = get_stylesheet_directory() . '/assets/js/cadco-curtain.js';

    if (! file_exists($path)) {
        return;
    }

    $deps = wp_script_is('proto-gsap', 'registered') ? ['proto-gsap'] : [];

    wp_enqueue_script(
        'cadco-curtain',
        get_stylesheet_directory_uri() . '/assets/js/cadco-curtain.js',
        $deps,
        filemtime($path),
        true
    );

    // The mark is a theme asset rather than a media-library attachment, so the
    // curtain does not depend on a particular upload existing in the database.
    wp_localize_script('cadco-curtain', 'cadcoCurtain', [
        'mark' => get_theme_file_uri('assets/img/cadco-mark.svg'),
    ]);
}, 20);


/**
 * Block view.js files that animate must not run before their libraries exist.
 *
 * Proto-Blocks registers a block's view.js with no dependencies, and both it and
 * the vendored libraries print in the footer, so the order is otherwise down to
 * enqueue timing. Dependencies are appended to the already-registered handle
 * rather than re-registering the script, which would fight the plugin over
 * ownership of the URL and version.
 *
 * Each view.js still degrades to instant show/hide when a library is absent —
 * this makes the animated path the one that actually runs.
 */
add_action('wp_enqueue_scripts', function () {
    global $wp_scripts;

    $needs = [
        'proto-blocks-cadco-header'         => ['proto-gsap'],
        'proto-blocks-cadco-hero'           => ['proto-gsap', 'proto-split-text'],
        'proto-blocks-cadco-image-carousel' => ['proto-gsap', 'proto-scroll-trigger'],
    ];

    foreach ($needs as $handle => $deps) {
        if (!isset($wp_scripts->registered[$handle])) {
            continue;
        }
        foreach ($deps as $dep) {
            if (!wp_script_is($dep, 'registered')) {
                continue;
            }
            if (!in_array($dep, $wp_scripts->registered[$handle]->deps, true)) {
                $wp_scripts->registered[$handle]->deps[] = $dep;
            }
        }
    }
}, 99);

// Once-per-session intro overlay.
add_action('wp_head', function () {
    if (is_admin()) { return; }
    ?>
    <script>(function(){try{if(sessionStorage.getItem('protoIntroShown')==='true'){document.documentElement.classList.add('proto-intro-skip');}}catch(e){}})();</script>
    <noscript><style>.proto-intro{display:none !important;}</style></noscript>
    <?php
}, 1);

add_action('wp_body_open', function () {
    if (is_admin()) { return; }
    $path = get_stylesheet_directory() . '/assets/lottie/intro.json';
    $url  = get_stylesheet_directory_uri() . '/assets/lottie/intro.json';
    $attr = file_exists($path) ? ' data-lottie-url="' . esc_url($url) . '"' : '';
    ?>
    <div class="proto-intro"<?php echo $attr; ?> aria-hidden="true" role="presentation">
        <div class="proto-intro__lottie"></div>
    </div>
    <?php
});

/**
 * Name the block inserter's category after the client, not the tool.
 *
 * Proto-Blocks labels its inserter panel "Proto Blocks". Editors here are
 * Cadco's staff, to whom the plugin's name means nothing.
 *
 * Done through the plugin's filter rather than its Settings → Block Category
 * Name field so the label lives in the theme, under version control, and
 * arrives with a deploy instead of having to be re-typed into the database of
 * every environment. Priority 20 puts it after the plugin's own handler, which
 * runs at 10 and would otherwise overwrite this with that stored option.
 *
 * Only the title changes. The category SLUG is deliberately left alone: every
 * block.json in this theme declares `"category": "proto"`, and renaming the
 * slug would orphan all of them out of the panel.
 */
add_filter('proto_blocks_category_title', function () {
    return __('Cadco Blocks', 'cadco-theme');
}, 20);

/*
 * `cadco-js` on <html>, set in <head> before anything is painted.
 *
 * Pre-animation states (the hero's hidden copy) are keyed to it in CSS rather
 * than added by a script inside the section: page transitions swap <main> in
 * without running the scripts inside it, so a hide added that way lands after
 * the new page is already on screen and the copy flashes before it animates.
 * <html> persists across transitions, so this class is there for every page,
 * and a visitor with JS off never gets it and simply sees everything.
 */
add_action('wp_head', function () {
    if (is_admin()) { return; }
    echo "<script>document.documentElement.classList.add('cadco-js');</script>\n";
}, 0);

// >>> protoblocks-site-builder (managed — do not edit between these markers)
foreach ((glob(__DIR__ . '/inc/pb-*.php') ?: []) as $pb_file) {
    require_once $pb_file;
}
// <<< protoblocks-site-builder
