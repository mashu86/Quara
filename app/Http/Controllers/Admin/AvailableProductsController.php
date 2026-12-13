<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class AvailableProductsController extends Controller
{
    public function index()
    {
        // Active, not sold out, with pieces left after reserved and booked stock (same rule as the shop's SOLD OUT badge).
        $products = Product::query()
            ->where('status', 'active')
            ->where('is_out_of_stock', false)
            ->where(fn ($q) => $q->whereNull('booked_by')->orWhereRaw("TRIM(booked_by) = ''"))
            ->select('products.id', 'products.category_id', 'products.price', 'products.final_price')
            ->selectRaw("
                (SELECT COALESCE(SUM(stock - COALESCE(reserved_stock, 0)), 0) FROM product_sizes WHERE product_sizes.product_id = products.id)
                - (SELECT COALESCE(SUM(quantity - sold_quantity), 0) FROM product_bookings
                   WHERE product_bookings.product_id = products.id AND product_bookings.status IN ('active', 'partially_sold'))
                AS available_units
            ")
            ->having('available_units', '>', 0)
            ->get();

        $pivotCategories = DB::table('category_product')
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'category_id'])
            ->groupBy('product_id');

        $stats = [];
        $totalValue = 0;
        foreach ($products as $product) {
            $unitPrice = (float) ($product->final_price ?: $product->price);
            $units = (int) $product->available_units;
            $value = $unitPrice * $units;
            $totalValue += $value;

            $categoryIds = collect($pivotCategories->get($product->id, []))->pluck('category_id')
                ->push($product->category_id)->filter()->unique();

            foreach ($categoryIds->isEmpty() ? [0] : $categoryIds as $categoryId) {
                $stats[$categoryId]['products'] = ($stats[$categoryId]['products'] ?? 0) + 1;
                $stats[$categoryId]['units'] = ($stats[$categoryId]['units'] ?? 0) + $units;
                $stats[$categoryId]['value'] = ($stats[$categoryId]['value'] ?? 0) + $value;
            }
        }

        $categories = Category::whereIn('id', array_keys($stats))->get()->keyBy('id');
        $cards = collect($stats)->map(function ($stat, $categoryId) use ($categories) {
            $category = $categories->get($categoryId);
            $isCombo = $category && $category->is_offer_category && $category->offer_type === 'combo';

            return [
                'id' => $categoryId ?: null,
                'name' => $category->name ?? 'Uncategorized',
                'products' => $stat['products'],
                'units' => $stat['units'],
                'value' => round($stat['value'], 2),
                'offer_count' => $isCombo ? $category->min_count : null,
                'offer_amount' => $isCombo ? $category->combo_price : null,
            ];
        })->sortByDesc('value')->values();

        return view('admin.available_products.index', [
            'cards' => $cards,
            'totalProducts' => $products->count(),
            'totalUnits' => (int) $products->sum('available_units'),
            'totalValue' => $totalValue,
        ]);
    }
}
