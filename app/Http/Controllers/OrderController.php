<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\CustomerNotification;
use App\Models\OrderItem;
use App\Http\Resources\OrderResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    // CUSTOMER: VIEW OWN ORDERS
    public function index(Request $request)
    {
        return OrderResource::collection(
            $request->user()
                ->orders()
                ->with(['customer', 'items.product'])
                ->latest()
                ->get()
        );
    }

    // CUSTOMER: PLACE ORDER
    public function store(Request $request)
    {
        $validated = $request->validate([
    'fulfillment_type' => 'required|in:Delivery,Pickup',
    'shipping_address' => 'nullable|required_if:fulfillment_type,Delivery|string',
    'payment_method' => 'required|string|max:255',
    'coupon_code' => 'nullable|string|max:50',
    'items' => 'required|array|min:1',
    'items.*.product_id' => 'required|integer|exists:product,id',
    'items.*.quantity' => 'required|integer|min:1',
]);

        $customer = $request->user();

        if (!$customer) {
            return response()->json([
                'message' => 'Customer is not authenticated.',
            ], 401);
        }

        $order = DB::transaction(function () use ($validated, $customer) {

            $subtotal = 0;
            $orderItems = [];

            foreach ($validated['items'] as $item) {
                $product = Product::findOrFail($item['product_id']);

                $quantity = $item['quantity'];
                $unitPrice = (float) $product->price;

                $subtotal += $unitPrice * $quantity;

                $orderItems[] = [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                ];
            }

            $couponCode = strtoupper(trim($validated['coupon_code'] ?? ''));

            // Default delivery fee
            $shippingFee = $validated['fulfillment_type'] === 'Pickup' ? 0 : 50;
            $discountAmount = 0;

            // Coupon validation and calculation
            if ($couponCode !== '') {

                switch ($couponCode) {

                    case 'WELCOME150':
                        if ($subtotal < 1000) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'coupon_code' => 'Minimum spend for this coupon is ₱1,000.',
                            ]);
                        }

                        $discountAmount = min(150, $subtotal);
                        break;

                    case 'SAVE10':
                        if ($subtotal < 1000) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'coupon_code' => 'Minimum spend for this coupon is ₱1,000.',
                            ]);
                        }

                        $discountAmount = min($subtotal * 0.10, 1500);
                        break;

                    case 'SAVE12':
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'coupon_code' => 'This coupon has already expired.',
                        ]);

                    case 'SAVE25':
                        if ($subtotal < 50) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'coupon_code' => 'Minimum spend for this coupon is ₱50.',
                            ]);
                        }

                        if (now()->greaterThan(
                            \Carbon\Carbon::parse('2026-11-18 23:59:59')
                        )) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'coupon_code' => 'This coupon has expired.',
                            ]);
                        }

                        $discountAmount = min($subtotal * 0.25, 50);
                        break;

                    case 'FREESHIP':
                        if ($subtotal < 150) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'coupon_code' => 'Minimum spend for free shipping is ₱150.',
                            ]);
                        }

                        $shippingFee = 0;
                        break;

                    default:
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'coupon_code' => 'Invalid coupon code.',
                        ]);
                }
            }

            $tax = 0;
            $grandTotal = max(0, $subtotal + $shippingFee + $tax - $discountAmount);

            $order = Order::create([
    'customer_id' => $customer->id,
    'order_date' => now()->toDateString(),
    'total_amount' => $grandTotal,

    'fulfillment_type' => $validated['fulfillment_type'],
    'shipping_address' => $validated['fulfillment_type'] === 'Delivery'
        ? $validated['shipping_address']
        : 'Store Pickup',

    'payment_status' => $validated['payment_method'] === 'GCash'
        ? 'paid'
        : 'pending',
    'order_status' => 'Pending',
    'contact_number' => $customer->contact_number,
    'subtotal' => $subtotal,
    'shipping_fee' => $shippingFee,
    'tax' => $tax,
    'grand_total' => $grandTotal,
    'payment_method' => $validated['payment_method'],
    'coupon_code' => $couponCode ?: null,
    'discount_amount' => $discountAmount,
]);

            $order->items()->createMany($orderItems);

            // CUSTOMER NOTIFICATION: ORDER RECEIVED
            CustomerNotification::create([
                'customer_id' => $customer->id,
                'order_id' => $order->id,
                'order_update' => 'Order Received',
                'admin_message' => 'Your order has been successfully placed and is waiting for processing.',
                'sent_date' => now(),
            ]);

            return $order;
        });

        return (new OrderResource(
            $order->load(['customer', 'items.product'])
        ))->response()->setStatusCode(201);
    }

    // CUSTOMER: VIEW ONE ORDER
    public function show(Request $request, $id)
    {
        $order = $request->user()
            ->orders()
            ->with(['customer', 'items.product'])
            ->findOrFail($id);

        return new OrderResource($order);
    }

    // UPDATE ORDER
    public function update(Request $request, Order $order)
    {
        $validated = $request->validate([
            'customer_id' => 'sometimes|exists:customer,id',
            'order_date' => 'sometimes|nullable|date',
            'total_amount' => 'sometimes|numeric|min:0',
            'shipping_address' => 'sometimes|nullable|string',
            'payment_status' => 'sometimes|string',
            'order_status' => 'sometimes|in:Pending,Processing,Packed,Shipped,Delivered,Cancelled',
            'tracking_number' => 'sometimes|nullable|string|max:255',
            'contact_number' => 'sometimes|nullable|string',
            'subtotal' => 'sometimes|numeric|min:0',
            'shipping_fee' => 'sometimes|numeric|min:0',
            'tax' => 'sometimes|numeric|min:0',
            'grand_total' => 'sometimes|numeric|min:0',
            'payment_method' => 'sometimes|nullable|string',
        ]);

        $order->update($validated);

        if (isset($validated['order_status'])) {
            $status = $validated['order_status'];

            if ($status === 'Shipped' && !$order->shipped_at) {
                $order->shipped_at = now();
            }

            if ($status === 'Delivered' && !$order->delivered_at) {
                $order->delivered_at = now();
            }

            if ($status === 'Cancelled' && !$order->cancelled_at) {
                $order->cancelled_at = now();
            }

            $order->save();
        }

        return new OrderResource(
            $order->load(['customer', 'items.product'])
        );
    }

    // CUSTOMER: CANCEL ORDER
    public function cancel(Request $request, $id)
    {
        $order = $request->user()
            ->orders()
            ->findOrFail($id);

        if (in_array($order->order_status, [
            'Packed',
            'Shipped',
            'Delivered',
            'Cancelled'
        ])) {
            return response()->json([
                'message' => 'This order can no longer be cancelled.',
            ], 422);
        }

        DB::transaction(function () use ($order) {

            $order->update([
                'order_status' => 'Cancelled',
                'cancelled_at' => now(),
            ]);

            // CUSTOMER NOTIFICATION: CANCELLATION
            CustomerNotification::create([
                'customer_id' => $order->customer_id,
                'order_id' => $order->id,
                'order_update' => 'Cancellation Confirmed',
                'admin_message' => 'Your order has been successfully cancelled.',
                'sent_date' => now(),
            ]);
        });

        return response()->json([
            'message' => 'Order cancelled successfully.',
            'data' => new OrderResource(
                $order->load(['customer', 'items.product'])
            ),
        ]);
    }

    // DELETE ORDER
    public function destroy(Order $order)
    {
        $order->delete();

        return response()->json([
            'message' => 'Order deleted successfully'
        ]);
    }

    // ADMIN: VIEW ALL CUSTOMER ORDERS
    public function adminIndex()
    {
        return OrderResource::collection(
            Order::with(['customer', 'items.product'])
                ->latest()
                ->get()
        );
    }

    // ADMIN: UPDATE ORDER STATUS
    public function adminUpdateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'order_status' => 'required|in:Pending,Processing,Packed,Ready for Pickup,Shipped,Delivered,Cancelled',
        ]);

        $status = $validated['order_status'];
        // Prevent incorrect fulfillment statuses.
if (
    $order->fulfillment_type === 'Pickup' &&
    $status === 'Shipped'
) {
    return response()->json([
        'message' => 'Store Pickup orders cannot be marked as Shipped.',
    ], 422);
}

if (
    $order->fulfillment_type === 'Delivery' &&
    $status === 'Ready for Pickup'
) {
    return response()->json([
        'message' => 'Home Delivery orders cannot be marked as Ready for Pickup.',
    ], 422);
}
        $previousStatus = $order->order_status;
        // UPDATE PAYMENT STATUS
if (strtolower($status) === 'cancelled') {
    $order->payment_status = 'Cancelled';
} elseif (
    strtolower($order->payment_method) === 'cash on delivery' &&
    strtolower($status) === 'delivered'
) {
    $order->payment_status = 'Paid';
}

        if (strtolower($order->payment_method) === 'cash on delivery') {
        if (strtolower($status) === 'delivered') {
            $order->payment_status = 'Paid';
        } elseif (strtolower($status) === 'cancelled') {
            $order->payment_status = 'Cancelled';
    }

}

        

        // Prevent changing an already cancelled order.
        if ($previousStatus === 'Cancelled') {
            return response()->json([
                'message' => 'This order has already been cancelled and cannot be changed.',
            ], 422);
        }

        // Check if this is the first time the order becomes Delivered.
        $firstDelivery = $status === 'Delivered'
            && $previousStatus !== 'Delivered';

        // Avoid duplicate notifications if the status did not change.
        $statusChanged = $previousStatus !== $status;

        DB::transaction(function () use (
            $order,
            $status,
            $firstDelivery,
            $statusChanged
        ) {
            $order->order_status = $status;

            if ($status === 'Shipped' && !$order->shipped_at) {
                $order->shipped_at = now();
            }

            if ($status === 'Delivered' && !$order->delivered_at) {
                $order->delivered_at = now();
            }

            if ($status === 'Cancelled' && !$order->cancelled_at) {
                $order->cancelled_at = now();
            }

            $order->save();

            // Increase sold count only on first delivery.
            if ($firstDelivery) {
                $orderItems = OrderItem::with('product')
                    ->where('order_id', $order->id)
                    ->get();

                foreach ($orderItems as $item) {
                    if ($item->product) {
                        $item->product->increment(
                            'sold',
                            $item->quantity
                        );
                    }
                }
            }

            // Create customer notification only when status changes.
            if ($statusChanged) {
                $notifications = [
                    'Pending' => [
                        'title' => 'Order Confirmed',
                        'message' => 'Your order has been confirmed and is waiting to be prepared.',
                    ],
                    'Processing' => [
                        'title' => 'Preparing Your Order',
                        'message' => 'The seller is now preparing your order.',
                    ],
                    'Packed' => [
                        'title' => 'Order Packed',
                        'message' => 'Your order has been packed and is ready for the next step.',
                    ],
                    'Ready for Pickup' => [
                        'title' => 'Ready for Pickup',
                        'message' => 'Your order is ready for pickup.',
                    ],
                    'Shipped' => [
                        'title' => 'Out for Delivery',
                        'message' => 'Your order is on its way!',
                    ],
                    'Delivered' => [
                        'title' => 'Order Delivered',
                        'message' => 'Your order has been successfully delivered. Thank you for shopping with us!',
                    ],
                    'Cancelled' => [
                        'title' => 'Order Cancelled',
                        'message' => 'Your order has been cancelled by the seller.',
                    ],
                ];

                if (isset($notifications[$status])) {
                    CustomerNotification::create([
                        'customer_id' => $order->customer_id,
                        'order_id' => $order->id,
                        'order_update' => $notifications[$status]['title'],
                        'admin_message' => $notifications[$status]['message'],
                        'sent_date' => now(),
                    ]);
                }
            }
        });

        return new OrderResource(
            $order->load(['customer', 'items.product'])
        );
    }
}
