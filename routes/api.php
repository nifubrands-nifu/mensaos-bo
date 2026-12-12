<?php

use App\Http\Controllers\Api\CustomerSyncController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\AppAuthController;
use App\Http\Controllers\Api\OwnerAppController;
use App\Http\Controllers\Api\OwnerReportsController;
use App\Http\Controllers\Api\StaffAppController;
use App\Http\Controllers\Api\StockAppController;
use Illuminate\Support\Facades\Route;

// Desktop POS setup: a one-time code is exchanged for the site token. Public, but tightly throttled.
Route::post('v1/connect', [\App\Http\Controllers\Api\ActivationController::class, 'connect'])->middleware('throttle:10,1');
Route::post('v1/activate', [\App\Http\Controllers\Api\ActivationController::class, 'activate'])->middleware('throttle:10,1');

// The POS <-> Back Office contract, version 1. Authenticated by site token.
Route::prefix('v1/sync')->middleware(['site.token', 'throttle:600,1'])->group(function () {
    Route::get('config', [SyncController::class, 'config']);
    Route::get('staff', [SyncController::class, 'staff']);
    Route::get('commands', [SyncController::class, 'commands']);
    Route::get('online-orders', [\App\Http\Controllers\Api\OnlineOrderSyncController::class, 'index']);
    Route::post('online-orders/ack', [\App\Http\Controllers\Api\OnlineOrderSyncController::class, 'ack']);
    Route::post('online-orders/stock', [\App\Http\Controllers\Api\OnlineOrderSyncController::class, 'stock']);
    Route::post('online-orders/states', [\App\Http\Controllers\Api\OnlineOrderSyncController::class, 'states']);
    Route::post('commands/{id}/result', [SyncController::class, 'commandResult'])->whereNumber('id');
    Route::post('ack', [SyncController::class, 'ack']);
    Route::post('menu', [SyncController::class, 'menu'])->middleware('throttle:60,1');
    Route::post('events', [SyncController::class, 'events']);
    Route::post('heartbeat', [SyncController::class, 'heartbeat']);
    Route::post('live', [SyncController::class, 'live'])->middleware('throttle:120,1');

    // Customers, accounts, vouchers, gift cards: decided online, once per key
    Route::get('customers', [CustomerSyncController::class, 'feed']);
    Route::post('customers/assist/start', [CustomerSyncController::class, 'assistStart'])->middleware('throttle:10,1');
    Route::post('customers/assist/verify', [CustomerSyncController::class, 'assistVerify'])->middleware('throttle:20,1');
    Route::get('bookings', [\App\Http\Controllers\Api\BookingSyncController::class, 'feed']);
    Route::post('floor', [\App\Http\Controllers\Api\BookingSyncController::class, 'floor']);
    Route::get('requisition/options', [\App\Http\Controllers\Api\KitchenRequisitionSyncController::class, 'options']);
    Route::post('requisitions', [\App\Http\Controllers\Api\KitchenRequisitionSyncController::class, 'store'])->middleware('throttle:30,1');
    Route::get('tickets', [\App\Http\Controllers\Api\TicketSyncController::class, 'events']);
    Route::post('tickets/sell', [\App\Http\Controllers\Api\TicketSyncController::class, 'sell']);
    Route::get('tickets/voucher/{code}', [\App\Http\Controllers\Api\TicketSyncController::class, 'voucher'])->where('code', '[A-Za-z0-9 -]{4,20}');
    Route::post('tickets/voucher/void', [\App\Http\Controllers\Api\TicketSyncController::class, 'voidVoucher']);
    Route::get('tickets/orders', [\App\Http\Controllers\Api\TicketSyncController::class, 'orderStatuses']);
    Route::post('tickets/voucher/redeem', [\App\Http\Controllers\Api\TicketSyncController::class, 'redeem']);
    Route::post('reservations/seat', [\App\Http\Controllers\Api\BookingSyncController::class, 'seat']);
    Route::post('accounts/authorize', [CustomerSyncController::class, 'authorizeAccount']);
    Route::post('vouchers/check', [CustomerSyncController::class, 'voucherCheck']);
    Route::post('vouchers/redeem', [CustomerSyncController::class, 'voucherRedeem']);
    Route::post('vouchers/reverse', [CustomerSyncController::class, 'voucherReverse']);
    Route::get('gift-cards/{number}', [CustomerSyncController::class, 'giftCard'])->where('number', '[0-9 \-]+');
    Route::post('gift-cards/activate', [CustomerSyncController::class, 'giftCardActivate']);
    Route::post('gift-cards/redeem', [CustomerSyncController::class, 'giftCardRedeem']);
    Route::post('gift-cards/refund', [CustomerSyncController::class, 'giftCardRefund']);
    Route::get('loyalty/{ref}', [CustomerSyncController::class, 'loyalty']);
    Route::post('loyalty/redeem', [CustomerSyncController::class, 'loyaltyRedeem']);
    Route::post('loyalty/reverse', [CustomerSyncController::class, 'loyaltyReverse']);
    Route::post('loyalty/identify', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'identify'])->middleware('throttle:60,1');
    Route::post('loyalty/quote', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'quote']);
    Route::post('wallet/pay', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'walletPay']);
    Route::post('wallet/reverse', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'walletReverse']);
    Route::post('wallet/topup', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'walletTopup']);
    Route::post('wallet/hold', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'walletHold']);
    Route::post('wallet/release', [\App\Http\Controllers\Api\LoyaltySyncController::class, 'walletRelease']);
});

// Safaricom's callbacks (STK results, C2B payments). Public; the secret in the path is the credential.
Route::prefix('hooks/pay/{token}')->middleware('throttle:300,1')->group(function () {
    Route::post('stk', [\App\Http\Controllers\Api\MpesaHookController::class, 'stk']);
    Route::post('c2b-confirm', [\App\Http\Controllers\Api\MpesaHookController::class, 'c2bConfirm']);
    Route::post('c2b-validate', [\App\Http\Controllers\Api\MpesaHookController::class, 'c2bValidate']);
    Route::match(['get', 'post'], 'card', [\App\Http\Controllers\Api\CardHookController::class, 'ipn']);
});

// The till's M-Pesa questions (site token).
Route::prefix('v1/mpesa')->middleware(['site.token', 'throttle:300,1'])->group(function () {
    Route::get('relay', [\App\Http\Controllers\Api\MpesaSyncController::class, 'relay']);
    Route::get('lookup', [\App\Http\Controllers\Api\MpesaSyncController::class, 'lookup']);
    Route::post('claim', [\App\Http\Controllers\Api\MpesaSyncController::class, 'claim']);
    Route::post('qr', [\App\Http\Controllers\Api\MpesaSyncController::class, 'qr'])->middleware('throttle:60,1');
});

// The customer loyalty app: members sign in with an emailed code and see their own points, history and vouchers.
Route::prefix('v1/app/member')->group(function () {
    Route::post('auth/code', [\App\Http\Controllers\Api\MemberAppController::class, 'requestCode'])->middleware('throttle:6,1');
    Route::post('auth/verify', [\App\Http\Controllers\Api\MemberAppController::class, 'verify'])->middleware('throttle:12,1');
    Route::get('brand', [\App\Http\Controllers\Api\MemberBrandController::class, 'brand'])->middleware('throttle:60,1');
    Route::get('brand/{code}/{kind}', [\App\Http\Controllers\Api\MemberBrandController::class, 'image'])->middleware('throttle:120,1')->where('kind', 'logo|hero');
    Route::get('manifest/{code}', [\App\Http\Controllers\Api\MemberBrandController::class, 'manifest'])->middleware('throttle:60,1');
    Route::middleware(['throttle:120,1', 'member.token'])->group(function () {
        Route::post('auth/logout', [\App\Http\Controllers\Api\MemberAppController::class, 'logout']);
        Route::get('me', [\App\Http\Controllers\Api\MemberAppController::class, 'show']);
        Route::patch('me', [\App\Http\Controllers\Api\MemberAppController::class, 'update']);
        Route::get('history', [\App\Http\Controllers\Api\MemberAppController::class, 'history']);
        Route::get('vouchers', [\App\Http\Controllers\Api\MemberAppController::class, 'vouchers']);
        Route::post('requests', [\App\Http\Controllers\Api\MemberAppController::class, 'request']);
        Route::post('identity', [\App\Http\Controllers\Api\MemberBrandController::class, 'identity'])->middleware('throttle:30,1');
        Route::get('wallet', [\App\Http\Controllers\Api\MemberBrandController::class, 'wallet']);
        Route::post('push/subscribe', [\App\Http\Controllers\Api\MemberBrandController::class, 'pushSubscribe'])->middleware('throttle:20,1');
        Route::get('offers', [\App\Http\Controllers\Api\MemberBrandController::class, 'offers']);
        // Customer Experience screens
        Route::get('place', [\App\Http\Controllers\Api\MemberExperienceController::class, 'place']);
        Route::get('reservations', [\App\Http\Controllers\Api\MemberExperienceController::class, 'reservations']);
        Route::post('reservations/{id}/cancel', [\App\Http\Controllers\Api\MemberExperienceController::class, 'cancelReservation'])->whereNumber('id')->middleware('throttle:10,1');
        Route::get('waitlist', [\App\Http\Controllers\Api\MemberExperienceController::class, 'waitlist']);
        Route::post('waitlist', [\App\Http\Controllers\Api\MemberExperienceController::class, 'joinWaitlist'])->middleware('throttle:6,1');
        Route::post('waitlist/{id}/leave', [\App\Http\Controllers\Api\MemberExperienceController::class, 'leaveWaitlist'])->whereNumber('id');
        Route::get('orders', [\App\Http\Controllers\Api\MemberExperienceController::class, 'orders']);
        Route::get('loyalty', [\App\Http\Controllers\Api\MemberExperienceController::class, 'loyalty']);
        Route::get('preferences', [\App\Http\Controllers\Api\MemberExperienceController::class, 'preferences']);
        Route::put('preferences', [\App\Http\Controllers\Api\MemberExperienceController::class, 'savePreferences']);
        Route::get('privacy', [\App\Http\Controllers\Api\MemberExperienceController::class, 'privacy']);
        Route::post('privacy/accept', [\App\Http\Controllers\Api\MemberExperienceController::class, 'acceptPrivacy']);
        Route::get('export', [\App\Http\Controllers\Api\MemberExperienceController::class, 'export'])->middleware('throttle:6,1');
    });
});

// The phone apps (stock count, owner, staff): a person signs in with their Back Office email and password and gets a bearer token for one app.
Route::prefix('v1/app')->group(function () {
    Route::post('auth/login', [AppAuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('device/register', [AppAuthController::class, 'registerDevice'])->middleware('throttle:10,1');
    Route::middleware(['throttle:240,1', 'user.token'])->group(function () {
        Route::get('auth/me', [AppAuthController::class, 'me']);
        Route::post('auth/logout', [AppAuthController::class, 'logout']);
    });
    Route::middleware(['throttle:240,1', 'user.token:stock', 'licensed:stock_app'])->prefix('stock')->group(function () {
        Route::get('sites', [StockAppController::class, 'sites']);
        Route::get('plan', [StockAppController::class, 'plan']);
        Route::get('counts', [StockAppController::class, 'counts']);
        Route::post('counts', [StockAppController::class, 'start']);
        Route::get('counts/{id}', [StockAppController::class, 'show'])->whereNumber('id');
        Route::put('counts/{id}/lines', [StockAppController::class, 'save'])->whereNumber('id');
        Route::post('counts/{id}/submit', [StockAppController::class, 'submit'])->whereNumber('id');
    });
    Route::middleware(['throttle:240,1', 'user.token:staff', 'licensed:staff_app'])->prefix('staff')->group(function () {
        Route::get('home', [StaffAppController::class, 'home']);
        Route::get('profile', [StaffAppController::class, 'profile']);
        Route::get('performance', [StaffAppController::class, 'performance']);
        Route::get('leaderboard', [StaffAppController::class, 'leaderboard']);
        Route::get('schedule', [StaffAppController::class, 'schedule']);
        Route::get('tasks', [StaffAppController::class, 'tasks']);
        Route::get('sops', [StaffAppController::class, 'sops']);
        Route::get('sops/{id}', [StaffAppController::class, 'sopShow'])->whereNumber('id');
        Route::post('sops/{id}/ack', [StaffAppController::class, 'sopAck'])->whereNumber('id');
        Route::post('tasks/{id}/photos', [StaffAppController::class, 'taskPhotoAdd'])->whereNumber('id');
        Route::delete('tasks/{id}/photos/{photo}', [StaffAppController::class, 'taskPhotoRemove'])->whereNumber(['id', 'photo']);
        Route::get('tasks/{id}/photos/{photo}', [StaffAppController::class, 'taskPhotoShow'])->whereNumber(['id', 'photo']);
        Route::post('tasks/{id}/{action}', [StaffAppController::class, 'taskAct'])->whereNumber('id')->whereIn('action', ['claim', 'start', 'tick', 'submit']);
        Route::get('leave', [StaffAppController::class, 'leave']);
        Route::post('leave', [StaffAppController::class, 'requestLeave']);
        Route::post('leave/{id}/cancel', [StaffAppController::class, 'cancelLeave'])->whereNumber('id');
        Route::get('notifications', [StaffAppController::class, 'notifications']);
        Route::post('notifications/read', [StaffAppController::class, 'markRead']);
    });
    Route::middleware(['throttle:240,1', 'user.token:control', 'licensed:owner_app'])->prefix('control')->group(function () {
        Route::get('live', [\App\Http\Controllers\Api\ControlAppController::class, 'live']);
        Route::get('events', [\App\Http\Controllers\Api\ControlAppController::class, 'events']);
    });
    Route::middleware(['throttle:240,1', 'user.token:owner', 'licensed:owner_app'])->prefix('owner')->group(function () {
        Route::get('summary', [OwnerAppController::class, 'summary']);
        Route::get('sales', [OwnerReportsController::class, 'sales']);
        Route::get('money', [OwnerReportsController::class, 'money']);
        Route::get('costs', [OwnerReportsController::class, 'costs']);
        Route::get('people', [OwnerReportsController::class, 'people']);
        Route::get('smartops/live', [\App\Http\Controllers\Api\OwnerSmartOpsController::class, 'live']);
        Route::get('smartops/events', [\App\Http\Controllers\Api\OwnerSmartOpsController::class, 'events']);
        Route::get('approvals', [OwnerAppController::class, 'approvals']);
        Route::get('approvals/{type}/{id}', [OwnerAppController::class, 'approval'])->whereNumber('id');
        Route::post('approvals/{type}/{id}/{action}', [OwnerAppController::class, 'decide'])->whereNumber('id');
        Route::get('notifications', [OwnerAppController::class, 'notifications']);
        Route::post('notifications/read', [OwnerAppController::class, 'markRead']);
        Route::get('push/key', [OwnerAppController::class, 'pushKey']);
        Route::post('push/subscribe', [OwnerAppController::class, 'subscribe']);
        Route::post('push/unsubscribe', [OwnerAppController::class, 'unsubscribe']);
    });
});
