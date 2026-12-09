import type {
  CatalogoUnidadesQuery,
  CatalogoUnidadesResponse,
  EstadisticasCompetenciasResponse,
  HealthStatusResponse,
  LapsoAcademico,
  RendimientoEvaluacionesResponse,
  UnidadCurricularItem,
} from './types';

/**
 * Datos mock de desarrollo local para vistas públicas anónimas.
 * Estrictamente libre de cédulas o nombres de estudiantes.
 */
export const MOCK_HEALTH: HealthStatusResponse = {
  status: 'ok',
  service: 'uneg-integracion-academica-api (mock-local)',
  timestamp: '2026-12-08T00:00:00Z',
  checks: {
    api: { status: 'ok' },
    database: { status: 'not_configured' },
    storage: { status: 'not_configured' },
  },
};

export const MOCK_LAPSOS: readonly LapsoAcademico[] = [
  {
    codigo: '2026-I',
    nombre: 'Semestre Regular 2026-I',
    tipo_lapso: 'semestre_regular',
    fecha_inicio: '2026-03-16',
    fecha_fin: '2026-07-10',
    activo: true,
  },
  {
    codigo: 'CIVA-2026',
    nombre: 'Curso Intensivo Vacacional CIVA 2026',
    tipo_lapso: 'civa_intensivo',
    fecha_inicio: '2026-07-27',
    fecha_fin: '2026-08-28',
    activo: false,
  },
  {
    codigo: '2025-II',
    nombre: 'Semestre Regular 2025-II',
    tipo_lapso: 'semestre_regular',
    fecha_inicio: '2025-10-06',
    fecha_fin: '2026-02-06',
    activo: false,
  },
];

export const MOCK_UNIDADES_CURRICULARES: readonly UnidadCurricularItem[] = [
  {
    asignatura_codigo: 'INF-4214',
    asignatura_nombre: 'Bases de Datos II',
    descripcion: 'Modelado híbrido relacional y JSON, índices virtuales, multivaluados, FULLTEXT y XML/XSD.',
    tipo_unidad: 'regular',
    creditos: 4,
    area_conocimiento: 'Sistemas de Información',
    departamento: 'Ciencia y Tecnología',
  },
  {
    asignatura_codigo: 'INF-4123',
    asignatura_nombre: 'Ingeniería del Software',
    descripcion: 'Arquitectura modular, pruebas TDD, contratos de interfaz y control de versiones.',
    tipo_unidad: 'regular',
    creditos: 4,
    area_conocimiento: 'Desarrollo de Software',
    departamento: 'Ciencia y Tecnología',
  },
  {
    asignatura_codigo: 'INF-3112',
    asignatura_nombre: 'Estructuras de Datos',
    descripcion: 'Árboles, grafos, tablas hash y complejidad algorítmica aplicada.',
    tipo_unidad: 'regular',
    creditos: 4,
    area_conocimiento: 'Algoritmos y Computación',
    departamento: 'Ciencia y Tecnología',
  },
  {
    asignatura_codigo: 'DHU-0001',
    asignatura_nombre: 'Taller de Ecología y Medio Ambiente',
    descripcion: 'Taller de Desarrollo Humano con evaluación cualitativa A/NA (0 UC, Art. 31).',
    tipo_unidad: 'taller_desarrollo_humano',
    creditos: 0,
    area_conocimiento: 'Desarrollo Humano',
    departamento: 'Formación General',
  },
  {
    asignatura_codigo: 'DHU-0002',
    asignatura_nombre: 'Participación Comunitaria y Ciudadanía',
    descripcion: 'Taller formativo comunitario sin unidades de crédito (0 UC, calificación cualitativa A/NA).',
    tipo_unidad: 'taller_desarrollo_humano',
    creditos: 0,
    area_conocimiento: 'Desarrollo Humano',
    departamento: 'Formación General',
  },
  {
    asignatura_codigo: 'INF-5901',
    asignatura_nombre: 'Trabajo Especial de Grado',
    descripcion: 'Proyecto de investigación aplicada y defensa técnica en ingeniería informática.',
    tipo_unidad: 'proyecto_investigacion',
    creditos: 6,
    area_conocimiento: 'Investigación Aplicada',
    departamento: 'Ciencia y Tecnología',
  },
];

const MOCK_COMPETENCIAS_BY_LAPSO: Record<string, EstadisticasCompetenciasResponse> = {
  '2026-I': {
    periodo_codigo: '2026-I',
    items: [
      {
        competencia: 'modelado-json',
        total_evaluaciones: 48,
        total_aprobados: 43,
        tasa_aprobacion_pct: 89.58,
        promedio_nota_definitiva: 7.92,
        promedio_porcentual: 77.4,
      },
      {
        competencia: 'sql-avanzado',
        total_evaluaciones: 48,
        total_aprobados: 41,
        tasa_aprobacion_pct: 85.42,
        promedio_nota_definitiva: 7.56,
        promedio_porcentual: 74.1,
      },
      {
        competencia: 'seguridad-xml-xsd',
        total_evaluaciones: 36,
        total_aprobados: 32,
        tasa_aprobacion_pct: 88.89,
        promedio_nota_definitiva: 8.11,
        promedio_porcentual: 79.85,
      },
      {
        competencia: 'conciencia-ambiental',
        total_evaluaciones: 62,
        total_aprobados: 59,
        tasa_aprobacion_pct: 95.16,
        promedio_nota_definitiva: 0,
        promedio_porcentual: 88.0,
      },
    ],
  },
  'CIVA-2026': {
    periodo_codigo: 'CIVA-2026',
    items: [
      {
        competencia: 'sql-avanzado',
        total_evaluaciones: 22,
        total_aprobados: 18,
        tasa_aprobacion_pct: 81.82,
        promedio_nota_definitiva: 7.18,
        promedio_porcentual: 70.5,
      },
      {
        competencia: 'arquitectura-modular',
        total_evaluaciones: 19,
        total_aprobados: 17,
        tasa_aprobacion_pct: 89.47,
        promedio_nota_definitiva: 7.84,
        promedio_porcentual: 76.9,
      },
    ],
  },
  '2025-II': {
    periodo_codigo: '2025-II',
    items: [
      {
        competencia: 'estructuras-lineales',
        total_evaluaciones: 54,
        total_aprobados: 44,
        tasa_aprobacion_pct: 81.48,
        promedio_nota_definitiva: 7.05,
        promedio_porcentual: 69.2,
      },
      {
        competencia: 'modelado-relacional',
        total_evaluaciones: 50,
        total_aprobados: 45,
        tasa_aprobacion_pct: 90.0,
        promedio_nota_definitiva: 8.02,
        promedio_porcentual: 78.9,
      },
    ],
  },
};

const MOCK_RENDIMIENTO_BY_LAPSO: Record<string, RendimientoEvaluacionesResponse> = {
  '2026-I': {
    periodo_codigo: '2026-I',
    items: [
      {
        asignatura_codigo: 'INF-4214',
        asignatura_nombre: 'Bases de Datos II',
        momento: 'inicial',
        tipo_evaluacion: 'taller',
        total_registros: 48,
        promedio_porcentual_componente: 80.25,
      },
      {
        asignatura_codigo: 'INF-4214',
        asignatura_nombre: 'Bases de Datos II',
        momento: 'procesos',
        tipo_evaluacion: 'parcial',
        total_registros: 48,
        promedio_porcentual_componente: 73.6,
      },
      {
        asignatura_codigo: 'INF-4214',
        asignatura_nombre: 'Bases de Datos II',
        momento: 'procesos',
        tipo_evaluacion: 'laboratorio',
        total_registros: 48,
        promedio_porcentual_componente: 81.4,
      },
      {
        asignatura_codigo: 'INF-4214',
        asignatura_nombre: 'Bases de Datos II',
        momento: 'integrador',
        tipo_evaluacion: 'actividad_integradora',
        total_registros: 46,
        promedio_porcentual_componente: 78.9,
      },
      {
        asignatura_codigo: 'INF-4123',
        asignatura_nombre: 'Ingeniería del Software',
        momento: 'integrador',
        tipo_evaluacion: 'proyecto',
        total_registros: 36,
        promedio_porcentual_componente: 82.15,
      },
    ],
  },
  'CIVA-2026': {
    periodo_codigo: 'CIVA-2026',
    items: [
      {
        asignatura_codigo: 'INF-4214',
        asignatura_nombre: 'Bases de Datos II',
        momento: 'procesos',
        tipo_evaluacion: 'laboratorio',
        total_registros: 22,
        promedio_porcentual_componente: 72.8,
      },
      {
        asignatura_codigo: 'INF-4123',
        asignatura_nombre: 'Ingeniería del Software',
        momento: 'integrador',
        tipo_evaluacion: 'proyecto',
        total_registros: 19,
        promedio_porcentual_componente: 76.9,
      },
    ],
  },
  '2025-II': {
    periodo_codigo: '2025-II',
    items: [
      {
        asignatura_codigo: 'INF-3112',
        asignatura_nombre: 'Estructuras de Datos',
        momento: 'inicial',
        tipo_evaluacion: 'parcial',
        total_registros: 54,
        promedio_porcentual_componente: 67.4,
      },
      {
        asignatura_codigo: 'INF-3112',
        asignatura_nombre: 'Estructuras de Datos',
        momento: 'integrador',
        tipo_evaluacion: 'proyecto',
        total_registros: 50,
        promedio_porcentual_componente: 74.9,
      },
    ],
  },
};

export function queryMockUnidades(params: CatalogoUnidadesQuery): CatalogoUnidadesResponse {
  const term = (params.q ?? '').trim().toLowerCase();
  const tipo = params.tipo_unidad && params.tipo_unidad !== 'todos' ? params.tipo_unidad : null;

  const filtered = MOCK_UNIDADES_CURRICULARES.filter((item) => {
    if (tipo !== null && item.tipo_unidad !== tipo) {
      return false;
    }
    if (term === '') {
      return true;
    }

    const haystack = `${item.asignatura_codigo} ${item.asignatura_nombre} ${item.descripcion ?? ''} ${item.area_conocimiento} ${item.departamento}`.toLowerCase();
    return term.split(/\s+/).every((token) => haystack.includes(token));
  }).map((item) => {
    if (term === '') {
      return item;
    }
    const nameMatch = item.asignatura_nombre.toLowerCase().includes(term) ? 1.5 : 0.75;
    return {
      ...item,
      relevancia: nameMatch,
    };
  });

  return {
    items: filtered,
    total: filtered.length,
    query: params.q ?? '',
  };
}

export function getMockCompetencias(periodoCodigo: string): EstadisticasCompetenciasResponse {
  return MOCK_COMPETENCIAS_BY_LAPSO[periodoCodigo] ?? {
    periodo_codigo: periodoCodigo,
    items: [],
  };
}

export function getMockRendimiento(periodoCodigo: string): RendimientoEvaluacionesResponse {
  return MOCK_RENDIMIENTO_BY_LAPSO[periodoCodigo] ?? {
    periodo_codigo: periodoCodigo,
    items: [],
  };
}
