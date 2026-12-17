<?php

/**
 * Carries out an approved plan.
 *
 * Two ordering rules are load-bearing.
 *
 * First, every term is created before any product is written, so that
 * assigning a product to its categories never has to create one mid-flight.
 *
 * Second, the rewrite rules are flushed at most once per batch, never once
 * per term. inc/cadco-woocommerce.php registers one literal rewrite rule per
 * category term and sets a flush flag on created_product_cat,
 * edited_product_cat and delete_product_cat. prepare_terms() and
 * apply_jobs() both clear that flag the moment they are done touching terms,
 * so a batch that walks 30 terms does not rebuild the whole rule set 30
 * times. It is not one flush for the whole run, though: ajax_batch() (in
 * CADCO_Import_Admin) deliberately re-arms the flag at the end of every
 * incomplete batch, so a request's own shutdown hook still flushes before
 * the response ends — without that, an operator who closes the tab
 * mid-import leaves the rules unflushed and new category permalinks 404
 * until something unrelated happens to touch a term. The trade-off is
 * accepted deliberately: a 236-row run at batch size 25 flushes ten times,
 * not once, but an abandoned run can never leave stale rewrite rules behind.
 */

declare(strict_types=1);

final class CADCO_Import_Applier
{
    private const META_PREFIX = '_cadco_';

    /**
     * Create every term the workbook implies, parents before children.
     *
     * Counts are distinct term IDs actually created or found, not the number
     * of ensure_term() calls — a pair contributes a parent and a child, and
     * the same child name can legitimately exist under two different parents
     * as two distinct terms. Task 11 shows these numbers to the operator, so
     * they must be true rather than an artefact of how many times this loop
     * happened to call ensure_term().
     *
     * @param list<array<string, mixed>> $rows
     * @return array{categories:int,tags:int,brands:int}
     */
    public static function prepare_terms(array $rows): array
    {
        self::reset_taxonomy_once();

        $terms      = CADCO_Import_Plan::all_terms($rows);
        $categories = [];
        $tags       = [];
        $brands     = [];

        foreach ($terms['categories'] as $pair) {
            $parent_id = self::ensure_term($pair['parent'], 'product_cat', 0);

            if ($parent_id > 0) {
                $categories[$parent_id] = true;

                $child_id = self::ensure_term($pair['child'], 'product_cat', $parent_id);

                if ($child_id > 0) {
                    $categories[$child_id] = true;
                }
            }
        }

        foreach ($terms['tags'] as $tag) {
            $tag_id = self::ensure_term($tag, 'product_tag', 0);

            if ($tag_id > 0) {
                $tags[$tag_id] = true;
            }
        }

        foreach ($terms['brands'] as $brand) {
            if (!taxonomy_exists('product_brand')) {
                continue;
            }

            $brand_id = self::ensure_term($brand, 'product_brand', 0);

            if ($brand_id > 0) {
                $brands[$brand_id] = true;
            }
        }

        // A term-creation-heavy request must not let the theme's own
        // shutdown hook (inc/cadco-woocommerce.php) sneak in a flush here —
        // that would make finalise()'s flush the second one for the run
        // rather than the only one. See the class docblock.
        delete_option('cadco_flush_category_rules');

        return [
            'categories' => count($categories),
            'tags'       => count($tags),
            'brands'     => count($brands),
        ];
    }

    /**
     * The phases of a run, in the order build_run_queue() puts them, with
     * the words the Apply screen uses while each one is running.
     *
     * @return array<string, string>
     */
    public static function phases(): array
    {
        return [
            'products'  => __('Updating products', 'cadco-theme'),
            'files'     => __('Downloading files', 'cadco-theme'),
            'images'    => __('Setting product images', 'cadco-theme'),
            'resources' => __('Updating the resource library', 'cadco-theme'),
            'cleanup'   => __('Cleaning up', 'cadco-theme'),
        ];
    }

    /**
     * Which phase a job belongs to and one line saying what it does, so the
     * operator watching a run is told what is happening rather than shown a
     * bare count.
     *
     * @param array<string, mixed> $job
     * @return array{phase:string,label:string}
     */
    public static function describe_job(array $job): array
    {
        $op    = (string) ($job['op'] ?? '');
        $model = static fn (): string => (string) ($job['row']['Model #'] ?? '');

        switch ($op) {
            case 'trash':
                /* translators: %s: model number */
                return ['phase' => 'products', 'label' => sprintf(__('Moving %s to the trash', 'cadco-theme'), (string) ($job['sku'] ?? ''))];
            case 'create':
                /* translators: %s: model number */
                return ['phase' => 'products', 'label' => sprintf(__('Creating %s', 'cadco-theme'), $model())];
            case 'update':
                /* translators: %s: model number */
                return ['phase' => 'products', 'label' => sprintf(__('Updating %s', 'cadco-theme'), $model())];
            case 'rename':
                /* translators: 1: old model number, 2: new model number */
                return ['phase' => 'products', 'label' => sprintf(__('Renaming %1$s to %2$s', 'cadco-theme'), (string) ($job['old_sku'] ?? ''), $model())];
            case 'untrash':
                /* translators: %s: model number */
                return ['phase' => 'products', 'label' => sprintf(__('Restoring %s', 'cadco-theme'), $model())];
            case 'media-fetch':
                $roles = [
                    'image'      => __('image', 'cadco-theme'),
                    'spec-sheet' => __('spec sheet', 'cadco-theme'),
                    'manual'     => __('manual', 'cadco-theme'),
                    'video'      => __('video', 'cadco-theme'),
                    'library'    => __('featured document', 'cadco-theme'),
                ];
                $kinds = array_map(static fn ($r): string => $roles[(string) $r] ?? (string) $r, (array) ($job['roles'] ?? []));

                return ['phase' => 'files', 'label' => sprintf(
                    /* translators: 1: kind of file, e.g. "manual", 2: model numbers */
                    __('Downloading the %1$s for %2$s', 'cadco-theme'),
                    self::and_list($kinds !== [] ? $kinds : [__('file', 'cadco-theme')]),
                    self::and_list(array_map('strval', (array) ($job['models'] ?? [])), 3)
                )];
            case 'media-products':
                $models = array_column((array) ($job['products'] ?? []), 'model');
                $count  = count($models);

                return ['phase' => 'images', 'label' => $count > 1
                    ? sprintf(
                        /* translators: 1: first model, 2: last model, 3: number of products */
                        __('Setting product images for %1$s to %2$s (%3$d products)', 'cadco-theme'),
                        (string) $models[0],
                        (string) $models[$count - 1],
                        $count
                    )
                    /* translators: %s: model number */
                    : sprintf(__('Setting product images for %s', 'cadco-theme'), (string) ($models[0] ?? ''))];
            case 'media-resources':
                return ['phase' => 'resources', 'label' => sprintf(
                    /* translators: %d: number of documents and videos */
                    __('linking %d documents and videos to their products', 'cadco-theme'),
                    count((array) ($job['only'] ?? []))
                )];
            case 'media-library':
                return ['phase' => 'resources', 'label' => sprintf(
                    /* translators: %d: number of featured resources */
                    __('Updating the %d featured resources (MEDIA RESOURCES tab)', 'cadco-theme'),
                    count((array) ($job['items'] ?? []))
                )];
            case 'media-cleanup':
                return ['phase' => 'cleanup', 'label' => __('Removing resources the workbook no longer lists', 'cadco-theme')];
        }

        return ['phase' => 'products', 'label' => $op];
    }

    /**
     * Where a run stands after $done jobs: the phase of the next job, how far
     * through that phase it is, what the next job is, and every phase in the
     * queue with its own done/total.
     *
     * @param list<array<string, mixed>> $queue
     * @return array{phase:string,phase_label:string,phase_done:int,phase_total:int,next:string,phases:list<array{key:string,label:string,done:int,total:int}>}
     */
    public static function progress(array $queue, int $done): array
    {
        $labels = self::phases();
        $counts = [];

        foreach (array_values($queue) as $i => $job) {
            $phase = self::describe_job($job)['phase'];
            $counts[$phase] ??= ['done' => 0, 'total' => 0];
            $counts[$phase]['total']++;

            if ($i < $done) {
                $counts[$phase]['done']++;
            }
        }

        $phases = [];

        foreach ($labels as $key => $label) {
            if (isset($counts[$key])) {
                $phases[] = ['key' => $key, 'label' => $label] + $counts[$key];
            }
        }

        $next = isset($queue[$done]) ? self::describe_job($queue[$done]) : null;

        return [
            'phase'       => $next['phase'] ?? 'done',
            'phase_label' => $next !== null ? $labels[$next['phase']] : '',
            'phase_done'  => $next !== null ? $counts[$next['phase']]['done'] : 0,
            'phase_total' => $next !== null ? $counts[$next['phase']]['total'] : 0,
            'next'        => $next['label'] ?? '',
            'phases'      => $phases,
        ];
    }

    /**
     * "A, B and C"; past $max items, "A, B and 3 more".
     *
     * @param list<string> $items
     */
    private static function and_list(array $items, int $max = 0): string
    {
        $items = array_values(array_filter($items, static fn (string $s): bool => $s !== ''));

        if ($max > 0 && count($items) > $max) {
            /* translators: %d: number of further items */
            $items = [...array_slice($items, 0, $max - 1), sprintf(__('%d more', 'cadco-theme'), count($items) - ($max - 1))];
        }

        if (count($items) < 2) {
            return (string) ($items[0] ?? '');
        }

        $last = array_pop($items);

        /* translators: 1: comma-separated items, 2: the last item */
        return sprintf(__('%1$s and %2$s', 'cadco-theme'), implode(', ', $items), $last);
    }

    /**
     * Run one slice of a previously built queue.
     *
     * The queue is passed in rather than derived from a plan, and that is
     * load-bearing. Re-planning per request would be wrong: once the first
     * batch has written its products, a fresh plan sees them as unchanged and
     * files them under skips, so the queue shrinks — and a fixed offset into a
     * shrinking list silently steps over rows that were never applied. The
     * caller builds the queue once and persists it.
     *
     * $budget, in seconds, stops a batch early once that much time has gone,
     * after at least one job. Product jobs take milliseconds, but a media
     * download can take many seconds, and a batch of 25 of them would run
     * past any web request's time limit. The batch reports how far it got
     * in 'done', and the next request starts there. 0 means no limit, for
     * the command line.
     *
     * @param list<array<string, mixed>> $queue
     * @return array{done:int,total:int,complete:bool,log:list<string>,products:int}
     */
    public static function apply_jobs(array $queue, int $offset, int $size, float $budget = 0.0): array
    {
        $total   = count($queue);
        $log     = [];
        $started = microtime(true);
        $done    = $offset;

        foreach (array_slice($queue, $offset, $size) as $job) {
            $log[] = self::run_job($job);
            $done++;

            if ($budget > 0 && microtime(true) - $started >= $budget) {
                break;
            }
        }

        $done = min($done, $total);

        // Mirrors prepare_terms(): a batch that created or edited categories
        // fires the theme's own shutdown-flush; clearing the flag here stops
        // that flush from firing once per term inside this batch. It does
        // not mean the run gets only one flush overall — ajax_batch()
        // deliberately re-arms this same flag after an incomplete batch, so
        // every batch still ends in a flush via its own request's shutdown
        // hook. See the class docblock.
        delete_option('cadco_flush_category_rules');

        return [
            'done'     => $done,
            'total'    => $total,
            'complete' => $done >= $total,
            'log'      => $log,
            // Product jobs only — the screen's "N changes applied" counts
            // these, and reports the media stage separately.
            'products' => count(array_filter($queue, static fn (array $job): bool => !str_starts_with((string) $job['op'], 'media-'))),
        ];
    }

    /**
     * Flatten an approved plan into one ordered list of jobs.
     *
     * Flat so a batch can span operation types and the progress bar advances
     * evenly. Renames that were not approved are dropped here rather than
     * earlier, so the plan the operator reviewed stays intact.
     *
     * Every value in the returned structure is a plain scalar or a nested
     * array of them — no objects, closures or resources — because Task 11
     * persists this queue in a WordPress transient between AJAX requests,
     * and only plain data survives that serialize()/unserialize() round trip
     * intact.
     *
     * @return list<array<string, mixed>>
     */
    public static function build_queue(CADCO_Import_Plan $plan): array
    {
        $queue = [];

        // Trashes run first. A trashed product gives up its slug (WordPress
        // renames it to <slug>__trashed) and drops out of WooCommerce's
        // duplicate-SKU check, both of which a create or rename later in the
        // same run may need: a product the workbook re-keys onto an address
        // or model number an outgoing product still holds would otherwise be
        // created as "<slug>-2", or refused as a duplicate SKU, depending on
        // which of the two happened to run first.
        foreach ($plan->trashes() as $item) {
            $queue[] = ['op' => 'trash', 'post_id' => (int) $item['post_id'], 'sku' => (string) $item['sku']];
        }

        foreach ($plan->creates() as $item) {
            $queue[] = ['op' => 'create', 'row' => $item['row'], 'post_id' => null];
        }

        foreach ($plan->updates() as $item) {
            $queue[] = ['op' => 'update', 'row' => $item['row'], 'post_id' => (int) $item['post_id']];
        }

        foreach ($plan->renames() as $item) {
            if (!empty($item['approved'])) {
                $queue[] = [
                    'op'      => 'rename',
                    'row'     => $item['row'],
                    'post_id' => (int) $item['post_id'],
                    'old_sku' => (string) $item['old_sku'],
                ];
            }
        }

        foreach ($plan->untrashes() as $item) {
            $queue[] = ['op' => 'untrash', 'row' => $item['row'], 'post_id' => (int) $item['post_id']];
        }

        return $queue;
    }

    /**
     * The whole run: the plan's product jobs, then the media stage's.
     *
     * Media comes last because it attaches files to products that the
     * product jobs may only just have created. It is planned from every row,
     * not only the changed ones: a row that is unchanged since the last run
     * may still have media to finish — a download that failed then and
     * works now — and a product skipped as unchanged must not be skipped for
     * that.
     *
     * The MEDIA RESOURCES list ($library, from the Reader) runs with the
     * media stage: its files are downloaded like any other, then the
     * library resources are written and given their featured order.
     *
     * @param list<array<string, mixed>> $rows normalised rows
     * @param list<array<string, mixed>> $library the Reader's 'library'
     * @return list<array<string, mixed>>
     */
    public static function build_run_queue(CADCO_Import_Plan $plan, array $rows, bool $refresh_media = false, bool $skip_media = false, array $library = []): array
    {
        if ($skip_media || !self::media_enabled()) {
            return self::build_queue($plan);
        }

        $media = CADCO_Import_Media_Plan::build($rows)->holding(array_column($plan->helds(), 'sku'));

        return array_merge(
            self::build_queue($plan),
            CADCO_Import_Media_Applier::queue($media, $refresh_media),
            CADCO_Import_Media_Applier::library_queue($library, $media->tenant(), $refresh_media)
        );
    }

    /**
     * Whether Apply runs the media stage at all.
     *
     * On by default. The 'cadco_import_media_disabled' option turns it off
     * site-wide — the browser test suite sets it so a test import never
     * downloads from CADCO's SharePoint — and the cadco_import_media_enabled
     * filter has the last word for code that needs it.
     */
    public static function media_enabled(): bool
    {
        return (bool) apply_filters('cadco_import_media_enabled', !get_option('cadco_import_media_disabled'));
    }

    /**
     * Run one job, never letting it take the batch down with it.
     *
     * set_sku() and set_global_unique_id() can throw WC_Data_Exception — a
     * duplicate SKU, or a GTIN that fails WooCommerce 11's format check
     * (/^[0-9\-]*[0-9Xx]?$/, an 'X' anywhere but the last character throws
     * regardless of uniqueness). One bad row must not abort the AJAX handler
     * mid-batch: whatever was already written stays written, and the
     * operator sees which row failed and why instead of an opaque 500.
     */
    private static function run_job(array $job): string
    {
        if (str_starts_with((string) $job['op'], 'media-')) {
            return CADCO_Import_Media_Applier::run($job);
        }

        try {
            if ($job['op'] === 'trash') {
                wp_trash_post((int) $job['post_id']);

                return sprintf('Trashed %s (#%d)', $job['sku'], (int) $job['post_id']);
            }

            if ($job['op'] === 'untrash') {
                wp_untrash_post((int) $job['post_id']);

                // wp_untrash_post() restores the *previous* status, which for a
                // product trashed while published is 'draft' on modern WordPress.
                // A restore must republish, so the status is set explicitly rather
                // than trusted.
                wp_update_post(['ID' => (int) $job['post_id'], 'post_status' => 'publish']);

                $id = self::write_product($job['row'], (int) $job['post_id']);

                return sprintf('Restored %s (#%d)', $job['row']['Model #'], $id);
            }

            if ($job['op'] === 'rename') {
                // Read before write_product() changes the SKU and slug —
                // this is the product's address as it exists right now, the
                // one a search engine or a bookmark still points at.
                $old_permalink = (string) get_permalink((int) $job['post_id']);

                $id = self::write_product($job['row'], (int) $job['post_id']);

                self::record_redirect(
                    CADCO_Import_Planner::path_of($old_permalink),
                    (string) get_permalink($id)
                );

                return sprintf('Renamed %s to %s (#%d)', $job['old_sku'], $job['row']['Model #'], $id);
            }

            $id = self::write_product($job['row'], $job['post_id'] === null ? null : (int) $job['post_id']);

            return sprintf('%s %s (#%d)', $job['op'] === 'create' ? 'Created' : 'Updated', $job['row']['Model #'], $id);
        } catch (\Throwable $e) {
            $model = (string) ($job['row']['Model #'] ?? $job['sku'] ?? '?');

            return sprintf('FAILED %s: %s', $model, $e->getMessage());
        }
    }

    /**
     * Write one product. Returns its post ID.
     */
    public static function write_product(array $row, ?int $post_id): int
    {
        // The validator's character-set rule (Tier A) is the honest fix for
        // a bad Model # — it is the primary key, so silently altering it
        // would re-key a product without anyone noticing, and blocking is
        // more appropriate than stripping. This is defence in depth for
        // that, not a substitute: write_product() is a public static that
        // can be, and in Task 10's own verification has been, called
        // directly with a row that never went through the validator, so it
        // must not depend on that rule having run. WooCommerce's own SKU
        // setter does not constrain the character set the way its GTIN
        // setter does, so an unstripped tag here would reach the front end
        // via WooCommerce core's own <span class="sku"> block markup, which
        // renders the SKU unescaped.
        $sku     = wp_strip_all_tags(trim((string) ($row['Model #'] ?? '')));
        $product = $post_id === null ? new WC_Product_Simple() : wc_get_product($post_id);

        if (!$product instanceof WC_Product) {
            $product = new WC_Product_Simple();
        }

        // The workbook is third-party data, so it is sanitised here rather than
        // relying on WordPress's kses filters: those only run when the current
        // user lacks unfiltered_html, which makes whether a product name is safe
        // depend on who happened to run the import. A product name is never
        // legitimately HTML, and the_title() does not escape on output.
        $product->set_name(wp_strip_all_tags(trim((string) ($row['Product Name'] ?? ''))));
        $product->set_sku($sku);
        $product->set_slug(cadco_import_product_slug($sku));
        $product->set_status('publish');
        $product->set_catalog_visibility('visible');

        // Primary Description is plain prose in the sheet — WooCommerce runs
        // the short description through wpautop on output, not through
        // esc_html, so the same untrusted-input reasoning applies here.
        $product->set_short_description(wp_strip_all_tags(trim((string) ($row['Primary Description'] ?? ''))));

        // WooCommerce strips anything that is not a digit, hyphen or X from
        // this field. CADCO's format (654796-52113-5) passes through intact.
        $product->set_global_unique_id(trim((string) ($row['UPC#'] ?? '')));
        $product->set_description(self::description($row));

        foreach (['Height' => 'height', 'Width' => 'width', 'Depth' => 'length', 'Weight' => 'weight'] as $column => $setter) {
            $value = trim((string) ($row[$column] ?? ''));

            if (is_numeric($value)) {
                $product->{'set_' . $setter}($value);
            }
        }

        // CADCO's Sort Order. An empty or unreadable cell ranks 0, which
        // sorts by name within the group, as before Sort Order existed.
        $product->set_menu_order(cadco_import_sort_rank((string) ($row['Sort Order'] ?? '')) ?? 0);

        $product->set_category_ids(self::category_ids($row));
        $product->set_tag_ids(self::tag_ids($row));
        $product->set_attributes(self::attributes($row));

        $id = $product->save();

        self::write_meta($id, $row);
        self::write_brand($id, $row);

        return (int) $id;
    }

    /**
     * Bullet columns become real lists rather than a wall of text.
     */
    private static function description(array $row): string
    {
        return self::bullet_list((string) ($row['Supplier Specifications - Bullet Points'] ?? ''))
            . self::bullet_list(
                (string) ($row['Secondary Description (Optional)'] ?? ''),
                __('Additional information', 'cadco-theme')
            );
    }

    /**
     * A bullet block as a heading plus a real list, or '' when there is nothing.
     */
    private static function bullet_list(string $raw, string $heading = ''): string
    {
        $lines = CADCO_Import_Normaliser::bullets($raw);

        if ($lines === []) {
            return '';
        }

        $out = $heading === '' ? '' : '<h3>' . esc_html($heading) . "</h3>\n";
        $out .= "<ul>\n";

        foreach ($lines as $line) {
            $out .= '<li>' . esc_html($line) . "</li>\n";
        }

        return $out . "</ul>\n";
    }

    /**
     * @return list<int>
     */
    private static function category_ids(array $row): array
    {
        $ids = [];

        foreach (CADCO_Import_Plan::categories_for($row) as $pair) {
            $parent_id = self::ensure_term($pair['parent'], 'product_cat', 0);

            if ($parent_id > 0) {
                $child_id = self::ensure_term($pair['child'], 'product_cat', $parent_id);

                // Only the deepest term is assigned; WooCommerce walks the
                // ancestor chain itself when it builds the URL.
                if ($child_id > 0) {
                    $ids[] = $child_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private static function tag_ids(array $row): array
    {
        $ids = [];

        foreach (CADCO_Import_Plan::tags_for($row) as $tag) {
            $id = self::ensure_term($tag, 'product_tag', 0);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<string, WC_Product_Attribute>
     */
    private static function attributes(array $row): array
    {
        $attributes = [];
        $position   = 0;
        $multi      = cadco_import_multi_value_attributes();

        foreach (cadco_import_attribute_columns() as $column => $slug) {
            $raw = trim((string) ($row[$column] ?? ''));

            if ($raw === '' || strcasecmp($raw, 'n/a') === 0) {
                continue;
            }

            $values = in_array($column, $multi, true)
                ? array_filter(array_map('trim', explode(',', $raw)))
                : [$raw];

            $taxonomy = wc_attribute_taxonomy_name($slug);

            if (!taxonomy_exists($taxonomy)) {
                self::ensure_attribute_taxonomy($slug, $column);
            }

            $term_ids = [];

            foreach ($values as $value) {
                $term_id = self::ensure_term($value, $taxonomy, 0);

                if ($term_id > 0) {
                    $term_ids[] = $term_id;
                }
            }

            if ($term_ids === []) {
                continue;
            }

            $attribute = new WC_Product_Attribute();
            $attribute->set_id(wc_attribute_taxonomy_id_by_name($slug));
            $attribute->set_name($taxonomy);
            $attribute->set_options($term_ids);
            $attribute->set_position($position++);
            $attribute->set_visible(true);
            $attribute->set_variation(false);

            $attributes[$taxonomy] = $attribute;
        }

        return $attributes;
    }

    private static function ensure_attribute_taxonomy(string $slug, string $label): void
    {
        if (wc_attribute_taxonomy_id_by_name($slug) > 0) {
            return;
        }

        wc_create_attribute([
            'name'         => $label,
            'slug'         => $slug,
            'type'         => 'select',
            'order_by'     => 'menu_order',
            'has_archives' => false,
        ]);

        delete_transient('wc_attribute_taxonomies');
        WC_Cache_Helper::invalidate_cache_group('woocommerce-attributes');

        register_taxonomy(
            wc_attribute_taxonomy_name($slug),
            ['product'],
            ['hierarchical' => false, 'show_ui' => false, 'query_var' => false, 'rewrite' => false]
        );
    }

    /**
     * Every update_post_meta() call below wraps its value in wp_slash(), and
     * that is load-bearing, not decorative, for every one of them — not just
     * the JSON snapshot at the end. update_metadata() (which
     * update_post_meta() wraps) unconditionally runs the incoming value
     * through wp_unslash() before storing it: it is designed to accept
     * values straight from $_POST, which WordPress itself slashes on every
     * request. Any value passed here that happens to contain a real
     * backslash — a bullet list's '\n', a warranty clause with an escaped
     * quote, the JSON snapshot's own '\n'/unicode escapes — would otherwise
     * lose it silently before ever reaching the database.
     *
     * That is worse than a dropped character for the snapshot and hash
     * specifically: CADCO_Import_Planner::hash() and comparable() are
     * computed from $row, not from what actually landed in the database, so
     * a stripped backslash makes the *stored* value permanently disagree
     * with a $row that was never wrong. Every later run then reads the
     * corrupted value back, finds it byte-for-byte different from a freshly
     * computed comparable() payload for what is otherwise an unchanged
     * product... except the corruption is stable, so the hash comparison
     * (computed the same corrupted way both times) still matches and the
     * product is quietly skipped forever, its bad snapshot never rewritten.
     * wp_slash() adds back the one level of escaping wp_unslash() is about
     * to remove, so what lands in the database is byte-for-byte what $row
     * actually contained.
     */
    private static function write_meta(int $post_id, array $row): void
    {
        foreach (cadco_import_meta_columns() as $column => $key) {
            $value = trim((string) ($row[$column] ?? ''));

            if ($value === '') {
                delete_post_meta($post_id, self::META_PREFIX . $key);
                continue;
            }

            update_post_meta($post_id, self::META_PREFIX . $key, wp_slash($value));
        }

        update_post_meta($post_id, self::META_PREFIX . 'source_sheet', wp_slash((string) ($row['__sheet'] ?? '')));
        update_post_meta($post_id, self::META_PREFIX . 'source_row', (int) ($row['__row'] ?? 0));
        update_post_meta($post_id, self::META_PREFIX . 'import_hash', CADCO_Import_Planner::hash($row));
        update_post_meta($post_id, self::META_PREFIX . 'import_format', cadco_import_format_version());

        // The payload the next run's plan will diff this product's new row
        // against — see CADCO_Import_Planner::diff(). Stored as exactly what
        // comparable() returns, never anything derived from it, because
        // diff() only stays honest (identical hash <=> identical payload) if
        // hash() and this snapshot are built from the same payload.
        update_post_meta(
            $post_id,
            self::META_PREFIX . cadco_import_snapshot_meta_key(),
            wp_slash(wp_json_encode(CADCO_Import_Planner::comparable($row)))
        );
    }

    private static function write_brand(int $post_id, array $row): void
    {
        $brand = trim((string) ($row['Brand Name'] ?? ''));

        if ($brand === '' || !taxonomy_exists('product_brand')) {
            return;
        }

        $term_id = self::ensure_term($brand, 'product_brand', 0);

        // A 0 here means ensure_term() failed to find or create the term.
        // Passing it through to wp_set_object_terms() would silently clear
        // whatever brand the product already had rather than leaving it be.
        if ($term_id > 0) {
            wp_set_object_terms($post_id, [$term_id], 'product_brand');
        }
    }

    /**
     * Find or create a term, returning its ID (0 on failure).
     *
     * The lookup is parent-scoped rather than a plain get_term_by('name', ...)
     * — the workbook legitimately reuses a child category name under two
     * different parents (e.g. 'Accessories for Demo / Sampling Carts' under
     * both Countertop Equipment and Foodservice Carts in the corrected
     * sheet), and get_term_by('name', ...) picks arbitrarily among same-name
     * terms across every parent. For whichever homonym it does not pick, the
     * old code fell through to wp_insert_term(), hit a term_exists error,
     * misread that error's data shape, and returned 0 — silently dropping
     * the product's category.
     */
    private static function ensure_term(string $name, string $taxonomy, int $parent): int
    {
        $name = trim($name);

        if ($name === '' || !taxonomy_exists($taxonomy)) {
            return 0;
        }

        $existing = get_terms([
            'taxonomy'   => $taxonomy,
            'name'       => $name,
            'parent'     => $parent,
            'hide_empty' => false,
            'number'     => 1,
        ]);

        if (!is_wp_error($existing) && $existing !== []) {
            return (int) $existing[0]->term_id;
        }

        // A category renamed on the site keeps its slug ("Griddle" shown as
        // "Griddles" is still griddle), so the workbook's name still finds it
        // and the import neither renames it back nor makes a twin.
        $by_slug = get_terms([
            'taxonomy'   => $taxonomy,
            'slug'       => sanitize_title($name),
            'parent'     => $parent,
            'hide_empty' => false,
            'number'     => 1,
        ]);

        if (!is_wp_error($by_slug) && $by_slug !== []) {
            return (int) $by_slug[0]->term_id;
        }

        $created = wp_insert_term($name, $taxonomy, ['parent' => $parent]);

        if (is_wp_error($created)) {
            // term_exists is the expected error when the slug is already
            // taken by a term with a different parent. Its $data is the
            // existing term_id as a plain int, never an array — confirmed
            // against wp-includes/taxonomy.php, where both term_exists
            // returns pass $existing_term->term_id as the WP_Error's $data
            // argument. Any other error code (empty_term_name,
            // invalid_taxonomy, ...) carries no usable term id.
            $data = $created->get_error_data();

            return $created->get_error_code() === 'term_exists' && is_int($data) ? $data : 0;
        }

        $term_id = (int) $created['term_id'];

        // A new category goes after its siblings. Without an 'order' value
        // WooCommerce sorts it first, ahead of the order an editor set in
        // Products > Categories (the sidebar's and the category pages'
        // order); a merged accessories category landed above the carts it
        // belongs under that way.
        if ($taxonomy === 'product_cat') {
            $last = 0;

            foreach ((array) get_terms(['taxonomy' => 'product_cat', 'parent' => $parent, 'hide_empty' => false, 'fields' => 'ids', 'exclude' => [$term_id]]) as $sibling) {
                $last = max($last, (int) get_term_meta((int) $sibling, 'order', true) + 1);
            }

            update_term_meta($term_id, 'order', $last);
        }

        return $term_id;
    }

    /**
     * Remember that a product used to live at a different address.
     *
     * $from is a path (e.g. '/products/convection-ovens/bakerlux-classic/xaf-113'),
     * not a SKU — see the class docblock note on run_job()'s rename branch.
     * Renames are historical events a future workbook run cannot reconstruct
     * (the old permalink is gone the moment write_product() changes the
     * slug), so unlike the legacy-URL half of the redirect map (built at
     * export time from _cadco_legacy_url — see
     * CADCO_Import_Repository::legacy_urls()), this one has to stay
     * persisted here, in an option that only ever grows across rename runs.
     *
     * A blank $from means path extraction failed (get_permalink() returned
     * something unparsable) — nothing usable to redirect from, so nothing is
     * recorded rather than writing a bogus '' key.
     */
    private static function record_redirect(string $from, string $to): void
    {
        if ($from === '') {
            return;
        }

        $map = (array) get_option('cadco_import_redirects', []);

        // A canonical-integer path segment used as an array key is silently
        // coerced to int by PHP. Casting here keeps the key's type explicit
        // and stops the option's shape from drifting depending on whether a
        // given path happens to look numeric.
        $map[(string) $from] = $to;

        update_option('cadco_import_redirects', $map, false);
    }

    /**
     * Delete the hand-built category tree, exactly once, ever.
     *
     * The catalogue is derived wholly from the workbook, so the 26 terms that
     * predate the importer are removed rather than reused.
     *
     * Guarded by a one-shot option, and that guard is load-bearing. The 26 are
     * *pre-existing* — after the first import there are none left to delete,
     * only derived ones. Re-wiping on every run would churn term IDs, and
     * products skipped as unchanged (§6.1) are never re-assigned, so their
     * term relations would be left pointing at terms that no longer exist.
     *
     * Terms the workbook stops implying are still cleaned up on every run —
     * that is finalise()'s orphan pass, which is a different job.
     */
    private static function reset_taxonomy_once(): void
    {
        if (get_option('cadco_import_taxonomy_reset') === 'done') {
            return;
        }

        foreach (['product_cat', 'product_tag'] as $taxonomy) {
            $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);

            if (is_wp_error($terms)) {
                continue;
            }

            foreach ($terms as $term) {
                // WooCommerce recreates 'uncategorized' as the default term,
                // so deleting it achieves nothing but churn.
                if ($term->slug !== 'uncategorized') {
                    wp_delete_term($term->term_id, $taxonomy);
                }
            }
        }

        update_option('cadco_import_taxonomy_reset', 'done', false);
    }

    /**
     * Everything that must happen once, after all batches.
     *
     * Orphan terms are reported as well as removed (design spec §5.5) — a
     * term the workbook stopped implying disappears from the catalogue
     * silently otherwise, with no record anywhere that it ever existed or
     * that this run was the one that cleaned it up.
     *
     * @return list<string> the removed terms, as "Name (taxonomy)"
     */
    public static function finalise(): array
    {
        self::link_related_products();

        $removed = [];

        foreach (['product_cat', 'product_tag', 'product_brand'] as $taxonomy) {
            foreach (CADCO_Import_Repository::orphan_terms($taxonomy) as $orphan) {
                wp_delete_term($orphan['term_id'], $taxonomy);
                $removed[] = sprintf('%s (%s)', $orphan['name'], $taxonomy);
            }
        }

        // The flush guaranteed to happen if apply reaches completion —
        // earlier batches may already have flushed too, via ajax_batch()'s
        // safety-net re-arm for an incomplete batch. See the class docblock.
        delete_option('cadco_flush_category_rules');
        flush_rewrite_rules(false);

        return $removed;
    }

    /**
     * Resolve Parent Product references into related-product links.
     *
     * Both products stay simple. The link is stored on the parent as a list of
     * child post IDs and surfaced through the woocommerce_related_products
     * filter, which templates/single-product.html already renders.
     *
     * A Parent Product cell names one model or several — see
     * cadco_import_parent_models() — and a child listed against several
     * parents is linked from each of them.
     *
     * Rebuilt from scratch every run so a reference removed from the workbook
     * disappears rather than lingering.
     */
    private static function link_related_products(): void
    {
        global $wpdb;

        // update_post_meta() below invalidates the cache for a parent that
        // keeps or gains children, but a parent whose reference was *removed*
        // from the workbook never gets an update_post_meta() call at all —
        // going straight at $wpdb->delete() would leave its cached value
        // stale in the (persistent, on WP Engine's Redis) post_meta object
        // cache group, serving a link that no longer exists in the database.
        // Recording every previously-linked parent up front and clearing its
        // cache after the delete is what makes a removed reference actually
        // disappear.
        $previously_linked = $wpdb->get_col(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_cadco_related_children'"
        );

        $wpdb->delete($wpdb->postmeta, ['meta_key' => '_cadco_related_children']);

        foreach ($previously_linked as $post_id) {
            wp_cache_delete((int) $post_id, 'post_meta');
        }

        $children = $wpdb->get_results(
            "SELECT pm.post_id, pm.meta_value AS parent_sku
               FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
              WHERE pm.meta_key = '_cadco_parent_model'
                AND pm.meta_value <> ''
                AND p.post_type = 'product'
                AND p.post_status NOT IN ('trash', 'auto-draft')",
            ARRAY_A
        ) ?: [];

        $grouped = [];

        // The cell holds a list of models, not one: an accessory that fits
        // four sizes of warming table names all four, and the child appears
        // under each of them. Passing the raw cell to find_by_sku() looked up
        // the SKU 'WTBS-2N-HD, WTBS-3N-HD, WTBS-4N-HD', found nothing, and
        // linked the accessory to no parent at all — silently, because a
        // parent with no children is indistinguishable from one that was
        // never referenced.
        $resolved = [];

        foreach ($children as $child) {
            foreach (cadco_import_parent_models((string) $child['parent_sku']) as $model) {
                // One lookup per distinct model rather than per row: the
                // WTBS parents are each named by up to eight accessories,
                // and wc_get_product_id_by_sku() is a database query.
                if (!array_key_exists($model, $resolved)) {
                    $resolved[$model] = CADCO_Import_Repository::find_by_sku($model);
                }

                if ($resolved[$model] !== null) {
                    $grouped[$resolved[$model]][] = (int) $child['post_id'];
                }
            }
        }

        foreach ($grouped as $parent_id => $child_ids) {
            update_post_meta($parent_id, '_cadco_related_children', array_values(array_unique($child_ids)));
        }
    }
}

/**
 * Surface imported parent/child links in the Related Products block.
 *
 * WooCommerce generates related products from shared categories and tags, so
 * there is no field to write to — this filter is the supported way in.
 *
 * wc_get_related_products() shuffles this filter's return value and slices it
 * down to $args['limit'] afterwards, unconditionally. Appending children onto
 * whatever the core query already found — a pool of roughly limit + 10 —
 * gave each child only about limit / (limit + 10) odds of surviving that
 * slice. Replacing the pool with just the children when an explicit link
 * exists is what actually guarantees they appear, because a shuffle-then-
 * slice of a pool no larger than the limit keeps every element.
 */
add_filter('woocommerce_related_products', static function ($related, $product_id, $args) {
    $children = get_post_meta((int) $product_id, '_cadco_related_children', true);

    if (!is_array($children) || $children === []) {
        return $related;
    }

    $excluded = array_map('intval', (array) ($args['excluded_ids'] ?? []));
    $excluded[] = (int) $product_id;

    $children = array_values(array_diff(array_unique(array_map('intval', $children)), $excluded));

    return $children !== [] ? $children : $related;
}, 10, 3);
