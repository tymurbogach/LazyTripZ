<?php

namespace App\Http\Controllers;

use App\Services\WeatherForecastService;
use App\Models\Trip;

class WeatherForecastController extends Controller
{
    public function addWeatherForecastsToTrip(Trip $trip, WeatherForecastService $service)
    {
        $locationTrips = $trip->locationTrips()->with('location')->get();
        if ($locationTrips->isEmpty()) {
            return $this->sendResponse(false, 'No locations found for this trip');
        }

        foreach ($locationTrips as $locationTrip) {
            $location = $locationTrip->location;

            $response = $service->getWeatherForecastFromApi(
                $location,
                $locationTrip->start_date,
                $locationTrip->end_date,
            );

            if ($response['success']) {
                $service->saveWeatherForecastToLocationTrip($locationTrip, $response['data']);
            }
        }

        return $this->sendResponse(true, 'Weather forecasts successfully saved and added to trip');
    }

    public function updateWeatherForecastsToTrip(Trip $trip, WeatherForecastService $service)
    {
        $locationTrips = $trip->locationTrips()->with('location')->get();
        if ($locationTrips->isEmpty()) {
            return $this->sendResponse(false, 'No locations found for this trip');
        }

        foreach ($locationTrips as $locationTrip) {
            $location = $locationTrip->location;

            $response = $service->getWeatherForecastFromApi(
                $location,
                $locationTrip->start_date,
                $locationTrip->end_date,
            );

            if ($response['success']) {
                // Elimino y guardo las nuevas previsiones para este locationTrip
                $service->syncWeatherForecastToLocationTrip($locationTrip, $response['data']);
            }
        }

        // Actualizo el campo de sincronización del trip
        $trip->last_weather_sync_at = now();
        $trip->save();

        return $this->sendResponse(true, 'Weather forecasts successfully updated for trip', $trip->last_weather_sync_at);
    }
}
