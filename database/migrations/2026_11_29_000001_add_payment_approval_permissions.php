<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permissions = [
            'Payment-approval-page',
            'Payment-approve',
            'Payment-reject',
        ];

        foreach ($permissions as $name) {
            $perm = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'sanctum']
            );

            // Grant to users who already have 'Developer' or 'Customer-payment-create' (or user id 1)
            $devPerm = Permission::where('name', 'Developer')->first();
            if ($devPerm) {
                $devUserIds = DB::table('model_has_permissions')
                    ->where('permission_id', $devPerm->id)
                    ->pluck('model_id');

                foreach ($devUserIds as $userId) {
                    DB::table('model_has_permissions')->insertOrIgnore([
                        'permission_id' => $perm->id,
                        'model_type' => 'App\\Models\\User',
                        'model_id' => $userId,
                    ]);
                }
            }

            // Also grant to User ID 1 if not already
            DB::table('model_has_permissions')->insertOrIgnore([
                'permission_id' => $perm->id,
                'model_type' => 'App\\Models\\User',
                'model_id' => 1,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $permissions = [
            'Payment-approval-page',
            'Payment-approve',
            'Payment-reject',
        ];

        $permIds = Permission::whereIn('name', $permissions)->pluck('id');
        DB::table('model_has_permissions')->whereIn('permission_id', $permIds)->delete();
        Permission::whereIn('id', $permIds)->delete();
    }
};
