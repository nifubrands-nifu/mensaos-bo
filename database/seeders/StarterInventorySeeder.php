<?php

namespace Database\Seeders;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use App\Services\ProductionService;
use App\Services\RecipeService;
use App\Services\SiteStorages;
use App\Services\StorageTransferService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Stock for the starter menu, so a sale can be watched taking stock out: ingredients, semi-finished items (dough, sauces, patties, coleslaw, cooked
 * brisket) made by production recipes, a recipe for every dish and drink (pizza sizes, burger, desserts, drinks, items sold by weight), and what each
 * modifier option uses. For every site it books opening stock into the main store, makes the semi-finished items, and issues stock to the kitchen
 * and the bar, which are the storages sales come out of. Only master data is created when there is no site yet. Safe to run again.
 */
class StarterInventorySeeder extends Seeder
{
    /** @var list<string> */
    public array $failures = [];

    private const GROUPS = ['MEAT' => 'Meat & Fish', 'PROD' => 'Produce', 'DAIRY' => 'Dairy & Eggs', 'DRY' => 'Dry goods', 'BEV' => 'Beverages', 'SPIRIT' => 'Spirits & Wine', 'SEMI' => 'Semi-finished'];

    /** code, name, unit, group, cost in cents per unit, opening quantity in the main store */
    private const RAW = [
        ['FLOU', 'Wheat flour', 'kg', 'DRY', 12000, 300], ['YEAST', 'Yeast', 'kg', 'DRY', 60000, 5], ['OIL', 'Cooking oil', 'l', 'DRY', 32000, 60], ['SALT', 'Salt', 'kg', 'DRY', 4000, 20],
        ['SUGA', 'Sugar', 'kg', 'DRY', 16000, 60], ['HONEY', 'Honey', 'kg', 'DRY', 90000, 8], ['BUNS', 'Burger buns', 'each', 'DRY', 1500, 400], ['BARL', 'Barley coffee (roasted)', 'kg', 'DRY', 90000, 10],
        ['ROSE', 'Rose tea leaves', 'kg', 'DRY', 180000, 3], ['SPIC', 'Mixed spice', 'kg', 'DRY', 200000, 1], ['MAYO', 'Mayonnaise', 'kg', 'DRY', 38000, 15], ['MUST', 'Mustard', 'kg', 'DRY', 30000, 6],
        ['KETC', 'Ketchup', 'kg', 'DRY', 25000, 12],
        ['BUTT', 'Butter', 'kg', 'DAIRY', 90000, 20], ['EGG1', 'Eggs', 'each', 'DAIRY', 1800, 300], ['CHSE', 'Mozzarella', 'kg', 'DAIRY', 120000, 60], ['CHED', 'Cheddar', 'kg', 'DAIRY', 135000, 15],
        ['PARM', 'Parmesan', 'kg', 'DAIRY', 220000, 8], ['CREA', 'Fresh cream', 'l', 'DAIRY', 45000, 20], ['MILK', 'Milk', 'l', 'DAIRY', 7500, 40], ['GMILK', 'Goat milk', 'l', 'DAIRY', 12000, 40],
        ['SGMK', 'Sour goat milk', 'l', 'DAIRY', 14000, 30],
        ['TOMA', 'Tomatoes', 'kg', 'PROD', 9000, 120], ['ONIO', 'Onions', 'kg', 'PROD', 8000, 60], ['POTA', 'Potatoes', 'kg', 'PROD', 7000, 100], ['BASIL', 'Basil', 'kg', 'PROD', 90000, 3],
        ['CABB', 'Cabbage', 'kg', 'PROD', 6000, 40], ['CARR', 'Carrots', 'kg', 'PROD', 7000, 25], ['VEGM', 'Mixed vegetables', 'kg', 'PROD', 12000, 50], ['SALM', 'Salad mix', 'kg', 'PROD', 25000, 40],
        ['LEMO', 'Lemons', 'each', 'PROD', 2000, 80], ['BERR', 'Berries', 'kg', 'PROD', 60000, 15],
        ['PEPP', 'Pepperoni', 'kg', 'MEAT', 180000, 20], ['BEEFM', 'Beef mince', 'kg', 'MEAT', 70000, 80], ['BEEF', 'Beef (rump)', 'kg', 'MEAT', 78000, 60], ['BRIS', 'Beef brisket (raw)', 'kg', 'MEAT', 72000, 60],
        ['RIBS', 'Pork ribs', 'kg', 'MEAT', 85000, 50], ['LAMB', 'Lamb chops', 'kg', 'MEAT', 110000, 40], ['CHKN', 'Chicken (whole)', 'kg', 'MEAT', 42000, 60], ['FISH', 'Tilapia fillet', 'kg', 'MEAT', 68000, 30],
        ['CLAM', 'Clams', 'kg', 'MEAT', 95000, 15],
        ['ALE', 'Craft ale (bottle)', 'each', 'BEV', 18000, 240], ['BWINE', 'Berry wine (bottle)', 'each', 'SPIRIT', 90000, 36], ['BLWIN', 'Blackberry wine (bottle)', 'each', 'SPIRIT', 95000, 36],
    ];

    /** code, name, unit, ingredients of one batch, what one batch makes, how much to make for each site */
    private const SEMI = [
        ['DOUGH', 'Pizza dough', 'kg', "FLOU, 6\nYEAST, 0.1\nOIL, 0.3\nSALT, 0.1", 8, 40],
        ['TSAUCE', 'Tomato sauce (house)', 'kg', "TOMA, 12\nONIO, 2\nOIL, 0.5\nSUGA, 0.2\nSALT, 0.1", 10, 30],
        ['BBQS', 'BBQ sauce', 'kg', "KETC, 4\nSUGA, 1\nMUST, 0.5\nHONEY, 0.5", 5, 10],
        ['PATTY', 'Beef patty (formed)', 'each', "BEEFM, 9\nONIO, 0.5\nSALT, 0.1", 50, 150],
        ['COLE', 'Coleslaw (prepared)', 'kg', "CABB, 8\nCARR, 2\nMAYO, 2", 11, 22],
        ['BRISC', 'Smoked brisket (cooked)', 'kg', 'BRIS, 10', 6, 24],
    ];

    /** Pizza lines for the three sizes: code, quantities for 30, 45 and 60 cm. */
    private static function sized(array $rows): string
    {
        $out = [];
        foreach (['30 cm', '45 cm', '60 cm'] as $i => $size) {
            foreach ($rows as [$code, $q]) {
                $out[] = $code.', '.$q[$i].', '.$size;
            }
        }

        return implode("\n", $out);
    }

    /** @return array<string, string> menu SKU => recipe text */
    private static function recipes(): array
    {
        return [
            'margherita-pizza' => self::sized([['DOUGH', [0.15, 0.25, 0.4]], ['TSAUCE', [0.06, 0.09, 0.14]], ['CHSE', [0.10, 0.16, 0.26]], ['BASIL', [0.003, 0.004, 0.006]]]),
            'pepperoni-pizza' => self::sized([['DOUGH', [0.15, 0.25, 0.4]], ['TSAUCE', [0.06, 0.09, 0.14]], ['CHSE', [0.08, 0.13, 0.21]], ['PEPP', [0.04, 0.07, 0.11]]]),
            'bbq-pizza' => self::sized([['DOUGH', [0.15, 0.25, 0.4]], ['BBQS', [0.05, 0.08, 0.12]], ['CHSE', [0.08, 0.13, 0.21]], ['CHKN', [0.06, 0.10, 0.16]]]),
            'four-cheese-pizza' => self::sized([['DOUGH', [0.15, 0.25, 0.4]], ['TSAUCE', [0.05, 0.08, 0.12]], ['CHSE', [0.07, 0.11, 0.18]], ['CHED', [0.03, 0.05, 0.08]], ['PARM', [0.02, 0.03, 0.05]]]),
            'herb-roasted-ribs' => "RIBS, 0.45, cook=20\nPOTA, 0.2, prep=10\nOIL, 0.02\nONIO, 0.02",
            'grilled-chops' => "LAMB, 0.35, cook=18\nVEGM, 0.15\nOIL, 0.02",
            'clam-chowder' => "CLAM, 0.12\nPOTA, 0.1, prep=10\nCREA, 0.08\nONIO, 0.03",
            'coleslaw' => 'COLE, 0.12',
            'smoked-brisket' => "BRISC, 0.25\nPOTA, 0.15, prep=10",
            'charred-flatbread' => "DOUGH, 0.12\nOIL, 0.01\nBASIL, 0.002",
            'roasted-vegetables' => "VEGM, 0.25\nOIL, 0.02",
            'wood-fired-chicken' => "CHKN, 0.4, cook=20\nPOTA, 0.2, prep=10\nOIL, 0.02",
            'classic-burger' => "BUNS, 1, pack\nPATTY, 1\nONIO, 0.02\nMUST, 0.01\nKETC, 0.01",
            'gingerbread-cookies' => "FLOU, 0.04\nSUGA, 0.02\nBUTT, 0.02\nSPIC, 0.002\nHONEY, 0.01",
            'lemon-cake' => "FLOU, 0.06\nSUGA, 0.05\nBUTT, 0.04\nEGG1, 1\nLEMO, 0.5",
            'berry-tart' => "FLOU, 0.05\nBUTT, 0.04\nBERR, 0.08\nCREA, 0.03\nSUGA, 0.02",
            'honey-cookies' => "FLOU, 0.04\nHONEY, 0.02\nBUTT, 0.02",
            'craft-ale' => 'ALE, 1',
            'berry-wine' => 'BWINE, 0.2',
            'blackberry-wine' => 'BLWIN, 0.2',
            'goats-milk' => 'GMILK, 0.25',
            'sour-goats-milk' => 'SGMK, 0.25',
            'rose-tea' => "ROSE, 0.004\nSUGA, 0.01",
            'dusk-rose-tea' => "ROSE, 0.004\nHONEY, 0.015",
            'barley-coffee' => "BARL, 0.012, Small\nBARL, 0.018, Medium\nBARL, 0.024, Large",
            'salad-by-weight' => 'SALM, 1',
            'steak-by-weight' => 'BEEF, 1',
        ];
    }

    /** What the choices use (Option | stock code | quantity per portion), by modifier group code. */
    private const MODIFIER_STOCK = [
        'toppings' => "Cheddar | CHED | 0.03\nParmesan | PARM | 0.02\nBasil | BASIL | 0.005\nTomatoes | TOMA | 0.04",
        'crust' => 'Stuffed crust | CHSE | 0.06',
        'drink-pairing' => "Craft ale | ALE | 1\nBerry wine glass | BWINE | 0.2",
        'burger-ingredients' => "Beef patty | PATTY | 1\nOnion | ONIO | 0.02\nMustard | MUST | 0.01\nKetchup | KETC | 0.01\nFish | FISH | 0.12\nMayonnaise | MAYO | 0.02",
    ];

    /** What goes from the main store to the kitchen and the bar after production: code => quantity. */
    private const KITCHEN = ['FLOU' => 20, 'SUGA' => 15, 'BUTT' => 8, 'EGG1' => 120, 'LEMO' => 30, 'BERR' => 6, 'HONEY' => 3, 'SPIC' => 0.5, 'OIL' => 10, 'BUNS' => 150, 'CHSE' => 25, 'CHED' => 6, 'PARM' => 3,
        'PEPP' => 8, 'BASIL' => 1, 'CREA' => 8, 'POTA' => 40, 'ONIO' => 10, 'VEGM' => 20, 'SALM' => 15, 'MUST' => 2, 'KETC' => 2, 'MAYO' => 3, 'RIBS' => 20, 'LAMB' => 15, 'CHKN' => 25, 'FISH' => 10, 'CLAM' => 6,
        'BEEF' => 20, 'DOUGH' => 20, 'TSAUCE' => 15, 'BBQS' => 4, 'PATTY' => 100, 'COLE' => 8, 'BRISC' => 12];

    private const BAR = ['ALE' => 120, 'BWINE' => 24, 'BLWIN' => 24, 'GMILK' => 25, 'SGMK' => 20, 'ROSE' => 2, 'BARL' => 5, 'HONEY' => 3, 'SUGA' => 8];

    public function run(): void
    {
        $owner = User::where('role', 'owner')->orderBy('id')->first() ?? User::orderBy('id')->first();
        if (! $owner) {
            return;
        }
        $this->master($owner);
        foreach (Site::where('is_active', true)->orderBy('id')->get() as $site) {
            $this->stockSite($owner, $site);
        }
        foreach ($this->failures as $f) {
            $this->command?->warn($f);
        }
    }

    /** Stock items, production recipes, dish recipes and what the modifier options use. Needs the starter menu. */
    public function master(User $owner): void
    {
        if (! ConfigEntry::where('entity', 'item')->exists()) {
            return;
        }
        $group = [];
        foreach (self::GROUPS as $code => $name) {
            $group[$code] = DB::table('stock_groups')->where('code', $code)->value('id')
                ?: DB::table('stock_groups')->insertGetId(['code' => $code, 'name' => $name, 'position' => count($group), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (self::RAW as [$code, $name, $unit, $g, $cost]) {
            StockItem::firstOrCreate(['code' => $code], ['name' => $name, 'unit' => $unit, 'item_type' => 'product', 'stock_group_id' => $group[$g], 'estimated_cost_cents' => $cost, 'reorder_level' => 5, 'is_active' => true]);
        }
        $rs = app(RecipeService::class);
        foreach (self::SEMI as [$code, $name, $unit, $text, $yield]) {
            $item = StockItem::firstOrCreate(['code' => $code], ['name' => $name, 'unit' => $unit, 'item_type' => 'semi_finished', 'stock_group_id' => $group['SEMI'], 'reorder_level' => 5, 'is_active' => true]);
            if (! $rs->versionOn('stock:'.$item->id)) {
                $this->safely("recipe of $name", fn () => $rs->saveStock($owner, $item, $text, $yield, null, 'Starter production recipe'));
            }
        }
        foreach (self::recipes() as $sku => $text) {
            $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [$sku])->first();
            if ($item && ! $rs->versionOn(RecipeService::key($item->code))) {
                $this->safely("recipe of $sku", fn () => $rs->save($owner, $item->code, $text, null, 'Starter recipe'));
            }
        }
        foreach (self::MODIFIER_STOCK as $code => $lines) {
            $g = ConfigEntry::where('entity', 'modifier_group')->whereRaw('lower(code) = ?', [$code])->first();
            if ($g && trim((string) ($g->data['stock_use'] ?? '')) === '') {
                $g->data = array_merge($g->data ?? [], ['stock_use' => $lines]);
                $g->save();
            }
        }
    }

    /** Opening stock in the main store, production of the semi-finished items, and stock issued to the kitchen and the bar. Once per site. */
    public function stockSite(User $owner, Site $site): void
    {
        SiteStorages::ensure($site);
        $main = Storage::where('site_id', $site->id)->where('is_default', true)->first();
        $kit = Storage::where('site_id', $site->id)->where('purpose', 'revenue')->where('kind', 'kitchen')->orderBy('id')->first();
        $bar = Storage::where('site_id', $site->id)->where('purpose', 'revenue')->where('kind', 'bar')->orderBy('id')->first();
        if (! $main || StockLedger::where('site_id', $site->id)->where('reason', 'Opening stock (starter)')->exists()) {
            return;
        }
        $items = StockItem::pluck('id', 'code');
        foreach (self::RAW as [$code, , , , $cost, $qty]) {
            isset($items[$code]) && StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $items[$code], 'qty' => $qty, 'unit_cost_cents' => $cost, 'type' => 'adjustment', 'reason' => 'Opening stock (starter)', 'user_id' => $owner->id]);
        }
        $prod = app(ProductionService::class);
        foreach (self::SEMI as [$code, $name, , , , $make]) {
            $item = isset($items[$code]) ? StockItem::find($items[$code]) : null;
            $item && $this->safely("production of $name at {$site->code}", fn () => $prod->produce($owner, $site->id, $main->id, $item, $make, 'Starter preparation', 'starter-'.$site->id.'-'.$code));
        }
        foreach ([[$kit, self::KITCHEN], [$bar, self::BAR]] as [$to, $list]) {
            if (! $to) {
                continue;
            }
            $lines = collect($list)->filter(fn ($q, $c) => isset($items[$c]))->map(fn ($q, $c) => ['stock_item_id' => $items[$c], 'qty' => $q])->values()->all();
            $this->safely("issue to {$to->name} at {$site->code}", fn () => app(StorageTransferService::class)->transfer($owner, $site->id, $main->id, $to->id, $lines, 'Starter stock for the '.$to->name, 'starter-issue-'.$site->id.'-'.$to->id));
        }
    }

    private function safely(string $what, \Closure $f): void
    {
        try {
            $f();
        } catch (\Throwable $e) {
            $msg = $e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
            $this->failures[] = "$what: ".mb_substr($msg, 0, 160);
        }
    }
}
