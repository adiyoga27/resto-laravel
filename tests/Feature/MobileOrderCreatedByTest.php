<?php

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;

test('staff order via mobile API records created_by so it appears in the sales report user filter', function () {
    $admin = User::factory()->admin()->create();
    $menuItem = MenuItem::factory()->create(['price' => 15000]);

    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/v1/orders', [
            'order_type' => 'pickup',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
            'customer_name' => 'Walk In',
        ])
        ->assertCreated();

    $order = Order::where('customer_id', $admin->id)->firstOrFail();
    expect($order->created_by)->toBe($admin->id);
});

test('customer order via mobile API leaves created_by empty', function () {
    $customer = User::factory()->customer()->create();
    $menuItem = MenuItem::factory()->create(['price' => 15000]);

    $this->actingAs($customer, 'sanctum')
        ->postJson('/api/v1/orders', [
            'order_type' => 'pickup',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
            'customer_name' => 'John Doe',
        ])
        ->assertCreated();

    expect(Order::where('customer_id', $customer->id)->firstOrFail()->created_by)->toBeNull();
});
