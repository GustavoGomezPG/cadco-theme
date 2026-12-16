<?php

/**
 * The card image: every product photo re-framed for the product card.
 *
 * CADCO's photography is cut out on white with wildly different margins: one
 * product fills its whole photo, the next fills a tenth of it. Contained in the
 * card's 186:116 slot as they are, some products looked tiny and off-centre
 * next to their neighbours (BugHerd #5). So each image gets one more size,
 * `cadco-card`, made for that slot alone: the white margin trimmed off, the
 * product fitted to a 744 x 464 canvas inside an even padding and centred.
 * The card then shows that file, and every product lands at the same size and
 * position whatever the photographer did.
 *
 * Only for cut-outs. A photo with a real background (a kitchen, a grey sweep;
 * about ten of the catalogue's images) has no margin to trim, and padding it
 * made it look worse, so those get no card size at all and the card keeps
 * showing them the way it always has.
 *
 * It is made inside WordPress' own pipeline -- the `wp_generate_attachment_metadata`
 * filter -- so it happens for every upload by any route: the media library,
 * the block editor (including its client-side processing, which re-runs the
 * filter when it finalises), media_handle_sideload() and therefore the product
 * importer, and `wp media regenerate`. The file is recorded under `sizes`
 * like any other sub-size, which is what makes WordPress delete it with the
 * attachment.
 *
 * It is deliberately not an add_image_size(): WordPress would then cut its own
 * 744 x 464 crop on every upload, only for this to replace it, and the
 * replaced file would be orphaned on disk.
 *
 * Manual framing. An editor can override the automatic result per image from
 * the product screen's "Card image" box (inc/cadco-card-framing-admin.php).
 * The override is attachment meta `_cadco_card_framing`, a JSON object:
 *
 *   mode        "auto" | "manual"     anything else, or no meta: "auto"
 *   zoom        1.0 - 4.0             1.0 = exactly the automatic framing
 *   x, y        0 - 1                 the point of the framed area (the trimmed
 *                                     product on white, the whole photo
 *                                     otherwise) that should sit at the canvas
 *                                     centre (0,0 = top left)
 *   background  "white" | "photo"     white: trim the margin, pad evenly;
 *                                     photo: no trim, fitted whole
 *                                     Absent: detected from the image's edge.
 *
 * The framing dialog draws with the same geometry (cadco_card_image_geometry
 * here, layout() in assets/js/cadco-card-framing.js), so what the editor sees
 * is the file that gets made. Change one, change the other.
 *
 * After changing it, call cadco_card_image_rebuild($attachment_id) to remake
 * only the card size for that image.
 *
 * Needs Imagick. Without it, or on any error, no card size is made and the
 * card shows the image exactly as it did before: no worse than not trying.
 */

declare(strict_types=1);

const CADCO_CARD_SIZE     = 'cadco-card';
const CADCO_CARD_WIDTH    = 744;   // 4x the design's 186 x 116 slot: sharp on a retina screen at the widest card.
const CADCO_CARD_HEIGHT   = 464;
const CADCO_CARD_PADDING  = 0.08;  // Of the canvas, on each side, around an automatically framed product.
const CADCO_CARD_MAX_UP   = 2.0;   // A small source is enlarged at most this much: beyond it, it goes soft.
const CADCO_CARD_QUALITY  = 85;
const CADCO_CARD_META     = '_cadco_card_framing';

/**
 * Make the card size whenever WordPress makes an image's other sizes.
 *
 * On 'update' (a retry of sub-sizes, the block editor finalising a client-side
 * upload) the card is only remade when its source file has changed: the
 * client sends the rotated, scaled file at that point, which must replace a
 * card cut from the raw upload, but a retry should not redo finished work.
 */
add_filter('wp_generate_attachment_metadata', static function ($metadata, $attachment_id, $context = 'create') {
    if (!is_array($metadata)) {
        return $metadata;
    }

    $result = cadco_card_image_apply($metadata, (int) $attachment_id, $context !== 'update');

    return $result['metadata'];
}, 20, 3);

/**
 * The card image shows only itself.
 *
 * WordPress builds a srcset from every size whose shape matches the one
 * asked for. An original that happens to be 186:116 already would match the
 * card's shape, and a browser could pick the untrimmed photo in its place.
 */
add_filter('wp_calculate_image_srcset', static function ($sources, $size_array, $image_src) {
    if (!is_array($sources) || !str_contains((string) $image_src, '-' . CADCO_CARD_SIZE)) {
        return $sources;
    }

    return array_filter($sources, static fn ($source): bool => str_contains((string) ($source['url'] ?? ''), '-' . CADCO_CARD_SIZE));
}, 10, 3);

/**
 * Whether an attachment has a card image to show.
 */
function cadco_card_image_exists(int $attachment_id): bool
{
    $metadata = wp_get_attachment_metadata($attachment_id);

    return is_array($metadata) && !empty($metadata['sizes'][CADCO_CARD_SIZE]['file']);
}

/**
 * Remake only the card size for one attachment, after its framing changed.
 *
 * True when it finished: a card was made, or the image was rightly left
 * without one (a photo background on automatic framing). False when it
 * could not be done (not an image, no file, no Imagick, an Imagick error); the
 * attachment then keeps the card it had.
 */
function cadco_card_image_rebuild(int $attachment_id): bool
{
    return cadco_card_image_build($attachment_id) !== 'failed';
}

/**
 * Remake the card size for one attachment and save its metadata.
 *
 * @return string 'generated', 'skipped-photo-background', 'not-image' or 'failed'
 */
function cadco_card_image_build(int $attachment_id): string
{
    $metadata = wp_get_attachment_metadata($attachment_id);

    if (!is_array($metadata) || !wp_attachment_is_image($attachment_id)) {
        return 'not-image';
    }

    $result = cadco_card_image_apply($metadata, $attachment_id, true);

    if ($result['metadata'] !== $metadata) {
        wp_update_attachment_metadata($attachment_id, $result['metadata']);
    }

    return $result['status'];
}

/**
 * Make (or remove) the card size and record it in the metadata given.
 *
 * Returns the metadata to save, and what happened. On failure the metadata
 * comes back untouched, so an attachment never loses a working card to a
 * failed attempt.
 *
 * @param array<string, mixed> $metadata
 *
 * @return array{metadata: array<string, mixed>, status: string}
 */
function cadco_card_image_apply(array $metadata, int $attachment_id, bool $force): array
{
    $unchanged = ['metadata' => $metadata, 'status' => 'failed'];
    $source    = cadco_card_image_source($metadata, $attachment_id);

    if ($source === '' || !in_array(wp_check_filetype($source)['type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
        return ['metadata' => $metadata, 'status' => 'not-image'];
    }

    if (!class_exists('Imagick')) {
        return $unchanged;
    }

    $current = $metadata['sizes'][CADCO_CARD_SIZE] ?? null;
    $dir     = dirname($source);

    if (!$force && is_array($current) && ($current['source'] ?? '') === wp_basename($source) && is_file($dir . '/' . $current['file'])) {
        return ['metadata' => $metadata, 'status' => 'generated'];
    }

    $framing = cadco_card_image_framing($attachment_id);

    try {
        $canvas = cadco_card_image_render($source, $framing);
    } catch (\Throwable $e) {
        return $unchanged;
    }

    // A photo background on automatic framing: no card size, and none left
    // over from an earlier framing.
    if ($canvas === null) {
        if (is_array($current)) {
            cadco_card_image_delete_file($dir, (string) $current['file']);
            unset($metadata['sizes'][CADCO_CARD_SIZE]);
        }

        return ['metadata' => $metadata, 'status' => 'skipped-photo-background'];
    }

    /* The automatic card has a fixed name. A manual one is named after its
       framing, so a new framing is a new URL: WP Engine's CDN and browsers
       would otherwise keep serving the old crop under the old name. */
    $name = pathinfo($source, PATHINFO_FILENAME) . '-' . CADCO_CARD_SIZE;

    if ($framing['mode'] === 'manual' || $framing['background'] !== '') {
        $name .= '-' . substr(md5((string) wp_json_encode($framing)), 0, 8);
    }

    $file = wp_unique_filename($dir, $name . '.jpg');

    // Replacing our own file of the same name is fine; anything else is not ours.
    if (is_array($current) && $current['file'] === $name . '.jpg') {
        $file = $name . '.jpg';
    }

    try {
        $canvas->setImageFormat('jpeg');
        $canvas->setImageCompressionQuality(CADCO_CARD_QUALITY);
        $canvas->setInterlaceScheme(\Imagick::INTERLACE_PLANE); // Progressive: a placeholder appears sooner on a slow line.
        $canvas->stripImage(); // The pixels are sRGB already; the camera data is dead weight at 744px.
        $canvas->writeImage($dir . '/' . $file);
        $canvas->clear();
    } catch (\Throwable $e) {
        return $unchanged;
    }

    if (is_array($current) && $current['file'] !== $file) {
        cadco_card_image_delete_file($dir, (string) $current['file']);
    }

    $metadata['sizes']                  = (array) ($metadata['sizes'] ?? []);
    $metadata['sizes'][CADCO_CARD_SIZE] = [
        'file'      => $file,
        'width'     => CADCO_CARD_WIDTH,
        'height'    => CADCO_CARD_HEIGHT,
        'mime-type' => 'image/jpeg',
        'filesize'  => (int) filesize($dir . '/' . $file),
        'source'    => wp_basename($source), // What it was cut from; see the filter above.
    ];

    return ['metadata' => $metadata, 'status' => 'generated'];
}

/**
 * The file the card is cut from: the attachment's main file as the metadata
 * names it (the "-scaled" or "-rotated" one when WordPress made one), which is
 * the upright, web-sized version of the upload.
 *
 * @param array<string, mixed> $metadata
 */
function cadco_card_image_source(array $metadata, int $attachment_id): string
{
    if (!empty($metadata['file'])) {
        $uploads = wp_get_upload_dir();
        $path    = path_join((string) $uploads['basedir'], (string) $metadata['file']);

        if (is_file($path)) {
            return $path;
        }
    }

    $path = (string) get_attached_file($attachment_id);

    return is_file($path) ? $path : '';
}

/**
 * The framing an attachment asks for, normalised: missing or out-of-range
 * values fall back to automatic, or are clamped into range. An empty
 * background means "detect it from the image".
 *
 * @return array{mode: string, zoom: float, x: float, y: float, background: string}
 */
function cadco_card_image_framing(int $attachment_id): array
{
    $raw = get_post_meta($attachment_id, CADCO_CARD_META, true);

    if (is_string($raw) && $raw !== '') {
        $raw = json_decode($raw, true);
    }

    $raw        = is_array($raw) ? $raw : [];
    $background = in_array($raw['background'] ?? '', ['white', 'photo'], true) ? (string) $raw['background'] : '';

    if (($raw['mode'] ?? '') !== 'manual') {
        return ['mode' => 'auto', 'zoom' => 1.0, 'x' => 0.5, 'y' => 0.5, 'background' => $background];
    }

    $num = static fn ($v, float $default, float $min, float $max): float => is_numeric($v) ? max($min, min($max, (float) $v)) : $default;

    return [
        'mode'       => 'manual',
        'zoom'       => $num($raw['zoom'] ?? null, 1.0, 1.0, 4.0),
        'x'          => $num($raw['x'] ?? null, 0.5, 0.0, 1.0),
        'y'          => $num($raw['y'] ?? null, 0.5, 0.0, 1.0),
        'background' => $background,
    ];
}

/**
 * Where the framed area lands on a canvas: its scale and top-left corner.
 *
 * The one geometry both sides use (mirrored in the dialog's layout()).
 * $w x $h is the framed area: the trimmed product on white, the whole image
 * for a photo.
 *
 *   white  fitted inside an even padding, enlarged at most CADCO_CARD_MAX_UP
 *          (per 744px of canvas); zoomed past the canvas it may slide freely
 *          -- the card is white too -- as long as the canvas centre stays on
 *          the product
 *   photo  fitted whole (what the card's plain contain showed); zoomed past
 *          the canvas it always covers it, never showing an empty edge
 *
 * Zoom 1 at the centre is the automatic framing, so switching an image to
 * manual never makes it jump.
 *
 * @return array{scale: float, x: float, y: float}
 */
function cadco_card_image_geometry(bool $white, float $w, float $h, float $zoom, float $fx, float $fy, float $cw, float $ch): array
{
    $base = $white
        ? min($cw * (1 - 2 * CADCO_CARD_PADDING) / $w, $ch * (1 - 2 * CADCO_CARD_PADDING) / $h, CADCO_CARD_MAX_UP * $cw / CADCO_CARD_WIDTH)
        : min($cw / $w, $ch / $h);
    $scale = $base * $zoom;
    $dw    = $w * $scale;
    $dh    = $h * $scale;

    $fit = static function (float $pos, float $size, float $canvas) use ($white): float {
        if ($size < $canvas) {
            return max(0.0, min($canvas - $size, $pos));
        }

        return $white
            ? max($canvas / 2 - $size, min($canvas / 2, $pos))
            : min(0.0, max($canvas - $size, $pos));
    };

    return [
        'scale' => $scale,
        'x'     => $fit($cw / 2 - $fx * $dw, $dw, $cw),
        'y'     => $fit($ch / 2 - $fy * $dh, $dh, $ch),
    ];
}

/**
 * Draw the card image. Null when the image should have none.
 *
 * @param array{mode: string, zoom: float, x: float, y: float, background: string} $framing
 */
function cadco_card_image_render(string $path, array $framing): ?\Imagick
{
    $image = cadco_card_image_load($path);
    $white = $framing['background'] === ''
        ? cadco_card_image_is_white($image)
        : $framing['background'] === 'white';

    /* Automatic on a photo with a real background: no card size. Trimming
       finds no margin, and the card's plain contain of the original is
       exactly what the framing would make anyway. */
    if ($framing['mode'] !== 'manual' && !$white) {
        $image->clear();

        return null;
    }

    if ($white) {
        cadco_card_image_trim($image);
    }

    $manual = $framing['mode'] === 'manual';
    $g      = cadco_card_image_geometry(
        $white,
        (float) $image->getImageWidth(),
        (float) $image->getImageHeight(),
        $manual ? $framing['zoom'] : 1.0,
        $manual ? $framing['x'] : 0.5,
        $manual ? $framing['y'] : 0.5,
        (float) CADCO_CARD_WIDTH,
        (float) CADCO_CARD_HEIGHT
    );

    return cadco_card_image_place($image, $g['scale'], $g['x'], $g['y']);
}

/**
 * What the framing dialog needs to draw an image exactly as the server will:
 * the source's size, the box the trim keeps, and the detected background.
 * Cached per source file, since it takes an Imagick pass.
 *
 * @return array{src: string, width: int, height: int, trim: array{x: int, y: int, w: int, h: int}, detected: string}|null
 */
function cadco_card_image_analysis(int $attachment_id): ?array
{
    $metadata = wp_get_attachment_metadata($attachment_id);
    $source   = is_array($metadata) ? cadco_card_image_source($metadata, $attachment_id) : '';

    if ($source === '' || !class_exists('Imagick')) {
        return null;
    }

    // v2: white-or-photo detection changed (three white sides count as white).
    $key    = wp_basename($source) . ':' . (string) filemtime($source) . ':v2';
    $cached = get_post_meta($attachment_id, '_cadco_card_analysis', true);

    if (!is_array($cached) || ($cached['key'] ?? '') !== $key) {
        try {
            $image = cadco_card_image_load($source);
            $w     = $image->getImageWidth();
            $h     = $image->getImageHeight();
            $white = cadco_card_image_is_white($image);

            // The same trim the card uses, read back as a box in source pixels.
            $probe = clone $image;
            $probe->trimImage(0.08 * \Imagick::getQuantum());
            $page  = $probe->getImagePage();
            $trim  = ['x' => (int) $page['x'], 'y' => (int) $page['y'], 'w' => $probe->getImageWidth(), 'h' => $probe->getImageHeight()];
            $probe->clear();
            $image->clear();
        } catch (\Throwable $e) {
            return null;
        }

        if ($trim['w'] < 4 || $trim['h'] < 4) {
            $trim = ['x' => 0, 'y' => 0, 'w' => $w, 'h' => $h];
        }

        $cached = ['key' => $key, 'width' => $w, 'height' => $h, 'trim' => $trim, 'detected' => $white ? 'white' : 'photo'];
        update_post_meta($attachment_id, '_cadco_card_analysis', $cached);
    }

    $uploads = wp_get_upload_dir();

    return [
        'src'      => str_replace((string) $uploads['basedir'], (string) $uploads['baseurl'], $source),
        'width'    => (int) $cached['width'],
        'height'   => (int) $cached['height'],
        'trim'     => array_map('intval', (array) $cached['trim']),
        'detected' => (string) $cached['detected'],
    ];
}

/**
 * Read an image as upright, flat, first-frame sRGB.
 */
function cadco_card_image_load(string $path): \Imagick
{
    $image = new \Imagick($path . '[0]'); // The first frame of a GIF; a no-op for anything else.

    // Uploads from the block editor's client-side processing are not rotated
    // by WordPress first. WordPress' own rotated files are reset to upright.
    if (method_exists($image, 'autoOrient')) {
        $image->autoOrient();
    }

    /* The importer converts CADCO's CMYK photography to sRGB before it is
       uploaded, but a CMYK file added by hand in the media library is not.
       As there: through its own ICC profile when it has one -- the plain
       formula on its own leaves stainless steel green (BugHerd #6). */
    if ($image->getImageColorspace() === \Imagick::COLORSPACE_CMYK) {
        $srgb     = get_theme_file_path('assets/icc/sRGB2014.icc');
        $profiles = $image->getImageProfiles('icc', true);

        if (!empty($profiles['icc']) && is_readable($srgb)) {
            $image->profileImage('icc', (string) file_get_contents($srgb));
        }
    }

    $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);

    // Transparent cut-outs (PNG, WebP) on white, the colour the card shows.
    $image->setImageBackgroundColor('white');
    $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
    $image->setImagePage(0, 0, 0, 0);

    return $image;
}

/**
 * Whether an image is a cut-out on white (trim and pad it) rather than a
 * photo with a real background (leave it whole).
 *
 * Most cut-outs have white all round. A tight crop has the product touching
 * one edge -- the oven's feet on the bottom (the Dec 2026 Bakerlux Pro PNGs),
 * a station's top -- with the other three edges still white, so a single
 * share for the whole border fell under the threshold and they were left
 * unframed, edge to edge on the card. So: white all round, or three of the
 * four sides white. A photo with a real background (a cart in a kitchen, a
 * grey sweep) has at most two white sides; the catalogue's ten such photos
 * have 0-2.
 */
function cadco_card_image_is_white(\Imagick $image): bool
{
    $sides = cadco_card_image_side_white($image);

    if (array_sum($sides) / 4 > 0.85) {
        return true;
    }

    return count(array_filter($sides, static fn (float $s): bool => $s >= 0.85)) >= 3;
}

/**
 * The share of an image's edge that is near-white, 0 to 1.
 */
function cadco_card_image_border_white(\Imagick $image): float
{
    return array_sum(cadco_card_image_side_white($image)) / 4;
}

/**
 * The share of each side of an image that is near-white, 0 to 1:
 * [top, bottom, left, right].
 *
 * Measured on a 100 x 100 thumbnail so that one stray pixel, or the JPEG
 * noise at an edge, does not decide it. "Near-white" is every channel above
 * 232 of 255: a cut-out's white, but not a pale grey studio sweep.
 *
 * @return array{0: float, 1: float, 2: float, 3: float}
 */
function cadco_card_image_side_white(\Imagick $image): array
{
    $thumb = clone $image;
    $thumb->resizeImage(100, 100, \Imagick::FILTER_BOX, 1);

    $white = [0, 0, 0, 0];

    for ($i = 0; $i < 100; $i++) {
        foreach ([[$i, 0, 0], [$i, 99, 1], [0, $i, 2], [99, $i, 3]] as [$x, $y, $side]) {
            $c = $thumb->getImagePixelColor($x, $y)->getColor();

            if (min($c['r'], $c['g'], $c['b']) > 232) {
                $white[$side]++;
            }
        }
    }

    $thumb->clear();

    return [$white[0] / 100, $white[1] / 100, $white[2] / 100, $white[3] / 100];
}

/**
 * Trim an image's white margin, in place.
 *
 * The 8% fuzz takes off the off-white of a JPEG's edge and a soft shadow's
 * outer fringe, not the product. An image that is white all over would trim
 * to nothing, so it is left as it was.
 */
function cadco_card_image_trim(\Imagick $image): void
{
    $trimmed = clone $image;
    $trimmed->trimImage(0.08 * \Imagick::getQuantum());
    $trimmed->setImagePage(0, 0, 0, 0);

    if ($trimmed->getImageWidth() < 4 || $trimmed->getImageHeight() < 4) {
        $trimmed->clear();

        return;
    }

    $image->setImage($trimmed);
    $image->setImagePage(0, 0, 0, 0);
    $trimmed->clear();
}

/**
 * Scale an image and put it on the white card canvas with its top-left
 * corner at ($x, $y), which may be off the canvas.
 *
 * Only the part that lands on the canvas is scaled, so a 4x zoom of a large
 * photo does not first make a picture ten thousand pixels wide.
 */
function cadco_card_image_place(\Imagick $image, float $scale, float $x, float $y): \Imagick
{
    $cw = CADCO_CARD_WIDTH;
    $ch = CADCO_CARD_HEIGHT;
    $w  = $image->getImageWidth();
    $h  = $image->getImageHeight();

    // The visible part, in source pixels.
    $sx0 = (int) max(0, floor(-$x / $scale));
    $sy0 = (int) max(0, floor(-$y / $scale));
    $sx1 = (int) min($w, ceil(($cw - $x) / $scale));
    $sy1 = (int) min($h, ceil(($ch - $y) / $scale));

    $canvas = new \Imagick();
    $canvas->newImage($cw, $ch, 'white', 'jpeg');
    $canvas->setImageColorspace(\Imagick::COLORSPACE_SRGB);

    if ($sx1 > $sx0 && $sy1 > $sy0) {
        $image->cropImage($sx1 - $sx0, $sy1 - $sy0, $sx0, $sy0);
        $image->setImagePage(0, 0, 0, 0);
        $image->resizeImage(
            max(1, (int) round(($sx1 - $sx0) * $scale)),
            max(1, (int) round(($sy1 - $sy0) * $scale)),
            \Imagick::FILTER_LANCZOS,
            1
        );
        $canvas->compositeImage($image, \Imagick::COMPOSITE_OVER, (int) round($x + $sx0 * $scale), (int) round($y + $sy0 * $scale));
    }

    $image->clear();

    return $canvas;
}

/**
 * Delete a card file of ours from an upload folder. Only ever a file with the
 * card's suffix in its name: the metadata it came from could be anything.
 */
function cadco_card_image_delete_file(string $dir, string $file): void
{
    if ($file === '' || !str_contains($file, '-' . CADCO_CARD_SIZE)) {
        return;
    }

    wp_delete_file_from_directory($dir . '/' . wp_basename($file), $dir);
}

/* -------------------------------------------------------------------------
   wp cadco card-images regenerate
   ------------------------------------------------------------------------- */

if (defined('WP_CLI') && WP_CLI) {
    final class CADCO_Card_Images_CLI
    {
        /**
         * Make the card size for images already in the library.
         *
         * Only the card size: `wp media regenerate` would make it too, but it
         * remakes every other size of every image along the way.
         *
         * ## OPTIONS
         *
         * [--ids=<ids>]
         * : Comma-separated attachment IDs. Default: every product's featured
         * image and gallery images.
         *
         * [--dry-run]
         * : Say how many images would be processed; write nothing.
         *
         * ## EXAMPLES
         *
         *     wp cadco card-images regenerate
         *     wp cadco card-images regenerate --ids=19118,19285
         *
         * @param list<string>          $args
         * @param array<string, string> $assoc
         */
        public function regenerate(array $args, array $assoc): void
        {
            $ids = !empty($assoc['ids'])
                ? array_map('intval', explode(',', (string) $assoc['ids']))
                : self::product_image_ids();
            $ids = array_values(array_unique(array_filter($ids)));

            if (isset($assoc['dry-run'])) {
                WP_CLI::success(sprintf('%d image(s) would be processed.', count($ids)));

                return;
            }

            $counts   = ['generated' => 0, 'skipped-photo-background' => 0, 'not-image' => 0, 'failed' => 0];
            $progress = \WP_CLI\Utils\make_progress_bar('Card images', count($ids));

            foreach ($ids as $id) {
                $status = cadco_card_image_build($id);
                $counts[$status]++;

                if ($status !== 'generated') {
                    WP_CLI::log(sprintf('  %s: %d %s', $status, $id, wp_basename((string) get_attached_file($id))));
                }

                $progress->tick();
            }

            $progress->finish();

            WP_CLI::success(sprintf(
                '%d generated, %d skipped (photo background), %d not an image, %d failed.',
                $counts['generated'],
                $counts['skipped-photo-background'],
                $counts['not-image'],
                $counts['failed']
            ));
        }

        /**
         * Every product's featured image and gallery images.
         *
         * @return list<int>
         */
        private static function product_image_ids(): array
        {
            $ids = [];

            foreach (get_posts([
                'post_type'      => ['product', 'product_variation'],
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
            ]) as $product_id) {
                $ids[] = (int) get_post_thumbnail_id((int) $product_id);

                foreach (explode(',', (string) get_post_meta((int) $product_id, '_product_image_gallery', true)) as $gallery_id) {
                    $ids[] = (int) $gallery_id;
                }
            }

            return $ids;
        }
    }

    WP_CLI::add_command('cadco card-images', CADCO_Card_Images_CLI::class);
}
