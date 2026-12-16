<?php
/**
 * The product workbook, taken from a link instead of an upload.
 *
 * CADCO keeps the master workbook on SharePoint and updates it in place, so
 * the sharing link stays the same between rounds. The link is remembered
 * once given: the import screen offers it again, and `wp cadco-import`
 * uses it when no file is named. The download goes through the same
 * resolver and fetcher as the media stage (SharePoint sharing links open
 * first for their guest-access cookie, Dropbox gets dl=1), and only a real
 * .xlsx is accepted: a sign-in page or a viewer page is refused with the
 * reason.
 *
 * Plain functions of WordPress, no screen code, so the admin screen and
 * the command line share it.
 */

declare(strict_types=1);

final class CADCO_Import_Workbook_Link
{
    public const OPTION = 'cadco_import_workbook_link';

    /** The last link a workbook was taken from, or ''. */
    public static function saved(): string
    {
        return (string) get_option(self::OPTION, '');
    }

    public static function remember(string $link): void
    {
        update_option(self::OPTION, esc_url_raw(trim($link)), false);
    }

    /**
     * Download the workbook behind $link to a temporary file.
     *
     * The caller owns the file: move it where it belongs, or remove it with
     * CADCO_Import_Fetcher::discard().
     *
     * @return array{ok: bool, path: string, name: string, size: int, error: string}
     */
    public static function download(string $link): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'path' => '', 'name' => '', 'size' => 0, 'error' => $error];
        $link = trim($link);

        if (preg_match('~^https?://~i', $link) !== 1 || !wp_http_validate_url($link)) {
            return $fail(__('That is not a web link. Paste the workbook\'s sharing link (it starts with https://).', 'cadco-theme'));
        }

        $resolved = CADCO_Import_Media::resolve($link);

        switch ($resolved['problem']) {
            case CADCO_Import_Media::PROBLEM_FOLDER:
                return $fail(__('That link is to a folder. Share the workbook file itself.', 'cadco-theme'));
            case CADCO_Import_Media::PROBLEM_SHAREPOINT_PATH:
                return $fail(__('That SharePoint link only opens for people signed in to CADCO\'s SharePoint. Use Share > Copy link with "Anyone with the link can view".', 'cadco-theme'));
        }

        $fetch = $resolved['fetch'] !== '' ? $resolved['fetch'] : $link;
        $got   = CADCO_Import_Fetcher::fetch($fetch, $resolved['key'] !== '' ? $resolved['key'] : $link, $resolved['url'] !== '' ? $resolved['url'] : $link, 2, 'xlsx');

        if (!$got['ok']) {
            return $fail(sprintf(
                /* translators: %s: why the download was refused */
                __('The workbook could not be downloaded from that link: %s', 'cadco-theme'),
                $got['error']
            ));
        }

        return ['ok' => true, 'path' => $got['path'], 'name' => $got['name'], 'size' => $got['size'], 'error' => ''];
    }
}
