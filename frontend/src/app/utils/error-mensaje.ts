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
