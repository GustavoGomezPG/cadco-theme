<?php
/**
 * Product search, ranked.
 *
 * WordPress's own search matches the typed text as one string against the title,
 * excerpt and content, and never looks at the SKU, which is Cadco's model
 * number. So "VKII-220+" found only an accessory whose description mentions
 * "VKII-220", and "ovens" matched accessories named "... for VariKwik Ovens"
 * ahead of the ovens themselves, which are titled "Oven".
 *
 * This scores each product instead:
 *   model number equal to the search          1000
 *   model number starting with it              500
 *   model number containing it                 300
 *   every word in the product name             200 (+50 for an exact phrase of 2+ words)
 *   every word in its category names           180
 *   every word across name, model, categories  150
 *   every word in the description               20 (only when nothing better)
 * Words match their plural ("oven" finds "ovens" and the reverse) and model
 * numbers match without their punctuation ("vkii220" finds "VKII-220").
 * Accessories lose 40, so they follow the products they belong to. Products
 * that match nothing are left out.
 *
 * The catalogue is a few hundred products, so it is scored in PHP from one
 * query rather than in SQL.
 */

/** Lowercase letters and digits only: how model numbers are compared. */
function cadco_search_compact(string $s): string
{
    return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($s));
}

/** The text's words, lowercased, punctuation dropped. */
function cadco_search_words(string $s): array
{
    $s = strtolower(html_entity_decode(wp_strip_all_tags($s), ENT_QUOTES, 'UTF-8'));

    return array_values(array_filter(preg_split('/[^a-z0-9]+/', $s) ?: [], static fn ($w): bool => $w !== ''));
}

/** A word without its plural ending. */
function cadco_search_stem(string $w): string
{
    if (strlen($w) > 4 && preg_match('/(ches|shes|sses|xes)$/', $w)) {
        return substr($w, 0, -2);
    }

    if (strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) {
        return substr($w, 0, -1);
    }

    return $w;
}

/**
 * Whether every search word is in the text. A word matches a text word that
 * starts with its stem ("oven" -> "ovens"); a word with digits (a model
 * number) also matches inside the compacted text.
 *
 * @param list<string> $tokens stems
 */
function cadco_search_has_all(array $tokens, string $text): bool
{
    if ($tokens === []) {
        return false;
    }

    $words   = cadco_search_words($text);
    $compact = cadco_search_compact($text);

    foreach ($tokens as $t) {
        $found = false;

        foreach ($words as $w) {
            if (str_starts_with($w, $t)) {
                $found = true;
                break;
            }
        }

        if (!$found && preg_match('/\d/', $t) && str_contains($compact, $t)) {
            $found = true;
        }

        if (!$found) {
            return false;
        }
    }

    return true;
}

/**
 * Product ids for a search, best first.
 *
 * @return list<int>
 */
function cadco_search_product_ids(string $term): array
{
    global $wpdb;

    $term = trim($term);
    $q    = cadco_search_compact($term);

    if ($term === '' || $q === '') {
        return [];
    }

    $tokens = array_values(array_unique(array_map('cadco_search_stem', cadco_search_words($term))));

    $rows = $wpdb->get_results(
        "SELECT p.ID, p.post_title, p.post_excerpt, p.post_content, p.menu_order, sku.meta_value AS sku, par.meta_value AS parent
           FROM {$wpdb->posts} p
      LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
      LEFT JOIN {$wpdb->postmeta} par ON par.post_id = p.ID AND par.meta_key = '_cadco_parent_model'
          WHERE p.post_type = 'product' AND p.post_status = 'publish'"
    );

    $hideChildren = class_exists('CADCO_Display_Settings') && CADCO_Display_Settings::hide_children();
    $cats         = [];

    foreach ((array) wp_get_object_terms(wp_list_pluck($rows, 'ID'), 'product_cat', ['fields' => 'all_with_object_id']) as $t) {
        $cats[(int) $t->object_id][] = html_entity_decode($t->name, ENT_QUOTES, 'UTF-8');
    }

    $scored = [];

    foreach ($rows as $r) {
        if ($hideChildren && trim((string) $r->parent) !== '') {
            continue;
        }

        $id      = (int) $r->ID;
        $sku     = cadco_search_compact((string) $r->sku);
        $title   = (string) $r->post_title;
        $catText = implode(' ', $cats[$id] ?? []);
        $score   = 0;

        if ($sku !== '' && $sku === $q) {
            $score = 1000;
        } elseif ($sku !== '' && str_starts_with($sku, $q) && strlen($q) >= 3) {
            $score = 500;
        } elseif ($sku !== '' && strlen($q) >= 3 && str_contains($sku, $q)) {
            $score = 300;
        } elseif (cadco_search_has_all($tokens, $title)) {
            $score = 200 + (count($tokens) > 1 && stripos($title, $term) !== false ? 50 : 0);
        } elseif (cadco_search_has_all($tokens, $catText)) {
            $score = 180;
        } elseif (cadco_search_has_all($tokens, $title . ' ' . $r->sku . ' ' . $catText)) {
            $score = 150;
        } elseif (cadco_search_has_all($tokens, $r->post_excerpt . ' ' . $r->post_content)) {
            $score = 20;
        }

        if ($score === 0) {
            continue;
        }

        if ($score < 1000 && stripos($catText, 'accessor') !== false) {
            $score -= 40;
        }

        $scored[] = [$id, $score, (int) $r->menu_order, $title];
    }

    // A product that only mentions the words in its description is noise when
    // better matches exist ("ovens" in a cart's description); it is kept only
    // when nothing better was found.
    if ($scored !== [] && max(array_column($scored, 1)) >= 100) {
        $scored = array_values(array_filter($scored, static fn ($s): bool => $s[1] >= 60));
    }

    usort($scored, static fn ($a, $b): int => [$b[1], $a[2], $a[3]] <=> [$a[1], $b[2], $b[3]]);

    return array_column($scored, 0);
}
