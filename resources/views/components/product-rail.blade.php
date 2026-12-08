@props([
    'title',
    'products',
    'empty' => null,
    'moreUrl' => null,
])

@php
    $products = collect($products);
@endphp

<section {{ $attributes->class('max-w-7xl mx-auto px-4 sm:px-6 py-16') }}>
    <h2 class="font-display text-4xl mb-8">{{ $title }}</h2>

    @if($products->isEmpty())
        <p class="text-taupe">{{ $empty }}</p>
    @else
        <div class="grid grid-cols-2 items-stretch gap-5 md:grid-cols-4">
            @foreach($products as $product)
                <x-product-card :product="$product" />
            @endforeach
        </div>
    @endif

    @if($moreUrl)
        <div class="mt-10 text-center">
            <a
                href="{{ $moreUrl }}"
                class="btn btn-primary"
                style="min-width: 16rem; padding: 0.95rem 2.75rem; letter-spacing: 0.14em; text-transform: uppercase; font-size: 0.75rem;"
            >{{ __('storefront.show_more') }}</a>
        </div>
    @endif
</section>
