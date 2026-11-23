<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Sustituye cualquier contraseña conocida ('changeme', usada en el alta
     * con Google) por una aleatoria de 40 caracteres.
     */
    public function up(): void
    {
        DB::table('users')->select('id', 'password')->orderBy('id')->chunkById(200, function ($users) {
            foreach ($users as $user) {
                if (Hash::check('changeme', (string) $user->password)) {
                    DB::table('users')->where('id', $user->id)->update([
                        'password' => Hash::make(Str::random(40)),
                    ]);
                }
            }
        });
    }

    /**
     * No reversible: las contraseñas aleatorias no se pueden recuperar.
     */
    public function down(): void
    {
        //
    }
};
