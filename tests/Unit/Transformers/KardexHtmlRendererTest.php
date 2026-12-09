<?php

declare(strict_types=1);

namespace Tests\Unit\Transformers;

use App\Application\Transformers\KardexHtmlRenderer;
use PHPUnit\Framework\TestCase;

final class KardexHtmlRendererTest extends TestCase
{
    public function testRendersCanonicalKardexReportWithArt34SummaryAndSecurityHeaders(): void
    {
        $renderer = new KardexHtmlRenderer();
        $raw = file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/valid/canonical-reporte-kardex.json');
        self::assertIsString($raw);

        /** @var array<string, mixed> $kardex */
        $kardex = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $html = $renderer->render($kardex);

        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('V-28456789', $html);
        self::assertStringContainsString('María Gabriela Rondón Salazar', $html);
        self::assertStringContainsString('Puerto Ordaz', $html);
        self::assertStringContainsString('Ingeniería en Informática', $html);
        self::assertStringContainsString('8.00', $html);
        self::assertStringContainsString('INF-4214', $html);
        self::assertStringContainsString('DHU-0001', $html);
        self::assertStringContainsString('modelado-json', $html);

        $headers = $renderer->securityHeaders();
        self::assertSame('text/html; charset=UTF-8', $headers['Content-Type']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame("default-src 'none'; style-src 'self'", $headers['Content-Security-Policy']);
    }

    public function testEscapesAllXssPayloadsAndHandlesEmptyHistoryGracefully(): void
    {
        $renderer = new KardexHtmlRenderer();
        $xssRaw = file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/hostile/xss-observaciones.json');
        self::assertIsString($xssRaw);

        /** @var array{
         *   ext_admision_xss: array<string, mixed>,
         *   canonical_detalle_xss: array<string, mixed>,
         *   expected_html_escaped_substrings: list<string>
         * } $xssFixture
         */
        $xssFixture = json_decode($xssRaw, true, 512, JSON_THROW_ON_ERROR);

        $kardexWithXss = [
            'schema_version' => '1.0',
            'generado_en' => '2026-12-08T12:00:00Z',
            'estudiante' => [
                'cedula' => 'V-29111333',
                'nombre_completo' => $xssFixture['ext_admision_xss']['first_name'] . ' ' . $xssFixture['ext_admision_xss']['last_name'],
                'sede' => 'Puerto Ordaz',
                'proyecto_carrera' => 'Ingeniería en Informática',
                'nivel_estudio' => 'pregrado_profesional',
                'tipo_alumno' => 'regular',
                'cohorte' => 2025,
                'estado_academico' => 'activo',
                'beneficio_socioeconomico_tipo' => null,
            ],
            'resumen' => [
                'unidades_cursadas' => 0,
                'unidades_aprobadas' => 0,
                'creditos_cursados' => 0,
                'creditos_aprobados' => 0,
                'indice_academico_art34' => null,
                'mencion_proyectada' => null,
            ],
            'historial_academico' => [
                [
                    'lapso' => '2026-I',
                    'tipo_lapso' => 'semestre_regular',
                    'asignatura_codigo' => 'INF-4214',
                    'asignatura_nombre' => $xssFixture['canonical_detalle_xss']['evaluaciones'][0]['titulo'],
                    'tipo_unidad' => 'regular',
                    'creditos' => 4,
                    'seccion' => '01',
                    'intento_numero' => 1,
                    'nota_definitiva' => 8,
                    'nota_porcentual' => 78.5,
                    'tipo_resultado' => 'numerica',
                    'estado_aprobacion' => 'aprobado',
                    'porcentaje_asistencia' => 90.0,
                    'version_calificacion' => 1,
                    'competencias' => ['sql-avanzado'],
                    'observaciones' => $xssFixture['canonical_detalle_xss']['observaciones'],
                ],
            ],
        ];

        $html = $renderer->render($kardexWithXss);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img ', $html);
        self::assertStringNotContainsString('<svg ', $html);
        foreach ($xssFixture['expected_html_escaped_substrings'] as $escaped) {
            self::assertStringContainsString($escaped, $html);
        }

        $emptyHtml = $renderer->render([
            'estudiante' => ['cedula' => 'V-10000000', 'nombre_completo' => 'Sin Historial'],
            'resumen' => ['indice_academico_art34' => null],
            'historial_academico' => [],
        ]);
        self::assertStringContainsString('V-10000000', $emptyHtml);
        self::assertStringContainsString('Sin registros académicos', $emptyHtml);
    }
}
