<?php

/**
 * "Card image" on the product screen: how the product photo sits in product
 * cards, and a dialog to frame it by hand (BugHerd #5).
 *
 * The automatic framing (inc/cadco-card-image.php) gets most photos right. For
 * the rest, an editor opens the dialog, zooms and drags the photo inside the
 * card's shape, and saves. The choice is attachment meta, so it belongs to the
 * photo: it survives product imports as long as the photo itself is unchanged.
 *
 * Pieces:
 *   - a side meta box under "Product image" with the current card and a button;
 *   - `cadco_card_framing_get`  (dialog data: the photo, its trim box, the
 *     detected background, the saved framing, two neighbouring cards);
 *   - `cadco_card_framing_save` (stores the framing and remakes the card);
 *   - assets/js/cadco-card-framing.js and assets/css/cadco-card-framing.css.
 */

declare(strict_types=1);

const CADCO_CARD_FRAMING_NONCE = 'cadco_card_framing';

add_action('add_meta_boxes_product', static function (): void {
    add_meta_box('cadco-card-image', __('Card image', 'cadco'), 'cadco_card_framing_meta_box', 'product', 'side', 'low');
});

/* Right under "Product image", the photo it is about. A user who has
   rearranged the boxes has a saved order the new box is not in yet (it would
   land at the very bottom), so it is placed there in that order too; once they
   move it themselves, their order already names it and is left alone. */
add_filter('get_user_option_meta-box-order_product', static function ($order) {
    if (!is_array($order) || empty($order['side']) || str_contains(implode(',', $order), 'cadco-card-image')) {
        return $order;
    }

    $side = explode(',', (string) $order['side']);
    $at   = array_search('postimagediv', $side, true);
    array_splice($side, $at === false ? count($side) : $at + 1, 0, ['cadco-card-image']);
    $order['side'] = implode(',', $side);

    return $order;
});

add_action('admin_enqueue_scripts', static function (string $hook): void {
    $screen = get_current_screen();

    if (!in_array($hook, ['post.php', 'post-new.php'], true) || !$screen || $screen->post_type !== 'product') {
        return;
    }

    $ver = static fn (string $rel): string => (string) filemtime(get_theme_file_path($rel));

    wp_enqueue_style('cadco-card-framing', get_theme_file_uri('assets/css/cadco-card-framing.css'), [], $ver('assets/css/cadco-card-framing.css'));
    wp_enqueue_script('cadco-card-framing', get_theme_file_uri('assets/js/cadco-card-framing.js'), [], $ver('assets/js/cadco-card-framing.js'), true);
    wp_localize_script('cadco-card-framing', 'cadcoCardFraming', [
        'ajax'    => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce(CADCO_CARD_FRAMING_NONCE),
        'padding' => CADCO_CARD_PADDING,
        'maxUp'   => CADCO_CARD_MAX_UP,
        'cardW'   => CADCO_CARD_WIDTH,
        'cardH'   => CADCO_CARD_HEIGHT,
    ]);
});

/**
 * The image the card shows now: the card size when there is one, otherwise
 * the photo the card falls back to (shown contained, as the card does).
 */
function cadco_card_framing_current_url(int $attachment_id): string
{
    $size = cadco_card_image_exists($attachment_id) ? CADCO_CARD_SIZE : 'medium_large';
    $src  = wp_get_attachment_image_src($attachment_id, $size);

    return is_array($src) ? (string) $src[0] : '';
}

/**
 * Whether the saved framing differs from automatic.
 */
function cadco_card_framing_is_custom(int $attachment_id): bool
{
    $f = cadco_card_image_framing($attachment_id);

    return $f['mode'] === 'manual' || $f['background'] !== '';
}

function cadco_card_framing_meta_box(\WP_Post $post): void
{
    $thumb = (int) get_post_thumbnail_id($post->ID);
    $url   = $thumb ? cadco_card_framing_current_url($thumb) : '';
    $custom = $thumb && cadco_card_framing_is_custom($thumb);
    ?>
    <div class="cadco-cf-box" data-product="<?php echo (int) $post->ID; ?>" data-attachment="<?php echo $thumb; ?>">
        <p class="cadco-cf-box__empty"<?php echo $thumb ? ' hidden' : ''; ?>><?php esc_html_e('Set a product image to frame its card.', 'cadco'); ?></p>
        <div class="cadco-cf-box__ready"<?php echo $thumb ? '' : ' hidden'; ?>>
            <button type="button" class="cadco-cf-box__thumb" data-cf-open aria-label="<?php esc_attr_e('Adjust card framing', 'cadco'); ?>">
                <img src="<?php echo esc_url($url); ?>" alt="">
            </button>
            <div class="cadco-cf-box__status">
                <span><i class="cadco-cf-dot<?php echo $custom ? ' is-custom' : ''; ?>"></i><span data-cf-status><?php echo $custom ? esc_html__('Custom framing', 'cadco') : esc_html__('Automatic', 'cadco'); ?></span></span>
                <button type="button" class="button-link" data-cf-reset<?php echo $custom ? '' : ' hidden'; ?>><?php esc_html_e('Reset', 'cadco'); ?></button>
            </div>
            <button type="button" class="button" data-cf-open><?php esc_html_e('Adjust framing', 'cadco'); ?></button>
        </div>
    </div>
    <?php
}

/**
 * The checks both endpoints share: a valid nonce, and a user who may edit
 * the attachment. Returns the attachment ID.
 */
function cadco_card_framing_request_attachment(): int
{
    check_ajax_referer(CADCO_CARD_FRAMING_NONCE, 'nonce');

    $id = isset($_POST['attachment']) ? absint(wp_unslash($_POST['attachment'])) : 0;

    if (!$id || !wp_attachment_is_image($id) || !current_user_can('edit_post', $id)) {
        wp_send_json_error(['message' => __('This image cannot be framed.', 'cadco')], 403);
    }

    return $id;
}

/**
 * Up to two products beside this one in its category, in the order the
 * category page lists them, with the image their card shows.
 *
 * @return list<array{src: string, sku: string}>
 */
function cadco_card_framing_neighbours(int $product_id): array
{
    $terms = get_the_terms($product_id, 'product_cat');

    if (!is_array($terms) || !$terms) {
        return [];
    }

    $ids = get_posts([
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'orderby'        => 'menu_order title',
        'order'          => 'ASC',
        'no_found_rows'  => true,
        'tax_query'      => [['taxonomy' => 'product_cat', 'terms' => (int) $terms[0]->term_id, 'include_children' => false]],
    ]);
    $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id === $product_id || has_post_thumbnail($id)));
    $at  = array_search($product_id, $ids, true);
    $out = [];

    $pick = $at === false
        ? array_slice($ids, 0, 2)
        : array_filter([$ids[$at - 1] ?? ($ids[$at + 2] ?? null), $ids[$at + 1] ?? ($ids[$at - 2] ?? null)]);

    foreach ($pick as $id) {
        $out[] = [
            'src' => cadco_card_framing_current_url((int) get_post_thumbnail_id((int) $id)),
            'sku' => (string) get_post_meta((int) $id, '_sku', true),
        ];
    }

    return $out;
}

add_action('wp_ajax_cadco_card_framing_get', static function (): void {
    $id       = cadco_card_framing_request_attachment();
    $analysis = cadco_card_image_analysis($id);

    if ($analysis === null) {
        wp_send_json_error(['message' => __('This image cannot be framed on this server.', 'cadco')], 500);
    }

    $product = isset($_POST['product']) ? absint(wp_unslash($_POST['product'])) : 0;
    $product = $product && current_user_can('edit_post', $product) ? $product : 0;

    wp_send_json_success($analysis + [
        'framing'    => cadco_card_image_framing($id),
        'neighbours' => $product ? cadco_card_framing_neighbours($product) : [],
        'sku'        => $product ? (string) get_post_meta($product, '_sku', true) : '',
        'name'       => $product ? get_the_title($product) : '',
    ]);
});

add_action('wp_ajax_cadco_card_framing_save', static function (): void {
    $id       = cadco_card_framing_request_attachment();
    $raw      = isset($_POST['framing']) ? json_decode((string) wp_unslash($_POST['framing']), true) : null;
    $analysis = cadco_card_image_analysis($id);

    if (!is_array($raw) || $analysis === null) {
        wp_send_json_error(['message' => __('The framing could not be read.', 'cadco')], 400);
    }

    $manual     = ($raw['mode'] ?? '') === 'manual';
    $background = in_array($raw['background'] ?? '', ['white', 'photo'], true) ? (string) $raw['background'] : '';

    // The detected background is the default: only a change from it is stored.
    if ($background === $analysis['detected']) {
        $background = '';
    }

    if (!$manual && $background === '') {
        delete_post_meta($id, CADCO_CARD_META);
    } else {
        $clamp = static fn ($v, float $min, float $max): float => max($min, min($max, is_numeric($v) ? (float) $v : 0.5));
        $value = ['mode' => $manual ? 'manual' : 'auto'];

        if ($manual) {
            $value += [
                'zoom' => round($clamp($raw['zoom'] ?? 1, 1.0, 4.0), 4),
                'x'    => round($clamp($raw['x'] ?? 0.5, 0.0, 1.0), 4),
                'y'    => round($clamp($raw['y'] ?? 0.5, 0.0, 1.0), 4),
            ];
        }

        if ($background !== '') {
            $value['background'] = $background;
        }

        update_post_meta($id, CADCO_CARD_META, wp_slash((string) wp_json_encode($value)));
    }

    if (!cadco_card_image_rebuild($id)) {
        wp_send_json_error(['message' => __('The framing was saved, but the card image could not be made. Try again.', 'cadco')], 500);
    }

    wp_send_json_success([
        'url'     => cadco_card_framing_current_url($id),
        'custom'  => cadco_card_framing_is_custom($id),
        'framing' => cadco_card_image_framing($id),
    ]);
});
