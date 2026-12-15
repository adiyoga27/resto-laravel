<?php

use App\Models\Order;
use App\Models\User;

test('order list stays a plain array when no pagination params are sent', function () {
    $customer = User::factory()->customer()->create();
    Order::factory()->count(25)->create(['customer_id' => $customer->id]);

    $response = $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders')
        ->assertOk()
        ->assertJsonCount(25);

    expect(array_is_list($response->json()))->toBeTrue();
});

test('order list returns the requested page newest first', function () {
    $customer = User::factory()->customer()->create();
    $orders = Order::factory()->count(5)->create([
        'customer_id' => $customer->id,
        'created_at' => now(),
    ]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?page=2&per_page=2')
        ->assertOk()
        ->assertJsonPath('current_page', 2)
        ->assertJsonPath('per_page', 2)
        ->assertJsonPath('last_page', 3)
        ->assertJsonPath('total', 5)
        ->assertJsonPath('data.0.id', $orders[2]->id)
        ->assertJsonPath('data.1.id', $orders[1]->id)
        ->assertJsonStructure(['data' => [['order_items', 'payments']]]);
});

test('order list defaults to 20 per page when only page is sent', function () {
    $customer = User::factory()->customer()->create();
    Order::factory()->count(21)->create(['customer_id' => $customer->id]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?page=1')
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('per_page', 20)
        ->assertJsonPath('total', 21);
});

test('order list starts at the first page when only per_page is sent', function () {
    $customer = User::factory()->customer()->create();
    Order::factory()->count(3)->create(['customer_id' => $customer->id]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('current_page', 1);
});

test('paginated order list excludes orders of other customers', function () {
    $customer = User::factory()->customer()->create();
    $otherCustomer = User::factory()->customer()->create();
    $order = Order::factory()->create(['customer_id' => $customer->id]);
    Order::factory()->create(['customer_id' => $otherCustomer->id]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/orders?page=1')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $order->id);
});

test('order list rejects invalid pagination params', function (string $query, string $invalidField) {
    $customer = User::factory()->customer()->create();

    $this->actingAs($customer, 'sanctum')
        ->getJson("/api/v1/orders?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($invalidField);
})->with([
    'per_page above the limit' => ['per_page=101', 'per_page'],
    'per_page below the minimum' => ['per_page=0', 'per_page'],
    'page below the minimum' => ['page=0', 'page'],
    'non numeric page' => ['page=abc', 'page'],
]);
