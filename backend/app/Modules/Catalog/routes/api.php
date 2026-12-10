<?php

use App\Modules\Catalog\Http\Controllers\AdminCatalogController;
use App\Modules\Catalog\Http\Controllers\AdminProductsController;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\FavoritesController;
use App\Modules\Catalog\Http\Controllers\SellerOffersController;
use App\Modules\Catalog\Http\Controllers\SellerProductsController;
use App\Modules\Catalog\Http\Controllers\StorefrontController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider.

// Public: what customers can browse. Search and filters arrive in Phase 4.
Route::prefix('catalog')->name('v1.catalog.')->group(function () {
    Route::get('home', [StorefrontController::class, 'home'])->name('home');
    Route::get('search', [StorefrontController::class, 'search'])->name('search');
    Route::get('autocomplete', [StorefrontController::class, 'autocomplete'])->middleware('throttle:search')->name('autocomplete');
    Route::get('popular-searches', [StorefrontController::class, 'popularSearches'])->name('popular-searches');
    Route::get('compare', [StorefrontController::class, 'compare'])->name('compare');
    Route::get('products/{product:slug}/similar', [StorefrontController::class, 'similar'])->name('similar');
    Route::get('categories', [CatalogController::class, 'categories'])->name('categories');
    Route::get('categories/{category:slug}', [CatalogController::class, 'category'])->name('category');
    Route::get('brands', [CatalogController::class, 'brands'])->name('brands');
    Route::get('products', [CatalogController::class, 'products'])->name('products');
    Route::get('products/{product:slug}', [CatalogController::class, 'product'])->name('product');
});

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::prefix('me/favorites')->name('v1.favorites.')->group(function () {
        Route::get('/', [FavoritesController::class, 'index'])->name('index');
        Route::get('ids', [FavoritesController::class, 'ids'])->name('ids');
        Route::put('{product}', [FavoritesController::class, 'add'])->name('add');
        Route::delete('{product}', [FavoritesController::class, 'remove'])->name('remove');
    });

    // The seller dashboard. Which store and what inside it: StoreAccess.
    Route::prefix('seller/stores/{store}')->name('v1.seller.stores.')
        ->middleware('permission:'.Permissions::SELLER_PORTAL)
        ->group(function () {
            Route::get('catalog-search', [SellerProductsController::class, 'catalogSearch'])->name('catalog-search');

            Route::get('products', [SellerProductsController::class, 'index'])->name('products.index');
            Route::post('products', [SellerProductsController::class, 'store'])->name('products.store');
            Route::get('products/{product}', [SellerProductsController::class, 'show'])->name('products.show');
            Route::patch('products/{product}', [SellerProductsController::class, 'update'])->name('products.update');
            Route::post('products/{product}/variants', [SellerProductsController::class, 'addVariant'])->name('products.variants.store');
            Route::patch('products/{product}/variants/{variant}', [SellerProductsController::class, 'updateVariant'])->name('products.variants.update');
            Route::delete('products/{product}/variants/{variant}', [SellerProductsController::class, 'deleteVariant'])->name('products.variants.destroy');
            Route::post('products/{product}/images', [SellerProductsController::class, 'addImage'])->name('products.images.store');
            Route::put('products/{product}/images/order', [SellerProductsController::class, 'reorderImages'])->name('products.images.order');
            Route::delete('products/{product}/images/{image}', [SellerProductsController::class, 'deleteImage'])->name('products.images.destroy');
            Route::post('products/{product}/submit', [SellerProductsController::class, 'submit'])->name('products.submit');
            Route::post('products/{product}/withdraw', [SellerProductsController::class, 'withdraw'])->name('products.withdraw');
            Route::post('products/{product}/archive', [SellerProductsController::class, 'archive'])->name('products.archive');

            Route::get('offers', [SellerOffersController::class, 'index'])->name('offers.index');
            Route::post('offers', [SellerOffersController::class, 'store'])->name('offers.store');
            Route::get('offers/{offer}', [SellerOffersController::class, 'show'])->name('offers.show');
            Route::patch('offers/{offer}', [SellerOffersController::class, 'update'])->name('offers.update');
            Route::post('offers/{offer}/status', [SellerOffersController::class, 'status'])->name('offers.status');
            Route::put('offers/{offer}/stock', [SellerOffersController::class, 'stock'])->name('offers.stock');
            Route::delete('offers/{offer}', [SellerOffersController::class, 'destroy'])->name('offers.destroy');
        });

    Route::prefix('admin')->name('v1.admin.')->group(function () {
        Route::middleware('permission:'.Permissions::CATALOG_MANAGE)->group(function () {
            Route::get('categories', [AdminCatalogController::class, 'categories'])->name('categories.index');
            Route::post('categories', [AdminCatalogController::class, 'storeCategory'])->name('categories.store');
            Route::patch('categories/{category}', [AdminCatalogController::class, 'updateCategory'])->name('categories.update');
            Route::delete('categories/{category}', [AdminCatalogController::class, 'destroyCategory'])->name('categories.destroy');
            Route::post('categories/{category}/image', [AdminCatalogController::class, 'categoryImage'])->name('categories.image');
            Route::get('categories/{category}/attributes', [AdminCatalogController::class, 'attributes'])->name('attributes.index');
            Route::post('categories/{category}/attributes', [AdminCatalogController::class, 'storeAttribute'])->name('attributes.store');
            Route::patch('attributes/{attribute}', [AdminCatalogController::class, 'updateAttribute'])->name('attributes.update');
            Route::delete('attributes/{attribute}', [AdminCatalogController::class, 'destroyAttribute'])->name('attributes.destroy');

            Route::get('brands', [AdminCatalogController::class, 'brands'])->name('brands.index');
            Route::post('brands', [AdminCatalogController::class, 'storeBrand'])->name('brands.store');
            Route::patch('brands/{brand}', [AdminCatalogController::class, 'updateBrand'])->name('brands.update');
            Route::delete('brands/{brand}', [AdminCatalogController::class, 'destroyBrand'])->name('brands.destroy');
            Route::post('brands/{brand}/logo', [AdminCatalogController::class, 'brandLogo'])->name('brands.logo');
        });

        Route::middleware('permission:'.Permissions::PRODUCTS_MODERATE)->group(function () {
            Route::get('products', [AdminProductsController::class, 'index'])->name('products.index');
            Route::get('products/{product}', [AdminProductsController::class, 'show'])->name('products.show');
            Route::post('products/{product}/approve', [AdminProductsController::class, 'approve'])->name('products.approve');
            Route::post('products/{product}/reject', [AdminProductsController::class, 'reject'])->name('products.reject');
            Route::post('products/{product}/take-down', [AdminProductsController::class, 'takeDown'])->name('products.take-down');
            Route::post('offers/{offer}/block', [AdminProductsController::class, 'blockOffer'])->name('offers.block');
            Route::post('offers/{offer}/unblock', [AdminProductsController::class, 'unblockOffer'])->name('offers.unblock');
        });
    });
});
