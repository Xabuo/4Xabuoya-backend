<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\ProductResource;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index()
    {
        $products = Product::with('category')
            ->withAvg('reviews', 'score')
            ->get();

        return ProductResource::collection($products);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:category,id',
            'product_name' => 'required|string|max:255',
            'product_description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'stock_level' => 'required|integer|min:0',
            'image_url' => 'nullable|string',
            'product_review' => 'nullable|string',
            'rating' => 'nullable|numeric|min:0|max:5',
        ]);

        $product = Product::create($validated);

        return (new ProductResource($product))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Product $product)
    {
        $product->load('category')
            ->loadAvg('reviews', 'score');

        return new ProductResource($product);
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'category_id' => 'sometimes|exists:category,id',
            'product_name' => 'sometimes|string|max:255',
            'product_description' => 'sometimes|nullable|string',
            'price' => 'sometimes|numeric|min:0',
            'stock_level' => 'sometimes|integer|min:0',
            'image_url' => 'sometimes|nullable|string',
            'product_review' => 'sometimes|nullable|string',
            'rating' => 'sometimes|nullable|numeric|min:0|max:5',
        ]);

        $product->update($validated);

        return new ProductResource($product);
    }

    public function destroy(Product $product)
    {
        $product->delete();

        return response()->json([
            'message' => 'Product deleted successfully'
        ]);
    }

    
    public function bestSellers()
    {
        $bestSellers = OrderItem::select(
                'product_id',
                DB::raw('SUM(order_item.quantity) as total_sold')
            )
            ->whereHas('order', function ($query) {
                $query->where('order_status', 'Delivered');
            })
            ->groupBy('product_id')
            ->orderByDesc('total_sold')
            ->with([
                'product.category',
                'product.reviews',
            ])
            ->take(10)
            ->get()
            ->filter(function ($item) {
                return $item->product !== null;
            })
            ->map(function ($item) {
                $product = $item->product;

                $product->sold = (int) $item->total_sold;
                $product->loadAvg('reviews', 'score');

                return $product;
            })
            ->values();

        return ProductResource::collection($bestSellers);
    }
}