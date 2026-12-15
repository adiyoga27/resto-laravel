<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;

test('order list filters by status', function () {
    $customer = User::factory()->customer()->create();
    $finishedOrder = Order::factory()->create(['customer_id' => $customer->id, 'order_status' => OrderStatus::Selesai]);
    Order::factory()->create(['customer_id' => $customer->id, 'order_status' => OrderStatus::Baru]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?status=selesai')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $finishedOrder->id);
});

test('order list shows every status when the status filter is empty', function () {
    $customer = User::factory()->customer()->create();
    Order::factory()->create(['customer_id' => $customer->id, 'order_status' => OrderStatus::Selesai]);
    Order::factory()->create(['customer_id' => $customer->id, 'order_status' => OrderStatus::Baru]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?status=')
        ->assertOk()
        ->assertJsonCount(2);
});

test('status filter combines with date filter and pagination', function () {
    $customer = User::factory()->customer()->create();
    $matchingOrder = Order::factory()->create([
        'customer_id' => $customer->id,
        'order_status' => OrderStatus::Selesai,
        'created_at' => '2026-11-02 10:00:00',
    ]);
    Order::factory()->create([
        'customer_id' => $customer->id,
        'order_status' => OrderStatus::Selesai,
        'created_at' => '2026-11-05 10:00:00',
    ]);
    Order::factory()->create([
        'customer_id' => $customer->id,
        'order_status' => OrderStatus::Baru,
        'created_at' => '2026-11-02 11:00:00',
    ]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?status=selesai&start_date=2026-11-01&end_date=2026-11-03&page=1')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $matchingOrder->id);
});

test('order list rejects an unknown status', function () {
    $customer = User::factory()->customer()->create();

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?status=hilang')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});
