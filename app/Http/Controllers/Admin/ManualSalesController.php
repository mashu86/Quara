<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\GeminiApiKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\Setting;
use App\Services\StockService;
use App\Services\DistrictOfferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ManualSalesController extends Controller
{
    protected StockService $stockService;

    public function __construct(StockService $stockService)
    {
        $this->stockService = $stockService;
    }

    public function index(Request $request)
    {
        $query = Order::where('order_source', 'manual')->with('items')->orderBy(DB::raw('COALESCE(sale_date, created_at)'), 'desc')->orderBy('id', 'desc');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'LIKE', "%{$search}%")
                  ->orWhere('customer_name', 'LIKE', "%{$search}%")
                  ->orWhere('customer_phone', 'LIKE', "%{$search}%");
            });
        }

        if ($request->filled('from_date')) {
            $query->whereDate(DB::raw('COALESCE(sale_date, created_at)'), '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate(DB::raw('COALESCE(sale_date, created_at)'), '<=', $request->to_date);
        }

        $manualOrders = $query->paginate(15)->withQueryString();

        if ($request->ajax() || $request->wantsJson()) {
            $desktopHtml = view('admin.manual_sales.partials.desktop_rows', compact('manualOrders'))->render();
            $mobileHtml = view('admin.manual_sales.partials.mobile_cards', compact('manualOrders'))->render();

            return response()->json([
                'desktop_html' => $desktopHtml,
                'mobile_html' => $mobileHtml,
                'next_page_url' => $manualOrders->nextPageUrl(),
                'has_more' => $manualOrders->hasMorePages(),
                'total' => $manualOrders->total(),
            ]);
        }

        return view('admin.manual_sales.index', compact('manualOrders'));
    }

    public function create()
    {
        $categories = Category::where('status', 'active')->orderBy('name', 'asc')->get();
        $products = Product::where('status', 'active')->inStockFirst()->orderByDesc('id')->with(['category', 'categories', 'comboCategory', 'sizes', 'images', 'bookings' => fn ($q) => $q->whereIn('status', ['active', 'partially_sold'])->with('productSize')])->get();
        $geminiApiKeys = GeminiApiKey::query()->orderByDesc('is_active')->orderByDesc('id')->get();
        return view('admin.manual_sales.create', compact('products', 'categories', 'geminiApiKeys'));
    }

    public function store(Request $request)
    {
        if (!$request->has('items') && $request->filled('product_size_id')) {
            $request->merge([
                'items' => [
                    [
                        'product_size_id' => $request->product_size_id,
                        'quantity' => $request->quantity,
                        'unit_price' => $request->unit_price,
                    ]
                ]
            ]);
        }

        $validated = $request->validate([
            'provide_district_offer' => 'nullable|boolean',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:20',
            'extra_phones' => 'nullable|array|max:10',
            'extra_phones.*' => 'nullable|string|max:20',
            'customer_email' => 'nullable|email|max:255',
            'house_building' => 'required|string|max:255',
            'street' => 'required|string|max:255',
            'area' => 'nullable|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'required|string|max:255',
            'state' => 'nullable|string|max:255',
            'pin_code' => 'required|string|max:10',
            
            'items' => 'required|array|min:1',
            'items.*.product_size_id' => 'required|exists:product_sizes,id',
            'items.*.product_booking_id' => 'nullable|integer|exists:product_bookings,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',

            'delivery_charge' => 'nullable|numeric|min:0',
            'discount_option' => 'nullable|string|in:none,set_total,calculate_discount',
            'desired_subtotal' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|string|in:fixed,percentage',
            'discount_value' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:cash,upi,bank_transfer',
            'payment_status' => 'required|in:paid,pending',
            'sale_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $qtyPerSize = [];
        foreach ($validated['items'] as $item) {
            $szId = $item['product_size_id'];
            $qtyPerSize[$szId] = ($qtyPerSize[$szId] ?? 0) + (int) $item['quantity'];
        }

        foreach ($qtyPerSize as $szId => $reqQty) {
            $pSize = ProductSize::with('product')->findOrFail($szId);
            $regularQty = collect($validated['items'])->filter(fn ($row) => (int) $row['product_size_id'] === (int) $szId && empty($row['product_booking_id']))->sum('quantity');
            if ($regularQty > $pSize->available_stock) {
                return back()->withInput()->with('error', "Insufficient unbooked stock for {$pSize->product->name} (Size {$pSize->size}). Requested: {$regularQty} pcs, Available: {$pSize->available_stock} pcs.");
            }
        }

        $calculatedSubtotal = 0;
        $orderItemsData = [];
        $affectedProducts = [];
        foreach ($validated['items'] as $item) {
            $pSize = ProductSize::with('product')->findOrFail($item['product_size_id']);
            $product = $pSize->product;
            $unitPrice = (float) $item['unit_price'];
            $qty = (int) $item['quantity'];
            $itemSubtotal = $unitPrice * $qty;
            $calculatedSubtotal += $itemSubtotal;

            $orderItemsData[] = [
                'product' => $product,
                'productSize' => $pSize,
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'subtotal' => $itemSubtotal,
                'bookingId' => $item['product_booking_id'] ?? null,
            ];
            $affectedProducts[$product->id] = $product;
        }

        $discountOption = $request->input('discount_option', 'none');
        $discountAmount = 0.00;

        if ($discountOption === 'set_total' && $request->filled('desired_subtotal')) {
            $desiredSubtotal = (float) $request->input('desired_subtotal');
            $discountAmount = max(0, $calculatedSubtotal - $desiredSubtotal);
        } elseif ($discountOption === 'calculate_discount' && $request->filled('discount_value')) {
            $discVal = (float) $request->input('discount_value');
            $discType = $request->input('discount_type', 'fixed');
            if ($discType === 'percentage') {
                $discountAmount = round($calculatedSubtotal * ($discVal / 100), 2);
            } else {
                $discountAmount = $discVal;
            }
            $discountAmount = min($calculatedSubtotal, max(0, $discountAmount));
        } elseif ($request->filled('discount')) {
            $discountAmount = max(0, (float) $request->input('discount'));
        }

        $shipping = (float) ($validated['delivery_charge'] ?? 0.00);

        $orderNumber = 'QW-MAN-' . strtoupper(str_shuffle(substr(uniqid(), -5)));

        $nowInIst = \Carbon\Carbon::now('Asia/Kolkata');
        if (!empty($validated['sale_date'])) {
            $parsedDate = \Carbon\Carbon::parse($validated['sale_date'], 'Asia/Kolkata');
            $saleDate = $parsedDate->setTime($nowInIst->hour, $nowInIst->minute, $nowInIst->second);
        } else {
            $saleDate = $nowInIst;
        }

        DB::transaction(function () use ($request, $validated, $orderItemsData, $affectedProducts, $calculatedSubtotal, $discountAmount, $shipping, $orderNumber, $saleDate) {
            $offers = app(DistrictOfferService::class);
            $offer = $offers->eligible($validated['district'], $validated['state'] ?? 'Kerala', $saleDate);
            if ($offer && !$request->filled('provide_district_offer')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['provide_district_offer' => 'Please choose Yes or No for the district offer.']);
            }
            if (!$offer && $request->boolean('provide_district_offer')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['provide_district_offer' => 'The district offer is no longer available. Please review the sale.']);
            }
            $discountAmount = min($calculatedSubtotal, $discountAmount);
            $snapshot = $offers->snapshot($offer, $calculatedSubtotal - $discountAmount, $request->boolean('provide_district_offer'));
            $discountAmount += $snapshot['district_offer_discount'];
            $raw = max(0, round($calculatedSubtotal - $discountAmount + $shipping, 2));
            $grandTotal = ceil($raw);
            $roundingAdjustment = round($grandTotal - $raw, 2);
            $order = Order::create([
                ...$snapshot,
                'user_id' => null,
                'order_number' => $orderNumber,
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'extra_phones' => Order::normalizeExtraPhones($validated['extra_phones'] ?? [], $validated['customer_phone']),
                'customer_email' => $validated['customer_email'] ?? null,
                'house_building' => $validated['house_building'] ?? 'Offline Store',
                'street' => $validated['street'] ?? 'Direct Purchase',
                // The orders table requires a non-null area, but walk-in sales may not have one.
                'area' => $validated['area'] ?? '',
                'city' => $validated['city'] ?? 'Naduvil',
                'district' => $validated['district'] ?? 'Kannur',
                'state' => $validated['state'] ?? 'Kerala',
                'pin_code' => $validated['pin_code'] ?? '670582',
                'subtotal' => $calculatedSubtotal,
                'discount' => $discountAmount,
                'shipping' => $shipping,
                'rounding_adjustment' => $roundingAdjustment,
                'grand_total' => $grandTotal,
                'payment_method' => $validated['payment_method'],
                'payment_status' => $validated['payment_status'],
                'order_status' => 'delivered',
                'order_source' => 'manual',
                'sale_date' => $saleDate,
                'notes' => '[Manual Sale Entry] ' . ($validated['notes'] ?? ''),
            ]);

            foreach ($orderItemsData as $it) {
                $lockedSize = ProductSize::whereKey($it['productSize']->id)->lockForUpdate()->firstOrFail();
                $booking = null;
                if ($it['bookingId']) {
                    $booking = \App\Models\ProductBooking::whereKey($it['bookingId'])->lockForUpdate()->firstOrFail();
                    if ((int) $booking->product_id !== (int) $it['product']->id || (int) $booking->product_size_id !== (int) $lockedSize->id || !in_array($booking->status, ['active', 'partially_sold'], true) || $booking->remaining_quantity < $it['quantity']) {
                        throw new \Exception('The selected booking no longer has that size/quantity available. Refresh and try again.');
                    }
                } elseif ($lockedSize->availableStockForOrder() < $it['quantity']) {
                    throw new \Exception("Insufficient unbooked stock for {$it['product']->name} (Size {$it['productSize']->size}).");
                }
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $it['product']->id,
                    'product_size_id' => $lockedSize->id,
                    'product_booking_id' => $booking?->id,
                    'product_name' => $it['product']->name,
                    'size' => $lockedSize->size,
                    'unit_price' => $it['unit_price'],
                    'discount_amount' => 0.00,
                    'final_unit_price' => $it['unit_price'],
                    'quantity' => $it['quantity'],
                    'subtotal' => $it['subtotal'],
                ]);

                if ($booking) {
                    $prev = (int) $lockedSize->stock;
                    $lockedSize->update(['stock' => $prev - $it['quantity']]);
                    \App\Models\StockMovement::create([
                        'product_id' => $it['product']->id, 'product_size_id' => $lockedSize->id,
                        'size' => $lockedSize->size, 'previous_stock' => $prev,
                        'new_stock' => $prev - $it['quantity'], 'difference' => -$it['quantity'],
                        'reason' => 'Booked stock sold offline (' . $orderNumber . ')', 'admin_name' => auth()->user()->name,
                    ]);
                    $sold = $booking->sold_quantity + $it['quantity'];
                    $booking->update(['sold_quantity' => $sold, 'status' => $sold >= $booking->quantity ? 'sold' : 'partially_sold']);
                } else {
                    $this->stockService->deductStock($lockedSize->id, $it['quantity'], 'Manual Offline Sale (' . $orderNumber . ')', auth()->user()->name);
                }
            }

            // Keep the old product-level booking behavior for legacy sales; size bookings above are separate.
            $productIdsToUnbook = array_keys($affectedProducts);
            if ($productIdsToUnbook) {
                \App\Models\Product::whereIn('id', $productIdsToUnbook)
                    ->where('is_out_of_stock', true)
                    ->update(['is_out_of_stock' => false, 'booked_by' => null, 'booking_type' => null, 'booking_date' => null]);
            }
        });

        return redirect()->route('admin.manual-sales.index')->with('success', "Manual Sale #{$orderNumber} recorded successfully!");
    }

    public function edit(Order $order)
    {
        if ($order->order_source !== 'manual') {
            return redirect()->route('admin.manual-sales.index')->with('error', 'Only manual offline sales can be edited here.');
        }

        if ($order->items()->whereNotNull('product_booking_id')->exists()) {
            return redirect()->route('admin.manual-sales.index')->with('error', 'This sale used reserved booking stock. Use the order adjustment flow to record a return so the booking inventory stays accurate.');
        }

        $order->load(['items.product', 'items.productSize']);
        $categories = Category::where('status', 'active')->orderBy('name', 'asc')->get();
        $products = Product::where('status', 'active')->inStockFirst()->orderByDesc('id')->with(['category', 'categories', 'comboCategory', 'sizes', 'images', 'bookings' => fn ($q) => $q->whereIn('status', ['active', 'partially_sold'])])->get();
        $geminiApiKeys = GeminiApiKey::query()->orderByDesc('is_active')->orderByDesc('id')->get();

        return view('admin.manual_sales.edit', compact('order', 'products', 'categories', 'geminiApiKeys'));
    }

    public function update(Request $request, Order $order)
    {
        if ($order->order_source !== 'manual') {
            return redirect()->route('admin.manual-sales.index')->with('error', 'Only manual offline sales can be edited here.');
        }

        if ($order->items()->whereNotNull('product_booking_id')->exists()) {
            return redirect()->route('admin.manual-sales.index')->with('error', 'This sale used reserved booking stock. It cannot be edited here because its booking history must remain intact.');
        }

        if (!$request->has('items') && $request->filled('product_size_id')) {
            $request->merge([
                'items' => [
                    [
                        'product_size_id' => $request->product_size_id,
                        'quantity' => $request->quantity,
                        'unit_price' => $request->unit_price,
                    ]
                ]
            ]);
        }

        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:20',
            'extra_phones' => 'nullable|array|max:10',
            'extra_phones.*' => 'nullable|string|max:20',
            'customer_email' => 'nullable|email|max:255',
            'house_building' => 'required|string|max:255',
            'street' => 'required|string|max:255',
            'area' => 'nullable|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'required|string|max:255',
            'state' => 'nullable|string|max:255',
            'pin_code' => 'required|string|max:10',

            'items' => 'required|array|min:1',
            'items.*.product_size_id' => 'required|exists:product_sizes,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',

            'delivery_charge' => 'nullable|numeric|min:0',
            'discount_option' => 'nullable|string|in:none,set_total,calculate_discount',
            'desired_subtotal' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|string|in:fixed,percentage',
            'discount_value' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:cash,upi,bank_transfer',
            'payment_status' => 'required|in:paid,pending',
            'sale_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $oldItems = $order->items;
        
        $nowInIst = \Carbon\Carbon::now('Asia/Kolkata');
        if (!empty($validated['sale_date'])) {
            $parsedDate = \Carbon\Carbon::parse($validated['sale_date'], 'Asia/Kolkata');
            $saleDate = $parsedDate->setTime($nowInIst->hour, $nowInIst->minute, $nowInIst->second);
        } else {
            $saleDate = $order->sale_date ?? $nowInIst;
        }

        try {
            DB::transaction(function () use ($request, $order, $oldItems, $validated, $saleDate) {
                foreach ($oldItems as $oldItem) {
                    if ($oldItem->product_size_id) {
                        $pSize = ProductSize::find($oldItem->product_size_id);
                        if ($pSize) {
                            $this->stockService->adjustStock(
                                $pSize->id,
                                $pSize->stock + $oldItem->quantity,
                                "Manual Sale Edit Restore (#{$order->order_number})",
                                auth()->user()->name
                            );
                        }
                    }
                }

                $qtyPerSize = [];
                foreach ($validated['items'] as $item) {
                    $szId = $item['product_size_id'];
                    $qtyPerSize[$szId] = ($qtyPerSize[$szId] ?? 0) + (int) $item['quantity'];
                }

                foreach ($qtyPerSize as $szId => $reqQty) {
                    $pSize = ProductSize::with('product')->findOrFail($szId);
                    if ($pSize->available_stock < $reqQty) {
                        throw new \Exception("Insufficient unbooked stock for {$pSize->product->name} (Size {$pSize->size}). Required: {$reqQty} pcs, Available: {$pSize->available_stock} pcs.");
                    }
                }

                $order->items()->delete();

                $calculatedSubtotal = 0;
                $affectedProducts = [];
                foreach ($validated['items'] as $item) {
                    $pSize = ProductSize::with('product')->findOrFail($item['product_size_id']);
                    $product = $pSize->product;
                    $unitPrice = (float) $item['unit_price'];
                    $qty = (int) $item['quantity'];
                    $itemSubtotal = $unitPrice * $qty;
                    $calculatedSubtotal += $itemSubtotal;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $product->id,
                        'product_size_id' => $pSize->id,
                        'product_name' => $product->name,
                        'size' => $pSize->size,
                        'unit_price' => $unitPrice,
                        'discount_amount' => 0.00,
                        'final_unit_price' => $unitPrice,
                        'quantity' => $qty,
                        'subtotal' => $itemSubtotal,
                    ]);

                    $this->stockService->deductStock(
                        $pSize->id,
                        $qty,
                        "Manual Sale Edit (#{$order->order_number})",
                        auth()->user()->name
                    );

                    $affectedProducts[$product->id] = $product;
                }

                $productIdsToUnbook = array_keys($affectedProducts);
                if (!empty($productIdsToUnbook)) {
                    \App\Models\Product::whereIn('id', $productIdsToUnbook)->update([
                        'is_out_of_stock' => false,
                        'booked_by' => null,
                        'booking_type' => null,
                        'booking_date' => null,
                    ]);
                }

                $discountOption = $request->input('discount_option', 'none');
                $discountAmount = 0.00;

                if ($discountOption === 'set_total' && $request->filled('desired_subtotal')) {
                    $desiredSubtotal = (float) $request->input('desired_subtotal');
                    $discountAmount = max(0, $calculatedSubtotal - $desiredSubtotal);
                } elseif ($discountOption === 'calculate_discount' && $request->filled('discount_value')) {
                    $discVal = (float) $request->input('discount_value');
                    $discType = $request->input('discount_type', 'fixed');
                    if ($discType === 'percentage') {
                        $discountAmount = round($calculatedSubtotal * ($discVal / 100), 2);
                    } else {
                        $discountAmount = $discVal;
                    }
                    $discountAmount = min($calculatedSubtotal, max(0, $discountAmount));
                } elseif ($request->filled('discount')) {
                    $discountAmount = max(0, (float) $request->input('discount'));
                }

                // Keep the original district discount even when its offer has since changed.
                $discountAmount = min($calculatedSubtotal, $discountAmount) + (float) $order->district_offer_discount;
                if ($discountAmount > $calculatedSubtotal) {
                    throw new \Exception('The edited items total cannot be less than the saved discounts.');
                }
                $shipping = (float) ($validated['delivery_charge'] ?? 0.00);

                $order->update([
                    'customer_name' => $validated['customer_name'],
                    'customer_phone' => $validated['customer_phone'],
                    'extra_phones' => Order::normalizeExtraPhones($validated['extra_phones'] ?? [], $validated['customer_phone']),
                    'customer_email' => $validated['customer_email'] ?? null,
                    'house_building' => $validated['house_building'] ?? 'Offline Store',
                    'street' => $validated['street'] ?? 'Direct Purchase',
                    // Keep the required address column non-null without adding a fake address.
                    'area' => $validated['area'] ?? '',
                    'city' => $validated['city'] ?? 'Naduvil',
                    'district' => $validated['district'] ?? 'Kannur',
                    'state' => $validated['state'] ?? 'Kerala',
                    'pin_code' => $validated['pin_code'] ?? '670582',
                    'subtotal' => $calculatedSubtotal,
                    'discount' => $discountAmount,
                    'shipping' => $shipping,
                    'payment_method' => $validated['payment_method'],
                    'payment_status' => $validated['payment_status'],
                    'sale_date' => $saleDate,
                    'notes' => $validated['notes'] ?? $order->notes,
                ]);

                $order->recalculateTotals($shipping);
            });
        } catch (\Exception $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.manual-sales.index')->with('success', "Manual Sale #{$order->order_number} updated successfully!");
    }

    public function parseAddress(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:12288',
        ]);

        $geminiKeys = Setting::getGeminiKeysOrdered();

        if (empty($geminiKeys)) {
            return response()->json([
                'success' => false,
                'message' => 'Google Gemini API Key is not configured. Please enter your Gemini API Key under Master Settings (/admin/settings) or Gemini API Keys (/admin/gemini-keys).'
            ], 422);
        }

        try {
            // The offline-sale form posts the selected file as "image".
            $filePath = $request->file('image')->getRealPath();
            $mimeType = mime_content_type($filePath) ?: 'image/jpeg';
            $fileData = file_get_contents($filePath);

            if ($fileData === false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to read uploaded address image file.'
                ], 400);
            }

            // Downscale image if too large
            if (function_exists('imagecreatefromstring')) {
                $srcImg = @imagecreatefromstring($fileData);
                if ($srcImg !== false) {
                    $width = imagesx($srcImg);
                    $height = imagesy($srcImg);
                    $maxDim = 1200;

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
                    imagejpeg($srcImg, null, 85);
                    $compressedData = ob_get_clean();
                    imagedestroy($srcImg);

                    if (!empty($compressedData)) {
                        $fileData = $compressedData;
                        $mimeType = 'image/jpeg';
                    }
                }
            }

            $base64Data = base64_encode($fileData);

            $prompt = implode("\n", [
                'You are an expert OCR and delivery address parsing AI system.',
                'Analyze this uploaded screenshot or photo (which could be a WhatsApp chat screenshot, Instagram message, order label, paper receipt, or typed address text image) to extract customer delivery address & contact details.',
                'Parse and clean all details carefully:',
                '- customer_name: Full name of the customer (person receiving the order). Do NOT include titles like Mr/Mrs unless part of name.',
                '- customer_phone: The main mobile/contact phone number with 10 digits (or standard Indian phone number). Remove spaces, dashes, or +91 prefix if clean 10-digit number can be extracted.',
                '- customer_phones: An array of EVERY customer phone number in the image (including the main one), in the order they appear. If there is only one number, return an array with that one number.',
                '- customer_email: Email address if present in text, else empty string.',
                '- house_building: House name, villa name, building/apartment name, flat number, door number, or building details.',
                '- street: Street name, road name, area name, landmark, or locality (e.g. Near Bus Stand, Main Road).',
                '- city: City, town, post office name, or village.',
                '- district: District (e.g. Kannur, Kozhikode, Ernakulam, Wayanad, Thiruvananthapuram, Palakkad, Thrissur, Malappuram, Kasaragod, Kottayam, Alappuzha, Pathanamthitta, Idukki, Kollam, etc.).',
                '- state: Indian State (e.g. Kerala, Tamil Nadu, Karnataka, etc. Default to "Kerala" if inside Kerala context or district/Pincode).',
                '- pin_code: 6-digit Indian PIN Code.',
                '- raw_text: Concise summary of raw address text extracted from image.',
                'Return ONLY a valid JSON object strictly matching this format:',
                '{"customer_name": "", "customer_phone": "", "customer_phones": [], "customer_email": "", "house_building": "", "street": "", "city": "", "district": "", "state": "Kerala", "pin_code": "", "raw_text": ""}'
            ]);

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
                    'temperature' => 0.1,
                    'maxOutputTokens' => 800,
                    'responseMimeType' => 'application/json',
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
            $curlError = '';
            $successfulModel = null;
            $loopStartTime = microtime(true);
            $lastStatus = 0;

            foreach ($geminiKeys as $currentKey) {
                $currentKey = trim((string) $currentKey);
                if (empty($currentKey)) continue;

                // Reuse the most recently successful model for this active key.
                $modelCacheKey = 'gemini_working_model_' . hash('sha256', $currentKey);
                $cachedModel = Cache::get($modelCacheKey);
                if (is_string($cachedModel) && in_array($cachedModel, $modelsToTry, true)) {
                    $modelsToTry = array_values(array_unique([$cachedModel, ...$modelsToTry]));
                }

                foreach ($modelsToTry as $model) {
                    // OCR/vision responses can take longer than a text-only Gemini call.
                    if ((microtime(true) - $loopStartTime) > 120) {
                        break 2;
                    }

                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

                    $curl = curl_init($url);
                    curl_setopt_array($curl, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/json',
                            'x-goog-api-key: ' . $currentKey,
                        ],
                        CURLOPT_CONNECTTIMEOUT => 4,
                        CURLOPT_TIMEOUT => 70,
                    ]);

                    $response = curl_exec($curl);
                    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                    $lastStatus = $status;
                    $curlError = curl_error($curl);
                    curl_close($curl);

                    if (is_string($response) && $status >= 200 && $status < 300) {
                        $successfulModel = $model;
                        Cache::put($modelCacheKey, $model, now()->addDay());
                        break 2;
                    }

                    Log::warning("Address AI model {$model} with key starting " . substr($currentKey, 0, 6) . " failed with HTTP {$status}", ['response' => mb_substr((string)$response, 0, 200)]);

                    if ($status === 429) {
                        break;
                    }
                }
            }

            if (!$successfulModel || !is_string($response)) {
                Log::error('Address AI Scanner Gemini all models/keys failed', ['status' => $status, 'error' => $curlError, 'response' => mb_substr((string)$response, 0, 300)]);

                $errMsg = 'Unable to scan address with Google Gemini AI. Please check your API key.';
                if ($lastStatus === 429) {
                    $errMsg = 'Google Gemini AI quota has been reached for the active key. Please wait for its quota to reset or select a key with available quota.';
                } elseif ($lastStatus === 503) {
                    $errMsg = 'Google Gemini AI is temporarily busy. Please try again in a moment.';
                }

                return response()->json([
                    'success' => false,
                    'message' => $errMsg
                ], in_array($lastStatus, [401, 403, 429, 503], true) ? $lastStatus : 502);
            }

            $responseData = json_decode($response, true);
            $rawText = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? null;

            if (!is_string($rawText)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid response format received from AI Vision service.'
                ], 500);
            }

            $cleanJson = $rawText;
            if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $rawText, $matches)) {
                $cleanJson = $matches[1];
            } else {
                $cleanJson = trim($cleanJson, "` \t\n\r\0\x0B");
            }

            $decoded = json_decode($cleanJson, true);

            if (!is_array($decoded)) {
                return response()->json([
                    'success' => false,
                    'message' => 'AI could not find readable address details in this screenshot. Please try a clearer screenshot.'
                ], 422);
            }

            // Clean every phone number found; the first is the main number, the rest are extra numbers.
            $rawPhones = array_merge(
                (array) ($decoded['customer_phone'] ?? []),
                (array) ($decoded['customer_phones'] ?? [])
            );
            $phones = collect($rawPhones)
                ->flatMap(fn ($p) => preg_split('/[,\/;|]+/', (string) $p))
                ->map(function ($p) {
                    $clean = preg_replace('/[^\d]/', '', $p);
                    return strlen($clean) > 10 && str_starts_with($clean, '91') ? substr($clean, 2) : $clean;
                })
                ->filter()->unique()->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'customer_name' => trim($decoded['customer_name'] ?? ''),
                    'customer_phone' => $phones->first() ?? '',
                    'extra_phones' => $phones->slice(1)->values()->all(),
                    'customer_email' => trim($decoded['customer_email'] ?? ''),
                    'house_building' => trim($decoded['house_building'] ?? ''),
                    'street' => trim($decoded['street'] ?? ''),
                    'city' => trim($decoded['city'] ?? ''),
                    'district' => trim($decoded['district'] ?? ''),
                    'state' => trim($decoded['state'] ?? 'Kerala'),
                    'pin_code' => trim($decoded['pin_code'] ?? ''),
                    'raw_text' => trim($decoded['raw_text'] ?? ''),
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error('AI address parse error', ['exception' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred during AI analysis: ' . $e->getMessage()
            ], 500);
        }
    }
}
