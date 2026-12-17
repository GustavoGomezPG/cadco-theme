<?php

/**
 * The importer on the command line.
 *
 *   wp cadco-import check [<workbook.xlsx|link>]
 *   wp cadco-import run   [<workbook.xlsx|link>] [--approve-renames=<upcs|all>] [--refresh-media] [--skip-media] [--yes]
 *   wp cadco-import media [<workbook.xlsx|link>] [--refresh]
 *
 * The workbook is a file, its sharing link, or omitted: then the link last
 * used (here or on the import screen) is downloaded again.
 *
 * The same pipeline as Products > Import, unit for unit: read, normalise,
 * validate, plan, apply, media. Nothing here decides anything the admin
 * screen does not — it exists so an import can be run where a browser cannot
 * wait (a large first media download, a server shell, a test suite), and so a
 * run is scriptable end to end.
 *
 * A run is archived exactly like one started from the screen, so it appears
 * in the History tab and can be restored from there.
 */

declare(strict_types=1);

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

final class CADCO_Import_CLI
{
    /** @var array<string, string> downloaded temp path => the workbook's own file name */
    private array $downloaded = [];

    /**
     * Check a workbook: validation, the plan, and what the media stage would
     * do. Writes nothing.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : Path to the product workbook (.xlsx), or its sharing link. Omit it to
     * download the workbook from the link last used.
     *
     * [--notices]
     * : List every media notice, not just the counts.
     *
     * ## EXAMPLES
     *
     *     wp cadco-import check "Product Index Spreadsheet.xlsx"
     *     wp cadco-import check "https://cadcoltd232.sharepoint.com/:x:/s/..."
     *     wp cadco-import check
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function check(array $args, array $assoc): void
    {
        $result = $this->pipeline($args[0] ?? '');

        if (!$result['report']->passed()) {
            $this->print_issues($result['report']);
            WP_CLI::error(sprintf('The workbook has %d issue(s). Nothing can be imported until they are fixed.', $result['report']->count()));
        }

        $this->print_plan($result['plan']);
        $this->print_held($result['report']);

        $media = CADCO_Import_Media_Plan::build($result['rows'])->holding(array_column($result['held'], 'Model #'));
        $this->print_media($media, CADCO_Import_Media_Applier::preview($media), isset($assoc['notices']));

        WP_CLI::success('The workbook is valid. Nothing was written.');
    }

    /**
     * Import a workbook: products, then media.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : Path to the product workbook (.xlsx), or its sharing link. Omit it to
     * download the workbook from the link last used.
     *
     * [--approve-renames=<upcs>]
     * : Comma-separated UPCs of the renames to apply, or "all". Renames are
     * never applied without approval.
     *
     * [--refresh-media]
     * : Download every file again and pick up any CADCO replaced behind the
     * same link.
     *
     * [--skip-media]
     * : Products only.
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function run(array $args, array $assoc): void
    {
        $path   = $this->workbook($args[0] ?? '');
        $result = $this->pipeline($path);

        if (!$result['report']->passed() || $result['plan'] === null) {
            $this->print_issues($result['report']);
            WP_CLI::error(sprintf('The workbook has %d issue(s). Nothing was written.', $result['report']->count()));
        }

        $plan = $result['plan'];
        $this->approve($plan, (string) ($assoc['approve-renames'] ?? ''));
        $this->print_plan($plan);
        $this->print_held($result['report']);

        $skip_media = isset($assoc['skip-media']) || !CADCO_Import_Applier::media_enabled();
        $media      = CADCO_Import_Media_Plan::build($result['rows'])->holding(array_column($result['held'], 'Model #'));

        if (!$skip_media) {
            $this->print_media($media, CADCO_Import_Media_Applier::preview($media), false);
        }

        WP_CLI::confirm('Apply this import?', $assoc);

        $archive = $this->archive($path, $result);

        CADCO_Import_Applier::prepare_terms($result['rows']);

        $queue = $skip_media
            ? CADCO_Import_Applier::build_queue($plan)
            : CADCO_Import_Applier::build_run_queue($plan, $result['rows'], isset($assoc['refresh-media']), false, $result['library']);

        $failures = $this->apply($queue);

        foreach (CADCO_Import_Applier::finalise() as $removed) {
            WP_CLI::log('Removed unused term: ' . $removed);
        }

        CADCO_Import_Archive::mark_applied($archive['dir']);
        WP_CLI::log('Archived as run ' . $archive['run_id']);

        $this->finish($failures);
    }

    /**
     * Run only the media stage for a workbook the catalogue already matches —
     * to retry downloads that failed, or to refresh files.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : Path to the product workbook (.xlsx), or its sharing link. Omit it to
     * download the workbook from the link last used.
     *
     * [--refresh]
     * : Download every file again and pick up any CADCO replaced behind the
     * same link.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function media(array $args, array $assoc): void
    {
        $result = $this->pipeline($args[0] ?? '');

        if (!$result['report']->passed()) {
            $this->print_issues($result['report']);
            WP_CLI::error('The workbook does not validate.');
        }

        $this->print_held($result['report']);

        $media = CADCO_Import_Media_Plan::build($result['rows'])->holding(array_column($result['held'], 'Model #'));
        $this->print_media($media, CADCO_Import_Media_Applier::preview($media), false);

        // The MEDIA RESOURCES list is media too: its downloads are retried here.
        $this->finish($this->apply(array_merge(
            CADCO_Import_Media_Applier::queue($media, isset($assoc['refresh'])),
            CADCO_Import_Media_Applier::library_queue($result['library'], $media->tenant(), isset($assoc['refresh']))
        )));
    }

    /**
     * @return array{report:CADCO_Import_Report,plan:?CADCO_Import_Plan,rows:array,held:array,changes:array}
     */
    private function pipeline(string $path): array
    {
        $path       = $this->workbook($path);
        $read       = CADCO_Import_Reader::read($path);
        $normalised = CADCO_Import_Normaliser::normalise($read['rows']);
        $report     = CADCO_Import_Validator::validate($normalised['rows'], $read['errors']);
        $split      = CADCO_Import_Validator::hold_incomplete($normalised['rows'], $report);

        return [
            'report'  => $report,
            'plan'    => $report->passed()
                ? CADCO_Import_Planner::plan($split['rows'], CADCO_Import_Repository::current_products(), [], $split['held'])
                : null,
            'rows'    => $split['rows'],
            'held'    => $split['held'],
            'changes' => $normalised['changes'],
            'library' => $read['library'] ?? [],
        ];
    }

    private function workbook(string $path): string
    {
        // A link, or nothing: download the workbook. The link is remembered
        // so the next run (or the import screen) can use it again.
        if ($path === '' || preg_match('~^https?://~i', $path) === 1) {
            $link = $path !== '' ? $path : CADCO_Import_Workbook_Link::saved();

            if ($link === '') {
                WP_CLI::error('Pass the workbook file or its sharing link. No link has been used before, so there is none to reuse.');
            }

            WP_CLI::log('Downloading the workbook from ' . $link);
            $got = CADCO_Import_Workbook_Link::download($link);

            if (!$got['ok']) {
                WP_CLI::error($got['error']);
            }

            CADCO_Import_Workbook_Link::remember($link);

            // Named .xlsx so the checks below and the run archive treat it
            // as any other workbook; removed when the command ends.
            $path = $got['path'] . '.xlsx';
            rename($got['path'], $path);
            register_shutdown_function(static fn () => CADCO_Import_Fetcher::discard($path));
            $this->downloaded[(string) realpath($path)] = $got['name'];
            WP_CLI::log(sprintf('Downloaded %s (%s).', $got['name'], size_format($got['size'])));
        }

        if ($path === '' || !is_readable($path)) {
            WP_CLI::error('Pass the path of a readable workbook.');
        }

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
            WP_CLI::error('The workbook must be an .xlsx file.');
        }

        return (string) realpath($path);
    }

    private function approve(CADCO_Import_Plan $plan, string $approved): void
    {
        $wanted = array_filter(array_map('trim', explode(',', $approved)));

        foreach ($plan->renames() as $i => $rename) {
            if ($approved === 'all' || in_array((string) $rename['upc'], $wanted, true)) {
                $plan->approve_rename((int) $i);
            } else {
                WP_CLI::warning(sprintf(
                    'Rename %s -> %s (UPC %s) is not approved and will not be applied. Pass --approve-renames=%s to apply it.',
                    $rename['old_sku'],
                    $rename['new_sku'],
                    $rename['upc'],
                    $rename['upc']
                ));
            }
        }
    }

    /**
     * @param array{report:CADCO_Import_Report,plan:?CADCO_Import_Plan,rows:array,changes:array} $result
     * @return array{run_id:string, dir:string}
     */
    private function archive(string $path, array $result): array
    {
        $archive = CADCO_Import_Archive::create(get_current_user_id());

        copy($path, $archive['dir'] . '/workbook.xlsx');
        CADCO_Import_Archive::write_run($archive, $result, $this->downloaded[(string) realpath($path)] ?? basename($path));
        CADCO_Import_Archive::prune(20);

        return $archive;
    }

    /**
     * @param list<array<string, mixed>> $queue
     * @return array{products:list<string>,media:list<string>}
     */
    private function apply(array $queue): array
    {
        $failures = ['products' => [], 'media' => []];
        $total    = count($queue);
        $offset   = 0;

        while ($offset < $total) {
            $batch = CADCO_Import_Applier::apply_jobs($queue, $offset, 25);

            foreach ($batch['log'] as $line) {
                if (str_starts_with($line, 'FAILED')) {
                    $failures['products'][] = $line;
                    WP_CLI::warning($line);
                } elseif (str_starts_with($line, 'MEDIA FAILED')) {
                    $failures['media'][] = $line;
                    WP_CLI::warning($line);
                } else {
                    WP_CLI::log($line);
                }
            }

            // Product and media caches are per request on the web; here the
            // whole run is one process, so the object cache would otherwise
            // grow with every product written.
            if (function_exists('wp_cache_flush_runtime')) {
                wp_cache_flush_runtime();
            }

            $offset = $batch['done'];
            WP_CLI::log(sprintf('— %d / %d', $offset, $total));
        }

        return $failures;
    }

    /**
     * @param array{products:list<string>,media:list<string>} $failures
     */
    private function finish(array $failures): void
    {
        if ($failures['products'] !== []) {
            WP_CLI::error(sprintf('%d product(s) failed to import. See the lines above.', count($failures['products'])));
        }

        if ($failures['media'] !== []) {
            WP_CLI::warning(sprintf('%d media item(s) could not be imported. The products are in; run "wp cadco-import media" once the links are fixed.', count($failures['media'])));
        }

        WP_CLI::success('Import complete.');
    }

    private function print_issues(CADCO_Import_Report $report): void
    {
        foreach (array_slice($report->all(), 0, 50) as $issue) {
            WP_CLI::log(sprintf('[%s] %s row %s, %s: %s %s', $issue->tier, $issue->sheet, $issue->row ?? '-', $issue->column, $issue->message, $issue->fix));
        }

        if ($report->count() > 50) {
            WP_CLI::log(sprintf('... and %d more.', $report->count() - 50));
        }
    }

    /**
     * Rows set aside as incomplete: named, with what is missing, so the
     * sheet can still be fixed at source. Nothing is written for them.
     */
    private function print_held(CADCO_Import_Report $report): void
    {
        $rows = [];

        foreach ($report->held() as $issue) {
            $rows[$issue->sheet . ' row ' . ($issue->row ?? '-')][] = $issue->column;
        }

        if ($rows === []) {
            return;
        }

        WP_CLI::warning(sprintf('%d row(s) held back as incomplete and not imported (a product already on the site is left as it is):', count($rows)));

        foreach ($rows as $where => $columns) {
            WP_CLI::log(sprintf('  %s: %s blank', $where, implode(', ', array_unique($columns))));
        }
    }

    private function print_plan(?CADCO_Import_Plan $plan): void
    {
        if ($plan === null) {
            return;
        }

        $c = $plan->counts();
        WP_CLI::log(sprintf(
            'Products: %d to create, %d to update, %d to rename, %d to trash, %d to restore, %d unchanged, %d held back.',
            $c['create'],
            $c['update'],
            $c['rename'],
            $c['trash'],
            $c['untrash'],
            $c['skip'],
            $c['held']
        ));
    }

    /**
     * @param array{downloads:int,images:int,resources_new:int,resources_changed:int,resources_removed:int} $preview
     */
    private function print_media(CADCO_Import_Media_Plan $media, array $preview, bool $list): void
    {
        $c = $media->counts();

        WP_CLI::log(sprintf(
            'Media: %d files cited (%d to download), %d videos, %d resources (%d new, %d changed, %d to remove), product images changing on %d existing products.',
            $c['files'],
            $preview['downloads'],
            $c['videos'],
            $c['resources'],
            $preview['resources_new'],
            $preview['resources_changed'],
            $preview['resources_removed'],
            $preview['images']
        ));

        if ($c['notices'] === 0) {
            return;
        }

        WP_CLI::log(sprintf('%d media link(s) cannot be used and are skipped (they do not block the import).', $c['notices']));

        if ($list) {
            foreach ($media->notices() as $notice) {
                WP_CLI::log(sprintf('  %s row %s, %s: %s', $notice->sheet, $notice->row ?? '-', $notice->column, $notice->message));
            }
        }
    }
}

WP_CLI::add_command('cadco-import', CADCO_Import_CLI::class);
