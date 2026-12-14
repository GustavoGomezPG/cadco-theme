<?php
/**
 * Cadco Resource Library.
 *
 * Filters, a grid of resource cards, and pagination.
 *
 * The filtering is done on the server from query parameters rather than in the
 * browser from a rendered list. A library is paginated, so the browser only
 * ever holds one page of it and could not filter the rest; doing it in the
 * query also means every filtered view has its own URL that can be linked,
 * shared and indexed, and that the page still works with no JavaScript. The
 * script beside this file only submits the form when a select changes, which is
 * a convenience over the button, not the mechanism.
 *
 * @var array         $attributes
 * @var WP_Block|null $block  Null in the editor preview.
 */

$footnote     = (string) ($attributes['footnote'] ?? '');
$perPage      = max(1, (int) ($attributes['perPage'] ?? 12));
$showFilters  = (bool) ($attributes['showFilters'] ?? true);
$mediaLabel   = (string) ($attributes['mediaLabel'] ?? 'Show All Media');
$productLabel = (string) ($attributes['productLabel'] ?? 'Show All Models');

// $block is null in the editor preview.
$is_preview = ! isset($block) || $block === null;

/* Literal classes so Tailwind's scanner sees them: it cannot generate a class
   from a value computed in PHP. */
$surface = ($attributes['surface'] ?? 'paper') === 'tint' ? 'bg-[#eef2f6]' : 'bg-paper';

$cols = (string) ($attributes['columns'] ?? '3');
$gridCols = '2' === $cols ? 'sm:grid-cols-2'
    : ('4' === $cols ? 'sm:grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-2 lg:grid-cols-3');

/* The editor preview must not read the visitor's query string: it has none, and
   a preview that paginated would be showing the editor's own URL. */
/* The parameters are namespaced because the obvious names are taken. WordPress
   resolves ?product= against WooCommerce's product post type, so that URL stops
   being this page at all and the block never renders; ?s= is core search, which
   would search the whole site rather than this library. */
/* The media filter takes several types at once (Brochure and Catalog, say).
   The form submits ticked boxes as rmedia[]=a&rmedia[]=b; links this block
   writes itself use one comma list, rmedia=a,b, which reads better when shared.
   Both are accepted. */
$mediaList = static function ($value): array {
    $parts = is_array($value) ? $value : explode(',', (string) $value);
    $parts = array_map(static fn ($v): string => sanitize_title((string) $v), $parts);

    return array_values(array_unique(array_filter($parts, static fn (string $v): bool => '' !== $v)));
};

/* The library opens on a chosen set of media types (Brochure and Catalog on the
   Resource Center) rather than everything. That applies only to a bare visit:
   once the reader has filtered, searched or paged, the URL carries their
   choice, and "all" is a real value so an emptied filter survives paging. */
$defaultMedia = $mediaList($attributes['defaultMedia'] ?? '');
$bareVisit    = ! isset($_GET['rmedia']) && ! isset($_GET['rproduct']) && ! isset($_GET['rs']) && ! isset($_GET['rpage']);
$rawMedia     = $is_preview ? [] : $mediaList(wp_unslash($_GET['rmedia'] ?? ''));
$selMedia     = ($is_preview || ! $bareVisit) ? $rawMedia : $defaultMedia;

if (in_array('all', $selMedia, true)) {
    $selMedia = [];
}

/* What an empty filter is written as in a link: "all" only when there is a
   default to override, so a library without one keeps its plain URLs. */
$allValue = $defaultMedia ? 'all' : '';
$selProduct = $is_preview ? '' : sanitize_title((string) ($_GET['rproduct'] ?? ''));
$search     = $is_preview ? '' : sanitize_text_field((string) ($_GET['rs'] ?? ''));
$paged      = $is_preview ? 1 : max(1, (int) ($_GET['rpage'] ?? 1));

$taxQuery = [];

if ($selMedia) {
    // Any of the ticked types (IN), not all of them.
    $taxQuery[] = ['taxonomy' => 'resource_media', 'field' => 'slug', 'terms' => $selMedia, 'operator' => 'IN'];
}

if ('' !== $selProduct) {
    $taxQuery[] = ['taxonomy' => 'resource_product', 'field' => 'slug', 'terms' => $selProduct];
}

if (count($taxQuery) > 1) {
    $taxQuery['relation'] = 'AND';
}

/* Order: CADCO's featured list first, in their order (the MEDIA RESOURCES
   tab of the product workbook, stored by the importer as
   _cadco_resource_featured), then everything else A to Z by title, so a reader
   scanning for a name finds it where expected.

   WP_Query cannot put one meta-ordered group before a title-ordered rest, so
   the matching ids are fetched once (ids only; the library is a few hundred
   resources) and ordered and paged here. A filter or a search keeps the same
   rule within its results. */
$matching = get_posts([
    'post_type'        => 'resource',
    'post_status'      => 'publish',
    'posts_per_page'   => -1,
    'fields'           => 'ids',
    'orderby'          => ['title' => 'ASC', 'ID' => 'ASC'],
    's'                => $search !== '' ? $search : null,
    'tax_query'        => $taxQuery ?: null,
    'no_found_rows'    => true,
    'suppress_filters' => false,
]);

$featured = [];
$rest     = [];

foreach ($matching as $index => $resourceId) {
    $position = (int) get_post_meta((int) $resourceId, '_cadco_resource_featured', true);

    if ($position > 0) {
        $featured[] = [$position, $index, (int) $resourceId];
    } else {
        $rest[] = (int) $resourceId;
    }
}

// By position; two at the same position keep their A-Z order.
usort($featured, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

$ordered  = array_merge(array_column($featured, 2), $rest);
$maxPages = (int) max(1, ceil(count($ordered) / $perPage));
$pageIds  = array_slice($ordered, ($paged - 1) * $perPage, $perPage);

$query = new WP_Query([
    'post_type'      => 'resource',
    'post_status'    => 'publish',
    // An empty post__in means "no restriction" to WP_Query, not "nothing".
    'post__in'       => $pageIds !== [] ? $pageIds : [0],
    'orderby'        => 'post__in',
    'posts_per_page' => max(1, count($pageIds)),
    'no_found_rows'  => true,
]);

/* The page's own address, taken before the loop runs.
   get_permalink() with no argument answers for whatever the global post is, and
   the_post() repoints that at each resource in turn. Read inside the pagination
   -- which renders after the loop -- it returned the last resource, so every
   page link pointed at /resources/<last-card>/?rpage=2 instead of at this page.
   Resolved once here, where the global post is still the page. */
$selfUrl = (string) get_permalink(get_queried_object_id());

if ('' === (string) $selfUrl) {
    $selfUrl = home_url(add_query_arg([], $GLOBALS['wp']->request ?? ''));
}

$mediaTerms   = get_terms(['taxonomy' => 'resource_media', 'hide_empty' => true]);
$productTerms = get_terms(['taxonomy' => 'resource_product', 'hide_empty' => true]);
$mediaTerms   = is_wp_error($mediaTerms) ? [] : $mediaTerms;
$productTerms = is_wp_error($productTerms) ? [] : $productTerms;

/* The product filter lists model numbers, which is how Cadco's customers look
   equipment up, rather than the long product names. Each resource_product term
   is linked to its product (_cadco_product_id) and the product's SKU is the
   model number; a term without one keeps its name. Sorted naturally so CPG-10C
   sits before CPG-20. */
$productOptions = [];
$familyOptions  = [];
foreach ($productTerms as $productTerm) {
    $label     = '';
    $productId = (int) get_term_meta($productTerm->term_id, '_cadco_product_id', true);

    if ($productId && function_exists('wc_get_product')) {
        $product = wc_get_product($productId);
        $label   = $product ? trim((string) $product->get_sku()) : '';
    }

    if ('' !== $label) {
        $productOptions[$productTerm->slug] = $label;
    } else {
        // Old-site tags for a whole product line (brochures, videos): no model.
        $familyOptions[$productTerm->slug] = html_entity_decode($productTerm->name);
    }
}
uasort($productOptions, 'strnatcasecmp');
uasort($familyOptions, 'strnatcasecmp');

/* Page links keep whatever the reader already chose, so paging does not quietly
   drop their filters. */
$pageUrl = static function (int $n) use ($selMedia, $allValue, $selProduct, $search, &$selfUrl): string {
    $args = array_filter([
        'rmedia'   => $selMedia ? implode(',', $selMedia) : $allValue,
        'rproduct' => $selProduct,
        'rs'      => $search,
        'rpage'   => $n > 1 ? $n : '',
    ], static fn ($v): bool => '' !== $v && null !== $v);

    return esc_url(add_query_arg($args, $selfUrl));
};

/**
 * The embed form of a video URL.
 *
 * The client will paste whatever the address bar gave them -- a watch link, a
 * share link, sometimes already an embed link -- and only the embed form loads
 * in a frame, so all three are accepted and normalised here rather than asking
 * anyone to convert by hand. Anything unrecognised is returned untouched, which
 * makes it open in a new tab instead of silently failing in the modal.
 */
$embedUrl = static function (string $url): string {
    if (preg_match('~youtube\.com/embed/([A-Za-z0-9_-]+)~', $url, $m)
        || preg_match('~youtube\.com/watch\?v=([A-Za-z0-9_-]+)~', $url, $m)
        || preg_match('~youtu\.be/([A-Za-z0-9_-]+)~', $url, $m)) {
        return 'https://www.youtube.com/embed/' . $m[1] . '?rel=0';
    }

    if (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
        return 'https://player.vimeo.com/video/' . $m[1];
    }

    return '';
};

$reveal = $is_preview ? '' : 'data-proto-animate="manual" data-cadco-reveal-group';

$wrapper = get_block_wrapper_attributes([
    'class' => 'cadco-resource-library w-full ' . $surface . ' pt-[108px] pb-[120px]',
]);
?>
<section <?php echo $wrapper; ?> <?php echo $reveal; ?>>
    <div class="mx-auto w-full max-w-[1140px] px-6">

        <?php /* The frame gives this section no visible heading, so the page ran
                 from the hero's h1 straight to the cards' h3 and skipped a level.
                 Someone moving by headings would hear the library announced as a
                 sub-part of nothing. Named here for them, and hidden from sight
                 so the frame is unchanged. */ ?>
        <h2 class="sr-only"><?php esc_html_e('Resource library', 'cadco-theme'); ?></h2>

        <?php if ($showFilters) : ?>
            <?php /* A GET form: the filtered view is a URL, so it can be linked and
                     shared, and it still works with the script switched off.
                     Raised above the grid: the cards' reveal gives them their own
                     layer, which would otherwise paint over the open media list. */ ?>
            <form method="get" action="<?php echo esc_url($selfUrl); ?>"
                  data-cadco-resource-filters
                  class="relative z-30 mb-[78px] flex flex-col gap-6 md:flex-row md:items-end md:gap-[54px]">

                <?php
                /* Several media types at once, so a list of checkboxes rather than
                   a select. A <details> opens and closes it with no script and
                   keeps the select's look (underlined, blue, chevron). The
                   summary says what is ticked, or the "all" label when nothing is. */
                $mediaNames = [];
                foreach ($mediaTerms as $term) {
                    if (in_array($term->slug, $selMedia, true)) {
                        $mediaNames[] = html_entity_decode($term->name);
                    }
                }
                $mediaSummary = $mediaNames ? implode(', ', $mediaNames) : $mediaLabel;
                ?>
                <details class="cadco-resource-multi relative w-full md:w-[214px]" data-cadco-resource-multi>
                    <summary class="flex min-h-[44px] w-full cursor-pointer list-none items-center border-b border-cadco-blue pb-3 pr-6 font-display text-[20px] font-medium text-cadco-blue focus:outline-none focus-visible:ring-2 focus-visible:ring-cadco-blue md:min-h-0">
                        <span class="sr-only"><?php echo esc_html__('Media types:', 'cadco-theme') . ' '; ?></span>
                        <span class="truncate"><?php echo esc_html($mediaSummary); ?></span>
                    </summary>
                    <fieldset class="absolute left-0 top-full z-20 m-0 mt-2 w-full min-w-[240px] rounded-[10px] border border-[#cfdeeb] bg-white p-3 shadow-[0_10px_30px_rgba(0,0,0,0.12)]">
                        <legend class="sr-only"><?php echo esc_html($mediaLabel); ?></legend>
                        <?php foreach ($mediaTerms as $term) : ?>
                            <label class="flex min-h-[40px] cursor-pointer items-center gap-3 rounded-[6px] px-2 font-display text-[17px] text-true-black hover:bg-[#eef2f6]">
                                <input type="checkbox" name="rmedia[]"
                                       value="<?php echo esc_attr($term->slug); ?>"
                                       class="m-0 h-[18px] w-[18px] shrink-0 accent-cadco-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cadco-blue"
                                       <?php checked(in_array($term->slug, $selMedia, true)); ?> />
                                <?php echo esc_html(html_entity_decode($term->name)); ?>
                            </label>
                        <?php endforeach; ?>
                        <?php /* Leaving every box empty means all media. Without a
                                 default the empty form is simply all; with one it
                                 must say "all", or the default would come back. */ ?>
                        <?php if ('' !== $allValue) : ?>
                            <input type="hidden" name="rmedia[]" value="" data-cadco-media-all />
                        <?php endif; ?>
                        <div class="mt-2 flex items-center justify-between gap-3 border-t border-[#e3ebf2] px-2 pt-3">
                            <button type="button" data-cadco-media-clear
                                    class="cursor-pointer border-0 bg-transparent p-0 font-display text-[15px] font-medium text-cadco-blue underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cadco-blue">
                                <?php echo esc_html($mediaLabel); ?>
                            </button>
                            <button type="submit"
                                    class="cursor-pointer rounded-[8px] border-0 bg-cadco-blue px-4 py-2 font-display text-[15px] font-bold text-white hover:bg-[#00395a] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-cadco-blue">
                                <?php esc_html_e('Apply', 'cadco-theme'); ?>
                            </button>
                        </div>
                    </fieldset>
                </details>

                <label class="flex w-full flex-col gap-1 md:w-[214px]">
                    <span class="sr-only"><?php echo esc_html($productLabel); ?></span>
                    <select name="rproduct"
                            class="min-h-[44px] w-full cursor-pointer appearance-none border-0 border-b border-cadco-blue bg-transparent pb-3 pr-6 font-display text-[20px] font-medium text-cadco-blue focus:outline-none focus-visible:ring-2 focus-visible:ring-cadco-blue md:min-h-0">
                        <option value=""><?php echo esc_html($productLabel); ?></option>
                        <?php foreach ($productOptions as $slug => $label) : ?>
                            <option value="<?php echo esc_attr($slug); ?>" <?php selected($selProduct, $slug); ?>>
                                <?php echo esc_html($label); ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($familyOptions) : ?>
                            <optgroup label="<?php esc_attr_e('Product families', 'cadco-theme'); ?>">
                                <?php foreach ($familyOptions as $slug => $label) : ?>
                                    <option value="<?php echo esc_attr($slug); ?>" <?php selected($selProduct, $slug); ?>>
                                        <?php echo esc_html($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    </select>
                </label>

                <div class="relative w-full md:ml-auto md:w-[488px]">
                    <label class="sr-only" for="cadco-resource-search"><?php esc_html_e('Search resources', 'cadco-theme'); ?></label>
                    <input id="cadco-resource-search" type="search" name="rs"
                           value="<?php echo esc_attr($search); ?>"
                           placeholder="<?php esc_attr_e('Search', 'cadco-theme'); ?>"
                           class="h-[46px] w-full rounded-[8px] border border-[#00476e] bg-white pl-5 pr-12 font-display text-[17px] text-true-black placeholder:text-[#1b2a33] focus:border-cadco-blue focus:outline-none" />
                    <button type="submit"
                            class="absolute right-2 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center text-cadco-blue md:right-4 md:h-7 md:w-7"
                            aria-label="<?php esc_attr_e('Search resources', 'cadco-theme'); ?>">
                        <svg class="h-[18px] w-[18px]" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <circle cx="9" cy="9" r="6" stroke="currentColor" stroke-width="1.8" />
                            <path d="m13.5 13.5 3.5 3.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
                        </svg>
                    </button>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($query->have_posts()) : ?>
            <div class="grid grid-cols-1 gap-[21px] <?php echo esc_attr($gridCols); ?>" data-cadco-reveal="items">
                <?php while ($query->have_posts()) : $query->the_post();
                    $id    = get_the_ID();
                    /* Resolved rather than read straight from meta, so a file
                       answers from its attachment and keeps working if the uploads
                       URL ever changes. */
                    $link  = function_exists('cadco_resource_destination')
                        ? cadco_resource_destination($id)
                        : (string) get_post_meta($id, 'cadco_resource_url', true);
                    $href  = '' !== $link && '#' !== $link ? $link : get_permalink($id);
                    $terms = get_the_terms($id, 'resource_media');
                    $kind  = (! is_wp_error($terms) && $terms) ? $terms[0]->name : '';

                    /* A video still is a photograph and fills the frame; a document
                       is a page, and cropping one cuts off the thing the reader came
                       to recognise, so it is shown whole on the card's tint. */
                    $isStill = 'video' === strtolower($kind);
                    $fit     = $isStill ? 'object-cover' : 'object-contain p-5';

                    /*
                     * What a card does is read from the resource's own destination
                     * kind, not from its media type. The two answer different
                     * questions and come apart in the real library: a guide is a PDF
                     * on one row and a Dropbox folder on the next, and both are
                     * guides. A kind left empty still behaves sensibly, so a resource
                     * that predates the field does not break.
                     */
                    $kind_of  = (string) get_post_meta($id, 'cadco_resource_link_type', true);
                    $hasUrl   = '' !== $link && '#' !== $link;

                    if ('' === $kind_of && $hasUrl) {
                        $kind_of = $isStill && '' !== $embedUrl($link) ? 'video' : 'link';
                    }

                    $embed      = 'video' === $kind_of ? $embedUrl($link) : '';
                    $opensModal = '' !== $embed;
                    /* A file and a link both leave the page; they are kept apart so
                       the card can say which it is, and so the client can change one
                       without re-reading the other. */
                    $opensTab   = ! $opensModal && $hasUrl && in_array($kind_of, ['file', 'link'], true);
                    $href       = ($opensModal || $opensTab) ? $link : get_permalink($id);
                    ?>
                    <a href="<?php echo esc_url($href); ?>"
                       <?php if ($opensModal) : ?>
                           data-cadco-resource-video="<?php echo esc_url($embed); ?>"
                           data-cadco-resource-title="<?php echo esc_attr(get_the_title($id)); ?>"
                       <?php elseif ($opensTab) : ?>
                           target="_blank" rel="noopener noreferrer"
                       <?php endif; ?>
                       class="group flex flex-col overflow-hidden rounded-[22px] border border-[#cfdeeb] bg-white no-underline transition-shadow hover:shadow-[0_6px_24px_rgba(0,0,0,0.08)]">

                        <div class="relative aspect-[342/202] w-full overflow-hidden bg-[#dbe7f3]">
                            <?php if (has_post_thumbnail($id)) : ?>
                                <?php echo get_the_post_thumbnail($id, 'large', [
                                    'class'   => 'h-full w-full ' . $fit,
                                    'loading' => 'lazy',
                                ]); ?>
                            <?php elseif (! $isStill) : ?>
                                <?php /* No first-page preview (the server could not
                                         render the PDF, or it is not a PDF): a
                                         drawn page rather than an empty box. */ ?>
                                <span class="absolute inset-0 flex items-center justify-center">
                                    <img src="<?php echo esc_url(get_theme_file_uri('assets/img/cadco-doc-cover.svg')); ?>"
                                         width="120" height="150" alt="" aria-hidden="true" loading="lazy" decoding="async"
                                         style="height:58%;width:auto" />
                                </span>
                            <?php endif; ?>

                            <?php /* Only where the card really plays. A video whose
                                     link is empty opens its own page instead, and a
                                     play button there would promise something the
                                     click does not do. Decorative: the heading
                                     already tells a screen reader it plays in a
                                     dialog. */ ?>
                            <?php if ($opensModal) : ?>
                                <span aria-hidden="true"
                                      class="pointer-events-none absolute inset-0 flex items-center justify-center">
                                    <span class="flex h-[64px] w-[64px] items-center justify-center rounded-full bg-true-black/55 ring-1 ring-white/25 backdrop-blur-[2px] transition duration-200 group-hover:scale-110 group-hover:bg-true-black/70">
                                        <svg class="ml-[3px] h-[26px] w-[26px]" viewBox="0 0 24 24" fill="white" aria-hidden="true">
                                            <path d="M8 5.5v13a.75.75 0 0 0 1.14.64l10.5-6.5a.75.75 0 0 0 0-1.28l-10.5-6.5A.75.75 0 0 0 8 5.5Z" />
                                        </svg>
                                    </span>
                                </span>
                            <?php endif; ?>

                            <?php if ('' !== $kind) : ?>
                                <span class="absolute bottom-3 right-3 rounded-[6px] bg-true-black px-3 py-1 font-display text-[14px] font-medium lowercase text-white">
                                    <?php echo esc_html($kind); ?>
                                </span>
                            <?php endif; ?>
                        </div>

                        <div class="flex flex-1 flex-col px-[36px] pb-[30px] pt-[24px]">
                            <h3 class="m-0 font-display text-[21px] font-bold leading-[1.25] text-true-black">
                                <?php echo esc_html(get_the_title($id)); ?>
                                <?php /* A link that opens elsewhere says so, rather than
                                         surprising someone who cannot see the new tab
                                         appear. */ ?>
                                <?php if ($opensTab) : ?>
                                    <span class="sr-only"><?php
                                        echo 'file' === $kind_of
                                            ? esc_html__('(opens the document in a new tab)', 'cadco-theme')
                                            : esc_html__('(opens another site in a new tab)', 'cadco-theme');
                                    ?></span>
                                <?php elseif ($opensModal) : ?>
                                    <span class="sr-only"><?php esc_html_e('(plays in a dialog on this page)', 'cadco-theme'); ?></span>
                                <?php endif; ?>
                            </h3>
                            <?php $excerpt = get_the_excerpt($id); ?>
                            <?php if ('' !== $excerpt) : ?>
                                <p class="m-0 mt-3 line-clamp-2 font-display text-[16px] leading-[24px] text-[#11181c]">
                                    <?php echo esc_html($excerpt); ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </a>
                <?php endwhile; ?>
                <?php /* Reset here rather than at the end of the block: everything
                         below reads the page, not a card, and leaving the last
                         card in place is what sent the page links to it. */ ?>
                <?php wp_reset_postdata(); ?>
            </div>

            <?php if ($maxPages > 1) : ?>
                <nav class="mt-[72px] flex items-center justify-center gap-7 font-display text-[17px]"
                     aria-label="<?php esc_attr_e('Resource pages', 'cadco-theme'); ?>">
                    <?php for ($n = 1; $n <= $maxPages; $n++) : ?>
                        <?php if ($n === $paged) : ?>
                            <span aria-current="page" class="border-b-2 border-cadco-blue pb-1 font-bold text-cadco-blue"><?php echo (int) $n; ?></span>
                        <?php else : ?>
                            <a href="<?php echo $pageUrl($n); ?>" class="pb-1 font-medium text-true-black no-underline hover:text-cadco-blue"><?php echo (int) $n; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($paged < $maxPages) : ?>
                        <a href="<?php echo $pageUrl($paged + 1); ?>" class="inline-flex items-center gap-2 font-bold text-true-black no-underline hover:text-cadco-blue">
                            <?php esc_html_e('Next', 'cadco-theme'); ?>
                            <svg class="h-4 w-5" viewBox="0 0 22 16" fill="none" aria-hidden="true">
                                <path d="M1 8h19m0 0-6.5-6.5M20 8l-6.5 6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php else : ?>
            <p class="py-16 text-center font-display text-[19px] text-[#4a5a63]">
                <?php esc_html_e('No resources match those filters yet.', 'cadco-theme'); ?>
                <?php /* The library opens on a few media types, so a search typed
                         straight in looks only there. When that finds nothing,
                         offer the same search across every type. */ ?>
                <?php if ($selMedia) : ?>
                    <br />
                    <a class="font-bold text-cadco-blue underline underline-offset-4"
                       href="<?php echo esc_url(add_query_arg(array_filter([
                           'rmedia'   => 'all',
                           'rproduct' => $selProduct,
                           'rs'       => $search,
                       ], static fn ($v): bool => '' !== $v), $selfUrl)); ?>">
                        <?php esc_html_e('Search all media instead', 'cadco-theme'); ?>
                    </a>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <?php /* One dialog for the whole grid rather than one per card: only one
                 video can play at a time, and a <dialog> gives the focus trap, the
                 Escape key and the inert background for free. The frame is only
                 written when a card is opened, so no card costs a YouTube request
                 until someone asks for it, and clearing it on close stops playback
                 without having to talk to the player. */ ?>
        <?php if (! $is_preview) : ?>
            <dialog data-cadco-video-modal
                    class="w-[min(1100px,92vw)] rounded-[16px] border-0 bg-true-black p-0 backdrop:bg-black/70"
                    aria-labelledby="cadco-video-modal-title">
                <div class="flex items-center justify-between gap-4 px-5 py-4">
                    <h2 id="cadco-video-modal-title" class="m-0 font-display text-[18px] font-bold text-white"></h2>
                    <button type="button" data-cadco-video-close
                            class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-white transition-colors hover:bg-white/10"
                            aria-label="<?php esc_attr_e('Close the video', 'cadco-theme'); ?>">
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="m4 4 12 12M16 4 4 16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
                        </svg>
                    </button>
                </div>
                <div class="aspect-video w-full bg-black" data-cadco-video-frame></div>
            </dialog>
        <?php endif; ?>

        <?php // Rendered whenever it has copy, and always in the editor so it stays editable. ?>
        <?php if ($footnote !== '' || $is_preview) : ?>
            <div data-proto-field="footnote"
                 class="cadco-resource-note mx-auto mt-[150px] max-w-[580px] text-center">
                <?php echo wp_kses_post($footnote); ?>
            </div>
        <?php endif; ?>
    </div>
</section>
