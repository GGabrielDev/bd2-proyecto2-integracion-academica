# Hub de Integración Académica UNEG

Lenguaje ubicuo del sistema destino **UNEG** que normaliza e integra información estudiantil, curricular y evaluativa proveniente de fuentes universitarias externas heterogéneas.

## Identidad y Fuentes

**Fuente Externa**:
Sistema universitario ajeno a la UNEG que origina registros académicos heterogéneos (`ext_admision`, `ext_bienestar`, `ext_registro`, `ext_lms`) sujetos a traducción antes de integrarse.
_Avoid_: sistema interno, fuente UNEG.

**Cédula**:
Identificador natural único y transversal que unifica la identidad de cada **Estudiante** a través de todas las **Fuentes Externas** y su historial en el **Hub UNEG**.
_Avoid_: carnet, expediente paralelo, matrícula externa.

**Estudiante**:
Persona con **Cédula** única, sede regional, proyecto de carrera, nivel de estudio, tipo de alumno y **Estatus CACE** dentro del modelo destino UNEG.
_Avoid_: usuario, cuenta, ciudadano.

**Estatus CACE**:
Uno de los diez estados académicos oficiales UNEG (`activo`, `inactivo`, `no_inscrito`, `regimen_condicional`, `retiro_temporal`, `suspension_temporal`, `retiro_definitivo`, `suspension_definitiva`, `egresado`, `expulsado`).
_Avoid_: estado genérico, bandera activo/inactivo.

**Beneficio Socioeconómico**:
Apoyo institucional del programa `BSEUNEG` (beca, ayudantía, preparaduría o estudiante asesor) asociado a un **Estudiante** sin alterar su identidad ni su **Estatus CACE**.
_Avoid_: subvención externa, beca genérica.

## Currículo y Evaluación

**Lapso Académico**:
Período lectivo oficial UNEG en el que se cursan **Unidades Curriculares**, pudiendo ser semestre regular, curso intensivo CIVA o período trimestral/modular de postgrado.
_Avoid_: ciclo externo, cuatrimestre.

**Unidad Curricular**:
Materia, proyecto de investigación o taller de desarrollo humano del catálogo UNEG con carga en unidades de crédito (`0` en talleres, `1` a `20` en asignaturas regulares).
_Avoid_: curso genérico, asignatura sin créditos.

**Inscripción**:
Vínculo único entre un **Estudiante**, una **Unidad Curricular** y un **Lapso Académico**, con sección, número de intento y modalidad de cursado.
_Avoid_: matrícula, registro suelto.

**Calificación**:
Resultado oficial UNEG asociado a una **Inscripción**, expresado en escala entera `1..10` (aprobatoria desde `6`) o como resultado especial (`OB`, `NP`, `A`, `NA`) junto con su desglose por competencias y momentos evaluativos.
_Avoid_: puntaje bruto, nota porcentual sin escala.

**Nota de Observación (`OB`)**:
Resultado transitorio asignado a un **Estudiante** con desempeño acumulado mínimo pendiente de cierre o rectificación hacia una **Calificación** definitiva `1..10`.
_Avoid_: nota pendiente informal, reprobación definitiva.

**Índice Académico**:
Promedio ponderado por unidades de crédito con dos decimales calculado sobre las **Calificaciones** numéricas de un **Estudiante** (Art. 34), incluyendo reprobadas y excluyendo resultados especiales y talleres de `0` créditos.
_Avoid_: promedio simple, promedio solo de aprobadas.

**Advertencia Reglamentaria**:
Señal no bloqueante registrada sobre una **Calificación** cuando alguna actividad supera `25%` de ponderación o la asistencia queda por debajo del mínimo reglamentario (`75%` en pregrado, `80%` en postgrado).
_Avoid_: error fatal de validación, rechazo de acta.

## Integración y Resguardo

**Adaptación Canónica**:
Proceso de mapeo de nombres de atributos, estructuras y escalas externas (`0–20`, `0–100`) hacia el modelo oficial UNEG previo a cualquier validación estricta o persistencia.
_Avoid_: rechazo ciego en entrada, conversión silenciosa.

**Precedencia (*Source of Truth*)**:
Regla que asigna autoridad exclusiva por dominio a cada **Fuente Externa** para impedir que una fuente secundaria sobrescriba datos maestros de otra.
_Avoid_: último escritor gana (*last-write-wins*).

**Dependencia Faltante**:
Condición en la que un evento de una **Fuente Externa** referencia una **Cédula** o **Inscripción** aún inexistente, quedando aislado en bitácora sin crear registros ficticios ni abortar registros válidos del mismo lote.
_Avoid_: inserción huérfana, fallo completo de lote.

**Lote de Ingesta**:
Ejecución trazable de sincronización o carga desde una **Fuente Externa** que agrupa múltiples **Eventos de Ingesta** y su instantánea cruda respaldada en el **Acervo**.
_Avoid_: petición aislada sin trazabilidad.

**Evento de Ingesta**:
Registro individual de auditoría técnica que conserva el payload crudo recibido y clasifica el resultado de **Adaptación Canónica** e integración (`integrado`, `advertencia_adaptacion`, `error_adaptacion`, `dependencia_faltante`, `omitido_precedencia`).
_Avoid_: log genérico de consola.

**Acervo**:
Repositorio lógico desacoplado de almacenamiento donde se resguardan instantáneas crudas y reportes archivados verificados mediante tipo MIME e integridad criptográfica.
_Avoid_: carpeta pública web, ruta absoluta del sistema operativo.
