<?php

use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use App\Support\LocalDate;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['app.local_timezone' => 'Asia/Makassar']);
});

test('local dates are converted to utc day boundaries', function () {
    expect(LocalDate::startOfDayUtc('2026-12-18')->toDateTimeString())->toBe('2026-12-17 16:00:00')
        ->and(LocalDate::endOfDayUtc('2026-12-18')->toDateTimeString())->toBe('2026-12-18 15:59:59');
});

test('default range follows the local date, not utc', function () {
    $this->travelTo('2026-12-18 23:00:00');

    [$startDate, $endDate] = LocalDate::rangeFromRequest(Request::create('/'));

    expect(LocalDate::toDateString($startDate))->toBe('2026-12-01')
        ->and(LocalDate::toDateString($endDate))->toBe('2026-12-19');
});

test('activity log date filter uses local day boundaries', function () {
    $admin = User::factory()->admin()->create();
    $inside = ActivityLog::factory()->create(['user_id' => $admin->id, 'created_at' => '2026-12-17 16:30:00']);
    ActivityLog::factory()->create(['user_id' => $admin->id, 'created_at' => '2026-12-18 23:00:00']);

    $this->actingAs($admin)
        ->get(route('admin.activity-logs.index', ['start_date' => '2026-12-18', 'end_date' => '2026-12-18']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/ActivityLogs/Index')
            ->where('logs.data', fn ($logs) => collect($logs)->pluck('id')->all() === [$inside->id]));
});

test('cash flow posting list uses local day boundaries and keeps filters in page links', function () {
    $admin = User::factory()->admin()->create();
    Order::factory()->count(21)->create([
        'order_status' => 'selesai',
        'is_posted_to_cash_flow' => false,
        'created_at' => '2026-12-17 16:30:00',
    ]);
    Order::factory()->create([
        'order_status' => 'selesai',
        'is_posted_to_cash_flow' => false,
        'created_at' => '2026-12-18 23:00:00',
    ]);

    $this->actingAs($admin)
        ->get(route('reports.cash-flow.posting', ['start_date' => '2026-12-18', 'end_date' => '2026-12-18']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/CashFlowPosting')
            ->where('orders.total', 21)
            ->where('orders.next_page_url', fn (string $url) => str_contains($url, 'start_date=2026-12-18')
                && str_contains($url, 'end_date=2026-12-18')));
});
