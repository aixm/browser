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
        Schema::create('feature_styles', function (Blueprint $table) {
            $table->id();
            // 0 = the shared default style, not tied to a particular feature
            $table->unsignedBigInteger('feature_id')->default(0);
            // 0 = the shared default style, owned by no particular user
            $table->unsignedBigInteger('user_id')->default(0);
            $table->json('style');
            $table->unique(['feature_id', 'user_id']);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('feature_styles');
    }
};
