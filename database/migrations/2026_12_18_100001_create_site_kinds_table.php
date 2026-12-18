<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site kinds an admin can define (Settings), instead of the fixed list that was in code
 * (App\Enums\SiteKind: tower, cabinet, pop, other). `sites.kind` already holds a short string
 * key, so existing sites keep their kind as is: the four old keys are seeded with the same keys.
 * A kind is only a label: nothing behaves differently per kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_kinds', function (Blueprint $table) {
            $table->id();
            $table->string('key', 16)->unique(); // what sites.kind holds; fixed once created
            $table->string('label', 40);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('site_kinds')->insert(array_map(fn (array $k, int $i) => [
            'key' => $k[0], 'label' => $k[1], 'sort' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now,
        ], $kinds = [
            ['tower', 'Tower'],
            ['cabinet', 'Cabinet'],
            ['pop', 'POP'],
            ['office', 'Office'],
            ['data_center', 'Data center'],
            ['other', 'Other'],
        ], array_keys($kinds)));
    }

    public function down(): void
    {
        Schema::dropIfExists('site_kinds');
    }
};
