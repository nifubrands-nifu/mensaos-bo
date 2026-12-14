<?php

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\ProgramsController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\ConfigController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\HouseController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\HrController;
use App\Http\Controllers\IncentiveController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\TimeController;
use App\Http\Controllers\RosterController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PurchasingController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\StockReportController;
use App\Http\Controllers\PurchasingDocsController;
use App\Http\Controllers\CostingController;
use App\Http\Controllers\ProdBatchController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\StockControlController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\ReprocessController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteMenuController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Guest booking pages: public on purpose (see PublicBookingController and SecurityTest::PUBLIC_PREFIXES).
Route::prefix('book/{code}')->where(['code' => '[A-Za-z0-9_-]{1,20}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\PublicBookingController::class, 'form'])->name('book.form');
    Route::get('slots', [\App\Http\Controllers\PublicBookingController::class, 'slots'])->middleware('throttle:60,1')->name('book.slots');
    Route::get('quote', [\App\Http\Controllers\PublicBookingController::class, 'quote'])->middleware('throttle:60,1')->name('book.quote');
    Route::get('floor', [\App\Http\Controllers\PublicBookingController::class, 'floor'])->middleware('throttle:90,1')->name('book.floor');
    Route::get('img/{sha}', [\App\Http\Controllers\PublicBookingController::class, 'image'])->where('sha', '[a-f0-9]{40}')->middleware('throttle:300,1')->name('book.image');
    Route::post('/', [\App\Http\Controllers\PublicBookingController::class, 'store'])->middleware('throttle:6,1')->name('book.store');
    Route::get('r/{number}/{token}', [\App\Http\Controllers\PublicBookingController::class, 'manage'])->middleware('throttle:30,1')->name('book.manage');
    Route::post('r/{number}/{token}/cancel', [\App\Http\Controllers\PublicBookingController::class, 'cancel'])->middleware('throttle:6,1')->name('book.cancel');
});

// Guest feedback (QR code, social link, embedded form): public on purpose.
Route::prefix('f/{slug}')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [\App\Http\Controllers\PublicFeedbackController::class, 'show'])->middleware('throttle:120,1')->name('fb.show');
    Route::get('embed', [\App\Http\Controllers\PublicFeedbackController::class, 'embed'])->middleware('throttle:120,1')->name('fb.embed');
    Route::get('embed.js', [\App\Http\Controllers\PublicFeedbackController::class, 'script'])->middleware('throttle:120,1')->name('fb.js');
    Route::post('/', [\App\Http\Controllers\PublicFeedbackController::class, 'submit'])->middleware('throttle:10,1')->name('fb.submit');
});

// Guest websites (QR menu, delivery / collection, dine-in order): public on purpose (see PublicOrderController and SecurityTest).
Route::prefix('w/{slug}')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [\App\Http\Controllers\PublicOrderController::class, 'show'])->middleware('throttle:120,1')->name('web.show');
    Route::post('quote', [\App\Http\Controllers\PublicOrderController::class, 'quote'])->middleware('throttle:60,1')->name('web.quote');
    Route::post('member/code', [\App\Http\Controllers\PublicOrderController::class, 'memberCode'])->middleware('throttle:6,1')->name('web.member.code');
    Route::post('member/verify', [\App\Http\Controllers\PublicOrderController::class, 'memberVerify'])->middleware('throttle:12,1')->name('web.member.verify');
    Route::post('member/me', [\App\Http\Controllers\PublicOrderController::class, 'memberMe'])->middleware('throttle:60,1')->name('web.member.me');
    Route::post('order', [\App\Http\Controllers\PublicOrderController::class, 'place'])->middleware('throttle:8,1')->name('web.place');
    Route::get('order/{token}', [\App\Http\Controllers\PublicOrderController::class, 'order'])->where('token', '[a-f0-9]{40}')->middleware('throttle:60,1')->name('web.order');
    Route::get('order/{token}/pdf', [\App\Http\Controllers\PublicTicketController::class, 'pdf'])->where('token', '[a-f0-9]{40}')->middleware('throttle:60,1')->name('tk.pdf');
    Route::get('order/{token}/state', [\App\Http\Controllers\PublicOrderController::class, 'state'])->where('token', '[a-f0-9]{40}')->middleware('throttle:90,1')->name('web.state');
    Route::get('stock', [\App\Http\Controllers\PublicOrderController::class, 'stock'])->middleware('throttle:60,1')->name('web.stock');
    Route::get('brand/{sha}', [\App\Http\Controllers\PublicOrderController::class, 'brandImage'])->where('sha', '[a-f0-9]{40}')->middleware('throttle:300,1')->name('web.brandimg');
    Route::get('manifest.webmanifest', [\App\Http\Controllers\PublicOrderController::class, 'manifest'])->middleware('throttle:60,1')->name('web.manifest');
    Route::get('sw.js', [\App\Http\Controllers\PublicOrderController::class, 'worker'])->middleware('throttle:60,1')->name('web.sw');
    Route::get('icon/{size}.png', [\App\Http\Controllers\PublicOrderController::class, 'icon'])->whereIn('size', [180, 192, 512])->middleware('throttle:120,1')->name('web.icon');
    Route::get('img/{sha}', [\App\Http\Controllers\PublicOrderController::class, 'image'])->where('sha', '[a-f0-9]{40}')->middleware('throttle:300,1')->name('web.image');
});

// The venue's public website (home, menu, events, contact) and the stand-alone events page: public on purpose (see PublicSiteController and SecurityTest).
Route::prefix('s/{slug}')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [\App\Http\Controllers\PublicSiteController::class, 'home'])->middleware('throttle:120,1')->name('site.home');
    Route::get('menu', [\App\Http\Controllers\PublicSiteController::class, 'menu'])->middleware('throttle:120,1')->name('site.menu');
    Route::get('events', [\App\Http\Controllers\PublicSiteController::class, 'events'])->middleware('throttle:120,1')->name('site.events');
    Route::get('contact', [\App\Http\Controllers\PublicSiteController::class, 'contact'])->middleware('throttle:120,1')->name('site.contact');
    Route::get('order', [\App\Http\Controllers\PublicSiteController::class, 'order'])->middleware('throttle:120,1')->name('site.order');
    Route::get('p/{page}', [\App\Http\Controllers\PublicSiteController::class, 'page'])->where('page', '[a-z0-9-]{1,40}')->middleware('throttle:120,1')->name('site.page');
});
Route::prefix('events/{code}')->where(['code' => '[A-Za-z0-9_-]{1,20}'])->group(function () {
    Route::get('/', [\App\Http\Controllers\PublicSiteController::class, 'eventsOf'])->middleware('throttle:120,1')->name('ev.index');
    Route::get('{event}/cover/{sha}', [\App\Http\Controllers\PublicSiteController::class, 'cover'])->whereNumber('event')->where('sha', '[a-f0-9]{40}')->middleware('throttle:300,1')->name('ev.cover');
});

// E-receipt page: public on purpose; the link is an unguessable one-off token (see EReceipts and SecurityTest).
Route::get('receipt/{token}', [\App\Http\Controllers\PublicReceiptController::class, 'show'])->where('token', '[A-Za-z0-9]{28}')->middleware('throttle:60,1')->name('receipt.show');

// Guest ticket pages: public on purpose (see PublicTicketController and SecurityTest).
Route::prefix('tickets/{code}')->where(['code' => '[A-Za-z0-9_-]{1,20}'])->group(function () {
    Route::get('order/{token}', [\App\Http\Controllers\PublicTicketController::class, 'show'])->where('token', '[a-f0-9]{40}')->middleware('throttle:60,1')->name('tk.order');
    Route::get('order/{token}/state', [\App\Http\Controllers\PublicTicketController::class, 'state'])->where('token', '[a-f0-9]{40}')->middleware('throttle:60,1')->name('tk.state');
    Route::get('{event}', [\App\Http\Controllers\PublicTicketController::class, 'form'])->whereNumber('event')->middleware('throttle:60,1')->name('tk.form');
    Route::post('member', [\App\Http\Controllers\PublicTicketController::class, 'memberInfo'])->middleware('throttle:30,1')->name('tk.member');
    Route::post('member/code', [\App\Http\Controllers\PublicTicketController::class, 'memberCode'])->middleware('throttle:6,1')->name('tk.member.code');
    Route::post('member/verify', [\App\Http\Controllers\PublicTicketController::class, 'memberVerify'])->middleware('throttle:12,1')->name('tk.member.verify');
    Route::post('{event}', [\App\Http\Controllers\PublicTicketController::class, 'start'])->whereNumber('event')->middleware('throttle:6,1')->name('tk.start');
});

Route::get('support/enter', [\App\Http\Controllers\SupportAccessController::class, 'enter'])->middleware('throttle:10,1');
Route::get('login', [AuthController::class, 'form'])->name('login');
Route::get('brand-bg', [SettingsController::class, 'backgroundImage'])->middleware('throttle:60,1')->name('brand.bg');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('login/mfa', [\App\Http\Controllers\MfaController::class, 'challenge']);
Route::post('login/mfa', [\App\Http\Controllers\MfaController::class, 'verify'])->middleware('throttle:10,1');

Route::middleware('auth')->group(function () {
    Route::get('account/mfa', [\App\Http\Controllers\MfaController::class, 'show']);
    Route::post('account/mfa', [\App\Http\Controllers\MfaController::class, 'confirm']);
    Route::post('account/mfa/off', [\App\Http\Controllers\MfaController::class, 'off']);
    Route::prefix('imports')->middleware('perm:config.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\ImportController::class, 'index'])->name('imports.index');
        Route::get('{type}/template', [\App\Http\Controllers\ImportController::class, 'template'])->name('imports.template');
        Route::post('{type}', [\App\Http\Controllers\ImportController::class, 'run'])->middleware('throttle:20,1')->name('imports.run');
    });
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('support/end', [\App\Http\Controllers\SupportAccessController::class, 'end'])->name('support.end');
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('dashboards/{module}', [\App\Http\Controllers\ModuleDashboardController::class, 'show'])->where('module', 'sales|purchase|finance|hr|crm')->name('mdash.show');
    Route::post('txn/{type}/{id}/delete', [\App\Http\Controllers\TxnController::class, 'destroy'])->where(['type' => '[a-z_]+', 'id' => '[0-9]+'])->name('txn.delete');
    Route::get('modules', [\App\Http\Controllers\ModuleController::class, 'index'])->name('modules.index');

    // Item master and storages
    Route::middleware('perm:purchasing.view')->prefix('inventory')->group(function () {
        Route::get('items', [InventoryController::class, 'items'])->name('inventory.items');
        Route::get('items/lookup', [InventoryController::class, 'lookup'])->name('inventory.lookup');
        Route::get('items/{item}', [InventoryController::class, 'item'])->whereNumber('item')->name('inventory.item');
        Route::get('groups', [InventoryController::class, 'groups'])->name('inventory.groups');
        Route::get('setup', [InventoryController::class, 'setup'])->name('inventory.setup');
        Route::get('storages', [InventoryController::class, 'storageIndex'])->name('inventory.storages');
    });
    Route::middleware('perm:purchasing.manage')->prefix('inventory')->group(function () {
        Route::post('items/save', [InventoryController::class, 'saveItem'])->name('inventory.item.create');
        Route::post('items/{item}/save', [InventoryController::class, 'saveItem'])->whereNumber('item')->name('inventory.item.save');
        Route::post('items/{item}/levels', [InventoryController::class, 'levels'])->whereNumber('item')->name('inventory.levels');
        Route::post('items/{item}/packing', [InventoryController::class, 'packing'])->whereNumber('item')->name('inventory.packing');
        Route::post('items/{item}/barcodes', [InventoryController::class, 'barcode'])->whereNumber('item')->name('inventory.barcode');
        Route::post('barcodes/{barcode}/remove', [InventoryController::class, 'removeBarcode'])->whereNumber('barcode')->name('inventory.barcode.remove');
        Route::post('items/{item}/supplier-products', [InventoryController::class, 'supplierProduct'])->whereNumber('item')->name('inventory.supplier_product');
        Route::post('items/tags', [InventoryController::class, 'tagBulk'])->name('inventory.tags.bulk');
        Route::post('groups', [InventoryController::class, 'saveGroup'])->name('inventory.groups.save');
        Route::post('groups/{group}/apply', [InventoryController::class, 'applyGroup'])->whereNumber('group')->name('inventory.groups.apply');
        Route::post('setup/category', [InventoryController::class, 'saveCategory'])->name('inventory.category');
        Route::post('setup/allergen', [InventoryController::class, 'saveAllergen'])->name('inventory.allergen');
        Route::post('setup/tag-group', [InventoryController::class, 'saveTagGroup'])->name('inventory.tag_group');
        Route::post('setup/tag-group/{group}/tag', [InventoryController::class, 'saveTag'])->whereNumber('group')->name('inventory.tag');
        Route::post('storages', [InventoryController::class, 'saveStorage'])->name('inventory.storages.save');
        Route::post('storages/{storage}/responsible', [InventoryController::class, 'responsible'])->whereNumber('storage')->name('inventory.storages.responsible');
    });

    // Purchasing & stock
    Route::prefix('business')->group(function () {
        Route::get('indicators', [\App\Http\Controllers\BusinessController::class, 'indicators'])->name('business.indicators');
        Route::get('labour', [\App\Http\Controllers\BusinessController::class, 'labour'])->name('business.labour');
        Route::get('purchase-process', [\App\Http\Controllers\BusinessController::class, 'purchaseProcess'])->name('business.purchase');
        Route::get('front-of-house', [\App\Http\Controllers\FohSummaryController::class, 'index'])->name('foh.index');
        Route::get('front-of-house/csv', [\App\Http\Controllers\FohSummaryController::class, 'csv'])->name('foh.csv');
        Route::get('forecast', [\App\Http\Controllers\ForecastController::class, 'index'])->name('forecast.index');
        Route::get('forecast/csv', [\App\Http\Controllers\ForecastController::class, 'csv'])->name('forecast.csv');
        Route::post('forecast/special', [\App\Http\Controllers\ForecastController::class, 'factorSave'])->middleware('perm:config.edit')->name('forecast.special.save');
        Route::post('forecast/special/preset', [\App\Http\Controllers\ForecastController::class, 'factorPreset'])->middleware('perm:config.edit')->name('forecast.special.preset');
        Route::post('forecast/special/{factor}/toggle', [\App\Http\Controllers\ForecastController::class, 'factorToggle'])->middleware('perm:config.edit')->whereNumber('factor')->name('forecast.special.toggle');
        Route::post('forecast/special/{factor}/delete', [\App\Http\Controllers\ForecastController::class, 'factorDelete'])->middleware('perm:config.edit')->whereNumber('factor')->name('forecast.special.delete');
        Route::post('forecast/weather', [\App\Http\Controllers\ForecastController::class, 'weatherRefresh'])->middleware('perm:config.edit')->name('forecast.weather');
        Route::post('forecast/backtest', [\App\Http\Controllers\ForecastController::class, 'backtest'])->middleware('perm:config.edit')->name('forecast.backtest');
        Route::post('forecast/learning', [\App\Http\Controllers\ForecastController::class, 'learningSettings'])->middleware('perm:config.edit')->name('forecast.learning');
        Route::post('forecast/settings', [\App\Http\Controllers\ForecastController::class, 'settings'])->middleware('perm:config.edit')->name('forecast.settings');
    });
    Route::middleware('perm:purchasing.view')->prefix('purchasing')->group(function () {
        Route::get('suppliers', [PurchasingController::class, 'suppliers'])->name('purchasing.suppliers');
        Route::get('items', [PurchasingController::class, 'items'])->name('purchasing.items');
        Route::get('orders', [PurchasingController::class, 'orders'])->name('purchasing.orders');
        Route::get('orders/{order}', [PurchasingController::class, 'show'])->whereNumber('order')->name('purchasing.show');
        Route::get('stock', [PurchasingController::class, 'stock'])->name('purchasing.stock');
    });
    Route::middleware('perm:purchasing.manage')->prefix('purchasing')->group(function () {
        Route::get('adjustment-items', [PurchasingController::class, 'adjustmentItems'])->name('purchasing.adjitems');
        Route::post('adjustment-items', [PurchasingController::class, 'saveAdjustmentItem'])->name('purchasing.adjitems.save');
        Route::post('suppliers', [PurchasingController::class, 'saveSupplier'])->name('purchasing.suppliers.save');
        Route::post('items', [PurchasingController::class, 'saveItem'])->name('purchasing.items.save');
        Route::get('orders/new', [PurchasingController::class, 'form'])->name('purchasing.new');
        Route::post('orders/new', [PurchasingController::class, 'saveOrder'])->name('purchasing.create');
        Route::get('orders/{order}/edit', [PurchasingController::class, 'form'])->whereNumber('order')->name('purchasing.edit');
        Route::post('orders/{order}/edit', [PurchasingController::class, 'saveOrder'])->whereNumber('order')->name('purchasing.update');
    });
    // each of these is also checked per action inside PurchasingService
    Route::post('purchasing/orders/{order}/act/{action}', [PurchasingController::class, 'act'])->whereNumber('order')->whereIn('action', array_keys(\App\Services\PurchasingService::TRANSITIONS))->middleware('perm:purchasing.view')->name('purchasing.act');
    Route::post('purchasing/orders/{order}/receive', [PurchasingController::class, 'receive'])->whereNumber('order')->middleware('perm:stock.receive')->name('purchasing.receive');
    Route::post('purchasing/stock/move', [PurchasingController::class, 'move'])->middleware('perm:stock.adjust')->name('purchasing.move');

    // Stock counts and transfers (the service checks the specific permission and site for every action)
    Route::middleware('perm:purchasing.view')->prefix('stock')->group(function () {
        Route::get('counts', [StockControlController::class, 'counts'])->name('stockctl.counts');
        Route::get('counts/{count}', [StockControlController::class, 'count'])->whereNumber('count')->name('stockctl.count');
        Route::get('transfers', [StockControlController::class, 'transfers'])->name('stockctl.transfers');
        Route::get('transfers/new', [StockControlController::class, 'transferForm'])->name('stockctl.transfer.new');
        Route::get('transfers/{transfer}', [StockControlController::class, 'transfer'])->whereNumber('transfer')->name('stockctl.transfer');
        Route::get('transfers/{transfer}/edit', [StockControlController::class, 'transferForm'])->whereNumber('transfer')->name('stockctl.transfer.edit');
    });
    Route::middleware('perm:stock.adjust')->prefix('stock')->group(function () {
        Route::post('counts', [StockControlController::class, 'startCount'])->name('stockctl.count.start');
        Route::post('counts/{count}', [StockControlController::class, 'saveCount'])->whereNumber('count')->name('stockctl.count.save');
        Route::post('counts/{count}/dispose', [StockControlController::class, 'dispose'])->whereNumber('count')->name('stockctl.count.dispose');
        Route::post('counts/{count}/dispositions/{disposition}/{action}', [StockControlController::class, 'disposition'])->whereNumber('count')->whereNumber('disposition')->whereIn('action', ['approve', 'acknowledge', 'dispute', 'release', 'cancel'])->name('stockctl.count.disposition');
        Route::post('counts/{count}/{action}', [StockControlController::class, 'countAct'])->whereNumber('count')->whereIn('action', ['submit', 'reject', 'cancel', 'approve'])->name('stockctl.count.act');
    });
    Route::middleware('perm:stock.transfer')->prefix('stock')->group(function () {
        Route::post('transfers/new', [StockControlController::class, 'saveTransfer'])->name('stockctl.transfer.create');
        Route::post('transfers/{transfer}/edit', [StockControlController::class, 'saveTransfer'])->whereNumber('transfer')->name('stockctl.transfer.update');
        Route::post('transfers/{transfer}/{action}', [StockControlController::class, 'transferAct'])->whereNumber('transfer')->whereIn('action', ['send', 'cancel', 'receive'])->name('stockctl.transfer.act');
    });

    // Recipes and theoretical usage
    Route::middleware('perm:purchasing.view')->group(function () {
        Route::get('recipes', [RecipeController::class, 'index'])->name('recipes.index');
        Route::get('recipes/usage', [RecipeController::class, 'usage'])->name('recipes.usage');
        Route::get('recipes/where-used', [RecipeController::class, 'whereUsed'])->name('recipes.where_used');
        Route::get('recipes/stock/{item}', [RecipeController::class, 'stockEdit'])->whereNumber('item')->name('recipes.stock');
        Route::get('recipes/{sku}', [RecipeController::class, 'edit'])->where('sku', '[^/]+')->name('recipes.edit');
    });
    Route::post('recipes/stock/{item}', [RecipeController::class, 'stockSave'])->whereNumber('item')->middleware('perm:purchasing.manage')->name('recipes.stock.save');
    Route::post('recipes/{sku}/stores', [RecipeController::class, 'storeRules'])->where('sku', '[^/]+')->middleware('perm:purchasing.manage')->name('recipes.stores');
    Route::post('recipes/{sku}', [RecipeController::class, 'save'])->where('sku', '[^/]+')->middleware('perm:purchasing.manage')->name('recipes.save');

    // Production orders (batches), work in progress and actual batch costs
    Route::middleware('perm:purchasing.view')->prefix('production/batches')->group(function () {
        Route::get('/', [ProdBatchController::class, 'index'])->name('batches.index');
        Route::get('wip', [ProdBatchController::class, 'wip'])->name('batches.wip');
        Route::get('costs', [ProdBatchController::class, 'costs'])->name('batches.costs');
        Route::get('{batch}', [ProdBatchController::class, 'show'])->whereNumber('batch')->name('batches.show');
    });
    Route::middleware('perm:stock.adjust')->prefix('production/batches')->group(function () {
        Route::post('/', [ProdBatchController::class, 'create'])->name('batches.create');
        Route::post('{batch}/issue', [ProdBatchController::class, 'issue'])->whereNumber('batch')->name('batches.issue');
        Route::post('{batch}/line', [ProdBatchController::class, 'addLine'])->whereNumber('batch')->name('batches.line');
        Route::post('{batch}/return/{line}', [ProdBatchController::class, 'returnLine'])->whereNumber(['batch', 'line'])->name('batches.return');
        Route::post('{batch}/start', [ProdBatchController::class, 'start'])->whereNumber('batch')->name('batches.start');
        Route::post('{batch}/labour', [ProdBatchController::class, 'labour'])->whereNumber('batch')->name('batches.labour');
        Route::post('{batch}/overhead', [ProdBatchController::class, 'overhead'])->whereNumber('batch')->name('batches.overhead');
        Route::post('{batch}/waste', [ProdBatchController::class, 'waste'])->whereNumber('batch')->name('batches.waste');
        Route::post('{batch}/complete', [ProdBatchController::class, 'complete'])->whereNumber('batch')->name('batches.complete');
        Route::post('{batch}/cancel', [ProdBatchController::class, 'cancel'])->whereNumber('batch')->name('batches.cancel');
        Route::post('{batch}/transfer', [ProdBatchController::class, 'transfer'])->whereNumber('batch')->name('batches.transfer');
    });
    Route::post('production/rates', [ProdBatchController::class, 'rates'])->middleware('perm:purchasing.manage')->name('batches.rates');

    // Recipe costing and menu engineering
    Route::middleware('perm:purchasing.view')->prefix('costing')->group(function () {
        Route::get('/', [CostingController::class, 'index'])->name('costing.index');
        Route::get('engineering', [CostingController::class, 'engineering'])->name('costing.engineering');
        Route::get('alerts', [CostingController::class, 'alerts'])->name('costing.alerts');
        Route::get('menu', [\App\Http\Controllers\MenuPricingController::class, 'tree'])->name('menupricing.tree');
        Route::get('simulator', [\App\Http\Controllers\MenuPricingController::class, 'simulator'])->name('menupricing.simulator');
        Route::get('item/{sku}', [CostingController::class, 'sheet'])->where('sku', '[^/]+')->name('costing.sheet');
    });
    Route::middleware('perm:config.edit')->prefix('costing')->group(function () {
        Route::post('menu/bulk', [\App\Http\Controllers\MenuPricingController::class, 'bulk'])->name('menupricing.bulk');
        Route::post('simulator/apply', [\App\Http\Controllers\MenuPricingController::class, 'applySimulation'])->name('menupricing.apply');
    });
    Route::middleware('perm:purchasing.manage')->prefix('costing')->group(function () {
        Route::post('recalc', [CostingController::class, 'recalc'])->name('costing.recalc');
        Route::post('basis', [CostingController::class, 'basis'])->name('costing.basis');
        Route::post('item/{sku}', [CostingController::class, 'save'])->where('sku', '[^/]+')->name('costing.save');
    });

    // Stock and purchasing reports
    Route::post('stock-reports/cost-method', [StockReportController::class, 'setMethod'])->middleware('perm:purchasing.manage')->name('stockreports.method');
    Route::middleware('perm:purchasing.view')->prefix('stock-reports')->group(function () {
        Route::get('/', [StockReportController::class, 'index'])->name('stockreports.index');
        Route::get('builder', [StockReportController::class, 'builder'])->name('stockreports.builder');
        Route::post('builder', [StockReportController::class, 'save'])->name('stockreports.save');
        Route::get('saved/{saved}', [StockReportController::class, 'saved'])->whereNumber('saved')->name('stockreports.saved');
        Route::post('saved/{saved}/delete', [StockReportController::class, 'delete'])->whereNumber('saved')->name('stockreports.delete');
        Route::get('{type}', [StockReportController::class, 'show'])->where('type', '[a-z_]+')->name('stockreports.show');
    });

    // Customer programmes: corporate accounts, loyalty, vouchers, gift cards
    Route::middleware('perm:requisitions.view')->prefix('stock/requisitions')->group(function () {
        Route::get('/', [\App\Http\Controllers\RequisitionController::class, 'index'])->name('req.index');
        Route::get('new', [\App\Http\Controllers\RequisitionController::class, 'create'])->name('req.new');
        Route::post('/', [\App\Http\Controllers\RequisitionController::class, 'store'])->name('req.store');
        Route::get('{req}', [\App\Http\Controllers\RequisitionController::class, 'show'])->whereNumber('req')->name('req.show');
        Route::post('{req}', [\App\Http\Controllers\RequisitionController::class, 'update'])->whereNumber('req')->name('req.update');
        Route::post('{req}/{action}', [\App\Http\Controllers\RequisitionController::class, 'act'])->whereNumber('req')->whereIn('action', ['submit', 'approve', 'reject', 'cancel', 'fulfil'])->name('req.act');
    });

    Route::middleware('perm:purchasing.view')->prefix('purchasing/price-lists')->group(function () {
        Route::get('/', [\App\Http\Controllers\SupplierPriceController::class, 'index'])->name('spl.index');
        Route::get('new', [\App\Http\Controllers\SupplierPriceController::class, 'create'])->name('spl.new');
        Route::post('/', [\App\Http\Controllers\SupplierPriceController::class, 'store'])->name('spl.store');
        Route::get('import', [\App\Http\Controllers\SupplierPriceController::class, 'importForm'])->name('spl.import.form');
        Route::post('import', [\App\Http\Controllers\SupplierPriceController::class, 'import'])->name('spl.import');
        Route::get('compare', [\App\Http\Controllers\SupplierPriceController::class, 'compare'])->name('spl.compare');
        Route::get('item/{item}', [\App\Http\Controllers\SupplierPriceController::class, 'history'])->whereNumber('item')->name('spl.history');
        Route::get('{list}', [\App\Http\Controllers\SupplierPriceController::class, 'show'])->whereNumber('list')->name('spl.show');
        Route::post('{list}', [\App\Http\Controllers\SupplierPriceController::class, 'update'])->whereNumber('list')->name('spl.update');
        Route::get('{list}/export', [\App\Http\Controllers\SupplierPriceController::class, 'export'])->whereNumber('list')->name('spl.export');
        Route::post('{list}/copy', [\App\Http\Controllers\SupplierPriceController::class, 'copy'])->whereNumber('list')->name('spl.copy');
        Route::post('{list}/{action}', [\App\Http\Controllers\SupplierPriceController::class, 'act'])->whereNumber('list')->whereIn('action', ['submit', 'approve', 'reject', 'cancel', 'end'])->name('spl.act');
    });

    Route::middleware('perm:bookings.view')->prefix('banqueting')->group(function () {
        Route::get('/', [\App\Http\Controllers\BookingController::class, 'calendar'])->name('bq.calendar');
        Route::get('reservations', [\App\Http\Controllers\BookingController::class, 'reservations'])->name('bq.reservations');
        Route::get('reservations/requests', [\App\Http\Controllers\BookingController::class, 'requests'])->name('bq.requests');
        Route::post('reservations', [\App\Http\Controllers\BookingController::class, 'reservationStore'])->name('bq.reservation.store');
        Route::get('reservations/{reservation}', [\App\Http\Controllers\BookingController::class, 'reservation'])->whereNumber('reservation')->name('bq.reservation');
        Route::post('reservations/{reservation}/update', [\App\Http\Controllers\BookingController::class, 'reservationUpdate'])->whereNumber('reservation')->name('bq.reservation.update');
        Route::post('reservations/{reservation}/move', [\App\Http\Controllers\BookingController::class, 'reservationMove'])->whereNumber('reservation')->name('bq.reservation.move');
        Route::get('events/{event}/tickets', [\App\Http\Controllers\TicketController::class, 'show'])->whereNumber('event')->name('bq.tickets');
        Route::post('events/{event}/tickets/enable', [\App\Http\Controllers\TicketController::class, 'enable'])->whereNumber('event')->name('bq.tickets.enable');
        Route::post('events/{event}/tickets/types', [\App\Http\Controllers\TicketController::class, 'saveType'])->whereNumber('event')->name('bq.tickets.type');
        Route::get('ticket-designs', [\App\Http\Controllers\TicketDesignController::class, 'index'])->name('bq.tickets.designs');
        Route::post('ticket-designs', [\App\Http\Controllers\TicketDesignController::class, 'save'])->name('bq.tickets.designs.save');
        Route::post('ticket-designs/{template}/delete', [\App\Http\Controllers\TicketDesignController::class, 'delete'])->whereNumber('template')->name('bq.tickets.designs.delete');
        Route::get('ticket-designs/sample', [\App\Http\Controllers\TicketDesignController::class, 'sample'])->name('bq.tickets.designs.sample');
        Route::get('ticket-designs/{template}/preview', [\App\Http\Controllers\TicketDesignController::class, 'preview'])->whereNumber('template')->name('bq.tickets.designs.preview');
        Route::post('events/{event}/tickets/look', [\App\Http\Controllers\TicketController::class, 'look'])->whereNumber('event')->name('bq.tickets.look');
        Route::post('events/{event}/tickets/settings', [\App\Http\Controllers\TicketController::class, 'settings'])->whereNumber('event')->name('bq.tickets.settings');
        Route::post('ticket-orders/{order}/resend', [\App\Http\Controllers\TicketController::class, 'resend'])->whereNumber('order')->name('bq.tickets.resend');
        Route::get('ticket-orders/{order}/pdf', [\App\Http\Controllers\TicketController::class, 'pdf'])->whereNumber('order')->name('bq.tickets.pdf');
        Route::post('events/{event}/tickets/online', [\App\Http\Controllers\TicketController::class, 'online'])->whereNumber('event')->name('bq.tickets.online');
        Route::post('events/{event}/tickets/listing', [\App\Http\Controllers\TicketController::class, 'listing'])->whereNumber('event')->name('bq.tickets.listing');
        Route::post('events/{event}/tickets/account', [\App\Http\Controllers\TicketController::class, 'makeAccount'])->whereNumber('event')->name('bq.tickets.account');
        Route::post('events/{event}/tickets/sell', [\App\Http\Controllers\TicketController::class, 'sell'])->whereNumber('event')->name('bq.tickets.sell');
        Route::get('events/{event}/gate', [\App\Http\Controllers\TicketController::class, 'gate'])->whereNumber('event')->name('bq.gate');
        Route::get('events/{event}/gate/manifest.webmanifest', [\App\Http\Controllers\TicketController::class, 'gateManifest'])->whereNumber('event')->name('bq.gate.manifest');
        Route::post('events/{event}/gate/scan', [\App\Http\Controllers\TicketController::class, 'scan'])->whereNumber('event')->name('bq.gate.scan');
        Route::get('ticket-orders/{order}/print', [\App\Http\Controllers\TicketController::class, 'print'])->whereNumber('order')->name('bq.tickets.print');
        Route::post('ticket-orders/{order}/refund', [\App\Http\Controllers\TicketController::class, 'refund'])->whereNumber('order')->name('bq.tickets.refund');
        Route::post('tickets/{ticket}/undo', [\App\Http\Controllers\TicketController::class, 'undo'])->whereNumber('ticket')->name('bq.tickets.undo');
        Route::post('reservations/{reservation}/table', [\App\Http\Controllers\FloorController::class, 'assign'])->whereNumber('reservation')->name('bq.reservation.table');
        Route::get('waitlist', [\App\Http\Controllers\FloorController::class, 'waitlist'])->name('bq.waitlist');
        Route::post('waitlist', [\App\Http\Controllers\FloorController::class, 'waitlistAdd'])->name('bq.waitlist.add');
        Route::post('waitlist/{entry}/{action}', [\App\Http\Controllers\FloorController::class, 'waitlistAct'])->whereNumber('entry')->whereIn('action', ['notify', 'seat', 'left'])->name('bq.waitlist.act');
        Route::get('timeline', [\App\Http\Controllers\BookingController::class, 'timeline'])->name('bq.timeline');
        Route::get('analytics', [\App\Http\Controllers\BookingController::class, 'analytics'])->name('bq.analytics');
        Route::get('activity', [\App\Http\Controllers\BookingController::class, 'activity'])->name('bq.activity');
        Route::get('events', [\App\Http\Controllers\BookingController::class, 'eventIndex'])->name('bq.events');
        Route::get('events/new', [\App\Http\Controllers\BookingController::class, 'eventNew'])->name('bq.event.new');
        Route::get('events/new-ticketed', [\App\Http\Controllers\BookingController::class, 'ticketedNew'])->name('bq.event.ticketed');
        Route::post('events/new-ticketed', [\App\Http\Controllers\BookingController::class, 'ticketedStore'])->name('bq.event.ticketed.store');
        Route::post('events', [\App\Http\Controllers\BookingController::class, 'eventStore'])->name('bq.event.store');
        Route::get('events/{event}', [\App\Http\Controllers\BookingController::class, 'eventShow'])->whereNumber('event')->name('bq.event');
        Route::get('events/{event}/edit', [\App\Http\Controllers\BookingController::class, 'eventEdit'])->whereNumber('event')->name('bq.event.edit');
        Route::get('events/{event}/invoice', [\App\Http\Controllers\BookingController::class, 'invoiceShow'])->whereNumber('event')->name('bq.invoice');
        foreach (['update' => 'eventUpdate', 'line' => 'line', 'quote' => 'quote', 'confirm' => 'confirm', 'complete' => 'complete', 'cancel' => 'cancel', 'reschedule' => 'reschedule', 'amend' => 'amend', 'receive' => 'receive', 'refund' => 'refund', 'invoice' => 'invoice'] as $path => $method) {
            Route::post('events/{event}/'.$path, [\App\Http\Controllers\BookingController::class, $method])->whereNumber('event')->name('bq.event.'.$path);
        }
        Route::post('lines/{line}/update', [\App\Http\Controllers\BookingController::class, 'lineUpdate'])->whereNumber('line')->name('bq.line.update');
        Route::post('lines/{line}/delete', [\App\Http\Controllers\BookingController::class, 'lineDelete'])->whereNumber('line')->name('bq.line.delete');
        Route::post('ledger/{ledger}/reverse', [\App\Http\Controllers\BookingController::class, 'reverse'])->whereNumber('ledger')->name('bq.ledger.reverse');
        Route::get('setup', [\App\Http\Controllers\BookingController::class, 'setup'])->name('bq.setup');
        Route::get('online', [\App\Http\Controllers\BookingController::class, 'online'])->name('bq.online');
        Route::post('online', [\App\Http\Controllers\BookingController::class, 'onlineSave'])->middleware('perm:bookings.setup')->name('bq.online.save');
        Route::post('online/areas', [\App\Http\Controllers\BookingController::class, 'onlineAreas'])->middleware('perm:bookings.setup')->name('bq.online.areas');
        Route::post('online/table-rules', [\App\Http\Controllers\BookingController::class, 'onlineRules'])->name('bq.online.rules');
        Route::post('online/design', [\App\Http\Controllers\BookingController::class, 'designSave'])->middleware('perm:bookings.setup')->name('bq.online.design');
        Route::post('online/brand', [\App\Http\Controllers\BookingController::class, 'brandUpload'])->middleware('perm:bookings.setup')->name('bq.brand.upload');
        Route::post('online/brand/{image}/delete', [\App\Http\Controllers\BookingController::class, 'brandRemove'])->whereNumber('image')->middleware('perm:bookings.setup')->name('bq.brand.remove');
        Route::get('deposits', [\App\Http\Controllers\BookingController::class, 'deposits'])->name('bq.deposits');
        Route::post('deposits', [\App\Http\Controllers\BookingController::class, 'depositRuleSave'])->middleware('perm:bookings.setup')->name('bq.deposits.save');
        Route::post('deposits/{rule}/delete', [\App\Http\Controllers\BookingController::class, 'depositRuleDelete'])->whereNumber('rule')->middleware('perm:bookings.setup')->name('bq.deposits.delete');
        Route::post('reservations/{reservation}/deposit/{action}', [\App\Http\Controllers\BookingController::class, 'depositAct'])->whereNumber('reservation')->whereIn('action', ['receive', 'refund', 'forfeit', 'waive'])->middleware('perm:bookings.finance')->name('bq.deposit.act');
        Route::post('reservations/{reservation}/message', [\App\Http\Controllers\BookingController::class, 'messageSend'])->whereNumber('reservation')->middleware('perm:bookings.manage')->name('bq.message.send');
        Route::get('messages', [\App\Http\Controllers\BookingController::class, 'messages'])->name('bq.messages');
        Route::post('messages/{message}/resend', [\App\Http\Controllers\BookingController::class, 'messageResend'])->whereNumber('message')->middleware('perm:bookings.manage')->name('bq.message.resend');
        Route::post('setup/venue', [\App\Http\Controllers\BookingController::class, 'venueSave'])->name('bq.venue.save');
        Route::post('setup/package', [\App\Http\Controllers\BookingController::class, 'packageSave'])->name('bq.package.save');
        Route::post('setup/settings', [\App\Http\Controllers\BookingController::class, 'settingsSave'])->name('bq.settings.save');
    });

    Route::middleware('perm:customers.view')->prefix('feedback')->group(function () {
        $c = \App\Http\Controllers\FeedbackController::class;
        Route::get('/', [$c, 'index'])->name('fb.index');
        Route::get('export.csv', [$c, 'export'])->name('fb.export');
        Route::get('forms', [$c, 'forms'])->name('fb.forms');
        Route::get('forms/new', [$c, 'edit'])->middleware('perm:customers.manage')->name('fb.form.create');
        Route::get('forms/{form}', [$c, 'edit'])->whereNumber('form')->middleware('perm:customers.manage')->name('fb.form.edit');
        Route::get('forms/{form}/share', [$c, 'share'])->whereNumber('form')->name('fb.share');
        Route::post('forms', [$c, 'save'])->middleware('perm:customers.manage')->name('fb.form.store');
        Route::post('forms/{form}', [$c, 'save'])->whereNumber('form')->middleware('perm:customers.manage')->name('fb.form.update');
        Route::post('{response}', [$c, 'handle'])->whereNumber('response')->middleware('perm:customers.manage')->name('fb.handle');
    });
    Route::middleware('perm:customers.view')->prefix('loyalty-studio')->group(function () {
        Route::get('campaigns', [\App\Http\Controllers\LoyaltyStudioController::class, 'index'])->name('loyalty.campaigns');
        Route::get('campaigns/new', [\App\Http\Controllers\LoyaltyStudioController::class, 'form'])->middleware('perm:loyalty.manage')->name('loyalty.campaigns.new');
        Route::get('campaigns/{campaign}/edit', [\App\Http\Controllers\LoyaltyStudioController::class, 'form'])->middleware('perm:loyalty.manage')->name('loyalty.campaigns.edit');
        Route::post('campaigns', [\App\Http\Controllers\LoyaltyStudioController::class, 'save'])->middleware('perm:loyalty.manage')->name('loyalty.campaigns.save');
        Route::post('campaigns/{campaign}', [\App\Http\Controllers\LoyaltyStudioController::class, 'save'])->middleware('perm:loyalty.manage')->name('loyalty.campaigns.update');
        Route::post('campaigns/{campaign}/status', [\App\Http\Controllers\LoyaltyStudioController::class, 'status'])->middleware('perm:loyalty.manage')->name('loyalty.campaigns.status');
        Route::post('simulate', [\App\Http\Controllers\LoyaltyStudioController::class, 'simulate'])->name('loyalty.simulate');
        Route::get('options', [\App\Http\Controllers\GuestOptionsController::class, 'show'])->middleware('perm:settings.manage')->name('loyalty.options');
        Route::post('options', [\App\Http\Controllers\GuestOptionsController::class, 'save'])->middleware('perm:settings.manage')->name('loyalty.options.save');
        Route::post('options/experience', [\App\Http\Controllers\GuestOptionsController::class, 'experience'])->middleware('perm:settings.manage')->name('loyalty.options.experience');
        Route::post('options/birthday/{site}', [\App\Http\Controllers\GuestOptionsController::class, 'birthday'])->middleware('perm:settings.manage')->name('loyalty.options.birthday');
        Route::get('brand', [\App\Http\Controllers\LoyaltyStudioController::class, 'brand'])->name('loyalty.brand');
        Route::post('brand/{site}', [\App\Http\Controllers\LoyaltyStudioController::class, 'brandSave'])->middleware('perm:settings.manage')->name('loyalty.brand.save');
        Route::get('wallet', [\App\Http\Controllers\LoyaltyWalletController::class, 'programs'])->name('loyalty.wallet.programs');
        Route::post('wallet', [\App\Http\Controllers\LoyaltyWalletController::class, 'programSave'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.save');
        Route::post('wallet/{id}/status', [\App\Http\Controllers\LoyaltyWalletController::class, 'programStatus'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.status')->whereNumber('id');
        Route::get('wallet/accounts', [\App\Http\Controllers\LoyaltyWalletController::class, 'accounts'])->name('loyalty.wallet.accounts');
        Route::post('wallet/enroll', [\App\Http\Controllers\LoyaltyWalletController::class, 'enroll'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.enroll');
        Route::get('wallet/accounts/{id}', [\App\Http\Controllers\LoyaltyWalletController::class, 'account'])->name('loyalty.wallet.account')->whereNumber('id');
        Route::post('wallet/accounts/{id}/topup', [\App\Http\Controllers\LoyaltyWalletController::class, 'topup'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.topup')->whereNumber('id');
        Route::post('wallet/accounts/{id}/adjust', [\App\Http\Controllers\LoyaltyWalletController::class, 'adjust'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.adjust')->whereNumber('id');
        Route::post('wallet/accounts/{id}/state', [\App\Http\Controllers\LoyaltyWalletController::class, 'accountState'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.state')->whereNumber('id');
        Route::get('wallet/holds', [\App\Http\Controllers\LoyaltyWalletController::class, 'holds'])->name('loyalty.wallet.holds');
        Route::post('wallet/holds/{ref}/release', [\App\Http\Controllers\LoyaltyWalletController::class, 'holdRelease'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.release');
        Route::post('wallet/exceptions/{id}/resolve', [\App\Http\Controllers\LoyaltyWalletController::class, 'exceptionResolve'])->middleware('perm:loyalty.manage')->name('loyalty.wallet.exception')->whereNumber('id');
        Route::get('combos', [\App\Http\Controllers\LoyaltyHubController::class, 'combos'])->name('loyalty.combos');
        Route::post('combos', [\App\Http\Controllers\LoyaltyHubController::class, 'comboSave'])->middleware('perm:loyalty.manage')->name('loyalty.combos.save');
        Route::post('combos/{id}/status', [\App\Http\Controllers\LoyaltyHubController::class, 'comboStatus'])->middleware('perm:loyalty.manage')->name('loyalty.combos.status')->whereNumber('id');
        Route::get('categories', [\App\Http\Controllers\LoyaltyHubController::class, 'categories'])->name('loyalty.categories');
        Route::post('categories', [\App\Http\Controllers\LoyaltyHubController::class, 'categorySave'])->middleware('perm:loyalty.manage')->name('loyalty.categories.save');
        Route::post('categories/members', [\App\Http\Controllers\LoyaltyHubController::class, 'categoryMember'])->middleware('perm:loyalty.manage')->name('loyalty.categories.member');
        Route::get('messages', [\App\Http\Controllers\LoyaltyHubController::class, 'messages'])->name('loyalty.messages');
        Route::post('messages/{id}/requeue', [\App\Http\Controllers\LoyaltyHubController::class, 'messageRequeue'])->middleware('perm:loyalty.manage')->name('loyalty.messages.requeue')->whereNumber('id');
        Route::post('messages/test', [\App\Http\Controllers\LoyaltyHubController::class, 'messageTest'])->middleware('perm:loyalty.manage')->name('loyalty.messages.test');
        Route::post('messages/eceipt', [\App\Http\Controllers\LoyaltyHubController::class, 'eceiptSave'])->middleware('perm:loyalty.manage')->name('loyalty.eceipt.save');
        Route::post('messages/suppress', [\App\Http\Controllers\LoyaltyHubController::class, 'suppress'])->middleware('perm:loyalty.manage')->name('loyalty.messages.suppress');
        Route::post('webhooks', [\App\Http\Controllers\LoyaltyHubController::class, 'webhookCreate'])->middleware('perm:loyalty.manage')->name('loyalty.webhooks.create');
        Route::post('webhooks/{id}/toggle', [\App\Http\Controllers\LoyaltyHubController::class, 'webhookToggle'])->middleware('perm:loyalty.manage')->name('loyalty.webhooks.toggle')->whereNumber('id');
        Route::post('webhooks/deliveries/{id}/replay', [\App\Http\Controllers\LoyaltyHubController::class, 'webhookReplay'])->middleware('perm:loyalty.manage')->name('loyalty.webhooks.replay')->whereNumber('id');
        Route::get('chains', [\App\Http\Controllers\LoyaltyHubController::class, 'chains'])->name('loyalty.chains');
        Route::post('chains', [\App\Http\Controllers\LoyaltyHubController::class, 'chainCreate'])->middleware('perm:loyalty.manage')->name('loyalty.chains.create');
        Route::post('chains/move', [\App\Http\Controllers\LoyaltyHubController::class, 'chainMove'])->middleware('perm:loyalty.manage')->name('loyalty.chains.move');
        Route::get('audience', [\App\Http\Controllers\MemberAudienceController::class, 'index'])->name('loyalty.audience');
        Route::get('audience.csv', [\App\Http\Controllers\MemberAudienceController::class, 'csv'])->middleware('throttle:20,1')->name('loyalty.audience.csv');
        Route::get('reports', [\App\Http\Controllers\LoyaltyReportsController::class, 'index'])->name('loyalty.reports');
        Route::get('reports/{report}', [\App\Http\Controllers\LoyaltyReportsController::class, 'show'])->name('loyalty.reports.show');
    });

    Route::middleware('perm:customers.view')->prefix('programs')->group(function () {
        Route::get('accounts', [ProgramsController::class, 'accountIndex'])->name('programs.accounts');
        Route::get('accounts/{account}', [ProgramsController::class, 'accountShow'])->whereNumber('account')->name('programs.account');
        Route::get('credit-limits', [ProgramsController::class, 'limitIndex'])->name('programs.limits');
        Route::get('loyalty', [ProgramsController::class, 'loyaltyIndex'])->name('programs.loyalty');
        Route::get('loyalty/{la}', [ProgramsController::class, 'loyaltyShow'])->whereNumber('la')->name('programs.loyalty.member');
        Route::get('vouchers', [ProgramsController::class, 'voucherIndex'])->name('programs.vouchers');
        Route::get('gift-cards', [ProgramsController::class, 'cardIndex'])->name('programs.cards');
        Route::get('gift-cards/{card}', [ProgramsController::class, 'cardShow'])->whereNumber('card')->name('programs.card');
    });
    Route::middleware('perm:accounts.manage')->prefix('accounting/sales')->group(function () {
        Route::post('/', [\App\Http\Controllers\SalesRecordController::class, 'store'])->name('sales.store');
        Route::post('{record}/update', [\App\Http\Controllers\SalesRecordController::class, 'store'])->whereNumber('record')->name('sales.update');
        Route::post('{record}/post', [\App\Http\Controllers\SalesRecordController::class, 'post'])->whereNumber('record')->name('sales.post');
        Route::post('{record}/receive', [\App\Http\Controllers\SalesRecordController::class, 'receive'])->whereNumber('record')->name('sales.receive');
        Route::post('{record}/void', [\App\Http\Controllers\SalesRecordController::class, 'void'])->whereNumber('record')->name('sales.void');
    });
    Route::middleware('perm:accounts.manage')->prefix('accounting/receivables')->group(function () {
        Route::post('/', [\App\Http\Controllers\ArController::class, 'store'])->name('ar.store');
        Route::post('receive', [\App\Http\Controllers\ArController::class, 'receive'])->name('ar.receive.save');
        Route::post('recurring', [\App\Http\Controllers\ArController::class, 'saveRecurring'])->name('ar.recurring.save');
        Route::post('recurring/run', [\App\Http\Controllers\ArController::class, 'runRecurring'])->name('ar.recurring.run');
        Route::post('recurring/{recurring}/status', [\App\Http\Controllers\ArController::class, 'recurringStatus'])->whereNumber('recurring')->name('ar.recurring.status');
        Route::post('remind', [\App\Http\Controllers\ArController::class, 'remind'])->name('ar.remind');
        Route::post('allocations/{allocation}/remove', [\App\Http\Controllers\ArController::class, 'unallocate'])->whereNumber('allocation')->name('ar.unallocate');
        Route::post('{invoice}/issue', [\App\Http\Controllers\ArController::class, 'issue'])->whereNumber('invoice')->name('ar.issue');
        Route::post('{invoice}/decide', [\App\Http\Controllers\ArController::class, 'decide'])->whereNumber('invoice')->name('ar.decide');
        Route::post('{invoice}/void', [\App\Http\Controllers\ArController::class, 'void'])->whereNumber('invoice')->name('ar.void');
        Route::post('{invoice}/credit', [\App\Http\Controllers\ArController::class, 'credit'])->whereNumber('invoice')->name('ar.credit');
        Route::post('{invoice}/allocate', [\App\Http\Controllers\ArController::class, 'allocate'])->whereNumber('invoice')->name('ar.allocate');
    });
    Route::middleware('perm:accounts.manage')->prefix('programs')->group(function () {
        Route::post('accounts', [ProgramsController::class, 'accountSave'])->name('programs.account.save');
        Route::post('credit-limits/{req}/decide', [ProgramsController::class, 'limitDecide'])->whereNumber('req')->name('programs.limit.decide');
        Route::post('credit-limits/{req}/withdraw', [ProgramsController::class, 'limitWithdraw'])->whereNumber('req')->name('programs.limit.withdraw');
        Route::post('accounts/sync', [ProgramsController::class, 'accountSync'])->name('programs.account.sync');
        Route::post('accounts/{account}/status', [ProgramsController::class, 'accountStatus'])->whereNumber('account')->name('programs.account.status');
        Route::post('accounts/{account}/people', [ProgramsController::class, 'personAdd'])->whereNumber('account')->name('programs.person.add');
        Route::post('people/{person}/remove', [ProgramsController::class, 'personRemove'])->whereNumber('person')->name('programs.person.remove');
        Route::post('accounts/{account}/payment', [ProgramsController::class, 'accountPayment'])->whereNumber('account')->name('programs.account.payment');
        Route::post('accounts/{account}/adjust', [ProgramsController::class, 'accountAdjust'])->whereNumber('account')->name('programs.account.adjust');
        Route::post('account-ledger/{entry}/reverse', [ProgramsController::class, 'accountReverse'])->whereNumber('entry')->name('programs.account.reverse');
    });
    Route::middleware('perm:loyalty.manage')->prefix('programs')->group(function () {
        Route::post('loyalty/rules', [ProgramsController::class, 'loyaltyRule'])->name('programs.loyalty.rule');
        Route::post('loyalty/enroll', [ProgramsController::class, 'loyaltyEnroll'])->name('programs.loyalty.enroll');
        Route::post('loyalty/accrue', [ProgramsController::class, 'loyaltyAccrue'])->name('programs.loyalty.accrue');
        Route::post('loyalty/expire', [ProgramsController::class, 'loyaltyExpire'])->name('programs.loyalty.expire');
        Route::post('loyalty/{la}/adjust', [ProgramsController::class, 'loyaltyAdjust'])->whereNumber('la')->name('programs.loyalty.adjust');
        Route::post('loyalty/{la}/redeem', [ProgramsController::class, 'loyaltyRedeem'])->whereNumber('la')->name('programs.loyalty.redeem');
        Route::post('loyalty/{la}/status', [ProgramsController::class, 'loyaltyStatus'])->whereNumber('la')->name('programs.loyalty.status');
        Route::post('loyalty-ledger/{entry}/reverse', [ProgramsController::class, 'loyaltyReverse'])->whereNumber('entry')->name('programs.loyalty.reverse');
    });
    Route::middleware('perm:vouchers.manage')->prefix('programs')->group(function () {
        Route::post('vouchers', [ProgramsController::class, 'voucherIssue'])->name('programs.voucher.issue');
        Route::post('vouchers/{voucher}/void', [ProgramsController::class, 'voucherVoid'])->whereNumber('voucher')->name('programs.voucher.void');
        Route::post('gift-cards', [ProgramsController::class, 'cardActivate'])->name('programs.card.activate');
        Route::post('gift-cards/expire', [ProgramsController::class, 'cardExpire'])->name('programs.card.expire');
        Route::post('gift-cards/{card}/load', [ProgramsController::class, 'cardLoad'])->whereNumber('card')->name('programs.card.load');
        Route::post('gift-cards/{card}/adjust', [ProgramsController::class, 'cardAdjust'])->whereNumber('card')->name('programs.card.adjust');
        Route::post('gift-cards/{card}/void', [ProgramsController::class, 'cardVoid'])->whereNumber('card')->name('programs.card.void');
    });

    // General ledger and financial statements
    Route::middleware('perm:accounting.view')->prefix('accounting')->group(function () {
        Route::get('/', [AccountingController::class, 'index'])->name('accounting.index');
        Route::get('chart', [AccountingController::class, 'chart'])->name('accounting.chart');
        Route::get('cash-flow-items', [AccountingController::class, 'cf'])->name('accounting.cf');
        Route::get('periods', [AccountingController::class, 'periods'])->name('accounting.periods');
        Route::get('reports/{type}', [AccountingController::class, 'report'])->where('type', '[a-z_]+')->name('accounting.report');
        Route::get('journal/new', [AccountingController::class, 'create'])->middleware('perm:accounting.post')->name('accounting.new');
        Route::get('journal/{entry}', [AccountingController::class, 'show'])->whereNumber('entry')->name('accounting.show');
        Route::get('journal/{entry}/edit', [AccountingController::class, 'edit'])->whereNumber('entry')->middleware('perm:accounting.post')->name('accounting.edit');
        Route::get('dimensions', [AccountingController::class, 'dimensions'])->name('accounting.dimensions');
        Route::get('group', [\App\Http\Controllers\GroupController::class, 'index'])->name('group.index');
        Route::get('controls', [\App\Http\Controllers\ControlController::class, 'show'])->name('controls.show');
        Route::get('controls/evidence/{evidence}', [\App\Http\Controllers\ControlController::class, 'download'])->whereNumber('evidence')->name('controls.download');
        Route::get('centres', [\App\Http\Controllers\CentreController::class, 'index'])->name('centres.index');
        Route::get('receivables', [\App\Http\Controllers\ArController::class, 'index'])->name('ar.index');
        Route::get('receivables/new', [\App\Http\Controllers\ArController::class, 'create'])->middleware('perm:accounts.manage')->name('ar.create');
        Route::get('receivables/receive', [\App\Http\Controllers\ArController::class, 'receiveForm'])->middleware('perm:accounts.manage')->name('ar.receive');
        Route::get('receivables/recurring', [\App\Http\Controllers\ArController::class, 'recurring'])->name('ar.recurring');
        Route::get('receivables/{invoice}', [\App\Http\Controllers\ArController::class, 'show'])->whereNumber('invoice')->name('ar.show');
        Route::get('receivables/{invoice}/print', [\App\Http\Controllers\ArController::class, 'print'])->whereNumber('invoice')->name('ar.print');
        Route::get('sales', [\App\Http\Controllers\SalesRecordController::class, 'index'])->name('sales.index');
        Route::get('sales/new', [\App\Http\Controllers\SalesRecordController::class, 'create'])->middleware('perm:accounts.manage')->name('sales.create');
        Route::get('sales/{record}', [\App\Http\Controllers\SalesRecordController::class, 'show'])->whereNumber('record')->name('sales.show');
        Route::get('sales/{record}/edit', [\App\Http\Controllers\SalesRecordController::class, 'edit'])->whereNumber('record')->middleware('perm:accounts.manage')->name('sales.edit');
        Route::get('sales/{record}/print', [\App\Http\Controllers\SalesRecordController::class, 'print'])->whereNumber('record')->name('sales.print');
        Route::get('sales/receipts/{receipt}', [\App\Http\Controllers\SalesRecordController::class, 'receipt'])->whereNumber('receipt')->name('sales.receipt');
        Route::get('budgets', [\App\Http\Controllers\BudgetController::class, 'index'])->name('budgets.index');
        Route::get('budgets/{budget}', [\App\Http\Controllers\BudgetController::class, 'show'])->whereNumber('budget')->name('budgets.show');
        Route::get('tax', [\App\Http\Controllers\FinanceCloseController::class, 'tax'])->name('finclose.tax');
        Route::get('close', [\App\Http\Controllers\FinanceCloseController::class, 'index'])->name('finclose.index');
        Route::get('stock-reconciliation', [\App\Http\Controllers\StockReconController::class, 'index'])->name('finclose.stockrecon');
        Route::get('assets', [\App\Http\Controllers\FinanceCloseController::class, 'assets'])->name('finclose.assets');
        Route::get('deferrals', [\App\Http\Controllers\FinanceCloseController::class, 'deferrals'])->name('finclose.deferrals');
        Route::get('finance-reports', [\App\Http\Controllers\FinanceReportController::class, 'index'])->name('finreports.index');
        Route::get('finance-reports/{type}', [\App\Http\Controllers\FinanceReportController::class, 'show'])->where('type', '[a-z_]+')->name('finreports.show');
    });
    Route::middleware('perm:accounting.post')->prefix('accounting')->group(function () {
        Route::post('group/charge', [\App\Http\Controllers\GroupController::class, 'charge'])->name('group.charge');
        Route::post('group/{tx}/settle', [\App\Http\Controllers\GroupController::class, 'settle'])->whereNumber('tx')->name('group.settle');
        Route::post('controls/evidence', [\App\Http\Controllers\ControlController::class, 'upload'])->name('controls.upload');
        Route::post('centres/run', [\App\Http\Controllers\CentreController::class, 'run'])->name('centres.run');
        Route::post('budgets', [\App\Http\Controllers\BudgetController::class, 'store'])->name('budgets.store');
        Route::put('budgets/{budget}/grid', [\App\Http\Controllers\BudgetController::class, 'grid'])->whereNumber('budget')->name('budgets.grid');
        Route::post('budgets/{budget}/generate', [\App\Http\Controllers\BudgetController::class, 'generate'])->whereNumber('budget')->name('budgets.generate');
        Route::post('budgets/{budget}/scenario', [\App\Http\Controllers\BudgetController::class, 'scenario'])->whereNumber('budget')->name('budgets.scenario');
        Route::post('stock-reconciliation/sign', [\App\Http\Controllers\StockReconController::class, 'sign'])->name('finclose.stockrecon.sign');
        Route::post('stock-reconciliation/post', [\App\Http\Controllers\StockReconController::class, 'post'])->name('finclose.stockrecon.post');
        Route::post('close/depreciation', [\App\Http\Controllers\FinanceCloseController::class, 'runDepreciation'])->name('finclose.depreciation');
        Route::post('close/deferrals', [\App\Http\Controllers\FinanceCloseController::class, 'runDeferrals'])->name('finclose.rundeferrals');
        Route::post('deferrals', [\App\Http\Controllers\FinanceCloseController::class, 'saveDeferral'])->name('finclose.deferrals.save');
        Route::post('deferrals/{deferral}/cancel', [\App\Http\Controllers\FinanceCloseController::class, 'cancelDeferral'])->whereNumber('deferral')->name('finclose.deferrals.cancel');
        Route::post('sync', [AccountingController::class, 'sync'])->name('accounting.sync');
        Route::post('journal', [AccountingController::class, 'store'])->name('accounting.store');
        Route::post('journal/{entry}/decide', [AccountingController::class, 'decide'])->whereNumber('entry')->name('accounting.decide');
        Route::post('journal/{entry}/reverse', [AccountingController::class, 'reverse'])->whereNumber('entry')->name('accounting.reverse');
        Route::put('journal/{entry}', [AccountingController::class, 'update'])->whereNumber('entry')->name('accounting.update');
        Route::post('journal/{entry}/submit', [AccountingController::class, 'submit'])->whereNumber('entry')->name('accounting.submit');
        Route::post('journal/{entry}/discard', [AccountingController::class, 'discard'])->whereNumber('entry')->name('accounting.discard');
        Route::post('journal/{entry}/post', [AccountingController::class, 'postApproved'])->whereNumber('entry')->name('accounting.postapproved');
        Route::post('journal/{entry}/replace', [AccountingController::class, 'replace'])->whereNumber('entry')->name('accounting.replace');
    });
    Route::middleware('perm:accounting.manage')->prefix('accounting')->group(function () {
        Route::post('stock-reconciliation/settings', [\App\Http\Controllers\StockReconController::class, 'settings'])->name('finclose.stockrecon.settings');
        Route::post('group/company', [\App\Http\Controllers\GroupController::class, 'save'])->name('group.save');
        Route::post('group/sites', [\App\Http\Controllers\GroupController::class, 'assign'])->name('group.assign');
        Route::post('controls/scan', [\App\Http\Controllers\ControlController::class, 'scan'])->name('controls.scan');
        Route::post('controls/alerts/{alert}', [\App\Http\Controllers\ControlController::class, 'review'])->whereNumber('alert')->name('controls.review');
        Route::post('controls/sod', [\App\Http\Controllers\ControlController::class, 'waive'])->name('controls.waive');
        Route::post('controls/sod/{waiver}/remove', [\App\Http\Controllers\ControlController::class, 'unwaive'])->whereNumber('waiver')->name('controls.unwaive');
        Route::post('controls/limits', [\App\Http\Controllers\ControlController::class, 'saveLimit'])->name('controls.limit.save');
        Route::post('controls/limits/{limit}/remove', [\App\Http\Controllers\ControlController::class, 'removeLimit'])->whereNumber('limit')->name('controls.limit.remove');
        Route::post('centres', [\App\Http\Controllers\CentreController::class, 'save'])->name('centres.save');
        Route::post('budgets/{budget}/approve', [\App\Http\Controllers\BudgetController::class, 'approve'])->whereNumber('budget')->name('budgets.approve');
        Route::post('budgets/{budget}/revise', [\App\Http\Controllers\BudgetController::class, 'revise'])->whereNumber('budget')->name('budgets.revise');
        Route::post('tax/codes', [\App\Http\Controllers\FinanceCloseController::class, 'saveTaxCode'])->name('finclose.tax.save');
        Route::post('tax/etims', [\App\Http\Controllers\FinanceCloseController::class, 'saveEtims'])->name('finclose.etims.save');
        Route::post('tax/etims-events/send', [\App\Http\Controllers\FinanceCloseController::class, 'sendEtimsEvents'])->name('finclose.etims.events.send');
        Route::post('tax/etims/{invoice}', [\App\Http\Controllers\FinanceCloseController::class, 'sendEtims'])->whereNumber('invoice')->name('finclose.etims.send');
        Route::post('assets', [\App\Http\Controllers\FinanceCloseController::class, 'saveAsset'])->name('finclose.assets.save');
        Route::post('assets/{asset}/dispose', [\App\Http\Controllers\FinanceCloseController::class, 'disposeAsset'])->whereNumber('asset')->name('finclose.assets.dispose');
        Route::post('close/setting', [\App\Http\Controllers\FinanceCloseController::class, 'setting'])->name('finclose.setting');
        Route::post('chart', [AccountingController::class, 'saveAccount'])->name('accounting.chart.save');
        Route::post('dimensions', [AccountingController::class, 'saveDimension'])->name('accounting.dimensions.save');
        Route::post('cash-flow-items', [AccountingController::class, 'saveCf'])->name('accounting.cf.save');
    });
    Route::middleware('perm:accounting.close')->prefix('accounting')->group(function () {
        Route::post('close/sign', [\App\Http\Controllers\FinanceCloseController::class, 'signOff'])->name('finclose.sign');
        Route::post('close/unsign', [\App\Http\Controllers\FinanceCloseController::class, 'unsign'])->name('finclose.unsign');
        Route::post('periods/close', [AccountingController::class, 'closePeriod'])->name('accounting.periods.close');
        Route::post('periods/reopen', [AccountingController::class, 'reopenPeriod'])->name('accounting.periods.reopen');
    });

    Route::middleware('perm:purchasing.view')->get('stock-dashboard', [\App\Http\Controllers\InventoryDashboardController::class, 'index'])->name('inventory.dashboard');

    // Apportionment: cutting plans and runs
    Route::middleware('perm:purchasing.view')->get('apportionment', [\App\Http\Controllers\ApportionmentController::class, 'index'])->name('apportion.index');
    Route::middleware('perm:stock.adjust')->prefix('apportionment')->group(function () {
        Route::post('templates', [\App\Http\Controllers\ApportionmentController::class, 'save'])->name('apportion.save');
        Route::post('templates/{template}/toggle', [\App\Http\Controllers\ApportionmentController::class, 'toggle'])->whereNumber('template')->name('apportion.toggle');
        Route::post('templates/{template}/run', [\App\Http\Controllers\ApportionmentController::class, 'run'])->whereNumber('template')->name('apportion.run');
    });

    // Production, cooking, apportion, substitution
    Route::middleware('perm:purchasing.view')->get('production', [ProductionController::class, 'index'])->name('production.index');
    Route::middleware('perm:stock.adjust')->prefix('production')->group(function () {
        Route::post('make', [ProductionController::class, 'produce'])->name('production.make');
        Route::post('convert', [ProductionController::class, 'convert'])->name('production.convert');
        Route::post('substitute', [ProductionController::class, 'substitute'])->name('production.substitute');
        Route::post('{order}/void', [ProductionController::class, 'void'])->whereNumber('order')->name('production.void');
    });

    // Custody and handovers, tolerance rules
    Route::middleware('perm:stock.handover')->prefix('custody')->group(function () {
        Route::get('/', [\App\Http\Controllers\CustodyController::class, 'index'])->name('custody.index');
        Route::post('set', [\App\Http\Controllers\CustodyController::class, 'set'])->name('custody.set');
        Route::post('handovers', [\App\Http\Controllers\CustodyController::class, 'start'])->name('custody.start');
        Route::post('handovers/{handover}/sign', [\App\Http\Controllers\CustodyController::class, 'sign'])->whereNumber('handover')->name('custody.sign');
        Route::post('handovers/{handover}/cancel', [\App\Http\Controllers\CustodyController::class, 'cancel'])->whereNumber('handover')->name('custody.cancel');
    });
    Route::middleware('perm:stock.tolerance')->prefix('tolerance')->group(function () {
        Route::get('/', [\App\Http\Controllers\ToleranceController::class, 'index'])->name('tolerance.index');
        Route::post('/', [\App\Http\Controllers\ToleranceController::class, 'save'])->name('tolerance.save');
        Route::post('{rule}/toggle', [\App\Http\Controllers\ToleranceController::class, 'toggle'])->whereNumber('rule')->name('tolerance.toggle');
        Route::post('{rule}/ack', [\App\Http\Controllers\ToleranceController::class, 'ack'])->whereNumber('rule')->name('tolerance.ack');
    });

    Route::middleware('perm:stock.policy')->prefix('consumption-policy')->group(function () {
        Route::get('/', [\App\Http\Controllers\ConsumptionPolicyController::class, 'index'])->name('policy.index');
        Route::post('/', [\App\Http\Controllers\ConsumptionPolicyController::class, 'save'])->name('policy.save');
        Route::post('{policy}/toggle', [\App\Http\Controllers\ConsumptionPolicyController::class, 'toggle'])->whereNumber('policy')->name('policy.toggle');
    });

    Route::middleware('perm:stock.policy')->prefix('stock-take-plan')->group(function () {
        Route::get('/', [\App\Http\Controllers\StockTakePlanController::class, 'index'])->name('stocktake.plan');
        Route::post('/', [\App\Http\Controllers\StockTakePlanController::class, 'save'])->name('stocktake.save');
        Route::post('{rule}/toggle', [\App\Http\Controllers\StockTakePlanController::class, 'toggle'])->whereNumber('rule')->name('stocktake.toggle');
        Route::delete('{rule}', [\App\Http\Controllers\StockTakePlanController::class, 'destroy'])->whereNumber('rule')->name('stocktake.delete');
    });

    Route::middleware('perm:stock.batch')->prefix('batches')->group(function () {
        Route::get('/', [\App\Http\Controllers\BatchController::class, 'index'])->name('batches.index');
        Route::post('{batch}/{action}', [\App\Http\Controllers\BatchController::class, 'act'])->whereNumber('batch')->whereIn('action', ['hold', 'release', 'writeoff'])->name('batches.act');
    });

    // Storage requisitions: a revenue storage asks a cost storage for stock
    Route::middleware('perm:stock.requisition')->prefix('storage-requisitions')->group(function () {
        Route::get('/', [\App\Http\Controllers\StorageRequisitionController::class, 'index'])->name('srq.index');
        Route::post('/', [\App\Http\Controllers\StorageRequisitionController::class, 'request'])->name('srq.request');
        Route::post('{req}/approve', [\App\Http\Controllers\StorageRequisitionController::class, 'approve'])->whereNumber('req')->name('srq.approve');
        Route::post('{req}/{action}', [\App\Http\Controllers\StorageRequisitionController::class, 'close'])->whereNumber('req')->whereIn('action', ['reject', 'cancel'])->name('srq.close');
        Route::post('{req}/issue', [\App\Http\Controllers\StorageRequisitionController::class, 'issue'])->whereNumber('req')->name('srq.issue');
    });

    // Returns, write-offs, storage transfers, landed costs, statements, cost corrections
    Route::middleware('perm:purchasing.view')->prefix('docs')->group(function () {
        Route::get('returns', [PurchasingDocsController::class, 'returns'])->name('docs.returns');
        Route::get('returns/{ret}', [PurchasingDocsController::class, 'returnShow'])->whereNumber('ret')->name('docs.returns.show');
        Route::get('write-offs', [PurchasingDocsController::class, 'writeoffs'])->name('docs.writeoffs');
        Route::get('write-offs/{wo}', [PurchasingDocsController::class, 'writeoffShow'])->whereNumber('wo')->name('docs.writeoffs.show');
        Route::get('storage-transfers', [PurchasingDocsController::class, 'storageTransfers'])->name('docs.storage_transfers');
        Route::get('landed-costs', [PurchasingDocsController::class, 'landed'])->name('docs.landed');
        Route::get('statements', [PurchasingDocsController::class, 'statement'])->name('docs.statement');
        Route::get('cost-corrections', [PurchasingDocsController::class, 'corrections'])->name('docs.corrections');
    });
    Route::middleware('perm:purchasing.manage')->prefix('docs')->group(function () {
        Route::post('returns', [PurchasingDocsController::class, 'returnSave'])->name('docs.returns.create');
        Route::post('returns/{ret}', [PurchasingDocsController::class, 'returnSave'])->whereNumber('ret')->name('docs.returns.update');
        Route::post('returns/{ret}/{action}', [PurchasingDocsController::class, 'returnAct'])->whereNumber('ret')->whereIn('action', ['post', 'cancel', 'void'])->name('docs.returns.act');
        Route::post('landed-costs', [PurchasingDocsController::class, 'landedAdd'])->name('docs.landed.add');
        Route::post('landed-costs/{cost}/void', [PurchasingDocsController::class, 'landedVoid'])->whereNumber('cost')->name('docs.landed.void');
    });
    Route::middleware('perm:stock.adjust')->prefix('docs')->group(function () {
        Route::post('write-offs', [PurchasingDocsController::class, 'writeoffSave'])->name('docs.writeoffs.create');
        Route::post('write-offs/{wo}', [PurchasingDocsController::class, 'writeoffSave'])->whereNumber('wo')->name('docs.writeoffs.update');
        Route::post('write-offs/{wo}/{action}', [PurchasingDocsController::class, 'writeoffAct'])->whereNumber('wo')->whereIn('action', ['post', 'cancel', 'void'])->name('docs.writeoffs.act');
    });
    Route::middleware('perm:stock.transfer')->prefix('docs')->group(function () {
        Route::post('storage-transfers', [PurchasingDocsController::class, 'storageTransferPost'])->name('docs.storage_transfers.post');
        Route::post('storage-transfers/{transfer}/return', [PurchasingDocsController::class, 'storageTransferReturn'])->whereNumber('transfer')->name('docs.storage_transfers.return');
        Route::post('storage-transfers/{transfer}/void', [PurchasingDocsController::class, 'storageTransferVoid'])->whereNumber('transfer')->name('docs.storage_transfers.void');
    });
    Route::middleware('perm:purchasing.approve')->post('docs/cost-corrections', [PurchasingDocsController::class, 'correctionsRun'])->name('docs.corrections.run');

    // Supplier invoices (the service checks the specific permission and site)
    Route::middleware('perm:purchasing.view')->prefix('invoices')->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('new', [InvoiceController::class, 'form'])->name('invoices.new');
        Route::get('{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
        Route::get('{invoice}/edit', [InvoiceController::class, 'edit'])->whereNumber('invoice')->name('invoices.edit');
    });
    Route::post('invoices/{invoice}/edit', [InvoiceController::class, 'update'])->whereNumber('invoice')->middleware('perm:purchasing.manage')->name('invoices.update');
    Route::post('invoices/adjustments/{adjustment}/{decision}', [InvoiceController::class, 'adjustment'])->whereNumber('adjustment')->whereIn('decision', ['approve', 'reject'])->middleware('perm:purchasing.view')->name('invoices.adjustment');
    Route::post('invoices/new', [InvoiceController::class, 'store'])->middleware('perm:purchasing.manage')->name('invoices.store');
    Route::post('invoices/{invoice}/{action}', [InvoiceController::class, 'act'])->whereNumber('invoice')->whereIn('action', ['approve', 'dispute', 'void'])->middleware('perm:purchasing.view')->name('invoices.act');

    // Finance (the service checks the specific permission, account site and states)
    Route::middleware('perm:finance.view')->prefix('finance')->group(function () {
        Route::get('accounts', [FinanceController::class, 'accounts'])->name('finance.accounts');
        Route::get('accounts/{account}', [FinanceController::class, 'account'])->whereNumber('account')->name('finance.account');
        Route::get('documents/{doc}', [FinanceController::class, 'document'])->whereNumber('doc')->name('finance.doc');
        Route::get('payments', [FinanceController::class, 'payments'])->name('finance.payments');
        Route::get('payments/new', [FinanceController::class, 'newPayment'])->name('finance.payment.new');
        Route::get('payments/{batch}', [FinanceController::class, 'payment'])->whereNumber('batch')->name('finance.payment');
    });
    Route::middleware('perm:finance.manage')->prefix('finance')->group(function () {
        Route::post('accounts', [FinanceController::class, 'saveAccount'])->name('finance.accounts.save');
        Route::post('accounts/{account}/record', [FinanceController::class, 'record'])->whereNumber('account')->name('finance.record');
        Route::post('accounts/{account}/transfer', [FinanceController::class, 'transfer'])->whereNumber('account')->name('finance.transfer');
        Route::post('accounts/{account}/safe-withdraw', [FinanceController::class, 'safeWithdraw'])->whereNumber('account')->name('finance.safe.withdraw');
        Route::post('payments/new', [FinanceController::class, 'createPayment'])->name('finance.payment.create');
    });
    Route::post('finance/entries/{entry}/reverse', [FinanceController::class, 'reverse'])->whereNumber('entry')->middleware('perm:finance.approve')->name('finance.reverse');
    Route::post('finance/payments/{batch}/{action}', [FinanceController::class, 'paymentAct'])->whereNumber('batch')->whereIn('action', ['approve', 'pay', 'cancel', 'void'])->middleware('perm:finance.view')->name('finance.payment.act');

    // Currencies and exchange rates (16b)
    Route::middleware('perm:finance.view')->prefix('finance/fx')->group(function () {
        Route::get('/', [\App\Http\Controllers\FxController::class, 'index'])->name('fx.index');
        Route::get('currencies', [\App\Http\Controllers\FxController::class, 'currencies'])->name('fx.currencies');
        Route::get('report', [\App\Http\Controllers\FxController::class, 'report'])->name('fx.report');
        Route::get('export', [\App\Http\Controllers\FxController::class, 'export'])->name('fx.export');
        Route::get('import', [\App\Http\Controllers\FxController::class, 'importForm'])->name('fx.import.form');
    });
    Route::middleware('perm:finance.manage')->prefix('finance/fx')->group(function () {
        Route::post('/', [\App\Http\Controllers\FxController::class, 'propose'])->name('fx.propose');
        Route::post('import', [\App\Http\Controllers\FxController::class, 'import'])->name('fx.import');
        Route::post('currencies', [\App\Http\Controllers\FxController::class, 'saveCurrency'])->name('fx.currencies.save');
        Route::post('resolve', [\App\Http\Controllers\FxController::class, 'resolve'])->name('fx.resolve');
        Route::post('{rate}/withdraw', [\App\Http\Controllers\FxController::class, 'act'])->whereNumber('rate')->defaults('action', 'withdraw')->name('fx.withdraw');
    });
    Route::middleware('perm:finance.approve')->prefix('finance/fx')->group(function () {
        Route::post('reporting', [\App\Http\Controllers\FxController::class, 'reporting'])->name('fx.reporting');
        Route::post('settings', [\App\Http\Controllers\FxController::class, 'settings'])->name('fx.settings');
        Route::post('{rate}/expire', [\App\Http\Controllers\FxController::class, 'expire'])->whereNumber('rate')->name('fx.expire');
        Route::post('{rate}/{action}', [\App\Http\Controllers\FxController::class, 'act'])->whereNumber('rate')->whereIn('action', ['approve', 'reject'])->name('fx.act');
    });

    // Settlement reconciliation
    Route::middleware('perm:finance.view')->prefix('finance/settlements')->group(function () {
        Route::get('/', [SettlementController::class, 'index'])->name('settlements.index');
        Route::get('missing', [SettlementController::class, 'missing'])->name('settlements.missing');
        Route::get('{import}', [SettlementController::class, 'show'])->whereNumber('import')->name('settlements.show');
    });
    Route::middleware('perm:finance.manage')->prefix('finance/settlements')->group(function () {
        Route::post('import', [SettlementController::class, 'import'])->name('settlements.import');
        Route::post('{import}/rematch', [SettlementController::class, 'rematch'])->whereNumber('import')->name('settlements.rematch');
        Route::post('lines/{tx}/link', [SettlementController::class, 'link'])->whereNumber('tx')->name('settlements.link');
    });
    Route::post('finance/settlements/lines/{tx}/accept', [SettlementController::class, 'accept'])->whereNumber('tx')->middleware('perm:finance.approve')->name('settlements.accept');

    // Bank statements and reconciliation (the service checks permission, site scope and states)
    Route::middleware('perm:finance.view')->prefix('finance/bank')->group(function () {
        Route::get('/', [BankController::class, 'index'])->name('bank.index');
        Route::get('{account}', [BankController::class, 'show'])->whereNumber('account')->name('bank.show');
    });
    Route::middleware('perm:finance.manage')->prefix('finance/bank')->group(function () {
        Route::post('{account}/import', [BankController::class, 'import'])->whereNumber('account')->name('bank.import');
        Route::post('{account}/match', [BankController::class, 'match'])->whereNumber('account')->name('bank.match');
        Route::post('lines/{line}/link', [BankController::class, 'link'])->whereNumber('line')->name('bank.link');
        Route::post('lines/{line}/post', [BankController::class, 'post'])->whereNumber('line')->name('bank.post');
    });
    Route::middleware('perm:finance.approve')->prefix('finance/bank/lines')->group(function () {
        Route::post('{line}/ignore', [BankController::class, 'ignore'])->whereNumber('line')->name('bank.ignore');
        Route::post('{line}/reopen', [BankController::class, 'reopen'])->whereNumber('line')->name('bank.reopen');
    });

    // HR: directory, lifecycle, documents and POS access (the service checks permission, site scope and states)
    Route::middleware('perm:hr.view')->prefix('hr')->group(function () {
        Route::get('/', [HrController::class, 'index'])->name('hr.index');
        Route::get('employees', [HrController::class, 'employees'])->name('hr.employees');
        Route::get('employees/new', [HrController::class, 'form'])->middleware('perm:hr.manage')->name('hr.new');
        Route::get('employees/{employee}', [HrController::class, 'show'])->whereNumber('employee')->name('hr.show');
        Route::get('employees/{employee}/edit', [HrController::class, 'form'])->whereNumber('employee')->middleware('perm:hr.manage')->name('hr.edit');
        Route::get('setup', [HrController::class, 'setup'])->name('hr.setup');
    });
    // Till (POS) rights live in Administration > Access control, next to the Back Office rights. The old HR address still works.
    Route::get('hr/permissions', fn () => redirect()->route('hr.perms'));
    Route::middleware('perm:access.view')->prefix('administration/access/till')->group(function () {
        Route::get('/', [\App\Http\Controllers\PosPermissionController::class, 'index'])->name('hr.perms');
        Route::get('insert', [\App\Http\Controllers\PosPermissionController::class, 'insertPreview'])->name('hr.perms.insert');
        Route::get('people', [\App\Http\Controllers\PosPermissionController::class, 'people'])->name('hr.perms.people');
        Route::get('menu', [\App\Http\Controllers\PosPermissionController::class, 'menu'])->name('hr.perms.menu');
        Route::get('person/{type}/{id}', [\App\Http\Controllers\PosPermissionController::class, 'person'])->whereIn('type', ['employee', 'user'])->whereNumber('id')->name('hr.perms.person');
    });
    Route::middleware('perm:access.manage')->prefix('administration/access/till')->group(function () {
        Route::post('cell', [\App\Http\Controllers\PosPermissionController::class, 'cell'])->name('hr.perms.cell');
        Route::post('group', [\App\Http\Controllers\PosPermissionController::class, 'group'])->name('hr.perms.group');
        Route::post('menu', [\App\Http\Controllers\PosPermissionController::class, 'menuSet'])->name('hr.perms.menu.set');
        Route::post('insert', [\App\Http\Controllers\PosPermissionController::class, 'insertApply'])->name('hr.perms.insert.apply');
        Route::post('person/{type}/{id}', [\App\Http\Controllers\PosPermissionController::class, 'personCell'])->whereIn('type', ['employee', 'user'])->whereNumber('id')->name('hr.perms.person.cell');
        Route::post('person/{type}/{id}/clear', [\App\Http\Controllers\PosPermissionController::class, 'personClear'])->whereIn('type', ['employee', 'user'])->whereNumber('id')->name('hr.perms.person.clear');
    });
    Route::middleware('perm:hr.manage')->prefix('hr')->group(function () {
        Route::post('employees/new', [HrController::class, 'save'])->name('hr.create');
        Route::post('employees/{employee}/edit', [HrController::class, 'save'])->whereNumber('employee')->name('hr.update');
        Route::post('employees/{employee}/act/{action}', [HrController::class, 'act'])->whereNumber('employee')->whereIn('action', ['activate', 'suspend', 'reinstate', 'terminate', 'rehire'])->name('hr.act');
        Route::post('employees/{employee}/assign', [HrController::class, 'assign'])->whereNumber('employee')->name('hr.assign');
        Route::post('assignments/{assignment}/end', [HrController::class, 'endAssignment'])->whereNumber('assignment')->name('hr.assign.end');
        Route::post('employees/{employee}/template', [HrController::class, 'template'])->whereNumber('employee')->name('hr.template');
        Route::post('employees/{employee}/pin', [HrController::class, 'issuePin'])->whereNumber('employee')->name('hr.pin');
        Route::post('employees/{employee}/pin/revoke', [HrController::class, 'revokePin'])->whereNumber('employee')->name('hr.pin.revoke');
        Route::post('setup/department', [HrController::class, 'saveDepartment'])->name('hr.department');
        Route::post('setup/title', [HrController::class, 'saveTitle'])->name('hr.title');
        Route::post('setup/settlement', [HrController::class, 'saveSettlement'])->name('hr.settlement');
        Route::post('setup/title/restore', [HrController::class, 'restoreTitles'])->name('hr.title.restore');
    });
    Route::post('hr/setup/template', [HrController::class, 'saveTemplate'])->middleware('perm:hr.approve')->name('hr.template.save');
    Route::middleware('perm:hr.documents')->prefix('hr')->group(function () {
        Route::post('employees/{employee}/documents', [HrController::class, 'addDocument'])->whereNumber('employee')->name('hr.doc.add');
        Route::get('documents/{document}', [HrController::class, 'document'])->whereNumber('document')->name('hr.doc.open');
        Route::post('documents/{document}/remove', [HrController::class, 'removeDocument'])->whereNumber('document')->name('hr.doc.remove');
        Route::get('compliance', [HrController::class, 'compliance'])->name('hr.compliance');
        Route::get('teams', [\App\Http\Controllers\WaiterTeamController::class, 'index'])->name('hr.teams');
        Route::post('teams', [\App\Http\Controllers\WaiterTeamController::class, 'save'])->name('hr.teams.create');
        Route::post('teams/{team}', [\App\Http\Controllers\WaiterTeamController::class, 'save'])->whereNumber('team')->name('hr.teams.save');
        Route::delete('teams/{team}', [\App\Http\Controllers\WaiterTeamController::class, 'destroy'])->whereNumber('team')->name('hr.teams.delete');
        Route::post('compliance/kinds', [HrController::class, 'saveKind'])->middleware('perm:hr.approve')->name('hr.compliance.kind');
        Route::post('compliance/kinds/{kind}/rota', [HrController::class, 'rotaRule'])->whereNumber('kind')->middleware('perm:hr.approve')->name('hr.compliance.rota');
    });

    // Leave, rota and attendance (the services check permission, site scope and states)
    Route::middleware('perm:hr.view')->prefix('hr')->group(function () {
        Route::get('leave', [LeaveController::class, 'index'])->name('leave.index');
        Route::get('leave/new', [LeaveController::class, 'form'])->middleware('perm:hr.manage')->name('leave.new');
        Route::get('leave/calendar', [LeaveController::class, 'calendar'])->name('leave.calendar');
        Route::get('leave/{leave}', [LeaveController::class, 'show'])->whereNumber('leave')->name('leave.show');
        Route::get('leave/{leave}/file', [LeaveController::class, 'file'])->whereNumber('leave')->middleware('perm:hr.manage')->name('leave.file');
        Route::post('leave/{leave}/recommend', [LeaveController::class, 'recommend'])->whereNumber('leave')->middleware('perm:hr.manage')->name('leave.recommend');
        Route::get('leave/balances/{employee}', [LeaveController::class, 'balances'])->whereNumber('employee')->name('leave.balances');
        Route::post('leave/{leave}/{action}', [LeaveController::class, 'act'])->whereNumber('leave')->whereIn('action', ['approve', 'reject', 'cancel'])->name('leave.act');
        Route::get('roster', [RosterController::class, 'week'])->name('roster.week');
        Route::get('roster/calendar', [RosterController::class, 'calendar'])->name('roster.calendar');
        Route::get('roster/types', [RosterController::class, 'types'])->name('roster.types');
        Route::get('attendance', [TimeController::class, 'attendance'])->name('time.attendance');
        Route::get('attendance/live', [\App\Http\Controllers\AttendanceLiveController::class, 'index'])->name('time.live');
        Route::get('attendance/live/data', [\App\Http\Controllers\AttendanceLiveController::class, 'data'])->name('time.live.data');
        Route::get('timesheet', [TimeController::class, 'timesheet'])->name('time.timesheet');
        Route::get('labour', [TimeController::class, 'labour'])->name('time.labour');
    });
    Route::middleware('perm:hr.manage')->prefix('hr/sops')->group(function () {
        Route::get('/', [\App\Http\Controllers\SopController::class, 'index'])->name('sops.index');
        Route::get('new', [\App\Http\Controllers\SopController::class, 'edit'])->name('sops.create');
        Route::post('/', [\App\Http\Controllers\SopController::class, 'save'])->name('sops.save');
        Route::get('{sop}', [\App\Http\Controllers\SopController::class, 'show'])->whereNumber('sop')->name('sops.show');
        Route::get('{sop}/edit', [\App\Http\Controllers\SopController::class, 'edit'])->whereNumber('sop')->name('sops.edit');
        Route::post('{sop}/toggle', [\App\Http\Controllers\SopController::class, 'toggle'])->whereNumber('sop')->name('sops.toggle');
    });
    Route::middleware('perm:tasks.manage')->prefix('hr/inspections')->group(function () {
        Route::get('/', [\App\Http\Controllers\InspectionController::class, 'index'])->name('inspections.index');
        Route::get('new', [\App\Http\Controllers\InspectionController::class, 'form'])->name('inspections.new');
        Route::post('/', [\App\Http\Controllers\InspectionController::class, 'store'])->name('inspections.store');
        Route::get('forms', [\App\Http\Controllers\InspectionController::class, 'templates'])->name('inspections.templates');
        Route::post('forms', [\App\Http\Controllers\InspectionController::class, 'saveTemplate'])->name('inspections.template.save');
        Route::post('forms/{tpl}/toggle', [\App\Http\Controllers\InspectionController::class, 'toggleTemplate'])->whereNumber('tpl')->name('inspections.template.toggle');
        Route::delete('forms/{tpl}', [\App\Http\Controllers\InspectionController::class, 'deleteTemplate'])->whereNumber('tpl')->name('inspections.template.delete');
    });
    Route::middleware('perm:tasks.manage')->prefix('hr/tasks')->group(function () {
        Route::get('/', [\App\Http\Controllers\TaskController::class, 'board'])->name('tasks.board');
        Route::post('/', [\App\Http\Controllers\TaskController::class, 'create'])->name('tasks.create');
        Route::get('templates', [\App\Http\Controllers\TaskController::class, 'templates'])->name('tasks.templates');
        Route::post('templates', [\App\Http\Controllers\TaskController::class, 'saveTemplate'])->name('tasks.template.save');
        Route::post('templates/{tpl}/toggle', [\App\Http\Controllers\TaskController::class, 'toggleTemplate'])->whereNumber('tpl')->name('tasks.template.toggle');
        Route::delete('templates/{tpl}', [\App\Http\Controllers\TaskController::class, 'deleteTemplate'])->whereNumber('tpl')->name('tasks.template.delete');
        Route::get('photos/{photo}', [\App\Http\Controllers\TaskController::class, 'photo'])->whereNumber('photo')->name('tasks.photo');
        Route::post('{task}/check', [\App\Http\Controllers\TaskController::class, 'check'])->whereNumber('task')->name('tasks.check');
        Route::post('{task}/cancel', [\App\Http\Controllers\TaskController::class, 'cancel'])->whereNumber('task')->name('tasks.cancel');
    });
    Route::middleware('perm:hr.manage')->prefix('hr')->group(function () {
        Route::post('leave', [LeaveController::class, 'create'])->name('leave.create');
        Route::post('leave/balances/{employee}/adjust', [LeaveController::class, 'adjust'])->whereNumber('employee')->name('leave.adjust');
        Route::post('leave/holidays', [LeaveController::class, 'addHoliday'])->name('leave.holiday.add');
        Route::post('leave/holidays/{holiday}/remove', [LeaveController::class, 'removeHoliday'])->whereNumber('holiday')->name('leave.holiday.remove');
        Route::post('roster/types', [RosterController::class, 'saveType'])->name('roster.type.create');
        Route::post('roster/types/{type}', [RosterController::class, 'saveType'])->whereNumber('type')->name('roster.type.update');
        Route::post('roster/types/{type}/delete', [RosterController::class, 'deleteType'])->whereNumber('type')->name('roster.type.delete');
        Route::post('roster/shifts', [RosterController::class, 'save'])->name('roster.shift.create');
        Route::post('roster/shifts/{shift}', [RosterController::class, 'save'])->whereNumber('shift')->name('roster.shift.update');
        Route::post('roster/shifts/{shift}/delete', [RosterController::class, 'delete'])->whereNumber('shift')->name('roster.shift.delete');
        Route::post('roster/publish', [RosterController::class, 'publish'])->name('roster.publish');
        Route::post('roster/copy', [RosterController::class, 'copy'])->name('roster.copy');
        Route::post('roster/availability/{employee}', [RosterController::class, 'addUnavailability'])->whereNumber('employee')->name('roster.avail.add');
        Route::post('roster/availability/{unavailability}/remove', [RosterController::class, 'removeUnavailability'])->whereNumber('unavailability')->name('roster.avail.remove');
        Route::post('attendance/add', [TimeController::class, 'add'])->name('time.add');
        Route::post('attendance/{record}/correct', [TimeController::class, 'correct'])->whereNumber('record')->name('time.correct');
    });
    Route::post('hr/leave/types', [LeaveController::class, 'saveType'])->middleware('perm:hr.approve')->name('leave.type.save');
    Route::post('hr/leave/grant-annual', [LeaveController::class, 'grantAnnual'])->middleware('perm:hr.approve')->name('leave.grant');

    // Customers (organisation-wide; the service checks each action)
    Route::middleware('perm:customers.view')->prefix('customers')->group(function () {
        Route::get('/', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('export.csv', [CustomerController::class, 'exportAll'])->name('customers.export');
        Route::get('duplicates', [CustomerController::class, 'duplicates'])->name('customers.duplicates');
        Route::get('retention', [CustomerController::class, 'retention'])->name('customers.retention');
        Route::get('import', [CustomerController::class, 'importForm'])->middleware('perm:customers.manage')->name('customers.import.form');
        Route::get('new', [CustomerController::class, 'form'])->middleware('perm:customers.manage')->name('customers.new');
        Route::get('{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
        Route::get('{customer}/edit', [CustomerController::class, 'form'])->whereNumber('customer')->middleware('perm:customers.manage')->name('customers.edit');
        Route::get('{customer}/data.json', [CustomerController::class, 'export'])->whereNumber('customer')->middleware('perm:customers.sensitive')->name('customers.data');
    });
    Route::middleware('perm:customers.manage')->prefix('customers')->group(function () {
        Route::post('import', [CustomerController::class, 'import'])->name('customers.import');
        Route::post('new', [CustomerController::class, 'save'])->name('customers.create');
        Route::post('{customer}/edit', [CustomerController::class, 'save'])->whereNumber('customer')->name('customers.update');
        Route::post('{customer}/status/{status}', [CustomerController::class, 'status'])->whereNumber('customer')->whereIn('status', ['active', 'inactive'])->name('customers.status');
        Route::post('{customer}/contacts', [CustomerController::class, 'addContact'])->whereNumber('customer')->name('customers.contact.add');
        Route::post('contacts/{contact}/remove', [CustomerController::class, 'removeContact'])->whereNumber('contact')->name('customers.contact.remove');
        Route::post('contacts/{contact}/primary', [CustomerController::class, 'primaryContact'])->whereNumber('contact')->name('customers.contact.primary');
        Route::post('{customer}/addresses', [CustomerController::class, 'saveAddress'])->whereNumber('customer')->name('customers.address.save');
        Route::post('addresses/{address}/remove', [CustomerController::class, 'removeAddress'])->whereNumber('address')->name('customers.address.remove');
        Route::post('{customer}/consent', [CustomerController::class, 'consent'])->whereNumber('customer')->name('customers.consent');
        Route::post('{customer}/requests', [CustomerController::class, 'openRequest'])->whereNumber('customer')->name('customers.request.open');
        Route::post('requests/{creq}/close', [CustomerController::class, 'closeRequest'])->whereNumber('creq')->name('customers.request.close');
    });
    Route::middleware('perm:customers.merge')->prefix('customers')->group(function () {
        Route::post('merge', [CustomerController::class, 'merge'])->name('customers.merge');
        Route::post('dismiss', [CustomerController::class, 'dismiss'])->name('customers.dismiss');
        Route::post('merges/{merge}/undo', [CustomerController::class, 'unmerge'])->whereNumber('merge')->name('customers.unmerge');
    });
    Route::post('customers/{customer}/erase', [CustomerController::class, 'erase'])->whereNumber('customer')->middleware('perm:customers.erase')->name('customers.erase');

    // Payroll (organisation-wide: the service also requires access to every site)
    Route::middleware('perm:payroll.view')->prefix('payroll/incentives')->group(function () {
        Route::get('/', [IncentiveController::class, 'index'])->name('incentives.index');
        Route::get('new', [IncentiveController::class, 'form'])->name('incentives.new');
        Route::get('{program}', [IncentiveController::class, 'show'])->whereNumber('program')->name('incentives.show');
        Route::get('{program}/edit', [IncentiveController::class, 'form'])->whereNumber('program')->name('incentives.edit');
    });
    Route::middleware('perm:payroll.manage')->prefix('payroll/incentives')->group(function () {
        Route::post('/', [IncentiveController::class, 'save'])->name('incentives.save');
        Route::post('calculate', [IncentiveController::class, 'calculate'])->name('incentives.calculate');
        Route::post('{program}', [IncentiveController::class, 'save'])->whereNumber('program')->name('incentives.update');
        Route::post('payroll/{run}', [IncentiveController::class, 'toPayroll'])->whereNumber('run')->name('incentives.payroll');
    });
    Route::middleware('perm:payroll.view')->prefix('payroll')->group(function () {
        Route::get('/', [PayrollController::class, 'index'])->name('payroll.index');
        Route::get('rates', [PayrollController::class, 'ratesIndex'])->name('payroll.rates');
        Route::get('people', [PayrollController::class, 'people'])->name('payroll.people');
        Route::get('people/{employee}', [PayrollController::class, 'employee'])->whereNumber('employee')->name('payroll.employee');
        Route::get('components', [PayrollController::class, 'components'])->name('payroll.components');
        Route::get('charges', [PayrollController::class, 'charges'])->name('payroll.charges');
        Route::get('slips/{payslip}', [PayrollController::class, 'slip'])->whereNumber('payslip')->name('payroll.slip');
        Route::get('runs/{run}', [PayrollController::class, 'show'])->whereNumber('run')->name('payroll.show');
        Route::get('runs/{run}/edit', [PayrollController::class, 'edit'])->whereNumber('run')->name('payroll.edit');
        Route::get('runs/{run}/register.csv', [PayrollController::class, 'register'])->whereNumber('run')->name('payroll.register');
    });
    Route::middleware('perm:payroll.manage')->prefix('payroll')->group(function () {
        Route::post('runs', [PayrollController::class, 'create'])->name('payroll.create');
        Route::post('runs/{run}/edit', [PayrollController::class, 'update'])->whereNumber('run')->name('payroll.update');
        Route::post('runs/{run}/calculate', [PayrollController::class, 'calculate'])->whereNumber('run')->name('payroll.calculate');
        Route::post('runs/{run}/charge', [PayrollController::class, 'deductCharge'])->whereNumber('run')->name('payroll.charge.deduct');
        Route::post('charge-deductions/{deduction}/undo', [PayrollController::class, 'undoDeduction'])->whereNumber('deduction')->name('payroll.charge.undo');
        Route::post('charges/{charge}/waive', [PayrollController::class, 'waiveCharge'])->whereNumber('charge')->name('payroll.charge.waive');
        Route::post('charges/{charge}/pay', [PayrollController::class, 'payCharge'])->whereNumber('charge')->name('payroll.charge.pay');
        Route::post('charge-payments/{payment}/undo', [PayrollController::class, 'undoPayment'])->whereNumber('payment')->name('payroll.charge.pay.undo');
        Route::post('runs/{run}/adjust', [PayrollController::class, 'adjust'])->whereNumber('run')->name('payroll.adjust');
        Route::post('adjustments/{adjustment}/remove', [PayrollController::class, 'removeAdjustment'])->whereNumber('adjustment')->name('payroll.adjust.remove');
        Route::post('runs/{run}/send', [PayrollController::class, 'send'])->whereNumber('run')->name('payroll.send');
        Route::post('rates', [PayrollController::class, 'rateSave'])->name('payroll.rate.save');
        Route::post('rates/{rate}/delete', [PayrollController::class, 'rateDelete'])->whereNumber('rate')->name('payroll.rate.delete');
        Route::post('components', [PayrollController::class, 'saveComponent'])->name('payroll.component.save');
        Route::post('people/{employee}/profile', [PayrollController::class, 'saveProfile'])->whereNumber('employee')->name('payroll.profile');
        Route::post('people/{employee}/ids', [PayrollController::class, 'saveIds'])->whereNumber('employee')->name('payroll.ids');
        Route::post('people/{employee}/items', [PayrollController::class, 'addItem'])->whereNumber('employee')->name('payroll.item.add');
        Route::post('items/{item}/end', [PayrollController::class, 'endItem'])->whereNumber('item')->name('payroll.item.end');
    });
    Route::middleware('perm:payroll.approve')->prefix('payroll')->group(function () {
        Route::post('rates/{rate}/approve', [PayrollController::class, 'rateApprove'])->whereNumber('rate')->name('payroll.rate.approve');
    });
    Route::post('payroll/runs/{run}/{action}', [PayrollController::class, 'act'])->whereNumber('run')->whereIn('action', array_keys(\App\Services\PayrollService::MOVES))->middleware('perm:payroll.view')->name('payroll.act');

    // Expense claims (the service checks ownership, permission and states)
    Route::get('expenses', [ExpenseController::class, 'index'])->middleware('perm:expenses.claim')->name('expenses.index');
    Route::middleware('perm:expenses.claim')->prefix('expenses')->group(function () {
        Route::get('new', [ExpenseController::class, 'form'])->name('expenses.new');
        Route::post('new', [ExpenseController::class, 'save'])->name('expenses.create');
        Route::get('{expense}/edit', [ExpenseController::class, 'form'])->whereNumber('expense')->name('expenses.edit');
        Route::post('{expense}/edit', [ExpenseController::class, 'save'])->whereNumber('expense')->name('expenses.update');
        Route::post('{expense}/receipts', [ExpenseController::class, 'attach'])->whereNumber('expense')->name('expenses.receipt.add');
        Route::post('{expense}/receipts/{receipt}/apply', [ExpenseController::class, 'applyReceipt'])->whereNumber(['expense', 'receipt'])->name('expenses.receipt.apply');
        Route::get('receipts/{receipt}', [ExpenseController::class, 'receipt'])->whereNumber('receipt')->name('expenses.receipt.open');
        Route::get('{expense}', [ExpenseController::class, 'show'])->whereNumber('expense')->name('expenses.show');
        Route::post('{expense}/{action}', [ExpenseController::class, 'act'])->whereNumber('expense')->whereIn('action', array_keys(\App\Services\ExpenseService::MOVES))->name('expenses.act');
    });
    // Petty cash vouchers, standing payments with their automatic bills, and the cash position.
    Route::middleware('perm:expenses.claim')->prefix('petty-cash')->group(function () {
        Route::get('/', [\App\Http\Controllers\PettyCashController::class, 'index'])->name('petty.index');
        Route::get('new', [\App\Http\Controllers\PettyCashController::class, 'form'])->name('petty.new');
        Route::post('new', [\App\Http\Controllers\PettyCashController::class, 'save'])->name('petty.create');
        Route::get('{voucher}', [\App\Http\Controllers\PettyCashController::class, 'show'])->whereNumber('voucher')->name('petty.show');
        Route::get('{voucher}/edit', [\App\Http\Controllers\PettyCashController::class, 'form'])->whereNumber('voucher')->name('petty.edit');
        Route::post('{voucher}/edit', [\App\Http\Controllers\PettyCashController::class, 'save'])->whereNumber('voucher')->name('petty.update');
        Route::post('{voucher}/{action}', [\App\Http\Controllers\PettyCashController::class, 'act'])->whereNumber('voucher')->whereIn('action', array_keys(\App\Services\PettyCashService::MOVES))->name('petty.act');
    });
    Route::post('petty-cash/topup/{account}', [\App\Http\Controllers\PettyCashController::class, 'topUp'])->whereNumber('account')->middleware('perm:finance.manage')->name('petty.topup');
    Route::middleware('perm:finance.view')->prefix('finance')->group(function () {
        Route::get('cash-position', [\App\Http\Controllers\CashPositionController::class, 'index'])->name('cash.position');
        Route::get('bills', [\App\Http\Controllers\RecurringBillController::class, 'bills'])->name('bills.index');
        Route::get('bills/{bill}', [\App\Http\Controllers\RecurringBillController::class, 'bill'])->whereNumber('bill')->name('bills.show');
        Route::get('standing-payments', [\App\Http\Controllers\RecurringBillController::class, 'templates'])->name('bills.templates');
    });
    Route::middleware('perm:finance.manage')->prefix('finance')->group(function () {
        Route::post('bills/generate', [\App\Http\Controllers\RecurringBillController::class, 'generate'])->name('bills.generate');
        Route::post('bills/{bill}/edit', [\App\Http\Controllers\RecurringBillController::class, 'billSave'])->whereNumber('bill')->name('bills.update');
        Route::post('bills/{bill}/pay', [\App\Http\Controllers\RecurringBillController::class, 'billPay'])->whereNumber('bill')->name('bills.pay');
        Route::post('bills/{bill}/{action}', [\App\Http\Controllers\RecurringBillController::class, 'billAct'])->whereNumber('bill')->whereIn('action', ['unpay', 'cancel'])->name('bills.act');
        Route::get('standing-payments/new', [\App\Http\Controllers\RecurringBillController::class, 'form'])->name('bills.template.new');
        Route::post('standing-payments/new', [\App\Http\Controllers\RecurringBillController::class, 'save'])->name('bills.template.create');
        Route::get('standing-payments/{payment}/edit', [\App\Http\Controllers\RecurringBillController::class, 'form'])->whereNumber('payment')->name('bills.template.edit');
        Route::post('standing-payments/{payment}/edit', [\App\Http\Controllers\RecurringBillController::class, 'save'])->whereNumber('payment')->name('bills.template.update');
        Route::post('standing-payments/{payment}/toggle', [\App\Http\Controllers\RecurringBillController::class, 'toggle'])->whereNumber('payment')->name('bills.template.toggle');
    });
    Route::get('expenses-policy', [ExpenseController::class, 'policy'])->middleware('perm:finance.manage')->name('expenses.policy');
    Route::post('expenses-policy', [ExpenseController::class, 'savePolicy'])->middleware('perm:finance.manage')->name('expenses.policy.save');
    Route::post('expenses/categories', [ExpenseController::class, 'saveCategory'])->middleware('perm:finance.manage')->name('expenses.category');

    // Sale Manager configuration (every entity in config/entities.php)
    // Every visible entity in config/entities.php gets its pages automatically, so a new entity can never 404 again.
    $ent = collect(config('entities'))->reject(fn ($d) => $d['hidden'] ?? false)->keys()->implode('|');
    Route::get('menu-images/{sha}', [ConfigController::class, 'image'])->where('sha', '[a-f0-9]{40}')->middleware('perm:config.view')->name('menu-images.show');
    Route::middleware('perm:config.view')->group(function () {
        Route::get('prices/schedule', [PriceController::class, 'schedule'])->name('prices.schedule');
        Route::get('prices/{entry}', [PriceController::class, 'show'])->whereNumber('entry')->name('prices.show');
    });
    Route::post('prices/{entry}/bulk', [PriceController::class, 'bulk'])->whereNumber('entry')->middleware('perm:config.edit')->name('prices.bulk');
    Route::post('prices/{entry}', [PriceController::class, 'save'])->whereNumber('entry')->middleware('perm:config.edit')->name('prices.save');
    Route::middleware('perm:config.view')->prefix('online')->group(function () {
        $c = \App\Http\Controllers\WebsiteController::class;
        Route::get('/', [$c, 'index'])->name('online.index');
        Route::get('websites/new', [$c, 'edit'])->name('online.create');
        Route::get('websites/{website}', [$c, 'edit'])->whereNumber('website')->name('online.edit');
        Route::get('websites/{website}/qr', [$c, 'qr'])->whereNumber('website')->name('online.qr');
        Route::get('websites/{website}/builder', [\App\Http\Controllers\SiteBuilderController::class, 'show'])->whereNumber('website')->name('online.builder');
        Route::post('websites/{website}/builder/preview', [\App\Http\Controllers\SiteBuilderController::class, 'preview'])->whereNumber('website')->name('online.builder.preview');
        Route::get('menus', [$c, 'menuIndex'])->name('online.menus');
        Route::get('menus/new', [$c, 'menuEdit'])->name('online.menu.create');
        Route::get('menus/{menu}', [$c, 'menuEdit'])->whereNumber('menu')->name('online.menu.edit');
        Route::get('zones', [$c, 'zones'])->name('online.zones');
        Route::get('zones/{id}', [$c, 'zoneMap'])->whereNumber('id')->name('online.zone');
        Route::get('orders', [$c, 'ordersIndex'])->name('online.orders');
        Route::get('stock', [$c, 'stock'])->name('online.stock');
        Route::post('stock', [$c, 'stockToggle'])->middleware('perm:config.edit')->name('online.stock.toggle');
    });
    Route::middleware('perm:config.edit')->prefix('online')->group(function () {
        $c = \App\Http\Controllers\WebsiteController::class;
        Route::post('websites', [$c, 'save'])->name('online.store');
        Route::post('websites/{website}', [$c, 'save'])->whereNumber('website')->name('online.update');
        Route::post('websites/{website}/builder', [\App\Http\Controllers\SiteBuilderController::class, 'save'])->whereNumber('website')->name('online.builder.save');
        Route::post('websites/{website}/brand', [$c, 'brandUpload'])->whereNumber('website')->name('online.brand.upload');
        Route::post('websites/{website}/brand/{image}/delete', [$c, 'brandRemove'])->whereNumber(['website', 'image'])->name('online.brand.remove');
        Route::post('websites/{website}/delete', [$c, 'destroy'])->whereNumber('website')->name('online.delete');
        Route::post('menus', [$c, 'menuSave'])->name('online.menu.store');
        Route::post('menus/{menu}', [$c, 'menuSave'])->whereNumber('menu')->name('online.menu.update');
        Route::post('zones/{id}', [$c, 'zoneMapSave'])->whereNumber('id')->name('online.zone.save');
        Route::post('orders/{order}/status', [$c, 'orderStatus'])->whereNumber('order')->name('online.order.status');
    });
    Route::get('tools/status.json', [\App\Http\Controllers\ToolsController::class, 'status'])->middleware('perm:config.view')->name('tools.status');
    Route::get('tools/devices', [\App\Http\Controllers\ToolsController::class, 'devices'])->middleware('perm:config.view')->name('tools.devices');
    Route::post('tools/devices/{code}/test', [\App\Http\Controllers\ToolsController::class, 'testPrint'])->middleware('perm:config.edit')->name('tools.test');
    Route::post('tools/devices/test-all', [\App\Http\Controllers\ToolsController::class, 'testAll'])->middleware('perm:config.edit')->name('tools.testall');
    Route::post('tools/setups/{code}/test', [\App\Http\Controllers\ToolsController::class, 'testSetup'])->middleware('perm:config.edit')->name('tools.testsetup');
    Route::get('kitchen-routing', [\App\Http\Controllers\KitchenRoutingController::class, 'index'])->middleware('perm:config.view')->name('kitchen.routing');
    Route::post('kitchen-routing', [\App\Http\Controllers\KitchenRoutingController::class, 'save'])->middleware('perm:config.edit')->name('kitchen.routing.save');
    Route::get('taxes', [\App\Http\Controllers\TaxSetupController::class, 'index'])->middleware('perm:config.view')->name('taxes.setup');
    Route::post('taxes/preset', [\App\Http\Controllers\TaxSetupController::class, 'preset'])->middleware('perm:config.edit')->name('taxes.preset');
    Route::middleware('perm:config.view')->group(function () use ($ent) {
        Route::get('config/{entity}', [ConfigController::class, 'index'])->where('entity', $ent)->name('config.index');
        Route::get('config/{entity}/{entry}/edit', [ConfigController::class, 'edit'])->where('entity', $ent)->whereNumber('entry')->name('config.edit');
    });
    Route::middleware('perm:config.edit')->group(function () use ($ent) {
        Route::post('config/quick_menu/auto', [ConfigController::class, 'quickMenuAuto'])->name('config.quickmenu.auto');
        Route::get('config/{entity}/new', [ConfigController::class, 'create'])->where('entity', $ent)->name('config.create');
        Route::post('config/{entity}', [ConfigController::class, 'store'])->where('entity', $ent)->name('config.store');
        Route::put('config/{entity}/{entry}', [ConfigController::class, 'update'])->where('entity', $ent)->whereNumber('entry')->name('config.update');
        Route::post('config/{entity}/{entry}/toggle', [ConfigController::class, 'toggle'])->where('entity', $ent)->whereNumber('entry')->name('config.toggle');
    });

    // Publishing
    Route::middleware('perm:config.view')->group(function () {
        Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
        Route::get('packages/{package}', [PackageController::class, 'show'])->whereNumber('package')->name('packages.show');
    });
    Route::post('packages', [PackageController::class, 'store'])->middleware('perm:config.edit')->name('packages.store');
    Route::post('packages/{package}/approve', [PackageController::class, 'approve'])->middleware('perm:config.approve')->name('packages.approve');
    Route::post('packages/{package}/publish', [PackageController::class, 'publish'])->middleware('perm:config.publish')->name('packages.publish');
    Route::post('packages/{package}/rollback', [PackageController::class, 'rollback'])->middleware('perm:config.publish')->name('packages.rollback');
    Route::post('packages/{package}/discard', [PackageController::class, 'discard'])->middleware('perm:config.edit')->name('packages.discard');

    Route::get('catalog/import', [CatalogController::class, 'form'])->middleware('perm:config.view')->name('catalog.import');
    Route::get('catalog/site-menu', [SiteMenuController::class, 'show'])->middleware('perm:config.view')->name('sitemenu.show');
    Route::post('catalog/site-menu', [SiteMenuController::class, 'save'])->middleware('perm:config.edit')->name('sitemenu.save');
    Route::post('catalog/import', [CatalogController::class, 'import'])->middleware('perm:config.edit')->name('catalog.import.run');

    // Sales
    Route::middleware('perm:sales.view')->group(function () {
        Route::get('sales', [SalesController::class, 'register'])->name('sales.register');
        Route::get('sales/data', [SalesController::class, 'data'])->name('sales.data');
        Route::get('sales/reports', [SalesController::class, 'reports'])->name('sales.reports');
        Route::get('reports', [ReportsController::class, 'index'])->name('reports.index');
        Route::get('reports/{key}', [ReportsController::class, 'show'])->where('key', '[a-z_]+')->name('reports.show');
        Route::get('reports/{key}/export/{format}', [ReportsController::class, 'export'])->where('key', '[a-z_]+')->where('format', 'csv|xlsx')->middleware('perm:sales.export')->name('reports.export');
        Route::get('sales/report/{type}', [ReportController::class, 'show'])->where('type', 'shift|waiter|item|category')->name('sales.report');
        Route::get('house', [HouseController::class, 'index'])->name('house.index');
        Route::get('house/statement', [HouseController::class, 'statement'])->name('house.statement');
        Route::match(['get', 'post'], 'sales/reprocess', [ReprocessController::class, 'show'])->name('sales.reprocess');
        Route::get('sales/{sale}', [SalesController::class, 'show'])->whereNumber('sale')->name('sales.show');
    });
    Route::post('sales/reprocess/apply', [ReprocessController::class, 'apply'])->middleware('perm:sales.reprocess')->name('sales.reprocess.apply');
    Route::get('sales/report/{type}/export', [ReportController::class, 'export'])->where('type', 'shift|waiter|item|category')->middleware('perm:sales.export')->name('sales.report.export');
    Route::post('house/staff', [HouseController::class, 'bulkStaff'])->middleware('perm:config.edit')->name('house.staff');
    Route::post('house/{code}/toggle', [HouseController::class, 'toggle'])->middleware('perm:config.edit')->name('house.toggle');
    Route::get('sales-export', [SalesController::class, 'export'])->middleware('perm:sales.export')->name('sales.export');

    // Administration
    Route::get('sync', [\App\Http\Controllers\SyncStatusController::class, 'index'])->middleware('perm:sites.view')->name('sync.index');
    Route::post('sync/{site}/force', [\App\Http\Controllers\SyncStatusController::class, 'force'])->middleware('perm:sites.manage')->name('sync.force');
    Route::get('sites', [SiteController::class, 'index'])->middleware('perm:sites.view')->name('sites.index');
    Route::middleware('perm:sites.manage')->group(function () {
        Route::get('sites/new', [SiteController::class, 'create'])->name('sites.create');
        Route::post('sites', [SiteController::class, 'store'])->name('sites.store');
        Route::get('sites/{site}/edit', [SiteController::class, 'edit'])->name('sites.edit');
        Route::put('sites/{site}', [SiteController::class, 'update'])->name('sites.update');
        Route::post('sites/{site}/token', [SiteController::class, 'rotate'])->name('sites.rotate');
        Route::post('sites/{site}/activation-code', [SiteController::class, 'activationCode'])->name('sites.activation');
    });
    // Administration > Access control (designations, who holds what, compare, simulate, audit, reviews, policies).
    Route::prefix('administration/access')->group(function () {
        $a = \App\Http\Controllers\AccessController::class;
        Route::middleware('perm:access.view')->group(function () use ($a) {
            Route::get('/', [$a, 'index'])->name('access.index');
            Route::get('grid', [$a, 'grid'])->name('access.grid');
            Route::get('people', [$a, 'people'])->name('access.people');
            Route::get('catalogue', [$a, 'catalogue'])->name('access.catalogue');
            Route::get('designations/new', [$a, 'create'])->middleware('perm:access.manage')->name('access.create');
            Route::get('designations/{d}', [$a, 'edit'])->whereNumber('d')->name('access.designation');
            Route::get('users/{user}', [$a, 'user'])->whereNumber('user')->name('access.user');
            Route::get('compare', [$a, 'compare'])->name('access.compare');
            Route::get('simulate', [$a, 'simulate'])->name('access.simulate');
            Route::get('audit', [$a, 'audit'])->name('access.audit');
            Route::get('reviews', [$a, 'reviews'])->name('access.reviews');
            Route::get('reviews/{review}', [$a, 'review'])->whereNumber('review')->name('access.review');
            Route::get('policies', [$a, 'policies'])->name('access.policies');
        });
        Route::middleware('perm:access.manage')->group(function () use ($a) {
            Route::post('grid/review', [$a, 'gridReview'])->name('access.grid.review');
            Route::post('grid/save', [$a, 'gridSave'])->name('access.grid.save');
            Route::post('designations', [$a, 'store'])->name('access.store');
            Route::put('designations/{d}', [$a, 'update'])->whereNumber('d')->name('access.update');
            Route::post('designations/{d}/toggle', [$a, 'toggle'])->whereNumber('d')->name('access.toggle');
            Route::post('designations/{d}/reset', [$a, 'reset'])->whereNumber('d')->name('access.reset');
            Route::delete('designations/{d}', [$a, 'destroy'])->whereNumber('d')->name('access.destroy');
            Route::post('users/{user}/designations', [$a, 'userDesignations'])->whereNumber('user')->name('access.user.designations');
            Route::post('users/{user}/overrides', [$a, 'userOverrides'])->whereNumber('user')->name('access.user.overrides');
            Route::post('overrides/{override}/decide', [$a, 'decide'])->whereNumber('override')->name('access.decide');
            Route::post('compare/copy', [$a, 'copy'])->name('access.copy');
            Route::post('reviews', [$a, 'startReview'])->name('access.review.start');
            Route::post('reviews/items/{item}', [$a, 'decideItem'])->whereNumber('item')->name('access.review.item');
            Route::post('reviews/{review}/close', [$a, 'closeReview'])->whereNumber('review')->name('access.review.close');
            Route::post('policies', [$a, 'savePolicies'])->name('access.policies.save');
        });
    });

    Route::middleware('perm:users.manage')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/new', [UserController::class, 'create'])->name('users.create');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    });
    // M-Pesa money received (STK and C2B) and its settings
    Route::middleware('perm:shifts.view')->prefix('till-shifts')->group(function () {
        Route::get('/', [\App\Http\Controllers\TillShiftController::class, 'index'])->name('till.index');
        Route::get('receipt/{sale}', [\App\Http\Controllers\TillShiftController::class, 'receipt'])->whereNumber('sale')->name('till.receipt');
        Route::get('{shift}', [\App\Http\Controllers\TillShiftController::class, 'show'])->whereNumber('shift')->name('till.shift');
    });
    Route::middleware('perm:shifts.verify')->prefix('till-shifts/{shift}')->whereNumber('shift')->group(function () {
        Route::post('mode', [\App\Http\Controllers\TillShiftController::class, 'mode'])->name('till.mode');
        Route::post('cash', [\App\Http\Controllers\TillShiftController::class, 'cash'])->name('till.cash');
        Route::post('accept', [\App\Http\Controllers\TillShiftController::class, 'accept'])->name('till.accept');
        Route::post('place', [\App\Http\Controllers\TillShiftController::class, 'place'])->name('till.place');
        Route::post('place/{placement}/undo', [\App\Http\Controllers\TillShiftController::class, 'undoPlace'])->whereNumber('placement')->name('till.place.undo');
        Route::post('reopen', [\App\Http\Controllers\TillShiftController::class, 'reopen'])->name('till.reopen');
        Route::post('undo', [\App\Http\Controllers\TillShiftController::class, 'undo'])->name('till.undo');
    });
    Route::middleware('perm:finance.view')->prefix('card-payments')->group(function () {
        Route::get('/', [\App\Http\Controllers\PesapalController::class, 'index'])->name('pesapal.index');
    });
    Route::middleware('perm:finance.manage')->prefix('card-payments')->group(function () {
        Route::post('settings', [\App\Http\Controllers\PesapalController::class, 'save'])->name('pesapal.save');
        Route::post('register', [\App\Http\Controllers\PesapalController::class, 'register'])->name('pesapal.register');
    });
    Route::middleware('perm:finance.view')->prefix('mpesa')->group(function () {
        Route::get('/', [\App\Http\Controllers\MpesaController::class, 'index'])->name('mpesa.index');
        Route::get('export', [\App\Http\Controllers\MpesaController::class, 'export'])->name('mpesa.export');
    });
    Route::middleware('perm:finance.manage')->prefix('mpesa')->group(function () {
        Route::post('settings', [\App\Http\Controllers\MpesaController::class, 'save'])->name('mpesa.save');
        Route::post('register', [\App\Http\Controllers\MpesaController::class, 'register'])->name('mpesa.register');
        Route::post('rotate', [\App\Http\Controllers\MpesaController::class, 'rotate'])->name('mpesa.rotate');
    });

    Route::get('smart-ops', [\App\Http\Controllers\SmartOpsController::class, 'index'])->middleware('perm:ops.view')->name('smartops.index');
    Route::post('smart-ops', [\App\Http\Controllers\SmartOpsController::class, 'save'])->middleware('perm:integrations.manage')->name('smartops.save');
    // Integrations and system operations (Phase 7)
    Route::middleware('perm:integrations.view')->prefix('integrations')->group(function () {
        Route::get('/', [\App\Http\Controllers\IntegrationController::class, 'index'])->name('integrations.index');
        Route::get('{integration}', [\App\Http\Controllers\IntegrationController::class, 'show'])->whereNumber('integration')->name('integrations.show');
    });
    Route::prefix('integrations')->group(function () {
        $c = \App\Http\Controllers\IntegrationController::class;
        Route::post('/', [$c, 'register'])->middleware('perm:integrations.manage')->name('integrations.register');
        Route::post('{integration}/configure', [$c, 'configure'])->whereNumber('integration')->middleware('perm:integrations.manage')->name('integrations.configure');
        Route::post('{integration}/secret', [$c, 'secret'])->whereNumber('integration')->middleware('perm:integrations.secrets')->name('integrations.secret');
        Route::post('{integration}/test', [$c, 'test'])->whereNumber('integration')->middleware('perm:integrations.manage')->name('integrations.test');
        Route::post('{integration}/enable', [$c, 'enable'])->whereNumber('integration')->middleware('perm:integrations.enable')->name('integrations.enable');
        Route::post('{integration}/disable', [$c, 'disable'])->whereNumber('integration')->middleware('perm:integrations.manage')->name('integrations.disable');
        Route::post('{integration}/environment', [$c, 'environment'])->whereNumber('integration')->middleware('perm:integrations.manage')->name('integrations.environment');
        Route::post('{integration}/uninstall', [$c, 'uninstall'])->whereNumber('integration')->middleware('perm:integrations.manage')->name('integrations.uninstall');
        Route::post('events/{event}/retry', [$c, 'retry'])->whereNumber('event')->middleware('perm:integrations.manage')->name('integrations.retry');
        Route::post('events/{event}/reconcile', [$c, 'reconcile'])->whereNumber('event')->middleware('perm:integrations.manage')->name('integrations.reconcile');
    });
    Route::middleware('perm:ops.view')->prefix('system')->group(function () {
        $o = \App\Http\Controllers\OperationsController::class;
        Route::get('health', [$o, 'health'])->name('ops.health');
        Route::get('backups', [$o, 'backups'])->name('ops.backups');
        Route::get('diagnostics', [$o, 'diagnostics'])->name('ops.diagnostics');
        Route::get('data', [$o, 'data'])->name('ops.data');
        Route::get('go-live', [$o, 'goLive'])->name('ops.golive');
    });
    Route::middleware('perm:ops.manage')->prefix('system')->group(function () {
        $o = \App\Http\Controllers\OperationsController::class;
        Route::post('backups', [$o, 'backupCreate'])->name('ops.backups.create');
        Route::post('backups/prune', [$o, 'backupPrune'])->name('ops.backups.prune');
        Route::post('backups/{backup}/verify', [$o, 'backupVerify'])->whereNumber('backup')->name('ops.backups.verify');
        Route::post('backups/{backup}/drill', [$o, 'backupDrill'])->whereNumber('backup')->name('ops.backups.drill');
        Route::get('bundle', [$o, 'bundle'])->name('ops.bundle');
        Route::post('data', [$o, 'dataRun'])->name('ops.data.run');
        Route::post('go-live/sign', [$o, 'goLiveSign'])->name('ops.golive.sign');
        Route::post('go-live/unsign', [$o, 'goLiveUnsign'])->name('ops.golive.unsign');
        Route::post('go-live/defects', [$o, 'goLiveDefect'])->name('ops.golive.defect');
        Route::post('go-live/defects/{defect}/close', [$o, 'goLiveClose'])->whereNumber('defect')->name('ops.golive.close');
        Route::post('go-live/approve', [$o, 'goLiveApprove'])->name('ops.golive.approve');
        Route::post('go-live/withdraw', [$o, 'goLiveWithdraw'])->name('ops.golive.withdraw');
        Route::post('notice', [$o, 'notice'])->name('ops.notice');
    });
    Route::get('documents/{type}/{id}', [\App\Http\Controllers\DocumentPrintController::class, 'show'])->where('type', '[a-z_]+')->whereNumber('id')->name('documents.print');
    Route::middleware('perm:documents.manage')->prefix('administration/document-templates')->group(function () {
        $d = \App\Http\Controllers\DocumentTemplateController::class;
        Route::get('/', [$d, 'index'])->name('doctpl.index');
        Route::post('business', [$d, 'business'])->name('doctpl.business');
        Route::put('template/{template}', [$d, 'update'])->whereNumber('template')->name('doctpl.update');
        Route::delete('template/{template}', [$d, 'destroy'])->whereNumber('template')->name('doctpl.destroy');
        Route::post('template/{template}/default', [$d, 'makeDefault'])->whereNumber('template')->name('doctpl.default');
        Route::post('template/{template}/reset', [$d, 'reset'])->whereNumber('template')->name('doctpl.reset');
        Route::get('{type}', [$d, 'edit'])->where('type', '[a-z_]+')->name('doctpl.edit');
        Route::post('{type}', [$d, 'create'])->where('type', '[a-z_]+')->name('doctpl.create');
        Route::post('{type}/preview', [$d, 'preview'])->where('type', '[a-z_]+')->name('doctpl.preview');
    });
    Route::get('audit', [AuditController::class, 'index'])->middleware('perm:audit.view')->name('audit');
    Route::get('settings', [SettingsController::class, 'edit'])->middleware('perm:settings.manage')->name('settings');
    Route::get('phone-apps', [\App\Http\Controllers\AppDeviceController::class, 'index'])->name('apps');   // where the installable phone apps live (every signed-in user)
    Route::post('phone-apps/devices', [\App\Http\Controllers\AppDeviceController::class, 'store'])->middleware('perm:access.manage')->name('apps.devices.store');
    Route::delete('phone-apps/devices/{device}', [\App\Http\Controllers\AppDeviceController::class, 'destroy'])->whereNumber('device')->middleware('perm:access.manage')->name('apps.devices.destroy');
    Route::put('settings', [SettingsController::class, 'update'])->middleware('perm:settings.manage');
    Route::post('settings/logo/{kind}', [SettingsController::class, 'logoSave'])->where('kind', 'bo|pos|pos_hero|bo_bg')->middleware('perm:settings.manage')->name('settings.logo');
    Route::delete('settings/logo/{kind}', [SettingsController::class, 'logoRemove'])->where('kind', 'bo|pos|pos_hero|bo_bg')->middleware('perm:settings.manage')->name('settings.logo.remove');
    Route::get('brand-hero', [SettingsController::class, 'heroImage'])->name('brand.hero');
    Route::get('brand/{kind}', [SettingsController::class, 'logoImage'])->where('kind', 'bo')->name('brand.logo');
});
