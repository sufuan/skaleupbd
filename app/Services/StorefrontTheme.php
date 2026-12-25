<?php

namespace App\Services;

use App\Models\Storefront;
use App\Models\StorefrontPage;

/**
 * Customer-shop rendering of the builder design (Task B, 2026-12-20).
 *
 * The builder (public/scalenow-bd-storefront-v2.html, design EXACT,
 * untouched here) saves theme / palette / customColors / font /
 * fontSize / layout / per-section config / heroImage into the page
 * payload (StorefrontService::sanitizeBuilderDesign), but the public
 * shop used to draw ONE layout for everybody. This resolver mirrors
 * the builder's own definitions - the same palette hexes, font packs,
 * font scales and theme character - into validated CSS variables and
 * classes for the public Blade shop only:
 *
 *   noksha  editorial fashion: soft hero, serif display heading,
 *           arched (999px-top) images, centred product cards
 *   focus   gadget/tech: dark #16151b header + hero, #ffd54a accent,
 *           spec rows (product / price / COD / delivery), hard
 *           bordered square cards
 *   shohoj  direct bazaar: white, no announcement bar, one-column
 *           big-type hero, square unrounded images, black buttons
 *
 * Everything coming out of saved JSON is re-validated against
 * whitelists / hex patterns here, so a tampered design can never
 * inject CSS or markup into the customer page. The builder's
 * free-form AI `styles` map (arbitrary selectors) is deliberately
 * NOT rendered publicly for that reason.
 *
 * Pages with no builder theme at all (legacy single/store/offer, no
 * design) resolve to theme=null and keep the exact previous look.
 */
class StorefrontTheme
{
    public const THEMES = ['noksha', 'focus', 'shohoj'];

    /** Exact builder palettes (scalenow-bd-storefront-v2.html `palettes`). */
    public const PALETTES = [
        'plum' => ['primary' => '#5b314d', 'soft' => '#f4ecef', 'bg' => '#fffaf8', 'ink' => '#2d2028', 'button' => '#5b314d'],
        'earth' => ['primary' => '#46573a', 'soft' => '#eef0e8', 'bg' => '#fffef9', 'ink' => '#22281e', 'button' => '#46573a'],
        'ink' => ['primary' => '#243d52', 'soft' => '#eaf0f3', 'bg' => '#fbfdfe', 'ink' => '#182833', 'button' => '#243d52'],
    ];

    /** Builder theme-card pairing, used when only a theme id was saved
     *  (template-created page, no design JSON): focus=ink, shohoj=earth. */
    private const THEME_PALETTE = ['noksha' => 'plum', 'focus' => 'ink', 'shohoj' => 'earth'];

    /** Exact builder font packs (`fontPacks`). */
    public const FONTS = [
        'classic' => [
            'heading' => 'Georgia, "Hind Siliguri", "Noto Sans Bengali", "Nirmala UI", serif',
            'body' => '"Hind Siliguri", "Noto Sans Bengali", "Nirmala UI", "Segoe UI", system-ui, sans-serif',
        ],
        'simple' => [
            'heading' => '"Hind Siliguri", "Noto Sans Bengali", "Nirmala UI", "Segoe UI", system-ui, sans-serif',
            'body' => '"Hind Siliguri", "Noto Sans Bengali", "Nirmala UI", "Segoe UI", system-ui, sans-serif',
        ],
        'literary' => [
            'heading' => '"Noto Serif Bengali", Georgia, "Hind Siliguri", "Noto Sans Bengali", serif',
            'body' => 'Georgia, "Hind Siliguri", "Noto Sans Bengali", "Nirmala UI", serif',
        ],
    ];

    private const SCALES = ['small' => '0.9', 'medium' => '1', 'large' => '1.13'];

    private const SCHEMES = ['light', 'soft', 'brand'];

    private const SPACINGS = ['low', 'medium', 'high'];

    private const SECTION_LAYOUTS = ['right', 'top', 'text', '2', '3', '4', 'round', 'card', 'strip', 'center', 'split', 'left'];

    /**
     * Resolve what the customer shop should look like.
     *
     * $page is the page being rendered (null on product/success/etc,
     * which follow the shop's published root page). A live render only
     * ever reads published_blocks - a draft design never leaks to
     * customers; the editor preview ($preview) reads the draft.
     */
    public static function resolve(?Storefront $sf, mixed $page = null, bool $preview = false, string $brandColor = '#411550'): array
    {
        // Blade renders the child section before the layout, so both
        // call this; no memoisation (a same-second republish must
        // never serve a stale theme) - public HTML is render-cached.
        $none = ['theme' => null, 'classes' => '', 'style' => '--sf-accent:'.self::hex($brandColor, '#411550'),
            'heroImage' => null, 'sections' => [], 'footerText' => '', 'cols' => null, 'heroLayout' => null];
        if (! $sf) {
            return $none;
        }
        if (! $page instanceof StorefrontPage) {
            $page = $sf->rootPage();
            $preview = false; // shop-wide pages always follow the live root
        }
        if (! $page) {
            return $none;
        }

        $payload = (array) ($preview ? $page->draft_blocks : $page->published_blocks);
        $design = is_array($payload['design'] ?? null) ? $payload['design'] : [];

        $theme = collect([$design['theme'] ?? null, $payload['theme'] ?? null, $page->template])
            ->first(fn ($t) => in_array($t, self::THEMES, true));
        if (! $theme) {
            if ($design === []) {
                return $none; // legacy shop: previous look, untouched
            }
            $theme = 'noksha'; // builder default when a design lost its theme id
        }

        // Colours: saved custom colours win key by key, then the saved
        // palette, then the builder's pairing for this theme. With no
        // design at all the seller's branding colour stays the accent.
        $palette = self::PALETTES[$design['palette'] ?? ''] ?? self::PALETTES[self::THEME_PALETTE[$theme]];
        if ($design === []) {
            $palette['primary'] = $palette['button'] = self::hex($brandColor, $palette['primary']);
        }
        foreach ((array) ($design['customColors'] ?? []) as $k => $v) {
            if (array_key_exists($k, $palette)) {
                $palette[$k] = self::hex(is_string($v) ? $v : '', $palette[$k]);
            }
        }

        $font = self::FONTS[$design['font'] ?? ''] ?? self::FONTS[$theme === 'noksha' ? 'classic' : 'simple'];
        // Builder: .T-noksha forces the serif display heading.
        $heading = $theme === 'noksha' ? "Georgia, 'Noto Serif Bengali', serif" : $font['heading'];
        $scale = self::SCALES[$design['fontSize'] ?? ''] ?? '1';
        $btnInk = self::luminance($palette['button']) > 0.45 ? '#111111' : '#ffffff';

        $layout = (array) ($design['layout'] ?? []);
        $cols = in_array((string) ($layout['cols'] ?? ''), ['2', '3', '4'], true) ? (string) $layout['cols'] : null;
        $heroLayout = in_array($layout['hero'] ?? '', ['right', 'top', 'text'], true) ? $layout['hero'] : null;

        $sections = [];
        foreach ((array) ($design['sections'] ?? []) as $sec) {
            if (is_array($sec) && ! empty($sec['uid']) && is_array($sec['config'] ?? null)) {
                $sections[(string) $sec['uid']] = $sec['config'];
            }
        }

        // Safe whitelisted AI visual tokens (never arbitrary CSS selectors)
        $tokens = is_array($design['styleTokens'] ?? null) ? $design['styleTokens'] : [];
        $headerBg = ! empty($tokens['header_bg']) ? self::hex((string) $tokens['header_bg'], '') : '';
        $headerFg = ! empty($tokens['header_text']) ? self::hex((string) $tokens['header_text'], '') : '';
        $btnBgToken = ! empty($tokens['button_bg']) ? self::hex((string) $tokens['button_bg'], '') : '';
        $btnFgToken = ! empty($tokens['button_text']) ? self::hex((string) $tokens['button_text'], '') : '';
        $btnRadius = in_array((string) ($tokens['button_radius'] ?? ''), ['0px', '6px', '10px', '14px', '999px'], true) ? (string) $tokens['button_radius'] : '';
        $cardRadius = in_array((string) ($tokens['card_radius'] ?? ''), ['0px', '8px', '14px', '20px'], true) ? (string) $tokens['card_radius'] : '';
        $headlineScale = in_array((string) ($tokens['headline_scale'] ?? ''), ['0.9', '1', '1.12', '1.25'], true) ? (string) $tokens['headline_scale'] : '';
        $textAlign = in_array((string) ($tokens['text_align'] ?? ''), ['left', 'center', 'right'], true) ? (string) $tokens['text_align'] : '';

        $extraStyle = '';
        if ($headerBg !== '') {
            $extraStyle .= ';--sf-header-bg:'.$headerBg;
        }
        if ($headerFg !== '') {
            $extraStyle .= ';--sf-header-fg:'.$headerFg;
        }
        if ($btnBgToken !== '') {
            $palette['button'] = $btnBgToken;
            $btnInk = $btnFgToken !== '' ? $btnFgToken : (self::luminance($btnBgToken) > 0.45 ? '#111111' : '#ffffff');
        }
        if ($btnRadius !== '') {
            $extraStyle .= ';--sf-btn-radius:'.$btnRadius;
        }
        if ($cardRadius !== '') {
            $extraStyle .= ';--sf-card-radius:'.$cardRadius;
        }
        if ($headlineScale !== '') {
            $extraStyle .= ';--sf-headline-scale:'.$headlineScale;
        }
        if ($textAlign !== '') {
            $extraStyle .= ';--sf-text-align:'.$textAlign;
        }

        return [
            'theme' => $theme,
            'classes' => 'sf-themed sf-theme-'.$theme
                .($cols ? ' sf-cols-'.$cols : '')
                .($heroLayout ? ' sf-hero-'.$heroLayout : ''),
            'style' => '--sf-accent:'.$palette['primary']
                .';--store-primary:'.$palette['primary']
                .';--store-soft:'.$palette['soft']
                .';--store-bg:'.$palette['bg']
                .';--store-ink:'.$palette['ink']
                .';--store-btn-bg:'.$palette['button']
                .';--store-btn-ink:'.$btnInk
                .';--store-heading:'.$heading
                .';--store-body:'.$font['body']
                .';--store-scale:'.$scale
                .$extraStyle,
            'heroImage' => self::heroImage($design['heroImage'] ?? null),
            'sections' => $sections,
            'footerText' => trim(strip_tags((string) ($design['footerText'] ?? ''))),
            'cols' => $cols,
            'heroLayout' => $heroLayout,
        ];
    }

    /** Validated per-section classes (scheme / spacing / layout) for a
     *  block id - builderDesignToBlocks keeps the section uid as the
     *  block id, so the seller's own section settings land back on
     *  the same section. Unknown id = no classes. */
    public static function sectionClasses(array $resolved, ?string $blockId): string
    {
        $c = $resolved['sections'][$blockId ?? ''] ?? null;
        if (! is_array($c)) {
            return '';
        }
        $out = [];
        if (in_array($c['scheme'] ?? '', self::SCHEMES, true)) {
            $out[] = 'sf-scheme-'.$c['scheme'];
        }
        if (in_array($c['spacing'] ?? '', self::SPACINGS, true)) {
            $out[] = 'sf-space-'.$c['spacing'];
        }
        if (in_array((string) ($c['layout'] ?? ''), self::SECTION_LAYOUTS, true)) {
            $out[] = 'sf-lay-'.$c['layout'];
        }

        return implode(' ', $out);
    }

    /** True when the seller set this hero section to text-only. */
    public static function heroIsTextOnly(array $resolved, ?string $blockId): bool
    {
        return ($resolved['sections'][$blockId ?? '']['layout'] ?? null) === 'text'
            || (! isset($resolved['sections'][$blockId ?? '']) && ($resolved['heroLayout'] ?? null) === 'text');
    }

    /** A saved hero image, re-validated: small data URL (what the
     *  builder upload produces), https URL, or this app's storage
     *  path. Anything else (javascript:, traversal, huge blob) = null. */
    private static function heroImage(mixed $img): ?string
    {
        if (! is_string($img) || $img === '') {
            return null;
        }
        if (preg_match('#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=]+$#', $img)) {
            return strlen($img) <= 400000 ? $img : null;
        }
        if (str_contains($img, '..') || strlen($img) > 500 || preg_match('/[\s"\'<>]/', $img)) {
            return null;
        }
        if (str_starts_with($img, 'https://') || str_starts_with($img, '/storage/')) {
            return $img;
        }
        if (preg_match('#^[A-Za-z0-9_/-]+\.(png|jpe?g|webp|gif)$#i', $img)) {
            return '/storage/'.ltrim($img, '/');
        }

        return null;
    }

    private static function hex(string $v, string $fallback): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', trim($v)) ? strtolower(trim($v)) : $fallback;
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
