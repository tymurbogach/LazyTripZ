// Extrae el primer mensaje de validación del 422 para mostrarlo tal cual.
// Se comparte entre el diario y el perfil para no duplicar la lógica.
export function mensajeError(
  err: { error?: { message?: string; data?: unknown } },
  defecto: string,
): string {
  const datos = err?.error?.data;
  if (datos && typeof datos === 'object') {
    for (const valor of Object.values(datos)) {
      const lista = Array.isArray(valor) ? valor : [valor];
      const texto = lista.find((v): v is string => typeof v === 'string');
      if (texto) return texto;
    }
  }
  return err?.error?.message || defecto;
}

// Mensaje en español para errores HTTP del wizard (incluye 429).
// El limitador de Laravel responde 429 en inglés:
// se traduce para no mostrar inglés en el flujo del wizard.
export function mensajeHttp(
  err: { status?: number; error?: { message?: string; data?: unknown } },
  defecto: string,
): string {
  const texto = (err?.error?.message ?? '').toLowerCase();
  if (err?.status === 429 || texto.includes('too many attempts')) {
    return 'Has superado el límite de peticiones. Espera un minuto e inténtalo de nuevo.';
  }
  return mensajeError(err, defecto);
}
