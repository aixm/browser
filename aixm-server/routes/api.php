<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Aixm\DatasetController;
use App\Http\Controllers\Aixm\FeatureController;
use App\Http\Controllers\Aixm\FeatureStyleController;
use App\Http\Controllers\Aixm\IconTemplateController;
use App\Http\Controllers\Aixm\PropertyController;
use App\Http\Controllers\Aixm\DatasetFeatureController;
use App\Http\Controllers\Auth\UserController;
use App\Http\Controllers\Auth\AuthController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/


Route::prefix('v1')->group( function () {

    Route::prefix('auth')->group( function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::middleware(['auth:api'])->group( function () {
            Route::get('/logout', [AuthController::class, 'logout']);
            Route::get('/user', [AuthController::class, 'user']);
        });
    });

    Route::middleware(['auth:api'])->group( function () {
        Route::apiResource('/users', UserController::class);
        Route::prefix('aixm')->group( function () {
            Route::apiResource('/datasets', DatasetController::class);
            Route::apiResource('/features', FeatureController::class);
            Route::apiResource('/properties', PropertyController::class);
            Route::get('/feature-styles', [FeatureStyleController::class, 'index']);
            Route::put('/feature-styles/{featureType}/default', [FeatureStyleController::class, 'updateDefault']);
            Route::put('/feature-styles/{featureType}', [FeatureStyleController::class, 'update']);
            Route::delete('/feature-styles/{featureType}', [FeatureStyleController::class, 'destroy']);
            Route::get('/icon-templates', [IconTemplateController::class, 'index']);
            Route::put('/icon-templates/{key}/default', [IconTemplateController::class, 'updateDefault']);
            Route::put('/icon-templates/{key}', [IconTemplateController::class, 'update']);
            Route::delete('/icon-templates/{key}', [IconTemplateController::class, 'destroy']);
        });
    });

    Route::prefix('aixm')->group( function () {
        Route::apiResource('/datasets', DatasetController::class);
        Route::apiResource('/features', FeatureController::class);
        Route::apiResource('/properties', PropertyController::class);
        Route::get('/dataset_features/geojson', [DatasetFeatureController::class, 'geojson']);
        Route::apiResource('/dataset_features', DatasetFeatureController::class);
        Route::apiResource('/datasets/{dataset}/features', DatasetFeatureController::class);
        Route::get('/datasets/{dataset}/geojson', [DatasetFeatureController::class, 'datasetGeojson']);
        Route::get('/datasets/{dataset}/features_list', [DatasetFeatureController::class, 'list']);
        Route::get('/datasets/{dataset}/features_list/{feature}/geojson', [DatasetFeatureController::class, 'featureGeojson']);
        Route::get('/datasets/{dataset}/features_list/{feature}', [DatasetFeatureController::class, 'features']);
        Route::get('/dataset_features/{dataset_feature}/reference_to', [DatasetFeatureController::class, 'reference_to']);
        Route::get('/dataset_features/{dataset_feature}/referenced_by', [DatasetFeatureController::class, 'referenced_by']);
        Route::get('/feature-styles', [FeatureStyleController::class, 'index']);
        Route::get('/icon-templates', [IconTemplateController::class, 'index']);
    });

});


