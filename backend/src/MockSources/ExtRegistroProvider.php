<?php

declare(strict_types=1);

namespace App\MockSources;

/**
 * Generates heterogeneous external payloads for ext_registro-v1 (terms, courses, enrollments).
 */
final class ExtRegistroProvider
{
    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getTerms(): array
    {
        return [
            'source_version' => 'ext_registro-v1',
            'items' => [
                [
                    'source_version' => 'ext_registro-v1',
                    'term_code' => '2026-I',
                    'term_name' => 'Semestre Regular 2026-I',
                    'term_kind' => 'regular_semester',
                    'starts_on' => '2026-03-16',
                    'ends_on' => '2026-07-03',
                    'is_active' => true,
                ],
                [
                    'source_version' => 'ext_registro-v1',
                    'term_code' => 'CIVA-2026',
                    'term_name' => 'Curso Intensivo Vacacional CIVA 2026',
                    'term_kind' => 'intensive_vacation',
                    'starts_on' => '2026-07-20',
                    'ends_on' => '2026-08-21',
                    'is_active' => true,
                ],
                [
                    'source_version' => 'ext_registro-v1',
                    'term_code' => '2026-T1',
                    'term_name' => 'Trimestre Postgrado 2026-T1',
                    'term_kind' => 'postgrad_trimester',
                    'starts_on' => '2026-01-19',
                    'ends_on' => '2026-04-17',
                    'is_active' => true,
                ],
            ],
        ];
    }

    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getCourses(): array
    {
        return [
            'source_version' => 'ext_registro-v1',
            'items' => [
                [
                    'source_version' => 'ext_registro-v1',
                    'course_code' => 'INF-4214',
                    'title' => 'Bases de Datos II',
                    'description' => 'Modelado híbrido relacional y semiestructurado JSON, XML/XSD e índices avanzados.',
                    'unit_category' => 'regular_subject',
                    'credit_units' => 4,
                    'knowledge_area' => 'Ingeniería en Informática',
                    'department' => 'Ciencia y Tecnología',
                    'active' => true,
                ],
                [
                    'source_version' => 'ext_registro-v1',
                    'course_code' => 'INF-4215',
                    'title' => 'Ingeniería de Software',
                    'description' => 'Arquitectura en capas, contratos de integración y pruebas automatizadas TDD.',
                    'unit_category' => 'regular_subject',
                    'credit_units' => 4,
                    'knowledge_area' => 'Ingeniería en Informática',
                    'department' => 'Ciencia y Tecnología',
                    'active' => true,
                ],
                [
                    'source_version' => 'ext_registro-v1',
                    'course_code' => 'MAT-1113',
                    'title' => 'Matemática I',
                    'description' => 'Fundamentos de cálculo diferencial y aplicaciones en ingeniería.',
                    'unit_category' => 'regular_subject',
                    'credit_units' => 3,
                    'knowledge_area' => 'Ciencias Básicas',
                    'department' => 'Ciencia y Tecnología',
                    'active' => true,
                ],
                [
                    'source_version' => 'ext_registro-v1',
                    'course_code' => 'DHU-0001',
                    'title' => 'Taller de Ecología y Medio Ambiente',
                    'description' => 'Taller de Desarrollo Humano orientado a sustentabilidad ambiental.',
                    'unit_category' => 'human_development_workshop',
                    'credit_units' => 0,
                    'knowledge_area' => 'Desarrollo Humano',
                    'department' => 'Formación General',
                    'active' => true,
                ],
            ],
        ];
    }

    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getEnrollments(bool $includeBroken = false): array
    {
        $items = [
            [
                'source_version' => 'ext_registro-v1',
                'student_dni' => 'V-28456789',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'section_id' => '01',
                'attempt' => 1,
                'delivery_mode' => 'in_person',
                'enrollment_state' => 'active',
                'enrolled_at' => '2026-03-16',
            ],
            [
                'source_version' => 'ext_registro-v1',
                'student_dni' => 'V-28456789',
                'course_code' => 'DHU-0001',
                'term_code' => '2026-I',
                'section_id' => '02',
                'attempt' => 1,
                'delivery_mode' => 'in_person',
                'enrollment_state' => 'active',
                'enrolled_at' => '2026-03-16',
            ],
            [
                'source_version' => 'ext_registro-v1',
                'student_dni' => 'V-27123456',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'section_id' => '01',
                'attempt' => 1,
                'delivery_mode' => 'in_person',
                'enrollment_state' => 'active',
                'enrolled_at' => '2026-03-16',
            ],
            [
                'source_version' => 'ext_registro-v1',
                'student_dni' => 'V-30987654',
                'course_code' => 'MAT-1113',
                'term_code' => '2026-I',
                'section_id' => '01',
                'attempt' => 1,
                'delivery_mode' => 'tutorial',
                'enrollment_state' => 'active',
                'enrolled_at' => '2026-03-16',
            ],
        ];

        if ($includeBroken) {
            $items[] = [
                'source_version' => 'ext_registro-v1',
                'student_dni' => '',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'section_id' => '01',
                'attempt' => 0,
                'delivery_mode' => 'in_person',
                'enrollment_state' => 'active',
                'enrolled_at' => '2026-03-16',
            ];
        }

        return [
            'source_version' => 'ext_registro-v1',
            'items' => $items,
        ];
    }
}
