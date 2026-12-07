<?php

namespace App\Domain\Seo;

use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\PublicShopProfile;
use App\Domain\Shops\Data\ShopOfferCard;

/** Centralny generator danych strukturalnych JSON-LD (schema.org) dla stron publicznych i sklepu. */
final class StructuredData
{
    /** @param array<string, mixed> $schema */
    public static function encode(array $schema): string
    {
        return json_encode(
            $schema,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Łączy wiele węzłów schema.org w jeden blok `@graph` ze wspólnym `@context`.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, mixed>
     */
    public static function graph(array $nodes): array
    {
        $clean = [];
        foreach ($nodes as $node) {
            unset($node['@context']);
            $clean[] = $node;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $clean,
        ];
    }

    /**
     * Strona główna: `Organization` (z logo PNG/SVG co najmniej 112 px) oraz `WebSite` z `SearchAction`.
     *
     * @return array<string, mixed>
     */
    public static function home(
        string $homeUrl,
        string $logoUrl,
        string $searchUrl,
        int $logoWidth = 512,
        int $logoHeight = 512,
    ): array {
        $organization = [
            '@type' => 'Organization',
            'name' => 'Aikwarium',
            'url' => $homeUrl,
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $logoUrl,
                'width' => $logoWidth,
                'height' => $logoHeight,
            ],
        ];

        $website = [
            '@type' => 'WebSite',
            'name' => 'Aikwarium',
            'url' => $homeUrl,
            'inLanguage' => 'pl-PL',
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $searchUrl.'?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];

        return self::graph([$organization, $website]);
    }

    /**
     * `BreadcrumbList` zgodny z okruszkami HTML (każdy poziom ma `position`, `name` oraz `item`).
     *
     * @param  list<array{name: string, url: string}>  $items
     * @return array<string, mixed>
     */
    public static function breadcrumbs(array $items): array
    {
        $elements = [];
        foreach ($items as $index => $item) {
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $elements,
        ];
    }

    /**
     * Karta produktu katalogu (`/katalog/{area}/{id}`): `Product` oraz `AggregateOffer` (tylko gdy są aktywne oferty).
     *
     * @param  list<PublicOffer>  $offers
     * @return array<string, mixed>
     */
    public static function product(
        CatalogEntry $entry,
        string $url,
        string $description,
        ?string $imageUrl,
        array $offers,
    ): array {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $entry->name,
            'sku' => $entry->id,
            'url' => $url,
            'description' => $description,
            'category' => $entry->area->label(),
        ];

        if ($imageUrl !== null && trim($imageUrl) !== '') {
            $schema['image'] = trim($imageUrl);
        }

        $brand = trim((string) ($entry->fields['Marka'] ?? $entry->fields['producent'] ?? ''));
        if ($brand !== '') {
            $schema['brand'] = [
                '@type' => 'Brand',
                'name' => $brand,
            ];
        }

        if ($offers !== []) {
            $prices = array_map(
                static fn (PublicOffer $offer): int => $offer->priceGrosze,
                $offers,
            );

            $hasAvailable = false;
            foreach ($offers as $offer) {
                if ($offer->freeQty > 0) {
                    $hasAvailable = true;
                    break;
                }
            }

            $eans = array_values(array_unique(array_filter(
                array_map(static fn (PublicOffer $offer): ?string => $offer->ean, $offers),
                static fn (?string $ean): bool => $ean !== null && preg_match('/^\d{13}$/', $ean) === 1,
            )));
            if (count($eans) === 1) {
                $schema['gtin13'] = $eans[0];
            }

            $schema['offers'] = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => 'PLN',
                'lowPrice' => self::formatPrice(min($prices)),
                'highPrice' => self::formatPrice(max($prices)),
                'offerCount' => count($offers),
                'availability' => $hasAvailable
                    ? 'https://schema.org/InStock'
                    : 'https://schema.org/OutOfStock',
            ];
        }

        return $schema;
    }

    /**
     * `ItemList` pierwszych ofert wyświetlanych na stronach katalogu `/sklep*` (null dla pustej listy).
     *
     * @param  list<ShopOfferCard>  $cards
     * @param  callable(ShopOfferCard): string  $itemUrl
     * @param  callable(ShopOfferCard): ?string  $imageUrl
     * @return array<string, mixed>|null
     */
    public static function offerItemList(
        array $cards,
        string $name,
        string $url,
        callable $itemUrl,
        callable $imageUrl,
        int $limit = 12,
    ): ?array {
        if ($cards === [] || $limit <= 0) {
            return null;
        }

        $elements = [];
        foreach (array_slice($cards, 0, $limit) as $index => $card) {
            $resolvedUrl = $itemUrl($card);
            $resolvedImage = $imageUrl($card);

            $product = [
                '@type' => 'Product',
                'name' => $card->recordName,
                'url' => $resolvedUrl,
                'offers' => [
                    '@type' => 'Offer',
                    'priceCurrency' => 'PLN',
                    'price' => self::formatPrice($card->offer->priceGrosze),
                    'availability' => $card->offer->freeQty > 0
                        ? 'https://schema.org/InStock'
                        : 'https://schema.org/OutOfStock',
                    'seller' => [
                        '@type' => 'Organization',
                        'name' => $card->offer->shopName,
                    ],
                ],
            ];

            if ($resolvedImage !== null && trim($resolvedImage) !== '') {
                $product['image'] = trim($resolvedImage);
            }

            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'url' => $resolvedUrl,
                'item' => $product,
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => $name,
            'url' => $url,
            'numberOfItems' => count($elements),
            'itemListElement' => $elements,
        ];
    }

    /**
     * Wizytówka sklepu (`/sklepy/{slug}`): `Store` z adresami placówek oraz `AggregateRating` (tylko powyżej progu opinii).
     *
     * @return array<string, mixed>
     */
    public static function store(PublicShopProfile $shop, string $url): array
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Store',
            'name' => $shop->name,
            'url' => $url,
        ];

        $email = $shop->seller->contactEmail !== null ? trim($shop->seller->contactEmail) : '';
        if ($email !== '') {
            $schema['email'] = $email;
        }

        $phone = $shop->seller->contactPhone !== null ? trim($shop->seller->contactPhone) : '';
        if ($phone === '') {
            foreach ($shop->locations as $location) {
                if ($location->phone !== null && trim($location->phone) !== '') {
                    $phone = trim($location->phone);
                    break;
                }
            }
        }
        if ($phone !== '') {
            $schema['telephone'] = $phone;
        }

        $addresses = [];
        foreach ($shop->locations as $location) {
            $city = trim($location->city);
            $street = $location->address !== null ? trim($location->address) : '';
            if ($city === '' && $street === '') {
                continue;
            }

            $postal = [
                '@type' => 'PostalAddress',
                'addressCountry' => 'PL',
            ];
            if ($street !== '') {
                $postal['streetAddress'] = $street;
            }
            if ($city !== '') {
                $postal['addressLocality'] = $city;
            }
            $addresses[] = $postal;
        }

        if ($addresses === [] && $shop->seller->address !== null && trim($shop->seller->address) !== '') {
            $addresses[] = [
                '@type' => 'PostalAddress',
                'streetAddress' => trim($shop->seller->address),
                'addressCountry' => 'PL',
            ];
        }

        if (count($addresses) === 1) {
            $schema['address'] = $addresses[0];
        } elseif (count($addresses) > 1) {
            $schema['address'] = $addresses;
        }

        if (
            count($shop->locations) === 1
            && $shop->locations[0]->openingHours !== null
            && trim($shop->locations[0]->openingHours) !== ''
        ) {
            $schema['openingHours'] = trim($shop->locations[0]->openingHours);
        }

        if ($shop->rating->average !== null && $shop->rating->count > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => round($shop->rating->average, 2),
                'reviewCount' => $shop->rating->count,
                'bestRating' => 5,
                'worstRating' => 1,
            ];
        }

        return $schema;
    }

    public static function formatPrice(int $grosze): string
    {
        return number_format($grosze / 100, 2, '.', '');
    }
}
