<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Fill created_by for orders placed by staff via the mobile API, which previously only stored customer_id.
     */
    public function up(): void
    {
        DB::table('orders')
            ->whereNull('created_by')
            ->whereIn('customer_id', DB::table('users')->where('role', '!=', 'customer')->select('id'))
            ->update(['created_by' => DB::raw('customer_id')]);
    }

    public function down(): void
    {
        //
    }
};
