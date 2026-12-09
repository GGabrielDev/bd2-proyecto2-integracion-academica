import { useState } from 'react';
import { RbacGuard } from '../auth/RbacGuard';
import { AlmacenamientosSection } from './AlmacenamientosSection';
import { AuditoriaSection } from './AuditoriaSection';
import { SistemasFuenteSection } from './SistemasFuenteSection';
import { UsuariosSection } from './UsuariosSection';

type AdminSubTab = 'sistemas' | 'almacenamientos' | 'usuarios' | 'auditoria';

export function AdminWorkspacePage() {
  const [subTab, setSubTab] = useState<AdminSubTab>('sistemas');

  return (
    <RbacGuard allowedRoles={['admin']} sectionName="Administración RBAC del Hub">
      <div>
        <div className="subnav" role="tablist" aria-label="Submódulos de administración">
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'sistemas'}
            className={`subnav-btn ${subTab === 'sistemas' ? 'active' : ''}`}
            onClick={() => setSubTab('sistemas')}
          >
            Sistemas Fuente
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'almacenamientos'}
            className={`subnav-btn ${subTab === 'almacenamientos' ? 'active' : ''}`}
            onClick={() => setSubTab('almacenamientos')}
          >
            Almacenamientos (.env)
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'usuarios'}
            className={`subnav-btn ${subTab === 'usuarios' ? 'active' : ''}`}
            onClick={() => setSubTab('usuarios')}
          >
            Usuarios RBAC
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={subTab === 'auditoria'}
            className={`subnav-btn ${subTab === 'auditoria' ? 'active' : ''}`}
            onClick={() => setSubTab('auditoria')}
          >
            Auditoría
          </button>
        </div>

        {subTab === 'sistemas' && <SistemasFuenteSection />}
        {subTab === 'almacenamientos' && <AlmacenamientosSection />}
        {subTab === 'usuarios' && <UsuariosSection />}
        {subTab === 'auditoria' && <AuditoriaSection />}
      </div>
    </RbacGuard>
  );
}
