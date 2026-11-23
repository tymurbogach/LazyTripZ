<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Revoca los tokens de acceso activos cuya caducidad supere el plazo
     * nuevo de la sesión (7 días desde ahora, decisión F07).
     */
    public function up(): void
    {
        DB::table('oauth_access_tokens')
            ->where('revoked', false)
            ->where('expires_at', '>', now()->addDays(7))
            ->update(['revoked' => true]);
    }

    /**
     * No-op intencionado: revocar es una acción de seguridad puntual sobre
     * datos existentes, no hay estado de esquema que revertir.
     */
    public function down(): void
    {
        //
    }
};
