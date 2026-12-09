<?php

declare(strict_types=1);

namespace App\Application\Transformers;

/**
 * Renders printable UNEG student Kardex reports in HTML5 with strict XSS escaping and security headers.
 */
final class KardexHtmlRenderer
{
    public function escape(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    public function securityHeaders(): array
    {
        return [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'",
        ];
    }

    /**
     * @param array<string, mixed> $kardexData
     */
    public function render(array $kardexData): string
    {
        $estudiante = is_array($kardexData['estudiante'] ?? null) ? $kardexData['estudiante'] : [];
        $resumen = is_array($kardexData['resumen'] ?? null) ? $kardexData['resumen'] : [];
        $historial = is_array($kardexData['historial_academico'] ?? null) ? $kardexData['historial_academico'] : [];

        $cedula = $this->escape($this->scalarOrNull($estudiante['cedula'] ?? null) ?? 'N/D');
        $nombre = $this->escape($this->scalarOrNull($estudiante['nombre_completo'] ?? null) ?? 'N/D');
        $sede = $this->escape($this->scalarOrNull($estudiante['sede'] ?? null) ?? 'N/D');
        $carrera = $this->escape($this->scalarOrNull($estudiante['proyecto_carrera'] ?? null) ?? 'N/D');
        $estatus = $this->escape($this->scalarOrNull($estudiante['estado_academico'] ?? null) ?? 'N/D');
        $beneficio = $this->escape($this->scalarOrNull($estudiante['beneficio_socioeconomico_tipo'] ?? null) ?? 'Ninguno');

        $indiceRaw = $resumen['indice_academico_art34'] ?? null;
        $indice = is_numeric($indiceRaw) ? $this->escape(number_format((float) $indiceRaw, 2, '.', '')) : 'N/A';
        $mencion = $this->escape($this->scalarOrNull($resumen['mencion_proyectada'] ?? null) ?? 'Ninguna');
        $unidadesAprobadas = $this->escape((int) ($resumen['unidades_aprobadas'] ?? 0));
        $unidadesCursadas = $this->escape((int) ($resumen['unidades_cursadas'] ?? 0));
        $creditosAprobados = $this->escape((int) ($resumen['creditos_aprobados'] ?? 0));
        $creditosCursados = $this->escape((int) ($resumen['creditos_cursados'] ?? 0));
        $generadoEn = $this->escape($this->scalarOrNull($kardexData['generado_en'] ?? null) ?? '');

        $rowsHtml = $this->renderHistoryRows($historial);

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <title>Kardex Académico UNEG — {$cedula}</title>
</head>
<body>
  <header>
    <h1>Universidad Nacional Experimental de Guayana (UNEG)</h1>
    <h2>Kardex Académico Oficial</h2>
    <p>Generado: {$generadoEn}</p>
  </header>
  <section aria-label="Datos del Estudiante">
    <dl>
      <dt>Cédula</dt><dd>{$cedula}</dd>
      <dt>Estudiante</dt><dd>{$nombre}</dd>
      <dt>Sede</dt><dd>{$sede}</dd>
      <dt>Proyecto de Carrera</dt><dd>{$carrera}</dd>
      <dt>Estatus CACE</dt><dd>{$estatus}</dd>
      <dt>Beneficio BSEUNEG</dt><dd>{$beneficio}</dd>
    </dl>
  </section>
  <section aria-label="Resumen Art. 34">
    <ul>
      <li>Índice Académico (Art. 34): <strong>{$indice}</strong></li>
      <li>Mención Proyectada: {$mencion}</li>
      <li>Unidades Aprobadas / Cursadas: {$unidadesAprobadas} / {$unidadesCursadas}</li>
      <li>Créditos Aprobados / Cursados: {$creditosAprobados} / {$creditosCursados}</li>
    </ul>
  </section>
  <section aria-label="Historial Académico">
    <table>
      <thead>
        <tr>
          <th>Lapso</th>
          <th>Código</th>
          <th>Unidad Curricular</th>
          <th>UC</th>
          <th>Resultado</th>
          <th>Nota</th>
          <th>Estado</th>
          <th>Competencias / Observaciones</th>
        </tr>
      </thead>
      <tbody>
        {$rowsHtml}
      </tbody>
    </table>
  </section>
</body>
</html>
HTML;
    }

    /**
     * @param array<int|string, mixed> $historial
     */
    private function renderHistoryRows(array $historial): string
    {
        if ($historial === []) {
            return '<tr><td colspan="8">Sin registros académicos.</td></tr>';
        }

        $lines = [];
        foreach ($historial as $item) {
            if (!is_array($item)) {
                continue;
            }

            $lapso = $this->escape($this->scalarOrNull($item['lapso'] ?? null) ?? '');
            $codigo = $this->escape($this->scalarOrNull($item['asignatura_codigo'] ?? null) ?? '');
            $nombre = $this->escape($this->scalarOrNull($item['asignatura_nombre'] ?? null) ?? '');
            $creditos = $this->escape((int) ($item['creditos'] ?? 0));
            $tipoResultado = $this->escape($this->scalarOrNull($item['tipo_resultado'] ?? null) ?? '');
            $notaDef = isset($item['nota_definitiva']) ? $this->escape((int) $item['nota_definitiva']) : '—';
            $estado = $this->escape($this->scalarOrNull($item['estado_aprobacion'] ?? null) ?? '');

            $competencias = [];
            foreach ((array) ($item['competencias'] ?? []) as $comp) {
                $competencias[] = $this->escape($this->scalarOrNull($comp) ?? '');
            }
            $obs = $this->scalarOrNull($item['observaciones'] ?? null);
            $extra = implode(', ', $competencias);
            if ($obs !== null && $obs !== '') {
                $extra .= ($extra !== '' ? ' | ' : '') . $this->escape($obs);
            }

            $lines[] = "<tr><td>{$lapso}</td><td>{$codigo}</td><td>{$nombre}</td><td>{$creditos}</td><td>{$tipoResultado}</td><td>{$notaDef}</td><td>{$estado}</td><td>{$extra}</td></tr>";
        }

        return $lines === []
            ? '<tr><td colspan="8">Sin registros académicos.</td></tr>'
            : implode("\n        ", $lines);
    }

    private function scalarOrNull(mixed $value): string|int|float|bool|null
    {
        return is_scalar($value) ? $value : null;
    }
}
