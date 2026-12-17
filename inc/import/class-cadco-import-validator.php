<?php

/**
 * Decides whether the workbook may be imported at all.
 *
 * Tier A and B block the whole workbook. That is a deliberate choice by the
 * site owner: the catalogue is only as trustworthy as the sheet behind it, so
 * the sheet is cleaned at source rather than patched on the way in. Tier C
 * (a blank cell) is local to its row, so the row is held back instead and the
 * rest imports -- see hold_incomplete(). It is still reported, so the sheet
 * still gets fixed.
 *
 * The consequence is that this class produces the run's entire output most of
 * the time. Every issue therefore carries a location and a concrete fix — a
 * report saying "12 problems" without saying where would be worthless.
 */

declare(strict_types=1);

final class CADCO_Import_Validator
{
    /**
     * @param list<array<string, mixed>> $rows normalised rows
     * @param list<array<string, mixed>> $structural_errors from the Reader
     */
    public static function validate(array $rows, array $structural_errors = []): CADCO_Import_Report
    {
        $report = new CADCO_Import_Report();

        foreach ($structural_errors as $error) {
            $report->add(new CADCO_Import_Issue(
                (string) ($error['tier'] ?? 'A'),
                (string) ($error['sheet'] ?? ''),
                isset($error['row']) ? (int) $error['row'] : null,
                (string) ($error['column'] ?? ''),
                '',
                (string) ($error['message'] ?? ''),
                'Correct the workbook structure and re-upload.'
            ));
        }

        self::tier_a($rows, $report);
        self::tier_b($rows, $report);
        self::tier_c($rows, $report);

        return $report;
    }

    /**
     * Identity. Without a unique, well-formed key per product the planner
     * cannot tell an update from a new product.
     */
    /**
     * Set aside the rows whose only problems are blank cells, so the rest of
     * the workbook can import.
     *
     * Only Tier C: a blank is local to its row, so holding the row back
     * leaves every other row exactly as trustworthy as before. Tier A and B
     * problems (duplicate identifiers, one value spelt two ways) are about
     * the sheet as a whole and still block it -- and while they do, nothing
     * is held, so the report still lists every problem together.
     *
     * A held row is not imported at all: not created, and not updated. The
     * planner is told about it separately so a product it already describes
     * is not mistaken for one that left the sheet and trashed.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rows:list<array<string, mixed>>,held:list<array<string, mixed>>}
     */
    public static function hold_incomplete(array $rows, CADCO_Import_Report $report): array
    {
        $by_tier = $report->by_tier();

        if (isset($by_tier['A']) || isset($by_tier['B']) || !isset($by_tier['C'])) {
            return ['rows' => $rows, 'held' => []];
        }

        $at = static fn (string $sheet, ?int $row): string => $sheet . "\0" . (string) $row;

        $incomplete = [];

        foreach ($by_tier['C'] as $issue) {
            // An issue with no row cannot be settled by setting a row aside.
            if ($issue->row === null) {
                return ['rows' => $rows, 'held' => []];
            }

            $incomplete[$at($issue->sheet, $issue->row)] = true;
        }

        $keep = [];
        $held = [];

        foreach ($rows as $row) {
            if (isset($incomplete[$at(self::sheet($row), self::row_no($row))])) {
                $held[] = $row;
            } else {
                $keep[] = $row;
            }
        }

        $report->hold($by_tier['C']);

        return ['rows' => $keep, 'held' => $held];
    }

    private static function tier_a(array $rows, CADCO_Import_Report $report): void
    {
        $models = [];
        $upcs   = [];

        foreach ($rows as $row) {
            $model = self::get($row, 'Model #');
            $upc   = self::get($row, 'UPC#');

            if ($model !== '') {
                $models[$model][] = $row;
            }

            if ($upc !== '') {
                $upcs[$upc][] = $row;
            }

            if ($upc !== '' && preg_match(cadco_import_upc_pattern(), $upc) !== 1) {
                $report->add(new CADCO_Import_Issue(
                    'A',
                    self::sheet($row),
                    self::row_no($row),
                    'UPC#',
                    $upc,
                    'The UPC is not in the canonical format.',
                    'Rewrite it as NNNNNN-NNNNN-N, for example 654796-52113-5.'
                ));
            }

            // Model # is the primary key: it becomes the SKU, the slug, and
            // the identity the planner matches products by. Silently
            // altering it (the way a stray character gets stripped from a
            // product name) would re-key a product without anyone noticing,
            // so a bad value blocks instead. The character set is generous
            // — every one of the 238 real model numbers across both
            // workbooks uses only letters, digits, spaces and ()+-  — with
            // enough headroom that a legitimate new model number should
            // never trip it.
            if ($model !== '' && preg_match('/^[A-Za-z0-9 .()+\-\/]+$/', $model) !== 1) {
                $report->add(new CADCO_Import_Issue(
                    'A',
                    self::sheet($row),
                    self::row_no($row),
                    'Model #',
                    $model,
                    'Model # contains characters outside the safe set.',
                    'Use only letters, numbers, spaces, and . ( ) + - /'
                ));
            }
        }

        foreach ($models as $model => $matching) {
            if (count($matching) > 1) {
                $report->add(new CADCO_Import_Issue(
                    'A',
                    self::sheet($matching[0]),
                    self::row_no($matching[0]),
                    'Model #',
                    (string) $model,
                    sprintf('Model # appears %d times (%s).', count($matching), self::locations($matching)),
                    'List each product once. Use a comma-separated Type for several sub-categories instead of repeating the row.'
                ));
            }
        }

        foreach ($upcs as $upc => $matching) {
            $distinct = array_unique(array_map(
                static fn (array $r): string => self::get($r, 'Model #'),
                $matching
            ));

            if (count($distinct) > 1) {
                $report->add(new CADCO_Import_Issue(
                    'A',
                    self::sheet($matching[0]),
                    self::row_no($matching[0]),
                    'UPC#',
                    (string) $upc,
                    sprintf('UPC is shared by different products: %s.', implode(', ', $distinct)),
                    'Give each product its own UPC. The UPC is what lets a renamed product keep its page.'
                ));
            }
        }

        // Every Model # a Parent Product cell names must exist in this
        // workbook. The cell holds a list, not a single model — an accessory
        // fits several parents — so each entry is checked on its own and the
        // issue names only the ones that are actually missing. Reporting the
        // raw cell instead would put four correct models in front of CADCO
        // alongside the one typo and leave them to find it.
        foreach ($rows as $row) {
            $parent = self::get($row, 'Parent Product');

            if ($parent === '') {
                continue;
            }

            $missing = array_values(array_filter(
                cadco_import_parent_models($parent),
                static fn (string $model): bool => !isset($models[$model])
            ));

            if ($missing === []) {
                continue;
            }

            $report->add(new CADCO_Import_Issue(
                'A',
                self::sheet($row),
                self::row_no($row),
                'Parent Product',
                implode(', ', $missing),
                sprintf(
                    'Parent Product names %s that %s not in the workbook: %s.',
                    count($missing) === 1 ? 'a Model #' : 'Model #s',
                    count($missing) === 1 ? 'is' : 'are',
                    implode(', ', $missing)
                ),
                'Correct the model number, or remove it from the cell.'
            ));
        }
    }

    /**
     * Consistency. One real-world value written several ways becomes several
     * entries on the website.
     */
    private static function tier_b(array $rows, CADCO_Import_Report $report): void
    {
        $multi_value = cadco_import_multi_value_attributes();

        foreach (cadco_import_consistency_columns() as $column) {
            $spellings = [];

            foreach ($rows as $row) {
                foreach (self::column_values($row, $column, $multi_value) as $value) {
                    $spellings[$value] ??= $row;
                }
            }

            // array_keys() coerces a canonical-integer spelling (e.g. a bare
            // '2024') to int; strval() puts it back so every downstream
            // string operation gets a string, not an int under strict_types.
            $distinct = array_map('strval', array_keys($spellings));

            foreach (self::variant_groups($distinct) as $group) {
                $first = (array) $spellings[$group[0]];

                $report->add(new CADCO_Import_Issue(
                    'B',
                    self::sheet($first),
                    self::row_no($first),
                    $column,
                    implode(' | ', $group),
                    sprintf('The same value appears to be spelled %d different ways.', count($group)),
                    sprintf('Pick one spelling and use it everywhere, e.g. "%s".', $group[0])
                ));
            }
        }
    }

    /**
     * The distinct values one cell contributes to a Tier B column.
     *
     * 'Specialties' is one tag per line, split with the normaliser's own
     * bullet rules. Columns declared in cadco_import_multi_value_attributes()
     * (currently just 'Certifications') hold several comma- or
     * semicolon-separated values in one cell — the applier splits them into
     * separate attribute terms, so a variant hiding inside one of those
     * parts is exactly the kind of thing this tier exists to catch, and
     * comparing the cell whole would miss it whenever a sibling value
     * differs. Every other column is a single whole-cell value.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $multi_value cadco_import_multi_value_attributes()
     * @return list<string>
     */
    private static function column_values(array $row, string $column, array $multi_value): array
    {
        if ($column === 'Specialties') {
            return CADCO_Import_Normaliser::bullets(self::get($row, $column));
        }

        $raw = self::get($row, $column);

        if ($raw === '') {
            return [];
        }

        if (!in_array($column, $multi_value, true)) {
            return [$raw];
        }

        $parts = [];

        foreach (preg_split('/[,;]/', $raw) as $part) {
            $part = trim((string) preg_replace('/\s+/u', ' ', $part));

            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /**
     * Group spellings that look like the same value written differently.
     *
     * This deliberately uses a looser test than the normaliser's canonical
     * key. The normaliser has already merged everything sharing that key, so
     * grouping by it here would never match anything — the interesting cases
     * are precisely the ones it could not merge safely.
     *
     * Two rules, both needed:
     *
     *   1. Same letters and digits, different punctuation or spacing.
     *      'MET (=UL & CSA)' and 'MET (= UL & CSA)'.
     *
     *   2. Within a ONE-character edit of each other, provided their digits
     *      are identical. That catches 'Healthcare facilties' against
     *      'Healthcare Facilities', the plural in 'Steam Tables/Chafer
     *      Supplies', and 'Grey' against 'Gray'.
     *
     * Both thresholds were tuned against the real workbook and are tighter
     * than they look like they should be. A distance of 2 merges
     * 'MET (=UL & CSA)' with 'ETL (=UL & CSA)' — two different certification
     * bodies — because deleting one letter and inserting another gets from
     * 'metulcsa' to 'etlulcsa'. The digits rule is what stops 'NEMA 5-15P'
     * matching 'NEMA 6-15P'. A report that cries wolf is a report CADCO stops
     * reading, so false positives cost more here than misses.
     *
     * A value only ever joins the first group that claims it, so a chain
     * A~B, B~C, A≁C reports [A, B] and leaves C for the next run rather than
     * merging all three into one group. That is acceptable under the
     * all-or-nothing policy — any single issue blocks the import, so C
     * surfaces the moment CADCO fixes A and B and re-uploads — but it does
     * mean a report can under-count on a single pass.
     *
     * @param list<string> $values distinct spellings
     * @return list<list<string>>
     */
    private static function variant_groups(array $values): array
    {
        $groups = [];
        $taken  = [];

        foreach ($values as $i => $a) {
            if (isset($taken[$a])) {
                continue;
            }

            $group = [$a];

            foreach (array_slice($values, $i + 1) as $b) {
                if (isset($taken[$b]) || !self::looks_like_variant($a, $b)) {
                    continue;
                }

                $group[]    = $b;
                $taken[$b]  = true;
            }

            if (count($group) > 1) {
                $taken[$a] = true;
                $groups[]  = $group;
            }
        }

        return $groups;
    }

    private static function looks_like_variant(string $a, string $b): bool
    {
        $ka = self::fuzzy_key($a);
        $kb = self::fuzzy_key($b);

        if ($ka === '' || $kb === '') {
            // A punctuation-only value (e.g. '--') reduces to an empty
            // fuzzy key. An empty key never counts as a match, including
            // against another empty key — '--' and '-' are not variants of
            // the same value, they are both simply not text.
            return false;
        }

        if ($ka === $kb) {
            return true;
        }

        if (self::digits($a) !== self::digits($b)) {
            return false;
        }

        return min(strlen($ka), strlen($kb)) > 3 && levenshtein($ka, $kb) <= 1;
    }

    /**
     * Letters and digits only, lowercased.
     */
    private static function fuzzy_key(string $value): string
    {
        return strtolower((string) preg_replace('/[^\p{L}\p{N}]/u', '', $value));
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /**
     * Completeness. A blank cell cannot be told apart from "not filled in
     * yet", so a field that does not apply must say n/a out loud.
     */
    private static function tier_c(array $rows, CADCO_Import_Report $report): void
    {
        $required = cadco_import_required_fields();
        $na       = cadco_import_na_fields();

        foreach ($rows as $row) {
            foreach ($required as $column) {
                $value = self::get($row, $column);

                // A required field cannot opt out with 'n/a' — that is what
                // makes it required rather than na-acceptable. Checked
                // case-insensitively because the workbook is hand-typed.
                if ($value === '' || strcasecmp($value, 'n/a') === 0) {
                    $report->add(new CADCO_Import_Issue(
                        'C',
                        self::sheet($row),
                        self::row_no($row),
                        $column,
                        '',
                        sprintf('%s is required and is blank.', $column),
                        'Supply the real value. This field cannot be n/a.'
                    ));
                }
            }

            foreach ($na as $column) {
                // Only complain about a column the sheet actually carries.
                if (array_key_exists($column, $row) && self::get($row, $column) === '') {
                    $report->add(new CADCO_Import_Issue(
                        'C',
                        self::sheet($row),
                        self::row_no($row),
                        $column,
                        '',
                        sprintf('%s is blank.', $column),
                        'Write the value, or n/a if it genuinely does not apply to this product.'
                    ));
                }
            }
        }
    }

    private static function get(array $row, string $column): string
    {
        return trim((string) ($row[$column] ?? ''));
    }

    private static function sheet(array $row): string
    {
        return (string) ($row['__sheet'] ?? '');
    }

    private static function row_no(array $row): ?int
    {
        return isset($row['__row']) ? (int) $row['__row'] : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function locations(array $rows): string
    {
        return implode(', ', array_map(
            static fn (array $r): string => sprintf('%s row %d', self::sheet($r), (int) self::row_no($r)),
            $rows
        ));
    }
}
