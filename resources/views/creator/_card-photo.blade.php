<figure class="m-0" x-data="{ failedUrls: [], get photo() { return this.cardPhoto({ ...this.item, area: '{{ $photoArea ?? '' }}' || this.item.area }, this.failedUrls) } }">
    <div class="creator-card-media">
        <template x-if="photo">
            <img :src="photo.url" :alt="item.name" width="400" height="300" loading="lazy" decoding="async" x-on:error="failedUrls.push($el.getAttribute('src'))">
        </template>
        <template x-if="!photo">
            <span class="creator-card-placeholder">Zdjęcie w przygotowaniu</span>
        </template>
    </div>
    <template x-if="photo && (photo.isTest || photo.shopName || photo.attributionRequired)">
        <figcaption class="mt-1 text-xs text-muted">
            <template x-if="photo.isTest">
                <span class="block">Zdjęcie poglądowe</span>
            </template>
            <template x-if="photo.shopName">
                <span class="block" x-text="'Zdjęcie: ' + photo.shopName"></span>
            </template>
            <template x-if="photo.attributionRequired">
                <span class="block">
                    <span x-text="photo.author + ' · ' + photo.source"></span>
                    <template x-if="photo.licence === 'cc_by_4'">
                        <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>
                    </template>
                    · wycięto tło
                </span>
            </template>
        </figcaption>
    </template>
    @if ($sceneCard ?? false)
        @include('creator._scene-photo-credit', [
            'asset' => 'sceneAsset(item.id)',
            'kind' => 'sceneAssetKind(item.id)',
            'showCredit' => "!scene && item.kind === 'Ryba' && sceneAsset(item.id)?.attributionRequired && !photo?.attributionRequired",
        ])
    @endif
</figure>
