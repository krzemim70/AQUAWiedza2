<nav class="card listing-sidebar-card mb-6" aria-label="Kategorie sklepu">
    <h2 class="listing-sidebar-heading">Kategorie</h2>
    <ul class="shop-tree">
        <li>
            <a
                href="{{ route('shop.index') }}"
                @class(['shop-tree-link', 'shop-tree-link-active' => $department === null])
                @if ($department === null) aria-current="page" @endif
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
    </ul>
</nav>
