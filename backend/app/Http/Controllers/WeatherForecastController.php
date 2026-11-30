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
            return $this->sendResponse(false, 'No locations found for this trip', null, 404);
        }

        $failed = [];
        $pending = [];
        $saved = 0;

        foreach ($locationTrips as $locationTrip) {
            $location = $locationTrip->location;

            $response = $service->getWeatherForecastFromApi(
                $location,
                $locationTrip->start_date,
                $locationTrip->end_date,
            );

            if ($response['success']) {
                // Reemplazo (no acumulación): la segunda sincronización no duplica filas.
                $service->syncWeatherForecastToLocationTrip($locationTrip, $response['data']);
                $saved++;
            } elseif (!empty($response['out_of_range'])) {
                // Fechas aún sin cobertura (viaje a más de ~5 días): no es un fallo.
                $pending[] = $location->locality;
            } else {
                $failed[] = $location->locality;
            }
        }

        if ($saved === 0 && empty($pending) && !empty($failed)) {
            return $this->sendResponse(
                false,
                'No se pudo obtener el clima de ningún destino: ' . implode(', ', $failed),
                ['failed' => $failed],
                502
            );
        }

        $message = 'Weather forecasts successfully saved and added to trip';
        if (!empty($pending) || !empty($failed)) {
            $parts = [];
            if (!empty($pending)) {
                $parts[] = 'aún sin previsión para ' . implode(', ', $pending)
                    . ' (el pronóstico solo cubre los próximos 5 días)';
            }
            if (!empty($failed)) {
                $parts[] = 'sin datos para ' . implode(', ', $failed);
            }
            $message = 'Clima guardado con avisos: ' . implode('; ', $parts);
        }

        return $this->sendResponse(true, $message, ['saved' => $saved, 'failed' => $failed]);
    }

    public function updateWeatherForecastsToTrip(Trip $trip, WeatherForecastService $service)
    {
        $locationTrips = $trip->locationTrips()->with('location')->get();
        if ($locationTrips->isEmpty()) {
            return $this->sendResponse(false, 'No locations found for this trip', null, 404);
        }

        $failed = [];
        $pending = [];
        $saved = 0;

        foreach ($locationTrips as $locationTrip) {
            $location = $locationTrip->location;

            $response = $service->getWeatherForecastFromApi(
                $location,
                $locationTrip->start_date,
                $locationTrip->end_date,
            );

            if ($response['success']) {
                // Reemplazo atómico dentro del servicio: no acumula filas.
                $service->syncWeatherForecastToLocationTrip($locationTrip, $response['data']);
                $saved++;
            } elseif (!empty($response['out_of_range'])) {
                // Fechas aún sin cobertura (viaje a más de ~5 días): no es un fallo.
                $pending[] = $location->locality;
            } else {
                $failed[] = $location->locality;
            }
        }

        if ($saved === 0 && empty($pending)) {
            return $this->sendResponse(
                false,
                'No se pudo actualizar el clima de ningún destino: ' . implode(', ', $failed),
                ['failed' => $failed],
                502
            );
        }

        // Solo avanzo el marcador si al menos un destino se guardó: un fallo
        // total o unas fechas aún sin cobertura no mueven ni borran nada.
        if ($saved > 0) {
            $trip->last_weather_sync_at = now();
            $trip->save();
        }

        $message = 'Weather forecasts successfully updated for trip';
        if (!empty($pending) || !empty($failed)) {
            $parts = [];
            if (!empty($pending)) {
                $parts[] = 'aún sin previsión para ' . implode(', ', $pending)
                    . ' (el pronóstico solo cubre los próximos 5 días)';
            }
            if (!empty($failed)) {
                $parts[] = 'sin datos para ' . implode(', ', $failed);
            }
            $message = 'Clima actualizado con avisos: ' . implode('; ', $parts);
        }

        return $this->sendResponse(
            true,
            $message,
            ['last_weather_sync_at' => $trip->last_weather_sync_at, 'failed' => $failed]
        );
    }
}
