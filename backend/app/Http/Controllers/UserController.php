<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeleteAccountRequest;
use App\Models\Activity;
use App\Models\Diary;
use App\Models\LocationTrip;
use App\Models\Pet;
use App\Models\PetRecommendation;
use App\Models\Recommendation;
use App\Models\Trip;
use App\Models\User;
use App\Models\WeatherForecast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /**
     * Display profile user.
     */
    public function show(Request $request)
    {
        return $this->sendResponse(true, 'User data successfully retrieved', $request->user());
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request)
    {
        try {
            $params = $request->validate([
                'name' => 'string|max:32',
                'email' => 'email|max:32|unique:users',
                'number_phone' => 'string|max:16|unique:users',
                'username' => 'string|max:32|unique:users',
                'current_password' => 'nullable|string',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = $request->user();
        // M4: cambiar el email exige la contraseña actual, salvo que la cuenta
        // aún deba fijarla (must_set_password) porque no conoce ninguna.
        if (array_key_exists('email', $params) && $params['email'] !== $user->email && ! $user->must_set_password) {
            if (! isset($params['current_password']) || ! Hash::check($params['current_password'], $user->password)) {
                return $this->sendResponse(false, 'Validation error', ['current_password' => ['La contraseña actual no es correcta.']], 422);
            }
        }
        unset($params['current_password']);
        // B1: si el email cambia, la verificación anterior ya no vale.
        // Se rellena y se comprueba isDirty antes de guardar.
        $user->fill($params);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        $user->save();

        return $this->sendResponse(true, 'User successfully updated', $user);
    }

    // Función para cambiar la contraseña temporal generada cuando te registras por Google
    public function setPassword(Request $request)
    {
        $user = $request->user();
        try {
            // M4: cambiar la contraseña exige la actual, salvo que la cuenta
            // aún deba fijarla (must_set_password) porque no conoce ninguna.
            $request->validate([
                'current_password' => $user->must_set_password ? 'nullable|string' : 'required|string',
                'password' => 'required|string|min:8|confirmed',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        if (! $user->must_set_password && ! Hash::check($request->input('current_password'), $user->password)) {
            return $this->sendResponse(false, 'Validation error', ['current_password' => ['La contraseña actual no es correcta.']], 422);
        }

        $user->password = bcrypt($request->password);
        $user->must_set_password = false;
        $user->save();

        // Tras el cambio solo sigue válida la sesión actual.
        $actual = $user->token();
        if ($actual) {
            $user->tokens()->where('id', '!=', $actual->id)->update(['revoked' => true]);
        }

        return $this->sendResponse(true, 'User password successfully updated');
    }

    /**
     * Vista previa del borrado de cuenta: viajes donde el usuario es el
     * último admin y quedan más miembros, con miembros minimizados.
     */
    public function deletionPreview(Request $request)
    {
        $user = $request->user();

        $trips = $this->soleAdminTrips($user)->map(function ($trip) use ($user) {
            return [
                'id' => $trip->id,
                'name' => $trip->name,
                'members' => $trip->users
                    ->where('id', '!=', $user->id)
                    ->map(function ($member) {
                        return [
                            'id' => $member->id,
                            'name' => $member->name,
                            'username' => $member->username,
                            'avatar_url' => $member->avatar_url,
                            'permission' => $member->pivot->permission,
                        ];
                    })->values(),
            ];
        })->values();

        return $this->sendResponse(true, 'Viajes que requieren decisión', ['trips' => $trips]);
    }

    /**
     * Borrado total de la cuenta en una sola transacción. Los ficheros se
     * borran del disco solo después de confirmar la transacción.
     */
    public function destroy(DeleteAccountRequest $request)
    {
        $user = $request->user()->fresh();

        // Las cuentas Google sin contraseña propia deben fijarla antes.
        if ($user->must_set_password) {
            return $this->sendResponse(false, 'Debes fijar una contraseña antes de borrar tu cuenta', ['must_set_password' => true], 403);
        }

        if (! Hash::check((string) $request->input('current_password'), $user->password)) {
            return $this->sendResponse(false, 'La contraseña actual no es correcta.', ['current_password' => ['La contraseña actual no es correcta.']], 422);
        }

        $pending = $this->soleAdminTrips($user);
        $decisions = collect($request->input('decisions', []))->keyBy('trip_id');

        foreach ($pending as $trip) {
            $decision = $decisions->get($trip->id);
            if (! $this->isValidDecision($trip, $user->id, $decision)) {
                return $this->sendResponse(false, 'Faltan decisiones para borrar tu cuenta', ['trips' => $this->previewPayload($trip, $user->id)], 422);
            }
        }

        // Endurecimiento: ninguna decisión puede apuntar fuera de los viajes
        // que requieren decisión (pending) o de un solo miembro (borrado
        // automático). Un miembro raso o co-admin no último no puede borrar
        // un viaje compartido con action=delete.
        $userTripsForValidation = $user->trips()->with('users')->get()->keyBy('id');
        $pendingIds = $pending->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($decisions as $rawTripId => $decision) {
            $tripId = (int) $rawTripId;
            $trip = $userTripsForValidation->get($tripId);
            if (! $trip) {
                return $this->sendResponse(false, 'Faltan decisiones para borrar tu cuenta', ['trips' => $pending->map(fn ($t) => $this->previewPayload($t, $user->id))->all()], 422);
            }
            $isSole = $trip->users->count() <= 1;
            $isPending = in_array($tripId, $pendingIds, true);
            if ($isSole) {
                $ok = is_array($decision)
                    && ($decision['action'] ?? null) === 'delete'
                    && filter_var($decision['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if (! $ok) {
                    return $this->sendResponse(false, 'Faltan decisiones para borrar tu cuenta', ['trips' => $this->previewPayload($trip, $user->id)], 422);
                }

                continue;
            }
            if ($isPending) {
                if (! $this->isValidDecision($trip, $user->id, $decision)) {
                    return $this->sendResponse(false, 'Faltan decisiones para borrar tu cuenta', ['trips' => $this->previewPayload($trip, $user->id)], 422);
                }

                continue;
            }

            return $this->sendResponse(false, 'Faltan decisiones para borrar tu cuenta', ['trips' => $this->previewPayload($trip, $user->id)], 422);
        }

        $files = [];
        DB::transaction(function () use ($user, $pending, $pendingIds, $decisions, &$files) {
            $userId = $user->id;

            // Ficheros del usuario: avatar y entradas de diario en todos los viajes.
            if ($user->avatar && $user->avatar !== 'avatars/default.jpg') {
                $files[] = $user->avatar;
            }
            $ownImages = Diary::where('user_id', $userId)->whereNotNull('image_path')->pluck('image_path')->all();
            $files = array_merge($files, $ownImages);

            // Viajes que desaparecen: de un solo miembro o con borrado confirmado
            // en un viaje pendiente. Nada fuera de esos dos casos se borra.
            $userTrips = $user->trips()->with('users')->get();
            $tripsToDelete = [];
            foreach ($userTrips as $trip) {
                if ($trip->users->count() <= 1) {
                    $tripsToDelete[] = $trip;

                    continue;
                }
                if (! in_array((int) $trip->id, $pendingIds, true)) {
                    continue;
                }
                $decision = $decisions->get($trip->id);
                if (is_array($decision)
                    && ($decision['action'] ?? null) === 'delete'
                    && filter_var($decision['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)
                ) {
                    $tripsToDelete[] = $trip;
                }
            }

            // Ficheros de los viajes que desaparecen (también de otros miembros).
            foreach ($tripsToDelete as $trip) {
                $tripImages = $trip->diaries()->whereNotNull('image_path')->pluck('image_path')->all();
                $files = array_merge($files, $tripImages);
            }

            // Tokens de Passport (sin FK) y sus refresh tokens.
            $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $userId)->pluck('id');
            if ($tokenIds->isNotEmpty()) {
                DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->delete();
                DB::table('oauth_access_tokens')->where('user_id', $userId)->delete();
            }

            // Traspasos: el miembro elegido pasa a ser admin (solo en pending
            // y a un miembro real, ya validado antes de la transacción).
            foreach ($pending as $trip) {
                $decision = $decisions->get($trip->id);
                if (is_array($decision)
                    && ($decision['action'] ?? null) === 'transfer'
                    && $this->isValidDecision($trip, $userId, $decision)
                ) {
                    $trip->users()->updateExistingPivot($decision['new_admin_user_id'], ['permission' => 'admin']);
                }
            }

            // Viajes que desaparecen con todos sus datos (las ubicaciones se
            // comparten y nunca se borran: solo caen las filas pivote).
            foreach ($tripsToDelete as $trip) {
                $this->deleteTripData($trip);
            }

            // Diario del usuario en los viajes que sobreviven.
            Diary::where('user_id', $userId)->delete();

            // Salida del resto de viajes y borrado de la cuenta.
            DB::table('trip_user')->where('user_id', $userId)->delete();
            $user->delete();
        });

        foreach (array_unique($files) as $path) {
            if ($path) {
                Storage::disk('public')->delete($path);
            }
        }

        return $this->sendResponse(true, 'Cuenta eliminada con éxito');
    }

    /**
     * Viajes donde el usuario es el único admin y quedan más miembros:
     * requieren una decisión (traspaso o borrado) antes de borrar la cuenta.
     */
    private function soleAdminTrips(User $user)
    {
        return $user->trips()->with('users')->get()->filter(function ($trip) use ($user) {
            if ($trip->users->count() <= 1) {
                return false;
            }
            $admins = $trip->users->filter(function ($member) {
                return $member->pivot->permission === 'admin';
            });

            return $admins->count() === 1 && $admins->first()->id === $user->id;
        })->values();
    }

    /**
     * Forma minimizada de un viaje pendiente para la vista previa y el 422.
     */
    private function previewPayload(Trip $trip, int $userId): array
    {
        return [
            'id' => $trip->id,
            'name' => $trip->name,
            'members' => $trip->users
                ->where('id', '!=', $userId)
                ->map(function ($member) {
                    return [
                        'id' => $member->id,
                        'name' => $member->name,
                        'username' => $member->username,
                        'avatar_url' => $member->avatar_url,
                        'permission' => $member->pivot->permission,
                    ];
                })->values()->all(),
        ];
    }

    /**
     * Una decisión vale si traspasa a un miembro del viaje o confirma el
     * borrado del viaje entero con confirmación explícita.
     */
    private function isValidDecision(Trip $trip, int $userId, mixed $decision): bool
    {
        if (! is_array($decision)) {
            return false;
        }
        $action = $decision['action'] ?? null;
        if ($action === 'transfer') {
            $successor = $decision['new_admin_user_id'] ?? null;
            if (! $successor || (int) $successor === $userId) {
                return false;
            }

            return $trip->users->contains(function ($member) use ($successor) {
                return (int) $member->id === (int) $successor;
            });
        }
        if ($action === 'delete') {
            return filter_var($decision['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    /**
     * Borra un viaje con todas sus filas (las ubicaciones nunca se borran).
     */
    private function deleteTripData(Trip $trip): void
    {
        $tripId = $trip->id;

        Diary::where('trip_id', $tripId)->delete();
        Recommendation::where('trip_id', $tripId)->delete();
        $petIds = Pet::where('trip_id', $tripId)->pluck('id');
        if ($petIds->isNotEmpty()) {
            PetRecommendation::whereIn('pet_id', $petIds)->delete();
            Pet::where('trip_id', $tripId)->delete();
        }
        Activity::where('trip_id', $tripId)->delete();
        $locationTripIds = LocationTrip::where('trip_id', $tripId)->pluck('id');
        if ($locationTripIds->isNotEmpty()) {
            WeatherForecast::whereIn('location_trip_id', $locationTripIds)->delete();
            LocationTrip::where('trip_id', $tripId)->delete();
        }
        DB::table('trip_user')->where('trip_id', $tripId)->delete();
        $trip->delete();
    }

    // Función para buscar usuarios por nombre de usuario y que me devuelva como máx 3 resultados
    public function searchUsers(Request $request, Trip $trip)
    {
        try {
            $param = $request->validate([
                'query' => 'required|string|max:32',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        // Obtengo los IDs de los usuarios ya añadidos al viaje
        $addedUserIds = $trip->users()->pluck('users.id')->toArray();

        // Realizo la búsqueda de usuarios que coincidan con el query y que no estén en los IDs de usuarios añadidos.
        // Escapo los comodines de LIKE para que % y _ se busquen literales.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $param['query']);
        $users = User::whereRaw('username LIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\'])
            ->whereNotIn('id', $addedUserIds)
            ->limit(3)
            ->get();

        // Respuesta minimizada: solo datos identificativos.
        // `permission` es null porque estos usuarios aún no son miembros.
        $results = $users->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'avatar_url' => $user->avatar_url,
                'permission' => null,
            ];
        })->values();

        return $this->sendResponse(true, 'Users successfully retrieved', $results);
    }

    /**
     * Actualiza el avatar del usuario. Transacción DB garantiza consistencia:
     * si falla el guardado en disco, el modelo no se actualiza.
     */
    public function updateAvatar(Request $request)
    {
        try {
            $request->validate([
                'avatar' => 'required|image|mimes:jpeg,png,jpg,gif,webp|extensions:jpeg,png,jpg,gif,webp|max:5120',
            ]);
        } catch (ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = $request->user();

        DB::beginTransaction();
        try {
            $image = $request->file('avatar');
            // Nombre y extensión los elige el servidor desde el contenido.
            $avatarPath = $image->store('avatars', 'public');

            $previousAvatar = $user->avatar;
            $user->avatar = $avatarPath;
            $user->save();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Storage::disk('public')->delete($avatarPath ?? '');

            return $this->sendResponse(false, 'Error al actualizar el avatar', [], 500);
        }

        // Solo tras confirmar: el avatar anterior ya no lo referencia el usuario.
        // Si se borrara dentro de la transacción, un rollback dejaría al
        // usuario apuntando a un fichero inexistente.
        if ($previousAvatar && $previousAvatar !== $avatarPath) {
            Storage::disk('public')->delete($previousAvatar);
        }

        return $this->sendResponse(true, 'Avatar actualizado con éxito', $user->fresh());
    }
}
