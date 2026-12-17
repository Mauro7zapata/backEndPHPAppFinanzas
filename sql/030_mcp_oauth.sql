-- ============================================================================
-- Migración 030: conector MCP remoto (OAuth 2.1, solo lectura)
--
--   - mcp_codigos: códigos de autorización (un solo uso, 5 minutos, PKCE S256).
--   - mcp_tokens: tokens del conector. «acceso» (mcp_…, 1 hora) y «renovacion» (mcpr_…, 30 días, rota en cada uso).
--     Solo se guarda el hash SHA-256 de cada token. «Familia» agrupa todos los tokens de una autorización: si se
--     reutiliza un código o un token de renovación ya usado, se revoca la familia entera.
--
-- Es idempotente (se puede ejecutar varias veces). No toca ninguna tabla existente. Haz respaldo antes.
-- ============================================================================

CREATE TABLE IF NOT EXISTS mcp_codigos (
    IdCodigo     INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    CodigoHash   CHAR(64)     NOT NULL,
    Familia      CHAR(32)     NOT NULL,
    IdUsuario    INT          NOT NULL,
    ClienteId    VARCHAR(100) NOT NULL,
    RedirectUri  VARCHAR(500) NOT NULL,
    Desafio      VARCHAR(128) NOT NULL,
    Alcance      VARCHAR(100) NOT NULL,
    Expira       DATETIME     NOT NULL,
    Usado        TINYINT(1)   NOT NULL DEFAULT 0,
    Creado       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mcp_codigos_hash (CodigoHash),
    KEY ix_mcp_codigos_expira (Expira),
    CONSTRAINT fk_mcp_codigos_usuario FOREIGN KEY (IdUsuario) REFERENCES usuarios (IdUsuario) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcp_tokens (
    IdToken      INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    TokenHash    CHAR(64)     NOT NULL,
    Tipo         ENUM('acceso','renovacion') NOT NULL,
    Familia      CHAR(32)     NOT NULL,
    IdUsuario    INT          NOT NULL,
    ClienteId    VARCHAR(100) NOT NULL,
    Alcance      VARCHAR(100) NOT NULL,
    Expira       DATETIME     NOT NULL,
    Usado        TINYINT(1)   NOT NULL DEFAULT 0,
    Revocado     TINYINT(1)   NOT NULL DEFAULT 0,
    Creado       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mcp_tokens_hash (TokenHash),
    KEY ix_mcp_tokens_familia (Familia),
    KEY ix_mcp_tokens_usuario (IdUsuario),
    KEY ix_mcp_tokens_expira (Expira),
    CONSTRAINT fk_mcp_tokens_usuario FOREIGN KEY (IdUsuario) REFERENCES usuarios (IdUsuario) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verificación: deben salir 2 tablas.
SELECT COUNT(*) AS tablas_mcp FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN ('mcp_codigos', 'mcp_tokens');
