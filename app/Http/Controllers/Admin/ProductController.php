<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\GeminiApiKey;
use App\Models\Product;
use App\Models\ProductBooking;
use App\Models\ProductImage;
use App\Models\ProductSize;
use App\Models\Setting;
use App\Models\SizeMaster;
use App\Services\ImageOptimizerService;
use App\Services\ProductCategoryAssignmentService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

class ProductController extends Controller
{
    protected StockService $stockService;

    public function __construct(StockService $stockService)
    {
        $this->stockService = $stockService;
    }

    public function sizeGuide()
    {
        $siteName = Setting::get('site_name', config('app.name', 'Quara'));
        $logoUrl = Setting::logoUrl();
        return view('admin.products.size_guide', compact('siteName', 'logoUrl'));
    }

    public function index(Request $request)
    {
        $query = Product::with(['category', 'categories', 'sizes', 'images', 'bookings' => fn ($q) => $q->whereIn('status', ['active', 'partially_sold'])]);

        if ($request->filled('search')) {
            $search = '%' . trim((string) $request->search) . '%';
            $query->where(fn ($q) => $q->where('name', 'LIKE', $search)
                ->orWhere('product_code', 'LIKE', $search));
        }

        // Category, status and stock filters accept multiple values (OR within each filter).
        $multi = fn (string $key) => collect((array) $request->input($key, []))
            ->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '')->unique()->values()->all();
        $categoryIds = $multi('category_id');
        $statuses = array_values(array_intersect($multi('status'), ['active', 'inactive']));
        $stockStatuses = array_values(array_intersect($multi('stock_status'), ['in_stock', 'out_of_stock', 'reserved', 'return_to_stock', 'do_not_restock']));

        if ($categoryIds) {
            $query->where(function ($q) use ($categoryIds) {
                $q->whereIn('category_id', $categoryIds)
                  ->orWhereHas('categories', fn ($cq) => $cq->whereIn('categories.id', $categoryIds));
            });
        }

        if ($statuses) {
            $query->whereIn('status', $statuses);
        }

        // Same rule as ProductSize::availableStockForOrder(): stock minus reserved units and open size bookings.
        $sizeHasAvailableStock = function ($q) {
            $q->whereRaw("product_sizes.stock - COALESCE(product_sizes.reserved_stock, 0) - (
                SELECT COALESCE(SUM(pb.quantity - pb.sold_quantity), 0) FROM product_bookings pb
                WHERE pb.product_size_id = product_sizes.id AND pb.status IN ('active', 'partially_sold')
            ) > 0");
        };
        $hasOpenSizeBooking = function ($q) {
            $q->whereIn('status', ['active', 'partially_sold'])->whereColumn('quantity', '>', 'sold_quantity');
        };

        if ($stockStatuses) $query->where(function ($any) use ($stockStatuses, $sizeHasAvailableStock, $hasOpenSizeBooking) {
          foreach ($stockStatuses as $stockStatus) $any->orWhere(function ($query) use ($stockStatus, $sizeHasAvailableStock, $hasOpenSizeBooking) {
            if ($stockStatus === 'in_stock') {
                $query->where('is_out_of_stock', false)
                    ->whereHas('sizes', $sizeHasAvailableStock);
            } elseif ($stockStatus === 'out_of_stock') {
                $query->where(function ($q) use ($sizeHasAvailableStock, $hasOpenSizeBooking) {
                    $q->where(function ($soldOut) use ($sizeHasAvailableStock) {
                        $soldOut->where('is_out_of_stock', true)
                            ->orWhereDoesntHave('sizes', $sizeHasAvailableStock);
                    })->where(function ($notBooked) {
                        $notBooked->whereNull('booked_by')
                            ->orWhereRaw("TRIM(booked_by) = ''");
                    })->where(function ($notBusinessBooking) {
                        $notBusinessBooking->whereNull('booking_type')
                            ->orWhere('booking_type', '<>', 'business_whatsapp');
                    })->whereDoesntHave('bookings', $hasOpenSizeBooking);
                });
            } elseif ($stockStatus === 'reserved') {
                $query->where(function ($reserved) use ($hasOpenSizeBooking) {
                    $reserved->where('is_out_of_stock', true)->where(function ($booked) {
                        $booked->where(function ($byCustomer) {
                            $byCustomer->whereNotNull('booked_by')->whereRaw("TRIM(booked_by) <> ''");
                        })->orWhere('booking_type', 'business_whatsapp');
                    })->orWhereHas('bookings', $hasOpenSizeBooking);
                });
            } else {
                $query->whereHas('orderItems', function ($itemQuery) use ($stockStatus) {
                    $itemQuery->where('item_status', 'returned')
                        ->where('inventory_condition', $stockStatus);
                });
            }
          });
        });

        $sort = $request->get('sort', 'newest');
        if ($sort === 'oldest') {
            $query->orderBy('id', 'asc');
        } elseif ($sort === 'price_low') {
            $query->orderBy('final_price', 'asc');
        } elseif ($sort === 'price_high') {
            $query->orderBy('final_price', 'desc');
        } elseif ($sort === 'code_asc') {
            $query->orderByRaw("CASE WHEN product_code IS NULL OR TRIM(product_code) = '' THEN 1 ELSE 0 END")
                ->orderByRaw("CASE WHEN product_code REGEXP '^PR[0-9]+$' THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN product_code REGEXP '^PR[0-9]+$' THEN CAST(SUBSTRING(product_code, 3) AS UNSIGNED) END ASC")
                ->orderBy('product_code', 'asc')->orderBy('id', 'desc');
        } elseif ($sort === 'code_desc') {
            $query->orderByRaw("CASE WHEN product_code IS NULL OR TRIM(product_code) = '' THEN 1 ELSE 0 END")
                ->orderByRaw("CASE WHEN product_code REGEXP '^PR[0-9]+$' THEN 0 ELSE 1 END")
                ->orderByRaw("CASE WHEN product_code REGEXP '^PR[0-9]+$' THEN CAST(SUBSTRING(product_code, 3) AS UNSIGNED) END DESC")
                ->orderBy('product_code', 'desc')->orderBy('id', 'desc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $products = $query->paginate(15)->withQueryString();
        $categories = Category::where('status', 'active')->orderBy('name', 'asc')->get();

        if ($request->ajax() || $request->wantsJson()) {
            $desktopHtml = view('admin.products.partials.desktop_rows', compact('products'))->render();
            $mobileHtml = view('admin.products.partials.mobile_cards', compact('products'))->render();

            return response()->json([
                'desktop_html' => $desktopHtml,
                'mobile_html' => $mobileHtml,
                'next_page_url' => $products->nextPageUrl(),
                'has_more' => $products->hasMorePages(),
                'total' => $products->total(),
            ]);
        }

        return view('admin.products.index', compact('products', 'categories'));
    }

    /**
     * One row per booking: a whole-product booking, or each size booking on its own
     * (two customers booking size L of the same product are two rows).
     */
    public function bookedProducts(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $like = '%'.$search.'%';

        $productBookings = Product::with(['category', 'sizes', 'images'])
            ->where('is_out_of_stock', true)
            ->where(function ($booked) {
                $booked->where(function ($legacyOrCustomer) {
                    $legacyOrCustomer->whereNotNull('booked_by')->whereRaw("TRIM(booked_by) <> ''");
                })->orWhere('booking_type', 'business_whatsapp');
            })
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', $like)->orWhere('product_code', 'like', $like)
                ->orWhere('booked_by', 'like', $like)->orWhere('booking_type', 'like', $like)))
            ->get()
            ->map(fn (Product $product) => (object) [
                'type' => 'product', 'id' => $product->id, 'product' => $product, 'size' => null,
                'quantity' => null, 'booked_by' => $product->booked_by, 'booking_type' => $product->booking_type,
                'booking_date' => $product->booking_date, 'sort_at' => $product->updated_at,
            ]);

        $sizeBookings = ProductBooking::with(['product.category', 'product.sizes', 'product.images', 'productSize'])
            ->whereIn('status', ['active', 'partially_sold'])
            ->whereHas('product')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('booked_by', 'like', $like)->orWhere('booking_type', 'like', $like)
                ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)->orWhere('product_code', 'like', $like))))
            ->get()
            ->map(fn (ProductBooking $booking) => (object) [
                'type' => 'size', 'id' => $booking->id, 'product' => $booking->product, 'size' => $booking->productSize,
                'quantity' => $booking->remaining_quantity, 'booked_by' => $booking->booked_by, 'booking_type' => $booking->booking_type,
                'booking_date' => $booking->booking_date, 'sort_at' => $booking->created_at,
            ]);

        $rows = $productBookings->concat($sizeBookings)->sortBy([['sort_at', 'desc'], ['id', 'desc']])->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $bookings = new LengthAwarePaginator($rows->forPage($page, 20)->values(), $rows->count(), 20, $page, [
            'path' => $request->url(), 'query' => $request->query(),
        ]);

        return view('admin.products.booked', compact('bookings', 'search'));
    }

    public function bulkUnbook(Request $request)
    {
        $validated = $request->validate([
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'integer|distinct|exists:products,id',
            'booking_ids' => 'nullable|array',
            'booking_ids.*' => 'integer|distinct',
        ]);
        if (empty($validated['product_ids']) && empty($validated['booking_ids'])) {
            return back()->withErrors(['product_ids' => 'Select at least one booking to unbook.']);
        }

        $count = Product::whereIn('id', $validated['product_ids'] ?? [])
            ->where('is_out_of_stock', true)
            ->where(function ($booked) {
                $booked->where(function ($legacyOrCustomer) {
                    $legacyOrCustomer->whereNotNull('booked_by')->whereRaw("TRIM(booked_by) <> ''");
                })->orWhereNotNull('booking_type');
            })
            ->update([
                'is_out_of_stock' => false,
                'booked_by' => null,
                'booking_type' => null,
                'booking_date' => null,
                'updated_at' => now(),
            ]);

        // Same rule as releasing one size booking: drop it, or keep partly sold ones as released for order history.
        ProductBooking::whereIn('id', $validated['booking_ids'] ?? [])->whereIn('status', ['active', 'partially_sold'])->get()
            ->each(function (ProductBooking $booking) use (&$count) {
                (int) $booking->sold_quantity === 0 ? $booking->delete() : $booking->update(['status' => 'released']);
                $count++;
            });

        return redirect()->route('admin.products.booked', $request->only('search', 'page'))
            ->with('success', "{$count} booking(s) unbooked successfully.");
    }

    public function toggleOutOfStock(Request $request, Product $product)
    {
        if ($request->has('is_out_of_stock')) {
            $isOutOfStock = $request->boolean('is_out_of_stock');
        } else {
            $isOutOfStock = !$product->is_out_of_stock;
        }

        $bookedBy = trim($request->input('booked_by', ''));
        $validated = $request->validate([
            'booked_by' => 'nullable|string|max:255',
            'booking_type' => 'nullable|in:business_whatsapp,whatsapp_customer,instagram_customer',
            'booking_date' => 'nullable|date_format:Y-m-d',
        ]);

        if ($isOutOfStock && $request->input('booking_type') !== 'business_whatsapp' && empty($bookedBy)) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booked By is mandatory when marking a product as Booked.'
                ], 422);
            }
            return back()->withErrors(['booked_by' => 'Booked By is mandatory when marking a product as Booked.'])->withInput();
        }

        $product->is_out_of_stock = $isOutOfStock;
        $product->booked_by = $isOutOfStock ? $bookedBy : null;
        $product->booking_type = $isOutOfStock ? ($validated['booking_type'] ?? null) : null;
        $product->booking_date = $isOutOfStock ? ($validated['booking_date'] ?? now()->toDateString()) : null;
        $product->save();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'is_out_of_stock' => $product->is_out_of_stock,
                'booked_by' => $product->booked_by,
                'booking_type' => $product->booking_type,
                'booking_date' => $product->booking_date?->format('Y-m-d'),
                'message' => $product->is_out_of_stock ? "Product marked as Booked." : "Product restored to normal stock behavior.",
            ]);
        }

        $statusMsg = $product->is_out_of_stock ? "Product marked as Booked." : "Product restored to normal stock behavior.";
        return back()->with('success', $statusMsg);
    }

    public function toggleStatus(Product $product)
    {
        $product->status = $product->status === 'active' ? 'inactive' : 'active';
        $product->save();

        return response()->json([
            'success' => true,
            'status' => $product->status,
            'message' => 'Product status updated to ' . ucfirst($product->status) . '.',
        ]);
    }

    public function create(Request $request)
    {
        $categories = Category::where('status', 'active')->orderBy('name', 'asc')->get();
        $comboCategories = Category::where('status', 'active')
            ->where(function ($q) {
                $q->where('is_offer_category', true)->orWhere('is_combo_offer', true);
            })
            ->orderBy('name', 'asc')
            ->get();
        $sizeMasters = \App\Models\SizeMaster::with('rows')->orderBy('sort_order', 'asc')->get();
        $retainedCategoryIds = (array) $request->input('category_ids', []);
        $geminiApiKeys = GeminiApiKey::query()->orderByDesc('is_active')->orderByDesc('id')->get();
        $nextProductCode = Product::nextProductCode();
        return view('admin.products.create', compact('categories', 'comboCategories', 'sizeMasters', 'retainedCategoryIds', 'geminiApiKeys', 'nextProductCode'));
    }

    /** Trim + uppercase the code ("pr 12" -> "PR12"); blank becomes null. */
    private function normalizeProductCode(Request $request): void
    {
        $code = strtoupper(preg_replace('/\s+/', '', (string) $request->input('product_code', '')));
        $request->merge(['product_code' => $code !== '' ? $code : null]);
    }

    /** Next PR code for the regenerate (magic) button. */
    public function nextCode()
    {
        return response()->json(['code' => Product::nextProductCode()]);
    }

    public function store(Request $request, ProductCategoryAssignmentService $categoryAssignments)
    {
        $this->normalizeProductCode($request);
        $validated = $request->validate([
            'action' => 'nullable|string|in:save_and_add_another,save_and_close',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'category_id' => 'nullable|exists:categories,id',
            'measurement_type' => 'nullable|in:up,down',
            'combo_category_id' => 'nullable|exists:categories,id',
            'product_code' => 'nullable|string|max:50|unique:products,product_code',
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0.01',
            'discount_type' => 'nullable|in:none,fixed,percentage,flat',
            'discount_value' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'status' => 'required|in:active,inactive',
            'display_size_chart' => 'nullable|boolean',
            'size_master_id' => 'nullable|exists:size_masters,id',
            'delivery_charge_type' => 'nullable|in:include,exclude',
            'weight_kg' => 'nullable|numeric|min:0.01',
            'main_image' => 'required|image|mimes:jpeg,jpg,png,webp|max:12288',
            'sub_images.*' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:12288',
            'sizes' => 'required|array',
            'sizes.*' => 'nullable|string|max:50',
            'stocks' => 'required|array',
            'book_enabled' => 'nullable|array',
            'book_qty' => 'nullable|array',
            'book_type' => 'nullable|array',
            'book_type.*' => 'nullable|in:business_whatsapp,whatsapp_customer,instagram_customer',
            'book_by' => 'nullable|array',
            'book_by.*' => 'nullable|string|max:255',
            'book_date' => 'nullable|array',
            'book_date.*' => 'nullable|date_format:Y-m-d',
        ]);

        // Booked switch on a size row: same rules as booking a size from the products list.
        foreach ($request->input('book_enabled', []) as $index => $enabled) {
            if ($enabled !== '1') continue;
            $stockQty = max(0, (int) ($validated['stocks'][$index] ?? 0));
            $bookQty = (int) $request->input("book_qty.$index", 0);
            $rowNo = $index + 1;
            $errors = [];
            if ($bookQty < 1) {
                $errors["book_qty.$index"] = "Size #$rowNo: booked quantity is required.";
            } elseif ($bookQty > $stockQty) {
                $errors["book_qty.$index"] = "Size #$rowNo: booked quantity cannot be more than stock ($stockQty).";
            }
            if (! $request->input("book_type.$index")) {
                $errors["book_type.$index"] = "Size #$rowNo: booking type is required.";
            } elseif ($request->input("book_type.$index") !== 'business_whatsapp' && blank($request->input("book_by.$index"))) {
                $errors["book_by.$index"] = "Size #$rowNo: customer name or phone is required for customer bookings.";
            }
            if ($errors) {
                return back()->withErrors($errors)->withInput();
            }
        }

        $categoryIds = array_values(array_filter($request->input('category_ids', [])));

        if (empty($categoryIds) && $request->filled('category_id')) {
            $categoryIds = [$request->category_id];
        }

        $selectedOfferId = $request->filled('combo_category_id') ? (int) $request->input('combo_category_id') : null;
        $allOfferIds = Category::whereIn('id', $categoryIds)->where(fn ($q) => $q->where('is_offer_category', true)->orWhere('is_combo_offer', true))->pluck('id');

        if ($selectedOfferId) {
            $categoryIds = array_values(array_filter($categoryIds, fn ($id) => !$allOfferIds->contains((int)$id) || (int)$id === $selectedOfferId));
            $offerIds = collect([$selectedOfferId]);
        } else {
            $offerIds = $allOfferIds;
        }

        if ($offerIds->count() > 1) {
            return back()->withErrors(['category_ids' => 'Select at most one Offer Category.'])->withInput();
        }
        if (!$selectedOfferId && $offerIds->isNotEmpty()) $selectedOfferId = (int) $offerIds->first();
        if ($selectedOfferId) $categoryIds = [$selectedOfferId];

        $validated['category_id'] = $categoryIds[0] ?? null;
        $validated['measurement_type'] = $validated['measurement_type'] ?? 'up';
        $validated['display_size_chart'] = $request->boolean('display_size_chart');
        $validated['size_master_id'] = $request->filled('size_master_id') ? (int) $request->input('size_master_id') : null;
        $validated['discount_type'] = $validated['discount_type'] ?? 'none';
        $validated['discount_value'] = $validated['discount_value'] ?? 0.00;
        $validated['delivery_charge_type'] = $validated['delivery_charge_type'] ?? 'exclude';
        $validated['weight_kg'] = $validated['weight_kg'] ?? 0.30;
        $validated['slug'] = Str::slug($validated['name']) . '-' . Str::random(4);

        if (! empty($validated['combo_category_id'])) {
            $offerCategory = Category::find($validated['combo_category_id']);
            if ($offerCategory && $offerCategory->offer_type === 'discount' && $offerCategory->discount_value > 0) {
                $validated['discount_type'] = $offerCategory->discount_type ?? 'percentage';
                $validated['discount_value'] = $offerCategory->discount_value;
                $validated['final_price'] = $offerCategory->offerPriceFor($validated['price']);
            }
            if ($offerCategory && ! in_array((int) $offerCategory->id, array_map('intval', $categoryIds), true)) {
                $categoryIds[] = (int) $offerCategory->id;
            }
        }
        $validated['collection_visible'] = ! Category::whereIn('id', $categoryIds)
            ->where('show_in_collection', false)
            ->exists();

        DB::transaction(function () use ($validated, $request, $categoryIds, $selectedOfferId, $categoryAssignments) {
            $product = Product::create($validated);

            // Handle Sizes, Stock and Measurements (Chest, Waist, Length)
            $chests = $request->input('chests', []);
            $waists = $request->input('waists', []);
            $hips = $request->input('hips', []);
            $lengths = $request->input('lengths', []);

            foreach ($validated['sizes'] as $index => $sizeName) {
                $stockQty = max(0, (int) ($validated['stocks'][$index] ?? 0));
                $sizeLabel = trim((string) ($sizeName ?? ''));
                $pSize = ProductSize::create([
                    'product_id' => $product->id,
                    'size' => $sizeLabel !== '' ? $sizeLabel : ProductSize::BLANK_LABEL,
                    'stock' => $stockQty,
                    'chest' => !empty($chests[$index]) ? trim($chests[$index]) : null,
                    'waist' => !empty($waists[$index]) ? trim($waists[$index]) : null,
                    'hip' => !empty($hips[$index]) ? trim($hips[$index]) : null,
                    'length' => !empty($lengths[$index]) ? trim($lengths[$index]) : null,
                ]);

                if ($stockQty > 0) {
                    $this->stockService->adjustStock(
                        $pSize->id,
                        $stockQty,
                        'Initial Stock Addition',
                        auth()->user()->name
                    );
                }

                if ($request->input("book_enabled.$index") === '1' && $stockQty > 0) {
                    $bookingType = $request->input("book_type.$index");
                    ProductBooking::create([
                        'product_id' => $product->id,
                        'product_size_id' => $pSize->id,
                        'quantity' => min($stockQty, (int) $request->input("book_qty.$index")),
                        'booked_by' => $bookingType === 'business_whatsapp' ? null : trim((string) $request->input("book_by.$index")),
                        'booking_type' => $bookingType,
                        'booking_date' => $request->input("book_date.$index") ?: now()->toDateString(),
                        'status' => 'active',
                        'created_by' => $request->user()?->id,
                    ]);
                }
            }

            // Assign after the stock exists: the assigner skips sold-out products, and a
            // product without sizes yet looks sold out, so its offer would never apply.
            $categoryAssignments->assign($product, $categoryIds, $selectedOfferId);

            // Handle Images
            $mainPath = ImageOptimizerService::optimizeAndStore($request->file('main_image'), 'products', 'public');
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => 'storage/' . $mainPath,
                'is_primary' => true,
                'sort_order' => 0,
            ]);

            foreach ($request->file('sub_images', []) as $i => $imageFile) {
                $path = ImageOptimizerService::optimizeAndStore($imageFile, 'products', 'public');
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => 'storage/' . $path,
                    'is_primary' => false,
                    'sort_order' => $i + 1,
                ]);
            }
        });

        $action = $request->input('action', 'save_and_close');
        if ($action === 'save_and_add_another') {
            return redirect()->route('admin.products.create')
                ->with('success', 'Product "' . $validated['name'] . '" saved successfully! Ready to add your next product.');
        }

        return redirect()->route('admin.products.index')->with('success', 'Product created successfully!');
    }

    public function show(Product $product)
    {
        return redirect()->route('admin.products.edit', $product);
    }

    public function edit(Product $product)
    {
        $product->load(['category', 'categories', 'sizes', 'images', 'stockMovements', 'comboCategory', 'sizeMaster']);

        // Auto-ensure single primary image if images exist
        if ($product->images->isNotEmpty()) {
            $hasPrimary = $product->images->contains('is_primary', true);
            if (!$hasPrimary) {
                $firstImg = $product->images->first();
                $firstImg->update(['is_primary' => true]);
                $product->load('images');
            }
        }

        $categories = Category::where('status', 'active')->orderBy('name', 'asc')->get();
        $comboCategories = Category::where('status', 'active')
            ->where(function ($q) {
                $q->where('is_offer_category', true)->orWhere('is_combo_offer', true);
            })
            ->orderBy('name', 'asc')
            ->get();
        $sizeMasters = \App\Models\SizeMaster::with('rows')->orderBy('sort_order', 'asc')->get();
        $geminiApiKeys = GeminiApiKey::query()->orderByDesc('is_active')->orderByDesc('id')->get();
        return view('admin.products.edit', compact('product', 'categories', 'comboCategories', 'sizeMasters', 'geminiApiKeys'));
    }

    public function update(Request $request, Product $product, ProductCategoryAssignmentService $categoryAssignments)
    {
        $this->normalizeProductCode($request);
        $validated = $request->validate([
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',
            'category_id' => 'nullable|exists:categories,id',
            'measurement_type' => 'nullable|in:up,down',
            'combo_category_id' => 'nullable|exists:categories,id',
            'name' => 'required|string|max:255',
            // Keeping its own code is fine; another product's code is rejected.
            'product_code' => 'nullable|string|max:50|unique:products,product_code,' . $product->id,
            'price' => 'required|numeric|min:0.01',
            'discount_type' => 'nullable|in:none,fixed,percentage,flat',
            'discount_value' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'status' => 'required|in:active,inactive',
            'display_size_chart' => 'nullable|boolean',
            'size_master_id' => 'nullable|exists:size_masters,id',
            'delivery_charge_type' => 'nullable|in:include,exclude',
            'weight_kg' => 'nullable|numeric|min:0.01',
            'new_images.*' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:12288',
            'existing_sizes' => 'nullable|array',
            'existing_sizes.*' => 'nullable|string|max:50',
            'clear_size_labels' => 'nullable|array',
            'clear_size_labels.*' => 'in:0,1',
            'existing_stocks' => 'nullable|array',
            'existing_stocks.*' => 'required|integer|min:0',
            'new_sizes' => 'nullable|array',
            'new_sizes.*' => 'nullable|string|max:50',
            'new_stocks' => 'nullable|array',
            'new_stocks.*' => 'nullable|integer|min:0',
            'new_size_rows' => 'nullable|array',
            'new_size_rows.*.size' => 'nullable|string|max:50',
            'new_size_rows.*.stock' => 'required|integer|min:0',
            'new_size_rows.*.chest' => 'nullable|string|max:50',
            'new_size_rows.*.waist' => 'nullable|string|max:50',
            'new_size_rows.*.hip' => 'nullable|string|max:50',
            'new_size_rows.*.length' => 'nullable|string|max:50',
            'stock_adjustment_reason' => 'nullable|string|max:255',
        ]);

        $categoryIds = array_values(array_filter($request->input('category_ids', [])));
        if (empty($categoryIds) && $request->filled('category_id')) {
            $categoryIds = [$request->category_id];
        }

        $selectedOfferId = $request->filled('combo_category_id') ? (int) $request->input('combo_category_id') : null;
        $allOfferIds = Category::whereIn('id', $categoryIds)->where(fn ($q) => $q->where('is_offer_category', true)->orWhere('is_combo_offer', true))->pluck('id');

        if ($selectedOfferId) {
            $categoryIds = array_values(array_filter($categoryIds, fn ($id) => !$allOfferIds->contains((int)$id) || (int)$id === $selectedOfferId));
            $offerIds = collect([$selectedOfferId]);
        } else {
            $offerIds = $allOfferIds;
        }

        if ($offerIds->count() > 1) {
            return back()->withErrors(['category_ids' => 'Select at most one Offer Category.'])->withInput();
        }
        if (!$selectedOfferId && $offerIds->isNotEmpty()) $selectedOfferId = (int) $offerIds->first();
        if ($selectedOfferId) $categoryIds = [$selectedOfferId];

        $validated['category_id'] = $categoryIds[0] ?? null;
        $validated['measurement_type'] = $validated['measurement_type'] ?? $product->measurement_type ?? 'up';
        $validated['display_size_chart'] = $request->boolean('display_size_chart');
        $validated['size_master_id'] = $request->filled('size_master_id') ? (int) $request->input('size_master_id') : null;

        // If product was originally sold out or booked, do not allow changing combo_category_id
        $wasSoldOutOrBooked = ($product->is_out_of_stock || !empty($product->booked_by) || $product->sizes->sum('stock') <= 0);
        if ($wasSoldOutOrBooked) {
            $validated['combo_category_id'] = $product->combo_category_id;
        }
        $validated['discount_type'] = $validated['discount_type'] ?? ($product->discount_type ?: 'none');
        $validated['discount_value'] = $validated['discount_value'] ?? 0.00;
        $validated['delivery_charge_type'] = $validated['delivery_charge_type'] ?? 'exclude';
        $validated['weight_kg'] = $validated['weight_kg'] ?? 0.30;

        $newComboCatId = $validated['combo_category_id'] ?? null;
        if (! empty($newComboCatId)) {
            $offerCategory = Category::find($newComboCatId);
            if ($offerCategory && $offerCategory->offer_type === 'discount' && $offerCategory->discount_value > 0) {
                $validated['discount_type'] = $offerCategory->discount_type ?? 'percentage';
                $validated['discount_value'] = $offerCategory->discount_value;
                $validated['final_price'] = $offerCategory->offerPriceFor($validated['price']);
            }
            if ($offerCategory && ! in_array((int) $offerCategory->id, array_map('intval', $categoryIds), true)) {
                $categoryIds[] = (int) $offerCategory->id;
            }
        } else {
            // If combo_category_id was set to null and product was previously in a discount offer category (and not sold out/booked)
            if (! $wasSoldOutOrBooked && $product->combo_category_id) {
                $oldOfferCat = Category::find($product->combo_category_id);
                if ($oldOfferCat && $oldOfferCat->offer_type === 'discount') {
                    if ($validated['discount_type'] === $oldOfferCat->discount_type && (float) $validated['discount_value'] === (float) $oldOfferCat->discount_value) {
                        $validated['discount_type'] = 'none';
                        $validated['discount_value'] = 0;
                        $validated['final_price'] = $validated['price'];
                    }
                }
            }
        }
        $validated['collection_visible'] = ! Category::whereIn('id', $categoryIds)
            ->where('show_in_collection', false)
            ->exists();

        // Keep variant arrays out of Product::update; those belong to product_sizes,
        // and strict mass-assignment mode must not abort the whole transaction.
        $productAttributes = $validated;
        unset(
            $productAttributes['category_ids'],
            $productAttributes['existing_sizes'],
            $productAttributes['existing_stocks'],
            $productAttributes['clear_size_labels'],
            $productAttributes['new_sizes'],
            $productAttributes['new_stocks'],
            $productAttributes['new_size_rows'],
            $productAttributes['new_images'],
            $productAttributes['stock_adjustment_reason']
        );

        DB::transaction(function () use ($validated, $productAttributes, $request, $product, $categoryIds, $selectedOfferId, $categoryAssignments) {
            $product->update($productAttributes);
            $categoryAssignments->assign($product, $categoryIds, $selectedOfferId);

            $reason = $request->get('stock_adjustment_reason') ?? 'Admin Product Edit Adjustment';

            // Update existing size names, stock & measurements.
            $existingSizes = $request->input('existing_sizes', []);
            $clearSizeLabelIds = array_map(
                'intval',
                array_keys(array_filter($request->input('clear_size_labels', []), fn ($value) => (string) $value === '1'))
            );
            if ($clearSizeLabelIds !== []) {
                ProductSize::where('product_id', $product->id)
                    ->whereIn('id', $clearSizeLabelIds)
                    ->update(['size' => ProductSize::BLANK_LABEL]);
            }
            $existingStocks = $validated['existing_stocks'] ?? [];
            $existingChests = $request->input('existing_chests', []);
            $existingWaists = $request->input('existing_waists', []);
            $existingHips = $request->input('existing_hips', []);
            $existingLengths = $request->input('existing_lengths', []);

            $requestedSizeIds = array_unique(array_merge(array_keys($existingSizes), array_keys($existingStocks), array_keys($existingChests), $clearSizeLabelIds));

            $productSizes = ProductSize::where('product_id', $product->id)
                ->whereIn('id', $requestedSizeIds)
                ->get()
                ->keyBy('id');

            foreach ($requestedSizeIds as $sizeId) {
                $pSize = $productSizes->get((int) $sizeId);
                if (!$pSize) {
                    continue;
                }

                $updateData = [];

                if (in_array((int) $sizeId, $clearSizeLabelIds, true)) {
                    $updateData['size'] = ProductSize::BLANK_LABEL;
                } elseif (array_key_exists($sizeId, $existingSizes)) {
                    $newSizeName = trim((string) ($existingSizes[$sizeId] ?? ''));
                    if ($newSizeName === '') {
                        $newSizeName = ProductSize::BLANK_LABEL;
                    }
                    if ($pSize->size !== $newSizeName) {
                        $updateData['size'] = $newSizeName;
                    }
                }

                if (array_key_exists($sizeId, $existingChests)) {
                    $cVal = !empty($existingChests[$sizeId]) ? trim($existingChests[$sizeId]) : null;
                    if ($pSize->chest !== $cVal) $updateData['chest'] = $cVal;
                }

                if (array_key_exists($sizeId, $existingWaists)) {
                    $wVal = !empty($existingWaists[$sizeId]) ? trim($existingWaists[$sizeId]) : null;
                    if ($pSize->waist !== $wVal) $updateData['waist'] = $wVal;
                }

                if (array_key_exists($sizeId, $existingHips)) {
                    $hVal = !empty($existingHips[$sizeId]) ? trim($existingHips[$sizeId]) : null;
                    if ($pSize->hip !== $hVal) $updateData['hip'] = $hVal;
                }

                if (array_key_exists($sizeId, $existingLengths)) {
                    $lVal = !empty($existingLengths[$sizeId]) ? trim($existingLengths[$sizeId]) : null;
                    if ($pSize->length !== $lVal) $updateData['length'] = $lVal;
                }

                if (!empty($updateData)) {
                    $pSize->update($updateData);
                }

                if (array_key_exists($sizeId, $existingStocks)) {
                    $newStock = max(0, (int) $existingStocks[$sizeId]);
                    $oldStock = (int) $pSize->stock;
                    $diff = $newStock - $oldStock;

                    if ($diff !== 0) {
                        // adjustStock expects the desired final stock, not a delta.
                        $this->stockService->adjustStock($pSize->id, $newStock, $reason, auth()->user()->name);
                    }
                }
            }

            // Create new sizes
            $newSizeRows = $validated['new_size_rows'] ?? [];
            // Accept legacy parallel arrays as well, so saved forms/bookmarks remain compatible.
            if ($newSizeRows === [] && $request->has('new_sizes')) {
                foreach ($request->input('new_sizes', []) as $i => $label) {
                    $newSizeRows[$i] = [
                        'size' => $label,
                        'stock' => $request->input("new_stocks.{$i}", 0),
                        'chest' => $request->input("new_chests.{$i}"),
                        'waist' => $request->input("new_waists.{$i}"),
                        'hip' => $request->input("new_hips.{$i}"),
                        'length' => $request->input("new_lengths.{$i}"),
                    ];
                }
            }

            foreach ($newSizeRows as $newSizeRow) {
                $nSize = $newSizeRow['size'] ?? null;
                $nStock = max(0, (int) ($newSizeRow['stock'] ?? 0));
                $newSizeLabel = trim((string) ($nSize ?? ''));
                $pSize = ProductSize::create([
                    'product_id' => $product->id,
                    'size' => $newSizeLabel !== '' ? $newSizeLabel : ProductSize::BLANK_LABEL,
                    'stock' => 0,
                    'chest' => !empty($newSizeRow['chest']) ? trim($newSizeRow['chest']) : null,
                    'waist' => !empty($newSizeRow['waist']) ? trim($newSizeRow['waist']) : null,
                    'hip' => !empty($newSizeRow['hip']) ? trim($newSizeRow['hip']) : null,
                    'length' => !empty($newSizeRow['length']) ? trim($newSizeRow['length']) : null,
                ]);
                if ($nStock > 0) {
                    $this->stockService->adjustStock($pSize->id, $nStock, 'New Size Stock', auth()->user()->name);
                }
            }

            // Upload new images
            if ($request->hasFile('new_images')) {
                $maxSort = ProductImage::where('product_id', $product->id)->max('sort_order') ?? 0;
                $hasPrimary = ProductImage::where('product_id', $product->id)->where('is_primary', true)->exists();

                foreach ($request->file('new_images') as $i => $imageFile) {
                    $path = ImageOptimizerService::optimizeAndStore($imageFile, 'products', 'public');
                    ProductImage::create([
                        'product_id' => $product->id,
                        'image_path' => 'storage/' . $path,
                        'is_primary' => (!$hasPrimary && $i === 0),
                        'sort_order' => $maxSort + $i + 1,
                    ]);
                }
            }
        });

        return redirect()->route('admin.products.edit', $product->id)->with('success', 'Product updated successfully!');
    }

    public function storeImages(Request $request, Product $product)
    {
        $validated = $request->validate([
            'new_images' => 'required|array|min:1',
            'new_images.*' => 'required|image|mimes:jpeg,jpg,png,webp|max:12288',
        ]);

        $maxSort = (int) (ProductImage::where('product_id', $product->id)->max('sort_order') ?? 0);
        $hasPrimary = ProductImage::where('product_id', $product->id)->where('is_primary', true)->exists();
        foreach ($validated['new_images'] as $i => $imageFile) {
            $path = ImageOptimizerService::optimizeAndStore($imageFile, 'products', 'public');
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => 'storage/' . $path,
                'is_primary' => (!$hasPrimary && $i === array_key_first($validated['new_images'])),
                'sort_order' => $maxSort + $i + 1,
            ]);
        }

        return redirect()->route('admin.products.edit', $product->id)->with('success', 'Product images uploaded successfully!');
    }

    public function addStockBatch(Request $request, Product $product)
    {
        $validated = $request->validate([
            'stock_date' => 'required|date',
            'product_size_id' => 'required|exists:product_sizes,id',
            'quantity_to_add' => 'required|integer|min:1',
            'reason_note' => 'required|string|max:255',
        ]);

        $pSize = ProductSize::findOrFail($validated['product_size_id']);
        $newTotal = $pSize->stock + (int) $validated['quantity_to_add'];

        $reason = '[Batch Arrival ' . $validated['stock_date'] . '] ' . $validated['reason_note'];

        $this->stockService->adjustStock(
            $pSize->id,
            $newTotal,
            $reason,
            auth()->user()->name
        );

        return redirect()->route('admin.products.edit', $product->id)
            ->with('success', "Successfully added {$validated['quantity_to_add']} pcs to Size {$pSize->size}!");
    }

    public function clearSizeLabel(Product $product, ProductSize $size)
    {
        abort_unless((int) $size->product_id === (int) $product->id, 404);

        ProductSize::where('product_id', $product->id)
            ->whereKey($size->id)
            ->update(['size' => ProductSize::BLANK_LABEL]);
        session()->forget('_old_input.existing_sizes.' . $size->id);
        session()->forget('_old_input.clear_size_labels.' . $size->id);

        return response()->json(['success' => true, 'size_id' => $size->id, 'label' => ProductSize::BLANK_LABEL]);
    }

    public function setPrimaryImage(ProductImage $image)
    {
        ProductImage::where('product_id', $image->product_id)->update(['is_primary' => false]);
        $image->update(['is_primary' => true]);

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Primary display image updated successfully.'
            ]);
        }

        return back()->with('success', 'Primary display image updated successfully.');
    }

    public function deleteImage(ProductImage $image)
    {
        $productId = $image->product_id;
        if (str_contains($image->image_path, 'storage/')) {
            $oldPath = str_replace('storage/', '', $image->image_path);
            Storage::disk('public')->delete($oldPath);
        }

        $image->delete();

        // Ensure at least one primary image exists
        if (!ProductImage::where('product_id', $productId)->where('is_primary', true)->exists()) {
            $first = ProductImage::where('product_id', $productId)->first();
            if ($first) {
                $first->update(['is_primary' => true]);
            }
        }

        return back()->with('success', 'Image deleted.');
    }

    public function destroy(Product $product)
    {
        foreach ($product->images as $img) {
            if (str_contains($img->image_path, 'storage/')) {
                $oldPath = str_replace('storage/', '', $img->image_path);
                Storage::disk('public')->delete($oldPath);
            }
        }

        $product->delete();

        return redirect()->route('admin.products.index')->with('success', 'Product deleted successfully!');
    }

    public function bookedConflicts(Request $request)
    {
        $search = trim($request->input('search', ''));
        
        // Show products that have CONFIRMED/PAID sales AND (have booked_by set OR stock > 0 while flagged out of stock)
        $query = Product::with(['primaryImage', 'categories', 'sizes'])
            ->where(function ($q) {
                $q->whereNotNull('booked_by')
                  ->orWhere(function ($subQ) {
                      $subQ->where('is_out_of_stock', true)
                           ->whereHas('sizes', function ($sQ) {
                               $sQ->where('stock', '>', 0);
                           });
                  });
            })
            ->whereHas('orderItems', function ($itemQ) {
                $itemQ->whereNotIn('item_status', ['returned', 'cancelled'])
                      ->whereHas('order', function ($orderQ) {
                          $orderQ->whereNotIn('order_status', ['cancelled'])
                                 ->where(function ($q) {
                                     $q->where('payment_status', 'paid')
                                       ->orWhereIn('order_status', ['processing', 'completed', 'delivered']);
                                 });
                      });
            });

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('id', 'LIKE', "%{$search}%")
                  ->orWhere('booked_by', 'LIKE', "%{$search}%");
            });
        }

        $products = $query->latest()->paginate(20)->withQueryString();

        return view('admin.products.booked_conflicts', compact('products', 'search'));
    }

    public function resolveConflict(Request $request, Product $product)
    {
        $request->validate([
            'resolution' => 'required|in:already_sold,not_sold_back_to_stock,keep_booked',
            'booked_by' => 'nullable|string|max:255',
        ]);

        $resolution = $request->input('resolution');

        if ($resolution === 'already_sold') {
            // Option 1: Already sold -> Set is_out_of_stock = false, clear booked_by, and set physical stock = 0
            $product->update([
                'is_out_of_stock' => false,
                'booked_by' => null,
                'booking_type' => null,
                'booking_date' => null,
                'booked_by_admin_id' => null,
                'booked_at' => null,
            ]);

            // Ensure physical size stock is zeroed out for sold item
            $product->sizes()->update(['stock' => 0]);

            return back()->with('success', "Product #{$product->id} '{$product->name}' marked as Sold Out & Booked status removed successfully.");
        } elseif ($resolution === 'not_sold_back_to_stock') {
            // Option 2: Not sold -> Put back to Available Stock (is_out_of_stock = false) & Clear booked_by
            $product->update([
                'is_out_of_stock' => false,
                'booked_by' => null,
                'booking_type' => null,
                'booking_date' => null,
                'booked_by_admin_id' => null,
                'booked_at' => null,
            ]);

            return back()->with('success', "Product #{$product->id} '{$product->name}' returned to Available Stock successfully.");
        } elseif ($resolution === 'keep_booked') {
            // Option 3: Keep in Booked status
            $bookedBy = trim($request->input('booked_by', '')) ?: ($product->booked_by ?: 'Booked Customer');

            $product->update([
                'is_out_of_stock' => true,
                'booked_by' => $bookedBy,
            ]);

            return back()->with('success', "Product #{$product->id} '{$product->name}' maintained and marked as Booked ({$bookedBy}).");
        }

        return back()->with('error', 'Invalid resolution selected.');
    }

    public function aiAutoFill(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:10240',
        ]);

        $geminiKeys = Setting::getGeminiKeysOrdered();

        if (empty($geminiKeys)) {
            $activeStoredKey = GeminiApiKey::where('is_active', true)->first();
            $message = $activeStoredKey && !empty($activeStoredKey->api_key)
                ? 'The active Google Gemini API key is saved but cannot be decrypted on this installation. Re-enter the key in Admin > Gemini API Keys and save it as active, then retry Auto Fill Product.'
                : 'Google Gemini API Key is not configured. Please enter your Gemini API Key under Master Settings (/admin/settings) or Gemini API Keys (/admin/gemini-keys).';
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        try {
            $filePath = $request->file('image')->getRealPath();
            $mimeType = mime_content_type($filePath) ?: 'image/jpeg';
            $fileData = file_get_contents($filePath);

            if ($fileData === false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to read uploaded dress image.'
                ], 400);
            }

            // Downscale image in memory to max 800px for super-fast base64 upload & instant Gemini Vision processing
            if (function_exists('imagecreatefromstring')) {
                $srcImg = @imagecreatefromstring($fileData);
                if ($srcImg !== false) {
                    $width = imagesx($srcImg);
                    $height = imagesy($srcImg);
                    $maxDim = 800;

                    if ($width > $maxDim || $height > $maxDim) {
                        $ratio = min($maxDim / $width, $maxDim / $height);
                        $newW = max(1, (int) ($width * $ratio));
                        $newH = max(1, (int) ($height * $ratio));

                        $dstImg = imagecreatetruecolor($newW, $newH);
                        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $width, $height);
                        imagedestroy($srcImg);
                        $srcImg = $dstImg;
                    }

                    ob_start();
                    imagejpeg($srcImg, null, 82);
                    $compressedData = ob_get_clean();
                    imagedestroy($srcImg);

                    if (!empty($compressedData)) {
                        $fileData = $compressedData;
                        $mimeType = 'image/jpeg';
                    }
                }
            }

            $base64Data = base64_encode($fileData);

            $sizeMasterOptions = SizeMaster::whereHas('rows')->orderBy('sort_order')->get(['id', 'name']);

            $prompt = implode("\n", [
                'You are an expert e-commerce fashion copywriter for a ladies fashion shop ("Quara Wardrobe").',
                'Examine this uploaded dress image in detail.',
                'Always generate both a non-empty product name and a non-empty description from the clothing visible in this image. No price or measurement notes are needed.',
                'Describe observable details only. Do not invent fabric composition, brand, measurements, care instructions or other properties that cannot be confirmed from the image.',
                'Detect garment type (e.g. Abaya, Maxi Dress, Kurti, Salwar Set, Kaftan, Gown, Tops, Saree), color, visible texture, neckline, sleeve style, pattern (floral, printed, embroidered, solid), silhouette & embellishments.',
                'Return ONLY a valid JSON object strictly matching this format:',
                '{"name": "Short e-commerce title (2 TO 4 WORDS ONLY, e.g. Floral Maxi Dress)", "description": "An attractive 3-4 sentence paragraph highlighting the visible garment type, color, pattern, sleeves and silhouette. Do not use bullet points, list items, section headers or unsupported claims."}',
            ]);

            $prompt .= "\nAlso include a size_master_id field in the JSON object. Identify the garment directly from the image and select the most appropriate size master ID from this catalog: "
                . $sizeMasterOptions->toJson()
                . '. Category selection is required whenever a suitable catalog entry exists. Use the actual garment type, not just words in the short product title. Return an integer ID from this catalog, never an invented ID. Return null only when no category fits. Do not estimate body measurements or a size label from the photograph.';

            $payload = [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                            [
                                'inline_data' => [
                                    'mime_type' => $mimeType,
                                    'data' => $base64Data,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 2048,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING', 'description' => 'Non-empty product title, 2 to 4 words.'],
                            'description' => ['type' => 'STRING', 'description' => 'Non-empty description of the visible garment.'],
                            'size_master_id' => ['type' => 'INTEGER', 'nullable' => true],
                        ],
                        'required' => ['name', 'description', 'size_master_id'],
                    ],
                ],
            ];

            @set_time_limit(180);

            $modelsToTry = [
                // Confirmed to support the active key's image + JSON request.
                'gemini-3.5-flash-lite',
                'gemini-3-flash-preview',
                'gemini-3.6-flash',
                'gemini-3.5-flash',
                'gemini-3.1-flash-lite',
            ];

            $response = null;
            $status = 0;
            $connectionFailed = false;
            $decoded = null;
            $hadIncompleteResponse = false;
            $successfulModel = null;
            $loopStartTime = microtime(true);
            $lastStatus = 0;

            foreach ($geminiKeys as $currentKey) {
                $currentKey = trim((string) $currentKey);
                if (empty($currentKey)) continue;

                // Reuse the most recently successful model for this active key.
                // This avoids repeatedly trying models that Google has retired.
                $modelCacheKey = 'gemini_working_model_' . hash('sha256', $currentKey);
                $cachedModel = Cache::get($modelCacheKey);
                if (is_string($cachedModel) && in_array($cachedModel, $modelsToTry, true)) {
                    $modelsToTry = array_values(array_unique([$cachedModel, ...$modelsToTry]));
                }

                foreach ($modelsToTry as $model) {
                    // Vision responses can take longer than a text-only Gemini call.
                    if ((microtime(true) - $loopStartTime) > 120) {
                        break 2;
                    }

                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

                    // Retry incomplete output once on the working model before trying alternatives.
                    for ($attempt = 0; $attempt < 2; $attempt++) {
                        $remaining = 120 - (microtime(true) - $loopStartTime);
                        if ($remaining < 1) break 3;
                        $attemptPayload = $payload;
                        if ($attempt > 0) $attemptPayload['generationConfig']['maxOutputTokens'] = 4096;
                        try {
                            $httpResponse = Http::withHeaders(['x-goog-api-key' => $currentKey])
                                ->connectTimeout(min(4, $remaining))
                                ->timeout(min(70, $remaining))
                                ->post($url, $attemptPayload);
                            $response = $httpResponse->body();
                            $status = $httpResponse->status();
                            $connectionFailed = false;
                        } catch (ConnectionException $e) {
                            $response = null;
                            $status = 0;
                            $connectionFailed = true;
                        }
                        $lastStatus = $status;

                        if (is_string($response) && $status >= 200 && $status < 300) {
                            $responseData = json_decode($response, true);
                            $decoded = $this->parseProductImageResponse($responseData);
                            if ($decoded !== null) {
                                $successfulModel = $model;
                                Cache::put($modelCacheKey, $model, now()->addDay());
                                break 3;
                            }
                            $hadIncompleteResponse = true;
                            Log::warning('AI image response missing complete product details', [
                                'model' => $model,
                                'attempt' => $attempt + 1,
                                'finish_reason' => $responseData['candidates'][0]['finishReason'] ?? null,
                            ]);
                            continue;
                        }

                        Log::warning('AI image request failed', ['model' => $model, 'status' => $status]);
                        break;
                    }

                    // If rate limited (429), break model loop for this key immediately and try next key
                    if ($status === 429) {
                        break;
                    }
                }
            }

            if (!$successfulModel || !is_string($response)) {
                Log::error('AI auto fill Gemini all models/keys failed', ['status' => $status, 'connection_failed' => $connectionFailed]);

                $errMsg = 'Unable to analyze image with Google Gemini AI. Please check your API key.';
                if ($lastStatus === 429) {
                    $errMsg = 'Google Gemini AI quota has been reached for the active key. Please wait for its quota to reset or select a key with available quota.';
                } elseif ($hadIncompleteResponse) {
                    $errMsg = 'The image service returned incomplete product details after retrying. Your other fields are filled; retry Auto Fill Product or enter the name manually.';
                } elseif ($lastStatus === 0) {
                    $errMsg = 'The image service could not be reached. Your other fields are filled; please retry Auto Fill Product.';
                } elseif ($lastStatus === 503) {
                    $errMsg = 'Google Gemini AI is temporarily busy. Please try again in a moment.';
                }

                return response()->json([
                    'success' => false,
                    'message' => $errMsg
                ], in_array($lastStatus, [401, 403, 429, 503], true) ? $lastStatus : 502);
            }

            $productName = trim($decoded['name']);
            $productName = Str::words($productName, 4, '');

            return response()->json([
                'success' => true,
                'name' => $productName,
                'description' => trim($decoded['description'] ?? ''),
                'size_master_id' => $sizeMasterOptions->firstWhere('id', $decoded['size_master_id'] ?? null)?->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('AI auto fill error', ['exception' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred during AI analysis: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Read the final answer across all text parts, excluding thought summaries.
     * An HTTP 200 alone does not mean generation finished or required fields exist.
     */
    private function parseProductImageResponse(mixed $response): ?array
    {
        if (!is_array($response) || !empty($response['promptFeedback']['blockReason'])) return null;
        $candidate = $response['candidates'][0] ?? null;
        if (!is_array($candidate) || (isset($candidate['finishReason']) && $candidate['finishReason'] !== 'STOP')) return null;
        $parts = $candidate['content']['parts'] ?? [];
        if (!is_array($parts)) return null;
        $text = '';
        foreach ($parts as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        $text = trim($text);
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $text, $matches)) {
            $text = $matches[1];
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) return null;
        foreach (['name', 'description'] as $field) {
            if (!is_string($decoded[$field] ?? null)) return null;
            $decoded[$field] = trim(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', ' ', $decoded[$field]) ?? '');
            if ($decoded[$field] === '') return null;
        }
        return $decoded;
    }
}
