<?php

declare(strict_types=1);

namespace App\Application\Transformers;

use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Xml\HardenedXmlParser;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Bidirectional UNEG Acta Académica transformer between canonical JSON/array and XSD-validated XML.
 */
final class JsonXmlActaTransformer
{
    private readonly HardenedXmlParser $xmlParser;

    public function __construct(?HardenedXmlParser $xmlParser = null)
    {
        $this->xmlParser = $xmlParser ?? new HardenedXmlParser();
    }

    /**
     * Converts a canonical UNEG acta array into XSD-validated institutional XML.
     *
     * @param array<string, mixed> $actaData
     */
    public function toXml(array $actaData, bool $validateXsd = true): string
    {
        $missing = [];
        foreach (['lapso', 'sede', 'asignatura', 'registros'] as $requiredKey) {
            if (!array_key_exists($requiredKey, $actaData)) {
                $missing[] = $requiredKey;
            }
        }

        if ($missing !== []) {
            throw AdaptationException::missingRequiredFields(
                source: 'acta_json',
                missingFields: $missing,
            );
        }

        if (!is_array($actaData['asignatura']) || !is_array($actaData['registros'])) {
            throw AdaptationException::invalidStructure(
                source: 'acta_json',
                reasonCode: 'invalid_acta_structure',
                message: 'La estructura de asignatura o registros del acta no es válida.',
            );
        }

        $asignatura = $actaData['asignatura'];
        $missingCourse = [];
        foreach (['codigo', 'nombre', 'creditos'] as $courseKey) {
            if (!array_key_exists($courseKey, $asignatura)) {
                $missingCourse[] = 'asignatura.' . $courseKey;
            }
        }
        if ($missingCourse !== []) {
            throw AdaptationException::missingRequiredFields(
                source: 'acta_json',
                missingFields: $missingCourse,
            );
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $ns = HardenedXmlParser::ACTA_NAMESPACE;
        $root = $dom->createElementNS($ns, 'actaAcademica');
        $root->setAttribute('lapso', (string) $actaData['lapso']);
        $root->setAttribute('sede', (string) $actaData['sede']);
        $root->setAttribute('fuenteOrigen', (string) ($actaData['fuente_origen'] ?? 'acta_xml'));
        $root->setAttribute('schemaVersion', (string) ($actaData['schema_version'] ?? '1.0'));
        $dom->appendChild($root);

        $unidad = $dom->createElementNS($ns, 'unidadCurricular');
        $unidad->setAttribute('codigo', (string) $asignatura['codigo']);
        $unidad->setAttribute('tipo', (string) ($asignatura['tipo_unidad'] ?? 'regular'));
        $this->appendTextElement($dom, $unidad, 'nombre', (string) $asignatura['nombre']);
        $this->appendTextElement($dom, $unidad, 'creditos', (string) ((int) $asignatura['creditos']));
        $this->appendTextElement(
            $dom,
            $unidad,
            'departamento',
            (string) ($asignatura['departamento'] ?? 'Ciencia y Tecnología')
        );
        $root->appendChild($unidad);

        $calificacionesEl = $dom->createElementNS($ns, 'calificaciones');
        foreach ($actaData['registros'] as $registro) {
            if (!is_array($registro)) {
                throw AdaptationException::invalidStructure(
                    source: 'acta_json',
                    reasonCode: 'invalid_registro_item',
                    message: 'Cada registro de calificación debe ser un arreglo asociativo.',
                );
            }
            $calificacionesEl->appendChild($this->buildCalificacionElement($dom, $registro));
        }
        $root->appendChild($calificacionesEl);

        $xml = $dom->saveXML();
        if ($xml === false) {
            throw AdaptationException::invalidStructure(
                source: 'acta_json',
                reasonCode: 'xml_serialization_failed',
                message: 'No se pudo serializar el documento XML del acta.',
            );
        }

        if ($validateXsd) {
            $this->xmlParser->validateActaUneg($xml);
        }

        return $xml;
    }

    /**
     * Parses and validates an institutional UNEG XML acta into canonical array form.
     *
     * @return array<string, mixed>
     */
    public function fromXml(string $xml): array
    {
        $dom = $this->xmlParser->validateActaUneg($xml);

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('u', HardenedXmlParser::ACTA_NAMESPACE);

        $root = $dom->documentElement;
        if ($root === null) {
            throw AdaptationException::invalidStructure(
                source: 'acta_xml',
                reasonCode: 'missing_root',
                message: 'El XML no contiene elemento raíz.',
            );
        }

        /** @var DOMElement|null $unidadEl */
        $unidadEl = $xpath->query('/u:actaAcademica/u:unidadCurricular')?->item(0);
        if (!$unidadEl instanceof DOMElement) {
            throw AdaptationException::missingRequiredFields('acta_xml', ['unidadCurricular']);
        }

        $registros = [];
        $calificacionNodes = $xpath->query('/u:actaAcademica/u:calificaciones/u:calificacion');
        if ($calificacionNodes !== false) {
            foreach ($calificacionNodes as $calNode) {
                if ($calNode instanceof DOMElement) {
                    $registros[] = $this->extractCalificacion($xpath, $calNode);
                }
            }
        }

        return [
            'lapso' => $root->getAttribute('lapso'),
            'sede' => $root->getAttribute('sede'),
            'fuente_origen' => $root->getAttribute('fuenteOrigen'),
            'schema_version' => $root->getAttribute('schemaVersion'),
            'asignatura' => [
                'codigo' => $unidadEl->getAttribute('codigo'),
                'tipo_unidad' => $unidadEl->getAttribute('tipo'),
                'nombre' => $this->queryText($xpath, 'u:nombre', $unidadEl) ?? '',
                'creditos' => (int) ($this->queryText($xpath, 'u:creditos', $unidadEl) ?? 0),
                'departamento' => $this->queryText($xpath, 'u:departamento', $unidadEl) ?? '',
            ],
            'registros' => $registros,
        ];
    }

    public function jsonToXml(string $json, bool $validateXsd = true): string
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $this->toXml($decoded, $validateXsd);
    }

    public function xmlToJson(string $xml): string
    {
        return json_encode(
            $this->fromXml($xml),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * @param array<string, mixed> $registro
     */
    private function buildCalificacionElement(DOMDocument $dom, array $registro): DOMElement
    {
        $missing = [];
        foreach (['cedula', 'tipo_resultado', 'estado_aprobacion', 'detalle'] as $key) {
            if (!array_key_exists($key, $registro)) {
                $missing[] = 'registros[].' . $key;
            }
        }
        if ($missing !== []) {
            throw AdaptationException::missingRequiredFields('acta_json', $missing);
        }

        $ns = HardenedXmlParser::ACTA_NAMESPACE;
        $calEl = $dom->createElementNS($ns, 'calificacion');
        $calEl->setAttribute('cedula', (string) $registro['cedula']);

        $this->appendTextElement($dom, $calEl, 'tipoResultado', (string) $registro['tipo_resultado']);

        if (isset($registro['nota_definitiva'])) {
            $this->appendTextElement($dom, $calEl, 'notaDefinitiva', (string) ((int) $registro['nota_definitiva']));
        }
        if (isset($registro['nota_porcentual'])) {
            $this->appendTextElement($dom, $calEl, 'notaPorcentual', number_format((float) $registro['nota_porcentual'], 2, '.', ''));
        }
        if (isset($registro['porcentaje_asistencia'])) {
            $this->appendTextElement($dom, $calEl, 'porcentajeAsistencia', number_format((float) $registro['porcentaje_asistencia'], 2, '.', ''));
        }

        $this->appendTextElement($dom, $calEl, 'estadoAprobacion', (string) $registro['estado_aprobacion']);

        $detalle = is_array($registro['detalle']) ? $registro['detalle'] : [];
        $this->appendTextElement($dom, $calEl, 'modalidad', (string) ($detalle['modalidad_evaluacion'] ?? 'presencial'));

        $competenciasEl = $dom->createElementNS($ns, 'competencias');
        foreach ((array) ($detalle['competencias'] ?? []) as $competencia) {
            $this->appendTextElement($dom, $competenciasEl, 'competencia', (string) $competencia);
        }
        $calEl->appendChild($competenciasEl);

        $evaluacionesEl = $dom->createElementNS($ns, 'evaluaciones');
        foreach ((array) ($detalle['evaluaciones'] ?? []) as $evaluacion) {
            if (!is_array($evaluacion)) {
                continue;
            }
            $evalEl = $dom->createElementNS($ns, 'evaluacion');
            $evalEl->setAttribute('momento', (string) ($evaluacion['momento'] ?? 'procesos'));
            $evalEl->setAttribute('instrumento', (string) ($evaluacion['instrumento'] ?? 'hetero_evaluacion'));
            $evalEl->setAttribute('tipo', (string) ($evaluacion['tipo'] ?? 'parcial'));
            if (isset($evaluacion['ponderacion'])) {
                $evalEl->setAttribute('ponderacion', number_format((float) $evaluacion['ponderacion'], 2, '.', ''));
            }
            $this->appendTextElement($dom, $evalEl, 'titulo', (string) ($evaluacion['titulo'] ?? ''));
            $this->appendTextElement($dom, $evalEl, 'notaPorcentaje', number_format((float) ($evaluacion['nota_porcentaje'] ?? 0.0), 2, '.', ''));
            $evaluacionesEl->appendChild($evalEl);
        }
        $calEl->appendChild($evaluacionesEl);

        $alertas = (array) ($detalle['alertas_reglamentarias'] ?? []);
        if ($alertas !== []) {
            $alertasEl = $dom->createElementNS($ns, 'alertasReglamentarias');
            foreach ($alertas as $alerta) {
                $this->appendTextElement($dom, $alertasEl, 'alerta', (string) $alerta);
            }
            $calEl->appendChild($alertasEl);
        }

        return $calEl;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCalificacion(DOMXPath $xpath, DOMElement $calNode): array
    {
        $notaDef = $this->queryText($xpath, 'u:notaDefinitiva', $calNode);
        $notaPct = $this->queryText($xpath, 'u:notaPorcentual', $calNode);
        $asistencia = $this->queryText($xpath, 'u:porcentajeAsistencia', $calNode);

        $competencias = [];
        $compNodes = $xpath->query('u:competencias/u:competencia', $calNode);
        if ($compNodes !== false) {
            foreach ($compNodes as $compNode) {
                $competencias[] = $compNode->textContent;
            }
        }

        $evaluaciones = [];
        $evalNodes = $xpath->query('u:evaluaciones/u:evaluacion', $calNode);
        if ($evalNodes !== false) {
            foreach ($evalNodes as $evalNode) {
                if (!$evalNode instanceof DOMElement) {
                    continue;
                }
                $ponderacion = $evalNode->hasAttribute('ponderacion')
                    ? (float) $evalNode->getAttribute('ponderacion')
                    : null;

                $evaluaciones[] = [
                    'momento' => $evalNode->getAttribute('momento'),
                    'instrumento' => $evalNode->getAttribute('instrumento'),
                    'tipo' => $evalNode->getAttribute('tipo'),
                    'ponderacion' => $ponderacion,
                    'titulo' => $this->queryText($xpath, 'u:titulo', $evalNode) ?? '',
                    'nota_porcentaje' => (float) ($this->queryText($xpath, 'u:notaPorcentaje', $evalNode) ?? 0.0),
                ];
            }
        }

        $alertas = [];
        $alertaNodes = $xpath->query('u:alertasReglamentarias/u:alerta', $calNode);
        if ($alertaNodes !== false) {
            foreach ($alertaNodes as $alertaNode) {
                $alertas[] = $alertaNode->textContent;
            }
        }

        return [
            'cedula' => $calNode->getAttribute('cedula'),
            'tipo_resultado' => $this->queryText($xpath, 'u:tipoResultado', $calNode) ?? '',
            'nota_definitiva' => $notaDef !== null ? (int) $notaDef : null,
            'nota_porcentual' => $notaPct !== null ? (float) $notaPct : null,
            'porcentaje_asistencia' => $asistencia !== null ? (float) $asistencia : null,
            'estado_aprobacion' => $this->queryText($xpath, 'u:estadoAprobacion', $calNode) ?? '',
            'detalle' => [
                'modalidad_evaluacion' => $this->queryText($xpath, 'u:modalidad', $calNode) ?? '',
                'competencias' => $competencias,
                'evaluaciones' => $evaluaciones,
                'alertas_reglamentarias' => $alertas,
            ],
        ];
    }

    private function appendTextElement(DOMDocument $dom, DOMElement $parent, string $name, string $value): void
    {
        $el = $dom->createElementNS(HardenedXmlParser::ACTA_NAMESPACE, $name);
        $el->appendChild($dom->createTextNode($value));
        $parent->appendChild($el);
    }

    private function queryText(DOMXPath $xpath, string $expression, DOMElement $context): ?string
    {
        $nodes = $xpath->query($expression, $context);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        return $nodes->item(0)?->textContent;
    }
}
