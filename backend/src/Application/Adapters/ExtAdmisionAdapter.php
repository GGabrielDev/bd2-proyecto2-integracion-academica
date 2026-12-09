<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Domain\Contract\AdaptationResult;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\EstatusCace;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoAlumno;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use Psr\Log\LoggerInterface;

/**
 * Adapts ext_admision-v1 payloads into the canonical UNEG EstudianteDto and perfil_json.
 */
final class ExtAdmisionAdapter extends AbstractExternalAdapter
{
    private const string SOURCE_VERSION = 'ext_admision-v1';

    private const array REQUIRED_KEYS = [
        'student_dni',
        'first_name',
        'last_name',
        'institutional_email',
        'campus_code',
        'program_name',
        'study_level',
        'student_type',
        'cohort_year',
        'academic_status',
    ];

    private const array KNOWN_KEYS = [
        'source_version',
        'student_dni',
        'first_name',
        'last_name',
        'institutional_email',
        'campus_code',
        'program_name',
        'study_level',
        'student_type',
        'cohort_year',
        'academic_status',
        'emergency_contact',
        'admission_mode',
        'ext',
    ];

    private const array CAMPUS_MAP = [
        'POZ' => SedeUneg::PUERTO_ORDAZ->value,
        'BOL' => SedeUneg::CIUDAD_BOLIVAR->value,
        'CBL' => SedeUneg::CIUDAD_BOLIVAR->value,
        'GUA' => SedeUneg::GUASIPATI->value,
        'CAL' => SedeUneg::EL_CALLAO->value,
    ];

    private const array LEVEL_MAP = [
        'undergraduate_eng' => NivelEstudio::PREGRADO_PROFESIONAL->value,
        'undergraduate_prof' => NivelEstudio::PREGRADO_PROFESIONAL->value,
        'undergraduate_tsu' => NivelEstudio::PREGRADO_TSU->value,
        'postgraduate' => NivelEstudio::POSTGRADO->value,
    ];

    private const array STUDENT_TYPE_MAP = [
        'aspirant' => TipoAlumno::ASPIRANTE->value,
        'regular' => TipoAlumno::REGULAR->value,
        'special' => TipoAlumno::ESPECIAL->value,
        'free' => TipoAlumno::LIBRE->value,
        'auditor' => TipoAlumno::OYENTE->value,
    ];

    private const array STATUS_MAP = [
        'enrolled_active' => EstatusCace::ACTIVO->value,
        'active' => EstatusCace::ACTIVO->value,
        'inactive' => EstatusCace::INACTIVO->value,
        'not_enrolled' => EstatusCace::NO_INSCRITO->value,
        'conditional' => EstatusCace::REGIMEN_CONDICIONAL->value,
        'conditional_probation' => EstatusCace::REGIMEN_CONDICIONAL->value,
        'temp_withdrawal' => EstatusCace::RETIRO_TEMPORAL->value,
        'temp_suspension' => EstatusCace::SUSPENSION_TEMPORAL->value,
        'definitive_withdrawal' => EstatusCace::RETIRO_DEFINITIVO->value,
        'definitive_suspension' => EstatusCace::SUSPENSION_DEFINITIVA->value,
        'graduated' => EstatusCace::EGRESADO->value,
        'expelled' => EstatusCace::EXPULSADO->value,
    ];

    private OpisJsonSchemaValidator $schemaValidator;

    public function __construct(
        ?OpisJsonSchemaValidator $schemaValidator = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($logger);
        $this->schemaValidator = $schemaValidator ?? new OpisJsonSchemaValidator();
    }

    public function supports(string $sourceCode, string $contractVersion = ''): bool
    {
        return $sourceCode === 'ext_admision'
            && ($contractVersion === '' || $contractVersion === self::SOURCE_VERSION);
    }

    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult
    {
        $source = $contractVersion !== '' ? $contractVersion : self::SOURCE_VERSION;
        $payload = $this->decodeJsonObject($rawPayload, $source);

        $warnings = [];
        $extra = $this->collectUnexpectedKeys($payload, self::KNOWN_KEYS, $source, $warnings);
        $this->assertRequiredKeys($payload, self::REQUIRED_KEYS, $extra['unexpectedKeys'], $source);

        $cedula = trim((string) $payload['student_dni']);
        if (preg_match('/^[VEJG]-?[0-9]{5,12}$/', $cedula) !== 1) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_cedula',
                message: sprintf("La cédula '%s' no cumple el formato UNEG esperado.", $cedula),
                extraDetails: ['field' => 'student_dni', 'value' => $cedula],
            );
        }

        $email = trim((string) $payload['institutional_email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_email',
                message: sprintf("El correo institucional '%s' no es válido.", $email),
                extraDetails: ['field' => 'institutional_email'],
            );
        }

        if (!is_int($payload['cohort_year']) && !(is_string($payload['cohort_year']) && ctype_digit($payload['cohort_year']))) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_cohort',
                message: 'El campo cohort_year debe ser un año entero válido.',
                extraDetails: ['field' => 'cohort_year'],
            );
        }

        $cohorte = (int) $payload['cohort_year'];
        $sede = SedeUneg::from($this->mapEnumValue($payload['campus_code'], self::CAMPUS_MAP, $source, 'campus_code'));
        $nivel = NivelEstudio::from($this->mapEnumValue($payload['study_level'], self::LEVEL_MAP, $source, 'study_level'));
        $tipoAlumno = TipoAlumno::from($this->mapEnumValue($payload['student_type'], self::STUDENT_TYPE_MAP, $source, 'student_type'));
        $estatus = EstatusCace::from($this->mapEnumValue($payload['academic_status'], self::STATUS_MAP, $source, 'academic_status'));

        $perfilJson = [
            'schema_version' => '1.0',
            'fuente_version' => self::SOURCE_VERSION,
            'datos_ingreso' => [
                'modalidad_ingreso' => is_string($payload['admission_mode'] ?? null)
                    ? $payload['admission_mode']
                    : 'equivalencia_externa',
                'sede_destino' => $sede->value,
            ],
            'ext' => array_merge(
                is_array($payload['ext'] ?? null) ? $payload['ext'] : [],
                $extra['preservedInExt'],
            ),
        ];

        if (isset($payload['emergency_contact']) && is_array($payload['emergency_contact'])) {
            $contact = $payload['emergency_contact'];
            if (
                !empty($contact['name'])
                && !empty($contact['relationship'])
                && !empty($contact['phone'])
            ) {
                $perfilJson['contacto_emergencia'] = [
                    'nombre' => (string) $contact['name'],
                    'parentesco' => (string) $contact['relationship'],
                    'telefono' => (string) $contact['phone'],
                ];
            } else {
                $this->recordWarning(
                    $source,
                    'Contacto de emergencia incompleto; se omite mediante fallback documentado.',
                    $warnings,
                    ['field' => 'emergency_contact'],
                );
            }
        } else {
            $this->recordWarning(
                $source,
                "Atributo opcional 'emergency_contact' ausente; se omite contacto de emergencia en perfil_json.",
                $warnings,
                ['field' => 'emergency_contact'],
            );
        }

        $this->schemaValidator->assertValid(
            $perfilJson,
            OpisJsonSchemaValidator::SCHEMA_ESTUDIANTE_PERFIL,
            $source,
        );

        $dto = new EstudianteDto(
            cedula: $cedula,
            nombres: trim((string) $payload['first_name']),
            apellidos: trim((string) $payload['last_name']),
            emailInstitucional: $email,
            sede: $sede,
            proyectoCarrera: trim((string) $payload['program_name']),
            nivelEstudio: $nivel,
            tipoAlumno: $tipoAlumno,
            cohorte: $cohorte,
            estadoAcademico: $estatus,
            perfilJson: $perfilJson,
            fuenteVersion: self::SOURCE_VERSION,
        );

        return new AdaptationResult(
            sourceVersion: self::SOURCE_VERSION,
            canonicalData: $dto->toArray(),
            warnings: $warnings,
            unexpectedKeys: $extra['unexpectedKeys'],
            preservedInExt: $extra['preservedInExt'],
        );
    }
}
