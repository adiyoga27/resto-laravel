<?php

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Support\Collection;

test('reservation list includes the reserved table for the customer', function () {
    $customer = User::factory()->customer()->create();
    $otherCustomer = User::factory()->customer()->create();
    $table = RestaurantTable::factory()->create();

    $attributes = [
        'restaurant_table_id' => $table->id,
        'reservation_time' => now()->addDay(),
        'guest_count' => 4,
        'status' => ReservationStatus::Pending,
    ];
    $reservation = Reservation::create([...$attributes, 'customer_id' => $customer->id]);
    Reservation::create([...$attributes, 'customer_id' => $otherCustomer->id]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/reservations')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $reservation->id)
        ->assertJsonPath('0.restaurant_table.id', $table->id);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function createReservations(int $count, User $customer, array $attributes = []): Collection
{
    $table = RestaurantTable::factory()->create();

    return collect(range(1, $count))->map(fn (): Reservation => Reservation::create([
        'restaurant_table_id' => $table->id,
        'customer_id' => $customer->id,
        'reservation_time' => now()->addDay(),
        'guest_count' => 2,
        'status' => ReservationStatus::Pending,
        ...$attributes,
    ]));
}

test('reservation list stays a plain array when no pagination params are sent', function () {
    $customer = User::factory()->customer()->create();
    createReservations(21, $customer);

    $response = $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/reservations')
        ->assertOk()
        ->assertJsonCount(21);

    expect(array_is_list($response->json()))->toBeTrue();
});

test('reservation list returns the requested page latest reservation first', function () {
    $customer = User::factory()->customer()->create();
    $reservations = createReservations(5, $customer, ['reservation_time' => now()->addDay()->startOfHour()]);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/reservations?page=2&per_page=2')
        ->assertOk()
        ->assertJsonPath('current_page', 2)
        ->assertJsonPath('per_page', 2)
        ->assertJsonPath('last_page', 3)
        ->assertJsonPath('total', 5)
        ->assertJsonPath('data.0.id', $reservations[2]->id)
        ->assertJsonPath('data.1.id', $reservations[1]->id)
        ->assertJsonPath('data.0.restaurant_table.id', $reservations[2]->restaurant_table_id);
});

test('reservation list defaults to 20 per page when only page is sent', function () {
    $customer = User::factory()->customer()->create();
    createReservations(21, $customer);

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/reservations?page=1')
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('per_page', 20)
        ->assertJsonPath('total', 21);
});

test('paginated reservation list excludes reservations of other customers', function () {
    $customer = User::factory()->customer()->create();
    $reservation = createReservations(1, $customer)->first();
    createReservations(1, User::factory()->customer()->create());

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/v1/reservations?per_page=10')
        ->assertOk()
        ->assertJsonPath('current_page', 1)
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $reservation->id);
});

test('reservation list rejects invalid pagination params', function (string $query, string $invalidField) {
    $customer = User::factory()->customer()->create();

    $this->actingAs($customer, 'sanctum')
        ->getJson("/api/v1/reservations?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($invalidField);
})->with([
    'per_page above the limit' => ['per_page=101', 'per_page'],
    'per_page below the minimum' => ['per_page=0', 'per_page'],
    'page below the minimum' => ['page=0', 'page'],
    'non numeric page' => ['page=abc', 'page'],
]);
