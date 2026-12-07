@php
    $inServices = (bool) ($inServices ?? false);
    $activeServiceCategory = $activeServiceCategory ?? null;
    $serviceCategories = $serviceCategories ?? [];
    $totalServiceOffers = (int) ($totalServiceOffers ?? 0);
    $isAllOffersActive = $department === null && ! $inServices;
    $isExactServices = $inServices && $activeServiceCategory === null;
@endphp
<nav class="card listing-sidebar-card mb-6" aria-label="Kategorie sklepu">
    <h2 class="listing-sidebar-heading">Kategorie</h2>
    <ul class="shop-tree">
        <li>
            <a
                href="{{ route('shop.index') }}"
                @class(['shop-tree-link', 'shop-tree-link-active' => $isAllOffersActive])
                @if ($isAllOffersActive) aria-current="page" @endif
            >
                <span>Wszystkie oferty</span>
                <span class="shop-tree-count tabular-nums">{{ $totalShopOffers }}</span>
            </a>
        </li>

        @foreach ($tree as $dept)
            @php
                $isActiveDept = $department !== null && $department->id === $dept->id;
                $isExactDept = $isActiveDept && $subcategory === null;
            @endphp
            <li>
                @if ($dept->children !== [])
                    <details class="shop-tree-details" data-category-department="{{ $dept->slug }}" @if ($isActiveDept) open @endif>
                        <summary class="shop-tree-summary">
                            <a
                                href="{{ route('shop.department', $dept->slug) }}"
                                @class(['shop-tree-dept-link', 'shop-tree-link-active' => $isExactDept, 'shop-tree-link-branch' => $isActiveDept && ! $isExactDept])
                                @if ($isExactDept) aria-current="page" @endif
                            >
                                <span>{{ $dept->name }}</span>
                                <span class="shop-tree-count tabular-nums">{{ $dept->offerCount }}</span>
                            </a>
                            <span class="shop-tree-chevron" aria-hidden="true">
                                <x-heroicon-o-chevron-down class="shop-tree-chevron-icon" />
                            </span>
                            <span class="sr-only">Podkategorie działu {{ $dept->name }}</span>
                        </summary>

                        <ul class="shop-tree-children">
                            @foreach ($dept->children as $child)
                                @php
                                    $isCurrentSub = $subcategory !== null && $subcategory->id === $child->id;
                                @endphp
                                <li>
                                    <a
                                        href="{{ route('shop.subcategory', [$dept->slug, $child->slug]) }}"
                                        @class(['shop-tree-sublink', 'shop-tree-link-active' => $isCurrentSub])
                                        @if ($isCurrentSub) aria-current="page" @endif
                                    >
                                        <span>{{ $child->name }}</span>
                                        <span class="shop-tree-count tabular-nums">{{ $child->offerCount }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @else
                    <a
                        href="{{ route('shop.department', $dept->slug) }}"
                        @class(['shop-tree-link', 'shop-tree-link-active' => $isExactDept])
                        @if ($isExactDept) aria-current="page" @endif
                    >
                        <span>{{ $dept->name }}</span>
                        <span class="shop-tree-count tabular-nums">{{ $dept->offerCount }}</span>
                    </a>
                @endif
            </li>
        @endforeach

        <li>
            @if ($serviceCategories !== [])
                <details class="shop-tree-details" data-category-department="uslugi" @if ($inServices) open @endif>
                    <summary class="shop-tree-summary">
                        <a
                            href="{{ route('services.index') }}"
                            @class([
                                'shop-tree-dept-link',
                                'shop-tree-link-active' => $isExactServices,
                                'shop-tree-link-branch' => $inServices && ! $isExactServices,
                            ])
                            @if ($isExactServices) aria-current="page" @endif
                        >
                            <span>Usługi</span>
                            <span class="shop-tree-count tabular-nums">{{ $totalServiceOffers }}</span>
                        </a>
                        <span class="shop-tree-chevron" aria-hidden="true">
                            <x-heroicon-o-chevron-down class="shop-tree-chevron-icon" />
                        </span>
                        <span class="sr-only">Kategorie działu Usługi</span>
                    </summary>

                    <ul class="shop-tree-children">
                        @foreach ($serviceCategories as $srvCat)
                            @php
                                $isCurrentSrv = $activeServiceCategory !== null && $activeServiceCategory->id === $srvCat->id;
                                $isBranchSrv = $activeServiceCategory !== null && $activeServiceCategory->parentId === $srvCat->id;
                            @endphp
                            <li>
                                <a
                                    href="{{ route('services.category', $srvCat->slug) }}"
                                    @class([
                                        'shop-tree-sublink',
                                        'shop-tree-link-active' => $isCurrentSrv,
                                        'shop-tree-link-branch' => $isBranchSrv,
                                    ])
                                    @if ($isCurrentSrv) aria-current="page" @endif
                                >
                                    <span>{{ $srvCat->name }}</span>
                                    <span class="shop-tree-count tabular-nums">{{ $srvCat->offerCount }}</span>
                                </a>
                                @if ($srvCat->children !== [] && ($isCurrentSrv || $isBranchSrv))
                                    <ul class="shop-tree-children">
                                        @foreach ($srvCat->children as $srvChild)
                                            @php
                                                $isCurrentSrvChild = $activeServiceCategory !== null && $activeServiceCategory->id === $srvChild->id;
                                            @endphp
                                            <li>
                                                <a
                                                    href="{{ route('services.category', $srvChild->slug) }}"
                                                    @class(['shop-tree-sublink', 'shop-tree-link-active' => $isCurrentSrvChild])
                                                    @if ($isCurrentSrvChild) aria-current="page" @endif
                                                >
                                                    <span>{{ $srvChild->name }}</span>
                                                    <span class="shop-tree-count tabular-nums">{{ $srvChild->offerCount }}</span>
                                                </a>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </details>
            @else
                <a
                    href="{{ route('services.index') }}"
                    @class(['shop-tree-link', 'shop-tree-link-active' => $isExactServices])
                    @if ($isExactServices) aria-current="page" @endif
                >
                    <span>Usługi</span>
                    <span class="shop-tree-count tabular-nums">{{ $totalServiceOffers }}</span>
                </a>
            @endif
        </li>
    </ul>
</nav>
