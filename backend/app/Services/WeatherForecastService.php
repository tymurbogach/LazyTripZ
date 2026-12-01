<?php

namespace App\Services;

use App\Models\Location;
use App\Models\LocationTrip;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WeatherForecastService
{
    private const HTTP_TIMEOUT_SECONDS = 15;

    private const GEO_CACHE_TTL_SECONDS = 30 * 24 * 60 * 60; // 30 días: las coordenadas no cambian

    /**
     * Único cliente HTTP del servicio, siempre con timeout.
     */
    private function http()
    {
        return Http::timeout(self::HTTP_TIMEOUT_SECONDS);
    }

    private function apiUrl(): string
    {
        $url = rtrim((string) config('services.openweather.url'), '/');
        // Compatibilidad con secretos antiguos que guardan la ruta completa:
        // el servicio ya añade /geo/... y /data/..., así que la base es el host.
        if (str_ends_with($url, '/data/2.5')) {
            $url = rtrim(substr($url, 0, -strlen('/data/2.5')), '/');
        }

        return $url;
    }

    private function apiKey(): string
    {
        return (string) config('services.openweather.key');
    }

    private function locationQuery(Location $location): string
    {
        $qParts = array_filter([
            $location['locality'],
            $location['province'] ?? null,
            $location['country'] ?? null,
        ]);

        return implode(',', $qParts);
    }

    /**
     * Geocodifica una localidad con caché: no repite búsquedas idénticas.
     * Solo se cachean los aciertos: un fallo (red, 500, sin resultados) no
     * se guarda para no dejar el viaje sin clima 30 días por un error
     * transitorio; el próximo intento vuelve a preguntar a la API.
     */
    private function geocode(string $query): ?array
    {
        $key = 'weather:geocode:'.md5($query);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $geo = $this->http()->get($this->apiUrl().'/geo/1.0/direct', [
            'q' => $query,
            'limit' => 1,
            'appid' => $this->apiKey(),
        ]);

        if (! $geo->successful() || empty($geo[0])) {
            return null;
        }

        $coords = ['lat' => $geo[0]['lat'], 'lon' => $geo[0]['lon']];
        Cache::put($key, $coords, self::GEO_CACHE_TTL_SECONDS);

        return $coords;
    }

    public function getWeatherForecastFromApi(Location $location, $startDate, $endDate)
    {
        $startDate = Carbon::parse($startDate)->startOfDay()->timestamp;
        $endDate = Carbon::parse($endDate)->endOfDay()->timestamp;

        $coords = $this->geocode($this->locationQuery($location));

        if (! $coords) {
            return [
                'success' => false,
                'message' => 'No se han encontrado las coordenadas de '.$location['locality'],
            ];
        }

        $weather = $this->http()->get($this->apiUrl().'/data/2.5/forecast', [
            'lat' => $coords['lat'],
            'lon' => $coords['lon'],
            'appid' => $this->apiKey(),
            'units' => 'metric',
            'lang' => 'es',
        ]);

        if (! $weather->successful()) {
            return [
                'success' => false,
                'message' => 'No se ha encontrado la previsión del tiempo para '.$location['locality'],
            ];
        }

        $dataWeather = collect($weather['list'])->filter(function ($entry) use ($startDate, $endDate) {
            return $entry['dt'] >= $startDate && $entry['dt'] <= $endDate;
        })->values();

        if ($dataWeather->isEmpty()) {
            // Sin previsión para esas fechas (normal si el viaje queda más
            // allá de los ~5 días que cubre el pronóstico): no es un error
            // de la API, así que se marca para no contarlo como fallo.
            return [
                'success' => false,
                'out_of_range' => true,
                'message' => 'Aún no hay previsión para las fechas de '.$location['locality']
                    .': el pronóstico solo cubre los próximos 5 días',
            ];
        }

        return [
            'success' => true,
            'message' => 'Previsión del tiempo añadida a la localidad '.$location['locality'],
            'data' => $dataWeather,
        ];
    }

    /**
     * Equivalente a getWeatherForecastFromApi con la forma que usaba
     * WeatherSyncService (ahora unificado aquí).
     */
    public function fetchForecast(Location $location, string $startDate, string $endDate): array
    {
        return $this->getWeatherForecastFromApi($location, $startDate, $endDate);
    }

    public function saveWeatherForecastToLocationTrip(LocationTrip $locationTrip, $dataWeather)
    {
        foreach ($dataWeather as $entry) {
            $locationTrip->weatherForecasts()->create([
                'temperature' => $entry['main']['temp'],
                'rain_probability' => $entry['pop'] * 100,
                'forecast' => $entry['weather'][0]['main'],
                'day' => date('Y-m-d', $entry['dt']),
                'time' => date('H:i', $entry['dt']),
            ]);
        }

        return [
            'success' => true,
            'message' => 'Previsiones del tiempo añadidas en base de datos con éxito',
        ];
    }

    public function syncWeatherForecastToLocationTrip(LocationTrip $locationTrip, $dataWeather)
    {
        // Reemplazo atómico: borrar e insertar en una transacción para no
        // duplicar filas si el segundo guardado repite el primero. Se devuelve
        // lo que devuelve la transacción: sin este return, quien llama recibe
        // null y leer ['success'] rompe con 500.
        return DB::transaction(function () use ($locationTrip, $dataWeather) {
            // 1.Elimino previsiones antiguas
            $locationTrip->weatherForecasts()->delete();

            // 2.Uso la función save para guardar las nuevas
            return $this->saveWeatherForecastToLocationTrip($locationTrip, $dataWeather);
        });
    }

    /**
     * Equivalente a syncWeatherForecastToLocationTrip con la forma que usaba
     * WeatherSyncService (ahora unificado aquí). Delega la persistencia para
     * no duplicar el bucle delete+create.
     */
    public function syncToLocationTrip(LocationTrip $locationTrip, $weatherData): array
    {
        $result = $this->syncWeatherForecastToLocationTrip($locationTrip, $weatherData);

        return [
            'success' => $result['success'],
            'message' => 'Weather forecasts synced',
            'data' => collect($weatherData)->values()->all(),
        ];
    }
}
