<?php

use App\Models\Order;
use App\Models\User;

/**
 * Timestamps are stored in UTC; the comments show the matching WITA (UTC+8) time.
 *
 * @return array{customer: User, early: Order, middle: Order, late: Order}
 */
function createOrdersAcrossDates(): array
{
    config(['app.local_timezone' => 'Asia/Makassar']);
    $customer = User::factory()->customer()->create();

    return [
        'customer' => $customer,
        'early' => Order::factory()->create(['customer_id' => $customer->id, 'created_at' => '2026-11-01 15:59:59']), // 01 Nov 23:59:59 WITA
        'middle' => Order::factory()->create(['customer_id' => $customer->id, 'created_at' => '2026-11-01 16:00:00']), // 02 Nov 00:00:00 WITA
        'late' => Order::factory()->create(['customer_id' => $customer->id, 'created_at' => '2026-11-03 15:59:59']), // 03 Nov 23:59:59 WITA
    ];
}

test('order list filters by an inclusive date range', function () {
    $orders = createOrdersAcrossDates();

    $this->actingAs($orders['customer'], 'sanctum')
        ->getJson('/api/v1/orders?start_date=2026-11-02&end_date=2026-11-03')
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.id', $orders['late']->id)
        ->assertJsonPath('1.id', $orders['middle']->id);
});

test('order list filters with only start date', function () {
    $orders = createOrdersAcrossDates();

    $this->actingAs($orders['customer'], 'sanctum')
        ->getJson('/api/v1/orders?start_date=2026-11-03')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $orders['late']->id);
});

test('order list filters with only end date', function () {
    $orders = createOrdersAcrossDates();

    $this->actingAs($orders['customer'], 'sanctum')
        ->getJson('/api/v1/orders?end_date=2026-11-01')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $orders['early']->id);
});

test('order list shows all orders when date filters are empty', function () {
    $orders = createOrdersAcrossDates();

    $this->actingAs($orders['customer'], 'sanctum')
        ->getJson('/api/v1/orders?start_date=&end_date=')
        ->assertOk()
        ->assertJsonCount(3);
});

test('date filter works with pagination and is kept in page links', function () {
    $orders = createOrdersAcrossDates();

    $response = $this->actingAs($orders['customer'], 'sanctum')
        ->getJson('/api/v1/orders?start_date=2026-11-02&end_date=2026-11-03&per_page=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('total', 2);

    expect($response->json('next_page_url'))
        ->toContain('start_date=2026-11-02')
        ->toContain('end_date=2026-11-03');
});

test('order list rejects invalid date filters', function (string $query, string $invalidField) {
    $customer = User::factory()->customer()->create();

    $this->actingAs($customer, 'sanctum')
        ->getJson("/api/v1/orders?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($invalidField);
})->with([
    'end date before start date' => ['start_date=2026-11-03&end_date=2026-11-02', 'end_date'],
    'wrong start date format' => ['start_date=03-11-2026', 'start_date'],
    'not a real end date' => ['end_date=2026-02-31', 'end_date'],
]);
