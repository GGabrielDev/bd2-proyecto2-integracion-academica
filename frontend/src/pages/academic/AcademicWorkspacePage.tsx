import { useState } from 'react';
import { RbacGuard } from '../auth/RbacGuard';
import { KardexConsultPage } from './KardexConsultPage';
import { NominalQueriesPage } from './NominalQueriesPage';

type AcademicSubTab = 'kardex' | 'consultas';

export function AcademicWorkspacePage() {
  const [subTab, setSubTab] = useState<AcademicSubTab>('kardex');
  const [selectedCedula, setSelectedCedula] = useState<string>('V-28456789');

  function handleOpenKardex(cedula: string) {
    setSelectedCedula(cedula);
    setSubTab('kardex');
  }

  return (
    <RbacGuard
      allowedRoles={['consulta', 'operador_integracion', 'admin']}
      sectionName="Kardex y Consultas Académicas UNEG"
    >
      <div>
        <div className="subnav" role="tablist" aria-label="Submódulos académicos">
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'kardex'}
            className={`subnav-btn ${subTab === 'kardex' ? 'active' : ''}`}
            onClick={() => setSubTab('kardex')}
          >
            Kardex Individual (Art. 34) e Historial OB
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'consultas'}
            className={`subnav-btn ${subTab === 'consultas' ? 'active' : ''}`}
            onClick={() => setSubTab('consultas')}
          >
            Beneficios (VIRTUAL), Competencias (Multivaluado) y Exportar Acta
          </button>
        </div>

        {subTab === 'kardex' ? (
          <KardexConsultPage key={selectedCedula} initialCedula={selectedCedula} />
        ) : (
          <NominalQueriesPage onOpenKardex={handleOpenKardex} />
        )}
      </div>
    </RbacGuard>
  );
}
