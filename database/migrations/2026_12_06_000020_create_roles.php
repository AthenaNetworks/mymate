<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles (GitHub #122): named sets of permissions, assigned to operators and groups, optionally
 * limited to maps. Only new tables plus the three built-in rows (today's access levels, which stay
 * read from users.is_admin / users.restricted), so nobody's access changes here. The #108 grants
 * move across in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            // Set only on the built-in roles (admin / operator / restricted).
            $table->string('key')->nullable()->unique();
            $table->string('name')->unique();
            $table->string('description')->nullable();
            // App\Support\Permissions keys. Unused on the built-ins, whose set comes from the code.
            $table->json('permissions')->nullable();
            // true = its writes only apply on map_role's maps. A flag rather than "has no maps", so
            // deleting a role's last map leaves it granting nowhere instead of everywhere.
            $table->boolean('map_scoped')->default(false);
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('role_user_group', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('user_group_id')->constrained('user_groups')->cascadeOnDelete();
            $table->primary(['role_id', 'user_group_id']);
            $table->index('user_group_id');
        });

        Schema::create('map_role', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('map_id')->constrained('maps')->cascadeOnDelete();
            $table->primary(['role_id', 'map_id']);
        });

        $now = now();
        DB::table('roles')->insert([
            ['key' => 'admin', 'name' => 'Administrator', 'description' => 'Everything, including settings, credentials, agents and operators.', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'operator', 'name' => 'Operator', 'description' => 'Sees every map and device, read-only.', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'restricted', 'name' => 'Restricted operator', 'description' => 'Sees only their granted maps, read-only.', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('map_role');
        Schema::dropIfExists('role_user_group');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('roles');
    }
};
