<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Application\DomainRules\UnegGradeConverter;
use App\Domain\Contract\AdaptationResult;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EvaluacionItemDto;
use App\Domain\Model\TipoResultado;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Adapts external heterogeneous XML academic reports (<externalAcademicReport>)
 * into canonical UNEG CalificacionDto arrays with strict anti-XXE and depth guards.
 */
final class ExtLmsXmlAdapter extends AbstractExternalAdapter
{
    private const string SOURCE_VERSION = 'ext_lms-v2-xml';
    private const int MAX_XML_BYTES = 2097152;
    private const int MAX_XML_DEPTH = 25;

    private OpisJsonSchemaValidator $schemaValidator;
    private UnegGradeConverter $gradeConverter;

    public function __construct(
        ?OpisJsonSchemaValidator $schemaValidator = null,
        ?LoggerInterface $logger = null,
        ?UnegGradeConverter $gradeConverter = null,
    ) {
        parent::__construct($logger);
        $this->schemaValidator = $schemaValidator ?? new OpisJsonSchemaValidator();
        $this->gradeConverter = $gradeConverter ?? new UnegGradeConverter();
    }

    public function supports(string $sourceCode, string $contractVersion = ''): bool
    {
        if ($sourceCode === 'ext_lms_xml') {
            return true;
        }

        return $sourceCode === 'ext_lms' && in_array($contractVersion, ['xml', self::SOURCE_VERSION], true);
    }

    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult
    {
        if (!is_string($rawPayload)) {
            throw AdaptationException::invalidStructure(
                source: self::SOURCE_VERSION,
                reasonCode: 'invalid_xml_payload',
                message: 'ExtLmsXmlAdapter requiere un string XML válido.',
            );
        }

        $dom = $this->parseSafeXml($rawPayload);
        $root = $dom->documentElement;
        if ($root === null || $root->nodeName !== 'externalAcademicReport') {
            throw AdaptationException::invalidStructure(
                source: self::SOURCE_VERSION,
                reasonCode: 'unexpected_xml_root',
                message: 'El documento XML externo debe tener raíz <externalAcademicReport>.',
            );
        }

        $warnings = [];
        $unexpectedKeys = [];
        $preservedInExt = [];
        $rootExt = $this->collectUnexpectedAttributes($root, ['term', 'scale'], $warnings, $unexpectedKeys, $preservedInExt);

        $term = trim($root->getAttribute('term'));
        $scaleRaw = trim($root->getAttribute('scale'));
        $courseEl = $this->firstChildByTag($root, 'course');
        $courseCode = $courseEl !== null ? trim($courseEl->getAttribute('code')) : '';
        $courseName = $courseEl !== null ? trim($courseEl->getAttribute('name')) : '';

        $missing = [];
        if ($term === '') {
            $missing[] = '@term';
        }
        if ($scaleRaw === '') {
            $missing[] = '@scale';
        }
        if ($courseCode === '') {
            $missing[] = 'course/@code';
        }
        if ($missing !== []) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, $missing, $unexpectedKeys);
        }

        $escala = EscalaOrigen::from($this->mapEnumValue($scaleRaw, LmsFieldMappings::SCALE_MAP, self::SOURCE_VERSION, '@scale'));

        $recordsEl = $this->firstChildByTag($root, 'records');
        if ($recordsEl === null) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['records'], $unexpectedKeys);
        }

        $registros = [];
        foreach ($recordsEl->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->nodeName !== 'studentRecord') {
                continue;
            }

            $registros[] = $this->adaptStudentRecord(
                recordEl: $child,
                term: $term,
                courseCode: $courseCode,
                escala: $escala,
                rootExt: $rootExt,
                warnings: $warnings,
                unexpectedKeys: $unexpectedKeys,
                preservedInExt: $preservedInExt,
            );
        }

        if ($registros === []) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['records/studentRecord'], $unexpectedKeys);
        }

        return new AdaptationResult(
            sourceVersion: self::SOURCE_VERSION,
            canonicalData: [
                'lapso' => $term,
                'asignatura_codigo' => $courseCode,
                'asignatura_nombre' => $courseName,
                'registros' => $registros,
            ],
            warnings: $warnings,
            unexpectedKeys: array_values(array_unique($unexpectedKeys)),
            preservedInExt: $preservedInExt,
        );
    }

    /**
     * @param array<string, mixed> $rootExt
     * @param list<string> $warnings
     * @param list<string> $unexpectedKeys
     * @param array<string, mixed> $preservedInExt
     * @return array<string, mixed>
     */
    private function adaptStudentRecord(
        DOMElement $recordEl,
        string $term,
        string $courseCode,
        EscalaOrigen $escala,
        array $rootExt,
        array &$warnings,
        array &$unexpectedKeys,
        array &$preservedInExt,
    ): array {
        $recordExt = $this->collectUnexpectedAttributes(
            $recordEl,
            ['dni', 'modality', 'attendance'],
            $warnings,
            $unexpectedKeys,
            $preservedInExt,
        );

        $dni = trim($recordEl->getAttribute('dni'));
        $modalityRaw = trim($recordEl->getAttribute('modality'));
        $scoreEl = $this->firstChildByTag($recordEl, 'score');

        $missing = [];
        if ($dni === '') {
            $missing[] = 'studentRecord/@dni';
        }
        if ($modalityRaw === '') {
            $missing[] = 'studentRecord/@modality';
        }
        if ($scoreEl === null || trim($scoreEl->textContent) === '') {
            $missing[] = 'studentRecord/score';
        }
        if ($missing !== []) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, $missing, $unexpectedKeys);
        }

        $attendanceAttr = trim($recordEl->getAttribute('attendance'));
        $attendancePct = null;
        if ($attendanceAttr === '') {
            $this->recordWarning(
                self::SOURCE_VERSION,
                "Atributo XML opcional '@attendance' ausente; se aplica fallback explícito null.",
                $warnings,
                ['dni' => $dni],
            );
        } else {
            $attendancePct = (float) $attendanceAttr;
        }

        $kindRaw = trim($scoreEl->getAttribute('kind')) ?: 'numeric';
        $tipoResultado = TipoResultado::from(
            $this->mapEnumValue($kindRaw, LmsFieldMappings::RESULT_KIND_MAP, self::SOURCE_VERSION, 'score/@kind')
        );
        $rawScoreText = trim($scoreEl->textContent);

        try {
            $converted = $this->gradeConverter->convertGrade($rawScoreText, $escala, $tipoResultado);
        } catch (InvalidArgumentException $e) {
            throw AdaptationException::invalidStructure(
                source: self::SOURCE_VERSION,
                reasonCode: 'invalid_grade_value',
                message: $e->getMessage(),
            );
        }

        $competencias = $this->extractSkills($recordEl);
        $evaluaciones = $this->extractItems($recordEl);
        $alerts = $this->gradeConverter->collectRegulatoryAlerts($evaluaciones, $attendancePct);
        $modalidad = $this->mapEnumValue($modalityRaw, LmsFieldMappings::EVAL_MODE_MAP, self::SOURCE_VERSION, '@modality');

        $detalle = [
            'schema_version' => '1.0',
            'fuente_version' => 'ext_lms-v2',
            'escala_origen' => $escala->value,
            'tipo_resultado' => $tipoResultado->value,
            'nota_original' => $tipoResultado === TipoResultado::NUMERICA ? (float) $rawScoreText : $tipoResultado->value,
            'modalidad_evaluacion' => $modalidad,
            'competencias' => $competencias,
            'evaluaciones' => array_map(static fn (EvaluacionItemDto $item): array => $item->toArray(), $evaluaciones),
            'ext' => array_merge($rootExt, $recordExt),
        ];

        if ($alerts !== []) {
            $detalle['alertas_reglamentarias'] = $alerts;
        }

        $this->schemaValidator->assertValid(
            $detalle,
            OpisJsonSchemaValidator::SCHEMA_CALIFICACION_DETALLE,
            self::SOURCE_VERSION,
        );

        $dto = new CalificacionDto(
            cedula: $dni,
            asignaturaCodigo: $courseCode,
            periodoCodigo: $term,
            notaDefinitiva: $converted['nota_definitiva'],
            notaPorcentual: $converted['nota_porcentual'],
            tipoResultado: $converted['tipo_resultado'],
            escalaOrigen: $converted['escala_origen'],
            estadoAprobacion: $converted['estado_aprobacion'],
            porcentajeAsistencia: $attendancePct,
            detalleEvaluacionJson: $detalle,
        );

        return $dto->toArray();
    }

    /**
     * @param list<string> $knownAttributes
     * @param list<string> $warnings
     * @param list<string> $unexpectedKeys
     * @param array<string, mixed> $preservedInExt
     * @return array<string, string>
     */
    private function collectUnexpectedAttributes(
        DOMElement $element,
        array $knownAttributes,
        array &$warnings,
        array &$unexpectedKeys,
        array &$preservedInExt,
    ): array {
        $localExt = [];

        foreach ($element->attributes as $attr) {
            if (!in_array($attr->nodeName, $knownAttributes, true)) {
                $unexpectedKeys[] = $attr->nodeName;
                $preservedInExt[$attr->nodeName] = $attr->nodeValue;
                $localExt[$attr->nodeName] = $attr->nodeValue;
                $this->recordWarning(
                    self::SOURCE_VERSION,
                    sprintf("Atributo XML opcional desconocido '%s' preservado en \$.ext.", $attr->nodeName),
                    $warnings,
                    ['attribute' => $attr->nodeName],
                );
            }
        }

        return $localExt;
    }

    private function parseSafeXml(string $xml): DOMDocument
    {
        $bytes = strlen($xml);
        if ($bytes > self::MAX_XML_BYTES) {
            throw XmlSecurityException::payloadTooLarge($bytes, self::MAX_XML_BYTES);
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml, $matches) === 1) {
            throw XmlSecurityException::forbiddenConstruct(strtoupper($matches[0]));
        }

        $previousState = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;

        $loaded = trim($xml) !== '' && $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());

        libxml_clear_errors();
        libxml_use_internal_errors($previousState);

        if (!$loaded || $dom->documentElement === null) {
            throw XmlSecurityException::malformedXml($errors);
        }

        $depth = $this->measureDepth($dom->documentElement);
        if ($depth > self::MAX_XML_DEPTH) {
            throw XmlSecurityException::maxDepthExceeded(self::MAX_XML_DEPTH);
        }

        return $dom;
    }

    private function measureDepth(DOMNode $node, int $current = 1): int
    {
        $max = $current;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $max = max($max, $this->measureDepth($child, $current + 1));
            }
        }

        return $max;
    }

    private function firstChildByTag(DOMElement $parent, string $tagName): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === $tagName) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractSkills(DOMElement $recordEl): array
    {
        $skillsEl = $this->firstChildByTag($recordEl, 'skills');
        if ($skillsEl === null) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['skills']);
        }

        $skills = [];
        foreach ($skillsEl->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === 'skill') {
                $text = trim($child->textContent);
                if ($text !== '') {
                    $skills[] = $text;
                }
            }
        }

        if ($skills === []) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['skills/skill']);
        }

        return $skills;
    }

    /**
     * @return list<EvaluacionItemDto>
     */
    private function extractItems(DOMElement $recordEl): array
    {
        $itemsEl = $this->firstChildByTag($recordEl, 'items');
        if ($itemsEl === null) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['items']);
        }

        $items = [];
        foreach ($itemsEl->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->nodeName !== 'item') {
                continue;
            }

            $titulo = trim($child->textContent);
            $pctAttr = trim($child->getAttribute('pct'));
            if ($titulo === '' || $pctAttr === '' || !is_numeric($pctAttr)) {
                throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['items/item/@pct']);
            }

            $weightAttr = trim($child->getAttribute('weight'));
            $items[] = new EvaluacionItemDto(
                momento: $this->mapEnumValue($child->getAttribute('stage'), LmsFieldMappings::MOMENT_MAP, self::SOURCE_VERSION, 'item/@stage'),
                instrumento: $this->mapEnumValue($child->getAttribute('method'), LmsFieldMappings::INSTRUMENT_MAP, self::SOURCE_VERSION, 'item/@method'),
                tipo: $this->mapEnumValue($child->getAttribute('type'), LmsFieldMappings::ITEM_TYPE_MAP, self::SOURCE_VERSION, 'item/@type'),
                titulo: $titulo,
                notaPorcentaje: (float) $pctAttr,
                ponderacion: $weightAttr !== '' ? (float) $weightAttr : null,
            );
        }

        if ($items === []) {
            throw AdaptationException::missingRequiredFields(self::SOURCE_VERSION, ['items/item']);
        }

        return $items;
    }
}
