<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * @return void
     */
    public function up(): void
    {
        DB::table('record_types')
            ->where('key', 'house_letter')
            ->whereNull('organization_id')
            ->update(['profile_requester_editable' => true]);

        $groupId = DB::table('profile_record_groups')->where('key', 'address')->value('id');

        if (!$groupId) {
            return;
        }

        DB::table('record_types')
            ->where('key', 'house_letter')
            ->whereNull('organization_id')
            ->update(['profile_record_group_id' => $groupId, 'profile_sort_order' => 80]);

        $sortOrders = [
            'house_number_addition' => 100,
            'postal_code' => 120,
            'neighborhood_name' => 140,
            'municipality_name' => 160,
        ];

        foreach ($sortOrders as $key => $sortOrder) {
            DB::table('record_types')
                ->where('key', $key)
                ->whereNull('organization_id')
                ->where('profile_record_group_id', $groupId)
                ->update(['profile_sort_order' => $sortOrder]);
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
    }
};
