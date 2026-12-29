<?php

use App\Actions\Alerts\Messages\BuiltinTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named message templates for alert transports. A template is Markdown with Liquid placeholders,
 * kept as one JSON document: a `general` version and optional versions per alert condition, each
 * with an alert and a recovery message (subject, body, short line). Transports pick a template;
 * none picked means the built-in default, which lives in code ({@see BuiltinTemplate}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('description', 500)->nullable();
            $table->json('content');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_templates');
    }
};
