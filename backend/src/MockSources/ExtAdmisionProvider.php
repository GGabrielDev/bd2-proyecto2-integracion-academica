<?php

declare(strict_types=1);

namespace App\MockSources;

/**
 * Generates heterogeneous external payloads for ext_admision-v1.
 */
final class ExtAdmisionProvider
{
    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getApplicants(bool $includeBroken = false): array
    {
        $items = [
            [
                'source_version' => 'ext_admision-v1',
                'student_dni' => 'V-28456789',
                'first_name' => 'María Gabriela',
                'last_name' => 'Rondón Salazar',
                'institutional_email' => 'mg.rondon@uneg.edu.ve',
                'campus_code' => 'POZ',
                'program_name' => 'Ingeniería en Informática',
                'study_level' => 'undergraduate_eng',
                'student_type' => 'regular',
                'cohort_year' => 2024,
                'academic_status' => 'enrolled_active',
                'emergency_contact' => [
                    'name' => 'Luis Rondón',
                    'relationship' => 'Padre',
                    'phone' => '+58-414-8523410',
                ],
            ],
            [
                'source_version' => 'ext_admision-v1',
                'student_dni' => 'V-27123456',
                'first_name' => 'José Ángel',
                'last_name' => 'Peña Martínez',
                'institutional_email' => 'ja.pena@uneg.edu.ve',
                'campus_code' => 'CBL',
                'program_name' => 'Ingeniería en Informática',
                'study_level' => 'undergraduate_eng',
                'student_type' => 'regular',
                'cohort_year' => 2023,
                'academic_status' => 'conditional_probation',
                'emergency_contact' => [
                    'name' => 'Carmen Martínez',
                    'relationship' => 'Madre',
                    'phone' => '+58-416-7112233',
                ],
            ],
            [
                'source_version' => 'ext_admision-v1',
                'student_dni' => 'V-30987654',
                'first_name' => 'Ana Sofía',
                'last_name' => 'Mendoza Rivas',
                'institutional_email' => 'as.mendoza@uneg.edu.ve',
                'campus_code' => 'GUA',
                'program_name' => 'Administración de Empresas',
                'study_level' => 'undergraduate_tsu',
                'student_type' => 'regular',
                'cohort_year' => 2025,
                'academic_status' => 'enrolled_active',
            ],
        ];

        if ($includeBroken) {
            $items[] = [
                'source_version' => 'ext_admision-v1',
                'student_dni' => '',
                'first_name' => 'Carlos',
                'last_name' => 'Pérez',
                'institutional_email' => 'c.perez@uneg.edu.ve',
                'campus_code' => 'POZ',
                'program_name' => 'Ingeniería en Informática',
                'study_level' => 'undergraduate_eng',
                'student_type' => 'regular',
                'cohort_year' => 2025,
                'academic_status' => 'enrolled_active',
            ];
        }

        return [
            'source_version' => 'ext_admision-v1',
            'items' => $items,
        ];
    }
}
