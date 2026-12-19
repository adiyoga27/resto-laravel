<?php

use App\Models\Order;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('admin can filter sales report by status', function () {
    $admin = User::factory()->admin()->create();
    Order::factory()->create(['order_status' => 'selesai']);
    Order::factory()->create(['order_status' => 'dibatalkan']);
    Order::factory()->create(['order_status' => 'baru']);

    $this->actingAs($admin)
        ->get(route('reports.sales', ['status' => 'selesai']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->has('orders.data', 1)
            ->where('orders.data.0.order_status', 'selesai')
            ->where('filters.status', 'selesai')
            ->where('totalOrders', 1));
});

test('sales report without status filter shows all statuses', function () {
    $admin = User::factory()->admin()->create();
    Order::factory()->create(['order_status' => 'selesai']);
    Order::factory()->create(['order_status' => 'dibatalkan']);
    Order::factory()->create(['order_status' => 'diproses']);

    $this->actingAs($admin)
        ->get(route('reports.sales'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->has('orders.data', 3)
            ->where('totalOrders', 3));
});

test('sales export respects the status filter', function () {
    $admin = User::factory()->admin()->create();
    Order::factory()->create(['order_status' => 'selesai']);
    Order::factory()->create(['order_status' => 'dibatalkan']);

    $this->actingAs($admin)
        ->get(route('reports.sales.export', ['status' => 'dibatalkan']))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

test('admin can filter sales report by user to see their revenue', function () {
    $admin = User::factory()->admin()->create();
    $kasirA = User::factory()->create(['role' => 'kasir']);
    $kasirB = User::factory()->create(['role' => 'kasir']);
    Order::factory()->create(['created_by' => $kasirA->id, 'order_status' => 'selesai', 'total' => 50000]);
    Order::factory()->create(['created_by' => $kasirA->id, 'order_status' => 'selesai', 'total' => 25000]);
    Order::factory()->create(['created_by' => $kasirB->id, 'order_status' => 'selesai', 'total' => 90000]);

    $this->actingAs($admin)
        ->get(route('reports.sales', ['user_id' => $kasirA->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->has('orders.data', 2)
            ->where('totalOrders', 2)
            ->where('totalRevenue', 75000)
            ->where('filters.user_id', $kasirA->id)
            ->has('users'));
});

test('kasir cannot use user filter to see other users sales', function () {
    $kasirA = User::factory()->create(['role' => 'kasir']);
    $kasirB = User::factory()->create(['role' => 'kasir']);
    Order::factory()->create(['created_by' => $kasirA->id]);
    Order::factory()->create(['created_by' => $kasirB->id]);

    $this->actingAs($kasirA)
        ->get(route('reports.sales', ['user_id' => $kasirB->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 1)
            ->where('orders.data.0.created_by.id', $kasirA->id)
            ->has('users', 0));
});

test('sales report pagination links keep the active filters', function () {
    $admin = User::factory()->admin()->create();
    Order::factory()->count(21)->create(['order_status' => 'selesai', 'created_at' => '2026-12-18 10:00:00']);

    $this->actingAs($admin)
        ->get(route('reports.sales', ['start_date' => '2026-12-18', 'end_date' => '2026-12-18', 'status' => 'selesai']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->where('orders.next_page_url', fn (string $url) => str_contains($url, 'start_date=2026-12-18')
                && str_contains($url, 'end_date=2026-12-18')
                && str_contains($url, 'status=selesai')
                && str_contains($url, 'page=2')));
});

test('sales report date filter uses the local timezone day boundaries', function () {
    config(['app.local_timezone' => 'Asia/Makassar']);
    $admin = User::factory()->admin()->create();
    $insideStart = Order::factory()->create(['created_at' => '2026-12-17 16:00:00']);
    $insideEnd = Order::factory()->create(['created_at' => '2026-12-18 15:59:59']);
    Order::factory()->create(['created_at' => '2026-12-17 15:59:59']);
    Order::factory()->create(['created_at' => '2026-12-18 23:00:00']);

    $this->actingAs($admin)
        ->get(route('reports.sales', ['start_date' => '2026-12-18', 'end_date' => '2026-12-18']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->where('totalOrders', 2)
            ->where('orders.data', fn ($orders) => collect($orders)->pluck('id')->sort()->values()->all() === collect([$insideStart->id, $insideEnd->id])->sort()->values()->all())
            ->where('filters.start_date', '2026-12-18')
            ->where('filters.end_date', '2026-12-18'));
});
