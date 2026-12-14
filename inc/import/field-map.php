<?php

/**
 * Which spreadsheet column goes where.
 *
 * Pure data, deliberately. Every unit in the import pipeline reads its column
 * rules from this file so that the rules exist in exactly one place — the
 * validator, the planner and the applier must never restate them.
 *
 * Column names are the literal header text from the workbook, including its
 * spacing and punctuation quirks ('Model #', '(UPS/FedEx or LTL?)'). They are
 * matched by name because column *positions* differ between sheets of the same
 * file and change between revisions.
 */

declare(strict_types=1);

/**
 * The sheets the importer recognises, mapped to the top-level product
 * category each one creates on the storefront.
 *
 * The tab name used to *be* the category name — CADCO_Import_Plan::categories_for()
 * title-cased it and used it as the parent term. That made a spreadsheet tab
 * label a public-facing category name and a URL segment, so renaming a tab
 * silently restructured the shop: categories match by name and are never
 * renamed in place, so a retitled tab creates a second category and strands
 * the first, empty, on a live URL.
 *
 * Declaring the category here breaks that coupling. CADCO may retitle a tab
 * however they like; what customers see changes only when this map does.
 *
 * The workbook's tab is currently 'CONVECTION | COOK & HOLD OVENS' — the pipe
 * is a tab-label convention, not something that belongs in a category name.
 *
 * Matched case-insensitively. A sheet whose name begins with '_' is skipped
 * so CADCO can keep working notes in the workbook; any other unrecognised
 * sheet is a Tier A error rather than a silent skip, because a genuinely new
 * product line should be a deliberate decision rather than a new category
 * appearing on the shop because someone added a tab.
 *
 * @return array<string, string> sheet name => category name
 */
function cadco_import_sheet_categories(): array
{
    return [
        'CONVECTION | COOK & HOLD OVENS' => 'Convection & Cook-Hold Ovens',
        'FAST COOKING OVENS'             => 'Fast Cooking Ovens',
        'COUNTERTOP EQUIPMENT'           => 'Countertop Equipment',
        'FOODSERVICE CARTS'              => 'Foodservice Carts',
    ];
}

/**
 * Tab names CADCO has shipped before, mapped to the canonical name above.
 *
 * A workbook is not always the newest one: the History tab restores an
 * archived run from an earlier revision, and CADCO occasionally reverts a
 * change. Without this an older workbook stops importing the moment a tab is
 * retitled, which is the failure this whole indirection exists to avoid.
 *
 * Declared rather than guessed, for the same reason as
 * cadco_import_value_aliases(): no string-distance rule relates
 * 'CONVECTION OVENS' to 'CONVECTION | COOK & HOLD OVENS' without also
 * matching sheets that are genuinely different.
 *
 * @return array<string, string> former sheet name => canonical sheet name
 */
function cadco_import_sheet_aliases(): array
{
    return [
        // Retitled in the 12 August 2026 revision.
        'CONVECTION OVENS' => 'CONVECTION | COOK & HOLD OVENS',
    ];
}

/**
 * The sheets the importer recognises, in canonical order.
 */
function cadco_import_sheets(): array
{
    return array_keys(cadco_import_sheet_categories());
}

/**
 * The storefront category a sheet places its products under, or '' if the
 * sheet is not one the importer recognises.
 *
 * Resolves a former tab name too. The Reader canonicalises '__sheet' as it
 * reads, so in a live run the alias branch is never needed — it is here so
 * that a row carrying a name from an older revision, wherever it reaches this
 * function from, still lands in the same category rather than in none.
 */
function cadco_import_sheet_category(string $sheet): string
{
    $sheet = trim($sheet);

    foreach (cadco_import_sheet_aliases() as $alias => $canonical) {
        if (strcasecmp($sheet, $alias) === 0) {
            $sheet = $canonical;
            break;
        }
    }

    return cadco_import_sheet_categories()[$sheet] ?? '';
}

/**
 * Column headings that mean the same field, mapped to the canonical heading.
 *
 * Applied by the Reader as it builds each sheet's header row, so every unit
 * downstream sees one name. The convection sheet calls its manual column
 * 'Install / Manual URL' while the other three call it 'Manual URL'; because
 * the manual column is not required, the mismatch dropped 73 links per run
 * without raising anything.
 *
 * @return array<string, string> heading as written => canonical heading
 */
function cadco_import_column_aliases(): array
{
    return [
        'Install / Manual URL' => 'Manual URL',
        'Installation Manual URL' => 'Manual URL',
    ];
}

/**
 * The canonical UPC shape: 654796-52113-5.
 *
 * Presence alone is not enough. The source workbook contained
 * '654796-+28:3052193-7' — a corrupted formula artifact — which a
 * non-empty check would have accepted and imported as a product identifier.
 */
function cadco_import_upc_pattern(): string
{
    return '/^\d{6}-\d{5}-\d$/';
}

/**
 * Columns that must carry a real value. Blank is a Tier C error.
 */
function cadco_import_required_fields(): array
{
    return [
        'UPC#',
        'Model #',
        'Product Name',
        'Type',
        'Brand Name',
        'Lead Time',
        'Primary Description',
        'Supplier Specifications - Bullet Points',
        'Height',
        'Width',
        'Depth',
        'Weight',
    ];
}

/**
 * Columns where "not applicable" is legitimate but must be said out loud.
 *
 * An explicit 'n/a' passes; a blank does not. A blank cell cannot be
 * distinguished from "nobody has filled this in yet", and the whole point of
 * the strict policy is to remove that ambiguity.
 */
function cadco_import_na_fields(): array
{
    return [
        'Certifications',
        'Wattage',
        'Voltage',
        'Amps',
        'Plug Type',
        'Freight Class',
        '(UPS/FedEx or LTL?)',
        'Package Height',
        'Package Width',
        'Package Length',
        'Package Weight',
        'Country Of Origin',
        'Material',
        'Color',
        'Affected by Prop 65 Yes or No',
    ];
}

/**
 * Values that mean the same thing but share no spelling.
 *
 * Everything else in this system infers variants from the text: the
 * normaliser groups by a case- and punctuation-insensitive key, and the
 * validator by edit distance. Neither can relate 'IT' to 'Italy' — they are
 * different strings of different lengths, and no threshold that caught them
 * would avoid flagging genuinely different values.
 *
 * So these are declared rather than guessed. The workbook holds 43 'IT'
 * against 37 'Italy'; without this table both survive and the catalogue ends
 * up with two country terms for one country, with nobody told.
 *
 * Keyed by column, then by the alias in lower case.
 *
 * The table is per-column because the same word is canonical in one column
 * and an alias in another: Color standardises on 'Stainless' (the finish),
 * Material on 'Stainless Steel' (the substance). A single global map would
 * have to choose one and corrupt the other, and the two columns genuinely do
 * disagree — CADCO's own sheet holds 'Stainless Steel' in Color on 10 rows
 * and 'Stainless' in Material on 1.
 *
 * Every entry below is a value CADCO have actually sent, corrected by hand in
 * a returned workbook, and then sent again unchanged in the next revision.
 * That is the test for belonging here: a correction that does not stay fixed
 * at source has to be a rule, or we re-apply it by hand every round. Add
 * entries only when a spelling actually appears in the data.
 *
 * @return array<string, array<string, string>>
 */
function cadco_import_value_aliases(): array
{
    return [
        'Country Of Origin' => [
            'italy'          => 'IT',
            'united states'  => 'US',
            'usa'            => 'US',
            'united kingdom' => 'UK',
            'germany'        => 'DE',
        ],

        // CADCO confirmed on 14 October 2026 that the finish is written
        // 'Stainless' in Color. 'Grey' is the British spelling of a value
        // whose other 9 occurrences are 'Gray'.
        'Color' => [
            'stainless steel'           => 'Stainless',
            'stainless/ metallic grey'  => 'Stainless/ Metallic Gray',
            'stainless / metallic grey' => 'Stainless/ Metallic Gray',
            'metallic grey'             => 'Metallic Gray',
            'grey'                      => 'Gray',
            'dark grey'                 => 'Dark Gray',
        ],

        // The substance, as against Color's finish. See the docblock above.
        'Material' => [
            'stainless' => 'Stainless Steel',
        ],
    ];
}

/**
 * Spellings standardised wherever they appear inside a cell's prose.
 *
 * cadco_import_value_aliases() can only match a whole cell, which is the
 * right unit for Color or Country Of Origin. A brand name is different: it
 * appears mid-sentence in Primary Description, as one bullet among twelve in
 * the specification column, as one tag among nine in Specialties, and as the
 * first word of a Type. The
 * workbook CADCO sent on 2 November spells it four ways — 50 'VariKwik', 16
 * 'Varikwik', 11 'Vari-Kwik' and 4 'VariKwiK' — and because Specialties and
 * Type are both website filters, two spellings mean two filter terms for one
 * brand.
 *
 * The normaliser's frequency pass cannot merge them: canonical_key() folds
 * case but not punctuation inside a word, so 'Vari-Kwik' and 'VariKwik' never
 * share a key, and where one spelling is the only one used in a column the
 * majority it wins is the wrong one.
 *
 * Scope is deliberately narrow. These are brand standards — a name whose
 * correct form its owner decides and we enforce — and NOT a general spell
 * checker. Product-name typos are left alone on purpose: they are content,
 * they belong in CADCO's master, and silently fixing them here would hide
 * that they are still there. Every replacement the normaliser makes is
 * recorded in its change list and reported, so nothing happens invisibly.
 *
 * Keyed by PCRE pattern; the value is the replacement. Patterns must be
 * anchored to word boundaries so they cannot eat a longer word.
 *
 * @return array<string, string>
 */
function cadco_import_text_standards(): array
{
    return [
        // Matches Varikwik, VariKwiK, Vari-Kwik and Vari Kwik, in any case.
        '/\bVari[\s-]?Kwik\b/iu' => 'VariKwik',
    ];
}

/**
 * Columns whose cell holds an address rather than prose.
 *
 * cadco_import_text_standards() must not touch these: a share token is
 * case-sensitive and opaque, and 'Website URL' is the left-hand side of the
 * legacy redirect map, so rewriting a character in it breaks the redirect
 * from the old site. Identity columns are listed for the same reason — a
 * Model # or a UPC is matched exactly, never read.
 *
 * @return list<string>
 */
function cadco_import_verbatim_columns(): array
{
    return array_values(array_unique(array_merge(
        cadco_import_multi_url_columns(),
        ['Warranty URL', 'Website URL', 'Model #', 'UPC#', 'Parent Product']
    )));
}

/**
 * The version of how the importer turns a row into a product.
 *
 * A product is skipped when its row is unchanged (design spec §6.1), which is
 * right until the importer itself changes how it writes a product — joining
 * a bullet split across two lines, say. Then every existing product keeps the
 * old output for ever, because its row never changes again. Each product
 * records the version it was written with; one written with an older version
 * is planned as an update, once, and Review says why.
 *
 * Bump this whenever write_product()'s output changes for an unchanged row.
 *   1  the original importer (recorded as 0: products predate the field)
 *   2  13 Nov 2026: continuation lines joined into their bullet
 */
function cadco_import_format_version(): int
{
    return 2;
}

/**
 * The URL slug for a model number.
 *
 * WordPress's own sanitize_title() drops characters it cannot put in a URL,
 * and two real model numbers differ only by such a character: 'VK-120' and
 * 'VK-120+' (the Plus model) both came out as 'vk-120', so WordPress quietly
 * gave the second one 'vk-120-2' — an address that names neither product and
 * changes with import order. '+' therefore becomes '-plus', and every other
 * separator ('CPG-10FC(120)', 'CTS-4(220)', a space, a slash) becomes a hyphen
 * instead of vanishing, so 'CPG-10FC(120)' reads 'cpg-10fc-120', not
 * 'cpg-10fc120'.
 *
 * Pure, so the rule is unit-tested; the result contains only [a-z0-9-] and
 * is what sanitize_title() would keep unchanged.
 */
function cadco_import_product_slug(string $model): string
{
    $slug = strtolower(trim($model));
    $slug = str_replace('+', '-plus-', $slug);
    $slug = (string) preg_replace('~[^a-z0-9]+~', '-', $slug);

    return trim($slug, '-');
}

/**
 * The Model #s a Parent Product cell names.
 *
 * An accessory fits more than one parent — a steam pan holder sold for four
 * sizes of warming table, a drip tray for six — so CADCO populate the column
 * with a list. In the 2 November workbook 13 of the 15 filled cells name more
 * than one model, up to six, and two of them are separated by line breaks
 * rather than commas because the cell was pasted from a document.
 *
 * Both separators are accepted, for the same reason CADCO_Import_Media::urls()
 * accepts both. Order is preserved and duplicates are dropped, so the related
 * products appear in the order CADCO listed them.
 *
 * @return list<string>
 */
function cadco_import_parent_models(string $cell): array
{
    $models = [];

    foreach (preg_split('/[,\n\r]+/', $cell) ?: [] as $part) {
        $part = trim((string) preg_replace('/\s+/u', ' ', $part));

        if ($part !== '' && !in_array($part, $models, true)) {
            $models[] = $part;
        }
    }

    return $models;
}

/**
 * Columns checked for the same value spelled several ways.
 *
 * 'Specialties' is multi-valued (one tag per line) and is handled line by line.
 */
function cadco_import_consistency_columns(): array
{
    return [
        'Specialties',
        'Color',
        'Material',
        'Certifications',
        'Country Of Origin',
        'Plug Type',
        'Lead Time',
        'Type',
    ];
}

/**
 * Columns that become WooCommerce product attributes.
 *
 * Chosen because each is genuinely categorical and worth filtering by. The
 * numeric columns are deliberately absent — Package Weight alone would create
 * 114 terms nobody would ever filter on. Values are the attribute slug, which
 * WooCommerce prefixes with 'pa_'.
 */
function cadco_import_attribute_columns(): array
{
    return [
        'Material'            => 'material',
        'Color'               => 'color',
        'Voltage'             => 'voltage',
        'Plug Type'           => 'plug-type',
        'Certifications'      => 'certifications',
        'Lead Time'           => 'lead-time',
        'Country Of Origin'   => 'country-of-origin',
        'Freight Class'       => 'freight-class',
        '(UPS/FedEx or LTL?)' => 'shipping-method',
        'Size'                => 'size',
        'Capacity'            => 'capacity',
    ];
}

/**
 * Attribute columns whose cell holds several comma-separated values.
 */
function cadco_import_multi_value_attributes(): array
{
    return ['Certifications'];
}

/**
 * Media columns whose cell may hold several links.
 *
 * A product often has more than one of a thing — two spec sheets, a manual
 * plus an installation guide, several product photographs — and the workbook
 * has one column for each kind. CADCO separate them with a comma or a line
 * break inside the cell, so both are accepted; see CADCO_Import_Media::urls().
 *
 * 'Warranty URL' and 'Website URL' are deliberately absent. They are single
 * addresses rather than collections, and 'Website URL' in particular is the
 * left-hand side of the legacy redirect map — a cell holding two of them
 * would make the old address ambiguous.
 */
function cadco_import_multi_url_columns(): array
{
    return [
        'Images URL',
        'Video URL',
        'Spec Sheet URL',
        'Manual URL',
    ];
}

/**
 * Columns whose cell hyperlink is part of the cell's value.
 *
 * The reader appends each cell's hyperlink to its text in these columns only
 * (CADCO_Import_Reader::with_hyperlink()). Everywhere else a hyperlink is
 * formatting: 'Website URL' in particular holds the address as its text, and
 * appending a second copy would make it two addresses.
 */
function cadco_import_hyperlink_columns(): array
{
    return cadco_import_multi_url_columns();
}

/**
 * What each media column contributes to a product.
 *
 * 'image' columns become the product's featured image and gallery; every
 * other role becomes a resource in the resource library, tagged to the
 * products that cite it, under the resource_media term whose slug is the
 * role.
 */
function cadco_import_media_roles(): array
{
    return [
        'Images URL'     => 'image',
        'Spec Sheet URL' => 'spec-sheet',
        'Manual URL'     => 'manual',
        'Video URL'      => 'video',
    ];
}

/**
 * The resource_media terms the importer files resources under, by slug.
 *
 * Matched by slug so a term an editor has renamed keeps its new name.
 */
function cadco_import_resource_media_terms(): array
{
    return [
        'spec-sheet' => 'Spec Sheet',
        'manual'     => 'Manual',
        'video'      => 'Video',
        // The MEDIA RESOURCES tab's section headings.
        'catalog'    => 'Catalog',
        'brochure'   => 'Brochure',
        'media-kit'  => 'Media Kit',
    ];
}

/**
 * The tab listing the Resource Center's featured media, in the order the
 * library shows them first. Not a product sheet: the Reader reads it apart.
 */
function cadco_import_library_sheet(): string
{
    return 'MEDIA RESOURCES';
}

/**
 * The resource_media slug a MEDIA RESOURCES section heading files its items
 * under: "Catalog" -> catalog, "Brochure" -> brochure, "Cadco Media Kit" ->
 * media-kit. The brand prefix and a plural "s" are dropped so a heading
 * written either way lands in the same filter.
 */
function cadco_import_library_media(string $heading): string
{
    $name = trim((string) preg_replace('~^cadco\s+~i', '', trim($heading)));
    $name = (string) preg_replace('~s$~i', '', $name);

    // A plain slug, without WordPress: this file is loaded by unit tests.
    return trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower($name)), '-');
}

/**
 * A Sort Order cell as a number the catalogue can sort on, or null when the
 * cell is empty or not in CADCO's form.
 *
 * CADCO writes a group letter and a position: "A1", "B7", "E24". The letter
 * is the sub-category group in the sidebar's order (A Bakerlux Classic, B
 * Bakerlux Pro ...) and the number the place within it, so "B7" ranks as
 * 2007: every A before every B, and B7 before B10. A bare number is a
 * position with no group.
 */
function cadco_import_sort_rank(string $cell): ?int
{
    $cell = strtoupper(trim($cell));

    if ($cell === '') {
        return null;
    }

    if (preg_match('~^(\d{1,4})$~', $cell, $m) === 1) {
        return (int) $m[1];
    }

    if (preg_match('~^([A-Z])\s*-?\s*(\d{1,3})$~', $cell, $m) === 1) {
        return (ord($m[1]) - 64) * 1000 + (int) $m[2];
    }

    return null;
}

/**
 * Columns stored as post meta, keyed by the suffix after '_cadco_'.
 */
function cadco_import_meta_columns(): array
{
    return [
        'Wattage'                        => 'wattage',
        'Amps'                           => 'amps',
        'Package Height'                 => 'package_height',
        'Package Width'                  => 'package_width',
        'Package Length'                 => 'package_length',
        'Package Weight'                 => 'package_weight',
        'Affected by Prop 65 Yes or No'  => 'prop65_affected',
        'Prop 65 Warning'                => 'prop65_warning',
        'Footnote'                       => 'footnote',
        'Description Disclaimer'         => 'disclaimer',
        'Warranty Information'           => 'warranty_info',
        'Warranty URL'                   => 'warranty_url',
        'Second Category'                => 'second_category',
        'Website URL'                    => 'legacy_url',
        'Images URL'                     => 'image_url',
        'Video URL'                      => 'video_url',
        'Spec Sheet URL'                 => 'spec_sheet_url',
        'Manual URL'                     => 'manual_url',
        'Cubic Feet'                     => 'cubic_feet',
        'Approvals'                      => 'approvals',
        'Notes'                          => 'notes',
        'Parent Product'                 => 'parent_model',
    ];
}

/**
 * The meta key suffix the importer stores each product's comparable payload
 * under — the snapshot Task 15's per-field diff compares the next run
 * against. Declared here, next to the rest of the column/key rules, so the
 * applier that writes it and the repository that reads it back can never
 * disagree on the key.
 *
 * Not a workbook column, so it carries no entry in cadco_import_meta_columns().
 * It is machine bookkeeping rather than product data — CADCO_Product_Meta_Box's
 * groups() is an explicit allow-list of what the CADCO Specifications panel
 * shows, so a suffix simply absent from every group there, this one included,
 * cannot appear on the panel and swamp it.
 */
function cadco_import_snapshot_meta_key(): string
{
    return 'import_snapshot';
}

/**
 * Columns read straight into native WooCommerce fields.
 */
function cadco_import_native_columns(): array
{
    return [
        'Model #'                                 => 'sku',
        // WooCommerce's own GTIN/UPC/EAN/ISBN field, added in 9.1. Using it
        // rather than a custom meta key buys uniqueness enforcement, the
        // native Inventory-tab UI, and gtin in the structured data.
        'UPC#'                                    => 'global_unique_id',
        'Product Name'                            => 'title',
        'Primary Description'                     => 'excerpt',
        'Supplier Specifications - Bullet Points' => 'content_primary',
        'Secondary Description (Optional)'        => 'content_secondary',
        'Height'                                  => 'height',
        'Width'                                   => 'width',
        'Depth'                                   => 'length',
        'Weight'                                  => 'weight',
        'Brand Name'                              => 'brand',
        'Type'                                    => 'category',
        // CADCO's position within the category, e.g. "B7": see cadco_import_sort_rank().
        'Sort Order'                              => 'menu_order',
        'Specialties'                             => 'tags',
    ];
}

/**
 * Columns deliberately not imported.
 *
 * The eight unit-of-measure columns hold only 'Inches' or 'Pounds' across all
 * 238 rows — they are labels, not data, and WooCommerce's global unit setting
 * already covers the native dimension fields. 'Primary Category' holds two
 * values across four sheets and contradicts the sheet it appears on. 'Other'
 * is empty on every row. 'Diagram URL' was dropped by CADCO in the 12 Nov
 * workbook as not used; it stays listed so an older workbook that still has
 * it imports without it.
 */
function cadco_import_ignored_columns(): array
{
    return [
        'Height Unit of Measure',
        'Width Unit of Measure',
        'Depth Unit of Measure',
        'Weight Unit of Measure',
        'Package Height Unit Of Measure',
        'Package Width Unit Of Measure',
        'Package Length Unit Of Measure',
        'Package Weight Unit Of Measure',
        'Primary Category',
        'Other',
        'Diagram URL',
    ];
}
