import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { execFileSync } from 'node:child_process';
import { catalogoNormas, validarRegistro, validarEnlaces, verificar, archivosCambiados } from '../verificar-coherencia.mjs';

function escenario(t) {
  const raizTemporal = resolve(tmpdir());
  const raiz = mkdtempSync(join(raizTemporal, 'pallet-coherencia-'));
  t.after(() => {
    if (dirname(raiz) !== raizTemporal || !raiz.startsWith(join(raizTemporal, 'pallet-coherencia-'))) throw new Error('Limpieza fuera del escenario');
    rmSync(raiz, { recursive: true });
  });
  const escribir = (ruta, contenido) => {
    mkdirSync(dirname(join(raiz, ruta)), { recursive: true });
    writeFileSync(join(raiz, ruta), contenido);
  };
  for (const [prefijo, archivo] of Object.entries({ BE: 'BACKEND', FE: 'FRONTEND', DO: 'DEVOPS', SEC: 'SECURITY', QA: 'QUALITY' })) {
    escribir(`${archivo}-BIBLIA.md`, `## ${prefijo}-GATE — Gate\n**Revisión:** 2026-01-01\n### Fuentes oficiales\nhttps://example.org\n`);
  }
  for (const archivo of ['AGENTS.md', 'ROADMAP.md', 'EJECUCION.md', 'DECISIONES.md', 'AUDITORIA.md', 'BIBLIAS-GOBERNANZA.md', 'DOMINIO.md', 'PRODUCTO.md', 'docs/CONTRATO-BLOQUES.md']) escribir(archivo, '# Documento\n');
  escribir('ROUTER.md', '## Ruta\n`QA-GATE`\n');
  escribir('PLAN.md', '<!-- ESTADO-ACTUAL:INICIO -->estado<!-- ESTADO-ACTUAL:FIN -->');
  escribir('pallet-frontend/package.json', JSON.stringify({ scripts: { test: 'vitest run' } }));
  escribir('.agents/skills/pallet-bloques/SKILL.md', '---\nname: pallet-bloques\ndescription: Trabajo por bloques.\n---\n# Skill\n');
  const registro = {
    id: 'prueba', objetivo: 'Cambio ficticio', alcance: 'Sólo fixture',
    base_sha: 'a'.repeat(40), inicio: '2026-01-01T10:00:00-03:00', cierre: '2026-01-01T10:05:00-03:00',
    zona: 'America/Argentina/Buenos_Aires', estado: 'verificado', desplegado: false,
    archivos: ['EJECUCION.md', 'docs/bloques/prueba.json', 'ejemplo.txt'],
    normas: [{ id: 'QA-GATE', aplicacion: 'Cierre trazable de ejemplo', evidencia: 'AGENTS.md' }],
    documentacion: Object.fromEntries(['PLAN.md', 'EJECUCION.md', 'AUDITORIA.md', 'DECISIONES.md'].map(archivo => [archivo, { estado: archivo === 'EJECUCION.md' ? 'actualizado' : 'no_aplica', motivo: 'No cambia estado del dominio; fixture aislado' }])),
    checks: [{ comando: 'node --test', resultado: 'ok', detalle: 'Fixture' }],
    evidencias: [{ tipo: 'versionada', ruta: 'AGENTS.md', origen: 'Test aislado', alcance: 'Fixture' }],
    siguiente_paso: 'Revisar diff',
  };
  const guardar = () => escribir('docs/bloques/prueba.json', JSON.stringify(registro));
  escribir('EJECUCION.md', '[Cierre](docs/bloques/prueba.json)\n');
  guardar();
  return { raiz, escribir, registro, guardar };
}

test('acepta cierre completo y no impacto documental justificado', t => {
  const { raiz, registro } = escenario(t);
  assert.deepEqual(verificar(raiz, registro.archivos), []);
});
test('rechaza ID normativo inexistente en router y propietario incorrecto', t => {
  const { raiz, escribir } = escenario(t);
  escribir('ROUTER.md', '`DO-INVENTADO`');
  assert.ok(verificar(raiz).some(e => e.includes('Ruta huérfana')));
  escribir('BACKEND-BIBLIA.md', '## FE-GATE — duplicado\n');
  const errores = catalogoNormas(raiz).errores;
  assert.ok(errores.some(e => e.includes('Propietario incorrecto')));
  assert.ok(errores.some(e => e.includes('ID duplicado')));
});
test('detecta contradicción concreta del runner frontend', t => {
  const { raiz, escribir } = escenario(t);
  escribir('AGENTS.md', 'No frontend test runner exists yet');
  assert.ok(verificar(raiz).some(e => e.includes('contradice el runner')));
});
test('rechaza cronología invertida, fechas imposibles y horas sin offset', t => {
  const { raiz, registro } = escenario(t);
  const opciones = { raiz, normas: catalogoNormas(raiz).normas };
  registro.cierre = '2026-01-01T09:00:00-03:00';
  assert.ok(validarRegistro(registro, opciones).includes('Cronología inválida'));
  registro.inicio = '2026-02-30T09:00:00-03:00';
  assert.ok(validarRegistro(registro, opciones).some(e => e.includes('zona/fecha')));
  registro.inicio = '2026-01-01T10:00:00';
  assert.ok(validarRegistro(registro, opciones).some(e => e.includes('Timestamp inválido')));
});
test('rechaza cambio sin cierre en diff y archivo no cubierto', t => {
  const { raiz } = escenario(t);
  assert.ok(verificar(raiz, ['ejemplo.txt']).some(e => e.includes('sin registro de cierre')));
  assert.ok(verificar(raiz, ['docs/bloques/prueba.json', 'EJECUCION.md', 'otro.txt']).some(e => e.includes('sin cobertura de cierre: otro.txt')));
});
test('rechaza evidencia ausente y hash externo mal formado', t => {
  const { raiz, registro, guardar } = escenario(t);
  registro.evidencias = [{ tipo: 'externa', ruta: 'informe local', sha256: 'falso', origen: 'Informe heredado', alcance: 'No verificado' }];
  registro.normas[0].evidencia = 'inexistente.md';
  guardar();
  const errores = verificar(raiz);
  assert.ok(errores.some(e => e.includes('sin ruta/hash')));
  assert.ok(errores.some(e => e.includes('Evidencia normativa inexistente')));
});
test('no permite verificado con fallos y exige excepción completa', t => {
  const { raiz, registro, guardar } = escenario(t);
  registro.checks[0].resultado = 'fallo'; guardar();
  assert.ok(verificar(raiz).some(e => e.includes('Verificado con check')));
  registro.checks[0].resultado = 'no_aplica'; guardar();
  assert.ok(verificar(raiz).some(e => e.includes('Omisión sin riesgo')));
});
test('un hash de importación alterado falla', t => {
  const { raiz, escribir } = escenario(t);
  escribir('tools/backup-produccion/MANIFIESTO-SHA256.txt', 'alterado');
  assert.ok(verificar(raiz).some(e => e.includes('Cambió manifiesto')));
});
test('enlaces locales deben existir y permanecer dentro del repo', t => {
  const { raiz, escribir } = escenario(t);
  escribir('ROADMAP.md', '[falta](inexistente.md)\n[fuera](../otro.md)\n[web](https://example.org)\n[ok](PLAN.md)');
  assert.equal(validarEnlaces(raiz, 'ROADMAP.md').length, 2);
});
test('fecha global explícita se hereda, fecha ausente se rechaza', t => {
  const { raiz, escribir } = escenario(t);
  const seccion = '## QA-GATE — Gate\n### Fuentes oficiales\nhttps://example.org\n';
  escribir('QUALITY-BIBLIA.md', '**Revisión de todas las secciones:** 2026-01-01\n' + seccion);
  assert.deepEqual(catalogoNormas(raiz).errores, []);
  escribir('QUALITY-BIBLIA.md', seccion);
  assert.ok(catalogoNormas(raiz).errores.some(e => e.includes('Faltan fecha/fuentes')));
});
test('diff Git incluye cambios sin stage, nuevos, borrados y nombres con espacios', t => {
  const { raiz, escribir } = escenario(t);
  const git = (...args) => execFileSync('git', args, { cwd: raiz, encoding: 'utf8' }).trim();
  git('init', '--quiet');
  escribir('borrar.txt', 'antes'); escribir('con espacios.txt', 'antes');
  git('-c', 'core.autocrlf=false', 'add', '.');
  git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '-m', 'Create isolated fixture');
  const base = git('rev-parse', 'HEAD');
  rmSync(join(raiz, 'borrar.txt')); escribir('con espacios.txt', 'después'); escribir('nuevo.txt', 'nuevo');
  assert.deepEqual(archivosCambiados(raiz, base), ['borrar.txt', 'con espacios.txt', 'nuevo.txt']);
  assert.throws(() => archivosCambiados(raiz, '--help'), /SHA completo/);
  assert.equal(readFileSync(join(raiz, 'nuevo.txt'), 'utf8'), 'nuevo');
});
