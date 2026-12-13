<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSize;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    /**
     * Search modal: matches product code, name, price or category name and
     * returns the matching products for the modal to list.
     */
    public function productCodeLookup(Request $request)
    {
        $term = trim((string) $request->query('q'));
        if ($term === '') {
            return response()->json(['products' => []]);
        }

        $code = strtoupper(preg_replace('/\s+/', '', $term));
        if (ctype_digit($code)) {
            $code = 'PR' . $code; // "1687" finds PR1687
        }
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $priceText = str_replace([',', '₹', ' '], '', $term);
        $price = is_numeric($priceText) ? (float) $priceText : null;

        $products = Product::active()->clientListable()->with(['images', 'category'])
            ->where(function ($q) use ($code, $like, $price) {
                $q->where('product_code', $code);
                // A bare number is a code or a price; text also matches names ("Under 199" must not match "1").
                if ($price === null) {
                    $q->orWhere('name', 'LIKE', $like)
                      ->orWhereHas('category', fn ($cq) => $cq->where('name', 'LIKE', $like))
                      ->orWhereHas('categories', fn ($cq) => $cq->where('name', 'LIKE', $like));
                } else {
                    $q->orWhere('final_price', $price)->orWhere('price', $price);
                }
            })
            // Exact code match first, then name matches.
            ->orderByRaw('product_code = ? DESC', [$code])
            ->orderByRaw('name LIKE ? DESC', [$like])
            ->orderBy('name')
            ->limit(30)
            ->get();

        return response()->json(['products' => $products->map(fn ($p) => [
            'code' => $p->product_code,
            'name' => $p->name,
            'category' => $p->category?->name,
            'image' => $p->primary_image_url,
            'price' => number_format($p->effective_final_price, 2),
            'url' => route('product.detail', $p->slug),
        ])->values()]);
    }

    public function index(Request $request)
    {
        $query = Product::active()->clientListable()->with(['category', 'categories', 'images', 'sizes', 'comboCategory']);
        if (! $request->filled('category')) {
            $query->visibleInCollection();
        }

        // General search box (partial matching product name or category name)
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  // Product code is matched exactly ("pr 12" finds PR12, not PR120).
                  ->orWhere('product_code', strtoupper(preg_replace('/\s+/', '', $search)))
                  ->orWhere('description', 'LIKE', "%{$search}%")
                  ->orWhereHas('category', function ($cq) use ($search) {
                      $cq->where('name', 'LIKE', "%{$search}%");
                  })
                  ->orWhereHas('categories', function ($cq) use ($search) {
                      $cq->where('name', 'LIKE', "%{$search}%");
                  });
            });
        }

        // Category Filter
        if ($request->filled('category')) {
            $categorySlug = $request->category;
            $query->where(function ($q) use ($categorySlug) {
                $q->whereHas('category', function ($cq) use ($categorySlug) {
                    $cq->where('slug', $categorySlug);
                })->orWhereHas('categories', function ($cq) use ($categorySlug) {
                    $cq->where('slug', $categorySlug);
                })->orWhereHas('comboCategory', function ($cq) use ($categorySlug) {
                    $cq->where('slug', $categorySlug);
                });
            });
        }

        // Min & Max price filters
        if ($request->filled('min_price')) {
            $query->where('final_price', '>=', (float) $request->min_price);
        }
        if ($request->filled('max_price')) {
            $query->where('final_price', '<=', (float) $request->max_price);
        }

        // Size filter
        if ($request->filled('size')) {
            $sizeVal = $request->size;
            $query->where('is_out_of_stock', false)
                ->whereHas('sizes', function ($q) use ($sizeVal) {
                    $q->where('size', $sizeVal)->where('stock', '>', 0);
                });
        }

        // Stock status filter
        if ($request->filled('stock')) {
            if ($request->stock === 'in_stock') {
                $query->where('is_out_of_stock', false)
                    ->whereHas('sizes', function ($q) {
                        $q->where('stock', '>', 0);
                    });
            } elseif ($request->stock === 'out_of_stock') {
                $query->where(function ($q) {
                    $q->where('is_out_of_stock', true)
                      ->orWhereDoesntHave('sizes', function ($sq) {
                          $sq->where('stock', '>', 0);
                      });
                });
            }
        }

        // Sorting: Always show In-Stock products first, Sold Out products last
        $query->inStockFirst();

        $sort = $request->get('sort', 'newest');
        if ($sort === 'price_low') {
            $query->orderBy('final_price', 'asc');
        } elseif ($sort === 'price_high') {
            $query->orderBy('final_price', 'desc');
        } elseif ($sort === 'oldest') {
            $query->orderBy('id', 'asc');
        } else {
            $query->orderBy('sort_order', 'asc')->orderBy('id', 'desc');
        }

        $products = $query->paginate(12)->withQueryString();

        // AJAX Infinite Scroll Response
        if ($request->ajax() || $request->wantsJson()) {
            $html = view('frontend.partials.product_grid_items', [
                'products' => $products,
                'isAjax' => true
            ])->render();

            return response()->json([
                'success' => true,
                'html' => $html,
                'has_more' => $products->hasMorePages(),
                'next_page' => $products->currentPage() + 1,
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'total' => $products->total(),
                'count_text' => 'Showing ' . ($products->firstItem() ?? 0) . '–' . ($products->lastItem() ?? 0) . ' of ' . $products->total() . ' trendy pieces at Quara Wardrobe',
            ]);
        }

        $categories = Category::publicActive()->orderBy('sort_order', 'asc')->orderBy('id', 'desc')->get();
        $allSizes = ProductSize::select('size')->distinct()->pluck('size');

        // Dynamic SEO Metadata & Canonical URL Handling
        $currentCategory = null;
        if ($request->filled('category')) {
            $currentCategory = $categories->firstWhere('slug', $request->category);
        }

        if ($currentCategory) {
            $seoTitle = $currentCategory->name . ' - Buy Women\'s Western Wear Online | Quara Wardrobe';
            $seoDescription = 'Explore elegant and trendy ' . strtolower($currentCategory->name) . ' at Quara Wardrobe online shop. High fashion ladies wear with fast pan-India shipping.';
            $canonicalUrl = route('category.products', $currentCategory->slug);
        } else {
            $seoTitle = 'Shop All Ladies Fashion & Western Wear | Quara Wardrobe';
            $seoDescription = 'Browse the complete collection of stylish Korean tops, western dresses, and everyday ladies apparel at Quara Wardrobe online store.';
            $canonicalUrl = route('shop');
        }

        return view('frontend.shop', compact(
            'products',
            'categories',
            'allSizes',
            'currentCategory',
            'seoTitle',
            'seoDescription',
            'canonicalUrl'
        ));
    }

    public function categoryProducts(Request $request, string $slug)
    {
        $category = Category::publicActive()->where('slug', $slug)->firstOrFail();

        if ($category->is_combo_offer) {
            return $this->showComboBuilder($category, $request);
        }

        if (!$category->is_offer_category && $category->minimum_purchase_required) {
            return $this->showMinimumPurchaseBuilder($category, $request);
        }

        $request->merge(['category' => $slug]);
        return $this->index($request);
    }

    protected function showMinimumPurchaseBuilder(Category $category, Request $request)
    {
        $products = Product::active()->clientListable()
            ->where(function ($q) use ($category) {
                $q->where('category_id', $category->id)
                    ->orWhereHas('categories', fn ($cq) => $cq->where('categories.id', $category->id));
            })
            ->with(['images', 'sizes'])
            ->inStockFirst()
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get();

        $canonicalUrl = route('category.products', $category->slug);
        $seoTitle = $category->name . ' - Select Your Products | Quara Wardrobe';
        $seoDescription = 'Select at least ' . $category->minimum_purchase_count . ' products from ' . $category->name . '.';

        return view('frontend.minimum_purchase_builder', compact('category', 'products', 'canonicalUrl', 'seoTitle', 'seoDescription'));
    }

    protected function showComboBuilder(Category $category, Request $request)
    {
        $products = Product::active()->clientListable()
            ->where(function ($q) use ($category) {
                $q->where('combo_category_id', $category->id)
                  ->orWhere('category_id', $category->id)
                  ->orWhereHas('categories', function ($cq) use ($category) {
                      $cq->where('categories.id', $category->id);
                  });
            })
            ->with(['images', 'sizes'])
            ->inStockFirst()
            ->orderBy('combo_sort_order', 'asc')
            ->orderBy('id', 'desc')
            ->get();

        $unitComboPrice = null; // Show the combo unit price only after the minimum is reached in the cart.
        $seoTitle = '👑 ' . $category->name . ' - Offer Combo Package | Quara Wardrobe';
        $seoDescription = 'Choose ' . $category->min_count . '+ items for just ₹' . number_format($category->combo_price, 2) . ' in our ' . $category->name . ' offer combo. Select your sizes & enjoy fast pan-India shipping.';
        $canonicalUrl = route('category.products', $category->slug);

        return view('frontend.combo_builder', compact(
            'category',
            'products',
            'unitComboPrice',
            'seoTitle',
            'seoDescription',
            'canonicalUrl'
        ));
    }
}
