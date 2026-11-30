<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class UserController extends Controller
{
	/**
    * Display profile user.
    */
	public function show(Request $request) {
        return $this->sendResponse(true, 'User data successfully retrieved', $request->user());
    }

    /**
    * Update the specified resource in storage.
    */
    public function update(Request $request) {
        try {
            $params = $request->validate([
                'name' => 'string|max:32',
                'email' => 'email|max:32|unique:users',
                'number_phone' => 'string|max:16|unique:users',
                'username' => 'string|max:32|unique:users',
                'current_password' => 'nullable|string',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = $request->user();
        // M4: cambiar el email exige la contraseña actual, salvo que la cuenta
        // aún deba fijarla (must_set_password) porque no conoce ninguna.
        if (array_key_exists('email', $params) && $params['email'] !== $user->email && !$user->must_set_password) {
            if (!isset($params['current_password']) || !Hash::check($params['current_password'], $user->password)) {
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
    public function setPassword(Request $request) {
        $user = $request->user();
        try {
            // M4: cambiar la contraseña exige la actual, salvo que la cuenta
            // aún deba fijarla (must_set_password) porque no conoce ninguna.
            $request->validate([
                'current_password' => $user->must_set_password ? 'nullable|string' : 'required|string',
                'password' => 'required|string|min:8|confirmed',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        if (!$user->must_set_password && !Hash::check($request->input('current_password'), $user->password)) {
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

    // Función para buscar usuarios por nombre de usuario y que me devuelva como máx 3 resultados
    public function searchUsers(Request $request, Trip $trip) {
        try {
            $param = $request->validate([
                'query' => 'required|string|max:32',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        // Obtengo los IDs de los usuarios ya añadidos al viaje
        $addedUserIds = $trip->users()->pluck('users.id')->toArray();

        // Realizo la búsqueda de usuarios que coincidan con el query y que no estén en los IDs de usuarios añadidos.
        // Escapo los comodines de LIKE para que % y _ se busquen literales.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $param['query']);
        $users = User::whereRaw('username LIKE ? ESCAPE ?', ['%' . $escaped . '%', '\\'])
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
    public function updateAvatar(Request $request) {
        try {
            $request->validate([
                'avatar' => 'required|image|mimes:jpeg,png,jpg,gif,webp|extensions:jpeg,png,jpg,gif,webp|max:5120',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->sendResponse(false, 'Validation error', $e->errors(), 422);
        }

        $user = $request->user();

        DB::beginTransaction();
        try {
            if ($user->avatar) {
                Storage::disk('public')->delete($user->avatar);
            }

            $image = $request->file('avatar');
            // Nombre y extensión los elige el servidor desde el contenido.
            $avatarPath = $image->store('avatars', 'public');

            $user->avatar = $avatarPath;
            $user->save();

            DB::commit();
            return $this->sendResponse(true, 'Avatar actualizado con éxito', $user->fresh());
        } catch (\Exception $e) {
            DB::rollBack();
            Storage::disk('public')->delete($avatarPath ?? '');
            return $this->sendResponse(false, 'Error al actualizar el avatar', [], 500);
        }
    }
}
