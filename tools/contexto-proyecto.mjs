import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { catalogoNormas } from './verificar-coherencia.mjs';

const raiz = fileURLToPath(new URL('../', import.meta.url));
const argumentos = process.argv.slice(2);
if (argumentos.length && (argumentos.length !== 2 || argumentos[0] !== '--ids')) {
  console.error('Uso: node tools/contexto-proyecto.mjs [--ids DO-CI,QA-GATE]');
  process.exit(1);
}
const { normas, errores } = catalogoNormas(raiz);
const ids = argumentos.length ? argumentos[1].split(',') : [];
for (const id of ids) if (!normas.has(id)) errores.push(`Norma desconocida: ${id}`);
if (errores.length) { console.error(errores.join('\n')); process.exit(1); }
const git = (...args) => execFileSync('git', args, { cwd: raiz, encoding: 'utf8' }).trim();
const ahora = new Date();
console.log(`Raíz: ${raiz}\nRama: ${git('branch', '--show-current')}\nHEAD: ${git('rev-parse', 'HEAD')}`);
console.log(`Reloj UTC: ${ahora.toISOString()}\nHora Buenos Aires: ${new Intl.DateTimeFormat('sv-SE', { timeZone: 'America/Argentina/Buenos_Aires', dateStyle: 'short', timeStyle: 'long' }).format(ahora)}`);
console.log(`Estado Git (no se leen archivos de entorno):\n${git('status', '--short') || 'limpio'}`);
for (const archivo of ['AGENTS.md', 'ROUTER.md']) {
  console.log(`\n--- ${archivo} ---\n${readFileSync(new URL(`../${archivo}`, import.meta.url), 'utf8')}`);
}
const plan = readFileSync(new URL('../PLAN.md', import.meta.url), 'utf8');
console.log(`\n--- PLAN: estado actual ---\n${plan.split('<!-- ESTADO-ACTUAL:INICIO -->')[1]?.split('<!-- ESTADO-ACTUAL:FIN -->')[0] || 'Falta resumen actual: leer PLAN.md.'}`);
for (const id of new Set(ids)) console.log(`\n--- ${normas.get(id).archivo}: ${id} ---\n${normas.get(id).texto}`);
console.log('\nCompletar lectura con las D/H y rutas locales que apliquen; esto no autoriza operaciones.');
