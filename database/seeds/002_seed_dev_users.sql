-- ==============================================================================
-- Hub de Integracion Academica UNEG - Usuarios RBAC de Desarrollo/Pruebas
-- NO montar ni ejecutar en produccion.
-- ==============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

INSERT INTO usuarios (nombre, email, password_hash, rol, activo)
VALUES
    (
        'Administrador UNEG Hub',
        'admin@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$c3FWS3lmclo5RE52cG9Seg$51deyQ7QPO0IG7SAUMPtjzdWHtw2tihHyUs3s42B+JU',
        'admin',
        1
    ),
    (
        'Operador Integración UNEG',
        'operador@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$Lm95ZUpZVUJlSnl0eDl5Sg$bBcnq1cNtCefs8P6GI6YjgDYduwlvwIPhUPL1HfEvGE',
        'operador_integracion',
        1
    ),
    (
        'Usuario Consulta Kardex',
        'consulta@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$TExRWUdSbVh5akxMTEJpRA$7mLuryhLxrSeRTcoflk30DaWByTKXB9rc1fPSVJ7UwM',
        'consulta',
        1
    )
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    password_hash = VALUES(password_hash),
    rol = VALUES(rol),
    activo = VALUES(activo);
