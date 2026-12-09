<?php

declare(strict_types=1);

namespace App\MockSources;

use DOMDocument;

/**
 * Generates heterogeneous external payloads for ext_lms (JSON v1, JSON v2, XML v2).
 */
final class ExtLmsProvider
{
    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getGradesV1(bool $simulateAttrChange = false, bool $includeBroken = false): array
    {
        $items = [
            [
                'source_version' => 'ext_lms-v1',
                'student_dni' => 'V-28456789',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'scale' => '0-100',
                'score_pct' => 78.5,
                'result_kind' => 'numeric',
                'attendance_pct' => 92.5,
                'eval_mode' => 'in_person',
                'skills' => ['modelado-json', 'sql-avanzado'],
                'assessments' => [
                    ['phase' => 'initial', 'technique' => 'self', 'kind' => 'workshop', 'label' => 'Diagnóstico Relacional', 'pct' => 80, 'weight' => 0.15],
                    ['phase' => 'process', 'technique' => 'teacher', 'kind' => 'midterm', 'label' => 'Parcial SQL/JSON', 'pct' => 75, 'weight' => 0.25],
                    ['phase' => 'process', 'technique' => 'peer', 'kind' => 'lab', 'label' => 'Laboratorio MySQL 8.4', 'pct' => 82, 'weight' => 0.25],
                    ['phase' => 'integrative', 'technique' => 'teacher', 'kind' => 'capstone', 'label' => 'Proyecto Integrador', 'pct' => 78, 'weight' => 0.35],
                ],
            ],
            [
                'source_version' => 'ext_lms-v1',
                'student_dni' => 'V-28456789',
                'course_code' => 'DHU-0001',
                'term_code' => '2026-I',
                'scale' => 'qualitative',
                'score_pct' => null,
                'result_kind' => 'A',
                'attendance_pct' => 90.0,
                'eval_mode' => 'in_person',
                'skills' => ['conciencia-ambiental'],
                'assessments' => [
                    ['phase' => 'integrative', 'technique' => 'peer', 'kind' => 'workshop', 'label' => 'Taller Desarrollo Humano 0 UC', 'pct' => 90, 'weight' => 0.25],
                ],
            ],
            [
                'source_version' => 'ext_lms-v1',
                'student_dni' => 'V-27123456',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'scale' => '0-100',
                'score_pct' => 54.99,
                'result_kind' => 'numeric',
                'attendance_pct' => 80.0,
                'eval_mode' => 'in_person',
                'skills' => ['sql-avanzado'],
                'assessments' => [
                    ['phase' => 'process', 'technique' => 'teacher', 'kind' => 'midterm', 'label' => 'Evaluación Acumulada', 'pct' => 54.99, 'weight' => 0.25],
                ],
            ],
        ];

        if ($simulateAttrChange) {
            $items = array_map(static function (array $item): array {
                if (array_key_exists('score_pct', $item)) {
                    $value = $item['score_pct'];
                    unset($item['score_pct']);
                    $item['renamed_grade_pct'] = $value;
                }

                return $item;
            }, $items);
        }

        if ($includeBroken) {
            $items[] = [
                'source_version' => 'ext_lms-v1',
                'student_dni' => '',
                'course_code' => 'INF-4214',
                'term_code' => '2026-I',
                'scale' => '0-100',
                'score_pct' => 145.0,
                'result_kind' => 'numeric',
                'attendance_pct' => 70.0,
                'eval_mode' => 'in_person',
                'skills' => [],
                'assessments' => [],
            ];
            $items[] = [
                'source_version' => 'ext_lms-v1',
                'student_dni' => 'V-28456789',
                'course_code' => 'INF-4215',
                'term_code' => '2026-I',
                'scale' => '0-100',
                'renamed_grade_pct' => 84.0,
                'result_kind' => 'numeric',
                'attendance_pct' => 88.0,
                'eval_mode' => 'in_person',
                'skills' => ['arquitectura-software'],
                'assessments' => [
                    ['phase' => 'process', 'technique' => 'teacher', 'kind' => 'midterm', 'label' => 'Parcial Arquitectura', 'pct' => 84.0, 'weight' => 0.25],
                ],
            ];
        }

        return [
            'source_version' => 'ext_lms-v1',
            'items' => $items,
        ];
    }

    /**
     * @return array{source_version: string, items: list<array<string, mixed>>}
     */
    public function getGradesV2(bool $simulateAttrChange = false, bool $includeBroken = false): array
    {
        $items = [
            [
                'source_version' => 'ext_lms-v2',
                'learner' => ['dni' => 'V-28456789'],
                'course' => ['code' => 'INF-4214', 'term' => '2026-I'],
                'summary' => [
                    'grade_scale' => '0-20',
                    'final_score' => 15.7,
                    'result_kind' => 'numeric',
                    'attendance' => 92.5,
                    'modality' => 'in_person',
                ],
                'skills' => ['modelado-json', 'sql-avanzado'],
                'rubric' => [
                    'items' => [
                        ['stage' => 'inicial', 'method' => 'auto_evaluacion', 'type' => 'taller', 'title' => 'Diagnóstico Relacional', 'score_pct' => 80, 'weight' => 0.15],
                        ['stage' => 'procesos', 'method' => 'hetero_evaluacion', 'type' => 'parcial', 'title' => 'Parcial SQL/JSON', 'score_pct' => 75, 'weight' => 0.25],
                        ['stage' => 'procesos', 'method' => 'co_evaluacion', 'type' => 'laboratorio', 'title' => 'Laboratorio MySQL 8.4', 'score_pct' => 82, 'weight' => 0.25],
                        ['stage' => 'integrador', 'method' => 'hetero_evaluacion', 'type' => 'actividad_integradora', 'title' => 'Proyecto Integrador', 'score_pct' => 78, 'weight' => 0.35],
                    ],
                ],
                'proctoring_score' => 99,
            ],
            [
                'source_version' => 'ext_lms-v2',
                'learner' => ['dni' => 'V-30987654'],
                'course' => ['code' => 'MAT-1113', 'term' => '2026-I'],
                'summary' => [
                    'grade_scale' => '0-20',
                    'final_score' => 13.2,
                    'result_kind' => 'numeric',
                    'attendance' => 88.0,
                    'modality' => 'tutorial',
                ],
                'skills' => ['calculo-diferencial'],
                'rubric' => [
                    'items' => [
                        ['stage' => 'procesos', 'method' => 'hetero_evaluacion', 'type' => 'parcial', 'title' => 'Parcial Límites', 'score_pct' => 66, 'weight' => 0.25],
                    ],
                ],
            ],
        ];

        if ($simulateAttrChange) {
            $items = array_map(static function (array $item): array {
                if (isset($item['summary']) && is_array($item['summary']) && array_key_exists('final_score', $item['summary'])) {
                    $value = $item['summary']['final_score'];
                    unset($item['summary']['final_score']);
                    $item['summary']['renamed_final_score'] = $value;
                }

                return $item;
            }, $items);
        }

        if ($includeBroken) {
            $items[] = [
                'source_version' => 'ext_lms-v2',
                'learner' => ['dni' => 'V-28456789'],
                'course' => ['code' => 'INF-4214', 'term' => '2026-I'],
                'summary' => [
                    'grade_scale' => '0-20',
                    'final_score' => 25,
                    'result_kind' => 'numeric',
                    'attendance' => 90.0,
                    'modality' => 'in_person',
                ],
                'skills' => ['sql-avanzado'],
                'rubric' => [
                    'items' => [
                        ['stage' => 'inicial', 'method' => 'auto_evaluacion', 'type' => 'taller', 'title' => 'Diagnóstico', 'score_pct' => 80, 'weight' => 0.25],
                    ],
                ],
            ];
            $items[] = [
                'source_version' => 'ext_lms-v2',
                'learner' => ['dni' => 'V-28456789'],
                'course' => ['code' => 'INF-4214', 'term' => '2026-I'],
                'summary' => [
                    'grade_scale' => '0-20',
                    'final_score' => 'pendiente',
                    'result_kind' => 'numeric',
                    'attendance' => 90.0,
                    'modality' => 'in_person',
                ],
                'skills' => ['sql-avanzado'],
                'rubric' => [
                    'items' => [
                        ['stage' => 'inicial', 'method' => 'auto_evaluacion', 'type' => 'taller', 'title' => 'Diagnóstico', 'score_pct' => 80, 'weight' => 0.25],
                    ],
                ],
            ];
        }

        return [
            'source_version' => 'ext_lms-v2',
            'items' => $items,
        ];
    }

    public function getActasXml(bool $simulateAttrChange = false, bool $includeBroken = false): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElement('externalAcademicReport');
        $root->setAttribute('term', '2026-I');
        $root->setAttribute('scale', '0-20');
        $dom->appendChild($root);

        $course = $dom->createElement('course');
        $course->setAttribute('code', 'INF-4214');
        $course->setAttribute('name', 'Bases de Datos II');
        $root->appendChild($course);

        $recordsEl = $dom->createElement('records');
        $root->appendChild($recordsEl);

        $records = [
            [
                'dni' => 'V-28456789',
                'modality' => 'in_person',
                'attendance' => '92.5',
                'score_kind' => 'numeric',
                'score' => '15.70',
                'skills' => ['modelado-json', 'sql-avanzado'],
                'items' => [
                    ['stage' => 'initial', 'method' => 'self', 'type' => 'workshop', 'weight' => '0.15', 'pct' => '80.00', 'title' => 'Diagnóstico Relacional'],
                    ['stage' => 'process', 'method' => 'teacher', 'type' => 'midterm', 'weight' => '0.25', 'pct' => '75.00', 'title' => 'Parcial SQL/JSON'],
                ],
            ],
            [
                'dni' => 'V-27123456',
                'modality' => 'in_person',
                'attendance' => '80.0',
                'score_kind' => 'numeric',
                'score' => '11.00',
                'skills' => ['sql-avanzado'],
                'items' => [
                    ['stage' => 'process', 'method' => 'teacher', 'type' => 'midterm', 'weight' => '0.25', 'pct' => '55.00', 'title' => 'Parcial SQL/JSON'],
                ],
            ],
        ];

        if ($includeBroken) {
            $records[] = [
                'dni' => '',
                'modality' => 'in_person',
                'attendance' => '90.0',
                'score_kind' => 'numeric',
                'score' => '25.00',
                'skills' => ['sql-avanzado'],
                'items' => [
                    ['stage' => 'initial', 'method' => 'self', 'type' => 'workshop', 'weight' => '0.25', 'pct' => '80.00', 'title' => 'Diagnóstico'],
                ],
            ];
        }

        $scoreTagName = $simulateAttrChange ? 'renamedScore' : 'score';

        foreach ($records as $record) {
            $studentEl = $dom->createElement('studentRecord');
            $studentEl->setAttribute('dni', $record['dni']);
            $studentEl->setAttribute('modality', $record['modality']);
            $studentEl->setAttribute('attendance', $record['attendance']);

            $scoreEl = $dom->createElement($scoreTagName);
            $scoreEl->setAttribute('kind', $record['score_kind']);
            $scoreEl->appendChild($dom->createTextNode($record['score']));
            $studentEl->appendChild($scoreEl);

            $skillsEl = $dom->createElement('skills');
            foreach ($record['skills'] as $skill) {
                $skillEl = $dom->createElement('skill');
                $skillEl->appendChild($dom->createTextNode($skill));
                $skillsEl->appendChild($skillEl);
            }
            $studentEl->appendChild($skillsEl);

            $itemsEl = $dom->createElement('items');
            foreach ($record['items'] as $item) {
                $itemEl = $dom->createElement('item');
                $itemEl->setAttribute('stage', $item['stage']);
                $itemEl->setAttribute('method', $item['method']);
                $itemEl->setAttribute('type', $item['type']);
                $itemEl->setAttribute('weight', $item['weight']);
                $itemEl->setAttribute('pct', $item['pct']);
                $itemEl->appendChild($dom->createTextNode($item['title']));
                $itemsEl->appendChild($itemEl);
            }
            $studentEl->appendChild($itemsEl);

            $recordsEl->appendChild($studentEl);
        }

        return (string) $dom->saveXML();
    }
}
