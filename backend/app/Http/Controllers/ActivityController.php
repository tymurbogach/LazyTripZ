<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ActivityController extends Controller
{
    // Función para recoger modelo de localidad en bd y comprobar que los datos de destino y fecha son correctos
    private function checkDataActivity($activity, Trip $trip)
    {
        // 1.Busco la localización que coincida con la localización de la actividad
        $location = Location::where('locality', $activity['locality'])->first();
        if (! $location) {
            return [
                'success' => false,
                'message' => 'Destino '.$activity['locality'].' no encontrado en la base de datos',
                'data' => null,
                'status' => 404,
            ];
        }

        // 2.Busco las fechas de la localización asociada al viaje
        $locationTrip = $trip->locations()->where('locations.id', $location->id)->first();
        if (! $locationTrip) {
            return [
                'success' => false,
                'message' => 'El destino '.$location->locality.' no está asociado al viaje',
                'data' => null,
                'status' => 200,
            ];
        }

        // 3.Compruebo que la fecha de la actividad esté dentro del rango de fechas de la localización en el viaje
        $start = Carbon::parse($locationTrip->pivot->start_date);
        $end = Carbon::parse($locationTrip->pivot->end_date);
        $activityDay = Carbon::parse($activity['day']);

        if ($activityDay->lt($start) || $activityDay->gt($end)) {
            return [
                'success' => false,
                'message' => 'El día '.$activity['day'].' no está dentro del rango de fechas de '.$location->locality.' '.$start.' - '.$end,
                'data' => null,
                'status' => 200,
            ];
        }

        return [
            'success' => true,
            'message' => 'Datos de la actividad comprobados con éxito',
            'data' => $location,
            'status' => 200,
        ];
    }

    public function getActivitiesFromTrip(Trip $trip)
    {
        $activities = $trip->activities()->with('location')->get();

        return $this->sendResponse(true, 'Actividades del viaje obtenidas con éxito', $activities);
    }

    // Recorta los espacios de time_of_day antes de validar: la UI puede
    // enviar el valor con espacios y el in: lo rechazaría.
    private function trimTimeOfDay(Request $request)
    {
        $activities = $request->input('activities');
        if (! is_array($activities)) {
            return;
        }

        foreach ($activities as $i => $activity) {
            if (is_array($activity) && isset($activity['time_of_day']) && is_string($activity['time_of_day'])) {
                $activities[$i]['time_of_day'] = trim($activity['time_of_day']);
            }
        }

        $request->merge(['activities' => $activities]);
    }

    public function addActivitiesToTrip(Request $request, Trip $trip)
    {
        $this->trimTimeOfDay($request);

        try {
            $params = $request->validate([
                'activities' => 'required|array',
                'activities.*.description' => 'required|string|max:200',
                'activities.*.day' => 'required|date',
                'activities.*.time_of_day' => 'nullable|in:morning,afternoon,evening',
                'activities.*.locality' => 'required|string|max:64',
            ]);
        } catch (\Exception $e) {
            return $this->sendResponse(false, 'Validation error', $e->getMessage(), 422);
        }

        foreach ($params['activities'] as $activity) {
            $response = $this->checkDataActivity($activity, $trip);

            if ($response['success']) {
                // Creo la actividad en el viaje y la asocio a la localización
                $trip->activities()->create([
                    'description' => $activity['description'],
                    'day' => $activity['day'],
                    'time_of_day' => $activity['time_of_day'] ?? null,
                    'location_id' => $response['data']->id,
                ]);
            } else {
                return $this->sendResponse(false, $response['message'], $response['data'], $response['status']);
            }
        }

        return $this->sendResponse(true, 'Actividades añadidas al viaje con éxito', $trip->activities);
    }

    public function updateActivitiesFromTrip(Request $request, Trip $trip)
    {
        $this->trimTimeOfDay($request);

        try {
            // stopOnFirstFailure: si el array ya falla, no se lanzan las
            // consultas `exists` por elemento.
            $params = Validator::make($request->all(), [
                'activities' => 'required|array',
                'activities.*.id' => 'required|integer|exists:activities,id',
                'activities.*.description' => 'required|string|max:200',
                'activities.*.day' => 'required|date',
                'activities.*.time_of_day' => 'nullable|in:morning,afternoon,evening',
                'activities.*.locality' => 'required|string|max:64',
            ])->stopOnFirstFailure()->validate();
        } catch (\Exception $e) {
            return $this->sendResponse(false, 'Validation error', $e->getMessage(), 422);
        }

        foreach ($params['activities'] as $activity) {
            $response = $this->checkDataActivity($activity, $trip);

            if ($response['success']) {
                // Compruebo la existencia de la actividad en el viaje y la actualizo
                $existingActivity = $trip->activities()->where('id', $activity['id'])->first();
                if (! $existingActivity) {
                    continue;
                }
                $existingActivity->update([
                    'description' => $activity['description'],
                    'day' => $activity['day'],
                    'time_of_day' => $activity['time_of_day'] ?? null,
                    'location_id' => $response['data']->id,
                ]);
            } else {
                return $this->sendResponse(false, $response['message'], $response['data'], $response['status']);
            }
        }

        return $this->sendResponse(true, 'Actividades del viaje actualizadas con éxito', $trip->activities);
    }

    public function removeActivitiesFromTrip(Request $request, Trip $trip)
    {
        try {
            // stopOnFirstFailure: si el array ya falla, no se lanzan las
            // consultas `exists` por elemento.
            $params = Validator::make($request->all(), [
                'activities' => 'required|array',
                'activities.*.id' => 'required|exists:activities,id',
            ])->stopOnFirstFailure()->validate();
        } catch (\Exception $e) {
            return $this->sendResponse(false, 'Validation error', $e->getMessage(), 422);
        }

        foreach ($params['activities'] as $activity) {
            // 1.Busco la actividad en el viaje
            $activityToRemove = $trip->activities()->find($activity['id']);
            if (! $activityToRemove) {
                continue;
            }
            // 2.Elimino la actividad
            $activityToRemove->delete();
        }

        return $this->sendResponse(true, 'Actividades eliminadas del viaje con éxito', null);
    }
}
