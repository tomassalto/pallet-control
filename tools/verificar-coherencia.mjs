import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { resolve, relative, dirname, isAbsolute } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';

const autoridades = {
  BE: 'BACKEND-BIBLIA.md', FE: 'FRONTEND-BIBLIA.md', DO: 'DEVOPS-BIBLIA.md',
  SEC: 'SECURITY-BIBLIA.md', QA: 'QUALITY-BIBLIA.md',
};
const texto = (raiz, archivo) => readFileSync(resolve(raiz, archivo), 'utf8');
const noVacio = valor => typeof valor === 'string' && valor.trim().length > 0;
const rutaRelativa = ruta => noVacio(ruta) && !isAbsolute(ruta) && !/^[A-Za-z]:|\\|(^|\/)\.\.(\/|$)/.test(ruta);
const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');

export function validarEnlaces(raiz, archivo) {
  const errores = [];
  for (const [, destino] of texto(raiz, archivo).matchAll(/\[[^\]]+\]\(([^\s)]+)\)/g)) {
    if (/^(?:https?:|mailto:|#)/.test(destino)) continue;
    const ruta = resolve(dirname(resolve(raiz, archivo)), decodeURIComponent(destino.split('#')[0]));
    if (relative(raiz, ruta).startsWith('..') || !existsSync(ruta)) errores.push(`Enlace local inválido en ${archivo}: ${destino}`);
  }
  return errores;
}

export function catalogoNormas(raiz) {
  const normas = new Map();
  const errores = [];
  for (const [prefijo, archivo] of Object.entries(autoridades)) {
    if (!existsSync(resolve(raiz, archivo))) { errores.push(`Falta autoridad ${archivo}`); continue; }
    const documento = texto(raiz, archivo);
    const revisionHeredada = /\*\*Revisión de todas las secciones:\*\* \d{4}-\d{2}-\d{2}/.test(documento.split(/^## /m)[0]);
    let cantidad = 0;
    for (const coincidencia of documento.matchAll(/^## ((?:BE|FE|DO|SEC|QA)-[A-Z0-9-]+)\b[^\n]*\n[\s\S]*?(?=^## |$(?![\s\S]))/gm)) {
      cantidad++;
      const [seccion, id] = coincidencia;
      if (!id.startsWith(`${prefijo}-`)) errores.push(`Propietario incorrecto: ${id} en ${archivo}`);
      if (normas.has(id)) errores.push(`ID duplicado: ${id}`);
      if ((!revisionHeredada && !/\*\*Revisión:\*\* \d{4}-\d{2}-\d{2}/.test(seccion)) || !/### Fuentes oficiales/.test(seccion)) errores.push(`Faltan fecha/fuentes: ${id}`);
      normas.set(id, { archivo, texto: seccion });
    }
    if (!cantidad) errores.push(`Autoridad sin secciones: ${archivo}`);
  }
  if (!normas.size) errores.push('Catálogo normativo vacío');
  return { normas, errores };
}

export function validarRegistro(registro, { raiz, normas, ahora = Date.now() }) {
  const errores = [];
  for (const campo of ['id', 'objetivo', 'alcance', 'siguiente_paso']) {
    if (!noVacio(registro[campo])) errores.push(`Campo obligatorio: ${campo}`);
  }
  if (!/^[a-z0-9-]+$/.test(registro.id || '')) errores.push('ID de bloque inválido');
  if (!/^[a-f0-9]{40}$/.test(registro.base_sha || '')) errores.push('base_sha debe ser SHA completo');
  if (registro.zona !== 'America/Argentina/Buenos_Aires') errores.push('Zona horaria ausente o incorrecta');
  for (const campo of ['inicio', 'cierre']) {
    const valor = registro[campo];
    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00$/.test(valor || '') || !Number.isFinite(Date.parse(valor))) {
      errores.push(`Timestamp inválido: ${campo}`);
    } else {
      const local = new Intl.DateTimeFormat('sv-SE', { timeZone: registro.zona === 'America/Argentina/Buenos_Aires' ? registro.zona : 'UTC', dateStyle: 'short', timeStyle: 'medium' }).format(new Date(valor)).replace(' ', 'T');
      if (local !== valor.slice(0, 19)) errores.push(`Timestamp no corresponde a la zona/fecha: ${campo}`);
    }
  }
  if (Date.parse(registro.cierre) < Date.parse(registro.inicio) || Date.parse(registro.cierre) > ahora + 300000) errores.push('Cronología inválida');
  if (!['implementado', 'verificado', 'bloqueado', 'parcial'].includes(registro.estado)) errores.push('Estado inválido');
  if (typeof registro.desplegado !== 'boolean') errores.push('Declarar desplegado separadamente');
  if (!Array.isArray(registro.archivos) || !registro.archivos.length || !registro.archivos.every(rutaRelativa)) errores.push('Archivos cubiertos inválidos');
  if (!Array.isArray(registro.normas) || !registro.normas.length) errores.push('Falta aplicación normativa');
  for (const norma of registro.normas || []) {
    if (!normas.has(norma.id)) errores.push(`Norma desconocida: ${norma.id}`);
    if (!rutaRelativa(norma.evidencia) || !existsSync(resolve(raiz, norma.evidencia || '_ausente'))) errores.push(`Evidencia normativa inexistente: ${norma.id}`);
    if (!noVacio(norma.aplicacion)) errores.push(`Falta aplicación concreta: ${norma.id}`);
  }
  for (const archivo of ['PLAN.md', 'EJECUCION.md', 'AUDITORIA.md', 'DECISIONES.md']) {
    const impacto = registro.documentacion?.[archivo];
    if (!impacto || !['actualizado', 'no_aplica'].includes(impacto.estado) || !noVacio(impacto.motivo)) errores.push(`Impacto documental incompleto: ${archivo}`);
    if (impacto?.estado === 'actualizado' && !registro.archivos?.includes(archivo)) errores.push(`Documento actualizado fuera de cobertura: ${archivo}`);
    if (archivo === 'EJECUCION.md' && impacto?.estado !== 'actualizado') errores.push('El cierre significativo requiere EJECUCION actualizado');
  }
  if (!Array.isArray(registro.checks) || !registro.checks.length) errores.push('Faltan checks');
  for (const check of registro.checks || []) {
    if (!noVacio(check.comando) || !noVacio(check.detalle) || !['ok', 'fallo', 'pendiente', 'no_aplica'].includes(check.resultado)) errores.push('Check incompleto');
    if (registro.estado === 'verificado' && ['fallo', 'pendiente'].includes(check.resultado)) errores.push('Verificado con check pendiente/fallido');
    if (check.resultado === 'no_aplica' && (!noVacio(check.riesgo) || !noVacio(check.responsable) || !noVacio(check.vencimiento))) errores.push('Omisión sin riesgo, responsable y vencimiento');
  }
  if (!Array.isArray(registro.evidencias) || !registro.evidencias.length) errores.push('Faltan evidencias');
  for (const evidencia of registro.evidencias || []) {
    if (!noVacio(evidencia.alcance) || !noVacio(evidencia.origen)) errores.push('Evidencia sin alcance/origen');
    if (evidencia.tipo === 'versionada') {
      if (!rutaRelativa(evidencia.ruta) || !existsSync(resolve(raiz, evidencia.ruta || '_ausente'))) errores.push('Evidencia versionada inexistente');
    } else if (evidencia.tipo === 'externa') {
      if (!noVacio(evidencia.ruta) || !/^[a-f0-9]{64}$/.test(evidencia.sha256 || '')) errores.push('Evidencia externa sin ruta/hash');
    } else errores.push('Tipo de evidencia inválido');
  }
  return errores;
}

export function verificar(raiz, cambios = null) {
  const { normas, errores } = catalogoNormas(raiz);
  for (const archivo of ['AGENTS.md', 'ROUTER.md', 'PLAN.md', 'EJECUCION.md', 'DECISIONES.md', 'AUDITORIA.md', 'BIBLIAS-GOBERNANZA.md', 'DOMINIO.md', 'PRODUCTO.md', 'docs/CONTRATO-BLOQUES.md', '.agents/skills/pallet-bloques/SKILL.md']) {
    if (!existsSync(resolve(raiz, archivo))) errores.push(`Falta archivo obligatorio: ${archivo}`);
  }
  if (errores.length) return errores;
  for (const archivo of ['AGENTS.md', 'ROUTER.md', 'ROADMAP.md', 'docs/CONTRATO-BLOQUES.md', '.agents/skills/pallet-bloques/SKILL.md']) {
    if (!existsSync(resolve(raiz, archivo))) errores.push(`Falta ruta documental: ${archivo}`);
    else errores.push(...validarEnlaces(raiz, archivo));
  }
  for (const id of texto(raiz, 'ROUTER.md').matchAll(/\b(?:BE|FE|DO|SEC|QA)-[A-Z][A-Z0-9-]*\b/g)) {
    if (!normas.has(id[0])) errores.push(`Ruta huérfana: ${id[0]}`);
  }
  const agentes = texto(raiz, 'AGENTS.md');
  if (Buffer.byteLength(agentes) > 16384) errores.push('AGENTS supera 16 KiB; mover detalle a contexto selectivo');
  const paquete = JSON.parse(texto(raiz, 'pallet-frontend/package.json'));
  if (paquete.scripts?.test && /No frontend test runner exists|no (?:hay|existe) runner (?:de tests )?frontend/i.test(agentes)) errores.push('AGENTS contradice el runner frontend');
  if (/RESET_ON_STARTUP=true[^\n]*wipes all data/.test(agentes)) errores.push('AGENTS conserva descripción global obsoleta del reset');
  const habilidad = texto(raiz, '.agents/skills/pallet-bloques/SKILL.md');
  if (!/^---\r?\nname: pallet-bloques\r?\ndescription: [^\r\n]+\r?\n---/.test(habilidad)) errores.push('Frontmatter de skill inválido');
  const plan = texto(raiz, 'PLAN.md');
  if (!plan.includes('<!-- ESTADO-ACTUAL:INICIO -->') || !plan.includes('<!-- ESTADO-ACTUAL:FIN -->')) errores.push('Falta resumen actual delimitado en PLAN');
  const carpeta = resolve(raiz, 'docs/bloques');
  const registros = new Map();
  for (const nombre of existsSync(carpeta) ? readdirSync(carpeta).filter(n => n.endsWith('.json')) : []) {
    const ruta = `docs/bloques/${nombre}`;
    try {
      const registro = JSON.parse(texto(raiz, ruta));
      registros.set(ruta, registro);
      for (const error of validarRegistro(registro, { raiz, normas })) errores.push(`${ruta}: ${error}`);
      if (nombre !== `${registro.id}.json`) errores.push(`${ruta}: nombre e ID no coinciden`);
      if (!texto(raiz, 'EJECUCION.md').includes(ruta)) errores.push(`Cierre sin enlace en EJECUCION: ${ruta}`);
    } catch (error) { errores.push(`${ruta}: ${error.message}`); }
  }
  if (!registros.size) errores.push('No hay registros de cierre');
  if (cambios?.length) {
    const cierres = [...registros].filter(([ruta]) => cambios.includes(ruta));
    if (!cierres.length) errores.push('Cambio sin registro de cierre nuevo o actualizado');
    const cubiertos = new Set(cierres.flatMap(([, registro]) => registro.archivos || []));
    for (const ruta of cambios) if (!cubiertos.has(ruta)) errores.push(`Cambio sin cobertura de cierre: ${ruta}`);
    if (!cambios.includes('EJECUCION.md')) errores.push('El diff no actualiza EJECUCION');
  }
  const rutaManifiesto = 'tools/backup-produccion/MANIFIESTO-SHA256.txt';
  if (existsSync(resolve(raiz, 'tools/backup-produccion/INTEGRACION.md')) && !existsSync(resolve(raiz, rutaManifiesto))) errores.push('Paquete importado sin manifiesto');
  if (existsSync(resolve(raiz, rutaManifiesto))) {
    const bytes = readFileSync(resolve(raiz, rutaManifiesto));
    if (sha256(bytes) !== 'f78b9cecefeed16554facc0b5ad35711ba5722742b18d9c689c88c5eaf0c6195') errores.push('Cambió manifiesto del paquete importado; revisar proveniencia');
    for (const [, hash, nombre] of bytes.toString().matchAll(/^([a-f0-9]{64})  (.+)\r?$/gm)) {
      const ruta = `tools/backup-produccion/${nombre.trim()}`;
      if (!rutaRelativa(ruta) || !existsSync(resolve(raiz, ruta)) || sha256(readFileSync(resolve(raiz, ruta))) !== hash) errores.push(`Hash de importación incorrecto: ${ruta}`);
    }
  }
  return errores;
}

export function archivosCambiados(raiz, base) {
  if (!/^[a-f0-9]{40}$/.test(base)) throw new Error('--base exige un SHA completo, no una opción/ref ambigua');
  const git = args => execFileSync('git', args, { cwd: raiz, encoding: 'utf8' });
  git(['cat-file', '-e', `${base}^{commit}`]);
  return [...new Set([
    ...git(['diff', '--name-only', '--no-renames', '-z', base, '--']).split('\0'),
    ...git(['ls-files', '--others', '--exclude-standard', '-z']).split('\0'),
  ].filter(Boolean))].sort();
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    const argumentos = process.argv.slice(2);
    if (argumentos.length && (argumentos.length !== 2 || argumentos[0] !== '--base')) throw new Error('Uso: node tools/verificar-coherencia.mjs [--base SHA]');
    const raiz = fileURLToPath(new URL('../', import.meta.url));
    const errores = verificar(raiz, argumentos.length ? archivosCambiados(raiz, argumentos[1]) : null);
    if (errores.length) { console.error(errores.join('\n')); process.exitCode = 1; }
    else console.log('Coherencia mecánica OK. La aplicación semántica y el estado remoto requieren revisión/evidencia.');
  } catch (error) { console.error(error.message); process.exitCode = 1; }
}
