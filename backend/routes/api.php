<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DiaryController;
use App\Http\Controllers\LocationTripController;
use App\Http\Controllers\PetController;
use App\Http\Controllers\PetRecommendationController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\RecommendationTypeController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripUserController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WeatherForecastController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

// ------------------AUTHENTICATION----------------
Route::prefix('auth')->controller(AuthController::class)->group(function () {
    Route::post('/login', 'login')->middleware('throttle:login');
    Route::post('/register', 'register')->middleware('throttle:5,1');
    Route::post('/check/{field}', 'checkField')->middleware('throttle:20,1');
    // Intercambio de un solo uso de la cookie del callback de Google (F07):
    // el grupo `api` no incluye EncryptCookies, se añade aquí para que la
    // cookie viaje cifrada. Throttle 10/min por IP.
    Route::post('/token-from-cookie', 'exchangeTokenFromCookie')
        ->middleware([EncryptCookies::class, 'throttle:10,1']);
});

Route::middleware('auth:api')->group(function () {
    // ------------------AUTHENTICATION----------------
    Route::prefix('auth')->controller(AuthController::class)->group(function () {
        Route::post('/logout', 'logout');
    });

    // ------------------USER----------------
    Route::prefix('user')->controller(UserController::class)->group(function () {
        Route::post('/password', 'setPassword');
        Route::get('', 'show');
        Route::put('', 'update');
        Route::delete('', 'destroy')->middleware('throttle:10,1');
        Route::get('/deletion-preview', 'deletionPreview');
        Route::post('/avatar', 'updateAvatar');
        Route::get('/{trip}/search', 'searchUsers')->middleware('trip.permission:member');
    });

    // ------------------TRIP----------------
    Route::apiResource('trips', TripController::class)->only(['store', 'show', 'update', 'destroy']);

    // ------------------TRIP_USER----------------
    Route::prefix('user')->controller(TripUserController::class)->group(function () {
        Route::get('/trips', 'getTripsFromUser');
    });
    Route::prefix('trip')->middleware('trip.permission:member')->controller(TripUserController::class)->group(function () {
        Route::get('/{trip}/user/permission', 'getPermissionUserFromTrip');
        Route::get('/{trip}/users', 'getUsersFromTrip');
        Route::post('/{trip}/users/{user}', 'addUserToTrip')->middleware('trip.permission:admin');
        Route::put('/{trip}/users/{user}', 'updatePermissionUserFromTrip')->middleware('trip.permission:admin');
        Route::delete('/{trip}/users/{user}', 'removeUserFromTrip')->middleware('trip.permission:admin');
        Route::delete('/{trip}/user', 'exitUserFromTrip');
    });

    // ------------------PET----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(PetController::class)->group(function () {
        Route::post('/{trip}/pets', 'addPetsToTrip');
        Route::delete('/{trip}/pets', 'removePetsFromTrip');
        Route::get('/{trip}/pets', 'getPetsFromTrip');
    });

    // ------------------RECOMMENDATION_TYPE----------------
    Route::apiResource('recommendation_types', RecommendationTypeController::class)->only(['index', 'show']);
    Route::prefix('trip')->middleware('trip.permission:member')->controller(RecommendationTypeController::class)->group(function () {
        Route::get('{trip}/recommendation_types', 'getRecommendationTypesFromTrip');
    });

    // ------------------RECOMMENDATION----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(RecommendationController::class)->group(function () {
        Route::get('{trip}/recommendations', 'getRecommendationsFromTrip');
        Route::post('{trip}/recommendations', 'generateRecommendationsToTrip')->middleware('throttle:generation');
        Route::delete('{trip}/recommendations', 'destroyAll');
    });

    // ------------------PET_RECOMMENDATION----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(PetRecommendationController::class)->group(function () {
        Route::get('{trip}/pet_recommendations', 'getPetRecommendationsFromTrip');
        Route::post('{trip}/pet_recommendations', 'generatePetRecommendationsToTrip')->middleware('throttle:generation');
        Route::delete('{trip}/pet_recommendations', 'destroyAll');
    });

    // ------------------ACTIVITY----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(ActivityController::class)->group(function () {
        Route::get('{trip}/activities', 'getActivitiesFromTrip');
        Route::post('{trip}/activities', 'addActivitiesToTrip');
        Route::put('{trip}/activities', 'updateActivitiesFromTrip');
        Route::delete('{trip}/activities', 'removeActivitiesFromTrip');
    });

    // ------------------LOCATION_TRIP----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(LocationTripController::class)->group(function () {
        Route::get('{trip}/locations', 'getLocationsFromTrip');
        Route::get('{trip}/locations/simple', 'getSimpleLocationsFromTrip');
        Route::post('{trip}/locations', 'addLocationsToTrip');
        // El PUT sincroniza el clima por destino (una geocodificación + un
        // pronóstico por parada): comparte el cubo "generation" y el tope
        // max:10 del validador acota las llamadas externas por petición.
        Route::put('{trip}/locations', 'updateLocationsFromTrip')->middleware('throttle:generation');
        Route::delete('{trip}/locations', 'removeLocationsFromTrip');
    });

    // ------------------WEATHER_FORECAST----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(WeatherForecastController::class)->group(function () {
        // Ambas rutas comparten el limitador "generation" con las recomendaciones:
        // el wizard crea clima + IA en la misma ventana de 5/min por usuario.
        Route::post('{trip}/weather_forecasts', 'addWeatherForecastsToTrip')->middleware('throttle:generation');
        Route::post('{trip}/weather_forecasts/refresh', 'updateWeatherForecastsToTrip')->middleware('throttle:generation');
    });

    // ------------------DIARY----------------
    Route::prefix('trip')->middleware('trip.permission:member')->controller(DiaryController::class)->group(function () {
        Route::get('{trip}/diaries', 'getDiariesFromTrip');
        Route::post('{trip}/diaries', 'store');
        Route::put('{trip}/diaries/{diary}', 'update');
        Route::delete('{trip}/diaries/{diary}', 'destroy');
    });
});
