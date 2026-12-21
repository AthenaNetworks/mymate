<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an Email transport writes its messages. `format` null keeps the original one-line message
 * exactly (every transport that existed before templates), so anything parsing it keeps working;
 * `short`, `plain` and `rich` render a template. `alert_template_id` null means the built-in
 * template. `message_options` holds format settings that aren't secret (the short line's length,
 * an empty subject for SMS gateways), so they stay out of the encrypted `config`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_transports', function (Blueprint $table) {
            $table->string('format', 16)->nullable()->after('type');
            $table->foreignId('alert_template_id')->nullable()->after('format')
                ->constrained('alert_templates')->nullOnDelete();
            $table->json('message_options')->nullable()->after('alert_template_id');
        });
    }

    public function down(): void
    {
        Schema::table('alert_transports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('alert_template_id');
            $table->dropColumn(['format', 'message_options']);
        });
    }
};
