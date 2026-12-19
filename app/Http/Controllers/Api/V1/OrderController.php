<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Services\ActivityLogger;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    private const DEFAULT_PER_PAGE = 20;

    private const UNPAGINATED_LIMIT = 100;

    /**
     * List orders
     *
     * @group Orders
     *
     * @authenticated
     *
     * When `page` or `per_page` is sent, the response is a Laravel paginator object (`data`, `current_page`, `last_page`, `total`, ...).
     * Without them, a plain array of the latest orders (capped at 100) is returned.
     *
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Items per page (1-100, default 20). Example: 20
     * @queryParam status string Filter by status (baru/diproses/siap/selesai/dibatalkan). Example: selesai
     * @queryParam start_date string Inclusive start date (Y-m-d, restaurant local time). Example: 2026-11-01
     * @queryParam end_date string Inclusive end date (Y-m-d, restaurant local time). Example: 2026-11-30
     *
     * @response 200 [{"id":1,"order_number":"ORD-20260101-ABC123","order_type":"delivery","order_status":"baru","subtotal":50000,"discount":0,"tax":0,"total":50000,"customer_name":"John","customer_phone":"08123456789","order_items":[{"id":1,"menu_item_id":1,"quantity":2,"price":25000,"subtotal":50000,"notes":null,"menu_item":{"id":1,"name":"Nasi Goreng","price":25000}}],"payments":[]}]
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $query = Order::with(['orderItems.menuItem', 'payments'])
            ->where('customer_id', auth()->id())
            ->when($validated['status'] ?? null, fn ($query, string $status) => $query->where('order_status', $status))
            ->when($validated['start_date'] ?? null, fn ($query, string $date) => $query->where('created_at', '>=', LocalDate::startOfDayUtc($date)))
            ->when($validated['end_date'] ?? null, fn ($query, string $date) => $query->where('created_at', '<=', LocalDate::endOfDayUtc($date)))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->hasAny(['page', 'per_page'])) {
            return response()->json(
                $query->paginate($validated['per_page'] ?? self::DEFAULT_PER_PAGE)->withQueryString()
            );
        }

        return response()->json($query->limit(self::UNPAGINATED_LIMIT)->get());
    }

    /**
     * Create order
     *
     * @group Orders
     *
     * @authenticated
     *
     * @bodyParam order_type string required Order type (dine-in/delivery/pickup). Example: delivery
     * @bodyParam restaurant_table_id integer required if order_type=dine-in Table ID. Example: 1
     * @bodyParam items array required Array of order items.
     * @bodyParam items.*.menu_item_id integer required Menu item ID. Example: 1
     * @bodyParam items.*.quantity integer required Quantity. Example: 2
     * @bodyParam items.*.notes string Optional notes for this item.
     * @bodyParam customer_name string required Customer name. Example: John Doe
     * @bodyParam customer_phone string Optional customer phone number. Example: 08123456789
     * @bodyParam delivery_address string required if order_type=delivery. Example: Jl. Merdeka No. 10
     * @bodyParam discount numeric Discount amount. Example: 5000
     * @bodyParam notes string Optional order notes.
     *
     * @response 201 {"id":1,"order_number":"ORD-20260101-ABC123","order_type":"delivery","order_status":"baru","subtotal":50000,"discount":5000,"tax":0,"total":45000,"customer_name":"John Doe","customer_phone":"08123456789","order_items":[{"id":1,"menu_item_id":1,"quantity":2,"price":25000,"subtotal":50000,"menu_item":{"id":1,"name":"Nasi Goreng","price":25000}}]}
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_type' => ['required', 'string', 'in:dine-in,delivery,pickup'],
            'restaurant_table_id' => ['nullable', 'required_if:order_type,dine-in', 'exists:restaurant_tables,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required', 'exists:menu_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'delivery_address' => ['required_if:order_type,delivery', 'string', 'max:500'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($validated['order_type'] === 'dine-in') {
            $table = RestaurantTable::findOrFail($validated['restaurant_table_id']);
            if ($table->status === TableStatus::Kosong) {
                $table->update(['status' => TableStatus::Terisi]);
            }
        }

        $discount = (float) ($validated['discount'] ?? 0);
        $additionalCost = $request->user()->applicableAdditionalCost();
        $additionalCostRate = $additionalCost?->rate !== null ? (float) $additionalCost->rate : 0;

        $order = Order::create([
            'customer_id' => auth()->id(),
            'created_by' => $request->user()->isCustomer() ? null : auth()->id(),
            'restaurant_table_id' => $validated['restaurant_table_id'] ?? null,
            'channel' => OrderChannel::Mobile,
            'order_type' => OrderType::from($validated['order_type']),
            'order_status' => OrderStatus::Baru,
            'subtotal' => 0,
            'discount' => $discount,
            'additional_cost_id' => $additionalCost?->id,
            'additional_cost_name' => $additionalCost?->name,
            'additional_cost_rate' => $additionalCostRate > 0 ? $additionalCostRate : null,
            'additional_cost' => 0,
            'tax' => 0,
            'total' => 0,
            'notes' => $validated['notes'] ?? null,
            'delivery_address' => $validated['delivery_address'] ?? null,
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'] ?? null,
        ]);

        $subtotal = 0;

        foreach ($validated['items'] as $item) {
            $menuItem = MenuItem::findOrFail($item['menu_item_id']);
            $unitPrice = $menuItem->priceForOrderType($validated['order_type']);
            $itemSubtotal = $unitPrice * $item['quantity'];

            OrderItem::create([
                'order_id' => $order->id,
                'menu_item_id' => $menuItem->id,
                'quantity' => $item['quantity'],
                'price' => $unitPrice,
                'subtotal' => $itemSubtotal,
                'notes' => $item['notes'] ?? null,
            ]);

            $subtotal += $itemSubtotal;
        }

        $afterDiscount = max(0, $subtotal - $discount);
        $additionalCostAmount = $additionalCostRate > 0 ? round($afterDiscount * ($additionalCostRate / 100), 2) : 0;
        $total = $afterDiscount + $additionalCostAmount;

        $order->update([
            'subtotal' => $subtotal,
            'additional_cost_id' => $additionalCost?->id,
            'additional_cost_name' => $additionalCost?->name,
            'additional_cost_rate' => $additionalCostRate > 0 ? $additionalCostRate : null,
            'additional_cost' => $additionalCostAmount,
            'tax' => 0,
            'total' => $total,
        ]);

        ActivityLogger::log('order.created', 'Membuat order #'.$order->order_number.' via mobile', $order, [
            'order_type' => $order->order_type->value,
            'total' => (float) $order->total,
        ]);

        return response()->json($order->load('orderItems.menuItem'), 201);
    }

    /**
     * Show order detail
     *
     * @group Orders
     *
     * @authenticated
     *
     * @urlParam order integer required Order ID.
     *
     * @response 200 {"id":1,"order_number":"ORD-20260101-ABC123","order_type":"delivery","order_status":"baru","subtotal":50000,"discount":0,"tax":0,"total":50000,"order_items":[{"id":1,"menu_item_id":1,"quantity":2,"price":25000,"subtotal":50000,"menu_item":{"id":1,"name":"Nasi Goreng","price":25000}}],"payments":[]}
     */
    public function show(Order $order): JsonResponse
    {
        if ($order->customer_id !== auth()->id()) {
            abort(403);
        }

        return response()->json($order->load(['orderItems.menuItem', 'payments', 'restaurantTable']));
    }

    /**
     * Update order status (progress transaction)
     *
     * @group Orders
     *
     * @authenticated
     *
     * @urlParam order integer required Order ID.
     *
     * @bodyParam status string required New status (baru/diproses/siap/selesai/dibatalkan). Example: diproses
     *
     * @response 200 {"id":1,"order_number":"ORD-20260101-ABC123","order_status":"diproses","order_items":[],"restaurant_table":{"id":1,"table_number":"T01","capacity":4,"status":"terisi"}}
     */
    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:baru,diproses,siap,selesai,dibatalkan'],
        ]);

        $order->update(['order_status' => OrderStatus::from($validated['status'])]);

        ActivityLogger::log('order.status_updated', 'Mengubah status order #'.$order->order_number.' ke "'.$order->order_status->value.'" (mobile)', $order);

        if (in_array($validated['status'], ['selesai', 'dibatalkan']) && $order->restaurant_table_id) {
            $hasActiveOrders = Order::where('restaurant_table_id', $order->restaurant_table_id)
                ->whereIn('order_status', ['baru', 'diproses', 'siap'])
                ->exists();

            if (! $hasActiveOrders) {
                RestaurantTable::where('id', $order->restaurant_table_id)
                    ->update(['status' => TableStatus::Kosong]);
            }
        }

        return response()->json($order->load(['orderItems.menuItem', 'restaurantTable']));
    }
}
