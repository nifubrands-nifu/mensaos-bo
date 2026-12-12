<?php

namespace App\Services;

use App\Models\Website;

/** The website templates and the page content a venue edits. A template sets the look; the content is the venue's own words. */
class SiteTemplates
{
    public const ALL = [
        'lenox' => ['name' => 'Lenox', 'blurb' => 'Elegant. A warm top bar, one large photo and serif headings.', 'color' => '#5b3a24', 'accent' => '#c9a46b', 'font' => 'elegant', 'dark' => false],
        'reserve' => ['name' => 'Reserve', 'blurb' => 'Dark photo hero with a table-booking bar over it.', 'color' => '#101010', 'accent' => '#3fa34d', 'font' => 'modern', 'dark' => true],
        'street' => ['name' => 'Street', 'blurb' => 'Bold colours, big food, specials and offers. Made for fast food and takeaway.', 'color' => '#d62828', 'accent' => '#f7b801', 'font' => 'friendly', 'dark' => false],
        'fresh' => ['name' => 'Fresh', 'blurb' => 'Light and airy with clean cards. Good for cafes and bakeries.', 'color' => '#2f7d4f', 'accent' => '#f29e4c', 'font' => 'modern', 'dark' => false],
        'classic' => ['name' => 'Classic', 'blurb' => 'Simple and quick to read. Works for any venue.', 'color' => '#072d59', 'accent' => '#fd6e88', 'font' => 'classic', 'dark' => false],
    ];

    public const FEATURES = [
        'site' => 'Show the full website (this is the master switch)',
        'menu' => 'Menu page',
        'order' => 'Online ordering button (needs Delivery or Dine-in mode)',
        'store' => 'Order and pay inside the website: an Order page with the basket and checkout (otherwise the button opens the separate ordering page)',
        'reserve' => 'Reservations button (needs online reservations switched on for the outlet)',
        'events' => 'Upcoming events page, with ticket sales',
        'gallery' => 'Photo gallery on the home page',
    ];

    public const CTA = ['order' => 'Order online', 'reserve' => 'Reserve a table', 'menu' => 'See the menu', 'events' => 'See events'];

    public const HOME_SECTIONS = ['highlights' => 'Highlights', 'about' => 'About', 'offers' => 'Offers and specials', 'gallery' => 'Gallery', 'events' => 'Upcoming events'];

    public const BLOCKS = ['text' => 'Heading and text', 'image_text' => 'Picture with text', 'button' => 'Button', 'quote' => 'Quote', 'gallery' => 'Photo gallery', 'events' => 'Upcoming events'];

    public const TARGETS = ['order' => 'Order online', 'reserve' => 'Reserve a table', 'menu' => 'Menu', 'events' => 'Events', 'contact' => 'Contact', 'url' => 'Another web address (https)'];

    public const MAX_PAGES = 6;

    public const MAX_BLOCKS = 12;

    /** Home page sections in the order and visibility the venue chose. @return list<string> */
    public static function homeSections(Website $w): array
    {
        $p = $w->site_pages ?? [];
        $order = array_values(array_unique(array_merge(array_intersect((array) ($p['home_order'] ?? []), array_keys(self::HOME_SECTIONS)), array_keys(self::HOME_SECTIONS))));

        return array_values(array_diff($order, (array) ($p['home_hidden'] ?? [])));
    }

    /** The venue's own pages. @return list<array{title: string, slug: string, nav: bool, blocks: list<array<string, string>>}> */
    public static function customPages(Website $w): array
    {
        return array_values(array_filter((array) (($w->site_pages ?? [])['custom'] ?? []), fn ($p) => is_array($p) && ! empty($p['slug']) && ! empty($p['title'])));
    }

    /** Clean the page builder form: the order of the home sections, and the venue's own pages with their blocks. @param list<string> $shas the website's own pictures (a block may show only these) */
    public static function cleanBuilder(array $in, array $shas): array
    {
        $txt = fn ($v, $max) => mb_substr(trim((string) $v), 0, $max);
        $home = (array) ($in['home'] ?? []);
        $rank = [];
        $hidden = [];
        foreach (array_keys(self::HOME_SECTIONS) as $i => $k) {
            $rank[$k] = is_numeric($home[$k]['pos'] ?? null) ? (int) $home[$k]['pos'] : ($i + 1) * 10;
            empty($home[$k]['show']) && $hidden[] = $k;
        }
        asort($rank);
        $custom = [];
        $slugs = [];
        foreach (array_slice(array_values((array) ($in['custom'] ?? [])), 0, self::MAX_PAGES) as $pg) {
            $title = $txt($pg['title'] ?? '', 60);
            if ($title === '' || ! empty($pg['delete'])) {
                continue;
            }
            $base = mb_substr(\Illuminate\Support\Str::slug($txt($pg['slug'] ?? '', 60)) ?: \Illuminate\Support\Str::slug($title) ?: 'page', 0, 40);
            $slug = $base;
            for ($n = 2; in_array($slug, $slugs, true); $n++) {
                $slug = $base.'-'.$n;
            }
            $slugs[] = $slug;
            $blocks = [];
            foreach (array_slice(array_values((array) ($pg['blocks'] ?? [])), 0, self::MAX_BLOCKS) as $b) {
                $type = (string) ($b['type'] ?? '');
                if (! isset(self::BLOCKS[$type])) {
                    continue;
                }
                $row = ['type' => $type, 'heading' => $txt($b['heading'] ?? '', 100), 'body' => $txt($b['body'] ?? '', $type === 'quote' ? 300 : 2000), 'image' => '', 'side' => ($b['side'] ?? '') === 'left' ? 'left' : 'right',
                    'label' => '', 'target' => 'menu', 'url' => '', '_sort' => is_numeric($b['sort'] ?? null) ? (int) $b['sort'] : (count($blocks) + 1) * 10];
                if ($type === 'image_text') {
                    $row['image'] = in_array((string) ($b['image'] ?? ''), $shas, true) ? (string) $b['image'] : '';
                }
                if ($type === 'button') {
                    $row['label'] = $txt($b['label'] ?? '', 40);
                    $row['target'] = array_key_exists($b['target'] ?? '', self::TARGETS) ? $b['target'] : 'menu';
                    $row['url'] = $row['target'] === 'url' && preg_match('#^https://[^\s"<>]{3,290}$#', trim((string) ($b['url'] ?? ''))) ? trim((string) $b['url']) : '';
                    if ($row['label'] === '' || ($row['target'] === 'url' && $row['url'] === '')) {
                        continue;
                    }
                }
                if (in_array($type, ['text', 'image_text'], true) && $row['heading'] === '' && $row['body'] === '') {
                    continue;
                }
                if ($type === 'quote' && $row['body'] === '') {
                    continue;
                }
                $blocks[] = $row;
            }
            usort($blocks, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);
            $custom[] = ['title' => $title, 'slug' => $slug, 'nav' => ! empty($pg['nav']), 'blocks' => array_map(function ($b) {
                unset($b['_sort']);

                return $b;
            }, $blocks)];
        }

        return ['home_order' => array_keys($rank), 'home_hidden' => $hidden, 'custom' => $custom];
    }

    public static function template(Website $w): string
    {
        return array_key_exists($w->template ?? '', self::ALL) ? $w->template : 'classic';
    }

    /** @return array<string, bool> */
    public static function features(Website $w): array
    {
        $f = $w->features ?? [];

        return ['site' => ! empty($f['site'])] + array_map(fn ($k) => ! array_key_exists($k, $f) || ! empty($f[$k]), array_combine(['menu', 'order', 'store', 'reserve', 'events', 'gallery'], ['menu', 'order', 'store', 'reserve', 'events', 'gallery']));
    }

    /** The content with defaults filled in. */
    public static function pages(Website $w): array
    {
        $d = GuestBrandService::clean($w->design ?? []);
        $p = $w->site_pages ?? [];
        $s = fn ($k, $def, $max = 200) => ($v = mb_substr(trim((string) ($p[$k] ?? '')), 0, $max)) !== '' ? $v : $def;
        $rows = function ($k, $n, array $keys) use ($p) {
            $out = [];
            foreach (array_slice((array) ($p[$k] ?? []), 0, $n) as $r) {
                $row = [];
                foreach ($keys as $key => $max) {
                    $row[$key] = mb_substr(trim((string) ($r[$key] ?? '')), 0, $max);
                }
                if (($row['title'] ?? '') !== '') {
                    $out[] = $row;
                }
            }

            return $out;
        };

        return [
            'colors' => ($p['colors'] ?? 'template') === 'brand' ? 'brand' : 'template',
            'hero_title' => $s('hero_title', $w->name, 90), 'hero_sub' => $s('hero_sub', $d['headline'], 160),
            'hero_cta' => array_key_exists($p['hero_cta'] ?? '', self::CTA) ? $p['hero_cta'] : 'menu',
            'about_title' => $s('about_title', 'Our story', 60), 'about_text' => $s('about_text', $d['about'], 900),
            'highlights' => $rows('highlights', 3, ['title' => 50, 'text' => 160]),
            'offers' => $rows('offers', 4, ['tag' => 20, 'title' => 60, 'text' => 160]),
            'email' => mb_substr(trim((string) ($p['email'] ?? '')), 0, 120), 'footer' => $s('footer', '', 200),
        ];
    }

    /** Clean posted content for saving. */
    public static function cleanPages(array $in): array
    {
        $txt = fn ($v, $max) => mb_substr(trim((string) $v), 0, $max);
        $rows = function ($k, $n, array $keys) use ($in, $txt) {
            $out = [];
            foreach (array_slice(array_values((array) ($in[$k] ?? [])), 0, $n) as $r) {
                $row = [];
                foreach ($keys as $key => $max) {
                    $row[$key] = $txt($r[$key] ?? '', $max);
                }
                if (implode('', $row) !== '') {
                    $out[] = $row;
                }
            }

            return $out;
        };

        return [
            'colors' => ($in['colors'] ?? '') === 'brand' ? 'brand' : 'template',
            'hero_title' => $txt($in['hero_title'] ?? '', 90), 'hero_sub' => $txt($in['hero_sub'] ?? '', 160),
            'hero_cta' => array_key_exists($in['hero_cta'] ?? '', self::CTA) ? $in['hero_cta'] : 'menu',
            'about_title' => $txt($in['about_title'] ?? '', 60), 'about_text' => $txt($in['about_text'] ?? '', 900),
            'highlights' => $rows('highlights', 3, ['title' => 50, 'text' => 160]), 'offers' => $rows('offers', 4, ['tag' => 20, 'title' => 60, 'text' => 160]),
            'email' => filter_var($in['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $txt($in['email'], 120) : '', 'footer' => $txt($in['footer'] ?? '', 200),
        ];
    }

    /** Colours and font for the page: the template's, or the venue's own from the Design tab. */
    public static function palette(Website $w): array
    {
        $t = self::ALL[self::template($w)];
        $d = GuestBrandService::clean($w->design ?? []);
        $own = self::pages($w)['colors'] === 'brand';
        $c = $own ? $d['color'] : $t['color'];
        $a = $own ? $d['accent'] : $t['accent'];
        $dark = $own ? $d['mode'] === 'dark' : $t['dark'];
        $font = $own ? $d['font'] : $t['font'];
        [$body, , $head] = GuestBrandService::fontStack($font);

        return ['c' => $c, 'c_ink' => GuestBrandService::inkFor($c), 'a' => $a, 'a_ink' => GuestBrandService::inkFor($a), 'dark' => $dark, 'font' => $font, 'body' => $body, 'head' => $head,
            'font_link' => GuestBrandService::fontLink(['font' => $font]), 'radius' => $d['radius']];
    }
}
