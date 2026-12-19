<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\TableStatus;
use App\Enums\UserRole;
use App\Models\AdditionalCost;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ExcelExport;
use App\Support\LocalDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class ReportController extends Controller
{
    public function sales(Request $request): InertiaResponse
    {
        $period = $request->get('period', 'daily');
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);
        $status = $request->get('status');
        $isKasir = auth()->user()->isKasir();
        $userId = $isKasir ? null : ($request->integer('user_id') ?: null);

        $query = Order::whereBetween('created_at', [$startDate, $endDate]);

        if ($isKasir) {
            $query->forKasir(auth()->id());
        }

        if ($userId) {
            $query->forKasir($userId);
        }

        if ($status) {
            $query->where('order_status', $status);
        }

        $orders = $query->with(['restaurantTable', 'createdBy'])->orderBy('created_at', 'desc')->paginate(20)->withQueryString();

        $revenueQuery = (clone $query);

        if (! $status) {
            $revenueQuery->where('order_status', '!=', 'dibatalkan');
        }

        $totalRevenue = $revenueQuery->sum('total');
        $totalOrders = $query->count();

        return Inertia::render('Reports/Sales', [
            'orders' => $orders,
            'totalRevenue' => (float) $totalRevenue,
            'totalOrders' => $totalOrders,
            'users' => $isKasir ? [] : User::where('role', '!=', UserRole::Customer)->orderBy('name')->get(['id', 'name', 'role']),
            'filters' => [
                'period' => $period,
                'start_date' => LocalDate::toDateString($startDate),
                'end_date' => LocalDate::toDateString($endDate),
                'status' => $status,
                'user_id' => $userId,
            ],
        ]);
    }

    public function show(Order $order): InertiaResponse
    {
        $order->load(['orderItems.menuItem.category', 'payments', 'restaurantTable', 'createdBy', 'customer']);

        return Inertia::render('Reports/SalesDetail', [
            'order' => $order,
        ]);
    }

    public function updateOrder(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'order_status' => ['required', 'string', 'in:baru,diproses,siap,selesai,dibatalkan'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:500'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'additional_cost_id' => ['nullable', 'integer', 'exists:additional_costs,id'],
        ]);

        $additionalCost = $validated['additional_cost_id'] ?? null ? AdditionalCost::find($validated['additional_cost_id']) : null;

        $wasNotCompleted = $order->order_status !== OrderStatus::Selesai;

        $order->update([
            'order_status' => OrderStatus::from($validated['order_status']),
            'customer_name' => $validated['customer_name'] ?? $order->customer_name,
            'customer_phone' => $validated['customer_phone'] ?? $order->customer_phone,
            'discount' => $validated['discount'] ?? $order->discount,
            'additional_cost_id' => $additionalCost?->id,
            'additional_cost_name' => $additionalCost?->name,
            'additional_cost_rate' => $additionalCost?->rate,
            'notes' => $validated['notes'] ?? $order->notes,
        ]);

        if ($wasNotCompleted && $validated['order_status'] === 'selesai') {
            $order->mutateStock();
        }

        $order->recalculateTotals();

        if ($order->restaurant_table_id && in_array($validated['order_status'], ['selesai', 'dibatalkan'])) {
            $this->freeTableIfNoActiveOrders($order->restaurant_table_id, $order->id);
        }

        ActivityLogger::log('sales.updated', 'Mengupdate order #'.$order->order_number, $order, [
            'order_status' => $order->order_status->value,
            'total' => (float) $order->total,
        ]);

        return redirect()->route('reports.sales', request()->only(['start_date', 'end_date']))
            ->with('success', 'Order #'.$order->order_number.' berhasil diperbarui.');
    }

    public function destroy(Order $order): RedirectResponse
    {
        $tableId = $order->restaurant_table_id;
        $orderNumber = $order->order_number;

        $order->orderItems()->delete();
        $order->payments()->delete();
        $order->delete();

        if ($tableId) {
            $this->freeTableIfNoActiveOrders($tableId, $order->id);
        }

        ActivityLogger::log('sales.deleted', 'Menghapus order #'.$orderNumber);

        return redirect()->route('reports.sales', request()->only(['start_date', 'end_date']))
            ->with('success', 'Order #'.$order->order_number.' berhasil dihapus.');
    }

    private function freeTableIfNoActiveOrders(int $tableId, int $excludeOrderId): void
    {
        $hasActiveOrders = Order::where('restaurant_table_id', $tableId)
            ->where('id', '!=', $excludeOrderId)
            ->whereIn('order_status', ['baru', 'diproses', 'siap'])
            ->exists();

        if (! $hasActiveOrders) {
            RestaurantTable::where('id', $tableId)->update(['status' => TableStatus::Kosong]);
        }
    }

    public function popularMenu(Request $request): InertiaResponse
    {
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);

        $popularItems = MenuItem::with('category')
            ->withCount(['orderItems as total_orders' => function ($query) use ($startDate, $endDate) {
                $query->whereHas('order', function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate])
                        ->where('order_status', '!=', 'dibatalkan');
                });
            }])
            ->withSum(['orderItems as total_qty' => function ($query) use ($startDate, $endDate) {
                $query->whereHas('order', function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('created_at', [$startDate, $endDate])
                        ->where('order_status', '!=', 'dibatalkan');
                });
            }], 'quantity')
            ->orderBy('total_orders', 'desc')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Reports/PopularMenu', [
            'popularItems' => $popularItems,
            'filters' => [
                'start_date' => LocalDate::toDateString($startDate),
                'end_date' => LocalDate::toDateString($endDate),
            ],
        ]);
    }

    public function tables(Request $request): InertiaResponse
    {
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);

        $tableUsage = RestaurantTable::withCount(['orders' => function ($query) use ($startDate, $endDate) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        }])->orderBy('table_number')->get();

        return Inertia::render('Reports/Tables', [
            'tableUsage' => $tableUsage,
            'filters' => [
                'start_date' => LocalDate::toDateString($startDate),
                'end_date' => LocalDate::toDateString($endDate),
            ],
        ]);
    }

    public function exportSales(Request $request): Response
    {
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);

        $orders = Order::whereBetween('created_at', [$startDate, $endDate])
            ->when($request->get('status'), fn ($query) => $query->where('order_status', $request->get('status')))
            ->when(auth()->user()->isKasir(), fn ($query) => $query->forKasir(auth()->id()))
            ->when(! auth()->user()->isKasir() && $request->integer('user_id'), fn ($query) => $query->forKasir($request->integer('user_id')))
            ->with('createdBy')
            ->orderBy('created_at', 'desc')
            ->get();

        $excel = new ExcelExport;
        $excel->addRow(['Order #', 'Tanggal', 'Tipe', 'Channel', 'Status', 'User', 'Total']);
        foreach ($orders as $order) {
            $excel->addRow([
                $order->order_number,
                LocalDate::toDateTimeString($order->created_at),
                $order->order_type->label(),
                $order->channel->value,
                $order->order_status->label(),
                $order->createdBy?->name ?? '-',
                number_format($order->total, 0, ',', '.'),
            ]);
        }

        return $excel->download('laporan-penjualan-'.now()->format('Ymd').'.xlsx');
    }

    public function exportPopularMenu(Request $request): Response
    {
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);

        $items = MenuItem::withCount(['orderItems as total_orders' => function ($query) use ($startDate, $endDate) {
            $query->whereHas('order', function ($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate])
                    ->where('order_status', '!=', 'dibatalkan');
            });
        }])->orderBy('total_orders', 'desc')->get();

        $excel = new ExcelExport;
        $excel->addRow(['Menu', 'Kategori', 'Total Order']);
        foreach ($items as $item) {
            $excel->addRow([
                $item->name,
                $item->category?->name ?? '-',
                (string) $item->total_orders,
            ]);
        }

        return $excel->download('laporan-menu-terlaris-'.now()->format('Ymd').'.xlsx');
    }

    public function exportTables(Request $request): Response
    {
        [$startDate, $endDate] = LocalDate::rangeFromRequest($request);

        $tableUsage = RestaurantTable::withCount(['orders' => function ($query) use ($startDate, $endDate) {
            $query->whereBetween('created_at', [$startDate, $endDate]);
        }])->orderBy('table_number')->get();

        $excel = new ExcelExport;
        $excel->addRow(['Meja', 'Kapasitas', 'Status', 'Total Order']);
        foreach ($tableUsage as $table) {
            $excel->addRow([
                $table->table_number,
                (string) $table->capacity,
                $table->status->label(),
                (string) $table->orders_count,
            ]);
        }

        return $excel->download('laporan-meja-'.now()->format('Ymd').'.xlsx');
    }
}
