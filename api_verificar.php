<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
date_default_timezone_set('UTC');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization');

function superdolar_api_response(
    int $httpCode,
    bool $success,
    string $status,
    string $message,
    array $extra = []
): void {
    http_response_code($httpCode);
    echo json_encode(
        array_merge([
            'success' => $success,
            'authorized' => $success,
            'status' => $status,
            'message' => $message,
        ], $extra),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    superdolar_api_response(405, false, 'METHOD_NOT_ALLOWED', 'SuperDolar solo acepta solicitudes POST.');
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/json')) {
    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody === false ? '' : $rawBody, true);
    if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'SuperDolar recibió un JSON no válido.');
    }
} else {
    $input = $_POST;
}

$action = $input['action'] ?? null;
if (!is_string($action) || !in_array($action, ['send_code', 'verify_code'], true)) {
    superdolar_api_response(
        400,
        false,
        'INVALID_ACTION',
        'Acción no válida. Usa exactamente send_code o verify_code.',
        ['required_fields' => ['action']]
    );
}

$emailInput = $input['email'] ?? null;
if (!is_string($emailInput) || trim($emailInput) === '') {
    superdolar_api_response(
        400,
        false,
        'MISSING_PARAMETER',
        'Falta el parámetro obligatorio email.',
        ['required_fields' => ['email']]
    );
}
$email = strtolower(trim($emailInput));
if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    superdolar_api_response(400, false, 'INVALID_REQUEST', 'El correo electrónico no es válido.');
}

foreach (['telefono', 'nombre', 'apellido', 'device_id'] as $optionalField) {
    if (array_key_exists($optionalField, $input) && !is_string($input[$optionalField])) {
        superdolar_api_response(
            400,
            false,
            'INVALID_REQUEST',
            'El parámetro ' . $optionalField . ' debe ser texto.'
        );
    }
}

$codeInput = $input['code'] ?? $input['codigo'] ?? null;
if ($action === 'verify_code' && (!is_string($codeInput) || $codeInput === '')) {
    superdolar_api_response(
        400,
        false,
        'MISSING_PARAMETER',
        'Falta el parámetro obligatorio code.',
        ['required_fields' => ['email', 'code']]
    );
}
$code = is_string($codeInput) ? trim($codeInput) : '';
if ($action === 'verify_code' && preg_match('/^[0-9]{6}$/', $code) !== 1) {
    superdolar_api_response(400, false, 'INVALID_CODE', 'El código debe contener exactamente 6 dígitos.');
}

$GLOBALS['superdolar_api_request'] = true;
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';

try {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS verification_codes (
            id SERIAL PRIMARY KEY,
            email VARCHAR(255) NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
            expires_at TIMESTAMPTZ NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            used_at TIMESTAMPTZ,
            created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
} catch (Throwable $exception) {
    error_log('SuperDolar: no se pudo preparar verification_codes: ' . $exception->getMessage());
    superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo preparar la tabla de códigos de verificación.');
}

if ($action === 'send_code') {
    $resendConfig = superdolar_resend_config();
    if ($resendConfig['api_key'] === '') {
        superdolar_api_response(500, false, 'EMAIL_CONFIG_ERROR', 'Falta la variable de entorno RESEND_API_KEY.');
    }
    if ($resendConfig['from_email'] === '') {
        superdolar_api_response(500, false, 'EMAIL_CONFIG_ERROR', 'Falta la variable de entorno RESEND_FROM_EMAIL.');
    }

    $sixDigitCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expiresAt = gmdate('Y-m-d H:i:sP', time() + 600);

    try {
        $pdo->beginTransaction();
        $invalidate = $pdo->prepare(
            'UPDATE verification_codes
             SET used_at = COALESCE(used_at, CURRENT_TIMESTAMP)
             WHERE LOWER(email) = :email AND used_at IS NULL'
        );
        $invalidate->execute([':email' => $email]);

        $insert = $pdo->prepare(
            'INSERT INTO verification_codes (email, code_hash, expires_at)
             VALUES (:email, :code_hash, CAST(:expires_at AS TIMESTAMPTZ))'
        );
        $insert->execute([
            ':email' => $email,
            ':code_hash' => hash('sha256', $sixDigitCode),
            ':expires_at' => $expiresAt,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SuperDolar: error al guardar código: ' . $exception->getMessage());
        superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo generar el código de verificación.');
    }

    try {
        superdolar_send_verification_email($email, $sixDigitCode);
    } catch (Throwable $exception) {
        error_log('SuperDolar Resend: ' . $exception->getMessage());
        superdolar_api_response(
            502,
            false,
            'EMAIL_PROVIDER_ERROR',
            $exception->getMessage()
        );
    }

    superdolar_api_response(
        200,
        true,
        'CODE_SENT',
        'Código de verificación enviado a tu correo.',
        ['expires_in_seconds' => 600]
    );
}

if ($action === 'verify_code') {
    try {
        $pdo->beginTransaction();
        $statement = $pdo->prepare(
            'SELECT id, code_hash, expires_at, attempts
             FROM verification_codes
             WHERE LOWER(email) = :email
               AND used_at IS NULL
               AND expires_at > CURRENT_TIMESTAMP
             ORDER BY created_at DESC
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([':email' => $email]);
        $record = $statement->fetch();

        if (!$record) {
            $pdo->commit();
            superdolar_api_response(400, false, 'CODE_EXPIRED', 'El código expiró o ya fue utilizado.');
        }

        $attempts = (int) $record['attempts'];
        if ($attempts >= 5) {
            $disable = $pdo->prepare(
                'UPDATE verification_codes SET used_at = CURRENT_TIMESTAMP WHERE id = :id'
            );
            $disable->execute([':id' => (int) $record['id']]);
            $pdo->commit();
            superdolar_api_response(429, false, 'TOO_MANY_ATTEMPTS', 'Demasiados intentos. Solicita un código nuevo.');
        }

        if (!hash_equals((string) $record['code_hash'], hash('sha256', $code))) {
            $increment = $pdo->prepare(
                'UPDATE verification_codes SET attempts = attempts + 1 WHERE id = :id'
            );
            $increment->execute([':id' => (int) $record['id']]);
            $pdo->commit();
            superdolar_api_response(400, false, 'INVALID_CODE', 'El código ingresado no es válido.');
        }

        $consume = $pdo->prepare(
            'UPDATE verification_codes SET used_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $consume->execute([':id' => (int) $record['id']]);
        $pdo->commit();
        superdolar_api_response(200, true, 'VERIFIED', 'Correo verificado correctamente.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SuperDolar: error al validar código: ' . $exception->getMessage());
        superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo validar el código.');
    }
}

superdolar_api_response(400, false, 'INVALID_REQUEST', 'Acción no válida. Usa send_code o verify_code.');
