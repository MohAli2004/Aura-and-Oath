import './bootstrap';
import Alpine from 'alpinejs';
import checkoutPage from './checkout';
import initInventoryAdjust from './inventory-adjust';
import pushNotifications from './push-notifications';
import { auraFetch, flashToast, notifyNotificationsChanged } from './aura-http';

window.Alpine = Alpine;
window.auraHttp = auraFetch;
window.auraFlash = flashToast;
window.auraNotifyNotificationsChanged = notifyNotificationsChanged;

let auraImageSwapToken = 0;

// Changing src on the same <img> keeps the previous photo painted until the
// next file has fully loaded. Replacing the element drops that frame at once
// so the next photo can appear while it is still loading.
window.auraSwapImage = function (img, src, options = {}) {
    if (!(img instanceof HTMLImageElement)) {
        return null;
    }

    const nextSrc = String(src || '');
    if (nextSrc === '' || img.getAttribute('src') === nextSrc) {
        return img;
    }

    const parent = img.parentElement;
    const next = document.createElement('img');
    next.alt = img.getAttribute('alt') || '';
    next.className = options.className || img.className;
    next.decoding = 'auto';

    img.getAttributeNames().forEach((name) => {
        if (name.startsWith('data-')) {
            next.setAttribute(name, img.getAttribute(name) ?? '');
        }
    });

    if (options.holdHeight && parent) {
        const height = img.getBoundingClientRect().height;
        if (height > 8) {
            parent.style.minHeight = `${Math.ceil(height)}px`;
        }
    }

    const token = String(++auraImageSwapToken);
    if (parent) {
        parent.setAttribute('data-image-swap', token);
        parent.classList.add('is-image-loading');
    }

    const settle = () => {
        if (! parent || parent.getAttribute('data-image-swap') !== token) {
            return;
        }

        parent.classList.remove('is-image-loading');
        parent.removeAttribute('data-image-swap');
        if (options.holdHeight) {
            parent.style.minHeight = '';
        }
    };

    next.addEventListener('load', settle, { once: true });
    next.addEventListener('error', settle, { once: true });
    img.replaceWith(next);
    next.src = nextSrc;

    if (next.complete) {
        settle();
    }

    return next;
};

window.auraOverlay = {
    ids: new Set(),
    set(id, locked) {
        if (locked) {
            this.ids.add(id);
        } else {
            this.ids.delete(id);
        }

        document.documentElement.classList.toggle('ux-overlay-open', this.ids.size > 0);
    },
};

window.addEventListener('aura:cart-count', (event) => {
    const count = Number(event.detail?.count ?? 0);
    document.querySelectorAll('[data-cart-count]').forEach((el) => {
        el.textContent = String(count);
        el.hidden = count < 1;
        el.classList.remove('ux-cart-pulse');
        void el.offsetWidth;
        el.classList.add('ux-cart-pulse');
    });
});

Alpine.data('checkoutPage', checkoutPage);
Alpine.data('pushNotifications', pushNotifications);
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initInventoryAdjust());
} else {
    initInventoryAdjust();
}
Alpine.data('productCard', (config = {}) => ({
    productId: config.productId,
    variants: Array.isArray(config.variants) ? config.variants : [],
    variantIndex: Number(config.variantIndex || 0),
    fallbackImage: config.fallbackImage || '',
    basePriceLabel: config.basePriceLabel || '',
    baseCompareAt: config.baseCompareAt || null,
    baseStockLabel: config.baseStockLabel || '',
    baseCanBuy: Boolean(config.baseCanBuy),
    baseMaxQty: (config.baseMaxQty === null || config.baseMaxQty === undefined || config.baseMaxQty === '')
        ? null
        : (Number.isFinite(Number(config.baseMaxQty)) ? Number(config.baseMaxQty) : null),
    baseVariantId: config.baseVariantId ?? null,
    authenticated: Boolean(config.authenticated),
    cartUrl: config.cartUrl,
    buyNowUrl: config.buyNowUrl,
    wishlistUrl: config.wishlistUrl,
    loginUrl: config.loginUrl,
    adding: false,
    buying: false,
    wishing: false,
    wished: Boolean(config.wished),
    quantity: 1,
    slideDirection: 1,
    touchStartX: null,
    get hasCarousel() {
        return this.variants.length > 1;
    },
    get currentVariant() {
        return this.variants[this.variantIndex] || this.variants[0] || null;
    },
    get variantId() {
        return this.currentVariant?.id ?? this.baseVariantId;
    },
    get canBuy() {
        if (this.currentVariant) {
            return Boolean(this.currentVariant.purchasable);
        }

        return this.baseCanBuy;
    },
    get activeImage() {
        return this.currentVariant?.image || this.fallbackImage;
    },
    get priceLabel() {
        return this.currentVariant?.priceLabel || this.basePriceLabel;
    },
    get compareAt() {
        return this.currentVariant ? (this.currentVariant.compareAt || null) : this.baseCompareAt;
    },
    get stockLabel() {
        return this.currentVariant?.stockLabel || this.baseStockLabel;
    },
    get maxQty() {
        if (this.currentVariant && this.currentVariant.stock != null) {
            return Math.max(1, Number(this.currentVariant.stock) || 1);
        }

        if (this.baseMaxQty != null) {
            return Math.max(1, this.baseMaxQty);
        }

        return null;
    },
    normalizeQty() {
        let value = Number.parseInt(this.quantity, 10);

        if (! Number.isFinite(value) || value < 1) {
            value = 1;
        }

        if (this.maxQty != null) {
            value = Math.min(value, this.maxQty);
        }

        this.quantity = value;
    },
    goToVariant(index, direction = 1) {
        if (! this.hasCarousel) {
            return;
        }

        const total = this.variants.length;
        const nextIndex = ((index % total) + total) % total;
        if (nextIndex === this.variantIndex) {
            return;
        }

        this.slideDirection = direction;
        this.variantIndex = nextIndex;
        this.swapCardImage();
    },
    swapCardImage() {
        const img = this.$root.querySelector('[data-card-image]');
        if (! img || typeof window.auraSwapImage !== 'function') {
            return;
        }

        const directionClass = this.slideDirection === 1 ? 'is-next' : 'is-prev';
        window.auraSwapImage(img, this.activeImage, {
            className: `product-card-slide w-full h-full object-cover ${directionClass}`,
        });
    },
    nextVariant() {
        this.goToVariant(this.variantIndex + 1, 1);
    },
    prevVariant() {
        this.goToVariant(this.variantIndex - 1, -1);
    },
    onTouchStart(event) {
        if (! this.hasCarousel) {
            return;
        }

        this.touchStartX = event.changedTouches?.[0]?.clientX ?? null;
    },
    onTouchEnd(event) {
        if (! this.hasCarousel || this.touchStartX == null) {
            return;
        }

        const endX = event.changedTouches?.[0]?.clientX ?? this.touchStartX;
        const delta = endX - this.touchStartX;
        this.touchStartX = null;

        if (Math.abs(delta) < 36) {
            return;
        }

        if (delta < 0) {
            this.nextVariant();
        } else {
            this.prevVariant();
        }
    },
    async addToBag() {
        if (this.adding || ! this.canBuy) {
            return;
        }

        this.normalizeQty();
        this.adding = true;

        try {
            const body = {
                product_id: this.productId,
                quantity: this.quantity,
            };

            if (this.variantId) {
                body.product_variant_id = this.variantId;
            }

            const data = await window.auraHttp(this.cartUrl, { method: 'POST', body });
            window.auraFlash(data.message || window.auraI18n?.addedToBag || 'Added to bag.');

            if (typeof data.count === 'number') {
                window.dispatchEvent(new CustomEvent('aura:cart-count', { detail: { count: data.count } }));
            }
        } catch (error) {
            window.auraFlash(error?.message || window.auraI18n?.couldNotAddToBag || 'Could not add to bag.', 'error');
        } finally {
            this.adding = false;
        }
    },
    async buyNow() {
        if (this.adding || this.buying || ! this.canBuy) {
            return;
        }

        this.normalizeQty();
        this.buying = true;

        try {
            const body = {
                product_id: this.productId,
                quantity: this.quantity,
            };

            if (this.variantId) {
                body.product_variant_id = this.variantId;
            }

            const data = await window.auraHttp(this.buyNowUrl, { method: 'POST', body });
            window.location.href = data.redirect || this.buyNowUrl;
        } catch (error) {
            window.auraFlash(error?.message || window.auraI18n?.couldNotBuyNow || 'Could not start checkout.', 'error');
            this.buying = false;
        }
    },
    async toggleWishlist() {
        if (! this.authenticated) {
            window.location.href = this.loginUrl;
            return;
        }

        if (this.wishing) {
            return;
        }

        this.wishing = true;
        const next = ! this.wished;
        this.wished = next;

        try {
            const body = { product_id: this.productId };

            if (this.variantId) {
                body.product_variant_id = this.variantId;
            }

            const data = await window.auraHttp(this.wishlistUrl, { method: 'POST', body });
            this.wished = Boolean(data.wished);
            window.auraFlash(data.message || (this.wished ? (window.auraI18n?.savedToWishlist || 'Saved to wishlist.') : (window.auraI18n?.removedFromWishlist || 'Removed from wishlist.')));

            if (! this.wished) {
                const wrap = this.$el.closest('[data-wishlist-item]');
                wrap?.remove();
                window.dispatchEvent(new CustomEvent('aura-wishlist-removed'));
            }
        } catch (error) {
            this.wished = ! next;
            window.auraFlash(error?.message || window.auraI18n?.couldNotUpdateWishlist || 'Could not update wishlist.', 'error');
        } finally {
            this.wishing = false;
        }
    },
}));
Alpine.start();
