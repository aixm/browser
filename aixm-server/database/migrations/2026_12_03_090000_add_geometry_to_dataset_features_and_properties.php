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
        Schema::table('dataset_feature_properties', function (Blueprint $table) {
            $table->geometry('geometry', 'Geometry', 4326)->nullable();
            $table->string('geometry_type')->nullable();
        });

        Schema::table('dataset_features', function (Blueprint $table) {
            $table->geometry('geometry', 'Geometry', 4326)->nullable();
            $table->string('geometry_type')->nullable();
            $table->spatialIndex('geometry');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dataset_features', function (Blueprint $table) {
            $table->dropSpatialIndex(['geometry']);
            $table->dropColumn(['geometry', 'geometry_type']);
        });

        Schema::table('dataset_feature_properties', function (Blueprint $table) {
            $table->dropColumn(['geometry', 'geometry_type']);
        });
    }
};
