@extends('layouts.storefront')
@php
    $images = app(\App\Services\ImageService::class);
    $firstVariant = $product->activeVariants->first();
    $productGalleryPayload = $product->images->map(function ($image, $index) use ($images, $product) {
        return [
            'id' => 'image-'.$image->id,
            'image' => $images->url($image->path),
            'label' => $image->alt ?: __('storefront.product_photo', ['name' => $product->localized('name'), 'number' => $index + 1]),
        ];
    })->values();

    $variantsPayload = $product->activeVariants->map(function ($variant) use ($images, $product) {
        $variantImages = $variant->images->map(function ($image, $index) use ($images, $variant) {
            return [
                'id' => 'variant-'.$variant->id.'-image-'.$image->id,
                'image' => $images->url($image->path),
                'label' => $image->alt ?: ($variant->displayName().' photo '.($index + 1)),
            ];
        })->values();

        if ($variantImages->isEmpty() && filled($variant->primaryImagePath())) {
            $variantImages = collect([[
                'id' => 'variant-'.$variant->id.'-legacy',
                'image' => $images->url($variant->primaryImagePath()),
                'label' => $variant->displayName(),
            ]]);
        }

        $firstVariantImage = $variantImages->first();
        $primary = is_array($firstVariantImage)
            ? $firstVariantImage['image']
            : $images->url($product->primaryImagePath());

        return [
            'id' => (string) $variant->id,
            'name' => $variant->displayName(),
            'price' => (float) $product->effectivePrice($variant),
            'priceLabel' => money($product->effectivePrice($variant)),
            'compareAt' => $product->compareAtPrice($variant) !== null
                ? money($product->compareAtPrice($variant))
                : null,
            'stock' => $variant->availableStock(),
            'threshold' => (int) $variant->low_stock_threshold,
            'image' => $primary,
            'images' => $variantImages->all(),
            'purchasable' => ! $product->track_inventory || $variant->availableStock() > 0,
        ];
    })->values();

    $defaultImage = $firstVariant && filled($firstVariant->primaryImagePath())
        ? $images->url($firstVariant->primaryImagePath())
        : (is_array($productGalleryPayload->first())
            ? $productGalleryPayload->first()['image']
            : $images->url($product->primaryImagePath()));
    $seoTitle = $product->localized('meta_title') ?: ($product->localized('name').' — '.config('aura.name'));
    $seoDescription = $product->localized('meta_description')
        ?: ($product->localized('short_description') ?: Str::limit(strip_tags((string) $product->localized('description')), 160));
    $seoDescription = seo_truncate($seoDescription, 155);
    $productPrice = number_format($product->effectivePrice($firstVariant), 2, '.', '');
    $breadcrumbItems = [
        ['name' => config('aura.name'), 'url' => url('/')],
        ['name' => __('storefront.shop'), 'url' => route('shop')],
        ['name' => $product->localized('name'), 'url' => route('products.show', $product->slug)],
    ];
@endphp
@section('title', $seoTitle)
@section('meta_description', $seoDescription)
@section('og_title', $seoTitle)
@section('og_type', 'product')
@section('og_image', $defaultImage)
@section('og_price_amount', $productPrice)
@section('og_price_currency', config('aura.currency', 'USD'))
@section('canonical', route('products.show', $product->slug))
@push('json_ld')
<script type="application/ld+json">{!! \App\Support\Seo::encodeJsonLd(\App\Support\Seo::productSchema($product, route('products.show', $product->slug), $defaultImage)) !!}</script>
<script type="application/ld+json">{!! \App\Support\Seo::encodeJsonLd(\App\Support\Seo::breadcrumbSchema($breadcrumbItems)) !!}</script>
@endpush
@section('content')
@php
    if ($productGalleryPayload->isEmpty() && ! $product->has_variants) {
        $productGalleryPayload = collect([[
            'id' => 'fallback',
            'image' => $defaultImage,
            'label' => $product->localized('name'),
        ]]);
    }

    $initialVariantId = (string) ($firstVariant?->id ?? '');
    $initialGallery = collect();
    if ($firstVariant) {
        $match = $variantsPayload->firstWhere('id', $initialVariantId);
        if (is_array($match) && ! empty($match['images'])) {
            $initialGallery = collect($match['images']);
        }
    }
    if ($initialGallery->isEmpty()) {
        $initialGallery = $productGalleryPayload;
    }
    $initialGalleryId = (string) (is_array($initialGallery->first()) ? $initialGallery->first()['id'] : 'fallback');
    $initialHeroImage = (string) (is_array($initialGallery->first()) ? ($initialGallery->first()['image'] ?? $defaultImage) : $defaultImage);
    $currencySymbol = config('aura.currency_symbol', '$');
@endphp

<div
    class="max-w-7xl mx-auto px-4 sm:px-6 py-6 sm:py-10"
    x-data="{
        productId: @js((string) $product->id),
        productName: @js($product->localized('name')),
        productPrice: @js((float) $product->effectivePrice()),
        productPriceLabel: @js(money($product->effectivePrice())),
        productCompareAt: @js($product->compareAtPrice() ? money($product->compareAtPrice()) : null),
        productStock: @js($product->availableStock()),
        productThreshold: @js((int) $product->low_stock_threshold),
        productImage: @js($defaultImage),
        productPurchasable: @js($product->isPurchasable()),
        trackInventory: @js((bool) $product->track_inventory),
        currencySymbol: @js($currencySymbol),
        cartStoreUrl: @js(route('cart.store')),
        cartBatchUrl: @js(route('cart.batch')),
        cartIndexUrl: @js(route('cart.index')),
        buyNowUrl: @js(route('buy-now.store')),
        csrf: @js(csrf_token()),
        i18n: @js([
            'outOfStock' => __('storefront.js_out_of_stock'),
            'qtyMinOne' => __('storefront.js_qty_min_one'),
            'noMoreStock' => __('storefront.js_no_more_stock'),
            'couldNotAdd' => __('storefront.js_could_not_add_to_bag'),
            'couldNotBuyNow' => __('storefront.js_could_not_buy_now'),
            'option' => __('storefront.option'),
            'onlyLeft' => __('storefront.only_left', ['count' => ':count']),
            'itemOne' => __('storefront.item_one'),
            'itemMany' => __('storefront.item_many'),
            'soldOut' => __('storefront.sold_out'),
            'inStock' => __('storefront.in_stock'),
            'lowStock' => __('storefront.low_stock'),
            'outOfStockLabel' => __('storefront.out_of_stock'),
            'savedWishlist' => __('storefront.flash_saved_wishlist'),
            'couldNotWishlist' => __('storefront.js_could_not_wishlist'),
        ]),
        variants: @js($variantsPayload),
        productGallery: @js($productGalleryPayload),
        variantId: @js($initialVariantId),
        galleryId: @js($initialGalleryId),
        quantity: 1,
        staged: [],
        stageError: '',
        confirmError: '',
        confirming: false,
        get selected() {
            return this.variants.find((item) => item.id === String(this.variantId)) || this.variants[0] || null;
        },
        get gallery() {
            if (this.selected?.images?.length) {
                return this.selected.images;
            }
            return this.productGallery;
        },
        get activeGalleryItem() {
            return this.gallery.find((item) => item.id === String(this.galleryId)) || this.gallery[0] || null;
        },
        get activeImage() {
            return this.activeGalleryItem?.image
                || this.selected?.image
                || this.productImage;
        },
        get hasVariants() {
            return this.variants.length > 0;
        },
        get canBuy() {
            if (! this.hasVariants) {
                return this.productPurchasable;
            }
            return !!(this.selected && this.selected.purchasable);
        },
        get maxStock() {
            if (! this.trackInventory) {
                return 9999;
            }
            if (this.hasVariants) {
                return Math.max(0, Number(this.selected?.stock || 0));
            }
            return Math.max(0, Number(this.productStock || 0));
        },
        get stockThreshold() {
            if (this.hasVariants) {
                return Math.max(0, Number(this.selected?.threshold ?? this.productThreshold ?? 0));
            }
            return Math.max(0, Number(this.productThreshold || 0));
        },
        get showStockAmount() {
            if (! this.trackInventory) {
                return false;
            }
            const stock = this.maxStock;
            return stock > 0 && stock <= this.stockThreshold;
        },
        stockIsLow(stock, threshold) {
            const available = Math.max(0, Number(stock || 0));
            const limit = Math.max(0, Number(threshold || 0));
            return available > 0 && available <= limit;
        },
        get stagedCount() {
            return this.staged.reduce((sum, item) => sum + Number(item.quantity || 0), 0);
        },
        formatMoney(amount) {
            const value = Number(amount || 0);
            return this.currencySymbol + value.toFixed(2);
        },
        lineTotal(item) {
            return Number(item.unitPrice || 0) * Number(item.quantity || 0);
        },
        selectGallery(id) {
            const item = this.gallery.find((entry) => entry.id === String(id));
            if (! item) return;
            this.galleryId = String(item.id);
            this.swapHero();
            this.$nextTick(() => this.scrollPreviewIntoView());
        },
        selectVariant(id) {
            this.variantId = String(id);
            this.stageError = '';
            this.galleryId = String(this.gallery[0]?.id || '');
            this.swapHero();
            this.$nextTick(() => this.scrollPreviewIntoView());
        },
        swapHero() {
            const img = this.$root.querySelector('[data-hero-image]');
            if (! img || typeof window.auraSwapImage !== 'function') return;
            window.auraSwapImage(img, this.activeImage, { holdHeight: true });
        },
        scrollPreviewIntoView() {
            const preview = this.$refs.variantPreview;
            if (! preview) return;
            const active = preview.querySelector('[aria-selected=true]');
            if (! active) return;
            /* scrollIntoView() also scrolls the page, which jumps away from the tapped option on narrow screens where the strip sits above the option list. */
            const previewBox = preview.getBoundingClientRect();
            const activeBox = active.getBoundingClientRect();
            const offset = (activeBox.left + activeBox.width / 2) - (previewBox.left + previewBox.width / 2);
            preview.scrollBy({ left: offset, behavior: 'smooth' });
        },
        stagedKey(variantId) {
            return variantId ? String(variantId) : 'product';
        },
        addToStaged() {
            this.stageError = '';
            if (! this.canBuy) {
                this.stageError = this.i18n.outOfStock;
                return;
            }

            let qty = Math.floor(Number(this.quantity) || 0);
            if (qty < 1) {
                this.stageError = this.i18n.qtyMinOne;
                return;
            }

            const stock = this.maxStock;
            if (stock < 1) {
                this.stageError = this.i18n.outOfStock;
                return;
            }

            const variantId = this.hasVariants ? String(this.variantId) : null;
            const key = this.stagedKey(variantId);
            const existing = this.staged.find((item) => item.key === key);
            const already = existing ? Number(existing.quantity) : 0;
            const nextQty = Math.min(stock, already + qty);

            if (nextQty <= already) {
                this.stageError = this.i18n.noMoreStock;
                return;
            }

            const name = this.hasVariants
                ? (this.selected?.name || this.i18n.option)
                : this.productName;
            const unitPrice = this.hasVariants
                ? Number(this.selected?.price || 0)
                : Number(this.productPrice || 0);
            const priceLabel = this.hasVariants
                ? (this.selected?.priceLabel || this.formatMoney(unitPrice))
                : this.productPriceLabel;
            const image = this.hasVariants
                ? (this.selected?.image || this.activeImage || this.productImage)
                : (this.activeImage || this.productImage);

            if (existing) {
                existing.quantity = nextQty;
            } else {
                this.staged.push({
                    key,
                    variantId,
                    name,
                    quantity: nextQty,
                    unitPrice,
                    priceLabel,
                    image,
                });
            }

            this.quantity = 1;
        },
        removeStaged(index) {
            this.staged.splice(index, 1);
            this.confirmError = '';
        },
        buying: false,
        async buyNow() {
            this.stageError = '';
            if (this.buying) {
                return;
            }
            if (! this.canBuy) {
                this.stageError = this.i18n.outOfStock;
                return;
            }

            const qty = Math.floor(Number(this.quantity) || 0);
            if (qty < 1) {
                this.stageError = this.i18n.qtyMinOne;
                return;
            }

            this.buying = true;
            try {
                const body = { product_id: this.productId, quantity: qty };
                if (this.hasVariants && this.variantId) {
                    body.product_variant_id = this.variantId;
                }
                const data = await window.auraHttp(this.buyNowUrl, { method: 'POST', body });
                window.location.href = data.redirect || this.cartIndexUrl;
            } catch (error) {
                this.stageError = error?.message || this.i18n.couldNotBuyNow;
                this.buying = false;
            }
        },
        async confirmToBag() {
            if (! this.staged.length || this.confirming) {
                return;
            }

            this.confirming = true;
            this.confirmError = '';

            try {
                const body = new FormData();
                body.append('_token', this.csrf);
                body.append('product_id', this.productId);

                this.staged.forEach((item, index) => {
                    if (item.variantId) {
                        body.append(`items[${index}][product_variant_id]`, item.variantId);
                    }
                    body.append(`items[${index}][quantity]`, String(item.quantity));
                });

                const response = await fetch(this.cartBatchUrl, {
                    method: 'POST',
                    body,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                let payload = null;
                try {
                    payload = await response.json();
                } catch (e) {
                    payload = null;
                }

                if (! response.ok || payload?.ok === false) {
                    const message = payload?.message
                        || payload?.errors?.items?.[0]
                        || payload?.errors?.quantity?.[0]
                        || this.i18n.couldNotAdd;
                    throw new Error(message);
                }

                this.staged = [];
                window.location.href = payload?.redirect || this.cartIndexUrl;
            } catch (error) {
                this.confirmError = error?.message || this.i18n.couldNotAdd;
                this.confirming = false;
            }
        },
        wishlistSaving: false,
        wishlistSaved: false,
        async saveWishlist() {
            if (this.wishlistSaving || this.wishlistSaved) return;
            this.wishlistSaving = true;
            try {
                const body = new FormData();
                body.append('product_id', this.productId);
                if (this.hasVariants && this.variantId) {
                    body.append('product_variant_id', this.variantId);
                }
                const data = await window.auraHttp(@js(route('wishlist.store')), {
                    method: 'POST',
                    body,
                });
                this.wishlistSaved = true;
                window.dispatchEvent(new CustomEvent('aura:toast', {
                    detail: { message: data.message || this.i18n.savedWishlist, type: 'success' },
                }));
            } catch (error) {
                window.dispatchEvent(new CustomEvent('aura:toast', {
                    detail: { message: error?.message || this.i18n.couldNotWishlist, type: 'error' },
                }));
            } finally {
                this.wishlistSaving = false;
            }
        }
    }"
>
    <div class="grid lg:grid-cols-2 gap-6 lg:gap-10">
        <div class="w-full min-w-0 space-y-3">
            <div class="flex min-h-[280px] w-full items-center justify-center bg-beige/40 sm:min-h-[360px]">
                <img
                    data-hero-image
                    src="{{ $initialHeroImage }}"
                    alt="{{ $product->localized('name') }}"
                    class="mx-auto block h-auto max-h-[75vh] w-auto max-w-full object-contain"
                    decoding="auto"
                >
            </div>

            <div
                x-show="gallery.length > 1"
                x-cloak
                class="w-full min-w-0"
            >
                <div
                    x-ref="variantPreview"
                    class="product-gallery-scroll flex w-full gap-2 overflow-x-auto overscroll-x-contain touch-pan-x snap-x snap-mandatory pb-1"
                    role="listbox"
                    aria-label="{{ __('storefront.image_preview') }}"
                >
                    <template x-for="item in gallery" :key="item.id">
                        <button
                            type="button"
                            role="option"
                            class="group relative shrink-0 snap-start overflow-hidden border bg-beige/30 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-gold"
                            :class="galleryId === item.id
                                ? 'border-charcoal ring-1 ring-charcoal'
                                : 'border-beige hover:border-gold'"
                            :aria-selected="galleryId === item.id"
                            :aria-label="item.label"
                            :title="item.label"
                            @click="selectGallery(item.id)"
                        >
                            <span class="block h-16 w-16 sm:h-20 sm:w-20">
                                <img
                                    :src="item.image"
                                    :alt="item.label"
                                    class="h-full w-full object-cover"
                                    :class="item.purchasable === false ? 'opacity-40 grayscale' : ''"
                                    loading="lazy"
                                    decoding="async"
                                >
                            </span>
                            <span
                                x-show="item.purchasable === false"
                                x-cloak
                                class="absolute inset-x-0 bottom-0 bg-charcoal/70 px-1 py-0.5 text-center text-[10px] leading-tight text-ivory"
                            >{{ __('storefront.sold_out') }}</span>
                        </button>
                    </template>
                </div>
            </div>
        </div>
        <div class="w-full min-w-0">
            @if($product->brand)
                <div class="text-xs uppercase tracking-[0.18em] text-taupe mb-2">{{ $product->brand->localized('name') }}</div>
            @endif
            <h1 class="font-display text-4xl sm:text-5xl mb-3">{{ $product->localized('name') }}</h1>
            @if($product->gender)
                <p class="text-xs uppercase tracking-[0.16em] text-taupe mb-3">{{ $product->gender->label() }}</p>
            @endif
            @if($product->sizeLabel() && ! $product->has_variants)
                <p class="text-sm text-taupe mb-3">{{ __('storefront.size') }}: {{ $product->sizeLabel() }}</p>
            @endif

            @if($product->has_variants && $product->activeVariants->count() >= 2)
                <div
                    x-show="variants.length >= 2"
                    x-cloak
                    class="lg:hidden mb-4"
                >
                    <p class="text-[11px] uppercase tracking-[0.16em] text-taupe mb-2">{{ __('storefront.also_available_in') }}</p>
                    <div
                        class="flex gap-2 overflow-x-auto overscroll-x-contain touch-pan-x pb-1 -mx-1 px-1"
                        role="listbox"
                        aria-label="{{ __('storefront.quick_option_picker') }}"
                    >
                        <template x-for="variant in variants" :key="'mobile-chip-' + variant.id">
                            <button
                                type="button"
                                role="option"
                                class="shrink-0 border px-3 py-1.5 text-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-gold"
                                :class="(variantId === variant.id
                                    ? 'border-charcoal bg-ivory text-charcoal'
                                    : 'border-beige bg-[#FFFCFA] text-taupe hover:border-gold') + (variant.purchasable ? '' : ' ux-variant-disabled')"
                                :aria-selected="variantId === variant.id"
                                :disabled="!variant.purchasable"
                                @click="selectVariant(variant.id)"
                            >
                                <span x-text="variant.name"></span>
                            </button>
                        </template>
                    </div>
                </div>
            @endif

            <div class="mb-4 flex flex-wrap items-baseline gap-3">
                <p class="text-xl" x-text="selected?.priceLabel || productPriceLabel"></p>
                <p
                    class="text-sm text-taupe line-through"
                    x-show="selected?.compareAt || (!hasVariants && productCompareAt)"
                    x-cloak
                    x-text="selected?.compareAt || productCompareAt"
                ></p>
                @if($product->hasActiveOffer())
                    <a href="{{ route('offers.index') }}" class="text-[11px] uppercase tracking-[0.14em] text-blush">{{ __('storefront.in_hot_offer') }}</a>
                @endif
            </div>

            @if(($productOffers ?? collect())->isNotEmpty())
                <div class="mb-6 border border-beige bg-[#FFFCFA] p-4">
                    <div class="text-[11px] uppercase tracking-[0.16em] text-blush">
                        {{ $productOffers->contains(fn ($offer) => $offer->products->count() > 1) ? __('storefront.sold_as_set') : __('storefront.special_offer') }}
                    </div>
                    <p class="mt-1 text-sm">
                        @if($productOffers->contains(fn ($offer) => $offer->products->count() > 1))
                            {{ __('storefront.offer_buy_together') }}
                        @else
                            {{ __('storefront.offer_included_in') }}
                        @endif
                        @foreach($productOffers as $offer)
                            <a class="underline" href="{{ route('offers.show', $offer->slug) }}">{{ $offer->localized('title') }}</a>@if(! $loop->last)<span class="text-taupe"> {{ __('storefront.or') }} </span>@endif
                        @endforeach
                        {{ __('storefront.offer_regular_price') }}
                    </p>
                    <a href="{{ route('offers.show', $productOffers->first()->slug) }}" class="mt-2 inline-block text-xs text-taupe">{{ __('storefront.view_the_offer') }}</a>
                </div>
            @endif

            <p class="text-taupe mb-6">{{ $product->localized('short_description') }}</p>

            <p class="text-sm mb-6">
                <x-badge>
                    <span x-text="!canBuy ? i18n.outOfStockLabel : (showStockAmount ? i18n.lowStock : i18n.inStock)"></span>
                </x-badge>
                <span class="text-taupe" x-show="showStockAmount" x-cloak x-text="i18n.onlyLeft.replace(':count', String(maxStock))"></span>
            </p>

            <div class="space-y-5 max-w-lg">
                @if($product->has_variants && $product->activeVariants->isNotEmpty())
                    <div>
                        <div class="flex items-end justify-between gap-3 mb-3">
                            <label class="label mb-0">{{ __('storefront.choose_option') }}</label>
                            <p class="text-xs text-taupe" x-show="selected" x-cloak>
                                {{ __('storefront.selected') }}: <span class="text-charcoal" x-text="selected?.name"></span>
                            </p>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" role="listbox" aria-label="{{ __('storefront.product_options') }}">
                            <template x-for="variant in variants" :key="variant.id">
                                <button
                                    type="button"
                                    role="option"
                                    class="text-start border p-3 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-gold"
                                    :class="(variantId === variant.id
                                        ? 'border-charcoal bg-ivory'
                                        : 'border-beige bg-[#FFFCFA] hover:border-gold') + (variant.purchasable ? '' : ' ux-variant-disabled')"
                                    :aria-selected="variantId === variant.id"
                                    :disabled="!variant.purchasable"
                                    @click="selectVariant(variant.id)"
                                >
                                    <div class="flex gap-3">
                                        <div class="h-14 w-14 shrink-0 overflow-hidden border border-beige bg-beige/30">
                                            <img :src="variant.image" alt="" class="h-full w-full object-cover">
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <div class="font-medium leading-snug" x-text="variant.name"></div>
                                            <div class="mt-1 text-sm" x-text="variant.priceLabel"></div>
                                            <div class="mt-1 text-xs text-taupe">
                                                <span
                                                    x-show="variant.purchasable && stockIsLow(variant.stock, variant.threshold)"
                                                    x-cloak
                                                    x-text="i18n.onlyLeft.replace(':count', String(variant.stock))"
                                                ></span>
                                                <span x-show="!variant.purchasable" x-cloak x-text="i18n.soldOut"></span>
                                            </div>
                                        </div>
                                    </div>
                                </button>
                            </template>
                        </div>
                    </div>
                @endif

                <div class="max-w-sm">
                    <label class="label" for="quantity">{{ __('storefront.quantity') }}</label>
                    <input
                        id="quantity"
                        type="number"
                        x-model.number="quantity"
                        min="1"
                        :max="Math.max(1, maxStock)"
                        class="input"
                    >
                </div>

                <p x-show="stageError" x-cloak class="text-sm text-blush" x-text="stageError"></p>

                <button
                    class="btn btn-primary w-full max-w-sm"
                    type="button"
                    :disabled="!canBuy"
                    @click="addToStaged()"
                >
                    {{ __('storefront.add_to_bag') }}
                </button>

                <button
                    class="btn btn-secondary w-full max-w-sm"
                    type="button"
                    x-show="canBuy"
                    :disabled="buying"
                    :aria-busy="buying.toString()"
                    @click="buyNow()"
                >
                    <span x-show="!buying">{{ __('storefront.buy_now') }}</span>
                    <span x-show="buying" x-cloak class="inline-flex items-center gap-2">
                        <span class="ux-spinner" aria-hidden="true"></span>
                        {{ __('storefront.buy_now_opening') }}
                    </span>
                </button>

                <x-trust-product-notes class="max-w-sm" />
                <x-trust-reassurance class="max-w-sm" />

                <div
                    x-show="staged.length > 0"
                    x-cloak
                    class="max-w-sm border border-beige bg-[#FFFCFA] p-4 space-y-4"
                >
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="font-display text-xl">{{ __('storefront.your_selection') }}</h2>
                        <span class="text-xs uppercase tracking-widest text-taupe" x-text="stagedCount + ' ' + (stagedCount === 1 ? i18n.itemOne : i18n.itemMany)"></span>
                    </div>

                    <ul class="space-y-3">
                        <template x-for="(item, index) in staged" :key="item.key">
                            <li class="flex gap-3 border-b border-beige pb-3 last:border-0 last:pb-0">
                                <div class="h-14 w-14 shrink-0 overflow-hidden border border-beige bg-beige/30">
                                    <img :src="item.image" alt="" class="h-full w-full object-cover">
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div class="font-medium leading-snug" x-text="item.name"></div>
                                    <div class="mt-1 text-sm text-taupe">
                                        {{ __('storefront.qty') }} <span x-text="item.quantity"></span>
                                        · <span x-text="formatMoney(lineTotal(item))"></span>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="shrink-0 h-8 w-8 flex items-center justify-center text-taupe hover:text-charcoal transition"
                                    aria-label="{{ __('storefront.remove_from_selection') }}"
                                    @click="removeStaged(index)"
                                >
                                    <span aria-hidden="true" class="text-xl leading-none">&times;</span>
                                </button>
                            </li>
                        </template>
                    </ul>

                    <p x-show="confirmError" x-cloak class="text-sm text-blush" x-text="confirmError"></p>

                    <button
                        class="btn btn-gold w-full"
                        type="button"
                        :disabled="confirming || staged.length === 0"
                        :aria-busy="confirming.toString()"
                        @click="confirmToBag()"
                    >
                        <span x-show="!confirming">{{ __('storefront.confirm_to_bag') }}</span>
                        <span x-show="confirming" x-cloak class="inline-flex items-center gap-2">
                            <span class="ux-spinner" aria-hidden="true"></span>
                            {{ __('storefront.adding') }}
                        </span>
                    </button>
                    <p class="text-xs text-taupe leading-snug">
                        {{ __('storefront.selection_staging_note') }}
                    </p>
                </div>
            </div>

            @auth
                <div class="mt-3 max-w-sm">
                    <button
                        class="btn btn-secondary w-full"
                        type="button"
                        :disabled="wishlistSaving || wishlistSaved"
                        @click="saveWishlist()"
                    >
                        <span x-show="!wishlistSaving && !wishlistSaved">{{ __('storefront.save_to_wishlist') }}</span>
                        <span x-show="wishlistSaving" x-cloak>{{ __('storefront.saving') }}</span>
                        <span x-show="wishlistSaved && !wishlistSaving" x-cloak>{{ __('storefront.saved_to_wishlist') }}</span>
                    </button>
                </div>
            @endauth

            <div class="mt-10 space-y-6 text-sm leading-relaxed">
                @if($product->localized('description'))
                    <div><h2 class="font-display text-2xl mb-2">{{ __('storefront.details') }}</h2><div class="text-taupe whitespace-pre-line">{{ $product->localized('description') }}</div></div>
                @endif
                @if($product->localized('ingredients'))
                    <div><h2 class="font-display text-2xl mb-2">{{ __('storefront.ingredients') }}</h2><div class="text-taupe whitespace-pre-line">{{ $product->localized('ingredients') }}</div></div>
                @endif
                @if($product->localized('how_to_use'))
                    <div><h2 class="font-display text-2xl mb-2">{{ __('storefront.how_to_use') }}</h2><div class="text-taupe whitespace-pre-line">{{ $product->localized('how_to_use') }}</div></div>
                @endif
            </div>
        </div>
    </div>

    @if(($offerProducts ?? collect())->isNotEmpty())
        <section class="mt-20">
            <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
                <h2 class="font-display text-3xl">{{ __('storefront.also_in_set') }}</h2>
                @if(($productOffers ?? collect())->isNotEmpty())
                    <a href="{{ route('offers.show', $productOffers->first()->slug) }}" class="text-sm text-taupe">{{ __('storefront.view_offer') }}</a>
                @endif
            </div>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-5">
                @foreach($offerProducts as $item)
                    <x-product-card :product="$item" />
                @endforeach
            </div>
        </section>
    @endif

    @if($related->isNotEmpty())
        <section class="mt-20">
            <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
                <h2 class="font-display text-3xl">{{ __('storefront.you_may_also_like') }}</h2>
                <p class="text-sm text-taupe">{{ __('storefront.related_rank_note') }}</p>
            </div>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-5">
                @foreach($related as $item)
                    <x-product-card
                        :product="$item"
                        :match-reason="$item->match_reason ?? null"
                    />
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection
