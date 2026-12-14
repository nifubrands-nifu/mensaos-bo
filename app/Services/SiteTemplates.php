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
        'harvest' => ['name' => 'Harvest', 'blurb' => 'Warm and rustic. Cream paper, a text and picture hero, farm-to-table feel.', 'color' => '#6b4423', 'accent' => '#b5651d', 'font' => 'elegant', 'dark' => false],
        'noir' => ['name' => 'Noir', 'blurb' => 'Dark, centred and quiet, with gold touches. For bars, lounges and fine dining.', 'color' => '#0b0b0f', 'accent' => '#d4af37', 'font' => 'elegant', 'dark' => true],
        'sunrise' => ['name' => 'Sunrise', 'blurb' => 'Bright and friendly with a text and picture hero. For breakfast, brunch and juice bars.', 'color' => '#ff7a45', 'accent' => '#2b2d42', 'font' => 'friendly', 'dark' => false],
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

    public const MAX_BLOCKS = 30;

    /** Home page sections in the order and visibility the venue chose. @return list<string> */
    public static function homeSections(Website $w): array
    {
        $p = $w->site_pages ?? [];
        $order = array_values(array_unique(array_merge(array_intersect((array) ($p['home_order'] ?? []), array_keys(self::HOME_SECTIONS)), array_keys(self::HOME_SECTIONS))));

        return array_values(array_diff($order, (array) ($p['home_hidden'] ?? [])));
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


    // ------------------------------------------------------------ the block builder

    private const NONE_CTA = ['' => 'No button'];

    /** Every kind of block: its name, what it is for, and the fields the editor shows. Kinds of field: text, area, select, image, items (a list of small rows). */
    public static function blockDefs(): array
    {
        $cta = [['', 'No button']];
        foreach (self::CTA as $k => $l) {
            $cta[] = [$k, $l];
        }
        $tgt = array_map(fn ($k, $l) => [$k, $l], array_keys(self::TARGETS), self::TARGETS);
        $btn = [['k' => 'label', 't' => 'text', 'l' => 'Button text', 'max' => 40], ['k' => 'target', 't' => 'select', 'l' => 'Button goes to', 'o' => $tgt, 'd' => 'menu'], ['k' => 'url', 't' => 'text', 'l' => 'Web address (https://…, only for "Another web address")', 'max' => 300]];
        $align = ['k' => 'align', 't' => 'select', 'l' => 'Text', 'o' => [['left', 'Left'], ['center', 'Centred']], 'd' => 'left'];

        return [
            'hero' => ['label' => 'Hero banner', 'hint' => 'A big headline with buttons over a picture.', 'fields' => [
                ['k' => 'heading', 't' => 'text', 'l' => 'Heading (blank uses your venue name)', 'max' => 90], ['k' => 'sub', 't' => 'text', 'l' => 'Line under it', 'max' => 160],
                ['k' => 'cta', 't' => 'select', 'l' => 'Main button', 'o' => $cta, 'd' => 'menu'], ['k' => 'cta2', 't' => 'select', 'l' => 'Second button', 'o' => $cta, 'd' => 'order'],
                ['k' => 'image', 't' => 'image', 'l' => 'Picture', 'none' => 'Cover picture from the Design tab'],
                ['k' => 'style', 't' => 'select', 'l' => 'Layout', 'o' => [['full', 'Picture behind the text'], ['split', 'Text and picture side by side'], ['plain', 'Colour only']], 'd' => 'full'],
                ['k' => 'height', 't' => 'select', 'l' => 'Height', 'o' => [['short', 'Short'], ['medium', 'Medium'], ['tall', 'Tall']], 'd' => 'medium'], $align]],
            'text' => ['label' => 'Heading and text', 'hint' => 'A heading and a few paragraphs.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 100], ['k' => 'body', 't' => 'area', 'l' => 'Text', 'max' => 2000], $align]],
            'image_text' => ['label' => 'Picture with text', 'hint' => 'A picture next to a heading and text.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 100], ['k' => 'body', 't' => 'area', 'l' => 'Text', 'max' => 2000],
                ['k' => 'image', 't' => 'image', 'l' => 'Picture', 'none' => 'First gallery picture'], ['k' => 'side', 't' => 'select', 'l' => 'Picture on the', 'o' => [['right', 'Right'], ['left', 'Left']], 'd' => 'right']]],
            'highlights' => ['label' => 'Highlights', 'hint' => 'Up to six short cards, for example "Fresh daily".', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading (optional)', 'max' => 60],
                ['k' => 'items', 't' => 'items', 'l' => 'Cards', 'n' => 6, 'row' => [['k' => 'title', 'l' => 'Title', 'max' => 50], ['k' => 'text', 'l' => 'Short line', 'max' => 160]]]]],
            'offers' => ['label' => 'Offers and specials', 'hint' => 'Up to six offers with an Order now button.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 60], ['k' => 'sub', 't' => 'text', 'l' => 'Line under it', 'max' => 120],
                ['k' => 'items', 't' => 'items', 'l' => 'Offers', 'n' => 6, 'row' => [['k' => 'tag', 'l' => 'Tag', 'max' => 20], ['k' => 'title', 'l' => 'Title', 'max' => 60], ['k' => 'text', 'l' => 'Short line', 'max' => 160]]]]],
            'gallery' => ['label' => 'Photo gallery', 'hint' => 'Your gallery pictures from the Design tab.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 100]]],
            'events' => ['label' => 'Upcoming events', 'hint' => 'Your listed events, with ticket buttons.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 100], ['k' => 'count', 't' => 'select', 'l' => 'Show', 'o' => [['3', '3 events'], ['6', '6 events']], 'd' => '3']]],
            'button' => ['label' => 'Button', 'hint' => 'A single button to the menu, ordering, booking or any page.', 'fields' => array_merge($btn, [$align])],
            'quote' => ['label' => 'Quote', 'hint' => 'A highlighted sentence, for example a review.', 'fields' => [['k' => 'body', 't' => 'area', 'l' => 'Quote', 'max' => 300], ['k' => 'author', 't' => 'text', 'l' => 'Who said it', 'max' => 100]]],
            'cta_banner' => ['label' => 'Call to action', 'hint' => 'A bold band with a message and one button.', 'fields' => array_merge([['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 100], ['k' => 'body', 't' => 'text', 'l' => 'Line under it', 'max' => 200]], $btn)],
            'testimonials' => ['label' => 'Guest reviews', 'hint' => 'Up to four things guests said. Use real ones.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 60],
                ['k' => 'items', 't' => 'items', 'l' => 'Reviews', 'n' => 4, 'row' => [['k' => 'quote', 'l' => 'What they said', 'max' => 240], ['k' => 'name', 'l' => 'Name', 'max' => 60]]]]],
            'faq' => ['label' => 'Questions and answers', 'hint' => 'Up to eight common questions.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 60],
                ['k' => 'items', 't' => 'items', 'l' => 'Questions', 'n' => 8, 'row' => [['k' => 'q', 'l' => 'Question', 'max' => 120], ['k' => 'a', 'l' => 'Answer', 'max' => 500]]]]],
            'contact_info' => ['label' => 'Address and hours', 'hint' => 'Your address, opening hours and phone from the Design tab.', 'fields' => [['k' => 'heading', 't' => 'text', 'l' => 'Heading', 'max' => 60]]],
            'divider' => ['label' => 'Space or line', 'hint' => 'A gap or a thin line between blocks.', 'fields' => [['k' => 'style', 't' => 'select', 'l' => 'Look', 'o' => [['space', 'Empty space'], ['line', 'Thin line']], 'd' => 'space']]],
        ];
    }

    public const BACKGROUNDS = ['none' => 'Plain', 'alt' => 'Soft tint', 'brand' => 'Brand colour'];

    /** Make one posted block safe: only known kinds and fields, text cut to length, only this website's own pictures, only https links. @param list<string> $shas */
    public static function cleanBlock(array $b, array $shas): ?array
    {
        $defs = self::blockDefs();
        $type = (string) ($b['type'] ?? '');
        if (! isset($defs[$type])) {
            return null;
        }
        $txt = fn ($v, $max) => mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $max);
        $id = preg_match('/^[a-z0-9]{4,12}$/', (string) ($b['id'] ?? '')) ? (string) $b['id'] : strtolower(\Illuminate\Support\Str::random(8));
        $out = ['id' => $id, 'type' => $type, 'bg' => array_key_exists($b['bg'] ?? '', self::BACKGROUNDS) ? $b['bg'] : 'none'];
        foreach ($defs[$type]['fields'] as $f) {
            $v = $b[$f['k']] ?? null;
            if ($f['t'] === 'text' || $f['t'] === 'area') {
                $out[$f['k']] = $txt($v, $f['max']);
            } elseif ($f['t'] === 'select') {
                $ok = array_map(fn ($o) => (string) $o[0], $f['o']);
                $out[$f['k']] = in_array((string) $v, $ok, true) ? (string) $v : (string) ($f['d'] ?? $ok[0]);
            } elseif ($f['t'] === 'image') {
                $out[$f['k']] = in_array((string) $v, $shas, true) ? (string) $v : '';
            } elseif ($f['t'] === 'items') {
                $rows = [];
                foreach (array_slice(array_values((array) $v), 0, $f['n']) as $r) {
                    $row = [];
                    foreach ($f['row'] as $c) {
                        $row[$c['k']] = $txt(is_array($r) ? ($r[$c['k']] ?? '') : '', $c['max']);
                    }
                    if (implode('', $row) !== '') {
                        $rows[] = $row;
                    }
                }
                $out[$f['k']] = $rows;
            }
        }
        if (array_key_exists('url', $out)) {   // a link to another site must be https; anything else is dropped
            $out['url'] = $out['target'] === 'url' && preg_match('#^https://[^\s"<>]{3,290}$#', $out['url']) ? $out['url'] : '';
        }

        return $out;
    }

    /** The whole builder form: the home page's blocks and the venue's own pages. @param list<string> $shas @return array{home: list<array>, pages: list<array>} */
    public static function cleanLayout(array $in, array $shas): array
    {
        $blocks = function ($list) use ($shas) {
            $out = [];
            $ids = [];
            foreach (array_slice(array_values((array) $list), 0, self::MAX_BLOCKS) as $b) {
                $c = is_array($b) ? self::cleanBlock($b, $shas) : null;
                if (! $c) {
                    continue;
                }
                while (in_array($c['id'], $ids, true)) {
                    $c['id'] = strtolower(\Illuminate\Support\Str::random(8));
                }
                $ids[] = $c['id'];
                $out[] = $c;
            }

            return $out;
        };
        $pages = [];
        $slugs = [];
        foreach (array_slice(array_values((array) ($in['pages'] ?? [])), 0, self::MAX_PAGES) as $pg) {
            $title = mb_substr(trim((string) ($pg['title'] ?? '')), 0, 60);
            if ($title === '') {
                continue;
            }
            $base = mb_substr(\Illuminate\Support\Str::slug(mb_substr((string) ($pg['slug'] ?? ''), 0, 60)) ?: \Illuminate\Support\Str::slug($title) ?: 'page', 0, 40);
            $slug = $base;
            for ($n = 2; in_array($slug, $slugs, true); $n++) {
                $slug = $base.'-'.$n;
            }
            $slugs[] = $slug;
            $pages[] = ['title' => $title, 'slug' => $slug, 'nav' => ! empty($pg['nav']), 'blocks' => $blocks($pg['blocks'] ?? [])];
        }

        return ['home' => $blocks($in['home'] ?? []), 'pages' => $pages];
    }

    /** A block made from the older fixed fields, so a venue that never used the builder opens it with everything already in place. */
    private static function legacyBlock(array $b): array
    {
        $type = $b['type'] ?? '';
        $m = ['id' => strtolower(\Illuminate\Support\Str::random(8)), 'type' => $type, 'bg' => 'none'];
        if ($type === 'quote') {
            return $m + ['body' => (string) ($b['body'] ?? ''), 'author' => (string) ($b['heading'] ?? '')];
        }
        if ($type === 'button') {
            return $m + ['label' => (string) ($b['label'] ?? ''), 'target' => (string) ($b['target'] ?? 'menu'), 'url' => (string) ($b['url'] ?? ''), 'align' => 'left'];
        }
        if ($type === 'image_text') {
            return $m + ['heading' => (string) ($b['heading'] ?? ''), 'body' => (string) ($b['body'] ?? ''), 'image' => (string) ($b['image'] ?? ''), 'side' => (string) ($b['side'] ?? 'right')];
        }
        if ($type === 'text') {
            return $m + ['heading' => (string) ($b['heading'] ?? ''), 'body' => (string) ($b['body'] ?? ''), 'align' => 'left'];
        }

        return $m + ['heading' => (string) ($b['heading'] ?? '')] + ($type === 'events' ? ['count' => '3'] : []);
    }

    /** What the home page is made of now: the saved blocks, or the old fixed sections turned into blocks. @return list<array> */
    public static function homeBlocks(Website $w): array
    {
        $saved = ($w->site_pages ?? [])['layout']['home'] ?? null;
        if (is_array($saved)) {
            return $saved;
        }
        $pg = self::pages($w);
        $out = [['id' => 'hero0001', 'type' => 'hero', 'bg' => 'none', 'heading' => $pg['hero_title'], 'sub' => $pg['hero_sub'], 'cta' => $pg['hero_cta'], 'cta2' => 'order', 'image' => '', 'style' => 'full', 'height' => 'medium', 'align' => 'left']];
        foreach (self::homeSections($w) as $sec) {
            $id = substr($sec, 0, 4).'0001';
            if ($sec === 'highlights' && $pg['highlights']) {
                $out[] = ['id' => $id, 'type' => 'highlights', 'bg' => 'none', 'heading' => '', 'items' => $pg['highlights']];
            } elseif ($sec === 'about' && $pg['about_text'] !== '') {
                $out[] = ['id' => $id, 'type' => 'image_text', 'bg' => 'alt', 'heading' => $pg['about_title'], 'body' => $pg['about_text'], 'image' => '', 'side' => 'right'];
            } elseif ($sec === 'offers' && $pg['offers']) {
                $out[] = ['id' => $id, 'type' => 'offers', 'bg' => 'none', 'heading' => 'Offers and specials', 'sub' => 'What is on right now.', 'items' => $pg['offers']];
            } elseif ($sec === 'gallery') {
                $out[] = ['id' => $id, 'type' => 'gallery', 'bg' => 'alt', 'heading' => 'Gallery'];
            } elseif ($sec === 'events') {
                $out[] = ['id' => $id, 'type' => 'events', 'bg' => 'none', 'heading' => 'Upcoming events', 'count' => '3'];
            }
        }

        return $out;
    }

    /** The venue's own pages, from the builder, or the older page form turned into blocks. @return list<array{title: string, slug: string, nav: bool, blocks: list<array>}> */
    public static function customPages(Website $w): array
    {
        $layout = ($w->site_pages ?? [])['layout']['pages'] ?? null;
        if (is_array($layout)) {
            return array_values(array_filter($layout, fn ($p) => is_array($p) && ! empty($p['slug']) && ! empty($p['title'])));
        }
        $old = array_values(array_filter((array) (($w->site_pages ?? [])['custom'] ?? []), fn ($p) => is_array($p) && ! empty($p['slug']) && ! empty($p['title'])));

        return array_map(fn ($p) => ['title' => $p['title'], 'slug' => $p['slug'], 'nav' => ! empty($p['nav']), 'blocks' => array_map([self::class, 'legacyBlock'], (array) ($p['blocks'] ?? []))], $old);
    }

    /** A ready-made home page for a template, in the venue's name. The venue swaps the sample words for its own. @return list<array> */
    public static function starter(string $tpl, Website $w): array
    {
        $n = $w->name;
        $id = fn (string $t) => preg_replace('/[^a-z0-9]/', '', strtolower(substr($t, 0, 4))).strtolower(\Illuminate\Support\Str::random(4));
        $b = fn (string $t, array $f = [], string $bg = 'none') => ['id' => $id($t), 'type' => $t, 'bg' => $bg] + $f + self::blockDefaults($t);
        $hero = fn (array $f) => $b('hero', $f + ['heading' => $n, 'sub' => 'Good food, made with care.', 'cta' => 'menu', 'cta2' => 'order']);
        $about = fn (string $bg = 'alt', string $side = 'right') => $b('image_text', ['heading' => 'Our story', 'body' => "Tell guests who you are, what you cook and why. A few warm sentences go a long way.\n\nChange this text and the picture in the builder.", 'side' => $side], $bg);
        $hl = fn () => $b('highlights', ['items' => [['title' => 'Made fresh', 'text' => 'Cooked to order with fresh ingredients.'], ['title' => 'Friendly service', 'text' => 'A warm welcome every time.'], ['title' => 'Good for groups', 'text' => 'Birthdays, meetings and family lunches.']]]);
        $offers = fn (string $bg = 'none') => $b('offers', ['items' => [['tag' => 'Lunch', 'title' => 'Lunch special', 'text' => 'A main and a drink at a set price, weekdays.'], ['tag' => 'Weekend', 'title' => 'Family platter', 'text' => 'Share a big platter between four.']]], $bg);
        $reviews = fn (string $bg = 'alt') => $b('testimonials', ['heading' => 'What guests say', 'items' => [['quote' => 'Replace this with something a real guest said about you.', 'name' => 'A happy guest']]], $bg);
        $events = fn () => $b('events', ['heading' => 'Upcoming events']);
        $gallery = fn (string $bg = 'alt') => $b('gallery', ['heading' => 'Gallery'], $bg);
        $contact = fn () => $b('contact_info', ['heading' => 'Find us']);
        $cta = fn (string $t, string $h, string $bg = 'brand') => $b('cta_banner', ['heading' => $h, 'body' => '', 'label' => self::CTA[$t], 'target' => $t], $bg);

        return match ($tpl) {
            'lenox' => [$hero(['style' => 'full', 'height' => 'tall', 'align' => 'center']), $about('alt'), $hl(), $gallery(), $events(), $cta('reserve', 'Join us for dinner')],
            'reserve' => [$hero(['style' => 'full', 'height' => 'tall']), $hl(), $about('none', 'left'), $offers('alt'), $events(), $reviews(), $contact()],
            'street' => [$hero(['style' => 'full', 'align' => 'center', 'cta' => 'order', 'cta2' => 'menu']), $offers('brand'), $hl(), $gallery(), $cta('order', 'Hungry? Order now')],
            'fresh' => [$hero(['style' => 'plain', 'align' => 'center']), $hl(), $about('none'), $gallery(), $reviews(), $events()],
            'harvest' => [$hero(['style' => 'split']), $about('alt', 'left'), $hl(), $gallery('none'), $reviews(), $contact()],
            'noir' => [$hero(['style' => 'full', 'height' => 'tall', 'align' => 'center', 'cta' => 'reserve']), $b('quote', ['body' => 'An evening worth dressing up for.', 'author' => 'A guest'], 'none'), $about('alt'), $events(), $gallery('none'), $cta('reserve', 'Reserve your table')],
            'sunrise' => [$hero(['style' => 'split', 'cta' => 'order', 'cta2' => 'menu']), $offers(), $about('alt', 'left'), $reviews('none'), $contact()],
            default => [$hero(['style' => 'full']), $about('alt'), $hl(), $offers(), $events(), $contact()],
        };
    }

    /** The values a new block starts with. @return array<string, mixed> */
    public static function blockDefaults(string $type): array
    {
        $out = [];
        foreach ((self::blockDefs()[$type]['fields'] ?? []) as $f) {
            $out[$f['k']] = match ($f['t']) {
                'select' => (string) ($f['d'] ?? $f['o'][0][0]),
                'items' => [],
                default => '',
            };
        }
        $sample = ['text' => ['heading' => 'A heading', 'body' => 'Write something about your venue here.'], 'quote' => ['body' => 'A short, lovely thing a guest said.', 'author' => 'A guest'], 'gallery' => ['heading' => 'Gallery'],
            'events' => ['heading' => 'Upcoming events'], 'button' => ['label' => 'See the menu', 'target' => 'menu'], 'faq' => ['heading' => 'Good to know', 'items' => [['q' => 'Do I need to book?', 'a' => 'Walk-ins are welcome; booking is best at weekends.']]],
            'highlights' => ['items' => [['title' => 'A highlight', 'text' => 'A short line about it.']]], 'offers' => ['heading' => 'Offers and specials', 'items' => [['tag' => 'New', 'title' => 'An offer', 'text' => 'What guests get.']]],
            'testimonials' => ['heading' => 'What guests say', 'items' => [['quote' => 'Something a real guest said.', 'name' => 'A guest']]], 'cta_banner' => ['heading' => 'Ready when you are', 'label' => 'Order online', 'target' => 'order'],
            'contact_info' => ['heading' => 'Find us'], 'image_text' => ['heading' => 'A heading', 'body' => 'Write something about your venue here.']];

        return ($sample[$type] ?? []) + $out;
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
