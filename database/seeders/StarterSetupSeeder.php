<?php

namespace Database\Seeders;

use App\Models\ConfigEntry;
use App\Models\PosRoleTemplate;
use App\Models\User;
use App\Services\PosPermissions;
use App\Services\PosPin;
use Illuminate\Database\Seeder;

/**
 * The starter set-up of a new restaurant: floor, menu, production places, price list, quick menus and the first till users.
 * It lives HERE, in the Back Office, and reaches the tills through the normal sync; the POS seeds nothing of its own.
 * Idempotent: it only runs on a Back Office that has no menu items yet, and changes nothing that already exists.
 *
 * The demo PINs are for LOCAL DEVELOPMENT ONLY. Change them (Administration > Users) before the first real service.
 */
class StarterSetupSeeder extends Seeder
{
    public const STAFF = ['Kerry' => ['manager', '2468'], 'James' => ['server', '2345'], 'Eugene' => ['server', '3456'], 'Lily' => ['server', '4567']];

    private const SERVER_RIGHTS = ['F_CHO', 'F_ID', 'F_CLOR', 'PAYMENT_TAKE', 'CASH_OPEN_TILL', 'KITCHEN_VIEW', 'RESERVATION_MANAGE', 'DELIVERY_MANAGE', 'DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_PACK', 'DELIVERY_DRIVER', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_DRIVER_SELF_ASSIGN'];

    private int $listPrices = 0;

    /** A generated placeholder picture (colour tile with the item's initial). Real photos replace it on the item's edit page. */
    private function tile(string $name, int $n): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! ($by = User::query()->orderBy('id')->first())) {
            return null;
        }
        try {
            $palette = [[196, 90, 60], [60, 130, 110], [200, 150, 50], [90, 100, 170], [160, 70, 110], [70, 140, 170]];
            [$r, $g, $b] = $palette[$n % count($palette)];
            $im = imagecreatetruecolor(400, 300);
            for ($y = 0; $y < 300; $y++) {
                $f = $y / 300;
                imagefilledrectangle($im, 0, $y, 400, $y, imagecolorallocate($im, (int) ($r * (1 - $f * .35)), (int) ($g * (1 - $f * .35)), (int) ($b * (1 - $f * .35))));
            }
            $white = imagecolorallocate($im, 255, 255, 255);
            $letter = strtoupper(substr(trim($name), 0, 1)) ?: '?';
            imagefilledellipse($im, 200, 150, 150, 150, imagecolorallocatealpha($im, 255, 255, 255, 100));
            imagestring($im, 5, 196, 143, $letter, $white);
            ob_start();
            imagejpeg($im, null, 85);
            $bytes = (string) ob_get_clean();

            return app(\App\Services\MenuImageService::class)->fromBytes($by, $bytes);
        } catch (\Throwable) {
            return null;
        }
    }

    public function run(): void
    {
        if (ConfigEntry::where('entity', 'item')->exists()) {
            return;
        }
        $this->places();
        $this->devices();
        $this->floor();
        $this->menu();
        $this->staff();
    }

    private function put(string $entity, string $code, string $name, array $data): void
    {
        ConfigEntry::updateOrCreate(['entity' => $entity, 'code' => strtoupper($code)], ['name' => $name, 'data' => $data, 'is_active' => true]);
    }

    private function places(): void
    {
        $this->put('production_place', 'KITCHEN', 'Kitchen', ['type' => 'kitchen', 'kds_station' => true, 'capacity' => 4]);
        $this->put('production_place', 'BAR', 'Bar', ['type' => 'bar', 'kds_station' => true, 'capacity' => 3]);
        $this->put('production_place', 'COUNTER', 'Counter (not prepared)', ['type' => 'other', 'capacity' => 10]);   // services, gift cards and fees: they are not made anywhere, but every item still names a place
    }

    /**
     * Starter devices so a new till has somewhere to print from the first minute: virtual printers that write to a folder, set up as the receipt printer and
     * the kitchen and bar printers, and linked to the production places. Replace each with the real printer (Tools > Devices & printers): set the driver and
     * IP address, and the till picks the change up at once.
     */
    private function devices(): void
    {
        $this->put('device', 'RECEIPT-1', 'Receipt printer', ['type' => 'printer', 'driver' => 'file', 'roles' => ['receipt_printer'], 'paper_chars' => 42, 'note' => 'Starter virtual printer: replace with the real one']);
        $this->put('device', 'KITCHEN-1', 'Kitchen printer', ['type' => 'printer', 'driver' => 'file', 'roles' => ['kitchen_printer'], 'paper_chars' => 42, 'note' => 'Starter virtual printer: replace with the real one']);
        $this->put('device', 'BAR-1', 'Bar printer', ['type' => 'printer', 'driver' => 'file', 'paper_chars' => 42, 'note' => 'Starter virtual printer: replace with the real one']);
        $this->put('place_setup', 'PPS-RECEIPT', 'Receipt printer', ['target' => 'receipt', 'printer' => 'RECEIPT-1']);
        $this->put('place_setup', 'PPS-KITCHEN', 'Kitchen', ['target' => 'place', 'place' => 'KITCHEN', 'printer' => 'KITCHEN-1']);
        $this->put('place_setup', 'PPS-BAR', 'Bar', ['target' => 'place', 'place' => 'BAR', 'printer' => 'BAR-1']);
    }

    /** The demo floor: a Bar (tables 1-14), a Terrace (21-26) and the Main Restaurant (31-40). */
    private function floor(): void
    {
        foreach ([['BAR-AREA', 'Bar', 1, 14, 2, 'square'], ['TERRACE', 'Terrace', 21, 6, 4, 'circle'], ['MAIN', 'Main Restaurant', 31, 10, 4, 'square']] as [$code, $name, $first, $count, $seats, $shape]) {
            $this->put('floor_section', $code, $name, ['table_prefix' => '', 'first_number' => $first, 'table_count' => $count, 'number_width' => 0, 'seats' => $seats, 'shape' => $shape]);
        }
    }

    private function menu(): void
    {
        $m = json_decode((string) file_get_contents(database_path('seeders/starter/menu.json')), true);
        foreach ($m['price_lists'] as $pl) {
            $this->put('price_list', $pl['code'], $pl['name'], ['is_default' => (bool) ($pl['default'] ?? false), 'priority' => (int) ($pl['priority'] ?? 0)]);
        }
        foreach ($m['size_scales'] as $s) {
            $this->put('size_scale', $s['code'], $s['name'], ['sizes' => implode("\n", array_map(fn ($x) => $x['name'].(! empty($x['default']) ? '*' : ''), $s['sizes']))]);
        }
        foreach ($m['modifier_groups'] as $g) {
            $opts = implode("\n", array_map(fn ($o) => $o['name'].' | '.($o['price'] ?? 0).(! empty($o['default']) || ! empty($o['place']) ? ' | '.(! empty($o['default']) ? 'default' : '') : '').(! empty($o['place']) ? ' | '.$o['place'] : ''), $g['options']));
            $this->put('modifier_group', $g['code'], $g['title'], ['min_select' => (int) ($g['min'] ?? 0), 'max_select' => $g['max'] ?? null, 'production_mode' => 'with_item', 'options' => $opts]);
        }

        // Categories (the menu tree) and which items sit in which.
        $inCategory = [];
        $pos = 0;
        $walk = function (array $nodes, ?string $parent) use (&$walk, &$inCategory, &$pos) {
            foreach ($nodes as $n) {
                if (isset($n['item'])) {
                    continue;   // an item at the top level has no category
                }
                $code = strtoupper($n['code']);
                $this->put('category', $code, $n['name'], array_filter(['parent' => $parent, 'position' => $pos++, 'color' => $n['color'] ?? null, 'is_light' => ! empty($n['light'])], fn ($v) => $v !== null));
                foreach ($n['items'] ?? [] as $sku) {
                    $inCategory[$sku][] = $code;
                }
                $walk($n['children'] ?? [], $code);
            }
        };
        $walk($m['tree'], null);

        $courses = ['Right away', 'Starters', 'Main', 'Dessert', 'Beverages'];
        foreach ($m['items'] as $n => $i) {
            $drink = ($i['course'] ?? '') === 'Beverages';
            $data = array_filter([
                'categories' => $inCategory[$i['sku']] ?? [], 'position' => $n, 'course' => in_array($i['course'] ?? '', $courses, true) ? $i['course'] : 'Right away',
                'description' => $i['description'] ?? null, 'icon' => $i['icon'] ?? null, 'allergens' => isset($i['allergens']) ? implode(', ', (array) $i['allergens']) : null,
                'size_scale' => isset($i['size_scale']) ? strtoupper($i['size_scale']) : null, 'modifier_groups' => array_map('strtoupper', $i['modifier_groups'] ?? []),
                'production_place' => in_array($i['course'] ?? '', ['Services', 'Gift Cards', 'Fees'], true) ? 'COUNTER' : ($drink ? 'BAR' : 'KITCHEN'),
                'is_weighed' => ! empty($i['weighed']), 'is_splittable' => ! empty($i['splittable']),
            ], fn ($v) => $v !== null && $v !== [] && $v !== false);
            if ($n % 3 === 0 && ($pic = $this->tile($i['name'], $n))) {
                $data['image'] = $pic;
            }
            $this->put('item', $i['sku'], $i['name'], $data);
            foreach ($i['prices'] as $list => $price) {
                foreach (is_array($price) ? $price : ['' => $price] as $size => $p) {
                    $this->put('list_price', 'LP-'.str_pad((string) ++$this->listPrices, 5, '0', STR_PAD_LEFT), $i['sku'].($size !== '' ? ' '.$size : ''), ['price_list' => strtoupper($list), 'sku' => strtoupper($i['sku']), 'size' => (string) $size, 'price' => (float) $p]);
                }
            }
        }
        foreach ($m['quick_menus'] as $n => $q) {
            $this->put('quick_menu', $q['code'], $q['name'], ['position' => $n, 'items' => array_map('strtoupper', $q['items'])]);
        }
    }

    /** Till users for local development: they sign in with a PIN on the POS. */
    private function staff(): void
    {
        PosPermissions::ensureOwner();
        $templates = [
            'manager' => PosRoleTemplate::firstOrCreate(['code' => 'MANAGER'], ['name' => 'Manager', 'pos_role' => 'manager', 'permissions' => array_values(PosPermissions::allCodes()), 'denied' => [], 'is_active' => true, 'is_system' => false]),
            'server' => PosRoleTemplate::firstOrCreate(['code' => 'SERVER'], ['name' => 'Server', 'pos_role' => 'server', 'permissions' => self::SERVER_RIGHTS, 'denied' => [], 'is_active' => true, 'is_system' => false]),
        ];
        foreach (self::STAFF as $name => [$role, $pin]) {
            $email = strtolower($name).'@till.local';
            if (User::where('email', $email)->exists()) {
                continue;
            }
            User::create(['name' => $name, 'email' => $email, 'password' => bin2hex(random_bytes(12)), 'role' => 'staff', 'all_sites' => true, 'is_active' => true, 'bo_access' => false, 'pos_access' => true,
                'pos_role_template_id' => $templates[$role]->id] + PosPin::make($pin));
        }
    }
}
