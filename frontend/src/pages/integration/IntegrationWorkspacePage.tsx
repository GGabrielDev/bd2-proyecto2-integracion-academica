import { useState } from 'react';
import { RbacGuard } from '../auth/RbacGuard';
import { IngestionMonitorSection } from './IngestionMonitorSection';
import { SyncAndMockConfigSection } from './SyncAndMockConfigSection';
import { XmlImportAndReportsSection } from './XmlImportAndReportsSection';

type IntegrationSubTab = 'sync' | 'monitor' | 'xml_reports';

export function IntegrationWorkspacePage() {
  const [subTab, setSubTab] = useState<IntegrationSubTab>('sync');
  const [monitorRefreshKey, setMonitorRefreshKey] = useState(0);

  function triggerMonitorRefresh() {
    setMonitorRefreshKey((prev) => prev + 1);
  }

  return (
    <RbacGuard
      allowedRoles={['operador_integracion', 'admin']}
      sectionName="Integración, Bitácora y XML"
    >
      <div>
        <div className="subnav" role="tablist" aria-label="Submódulos de integración">
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'sync'}
            className={`subnav-btn ${subTab === 'sync' ? 'active' : ''}`}
            onClick={() => setSubTab('sync')}
          >
            Sincronización y Toggle Mock
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'monitor'}
            className={`subnav-btn ${subTab === 'monitor' ? 'active' : ''}`}
            onClick={() => setSubTab('monitor')}
          >
            Monitor Lotes y Eventos
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'xml_reports'}
            className={`subnav-btn ${subTab === 'xml_reports' ? 'active' : ''}`}
            onClick={() => setSubTab('xml_reports')}
          >
            Importador XML y Reportes Archivados
          </button>
        </div>

        {subTab === 'sync' && (
          <SyncAndMockConfigSection onSyncCompleted={triggerMonitorRefresh} />
        )}
        {subTab === 'monitor' && <IngestionMonitorSection refreshKey={monitorRefreshKey} />}
        {subTab === 'xml_reports' && (
          <XmlImportAndReportsSection onImported={triggerMonitorRefresh} />
        )}
      </div>
    </RbacGuard>
  );
}
