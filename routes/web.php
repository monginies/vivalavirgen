<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ArticlePhotoController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ClientCategoryController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpeditionController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Portal;
use App\Http\Controllers\PostalCodeController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\RepairController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VenueController;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\RestrictLogistics;
use App\Http\Middleware\TrackPageView;
use Illuminate\Support\Facades\Route;

/*
| Web de clientes en la raíz (vivalavirgen.net) y backoffice en /app.
*/

// ---------- Web de clientes ----------
// App instalable (PWA)
Route::get('manifest.webmanifest', [PwaController::class, 'portalManifest'])->name('pwa.manifest');
Route::get('sw.js', [PwaController::class, 'serviceWorker'])->name('pwa.sw');
Route::get('offline', [PwaController::class, 'offline'])->name('pwa.offline');

Route::name('portal.')->middleware(TrackPageView::class)->group(function () {
    Route::get('/', [Portal\CatalogController::class, 'index'])->name('home');
    Route::get('coleccion/{slug}', [Portal\CatalogController::class, 'collection'])->name('collection');
    Route::get('articulo/{reference}', [Portal\CatalogController::class, 'show'])->name('article');
    Route::get('buscar/sugerencias', [Portal\CatalogController::class, 'suggest'])->name('suggest')->middleware('throttle:120,1');
    Route::view('privacidad', 'portal.privacy')->name('privacy');
    Route::get('sitemap.xml', Portal\SitemapController::class)->name('sitemap');

    Route::get('pedido', [Portal\CartController::class, 'show'])->name('cart');
    Route::post('pedido', [Portal\CartController::class, 'update'])->name('cart.update');
    Route::post('pedido/fecha', [Portal\CartController::class, 'date'])->name('cart.date');
    Route::post('pedido/articulo/{article}', [Portal\CartController::class, 'add'])->name('cart.add');
    Route::delete('pedido/articulo/{article}', [Portal\CartController::class, 'remove'])->name('cart.remove');
    Route::get('pedido/transporte', [Portal\CartController::class, 'transport'])->name('cart.transport')->middleware('throttle:30,1');
    Route::get('codigo-postal/{code}', PostalCodeController::class)->name('postal-codes')->where('code', '[0-9]{5}');

    Route::middleware('guest:client')->group(function () {
        Route::get('entrar', [Portal\AuthController::class, 'showLogin'])->name('login');
        Route::post('entrar', [Portal\AuthController::class, 'login']);
        Route::get('crear-cuenta', [Portal\AuthController::class, 'showRegister'])->name('register');
        Route::post('crear-cuenta', [Portal\AuthController::class, 'register']);
        Route::get('contrasena', [Portal\AuthController::class, 'showForgot'])->name('password.request');
        Route::post('contrasena', [Portal\AuthController::class, 'sendResetLink'])->name('password.email')->middleware('throttle:5,1');
        Route::get('contrasena/{token}', [Portal\AuthController::class, 'showReset'])->name('password.reset');
        Route::post('contrasena/nueva', [Portal\AuthController::class, 'reset'])->name('password.update');
    });
    Route::get('verificar/{id}/{hash}', [Portal\AuthController::class, 'verify'])->name('verification.verify')->middleware('signed');

    Route::middleware('auth:client')->group(function () {
        Route::post('salir', [Portal\AuthController::class, 'logout'])->name('logout');
        Route::post('verificar/reenviar', [Portal\AuthController::class, 'resendVerification'])->name('verification.send');
        Route::get('mi-cuenta', [Portal\AccountController::class, 'index'])->name('account');
        Route::get('mi-cuenta/pedidos/{number}', [Portal\AccountController::class, 'order'])->name('orders.show');
        Route::get('mi-cuenta/pedidos/{number}/proforma', [Portal\AccountController::class, 'proforma'])->name('orders.proforma');
        Route::get('mi-cuenta/pedidos/{number}/liquidacion', [Portal\AccountController::class, 'settlement'])->name('orders.settlement');
        Route::post('mi-cuenta/pedidos/{number}/proforma-cliente', [Portal\AccountController::class, 'endClientProforma'])->name('orders.end-client')->middleware('throttle:10,1');
        Route::post('pedido/solicitar', [Portal\CartController::class, 'checkout'])->name('checkout');
    });
});

// ---------- Backoffice ----------
Route::prefix('app')->middleware(NoIndex::class)->group(function () {
    Route::get('manifest.webmanifest', [PwaController::class, 'appManifest'])->name('pwa.app-manifest');

    Route::middleware('guest')->group(function () {
        Route::get('login', [LoginController::class, 'show'])->name('login');
        Route::post('login', [LoginController::class, 'login']);
    });

    Route::middleware(['auth', RestrictLogistics::class])->group(function () {
        Route::post('logout', [LoginController::class, 'logout'])->name('logout');
        Route::post('push/subscribe', [PushController::class, 'subscribe'])->name('push.subscribe');
        Route::post('push/unsubscribe', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
        Route::post('push/test', [PushController::class, 'test'])->name('push.test');
        Route::get('expediciones', [ExpeditionController::class, 'index'])->name('expeditions.index');
        Route::view('expediciones/ayuda', 'expeditions.help')->name('expeditions.help');
        Route::get('expediciones/{order}', [ExpeditionController::class, 'show'])->name('expeditions.show');
        Route::get('/', DashboardController::class)->name('dashboard');

        Route::resource('categories', CategoryController::class)->except('show');

        Route::get('articles/location-labels.pdf', [ArticleController::class, 'locationLabelsPdf'])->name('articles.location-labels');
        Route::resource('articles', ArticleController::class);
        Route::post('articles/{article}/units', [ArticleController::class, 'addUnits'])->name('articles.units.store');
        Route::post('articles/{article}/units/remove', [ArticleController::class, 'removeUnits'])->name('articles.units.remove');
        Route::get('reparaciones', [RepairController::class, 'index'])->name('repairs.index');
        Route::post('reparaciones/{unit}', [RepairController::class, 'update'])->name('repairs.update');
        Route::get('articles/{article}/labels', [ArticleController::class, 'labels'])->name('articles.labels');
        Route::get('articles/{article}/labels.pdf', [ArticleController::class, 'labelsPdf'])->name('articles.labels.pdf');
        Route::post('articles/{article}/photos', [ArticlePhotoController::class, 'store'])->name('article-photos.store');
        Route::delete('article-photos/{photo}', [ArticlePhotoController::class, 'destroy'])->name('article-photos.destroy');
        Route::post('article-photos/{photo}/main', [ArticlePhotoController::class, 'main'])->name('article-photos.main');
        Route::post('article-photos/{photo}/office', [ArticlePhotoController::class, 'office'])->name('article-photos.office');

        // URL corta que va impresa en cada etiqueta QR (vivalavirgen.net/app/q/…): no cambiar
        Route::get('q/{token}', [UnitController::class, 'resolve'])->name('qr.resolve');
        Route::get('units/{unit}', [UnitController::class, 'show'])->name('units.show');
        Route::patch('units/{unit}', [UnitController::class, 'update'])->name('units.update');
        Route::delete('units/{unit}', [UnitController::class, 'destroy'])->name('units.destroy');
        Route::get('units/{unit}/qr.svg', [UnitController::class, 'qr'])->name('units.qr');

        Route::resource('clients', ClientController::class);
        Route::post('clients/{client}/approve', [ClientController::class, 'approve'])->name('clients.approve');
        Route::post('clients/{client}/revoke', [ClientController::class, 'revoke'])->name('clients.revoke');
        Route::resource('venues', VenueController::class)->except('show');

        Route::get('orders/distance', [OrderController::class, 'distance'])->name('orders.distance');
        Route::get('postal-codes/{code}', PostalCodeController::class)->name('postal-codes.show')->where('code', '[0-9]{5}');
        Route::resource('orders', OrderController::class)->except('destroy');
        Route::post('orders/{order}/status', [OrderController::class, 'transition'])->name('orders.transition');
        Route::post('orders/{order}/extend', [OrderController::class, 'extend'])->name('orders.extend');
        Route::patch('orders/{order}/logistics', [OrderController::class, 'logistics'])->name('orders.logistics');
        Route::post('orders/{order}/commission', [OrderController::class, 'commission'])->name('orders.commission');
        Route::get('orders/{order}/expedition', [OrderController::class, 'expedition'])->name('orders.expedition');
        Route::get('orders/{order}/escaneo/{mode}', [ScanController::class, 'show'])->name('scan.show');
        Route::post('orders/{order}/escaneo/{mode}', [ScanController::class, 'scan'])->name('scan.scan');
        Route::post('orders/{order}/escaneo/{mode}/terminar', [ScanController::class, 'finish'])->name('scan.finish');
        Route::post('orders/{order}/escaneo/{mode}/articulo/{article}', [ScanController::class, 'bulk'])->name('scan.bulk');
        Route::post('orders/{order}/escaneo/{mode}/{unit}', [ScanController::class, 'update'])->whereNumber('unit')->name('scan.update');
        Route::get('orders/{order}/proforma', [OrderController::class, 'proforma'])->name('orders.proforma');
        Route::post('orders/{order}/proforma', [OrderController::class, 'sendProforma'])->name('orders.proforma.send');
        Route::post('orders/{order}/liquidacion', [SettlementController::class, 'update'])->name('orders.settlement.update');
        Route::get('orders/{order}/liquidacion.pdf', [SettlementController::class, 'pdf'])->name('orders.settlement.pdf');
        Route::post('orders/{order}/liquidacion/enviar', [SettlementController::class, 'send'])->name('orders.settlement.send');
        Route::get('calendar', CalendarController::class)->name('calendar');
        Route::get('availability', AvailabilityController::class)->name('availability');

        Route::middleware(EnsureSuperadmin::class)->group(function () {
            Route::resource('users', UserController::class)->except('show');
            Route::get('settings', [SettingController::class, 'edit'])->name('settings.edit');
            Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
            Route::resource('client-categories', ClientCategoryController::class)->except('show');
            Route::get('stats', StatsController::class)->name('stats');
        });
    });
});
