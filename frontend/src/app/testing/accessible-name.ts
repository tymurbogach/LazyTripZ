// Ayuda para los specs de accesibilidad (F13).
// Juzga el nombre accesible como un navegador:
// - Campos (input, select, textarea): etiquetas asociadas del navegador
//   ((el as HTMLInputElement).labels; una etiqueta envolvente con for=""
//   no cuenta), aria-labelledby resuelto a identificadores existentes con
//   texto, aria-label y title. El marcador de posición no da nombre.
//   Los subárboles con aria-hidden="true" (p. ej. el "*" visible de
//   obligatorio) nunca cuentan como nombre, igual que en el navegador.
// - Botones y enlaces: texto propio del elemento sin los subárboles con
//   aria-hidden="true", pero con el texto de .sr-only y el atributo alt de
//   img; además aria-labelledby resuelto, aria-label y title.
// - Los iconos con aria-hidden="true" no aportan nombre: un botón que solo
//   muestra una ligadura como "close" necesita aria-label.
const SELECTOR = 'input, select, textarea, button, a[href]';

// Texto de un elemento sin los subárboles ocultos para lectores.
function textoVisible(elemento: Element): string {
  const copia = elemento.cloneNode(true) as Element;
  copia.querySelectorAll('[aria-hidden="true"]').forEach((nodo) => nodo.remove());
  return (copia.textContent ?? '').trim();
}

function textoResueltoPorIds(referido: string, documento: Document | null): string {
  if (!documento) return '';
  const partes = referido.trim().split(/\s+/).filter(Boolean);
  const textos: string[] = [];
  for (const id of partes) {
    const objetivo = documento.getElementById(id);
    if (!objetivo) return '';
    const texto = textoVisible(objetivo);
    if (!texto) return '';
    textos.push(texto);
  }
  return textos.join(' ').trim();
}

function textoPropio(elemento: Element): string {
  const copia = elemento.cloneNode(true) as Element;
  copia.querySelectorAll('[aria-hidden="true"]').forEach((nodo) => nodo.remove());
  const alternativas = Array.from(copia.querySelectorAll('img'))
    .map((img) => img.getAttribute('alt')?.trim() ?? '')
    .filter(Boolean)
    .join(' ');
  const texto = (copia.textContent ?? '').trim();
  return [texto, alternativas].filter(Boolean).join(' ').trim();
}

function nombrePorEtiquetasNavegador(elemento: Element): string {
  const conEtiquetas = elemento as HTMLInputElement;
  const etiquetas = conEtiquetas.labels;
  if (!etiquetas || etiquetas.length === 0) return '';
  for (const etiqueta of Array.from(etiquetas)) {
    // Una etiqueta envolvente con for="" no etiqueta ningún control.
    if (etiqueta.hasAttribute('for') && (etiqueta.getAttribute('for') ?? '') === '') {
      continue;
    }
    // Sin el "*" visible (aria-hidden): el navegador tampoco lo cuenta.
    const texto = textoVisible(etiqueta);
    if (texto) return texto;
  }
  return '';
}

// Describe cada control sin nombre para que el fallo del spec diga cuál es.
export function controlesSinNombre(raiz: Element): string[] {
  const sinNombre: string[] = [];
  const documento = raiz.ownerDocument ?? null;
  raiz.querySelectorAll(SELECTOR).forEach((elemento) => {
    const etiqueta = elemento.tagName.toLowerCase();
    if (elemento.getAttribute('type') === 'hidden') return;
    if (elemento.hasAttribute('hidden')) return;
    if (elemento.getAttribute('aria-hidden') === 'true') return;

    if (elemento.getAttribute('aria-label')?.trim()) return;
    const referido = elemento.getAttribute('aria-labelledby')?.trim() ?? '';
    if (referido) {
      if (textoResueltoPorIds(referido, documento)) return;
    }

    if (etiqueta === 'input' || etiqueta === 'select' || etiqueta === 'textarea') {
      if (nombrePorEtiquetasNavegador(elemento)) return;
      if (elemento.getAttribute('title')?.trim()) return;
    } else {
      if (textoPropio(elemento)) return;
      if (elemento.getAttribute('title')?.trim()) return;
    }

    const pista =
      elemento.getAttribute('aria-label') ??
      elemento.getAttribute('id') ??
      elemento.className ??
      etiqueta;
    sinNombre.push(`${etiqueta} sin nombre (${String(pista).slice(0, 60)})`);
  });
  return sinNombre;
}
