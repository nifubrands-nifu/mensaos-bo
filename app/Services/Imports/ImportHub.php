<?php

namespace App\Services\Imports;

use App\Models\ConfigEntry;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ConfigService;
use App\Services\CustomerService;
use App\Services\PriceListService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use App\Services\SupplierPriceService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master data imports (Administration > Imports): products (menu items), stock items, recipes, customers, supplier price lists and menu price lists.
 * One CSV per import, a template for each, and a preview that is the real import run inside a transaction and rolled back, so the preview can never
 * disagree with what Apply does. A bad row is reported and skipped; the good rows still go in. Everything is written through the same services the
 * screens use, so every rule, permission and audit entry of those screens applies.
 */
class ImportHub
{
    public const MAX_ROWS = 20000;

    public const MAX_BYTES = 5242880;

    public const TYPES = [
        'products' => ['label' => 'Products (menu items)', 'perm' => 'config.edit', 'columns' => ['sku', 'name', 'category', 'course', 'description', 'barcode', 'allergens', 'is_weighed'],
            'sample' => [['ITM-0001', 'Lemon cake', 'Desserts', 'Dessert', 'Fresh lemon sponge', '', 'gluten, eggs', 'no']],
            'help' => 'One row per menu item. A category that does not exist yet is created at the top level. Prices come from the menu price list import. Tick "update existing" to change items that are already there (blank cells leave a field as it is).'],
        'items' => ['label' => 'Items (stock items / ingredients)', 'perm' => 'purchasing.manage', 'columns' => ['code', 'name', 'unit', 'reorder_level', 'quick_code'],
            'sample' => [['FLOUR-01', 'Flour, white', 'kg', '20', ''], ['EGG-01', 'Eggs, tray of 30', 'each', '5', '']],
            'help' => 'Units: each, kg, g, l, ml, case, bottle, pack. A blank code gets the next one. Existing codes are skipped, or updated when "update existing" is ticked.'],
        'recipes' => ['label' => 'Recipes', 'perm' => 'purchasing.manage', 'columns' => ['sku', 'ingredient_code', 'qty', 'size', 'prep', 'cook', 'pack'],
            'sample' => [['ITM-0001', 'FLOUR-01', '0.2', '', '10', '25', ''], ['ITM-0001', 'EGG-01', '0.1', '', '', '', '']],
            'help' => 'One row per ingredient line; rows with the same sku make one recipe. qty is the stock unit used per item sold. size, prep (minutes), cook (minutes) and pack (yes) are optional. The recipe of a sku is replaced as a new version from today.'],
        'customers' => ['label' => 'Customers', 'perm' => 'customers.manage', 'columns' => CustomerService::IMPORT_COLUMNS,
            'sample' => [['Amina Yusuf', 'person', '0712345678', 'amina@example.com', 'en', '', 'Prefers a window table'], ['Savanna Ltd', 'company', '0202000111', 'accounts@savanna.example', 'en', '', '']],
            'help' => 'Type is person or company. A phone or email that already belongs to a customer is skipped, so running a file twice is safe.'],
        'supplier_prices' => ['label' => 'Supplier price list', 'perm' => 'purchasing.manage', 'columns' => ['item_code', 'price', 'min_qty', 'supplier_code'],
            'sample' => [['FLOUR-01', '95.50', '1', 'FL-25'], ['EGG-01', '620', '', '']],
            'help' => 'Choose the supplier, a name and the date it applies from. item_code is a stock item code; min_qty and supplier_code are optional.'],
        'menu_prices' => ['label' => 'Menu price list', 'perm' => 'config.edit', 'columns' => ['sku', 'size', 'price'],
            'sample' => [['ITM-0001', '', '450'], ['latte', 'Large', '320.50']],
            'help' => 'Choose the price list. Rows are added to the list or change the price already there; items not in the file keep their price. Leave size blank for items with no sizes.'],
    ];

    public function __construct(private readonly ConfigService $config, private readonly CustomerService $customers, private readonly PurchasingService $purchasing, private readonly RecipeService $recipes,
        private readonly SupplierPriceService $supplierPrices, private readonly PriceListService $priceLists) {}

    public static function template(string $type): string
    {
        $t = self::TYPES[$type] ?? throw new ApiError('Unknown import.', 'UNKNOWN_IMPORT', 404);
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $t['columns'], ',', '"', '');
        foreach ($t['sample'] as $r) {
            fputcsv($out, $r, ',', '"', '');
        }
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);
    }

    /** @return array{head: list<string>, rows: list<array{line: int, cells: array<string, string>}>} */
    public static function parse(string $csv, array $need): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (strlen($csv) > self::MAX_BYTES) {
            throw new ApiError('The file is over '.(self::MAX_BYTES / 1048576).' MB.', 'FILE_SIZE', 422);
        }
        $first = strtok($csv, "\n") ?: '';
        $delim = collect([',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")])->sortDesc()->keys()->first();
        $h = fopen('php://temp', 'r+');
        fwrite($h, $csv);
        rewind($h);
        $head = array_map(fn ($x) => strtolower(trim((string) $x)), fgetcsv($h, 0, $delim, '"', '') ?: []);
        foreach ($need as $col) {
            if (! in_array($col, $head, true)) {
                throw new ApiError('The first row must name the columns, including "'.$col.'". Download the template to see them.', 'BAD_FILE', 422);
            }
        }
        $rows = [];
        $line = 1;
        while (($r = fgetcsv($h, 0, $delim, '"', '')) !== false) {
            $line++;
            if ($r === [null] || implode('', array_map('trim', $r)) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new ApiError('At most '.self::MAX_ROWS.' rows at a time. Split the file.', 'TOO_MANY_ROWS', 422);
            }
            $rows[] = ['line' => $line, 'cells' => array_combine($head, array_map('trim', array_pad(array_slice($r, 0, count($head)), count($head), '')))];
        }

        return ['head' => $head, 'rows' => $rows];
    }

    /**
     * @param  array<string, mixed>  $opts  update (bool), supplier_id, name, effective_from, price_list
     * @return array{rows: list<array{line: int|string, status: string, what: string, note: string}>, counts: array<string, int>}
     */
    public function run(User $by, string $type, string $csv, array $opts, bool $apply): array
    {
        $t = self::TYPES[$type] ?? throw new ApiError('Unknown import.', 'UNKNOWN_IMPORT', 404);
        if (! $by->allows($t['perm'])) {
            throw new ApiError('You may not run this import.', 'FORBIDDEN', 403);
        }
        DB::beginTransaction();
        try {
            $rows = $this->{'do_'.$type}($by, $csv, $opts);
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $counts = ['new' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        foreach ($rows as $r) {
            $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    private static function msg(\Throwable $e): string
    {
        return $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage();
    }

    private static function yes(string $v): bool
    {
        return in_array(strtolower($v), ['1', 'yes', 'y', 'true', 'x'], true);
    }

    private function do_products(User $by, string $csv, array $o): array
    {
        $p = self::parse($csv, ['sku', 'name']);
        $cats = ConfigEntry::where('entity', 'category')->get();
        $byKey = [];
        foreach ($cats as $c) {
            $byKey[mb_strtolower($c->code)] = $c->code;
            $byKey[mb_strtolower($c->name)] = $c->code;
        }
        $out = [];
        $seen = [];
        foreach ($p['rows'] as ['line' => $n, 'cells' => $c]) {
            try {
                $code = strtoupper(substr(trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $c['sku']), '-'), 0, 40));
                if ($code === '' || $c['name'] === '') {
                    throw new ApiError('sku and name are both needed.', 'BAD_ROW', 422);
                }
                if (isset($seen[$code])) {
                    throw new ApiError("$code is on line {$seen[$code]} too.", 'BAD_ROW', 422);
                }
                $seen[$code] = $n;
                $in = ['code' => $code, 'name' => $c['name']];
                if (! $e0 = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first()) {   // a new item needs a place that makes it
                    $in['production_place'] = $this->defaultProductionPlace($by);
                }
                if (($c['category'] ?? '') !== '') {
                    $cl = [];
                    foreach (preg_split('/\s*[|\/]\s*/', $c['category']) as $cn) {
                        $k = mb_strtolower($cn);
                        if (! isset($byKey[$k])) {
                            $new = $this->config->save($by, 'category', null, ['code' => strtoupper(substr(trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $cn), '-'), 0, 40)) ?: null, 'name' => $cn]);
                            $byKey[$k] = $new->code;
                        }
                        $cl[] = $byKey[$k];
                    }
                    $in['categories'] = $cl;
                }
                foreach (['course', 'description', 'barcode', 'allergens'] as $f) {
                    if (($c[$f] ?? '') !== '') {
                        $in[$f] = $c[$f];
                    }
                }
                if (($c['is_weighed'] ?? '') !== '') {
                    $in['is_weighed'] = self::yes($c['is_weighed']);
                }
                $e = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first();
                if ($e && empty($o['update'])) {
                    $out[] = ['line' => $n, 'status' => 'skip', 'what' => "$code {$c['name']}", 'note' => 'Already exists.'];
                    continue;
                }
                $this->config->save($by, 'item', $e, $e ? array_merge(['code' => $e->code, 'name' => $e->name], (array) ($e->data ?? []), $in) : $in);
                $out[] = ['line' => $n, 'status' => $e ? 'update' : 'new', 'what' => "$code {$c['name']}", 'note' => ''];
            } catch (\Throwable $ex) {
                $out[] = ['line' => $n, 'status' => 'error', 'what' => $c['sku'].' '.$c['name'], 'note' => self::msg($ex)];
            }
        }

        return $out;
    }

    /** The first active production place; a shop with none yet gets a "Counter" so imported products can be sold. */
    private function defaultProductionPlace(User $by): string
    {
        $pp = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->orderBy('id')->first();

        return $pp?->code ?? $this->config->save($by, 'production_place', null, ['code' => 'COUNTER', 'name' => 'Counter', 'type' => 'kitchen'])->code;
    }

    private function do_items(User $by, string $csv, array $o): array
    {
        $p = self::parse($csv, ['name', 'unit']);
        $out = [];
        foreach ($p['rows'] as ['line' => $n, 'cells' => $c]) {
            $code = strtoupper($c['code'] ?? '');
            try {
                $e = $code !== '' ? StockItem::where('code', $code)->first() : null;
                if ($e && empty($o['update'])) {
                    $out[] = ['line' => $n, 'status' => 'skip', 'what' => "$code {$c['name']}", 'note' => 'Already exists.'];
                    continue;
                }
                $in = ['code' => $code, 'name' => $c['name'], 'unit' => strtolower($c['unit']), 'reorder_level' => $c['reorder_level'] ?? '', 'quick_code' => $c['quick_code'] ?? ''];
                if ($e) {
                    $in += ['is_active' => $e->is_active];
                }
                $saved = $this->purchasing->saveStockItem($by, $e, $in);
                $out[] = ['line' => $n, 'status' => $e ? 'update' : 'new', 'what' => $saved->code.' '.$saved->name, 'note' => ''];
            } catch (\Throwable $ex) {
                $out[] = ['line' => $n, 'status' => 'error', 'what' => trim($code.' '.($c['name'] ?? '')), 'note' => self::msg($ex)];
            }
        }

        return $out;
    }

    private function do_recipes(User $by, string $csv, array $o): array
    {
        $p = self::parse($csv, ['sku', 'ingredient_code', 'qty']);
        $groups = [];
        foreach ($p['rows'] as $r) {
            $groups[mb_strtolower($r['cells']['sku'])][] = $r;
        }
        $out = [];
        foreach ($groups as $rows) {
            $sku = $rows[0]['cells']['sku'];
            $lines = [];
            foreach ($rows as ['cells' => $c]) {
                $parts = [strtoupper($c['ingredient_code']), $c['qty']];
                $size = $c['size'] ?? '';
                $tokens = [];
                ($c['prep'] ?? '') !== '' && $tokens[] = 'prep='.$c['prep'];
                ($c['cook'] ?? '') !== '' && $tokens[] = 'cook='.$c['cook'];
                self::yes($c['pack'] ?? '') && $tokens[] = 'pack';
                if ($size !== '' || $tokens) {
                    $parts[] = $size;
                    $parts = array_merge($parts, $tokens);
                }
                $lines[] = implode(', ', $parts);
            }
            try {
                $this->recipes->save($by, $sku, implode("\n", $lines), now()->toDateString(), 'Imported from a file');
                $out[] = ['line' => $rows[0]['line'], 'status' => 'update', 'what' => "$sku, ".count($lines).' ingredient'.(count($lines) === 1 ? '' : 's'), 'note' => ''];
            } catch (\Throwable $ex) {
                $out[] = ['line' => $rows[0]['line'], 'status' => 'error', 'what' => $sku, 'note' => self::msg($ex)];
            }
        }

        return $out;
    }

    private function do_customers(User $by, string $csv, array $o): array
    {
        $prev = $this->customers->importPreview($by, $csv);
        $res = $this->customers->importApply($by, $csv);   // re-checks first; rolled back by run() when this is only a preview
        unset($res);

        return array_map(fn ($r) => ['line' => $r['line'], 'status' => $r['status'] === 'new' ? 'new' : 'skip', 'what' => $r['data']['display_name'] ?? '', 'note' => $r['message'] ?? ''], $prev['rows']);
    }

    private function do_supplier_prices(User $by, string $csv, array $o): array
    {
        $supplier = Supplier::find((int) ($o['supplier_id'] ?? 0));
        if (! $supplier) {
            throw new ApiError('Choose the supplier.', 'BAD_FILE', 422);
        }
        $name = trim((string) ($o['name'] ?? '')) ?: $supplier->name.' prices '.now()->format('d M Y');
        try {
            $r = $this->supplierPrices->import($by, $supplier->id, $name, $o['effective_from'] ?? now()->toDateString(), $csv);
        } catch (ValidationException $e) {
            return [['line' => '-', 'status' => 'error', 'what' => $supplier->name, 'note' => self::msg($e)]];
        }

        return [['line' => '-', 'status' => 'new', 'what' => $name, 'note' => ($r['added'] ?? 0).' added, '.($r['changed'] ?? 0).' changed, '.($r['removed'] ?? 0).' removed']];
    }

    private function do_menu_prices(User $by, string $csv, array $o): array
    {
        $list = ConfigEntry::where('entity', 'price_list')->where('code', (string) ($o['price_list'] ?? ''))->first() ?? throw new ApiError('Choose the price list.', 'BAD_FILE', 422);
        $p = self::parse($csv, ['sku', 'price']);
        $text = collect($p['rows'])->map(fn ($r) => $r['cells']['sku'].', '.($r['cells']['size'] ?? '').', '.$r['cells']['price'])->implode("\n");
        [$new, $errors] = $this->priceLists->parse($text);
        [$have] = $this->priceLists->parse($this->priceLists->toText($list));
        $out = [];
        foreach ($errors as $n => $e) {
            $out[] = ['line' => $n + 1, 'status' => 'error', 'what' => '', 'note' => $e];
        }
        $merged = $have;
        $i = 0;
        foreach ($new as $k => $row) {
            $i++;
            $was = $have[$k]['price'] ?? null;
            $label = $row['sku'].($row['size'] !== '' ? " ({$row['size']})" : '');
            if ($was !== null && abs($was - $row['price']) < 0.005) {
                $out[] = ['line' => $i + 1, 'status' => 'skip', 'what' => $label, 'note' => 'Same price already.'];
                continue;
            }
            $merged[$k] = $row;
            $out[] = ['line' => $i + 1, 'status' => $was === null ? 'new' : 'update', 'what' => $label, 'note' => $was === null ? $row['price'] : $was.' → '.$row['price']];
        }
        $this->priceLists->save($by, $list, collect($merged)->map(fn ($r) => $r['sku'].', '.$r['size'].', '.$r['price'])->implode("\n"));

        return $out;
    }
}
