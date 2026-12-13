<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Services\ImageOptimizerService;
use App\Services\ProductCategoryAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CategoryController extends Controller
{
    public function merge()
    {
        $mergeMode = true;
        $availableCategories = Category::orderBy('name')->get(['id', 'name', 'is_offer_category', 'offer_type']);
        return view('admin.categories.create', compact('mergeMode', 'availableCategories'));
    }

    public function mergeReport()
    {
        $reports = DB::table('category_merge_reports')->orderByDesc('created_at')->paginate(20);
        return view('admin.categories.merge-report', compact('reports'));
    }

    public function moveProducts()
    {
        $moveMode = true;
        $availableCategories = Category::orderBy('name')->get(['id', 'name', 'status', 'is_offer_category']);
        return view('admin.categories.create', compact('moveMode', 'availableCategories'));
    }

    /** Live list of the products that the current filters would move. */
    public function moveProductsPreview(Request $request)
    {
        $products = $this->matchedMoveProducts($this->validateMoveFilters($request));

        return response()->json([
            'count' => $products->count(),
            'products' => $products->take(200)->map(fn (Product $product) => [
                'product_code' => $product->product_code,
                'name' => $product->name,
                'price' => (float) $product->final_price,
                'image' => $product->primary_image_url,
            ])->values(),
        ]);
    }

    public function moveProductsStore(Request $request, ProductCategoryAssignmentService $categoryAssignments)
    {
        $filters = $this->validateMoveFilters($request);
        $validated = $request->validate($this->newCategoryRules($request));

        $products = $this->matchedMoveProducts($filters);
        if ($products->isEmpty()) {
            throw ValidationException::withMessages(['source_category_ids' => 'No available product matches the selected categories and price range.']);
        }

        $moved = DB::transaction(function () use ($request, $validated, $filters, $products, $categoryAssignments) {
            $category = $this->createCategoryFromRequest($request, $validated);
            $isOffer = $category->is_offer_category || $category->is_combo_offer;
            $sourceIds = $filters['source_ids'];
            $offerIds = Category::where(fn ($q) => $q->where('is_offer_category', true)->orWhere('is_combo_offer', true))->pluck('id');
            $moved = 0;

            foreach ($products as $product) {
                // Leave the selected (old) categories, keep every other regular category.
                $keepIds = collect([$product->category_id])->merge($product->categories->pluck('id'))
                    ->filter()->map(fn ($id) => (int) $id)->unique()
                    ->reject(fn ($id) => $sourceIds->contains($id) || $offerIds->contains($id));
                $moved += (int) ($isOffer
                    ? $categoryAssignments->assign($product, [], (int) $category->id)
                    : $categoryAssignments->assign($product, $keepIds->push((int) $category->id)->values()->all()));
            }

            DB::table('category_merge_reports')->insert([
                'new_category_id' => $category->id, 'new_category_name' => $category->name,
                'old_categories' => json_encode(['Moved ' . $moved . ' product(s) from: ' . $filters['source_label']]),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $moved;
        });

        return redirect()->route('admin.categories.index')->with('success', "{$moved} product(s) moved to the new category.");
    }

    /** source_status: all|active|inactive; source_category_ids empty = every category of that status; price range optional. */
    private function validateMoveFilters(Request $request): array
    {
        $data = $request->validate([
            'source_status' => 'nullable|in:all,active,inactive',
            'source_category_ids' => 'nullable|array',
            'source_category_ids.*' => 'integer|exists:categories,id',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => ['nullable', 'numeric', 'min:0', $request->filled('min_price') ? 'gte:min_price' : 'nullable'],
        ]);

        $status = $data['source_status'] ?? 'all';
        $selected = collect($data['source_category_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $sources = Category::query()
            ->when($selected->isNotEmpty(), fn ($q) => $q->whereIn('id', $selected))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->get(['id', 'name']);

        return [
            'source_ids' => $sources->pluck('id'),
            'source_label' => $selected->isEmpty() ? ucfirst($status) . ' categories' : $sources->pluck('name')->implode(', '),
            'min_price' => $data['min_price'] ?? null,
            'max_price' => $data['max_price'] ?? null,
        ];
    }

    /** Active, available (not sold, not booked) products of the source categories within the price range. */
    private function matchedMoveProducts(array $filters)
    {
        $sourceIds = $filters['source_ids'];
        if ($sourceIds->isEmpty()) {
            return collect();
        }

        return Product::query()
            ->where('status', 'active')
            ->where(function ($q) use ($sourceIds) {
                $q->whereIn('category_id', $sourceIds)
                    ->orWhereIn('combo_category_id', $sourceIds)
                    ->orWhereHas('categories', fn ($cq) => $cq->whereIn('categories.id', $sourceIds));
            })
            ->when($filters['min_price'] !== null, fn ($q) => $q->where('final_price', '>=', $filters['min_price']))
            ->when($filters['max_price'] !== null, fn ($q) => $q->where('final_price', '<=', $filters['max_price']))
            ->with(['sizes', 'images', 'categories'])
            ->orderBy('product_code')
            ->get()
            ->filter(fn (Product $product) => $this->clientAvailability($product) === 'available')
            ->values();
    }

    /** Fields of the new category on the merge and move-products pages. */
    private function newCategoryRules(Request $request): array
    {
        $this->normalizeCollectionMode($request);
        $isOffer = $request->boolean('is_offer_category');
        $offerType = $request->input('offer_type');

        return [
            'name' => 'required|string|max:255|unique:categories,name',
            'background_image' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:12288',
            'text_color' => 'required|string|max:10',
            'status' => 'nullable|in:active,inactive',
            'is_offer_category' => 'nullable|boolean',
            'offer_type' => 'required_if:is_offer_category,1|nullable|in:combo,discount',
            'min_count' => [$isOffer && $offerType === 'combo' ? 'required' : 'nullable', 'integer', 'min:1'],
            'combo_price' => [$isOffer && $offerType === 'combo' ? 'required_without:unit_offer_price' : 'nullable', 'numeric', 'min:0'],
            'unit_offer_price' => [$isOffer && $offerType === 'combo' ? 'required_without:combo_price' : 'nullable', 'numeric', 'min:0'],
            'discount_value' => [$isOffer && $offerType === 'discount' ? 'required' : 'nullable', 'numeric', 'min:0'],
            'discount_type' => [$isOffer && $offerType === 'discount' ? 'required' : 'nullable', 'in:percentage,flat'],
            'delivery_charge_mode' => ['required_if:is_offer_category,1', 'nullable', 'in:free,custom,master'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0', 'required_if:delivery_charge_mode,custom'],
            'allow_pre_min_purchase' => 'nullable|boolean',
            'minimum_purchase_required' => 'nullable|boolean',
            'minimum_purchase_count' => [$request->boolean('minimum_purchase_required') && !$isOffer ? 'required' : 'nullable', 'integer', 'min:1'],
            'show_in_collection' => 'nullable|boolean',
            'collection_single_product' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    private function createCategoryFromRequest(Request $request, array $validated): Category
    {
        $isOffer = $request->boolean('is_offer_category');
        $offerType = $request->input('offer_type');
        $comboPrice = $isOffer && $offerType === 'combo'
            ? ($request->filled('unit_offer_price') ? round((float) $request->input('unit_offer_price') * (int) $request->input('min_count'), 2) : (float) $request->input('combo_price'))
            : null;
        $deliveryMode = $isOffer ? $request->input('delivery_charge_mode', 'free') : 'master';
        $category = Category::create([
            'name' => $validated['name'], 'slug' => Str::slug($validated['name']),
            'text_color' => $validated['text_color'], 'status' => $isOffer ? 'inactive' : ($request->input('status', 'active')),
            'is_offer_category' => $isOffer, 'offer_type' => $isOffer ? $offerType : 'combo',
            'is_combo_offer' => $isOffer && $offerType === 'combo',
            'min_count' => $isOffer && $offerType === 'combo' ? $request->input('min_count') : null,
            'combo_price' => $comboPrice,
            'discount_value' => $isOffer && $offerType === 'discount' ? $request->input('discount_value') : null,
            'discount_type' => $isOffer && $offerType === 'discount' ? $request->input('discount_type', 'percentage') : 'percentage',
            'delivery_charge_mode' => $deliveryMode,
            'delivery_charge' => $deliveryMode === 'custom' ? (float) $request->input('delivery_charge', 0) : 0,
            'allow_pre_min_purchase' => $isOffer && $offerType === 'combo' && $request->boolean('allow_pre_min_purchase'),
            'minimum_purchase_required' => !$isOffer && $request->boolean('minimum_purchase_required'),
            'minimum_purchase_count' => !$isOffer && $request->boolean('minimum_purchase_required') ? $request->input('minimum_purchase_count') : null,
            'show_in_collection' => $request->boolean('show_in_collection', true),
            'collection_single_product' => $request->boolean('collection_single_product'),
            'notes' => $validated['notes'] ?? null,
        ]);
        if ($request->hasFile('background_image')) {
            $path = ImageOptimizerService::optimizeAndStore($request->file('background_image'), 'categories', 'public');
            $category->update(['background_image' => 'storage/' . $path]);
        }

        return $category;
    }

    public function mergeStore(Request $request)
    {
        $isOffer = $request->boolean('is_offer_category');
        $offerType = $request->input('offer_type');
        $validated = $request->validate([
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['required', 'integer', 'distinct', 'exists:categories,id'],
        ] + $this->newCategoryRules($request));

        $sourceIds = collect($validated['category_ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $sources = Category::whereIn('id', $sourceIds)->get();
        if ($sources->count() !== $sourceIds->count()) {
            throw ValidationException::withMessages(['category_ids' => 'One or more selected categories are no longer available.']);
        }
        foreach ($sources as $source) {
            if ((bool) $source->is_offer_category !== $isOffer || ($isOffer && $source->offer_type !== $offerType)) {
                throw ValidationException::withMessages(['category_ids' => 'Merge categories with matching regular/offer type and offer rules.']);
            }
        }

        DB::transaction(function () use ($request, $validated, $sourceIds, $sources) {
            $category = $this->createCategoryFromRequest($request, $validated);
            $oldNames = $sources->pluck('name')->values()->all();
            $productIds = DB::table('products')->whereIn('category_id', $sourceIds)->orWhereIn('combo_category_id', $sourceIds)->pluck('id')
                ->merge(DB::table('category_product')->whereIn('category_id', $sourceIds)->pluck('product_id'))->unique();
            foreach ($productIds as $productId) {
                DB::table('category_product')->insertOrIgnore(['category_id' => $category->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('products')->whereIn('category_id', $sourceIds)->update(['category_id' => $category->id]);
            DB::table('products')->whereIn('combo_category_id', $sourceIds)->update(['combo_category_id' => $category->id]);
            DB::table('category_product')->whereIn('category_id', $sourceIds)->delete();
            Category::whereIn('id', $sourceIds)->update(['merged_into_category_id' => $category->id]);

            foreach ($productIds as $productId) {
                $productCategoryIds = DB::table('category_product')->where('product_id', $productId)->pluck('category_id')->push($category->id)->unique();
                $visible = $productCategoryIds->isEmpty() || !Category::whereIn('id', $productCategoryIds)->where('show_in_collection', false)->exists();
                DB::table('products')->where('id', $productId)->update(['collection_visible' => $visible]);
            }
            DB::table('category_merge_reports')->insert([
                'new_category_id' => $category->id, 'new_category_name' => $category->name,
                'old_categories' => json_encode($oldNames), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return redirect()->route('admin.categories.merge-report')->with('success', 'Categories merged successfully.');
    }

    public function index(Request $request)
    {
        $query = Category::withCount('products');

        if ($request->filled('search')) {
            $query->where('name', 'LIKE', '%' . $request->search . '%');
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $sort = $request->get('sort', 'newest');
        if ($sort === 'oldest') {
            $query->orderBy('id', 'asc');
        } elseif ($sort === 'name') {
            $query->orderBy('name', 'asc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $categories = $query->paginate(10)->withQueryString();

        if ($request->boolean('ajax')) {
            return response()->json([
                'html' => view('admin.categories.index', compact('categories'))->render(),
                'next_page_url' => $categories->nextPageUrl(),
                'has_more' => $categories->hasMorePages(),
            ]);
        }

        return view('admin.categories.index', compact('categories'));
    }

    public function create()
    {
        return view('admin.categories.create');
    }

    public function store(Request $request)
    {
        $this->normalizeCollectionMode($request);
        $isOfferCategory = $request->boolean('is_offer_category');
        $offerType = $request->input('offer_type');

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name',
            'background_image' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:12288',
            'text_color' => 'required|string|max:10',
            'status' => 'nullable|in:active,inactive',
            'is_offer_category' => 'nullable|boolean',
            'offer_type' => 'required_if:is_offer_category,1|nullable|in:combo,discount',
            'min_count' => [$isOfferCategory && $offerType === 'combo' ? 'required' : 'nullable', 'integer', 'min:1'],
            'combo_price' => [$isOfferCategory && $offerType === 'combo' ? 'required_without:unit_offer_price' : 'nullable', 'numeric', 'min:0'],
            'unit_offer_price' => [$isOfferCategory && $offerType === 'combo' ? 'required_without:combo_price' : 'nullable', 'numeric', 'min:0'],
            'discount_value' => [$isOfferCategory && $offerType === 'discount' ? 'required' : 'nullable', 'numeric', 'min:0'],
            'discount_type' => [$isOfferCategory && $offerType === 'discount' ? 'required' : 'nullable', 'in:percentage,flat'],
            'delivery_charge_mode' => ['required_if:is_offer_category,1', 'nullable', 'in:free,custom,master'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0', 'required_if:delivery_charge_mode,custom'],
            'allow_pre_min_purchase' => 'nullable|boolean',
            'pre_min_purchase_offer_price' => 'nullable|boolean',
            'minimum_purchase_required' => 'nullable|boolean',
            'minimum_purchase_count' => [$request->boolean('minimum_purchase_required') && !$isOfferCategory ? 'required' : 'nullable', 'integer', 'min:1'],
            'show_in_collection' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
            'show_combo_banner' => 'nullable|boolean',
            'collection_single_product' => 'nullable|boolean',
            'video' => 'nullable|file|mimetypes:video/mp4,video/webm,video/quicktime|max:40960',
            'remove_video' => 'nullable|boolean',
        ]);

        $validated['slug'] = Str::slug($validated['name']);
        if ($isOfferCategory && $offerType === 'combo' && (int) $request->input('min_count') > 0) {
            $validated['combo_price'] = $request->filled('unit_offer_price')
                ? round((float) $request->input('unit_offer_price') * (int) $request->input('min_count'), 2)
                : (float) $request->input('combo_price');
        }
        $validated['is_offer_category'] = $request->has('is_offer_category') ? (bool) $request->is_offer_category : false;
        $validated['show_in_collection'] = $request->boolean('show_in_collection', true);
        $validated['show_combo_banner'] = $request->boolean('show_combo_banner', true);
        $validated['collection_single_product'] = $request->boolean('collection_single_product');
        
        if ($validated['is_offer_category']) {
            $validated['offer_type'] = $request->get('offer_type', 'combo');
            $validated['is_combo_offer'] = ($validated['offer_type'] === 'combo');
            $validated['min_count'] = ($validated['offer_type'] === 'combo') ? ($request->min_count ?? null) : null;
            $validated['combo_price'] = ($validated['offer_type'] === 'combo') ? ($validated['combo_price'] ?? null) : null;
            unset($validated['unit_offer_price']);
            $validated['discount_value'] = ($validated['offer_type'] === 'discount') ? ($request->discount_value ?? null) : null;
            $validated['discount_type'] = ($validated['offer_type'] === 'discount') ? ($request->discount_type ?? 'percentage') : 'percentage';
            // Offer categories have status managed via Offer Sale Manager
            $validated['status'] = 'inactive';
        } else {
            $validated['offer_type'] = 'combo';
            $validated['is_combo_offer'] = false;
            $validated['min_count'] = null;
            $validated['combo_price'] = null;
            $validated['discount_value'] = null;
            $validated['status'] = $request->status ?? 'active';
            $validated['delivery_charge_mode'] = 'master';
        }

        $validated['delivery_charge_mode'] = $isOfferCategory ? $request->input('delivery_charge_mode', 'free') : 'master';
        $validated['delivery_charge'] = $validated['delivery_charge_mode'] === 'custom' ? (float) $request->input('delivery_charge', 0) : 0.00;
        $validated['allow_pre_min_purchase'] = $isOfferCategory && $offerType === 'combo' && $request->boolean('allow_pre_min_purchase');
        $validated['pre_min_purchase_offer_price'] = false;
        $validated['minimum_purchase_required'] = !$isOfferCategory && $request->boolean('minimum_purchase_required');
        $validated['minimum_purchase_count'] = $validated['minimum_purchase_required'] ? (int) $request->input('minimum_purchase_count') : null;

        if ($request->hasFile('background_image')) {
            $path = ImageOptimizerService::optimizeAndStore($request->file('background_image'), 'categories', 'public');
            $validated['background_image'] = 'storage/' . $path;
        }

        unset($validated['video'], $validated['remove_video']);
        if ($request->hasFile('video')) {
            $validated['video_path'] = $request->file('video')->store('category-videos', 'local');
        }

        Category::create($validated);

        return redirect()->route('admin.categories.index')->with('success', 'Category created successfully!');
    }

    public function show(Category $category)
    {
        return redirect()->route('admin.categories.edit', $category);
    }

    public function products(Request $request, Category $category)
    {
        $validated = $request->validate([
            'filter' => ['nullable', Rule::in(['all', 'not_sold_out', 'available'])],
            'side' => ['nullable', Rule::in(['inside', 'outside'])],
            'search' => ['nullable', 'string', 'max:100'],
            'search_side' => ['nullable', Rule::in(['inside', 'outside'])],
            'side_search' => ['nullable', 'string', 'max:100'],
        ]);

        $filter = $validated['filter'] ?? 'available';
        $side = $validated['side'] ?? null;
        $isAjax = $request->boolean('ajax');
        $baseQuery = Product::query()->where('products.status', 'active')
            ->with(['sizes', 'category', 'categories']);

        $insideQuery = (clone $baseQuery)->where(function ($query) use ($category) {
            $query->where('products.category_id', $category->id)
                ->orWhereHas('categories', fn ($categories) => $categories->where('categories.id', $category->id));
        });

        $outsideQuery = (clone $baseQuery)->where(function ($query) use ($category) {
            $query->whereNull('products.category_id')->orWhere('products.category_id', '!=', $category->id);
        })->whereDoesntHave('categories', fn ($categories) => $categories->where('categories.id', $category->id));

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $insideQuery->where('products.name', 'like', '%' . $search . '%');
            $outsideQuery->where('products.name', 'like', '%' . $search . '%');
        }
        if (!empty($validated['side_search'])) {
            $searchQuery = $validated['search_side'] === 'inside' ? $insideQuery : $outsideQuery;
            $searchQuery->where('products.name', 'like', '%' . $validated['side_search'] . '%');
        }

        foreach ([$insideQuery, $outsideQuery] as $query) {
            if ($filter === 'not_sold_out') {
                $query->where('products.is_out_of_stock', false)
                    ->whereHas('sizes', fn ($sizes) => $sizes->whereRaw('product_sizes.stock > COALESCE(product_sizes.reserved_stock, 0)'));
            } elseif ($filter === 'available') {
                $query->where('products.is_out_of_stock', false)
                    ->whereHas('sizes', fn ($sizes) => $sizes->whereRaw('product_sizes.stock > COALESCE(product_sizes.reserved_stock, 0)'))
                    ->whereDoesntHave('sizes', fn ($sizes) => $sizes->where('product_sizes.reserved_stock', '>', 0));
            }
        }

        $insideProducts = $insideQuery->orderBy('products.name')->paginate(20, ['products.*'], 'inside_page')->withQueryString();
        $outsideProducts = $outsideQuery->orderBy('products.name')->paginate(20, ['products.*'], 'outside_page')->withQueryString();

        if ($isAjax) {
            $products = $side === 'inside' ? $insideProducts : $outsideProducts;
            return response()->json([
                'html' => view('admin.categories.partials.product_items', [
                    'products' => $products,
                    'category' => $category,
                    'side' => $side,
                ])->render(),
                'next_page_url' => $products->nextPageUrl(),
                'has_more' => $products->hasMorePages(),
                'total' => $products->total(),
            ]);
        }

        if ($side === 'inside') {
            $outsideProducts = collect();
        } elseif ($side === 'outside') {
            $insideProducts = collect();
        }

        return view('admin.categories.products', compact('category', 'insideProducts', 'outsideProducts', 'filter', 'side'));
    }

    public function attachProduct(Request $request, Category $category, Product $product, ProductCategoryAssignmentService $categoryAssignments)
    {
        abort_unless($product->status === 'active', 422, 'Only active products can be assigned to a category.');
        $categoryAssignments->assign($product, $category->is_offer_category || $category->is_combo_offer ? [] : [$category->id], $category->is_offer_category || $category->is_combo_offer ? (int) $category->id : null);

        return response()->json(['success' => true, 'message' => 'Product added to category.']);
    }

    public function detachProduct(Request $request, Category $category, Product $product, ProductCategoryAssignmentService $categoryAssignments)
    {
        DB::transaction(function () use ($category, $product, $categoryAssignments) {
            if ((int) $product->combo_category_id === (int) $category->id) {
                $categoryAssignments->assign($product, []);
            }
            $category->products()->detach($product->id);
            if ((int) $product->category_id === (int) $category->id) {
                $nextCategoryId = DB::table('category_product')->where('product_id', $product->id)->value('category_id');
                $product->category_id = $nextCategoryId;
                $product->save();
            }
            $this->syncProductCollectionVisibility($product->fresh());
        });

        return response()->json(['success' => true, 'message' => 'Product removed from category.']);
    }

    private function syncProductCollectionVisibility(Product $product): void
    {
        $categoryIds = collect([$product->category_id])
            ->merge($product->categories()->pluck('categories.id'))
            ->filter()
            ->unique();
        $visible = $categoryIds->isEmpty()
            || !Category::whereIn('id', $categoryIds)->where('show_in_collection', false)->exists();
        $product->update(['collection_visible' => $visible]);
    }

    public function edit(Category $category)
    {
        return view('admin.categories.edit', compact('category'));
    }

    public function update(Request $request, Category $category)
    {
        $this->normalizeCollectionMode($request);
        $isOfferCategory = $request->boolean('is_offer_category');
        $offerType = $request->input('offer_type');

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name,' . $category->id,
            'background_image' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:12288',
            'text_color' => 'required|string|max:10',
            'status' => 'nullable|in:active,inactive',
            'is_offer_category' => 'nullable|boolean',
            'offer_type' => 'required_if:is_offer_category,1|nullable|in:combo,discount',
            'min_count' => [$isOfferCategory && $offerType === 'combo' ? 'required' : 'nullable', 'integer', 'min:1'],
            'combo_price' => [$isOfferCategory && $offerType === 'combo' ? 'required_without:unit_offer_price' : 'nullable', 'numeric', 'min:0'],
            'unit_offer_price' => [$isOfferCategory && $offerType === 'combo' ? 'required_without:combo_price' : 'nullable', 'numeric', 'min:0'],
            'discount_value' => [$isOfferCategory && $offerType === 'discount' ? 'required' : 'nullable', 'numeric', 'min:0'],
            'discount_type' => [$isOfferCategory && $offerType === 'discount' ? 'required' : 'nullable', 'in:percentage,flat'],
            'delivery_charge_mode' => ['required_if:is_offer_category,1', 'nullable', 'in:free,custom,master'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0', 'required_if:delivery_charge_mode,custom'],
            'allow_pre_min_purchase' => 'nullable|boolean',
            'pre_min_purchase_offer_price' => 'nullable|boolean',
            'minimum_purchase_required' => 'nullable|boolean',
            'minimum_purchase_count' => [$request->boolean('minimum_purchase_required') && !$isOfferCategory ? 'required' : 'nullable', 'integer', 'min:1'],
            'show_in_collection' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
            'show_combo_banner' => 'nullable|boolean',
            'collection_single_product' => 'nullable|boolean',
            'video' => 'nullable|file|mimetypes:video/mp4,video/webm,video/quicktime|max:40960',
            'remove_video' => 'nullable|boolean',
        ]);

        $validated['slug'] = Str::slug($validated['name']);
        if ($isOfferCategory && $offerType === 'combo' && (int) $request->input('min_count') > 0) {
            $validated['combo_price'] = $request->filled('unit_offer_price')
                ? round((float) $request->input('unit_offer_price') * (int) $request->input('min_count'), 2)
                : (float) $request->input('combo_price');
        }
        $validated['is_offer_category'] = $request->has('is_offer_category') ? (bool) $request->is_offer_category : false;
        $validated['show_in_collection'] = $request->has('show_in_collection')
            ? $request->boolean('show_in_collection')
            : (bool) $category->show_in_collection;
        $validated['show_combo_banner'] = $request->has('show_combo_banner')
            ? $request->boolean('show_combo_banner')
            : (bool) ($category->show_combo_banner ?? true);

        if ($validated['is_offer_category']) {
            $validated['offer_type'] = $request->get('offer_type', 'combo');
            $validated['is_combo_offer'] = ($validated['offer_type'] === 'combo');
            $validated['min_count'] = ($validated['offer_type'] === 'combo') ? ($request->min_count ?? null) : null;
            $validated['combo_price'] = ($validated['offer_type'] === 'combo') ? ($validated['combo_price'] ?? null) : null;
            unset($validated['unit_offer_price']);
            $validated['discount_value'] = ($validated['offer_type'] === 'discount') ? ($request->discount_value ?? null) : null;
            $validated['discount_type'] = ($validated['offer_type'] === 'discount') ? ($request->discount_type ?? 'percentage') : 'percentage';
        } else {
            $validated['offer_type'] = 'combo';
            $validated['is_combo_offer'] = false;
            $validated['min_count'] = null;
            $validated['combo_price'] = null;
            $validated['discount_value'] = null;
            $validated['is_active_offer'] = false;
            $validated['delivery_charge_mode'] = 'master';
            if ($request->filled('status')) {
                $validated['status'] = $request->status;
            }
        }

        $validated['delivery_charge_mode'] = $isOfferCategory ? $request->input('delivery_charge_mode', 'free') : 'master';
        $validated['delivery_charge'] = $validated['delivery_charge_mode'] === 'custom' ? (float) $request->input('delivery_charge', 0) : 0.00;
        $validated['allow_pre_min_purchase'] = $isOfferCategory && $offerType === 'combo' && $request->boolean('allow_pre_min_purchase');
        $validated['pre_min_purchase_offer_price'] = false;
        $validated['minimum_purchase_required'] = !$isOfferCategory && $request->boolean('minimum_purchase_required');
        $validated['minimum_purchase_count'] = $validated['minimum_purchase_required'] ? (int) $request->input('minimum_purchase_count') : null;

        if ($request->hasFile('background_image')) {
            if ($category->background_image && str_contains($category->background_image, 'storage/')) {
                $oldPath = str_replace('storage/', '', $category->background_image);
                Storage::disk('public')->delete($oldPath);
            }
            $path = ImageOptimizerService::optimizeAndStore($request->file('background_image'), 'categories', 'public');
            $validated['background_image'] = 'storage/' . $path;
        }

        unset($validated['video'], $validated['remove_video']);
        if ($request->hasFile('video') || $request->boolean('remove_video')) {
            $category->deleteVideoFile();
            $validated['video_path'] = $request->hasFile('video')
                ? $request->file('video')->store('category-videos', 'local')
                : null;
        }

        $deactivatingCategory = $category->status === 'active'
            && ($validated['status'] ?? $category->status) === 'inactive';
        $activatingCategory = $category->status === 'inactive'
            && ($validated['status'] ?? $category->status) === 'active';
        $clientMode = $this->clientVisibilityMode($request);

        DB::transaction(function () use ($category, $validated, $deactivatingCategory, $activatingCategory, $clientMode) {
            $category->update($validated);
            if ($deactivatingCategory) {
                $this->applyClientVisibility($category, $clientMode);
                $this->detachProductsFromCategory($category);
            } elseif ($activatingCategory) {
                $this->unhideProductsOfCategory($category);
            }
        });

        return redirect()->route('admin.categories.index')->with('success', 'Category updated successfully!');
    }

    public function toggleStatus(Request $request, Category $category)
    {
        if ($category->is_offer_category || $category->is_combo_offer) {
            // Same as Offer Sale Manager's toggle: offer products stay assigned, only the offer goes on/off.
            // Products are not detached, so the offer comes back with the same products when switched on again.
            $enable = ! $category->is_active_offer;
            $clientMode = $this->clientVisibilityMode($request);
            DB::transaction(function () use ($category, $enable, $clientMode) {
                if ($enable) {
                    Setting::set('offer_store_enabled', '1', 'offers');
                    $this->unhideProductsOfCategory($category);
                } else {
                    $this->applyClientVisibility($category, $clientMode);
                }
                $category->update(['is_active_offer' => $enable, 'status' => $enable ? 'active' : 'inactive']);
            });

            return response()->json([
                'success' => true,
                'status' => $category->status,
                'client_visibility_label' => $category->fresh()->inactiveClientVisibilityLabel(),
                'message' => "Offer Category '{$category->name}' is now " . ($enable ? 'ACTIVE.' : 'INACTIVE.'),
            ]);
        }

        $newStatus = ($category->status === 'active') ? 'inactive' : 'active';
        $clientMode = $this->clientVisibilityMode($request);
        DB::transaction(function () use ($category, $newStatus, $clientMode) {
            $category->status = $newStatus;
            $category->save();

            if ($newStatus === 'inactive') {
                $this->applyClientVisibility($category, $clientMode);
                $this->detachProductsFromCategory($category);
            } else {
                $this->unhideProductsOfCategory($category);
            }
        });

        return response()->json([
            'success' => true,
            'status' => $category->status,
            'client_visibility_label' => $category->fresh()->inactiveClientVisibilityLabel(),
            'message' => 'Category status updated successfully to ' . ucfirst($category->status)
        ]);
    }

    public function destroy(Category $category)
    {
        if ($category->products()->count() > 0) {
            return back()->with('error', 'Cannot delete category that contains existing products.');
        }

        if ($category->background_image && str_contains($category->background_image, 'storage/')) {
            $oldPath = str_replace('storage/', '', $category->background_image);
            Storage::disk('public')->delete($oldPath);
        }

        $category->deleteVideoFile();

        $category->delete();

        return redirect()->route('admin.categories.index')->with('success', 'Category deleted successfully!');
    }

    /**
     * Products in a category, with their client-side availability, shown before deactivating it
     * so the admin can choose what customers keep seeing.
     */
    public function deactivationPreview(Category $category)
    {
        $products = Product::whereIn('id', $this->categoryProductIds($category))
            ->with(['images', 'sizes'])
            ->orderBy('product_code')
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'name' => $product->name,
                'image' => $product->primary_image_url,
                'status' => $product->status,
                'availability' => $this->clientAvailability($product),
            ])
            ->values();

        return response()->json([
            'category' => $category->name,
            'products' => $products,
            'counts' => [
                'total' => $products->count(),
                'available' => $products->where('availability', 'available')->count(),
            ],
        ]);
    }

    private const CLIENT_MODES = ['hide_all', 'available_only', 'show_all'];

    /** What customers see of a deactivated category's products. Default keeps the old behaviour: show all. */
    private function clientVisibilityMode(Request $request): string
    {
        $mode = (string) $request->input('client_visibility', 'show_all');

        return in_array($mode, self::CLIENT_MODES, true) ? $mode : 'show_all';
    }

    /** available | sold | booked | inactive: same rules as the shop's SOLD OUT badge and the Product Master stock filter. */
    private function clientAvailability(Product $product): string
    {
        if ($product->status !== 'active') {
            return 'inactive';
        }
        $bookedByCustomer = trim((string) $product->booked_by) !== '' || $product->booking_type === 'business_whatsapp';
        if ($bookedByCustomer) {
            return 'booked';
        }

        return $product->available_total_stock > 0 ? 'available' : 'sold';
    }

    private function applyClientVisibility(Category $category, string $mode): void
    {
        $category->forceFill(['inactive_client_visibility' => $mode])->saveQuietly();
        if ($mode === 'show_all') {
            return;
        }

        $productIds = $this->categoryProductIds($category);
        if ($mode === 'available_only') {
            $productIds = Product::whereIn('id', $productIds)->with('sizes')->get()
                ->reject(fn (Product $product) => $this->clientAvailability($product) === 'available')
                ->pluck('id');
        }

        Product::whereIn('id', $productIds)->whereNull('hidden_by_category_id')
            ->update(['hidden_by_category_id' => $category->id]);
    }

    private function unhideProductsOfCategory(Category $category): void
    {
        $category->forceFill(['inactive_client_visibility' => null])->saveQuietly();
        Product::where('hidden_by_category_id', $category->id)->update(['hidden_by_category_id' => null]);
    }

    private function categoryProductIds(Category $category)
    {
        $productIds = Product::where('category_id', $category->id)
            ->orWhereHas('categories', fn ($query) => $query->where('categories.id', $category->id))
            ->pluck('id');

        if (Schema::hasColumn('products', 'combo_category_id')) {
            $productIds = $productIds->merge(
                Product::where('combo_category_id', $category->id)->pluck('id')
            );
        }

        return $productIds->unique()->values();
    }

    private function detachProductsFromCategory(Category $category): void
    {
        $affectedProductIds = $this->categoryProductIds($category);

        Product::where('category_id', $category->id)->update(['category_id' => null]);

        if (Schema::hasColumn('products', 'combo_category_id')) {
            Product::where('combo_category_id', $category->id)->update(['combo_category_id' => null]);
        }

        DB::table('category_product')->where('category_id', $category->id)->delete();

        foreach ($affectedProductIds as $productId) {
            $remainingCategoryIds = Product::whereKey($productId)->whereNotNull('category_id')->pluck('category_id');
            $remainingCategoryIds = $remainingCategoryIds->merge(
                DB::table('category_product')->where('product_id', $productId)->pluck('category_id')
            );

            if (Schema::hasColumn('products', 'combo_category_id')) {
                $comboCategoryId = Product::whereKey($productId)->value('combo_category_id');
                if ($comboCategoryId) {
                    $remainingCategoryIds->push($comboCategoryId);
                }
            }

            $isCollectionVisible = $remainingCategoryIds->isEmpty()
                ? (bool) $category->show_in_collection
                : ! Category::whereIn('id', $remainingCategoryIds->unique())
                    ->where('show_in_collection', false)
                    ->exists();

            Product::whereKey($productId)->update(['collection_visible' => $isCollectionVisible]);
        }
    }

    /**
     * "Display location" select sends 1 (all products), 0 (only inside category)
     * or "single" (one product in collection, rest shown as variants).
     */
    private function normalizeCollectionMode(Request $request): void
    {
        if (! $request->has('show_in_collection')) {
            return;
        }

        $single = $request->input('show_in_collection') === 'single';
        $request->merge([
            'show_in_collection' => $single ? '1' : $request->input('show_in_collection'),
            'collection_single_product' => $single ? '1' : '0',
        ]);
    }
}
