import { expect, test } from '@playwright/test';
import {
  loadFixtureJson,
  loadFixtureText,
  loginViaApi,
  loginViaUi,
  logoutViaUi,
} from '../helpers/e2eConfig.js';

/**
 * Nivel 4 — 10 Escenarios Criticos E2E (6V / 3I / 1L) sobre Docker Compose completo
 * (Caddy + React/TS + PHP 8.4 Slim 4 + MySQL 8.4 LTS + ArchiveStorageInterface).
 */
test.describe.serial('Hub Integracion Academica UNEG — Aceptacion E2E', () => {
  test('E2E-01 [V1]: Portal publico anonimo (FULLTEXT + JSON_TABLE) y bloqueo 401 de Kardex', async ({
    page,
    request,
  }) => {
    await page.goto('/');
    await expect(
      page.getByRole('heading', { name: 'Hub de Integración Académica — UNEG' }),
    ).toBeVisible();
    await expect(page.getByText('Health /api/v1 conectado')).toBeVisible();

    // Busqueda FULLTEXT publica
    await page.getByLabel('Buscar unidad curricular por nombre o descripción').fill('MySQL');
    await page.getByRole('button', { name: 'Buscar FULLTEXT' }).click();
    await expect(page.getByRole('cell', { name: 'INF-4214' })).toBeVisible();
    await expect(page.getByRole('cell', { name: /Bases de Datos II/ })).toBeVisible();

    // Estadisticas agregadas publicas sin datos nominales
    await page.getByRole('button', { name: 'Estadísticas Agregadas' }).click();
    await expect(
      page.getByRole('heading', { name: 'Rendimiento Agregado por Competencias' }),
    ).toBeVisible();
    await expect(
      page.getByRole('heading', { name: /Desagregación JSON_TABLE/ }),
    ).toBeVisible();
    await expect(page.locator('body')).not.toContainText('V-28456789');

    // Intento anonimo a Kardex desde UI -> exige login (401)
    await page.getByRole('button', { name: 'Kardex y Consultas' }).click();
    await expect(page.getByRole('alert')).toContainText('HTTP 401');

    // Verificacion HTTP directa 401 JSON estandar
    const anonKardex = await request.get('/api/v1/academico/estudiantes/V-28456789/kardex');
    expect(anonKardex.status()).toBe(401);
    const anonBody = (await anonKardex.json()) as { error: boolean; status: number };
    expect(anonBody.error).toBe(true);
    expect(anonBody.status).toBe(401);
  });

  test('E2E-02 [V2]: Login operador y sincronizacion ordenada de las 4 fuentes externas', async ({
    page,
    request,
  }) => {
    // Asegurar estado base limpio en el simulador mock
    const opCookie = await loginViaApi(request, 'operador');
    const resetMock = await request.post('/api/v1/mock/config', {
      headers: { Cookie: opCookie },
      data: { simular_cambio_atributo: false, incluir_rotos: false },
    });
    expect(resetMock.status()).toBe(200);

    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();

    await expect(
      page.getByRole('heading', { name: /Sincronización de Fuentes Externas Heterogéneas/ }),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Sincronizar Todo (Orden Topológico)' }).click();

    await expect(
      page.getByRole('heading', {
        name: /Resultado Sincronización Topológica \(ext_admision → ext_bienestar → ext_registro → ext_lms\)/,
      }),
    ).toBeVisible({ timeout: 25_000 });

    await expect(page.locator('table')).toContainText('ext_admision');
    await expect(page.locator('table')).toContainText('ext_bienestar');
    await expect(page.locator('table')).toContainText('ext_registro');
    await expect(page.locator('table')).toContainText('ext_lms');

    // Verificar lotes y snapshots en Monitor
    await page.getByRole('tab', { name: 'Monitor Lotes y Eventos' }).click();
    await expect(page.getByRole('heading', { name: /Lotes de Ingesta/ })).toBeVisible();
    await expect(page.locator('body')).toContainText('ext_admision');
    await expect(page.locator('body')).toContainText('ext_lms');
  });

  test('E2E-03 [I1]: Toggle cambio silencioso de atributo -> HTTP 422 y bitacora sin corrupcion BD', async ({
    page,
    request,
  }) => {
    const opCookie = await loginViaApi(request, 'operador');

    // Snapshot previo del Kardex para comprobar cero corrupcion tras fallo 422
    const beforeKardexRes = await request.get('/api/v1/academico/estudiantes/V-28456789/kardex', {
      headers: { Cookie: opCookie },
    });
    expect(beforeKardexRes.status()).toBe(200);
    const beforeKardex = (await beforeKardexRes.json()) as {
      resumen: { indice_academico_art34: number };
    };

    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();

    const toggleCheckbox = page.getByRole('checkbox', {
      name: /Simular cambio silencioso de atributo/,
    });
    const configResponsePromise = page.waitForResponse(
      (res) => res.url().includes('/api/v1/mock/config') && res.request().method() === 'POST',
    );
    await toggleCheckbox.check();
    const configResponse = await configResponsePromise;
    expect(configResponse.status()).toBe(200);

    try {
      // Sincronizar ext_lms v2 (con final_score renombrado silenciosamente a renamed_final_score)
      const syncPromise = page.waitForResponse(
        (res) => res.url().includes('/api/v1/ingesta/sincronizar') && res.request().method() === 'POST',
      );
      await page.getByRole('button', { name: 'Sincronizar', exact: true }).click();
      const syncRes = await syncPromise;
      expect(syncRes.status()).toBe(422);

      // UI muestra ErrorBanner HTTP 422 sin corromper
      await expect(page.getByRole('alert')).toContainText('HTTP 422');

      // Monitor registra error_adaptacion con missing_required_field
      await page.getByRole('tab', { name: 'Monitor Lotes y Eventos' }).click();
      await page.getByLabel('Filtrar por estado de evento').selectOption('error_adaptacion');
      await expect(page.locator('body')).toContainText('error_adaptacion');
      await expect(page.locator('body')).toContainText('missing_required_field');

      // Verificar via API que el Kardex de V-28456789 permanece intacto
      const afterKardexRes = await request.get('/api/v1/academico/estudiantes/V-28456789/kardex', {
        headers: { Cookie: opCookie },
      });
      expect(afterKardexRes.status()).toBe(200);
      const afterKardex = (await afterKardexRes.json()) as {
        resumen: { indice_academico_art34: number };
      };
      expect(afterKardex.resumen.indice_academico_art34).toBe(
        beforeKardex.resumen.indice_academico_art34,
      );
    } finally {
      // Siempre restaurar el simulador a estado normal
      await page.getByRole('tab', { name: 'Sincronización y Toggle Mock' }).click();
      if (await toggleCheckbox.isChecked()) {
        const restorePromise = page.waitForResponse(
          (res) => res.url().includes('/api/v1/mock/config') && res.request().method() === 'POST',
        );
        await toggleCheckbox.uncheck();
        await restorePromise;
      }
    }
  });

  test('E2E-04 [V3]: Login consulta + Kardex por cedula Art. 34, BSEUNEG y ficha HTML escapada', async ({
    page,
    request,
  }) => {
    await loginViaUi(page, 'consulta');
    await page.getByRole('button', { name: 'Kardex y Consultas' }).click();

    await page.getByLabel('Cédula del estudiante UNEG').fill('V-28456789');
    await page.getByRole('button', { name: 'Consultar Kardex' }).click();

    await expect(page.getByRole('heading', { name: /María Gabriela Rondón Salazar/ })).toBeVisible();
    await expect(page.locator('body')).toContainText('Estatus CACE: activo');
    await expect(page.locator('body')).toContainText('BSEUNEG: beca_excelencia');
    await expect(page.locator('body')).toContainText('8.00');
    await expect(page.locator('body')).toContainText('INF-4214');
    await expect(page.locator('body')).toContainText('8 / 10');

    // Verificar Kardex HTML escapado y cabeceras de seguridad
    const consultaCookie = await loginViaApi(request, 'consulta');
    const htmlRes = await request.get('/api/v1/academico/estudiantes/V-28456789/kardex.html', {
      headers: { Cookie: consultaCookie },
    });
    expect(htmlRes.status()).toBe(200);
    expect(htmlRes.headers()['x-content-type-options']).toBe('nosniff');
    expect(htmlRes.headers()['content-security-policy']).toContain("default-src 'none'");
    expect(await htmlRes.text()).toContain('V-28456789');
  });

  test('E2E-05 [V4]: Consultas nominales VIRTUAL (beneficio) y Multivaluado (MEMBER OF) + Export XML/CSV', async ({
    page,
  }) => {
    await loginViaUi(page, 'consulta');
    await page.getByRole('button', { name: 'Kardex y Consultas' }).click();
    await page
      .getByRole('tab', { name: /Beneficios \(VIRTUAL\), Competencias \(Multivaluado\)/ })
      .click();

    // Consulta VIRTUAL beneficio_tipo_virtual
    await page.getByLabel('Tipo de beneficio BSEUNEG').selectOption('beca_excelencia');
    await page.getByLabel('Estatus CACE').selectOption('activo');
    await page.getByRole('button', { name: 'Filtrar Beneficios' }).click();
    await expect(page.locator('body')).toContainText('V-28456789');

    // Consulta Indice Multivaluado MEMBER OF
    await page.getByLabel('Periodo académico').fill('2026-I');
    await page.getByLabel('Competencia a buscar').fill('modelado-json');
    await page.getByRole('button', { name: 'Consultar MEMBER OF' }).click();
    await expect(page.locator('body')).toContainText('sql-avanzado');

    // Previsualizacion Exportacion Acta XML y CSV
    await page.getByLabel('Código de asignatura').fill('INF-4214');
    await page.getByLabel('Lapso académico').fill('2026-I');
    await page.getByLabel('Formato de exportación').selectOption('xml');
    await page.getByRole('button', { name: 'Previsualizar' }).click();
    const preview = page.getByLabel('Vista previa segura del acta exportada');
    await expect(preview).toContainText('<actaAcademica');
    await expect(preview).toContainText('V-28456789');

    await page.getByLabel('Formato de exportación').selectOption('csv');
    await page.getByRole('button', { name: 'Previsualizar' }).click();
    await expect(preview).toContainText('V-28456789');
  });

  test('E2E-06 [I2]: Frontera RBAC bloquea rol consulta (HTTP 403) en Ingesta, Mock Config, XML y Admin', async ({
    page,
    request,
  }) => {
    await loginViaUi(page, 'consulta');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();
    await expect(page.getByRole('heading', { name: /HTTP 403 · Acceso Denegado por RBAC/ })).toBeVisible();

    const consultaCookie = await loginViaApi(request, 'consulta');
    const forbiddenChecks: Array<{ method: 'POST' | 'GET'; url: string; data?: unknown }> = [
      { method: 'POST', url: '/api/v1/ingesta/sincronizar', data: { fuente: 'ext_admision' } },
      { method: 'POST', url: '/api/v1/mock/config', data: { simular_cambio_atributo: true } },
      { method: 'POST', url: '/api/v1/import/acta-xml', data: { xml: '<root/>' } },
      { method: 'GET', url: '/api/v1/auditoria' },
    ];

    for (const check of forbiddenChecks) {
      const res =
        check.method === 'POST'
          ? await request.post(check.url, { headers: { Cookie: consultaCookie }, data: check.data })
          : await request.get(check.url, { headers: { Cookie: consultaCookie } });
      expect(res.status(), `Se esperaba 403 en ${check.url}`).toBe(403);
    }
  });

  test('E2E-07 [L1]: Transicion OB -> definitiva con historial inmutable en calificacion_historial', async ({
    page,
    request,
  }) => {
    const opCookie = await loginViaApi(request, 'operador');

    // Registrar calificacion OB via webhook para V-27123456 (INF-4214 / 2026-I)
    const basePayload = loadFixtureJson<Record<string, unknown>>('valid/ext_lms-v1.json');
    const obPayload: Record<string, unknown> = {
      ...basePayload,
      student_dni: 'V-27123456',
      result_kind: 'OB',
    };
    delete obPayload.score_pct;

    const webhookRes = await request.post('/api/v1/ingesta/webhook/ext_lms', {
      headers: { Cookie: opCookie },
      data: obPayload,
    });
    expect(webhookRes.status()).toBe(200);
    const webhookBody = (await webhookRes.json()) as {
      calificacion_id: number;
      status: string;
    };
    expect(webhookBody.calificacion_id).toBeGreaterThan(0);

    // Cerrar OB -> definitiva 6 mediante importacion de Acta XML institucional UNEG
    const baseXml = loadFixtureText('valid/acta-academica-uneg.xml');
    const closingXml = baseXml
      .replace('cedula="V-28456789"', 'cedula="V-27123456"')
      .replace('<notaDefinitiva>8</notaDefinitiva>', '<notaDefinitiva>6</notaDefinitiva>')
      .replace('<notaPorcentual>78.50</notaPorcentual>', '<notaPorcentual>60.00</notaPorcentual>');

    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();
    await page.getByRole('tab', { name: 'Importador XML y Reportes Archivados' }).click();
    await page.getByLabel('Contenido XML del acta').fill(closingXml);
    await page.getByRole('button', { name: 'Importar Acta XML' }).click();
    await expect(page.getByText(/Acta XML importada:/)).toBeVisible();

    // Consultar historial inmutable en Kardex UI
    await page.getByRole('button', { name: 'Kardex y Consultas' }).click();
    await page.getByLabel('Cédula del estudiante UNEG').fill('V-27123456');
    await page.getByRole('button', { name: 'Consultar Kardex' }).click();
    await expect(page.getByRole('heading', { name: /José Ángel Peña Martínez/ })).toBeVisible();
    await expect(page.locator('body')).toContainText('6 / 10');

    await page
      .getByLabel('ID de calificación para consultar historial')
      .fill(String(webhookBody.calificacion_id));
    await page.getByRole('button', { name: 'Consultar ID' }).click();
    await expect(page.locator('table').last()).toContainText('OB');
    await expect(page.locator('table').last()).toContainText('numerica (6)');
  });

  test('E2E-08 [V5]: Importacion XML institucional UNEG (XSD) y XML externo heterogeneo', async ({
    page,
  }) => {
    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();
    await page.getByRole('tab', { name: 'Importador XML y Reportes Archivados' }).click();

    // 1. Acta institucional UNEG (<actaAcademica> validada contra acta-academica.xsd)
    await page.getByRole('button', { name: 'Plantilla UNEG XSD' }).click();
    await page.getByRole('button', { name: 'Importar Acta XML' }).click();
    await expect(page.getByText(/Acta XML importada:.*actaAcademica/)).toBeVisible();

    // 2. Acta XML externa heterogenea (<externalAcademicReport>)
    await page.getByRole('button', { name: 'Plantilla XML Externo' }).click();
    await page.getByRole('button', { name: 'Importar Acta XML' }).click();
    await expect(page.getByText(/Acta XML importada:.*externalAcademicReport/)).toBeVisible();
  });

  test('E2E-09 [I3]: Bloqueo estricto Anti-XXE y Billion Laughs (HTTP 400)', async ({
    page,
    request,
  }) => {
    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();
    await page.getByRole('tab', { name: 'Importador XML y Reportes Archivados' }).click();

    const xxePayload = loadFixtureText('hostile/xxe-doctype-entity.xml');
    await page.getByLabel('Contenido XML del acta').fill(xxePayload);
    await page.getByRole('button', { name: 'Importar Acta XML' }).click();

    await expect(page.getByRole('alert')).toContainText('HTTP 400');

    // Verificar Billion Laughs tambien bloqueado via API
    const opCookie = await loginViaApi(request, 'operador');
    const billionLaughs = loadFixtureText('hostile/xxe-billion-laughs.xml');
    const blRes = await request.post('/api/v1/import/acta-xml', {
      headers: {
        Cookie: opCookie,
        'Content-Type': 'application/xml',
      },
      data: billionLaughs,
    });
    expect(blRes.status()).toBe(400);
    const blBody = (await blRes.json()) as {
      error: boolean;
      details?: { reason?: string };
    };
    expect(blBody.error).toBe(true);
    expect(blBody.details?.reason).toBe('xxe_forbidden_construct');
  });

  test('E2E-10 [V6]: Archivado de reporte con SHA-256, descarga segura y perfiles sin secretos en BD', async ({
    page,
    request,
  }) => {
    await loginViaUi(page, 'operador');
    await page.getByRole('button', { name: 'Ingesta y XML' }).click();
    await page.getByRole('tab', { name: 'Importador XML y Reportes Archivados' }).click();

    await page.getByLabel('Tipo de reporte a archivar').selectOption('kardex');
    await page.getByLabel('Formato de reporte').selectOption('html');
    await page.getByLabel('Cédula para Kardex archivado').fill('V-28456789');
    await page.getByRole('button', { name: 'Generar y Archivar' }).click();

    await expect(page.getByText(/Reporte archivado:/)).toBeVisible();

    // Descargar el primer reporte archivado de la tabla
    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Descargar' }).first().click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toContain('reporte-');
    const downloadedPath = await download.path();
    expect(downloadedPath).not.toBeNull();

    await logoutViaUi(page);

    // Verificar como admin que almacenamientos usa refs .env sin secretos ni rutas OS
    const adminCookie = await loginViaApi(request, 'admin');
    const storageRes = await request.get('/api/v1/almacenamientos', {
      headers: { Cookie: adminCookie },
    });
    expect(storageRes.status()).toBe(200);
    const storageText = await storageRes.text();
    expect(storageText).toContain('ARCHIVE_LOCAL_BASE_PATH');
    expect(storageText).not.toContain('/mnt/acervo-archivos');
    expect(storageText).not.toContain('/var/www');
  });
});
