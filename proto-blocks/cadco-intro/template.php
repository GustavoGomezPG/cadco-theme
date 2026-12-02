<?php
/**
 * Cadco intro.
 *
 * Figma: an eyebrow, a display heading, a paragraph and a button, all flush to
 * one left edge on white. Measurements taken from the design file (1440px
 * frame), where every element starts at x=191. The container is 1106px wide
 * rather than the 1058px the content itself measures, because the 24px gutter
 * that keeps text off the screen edge on a phone sits INSIDE it: centring 1106
 * in 1440 leaves 167px, and the gutter carries the text the remaining way to
 * 191. Sizing the container to the content instead would land every line 24px
 * too far right at desktop, which is very visible when four elements share one
 * flush-left edge:
 *
 *   eyebrow    Barlow ExtraBold 20, true black
 *   heading    Barlow Bold 64, capped at 913px so it wraps as drawn
 *   body       Barlow Regular 16/24, capped at 745px
 *   button     157x58, r10, #00476E
 *
 * The heading is a `full`-format text field, so an author can select a phrase
 * and colour it from the theme palette -- that is how the design's blue
 * "30 years" is reproduced, rather than by hard-coding the phrase here where
 * only a developer could change it.
 *
 * @var array         $attributes
 * @var WP_Block|null $block
 */

$eyebrow = $attributes['eyebrow'] ?? '';
$heading = $attributes['heading'] ?? '';
$body    = $attributes['body'] ?? '';
$cta     = $attributes['cta'] ?? [];
$align   = ($attributes['alignment'] ?? 'left') === 'center' ? 'center' : 'left';

$centred = $align === 'center';

/**
 * Every class pair written out in full rather than composed from fragments.
 *
 * The Tailwind compiler scans this file as text: a class it never sees spelled
 * out is a class it never generates, so `'text-' . $align` would compile to
 * nothing at all and the variant would silently do nothing.
 */
$alignText   = $centred ? 'text-center' : 'text-left';
$alignSelf   = $centred ? 'mx-auto' : '';
$ctaRow      = $centred ? 'flex justify-center' : '';

// The design gives the centred statement a wider measure than the left one:
// 998px against 913px, so its three lines break where they are drawn.
/* Literal classes so Tailwind's scanner sees them. */
$headingWide = ($attributes['headingMeasure'] ?? 'wide') === 'narrow'
    ? 'max-w-[720px]'
    : ($centred ? 'max-w-[998px]' : 'max-w-[913px]');

// $block is null in the editor preview.
$is_preview = ! isset($block) || $block === null;

/*
 * Two tones. "paper" is what every existing instance renders and stays the
 * default; "dark" sets the closing call to action on the hero's gradient with
 * the text inverted. Each class is literal so Tailwind's scanner sees it.
 */
$isDark = ($attributes['tone'] ?? 'paper') === 'dark';

$surface   = $isDark
    ? 'bg-gradient-to-b from-[#00203a] to-[#000000]'
    : 'bg-paper';

/* The dark tone is a closing panel and the frame gives it more air than the
   paper one, and a slightly smaller headline. Scoped so the paper instances
   keep exactly what they render today. */
/* Literal classes so Tailwind's scanner sees them. */
$density   = (string) ($attributes['density'] ?? 'normal');
$compact   = 'compact' === $density;

/*
 * "flush" is the product pages' closing call to action. There the band is not a
 * section of its own: the frame runs paper straight down from the related
 * products rail, and the 109px between the rail's arrows and this heading is
 * carried by the rail's section. So this band contributes no top space at all,
 * and the eyebrow -- which those instances leave empty -- stops reserving the
 * 36px it would normally put above the heading. The heading-to-button distance
 * and the drop to the footer are the frame's own, measured on the 1440 frame
 * rather than inherited from the paper instances, which space them differently.
 *
 * Every other density is untouched, so the six existing instances render
 * exactly what they render today.
 */
$flush     = 'flush' === $density;

$pad       = $flush
    ? 'pt-0 pb-20 md:pb-[155px]'
    : ($isDark
        ? ($compact ? 'py-20 md:py-[158px]' : 'py-20 md:py-[169px]')
        : ($compact ? 'py-20 md:py-[109px]' : 'py-20 md:py-[120px]'));

$headGap   = $flush ? '' : 'mt-6 md:mt-9';
$ctaGap    = $flush ? 'mt-10 md:mt-[76px]' : 'mt-10 md:mt-12';
$sizePick  = (string) ($attributes['headingSize'] ?? 'auto');
$headSize  = $sizePick === 'large'
    ? 'md:text-[64px]'
    : ($sizePick === 'medium' ? 'md:text-[56px]' : ($isDark ? 'md:text-[56px]' : 'md:text-[64px]'));
$textMain  = $isDark ? 'text-white' : 'text-true-black';

$wrapper = get_block_wrapper_attributes([
    'class' => 'cadco-intro ' . ($isDark ? 'cadco-intro--dark ' : '') . ($flush ? 'cadco-intro--flush ' : '') . 'w-full ' . $pad . ' ' . $surface,
]);

/**
 * Scroll reveal, front end only.
 *
 * `manual` hands the section to Proto-Blocks' reveal runtime as one this block
 * animates itself; assets/js/cadco-reveal.js reads the `data-cadco-reveal`
 * markers below and builds the timeline. The runtime force-reveals the section
 * if that never happens, so the hidden start state cannot strand the copy.
 *
 * Omitted in the editor: the canvas must never hide what an author is editing,
 * and a section that animates while being written is worse than one that does
 * not move.
 */
$reveal = $is_preview ? '' : 'data-proto-animate="manual" data-cadco-reveal-group';
?>
<section <?php echo $wrapper; ?> <?php echo $reveal; ?>>
    <div class="mx-auto w-full max-w-[1140px] px-6">

        <?php // Always rendered, empty or not, so all four stay editable. ?>
        <p data-proto-field="eyebrow"
           data-cadco-reveal="rise"
           class="m-0 font-display text-[16px] font-extrabold leading-tight md:text-[20px] <?php echo esc_attr($textMain); ?> <?php echo esc_attr($alignText); ?>">
            <?php echo esc_html($eyebrow); ?>
        </p>

        <?php /* wp_kses_post rather than esc_html: this field carries inline
                 markup on purpose -- the coloured span the design puts around
                 "30 years" is a <mark> or a styled <span> written by the
                 editor's own colour tool. esc_html would print those tags as
                 visible text. */ ?>
        <h2 data-proto-field="heading"
            data-cadco-reveal="lines"
            class="m-0 font-display text-[36px] font-bold leading-[1.18] <?php echo esc_attr($headGap); ?> <?php echo esc_attr($headSize . ' ' . $textMain); ?> <?php echo esc_attr($headingWide . ' ' . $alignText . ' ' . $alignSelf); ?>">
            <?php echo wp_kses_post($heading); ?>
        </h2>

        <?php /* Rendered whenever there is prose, and always in the editor so
                 an author can add some to a block that has none yet. Skipped on
                 the front end when empty: the wrapper would otherwise
                 contribute its top margin and open a gap under the heading. */ ?>
        <?php if (trim(wp_strip_all_tags((string) $body)) !== '' || $is_preview) : ?>
            <div data-proto-field="body"
                 data-cadco-reveal="rise"
                 class="cadco-intro__body mt-8 max-w-[745px] font-display text-[16px] font-normal leading-6 md:mt-12 <?php echo esc_attr($textMain); ?> <?php echo esc_attr($alignText . ' ' . $alignSelf); ?>">
                <?php echo wp_kses_post($body); ?>
            </div>
        <?php endif; ?>

        <?php if (! empty($cta['url']) || $is_preview) : ?>
            <div data-cadco-reveal="rise" class="<?php echo esc_attr($ctaGap); ?> <?php echo esc_attr($ctaRow); ?>">
                <a data-proto-field="cta"
                   class="inline-flex h-[58px] min-w-[157px] items-center justify-center rounded-[10px] bg-cadco-blue px-6 font-display text-[16px] font-bold leading-none text-white no-underline transition-colors hover:bg-[#00395a]"
                   href="<?php echo esc_url($cta['url'] ?? '#'); ?>"
                   <?php echo ! empty($cta['target']) ? 'target="' . esc_attr($cta['target']) . '" rel="noopener"' : ''; ?>
                ><?php echo esc_html($cta['text'] ?? 'Contact Cadco'); ?></a>
            </div>
        <?php endif; ?>
    </div>
</section>
