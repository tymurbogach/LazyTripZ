<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTripRequest;
use App\Http\Requests\UpdateTripRequest;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TripController extends Controller
{
    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreTripRequest $request)
    {
        $trip = Trip::create($request->validated());

        $trip->users()->attach($request->user()->id, [
            'permission' => 'admin',
        ]);

        return $this->sendResponse(true, 'Viaje creado con éxito', $trip, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Trip $trip)
    {
        $this->authorize('view', $trip);
        $tripArray = $trip->toArray();
        $tripArray['last_weather_sync_at'] = $trip->last_weather_sync_at
            ? Carbon::parse($trip->last_weather_sync_at)->setTimezone('Europe/Madrid')->format('Y-m-d H:i:s')
            : null;

        return $this->sendResponse(true, 'Trip successfully retrieved', $tripArray);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateTripRequest $request, Trip $trip)
    {
        $this->authorize('update', $trip);
        $params = $request->validated();

        if (empty($params)) {
            return $this->sendResponse(false, 'No data to update');
        }

        $trip->update($params);
        $trip->refresh();

        return $this->sendResponse(true, 'Trip successfully updated', $trip);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Trip $trip)
    {
        $this->authorize('delete', $trip);
        // Los ficheros del diario se recogen antes y se borran del disco
        // solo después de confirmar la transacción.
        $images = $trip->diaries()->whereNotNull('image_path')->pluck('image_path')->all();
        DB::transaction(function () use ($trip) {
            $trip->delete();
        });
        foreach ($images as $path) {
            if ($path) {
                Storage::disk('public')->delete($path);
            }
        }

        return $this->sendResponse(true, 'Trip successfully deleted', $trip);
    }
}
