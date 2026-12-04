<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bind a site-to-site backhaul to the interfaces that actually carry it, and record the role the
 * circuit is meant to play in the backbone (GitHub #94).
 *
 * Without this, `site_links` is a drawing: it cannot show that a circuit is down, how loaded it
 * is, or that traffic has failed over to the backup. The columns are additive and nullable, so
 * every existing row (imported from the OSS) keeps working unbound.
 *
 * A bound interface must be on a device at that end's site. That is checked by the API when a
 * binding is made, not by a trigger: a device can move site at any time (an edit, the site
 * assignment pass), and a trigger would then refuse every later write to the link, the OSS
 * re-import included. A binding whose device has moved is ignored on read and cleared by the
 * next import instead (see SiteLink::aEnd() and ImportSiteLinks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_links', function (Blueprint $table) {
            // The interface at each end. Nullable: a far end may be unmonitored, ping-only, or
            // simply not bound yet - the link is still real topology.
            $table->foreignId('a_interface_id')->nullable()->constrained('interfaces')->nullOnDelete();
            $table->foreignId('b_interface_id')->nullable()->constrained('interfaces')->nullOnDelete();

            // Where the circuit is *supposed* to be (documentation of intent), not a live fact.
            $table->string('role', 16)->default('unknown'); // primary | backup | unknown

            // Per-direction capacity overrides, mirroring device links. Null falls back to the
            // slower end's interface speed, then the default circuit speed.
            $table->unsignedInteger('capacity_ab_mbps')->nullable();
            $table->unsignedInteger('capacity_ba_mbps')->nullable();

            // `import` until an operator binds an end, then `manual` with the time they did.
            $table->string('binding_source', 16)->default('import');
            $table->timestamp('verified_at')->nullable();

            // Set once an operator picks the media type, so the OSS re-import stops overwriting it.
            $table->boolean('media_type_manual')->default(false);
        });

        // One physical port can be the end of one backhaul, not several. These catch the same
        // port twice in one column; the API also refuses a port already used in the other column.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX site_links_a_interface_unique ON site_links (a_interface_id)
            WHERE a_interface_id IS NOT NULL
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX site_links_b_interface_unique ON site_links (b_interface_id)
            WHERE b_interface_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS site_links_a_interface_unique');
        DB::statement('DROP INDEX IF EXISTS site_links_b_interface_unique');

        Schema::table('site_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('a_interface_id');
            $table->dropConstrainedForeignId('b_interface_id');
            $table->dropColumn(['role', 'capacity_ab_mbps', 'capacity_ba_mbps', 'binding_source', 'verified_at', 'media_type_manual']);
        });
    }
};
