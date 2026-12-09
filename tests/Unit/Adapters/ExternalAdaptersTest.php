<?php

declare(strict_types=1);

namespace Tests\Unit\Adapters;

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\Adapters\ExtRegistroAdapter;
use App\Application\UseCases\CanonicalDtoHydrator;
use App\Domain\Contract\ContractAdapterInterface;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Domain\Model\EstadoInscripcion;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use App\MockSources\ExtAdmisionProvider;
use App\MockSources\ExtBienestarProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class ExternalAdaptersTest extends TestCase
{
    private string $fixturesDir;
    private OpisJsonSchemaValidator $schemaValidator;

    protected function setUp(): void
    {
        $this->fixturesDir = dirname(__DIR__, 2) . '/Fixtures';
        $this->schemaValidator = new OpisJsonSchemaValidator(dirname(__DIR__, 3) . '/schemas');
    }

    // --- VALID CASES (6) ---

    public function testExtAdmisionAdapterTransformsValidPayloadToCanonicalEstudianteAndValidatesPerfil(): void
    {
        $adapter = new ExtAdmisionAdapter($this->schemaValidator);
        self::assertInstanceOf(ContractAdapterInterface::class, $adapter);
        self::assertTrue($adapter->supports('ext_admision', 'ext_admision-v1'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_admision-v1.json'));

        self::assertSame('ext_admision-v1', $result->sourceVersion);
        self::assertSame('V-28456789', $result->canonicalData['cedula']);
        self::assertSame('Puerto Ordaz', $result->canonicalData['sede']);
        self::assertSame('pregrado_profesional', $result->canonicalData['nivel_estudio']);
        self::assertSame('activo', $result->canonicalData['estado_academico']);
        self::assertFalse($result->hasWarnings());

        $schemaCheck = $this->schemaValidator->validateEstudiantePerfil($result->canonicalData['perfil_json']);
        self::assertTrue($schemaCheck['valid'], json_encode($schemaCheck['errors']) ?: '');
    }

    public function testExtBienestarAdapterTransformsValidPayloadToCanonicalBeneficio(): void
    {
        $adapter = new ExtBienestarAdapter();
        self::assertTrue($adapter->supports('ext_bienestar', 'ext_bienestar-v1'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_bienestar-v1.json'));

        self::assertSame('ext_bienestar-v1', $result->sourceVersion);
        self::assertSame('V-28456789', $result->canonicalData['cedula']);
        self::assertSame('beca_excelencia', $result->canonicalData['beneficio_socioeconomico']['tipo']);
        self::assertSame('2026-I', $result->canonicalData['beneficio_socioeconomico']['lapso_vigencia']);
        self::assertFalse($result->hasWarnings());

        // También prueba el fixture de evolución partial-enrichment (teaching_assistant -> preparador)
        $enrichment = $this->loadJsonArray('evolution/ext_bienestar-partial-enrichment.json');
        $enrichedResult = $adapter->adapt($enrichment['input_ext_bienestar']);
        self::assertSame('preparador', $enrichedResult->canonicalData['beneficio_socioeconomico']['tipo']);
    }

    public function testExtRegistroAdapterTransformsValidPayloadToCanonicalInscripcion(): void
    {
        $adapter = new ExtRegistroAdapter();
        self::assertTrue($adapter->supports('ext_registro', 'ext_registro-v1'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_registro-v1.json'));

        self::assertSame('ext_registro-v1', $result->sourceVersion);
        self::assertSame('V-28456789', $result->canonicalData['cedula']);
        self::assertSame('INF-4214', $result->canonicalData['asignatura_codigo']);
        self::assertSame('presencial', $result->canonicalData['modalidad_cursado']);
        self::assertSame('inscrito', $result->canonicalData['estado_inscripcion']);
        self::assertSame(1, $result->canonicalData['intento_numero']);
    }

    public function testExtLmsJsonAdapterV1TransformsValidPayloadAndValidatesCanonicalDetalle(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);
        self::assertTrue($adapter->supports('ext_lms', 'ext_lms-v1'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_lms-v1.json'));

        self::assertSame('ext_lms-v1', $result->sourceVersion);
        self::assertSame(8, $result->canonicalData['nota_definitiva']);
        self::assertEqualsWithDelta(78.5, $result->canonicalData['nota_porcentual'], 0.01);
        self::assertSame('aprobado', $result->canonicalData['estado_aprobacion']);
        self::assertNotEmpty($result->canonicalData['detalle_evaluacion_json']['alertas_reglamentarias']);

        $schemaCheck = $this->schemaValidator->validateCalificacionDetalle($result->canonicalData['detalle_evaluacion_json']);
        self::assertTrue($schemaCheck['valid'], json_encode($schemaCheck['errors']) ?: '');
    }

    public function testExtLmsJsonAdapterV2Converts020ScaleAndPreservesProctoringScoreInExt(): void
    {
        $logger = new SpyLogger();
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator, $logger);
        self::assertTrue($adapter->supports('ext_lms', 'ext_lms-v2'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_lms-v2.json'));

        self::assertSame('ext_lms-v2', $result->sourceVersion);
        self::assertSame(8, $result->canonicalData['nota_definitiva']);
        self::assertSame('0-20', $result->canonicalData['escala_origen']);
        self::assertSame(['proctoring_score' => 99], $result->preservedInExt);
        self::assertSame(['proctoring_score' => 99], $result->canonicalData['detalle_evaluacion_json']['ext']);
        self::assertTrue($result->hasWarnings());
        self::assertNotEmpty($logger->warnings);
    }

    public function testExtLmsXmlAdapterTransformsExternalXmlReportToCanonicalGrades(): void
    {
        $adapter = new ExtLmsXmlAdapter($this->schemaValidator);
        self::assertTrue($adapter->supports('ext_lms_xml'));
        self::assertTrue($adapter->supports('ext_lms', 'xml'));

        $result = $adapter->adapt($this->loadFixture('valid/ext_lms-v2-external.xml'));

        self::assertSame('ext_lms-v2-xml', $result->sourceVersion);
        self::assertSame('2026-I', $result->canonicalData['lapso']);
        self::assertSame('INF-4214', $result->canonicalData['asignatura_codigo']);
        self::assertCount(1, $result->canonicalData['registros']);

        $record = $result->canonicalData['registros'][0];
        self::assertSame('V-28456789', $record['cedula']);
        self::assertSame(8, $record['nota_definitiva']);
        self::assertEqualsWithDelta(78.5, $record['nota_porcentual'], 0.01);
        self::assertTrue($this->schemaValidator->validateCalificacionDetalle($record['detalle_evaluacion_json'])['valid']);
    }

    // --- INVALID CASES (8) ---

    public function testExtLmsV1ThrowsAdaptationException422WhenRequiredScorePctIsRenamed(): void
    {
        $logger = new SpyLogger();
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator, $logger);

        try {
            $adapter->adapt($this->loadFixture('evolution/ext_lms-v1-renamed-required.json'));
            self::fail('Se esperaba AdaptationException cuando score_pct fue renombrado a renamed_grade_pct.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('missing_required_field', $e->getReasonCode());
            self::assertContains('score_pct', $e->getDetails()['missing_fields']);
            self::assertContains('renamed_grade_pct', $e->getDetails()['unexpected_keys']);
            self::assertNotEmpty($logger->errors);
        }
    }

    public function testExtAdmisionThrowsAdaptationException422WhenStudentDniIsEmpty(): void
    {
        $adapter = new ExtAdmisionAdapter($this->schemaValidator);

        try {
            $adapter->adapt($this->loadFixture('invalid/ext_admision-v1-missing-dni.json'));
            self::fail('Se esperaba AdaptationException cuando student_dni está vacío.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('missing_required_field', $e->getReasonCode());
            self::assertContains('student_dni', $e->getDetails()['missing_fields']);
        }
    }

    public function testExtLmsV2ThrowsAdaptationException422WhenScoreOutOfRange(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);

        try {
            $adapter->adapt($this->loadFixture('invalid/ext_lms-v2-score-out-of-range.json'));
            self::fail('Se esperaba AdaptationException cuando final_score=25 en escala 0-20.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('invalid_grade_value', $e->getReasonCode());
        }
    }

    public function testExtLmsV2ThrowsAdaptationException422WhenScoreIsStringPendiente(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);

        try {
            $adapter->adapt($this->loadFixture('invalid/ext_lms-v2-score-string.json'));
            self::fail('Se esperaba AdaptationException cuando final_score="pendiente".');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('invalid_grade_value', $e->getReasonCode());
        }
    }

    public function testExtBienestarThrowsAdaptationExceptionWhenCitizenIdOrGrantMissing(): void
    {
        $adapter = new ExtBienestarAdapter();

        try {
            $adapter->adapt(['source_version' => 'ext_bienestar-v1', 'term_code' => '2026-I']);
            self::fail('Se esperaba AdaptationException por campos obligatorios faltantes en ext_bienestar.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('missing_required_field', $e->getReasonCode());
            self::assertContains('citizen_id', $e->getDetails()['missing_fields']);
            self::assertContains('grant_category', $e->getDetails()['missing_fields']);
        }
    }

    public function testExtRegistroThrowsAdaptationExceptionWhenCourseCodeOrAttemptMissing(): void
    {
        $adapter = new ExtRegistroAdapter();

        try {
            $adapter->adapt(['source_version' => 'ext_registro-v1', 'student_dni' => 'V-28456789']);
            self::fail('Se esperaba AdaptationException por campos obligatorios faltantes en ext_registro.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('missing_required_field', $e->getReasonCode());
            self::assertContains('course_code', $e->getDetails()['missing_fields']);
        }
    }

    public function testExtLmsJsonAdapterRejectsMalformedJsonString(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);

        try {
            $adapter->adapt('{malformed_json');
            self::fail('Se esperaba AdaptationException por JSON malformado.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('malformed_json', $e->getReasonCode());
        }
    }

    public function testExtLmsXmlAdapterBlocksXxeDoctypeEntityAndExcessiveDepthBeforeAdaptation(): void
    {
        $adapter = new ExtLmsXmlAdapter($this->schemaValidator);

        try {
            $adapter->adapt($this->loadFixture('hostile/xxe-doctype-entity.xml'));
            self::fail('Se esperaba XmlSecurityException ante <!DOCTYPE / <!ENTITY.');
        } catch (XmlSecurityException $e) {
            self::assertSame(400, $e->getHttpStatusHint());
            self::assertSame('xxe_forbidden_construct', $e->getReasonCode());
        }

        try {
            $adapter->adapt($this->loadFixture('hostile/xml-excessive-depth.xml'));
            self::fail('Se esperaba XmlSecurityException ante profundidad > 25.');
        } catch (XmlSecurityException $e) {
            self::assertSame(400, $e->getHttpStatusHint());
            self::assertSame('max_depth_exceeded', $e->getReasonCode());
        }
    }

    // --- BOUNDARY CASES (6) ---

    public function testBoundaryUnknownOptionalAndMissingAttendanceLogWarningAndPreserveInExt(): void
    {
        $logger = new SpyLogger();
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator, $logger);

        $result = $adapter->adapt($this->loadFixture('evolution/ext_lms-v1-unknown-optional.json'));

        self::assertTrue($result->hasWarnings());
        self::assertNull($result->canonicalData['porcentaje_asistencia']);
        self::assertSame(['proctoring_score'], $result->unexpectedKeys);
        self::assertSame(['proctoring_score' => 99], $result->preservedInExt);
        self::assertSame(['proctoring_score' => 99], $result->canonicalData['detalle_evaluacion_json']['ext']);
        self::assertGreaterThanOrEqual(2, count($logger->warnings));

        $joinedWarnings = implode(' | ', $result->warnings);
        self::assertStringContainsString('advertencia_adaptacion', $joinedWarnings);
    }

    public function testBoundaryMixedBatchIsolatesRenamedRecordWithoutAbortingValidItems(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);
        $batch = $this->loadJsonArray('evolution/ext_lms-v1-mixed-batch.json');

        $valid = [];
        $errors = [];

        foreach ($batch['items'] as $idx => $item) {
            try {
                $valid[] = $adapter->adapt($item);
            } catch (AdaptationException $e) {
                $errors[$idx] = $e;
            }
        }

        self::assertCount(2, $valid);
        self::assertCount(1, $errors);
        self::assertArrayHasKey(1, $errors);
        self::assertContains('score_pct', $errors[1]->getDetails()['missing_fields']);
        self::assertContains('renamed_grade_pct', $errors[1]->getDetails()['unexpected_keys']);
    }

    public function testBoundaryExtRegistroIgnoresStudentOverrideAttemptWithWarning(): void
    {
        $logger = new SpyLogger();
        $adapter = new ExtRegistroAdapter($logger);

        $result = $adapter->adapt($this->loadFixture('evolution/source-of-truth-override-attempt.json'));

        self::assertTrue($result->hasWarnings());
        self::assertContains('student_override_attempt', $result->unexpectedKeys);
        self::assertArrayNotHasKey('nombres', $result->canonicalData);
        self::assertArrayNotHasKey('estado_academico', $result->canonicalData);
        self::assertNotEmpty($logger->warnings);
    }

    public function testBoundaryRectificacionObToNumericProducesValidInitialAndFinalStates(): void
    {
        $adapter = new ExtLmsJsonAdapter($this->schemaValidator);
        $fixture = $this->loadJsonArray('evolution/rectificacion-ob-a-definitiva.json');

        $initial = $adapter->adapt($fixture['estado_inicial']);
        self::assertNull($initial->canonicalData['nota_definitiva']);
        self::assertSame('OB', $initial->canonicalData['tipo_resultado']);
        self::assertSame('observacion_ob', $initial->canonicalData['estado_aprobacion']);

        $rectified = $adapter->adapt($fixture['rectificacion']);
        self::assertSame(8, $rectified->canonicalData['nota_definitiva']);
        self::assertSame('numerica', $rectified->canonicalData['tipo_resultado']);
        self::assertSame('aprobado', $rectified->canonicalData['estado_aprobacion']);
    }

    public function testBoundaryUnicodeAndXssStringsArePreservedRawInJsonWithoutHtmlCorruption(): void
    {
        $adapter = new ExtAdmisionAdapter($this->schemaValidator);
        $unicodeFixture = $this->loadJsonArray('boundary/unicode-diacriticos.json');

        $result = $adapter->adapt($unicodeFixture['estudiante']);
        self::assertSame('José Ángel', $result->canonicalData['nombres']);
        self::assertSame('Peña Ñáñez', $result->canonicalData['apellidos']);
        self::assertSame('Ciudad Bolívar', $result->canonicalData['sede']);

        // La capa de adaptación conserva UTF-8 y no altera observaciones en JSON (el escapado HTML ocurre en vistas HTML).
        $lmsAdapter = new ExtLmsJsonAdapter($this->schemaValidator);
        $xssPayload = $this->loadJsonArray('valid/ext_lms-v1.json');
        $xssPayload['observaciones'] = '<script>alert(1)</script> José Ángel';
        $lmsResult = $lmsAdapter->adapt($xssPayload);
        self::assertSame('<script>alert(1)</script> José Ángel', $lmsResult->canonicalData['detalle_evaluacion_json']['observaciones']);
    }

    public function testBoundaryExtAdmisionMissingOptionalEmergencyContactAppliesDocumentedFallbackWarning(): void
    {
        $logger = new SpyLogger();
        $adapter = new ExtAdmisionAdapter($this->schemaValidator, $logger);
        $payload = $this->loadJsonArray('valid/ext_admision-v1.json');
        unset($payload['emergency_contact']);

        $result = $adapter->adapt($payload);

        self::assertTrue($result->hasWarnings());
        self::assertArrayNotHasKey('contacto_emergencia', $result->canonicalData['perfil_json']);
        self::assertNotEmpty($logger->warnings);
        self::assertTrue($this->schemaValidator->validateEstudiantePerfil($result->canonicalData['perfil_json'])['valid']);
    }

    public function testRejectsJsonListRootUnknownEnumsAndInvalidAdmissionFields(): void
    {
        $admision = new ExtAdmisionAdapter($this->schemaValidator);
        $logger = new SpyLogger();
        $admisionWithLogger = new ExtAdmisionAdapter($this->schemaValidator, $logger);

        try {
            $admision->adapt('[1, 2, 3]');
            self::fail('Se esperaba AdaptationException ante raíz lista.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_root_type', $e->getReasonCode());
        }

        $badCedula = $this->loadJsonArray('valid/ext_admision-v1.json');
        $badCedula['student_dni'] = 'INVALID';
        try {
            $admision->adapt($badCedula);
            self::fail('Se esperaba AdaptationException ante cédula inválida.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_cedula', $e->getReasonCode());
        }

        $badEmail = $this->loadJsonArray('valid/ext_admision-v1.json');
        $badEmail['institutional_email'] = 'no-es-correo';
        try {
            $admision->adapt($badEmail);
            self::fail('Se esperaba AdaptationException ante email inválido.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_email', $e->getReasonCode());
        }

        $badCohort = $this->loadJsonArray('valid/ext_admision-v1.json');
        $badCohort['cohort_year'] = 'dos-mil';
        try {
            $admision->adapt($badCohort);
            self::fail('Se esperaba AdaptationException ante cohorte inválida.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_cohort', $e->getReasonCode());
        }

        $badCampus = $this->loadJsonArray('valid/ext_admision-v1.json');
        $badCampus['campus_code'] = 'UNKNOWN_CAMPUS';
        try {
            $admision->adapt($badCampus);
            self::fail('Se esperaba AdaptationException ante campus desconocido.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_enum_value', $e->getReasonCode());
        }

        $incompleteContact = $this->loadJsonArray('valid/ext_admision-v1.json');
        $incompleteContact['emergency_contact'] = ['name' => 'Solo Nombre'];
        $contactResult = $admisionWithLogger->adapt($incompleteContact);
        self::assertTrue($contactResult->hasWarnings());
        self::assertNotEmpty($logger->warnings);
    }

    public function testRejectsInvalidBienestarRegistroAndLmsV2NestedErrors(): void
    {
        $bienestar = new ExtBienestarAdapter();
        foreach ([
            ['coverage_pct' => 'abc'],
            ['coverage_pct' => 150],
            ['weekly_hours' => 60],
        ] as $override) {
            $payload = array_merge($this->loadJsonArray('valid/ext_bienestar-v1.json'), $override);
            try {
                $bienestar->adapt($payload);
                self::fail('Se esperaba AdaptationException en ext_bienestar.');
            } catch (AdaptationException $e) {
                self::assertSame(422, $e->getHttpStatusHint());
            }
        }

        $registro = new ExtRegistroAdapter();
        $badAttempt = $this->loadJsonArray('valid/ext_registro-v1.json');
        $badAttempt['attempt'] = 9;
        try {
            $registro->adapt($badAttempt);
            self::fail('Se esperaba AdaptationException por attempt=9.');
        } catch (AdaptationException $e) {
            self::assertSame('invalid_attempt', $e->getReasonCode());
        }

        $lms = new ExtLmsJsonAdapter($this->schemaValidator);
        $v2Missing = $this->loadJsonArray('valid/ext_lms-v2.json');
        $v2Missing['learner'] = ['external_id' => 'ext-1'];
        unset($v2Missing['summary']['final_score']);
        try {
            $lms->adapt($v2Missing);
            self::fail('Se esperaba AdaptationException por faltantes en v2.');
        } catch (AdaptationException $e) {
            self::assertContains('learner.dni', $e->getDetails()['missing_fields']);
            self::assertContains('summary.final_score', $e->getDetails()['missing_fields']);
        }
    }

    public function testExtLmsXmlHandlesMalformedUnexpectedRootMissingAttrsAndUnknownOptionalAttrs(): void
    {
        $logger = new SpyLogger();
        $xmlAdapter = new ExtLmsXmlAdapter($this->schemaValidator, $logger);

        $xmlWithExtras = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<externalAcademicReport term="2026-I" scale="0-20" extraRoot="r1">
  <course code="INF-4214" name="Bases de Datos II" />
  <records>
    <studentRecord dni="V-28456789" modality="in_person" campusTag="POZ">
      <score kind="numeric">15.70</score>
      <skills><skill>sql-avanzado</skill></skills>
      <items>
        <item stage="initial" method="self" type="workshop" weight="0.15" pct="80.00">Diagnóstico</item>
      </items>
    </studentRecord>
  </records>
</externalAcademicReport>
XML;
        $res = $xmlAdapter->adapt($xmlWithExtras);
        self::assertTrue($res->hasWarnings());
        self::assertContains('extraRoot', $res->unexpectedKeys);
        self::assertContains('campusTag', $res->unexpectedKeys);
        self::assertNull($res->canonicalData['registros'][0]['porcentaje_asistencia']);

        foreach ([
            ['<otherRoot />', AdaptationException::class],
            ['<externalAcademicReport scale="0-20"><records/></externalAcademicReport>', AdaptationException::class],
            ['<notXml', XmlSecurityException::class],
        ] as [$badXml, $expectedEx]) {
            try {
                $xmlAdapter->adapt($badXml);
                self::fail('Se esperaba excepción para XML inválido: ' . $badXml);
            } catch (\Throwable $e) {
                self::assertInstanceOf($expectedEx, $e);
            }
        }
    }

    public function testExtAdmisionProviderPayloadsAllAdaptCleanlyIncludingV27123456(): void
    {
        $adapter = new ExtAdmisionAdapter($this->schemaValidator);
        $payload = (new ExtAdmisionProvider())->getApplicants(false);

        $byCedula = [];
        foreach ($payload['items'] as $item) {
            $result = $adapter->adapt($item);
            $byCedula[$result->canonicalData['cedula']] = $result->canonicalData;
            $schemaCheck = $this->schemaValidator->validateEstudiantePerfil($result->canonicalData['perfil_json']);
            self::assertTrue($schemaCheck['valid'], json_encode($schemaCheck['errors']) ?: '');
        }

        self::assertArrayHasKey('V-27123456', $byCedula);
        self::assertSame('Ciudad Bolívar', $byCedula['V-27123456']['sede']);
        self::assertSame('regimen_condicional', $byCedula['V-27123456']['estado_academico']);
    }

    public function testExtBienestarProviderPayloadsAllAdaptCleanlyIncludingV27123456(): void
    {
        $adapter = new ExtBienestarAdapter();
        $payload = (new ExtBienestarProvider())->getGrants(false);

        $byCedula = [];
        foreach ($payload['items'] as $item) {
            $result = $adapter->adapt($item);
            $byCedula[$result->canonicalData['cedula']] = $result->canonicalData;
        }

        self::assertArrayHasKey('V-27123456', $byCedula);
        self::assertSame('ayudantia_basica_profesional', $byCedula['V-27123456']['beneficio_socioeconomico']['tipo']);
    }

    public function testExtRegistroAdapterMapsCompletedEnrollmentStateToValidMysqlEnum(): void
    {
        $adapter = new ExtRegistroAdapter();
        $payload = $this->loadJsonArray('valid/ext_registro-v1.json');
        $payload['enrollment_state'] = 'completed';

        $result = $adapter->adapt($payload);

        self::assertSame('aprobado', $result->canonicalData['estado_inscripcion']);
        self::assertContains($result->canonicalData['estado_inscripcion'], EstadoInscripcion::values());
    }

    public function testCanonicalDtoHydratorCollectsWarningsForUnknownOptionalKeysOnPeriodoAndAsignatura(): void
    {
        $logger = new SpyLogger();

        $termWarnings = CanonicalDtoHydrator::extractPeriodoWarnings([
            'source_version' => 'ext_registro-v1',
            'term_code' => '2026-I',
            'term_name' => 'Semestre Regular 2026-I',
            'term_kind' => 'regular_semester',
            'starts_on' => '2026-03-16',
            'ends_on' => '2026-07-03',
            'is_active' => true,
            'extra_term_flag' => 'legacy',
        ], $logger);

        $courseWarnings = CanonicalDtoHydrator::extractAsignaturaWarnings([
            'source_version' => 'ext_registro-v1',
            'course_code' => 'INF-4214',
            'title' => 'Bases de Datos II',
            'unit_category' => 'regular_subject',
            'credit_units' => 4,
            'knowledge_area' => 'Ingeniería en Informática',
            'department' => 'Ciencia y Tecnología',
            'syllabus_url' => 'https://example.invalid/syllabus',
        ], $logger);

        self::assertNotEmpty($termWarnings);
        self::assertStringContainsString('extra_term_flag', $termWarnings[0]);
        self::assertNotEmpty($courseWarnings);
        self::assertStringContainsString('syllabus_url', $courseWarnings[0]);
        self::assertCount(2, $logger->warnings);
    }

    private function loadFixture(string $relativePath): string
    {
        $path = $this->fixturesDir . '/' . $relativePath;
        $contents = file_get_contents($path);
        self::assertIsString($contents, 'No se pudo leer fixture: ' . $path);

        return $contents;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonArray(string $relativePath): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($this->loadFixture($relativePath), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}

final class SpyLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $warnings = [];

    /** @var list<string> */
    public array $errors = [];

    /**
     * @param array<string, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $entry = (string) $message . ' ' . json_encode($context);
        if ($level === 'warning') {
            $this->warnings[] = $entry;
        } elseif ($level === 'error') {
            $this->errors[] = $entry;
        }
    }
}
