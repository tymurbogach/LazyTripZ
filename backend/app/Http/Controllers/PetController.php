<?php

namespace App\Http\Controllers;

use App\Models\Pet;
use App\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PetController extends Controller
{
    public function addPetsToTrip(Request $request, Trip $trip)
    {
        try {
            // Sin max: por petición: el tope de 10 por viaje ya rechaza
            // cualquier exceso (con 0 guardadas, 11 nuevas superan el tope),
            // así que un max:10 aquí sería redundante e imposible de probar
            // por separado.
            $params = $request->validate([
                'pets' => 'required|array|min:1',
                'pets.*.type' => 'required|in:dog,cat',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        // Tope 10 mascotas por viaje: el seeder crea 1-2, la UI solo distingue
        // dog/cat y el prompt de mascotas crece con cada animal.
        if ($trip->pets()->count() + count($params['pets']) > 10) {
            return $this->sendResponse(false, 'Validation error', ['pets' => ['El viaje no puede tener más de 10 mascotas.']], 422);
        }

        DB::beginTransaction();

        try {
            foreach ($params['pets'] as $data) {
                $trip->pets()->create($data);
            }

            DB::commit();

            return $this->sendResponse(true, 'Pets successfully added to trip', $trip->pets, 201);

        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendResponse(false, 'Ha ocurrido un error añadiendo mascotas al viaje', [], 500);
        }
    }

    public function removePetsFromTrip(Request $request, Trip $trip)
    {
        try {
            // Tope 10: un viaje nunca guarda más de 10 mascotas.
            // stopOnFirstFailure: si el array ya falla, no se lanzan las
            // consultas `exists` por elemento.
            $params = Validator::make($request->all(), [
                'pets' => 'required|array|min:1|max:10',
                'pets.*.id' => 'required|integer|min:1|exists:pets,id',
            ])->stopOnFirstFailure()->validate();
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $petsId = array_column($params['pets'], 'id');
        Pet::whereIn('id', $petsId)->where('trip_id', $trip->id)->delete();

        return $this->sendResponse(true, 'Pets successfully removed from trip', null);
    }

    public function getPetsFromTrip(Trip $trip)
    {
        return $this->sendResponse(true, 'Pets retrieved successfully', $trip->pets);
    }
}
