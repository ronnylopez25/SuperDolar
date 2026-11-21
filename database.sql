-- Esquema PostgreSQL para SuperDolar (Supabase).
CREATE TABLE IF NOT EXISTS dashers (
    id SERIAL PRIMARY KEY,
    nombre VARCHAR(255) NOT NULL,
    apellido VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    telefono VARCHAR(16) NOT NULL
        CHECK (telefono ~ '^\+1[2-9][0-9]{2}[2-9][0-9]{6}$'),
    device_id VARCHAR(255) NOT NULL DEFAULT '',
    estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVE'
        CHECK (estado IN ('ACTIVE', 'SUSPENDED')),
    expiracion TIMESTAMP NOT NULL
);

COMMENT ON COLUMN dashers.expiracion IS 'La prueba automática del registro inicial dura exactamente 72 horas.';

CREATE TABLE IF NOT EXISTS logs_acceso (
    id SERIAL PRIMARY KEY,
    dasher_id INTEGER REFERENCES dashers(id) ON DELETE SET NULL,
    email_intento VARCHAR(255) NOT NULL,
    telefono_intento VARCHAR(255) NOT NULL,
    device_id VARCHAR(255) NOT NULL,
    resultado VARCHAR(50) NOT NULL,
    ip VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_logs_acceso_created_at ON logs_acceso (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_logs_acceso_dasher_id ON logs_acceso (dasher_id);
