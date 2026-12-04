<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('icon_templates', function (Blueprint $table) {
            $table->id();
            // icon key, e.g. a Feature abbreviation ('VOR', 'DME') or a synthetic
            // key ('default', 'cluster', 'event-active') - not a Feature FK, since
            // not every key corresponds to a real AIXM feature class
            $table->string('key');
            // 0 = the shared default icon, owned by no particular user
            $table->unsignedBigInteger('user_id')->default(0);
            $table->boolean('is_dynamic')->default(false);
            $table->text('svg');
            $table->json('defaults')->nullable();
            $table->unique(['key', 'user_id']);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('icon_templates');
    }
};
