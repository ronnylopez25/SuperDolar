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
    $response = array_merge($extra, [
        'success' => $success,
        'authorized' => false,
        'status' => $success ? 'success' : 'error',
        'message' => $message,
    ]);
    $response['authorized'] = array_key_exists('authorized', $extra)
        ? (bool) $extra['authorized']
        : $success;
    if (!$success) {
        $response['error_code'] = $status;
    } else {
        unset($response['error_code']);
    }

    $json = json_encode(
        $response,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    echo $json !== false
        ? $json
        : '{"success":false,"status":"error","authorized":false,"message":"No se pudo generar la respuesta."}';
    exit;
}

function superdolar_api_authorized_response(int $daysRemaining): void
{
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'authorized' => true,
        'dias_restantes' => $daysRemaining,
        'message' => 'Licencia activada',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_exception_handler(static function (Throwable $exception): void {
    error_log('SuperDolar API: error no controlado: ' . $exception->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo '{"success":false,"status":"error","authorized":false,"message":"SuperDolar no pudo procesar la solicitud."}';
});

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
if (!is_string($action) || !in_array($action, ['send_code', 'verify_code', 'sync_license'], true)) {
    superdolar_api_response(
        400,
        false,
        'INVALID_ACTION',
        'Acción no válida. Usa send_code, verify_code o sync_license.',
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

$telefono = trim((string) ($input['telefono'] ?? ''));
$nombre = trim((string) ($input['nombre'] ?? ''));
$apellido = trim((string) ($input['apellido'] ?? ''));
$deviceId = trim((string) ($input['device_id'] ?? ''));
$registrationFields = ['nombre', 'apellido', 'telefono', 'device_id'];
$registrationProvided = count(array_intersect($registrationFields, array_keys($input))) > 0;
if ($action === 'send_code' && $registrationProvided) {
    $missing = [];
    foreach ($registrationFields as $requiredField) {
        if (!isset($input[$requiredField]) || !is_string($input[$requiredField])
            || trim($input[$requiredField]) === '') {
            $missing[] = $requiredField;
        }
    }
    if ($missing) {
        superdolar_api_response(
            400,
            false,
            'MISSING_PARAMETER',
            'El registro requiere nombre, apellido, telefono y device_id.',
            ['required_fields' => array_merge(['email'], $missing)]
        );
    }
    if (strlen($nombre) > 255 || strlen($apellido) > 255) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'Nombre y apellido no pueden superar 255 caracteres.');
    }
    if (strlen($telefono) > 16 || preg_match('/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/', $telefono) !== 1) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'El teléfono no tiene un formato válido.');
    }
    if (strlen($deviceId) > 255) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'device_id no puede superar 255 caracteres.');
    }
}
if ($action === 'sync_license') {
    $missing = [];
    foreach (['telefono', 'device_id'] as $requiredField) {
        if (!isset($input[$requiredField]) || !is_string($input[$requiredField])
            || trim($input[$requiredField]) === '') {
            $missing[] = $requiredField;
        }
    }
    if ($missing) {
        superdolar_api_response(
            400,
            false,
            'MISSING_PARAMETER',
            'sync_license requiere email, telefono y device_id.',
            ['required_fields' => array_merge(['email'], $missing)]
        );
    }
    if (strlen($telefono) > 16 || preg_match('/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/', $telefono) !== 1) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'El teléfono no tiene un formato válido.');
    }
    if (strlen($deviceId) > 255) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'device_id no puede superar 255 caracteres.');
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
if ($action === 'verify_code') {
    if (!isset($input['device_id']) || !is_string($input['device_id']) || trim($input['device_id']) === '') {
        superdolar_api_response(
            400,
            false,
            'MISSING_PARAMETER',
            'verify_code requiere email, code y device_id.',
            ['required_fields' => ['email', 'code', 'device_id']]
        );
    }
    if (strlen($deviceId) > 255) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'device_id no puede superar 255 caracteres.');
    }
}

$GLOBALS['superdolar_api_request'] = true;
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';

try {
    $pdo->exec(
        'ALTER TABLE dashers
         ADD COLUMN IF NOT EXISTS email_verified BOOLEAN NOT NULL DEFAULT TRUE'
    );
} catch (Throwable $exception) {
    error_log('SuperDolar: no se pudo preparar la verificación de correo: ' . $exception->getMessage());
    superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo preparar la tabla de licencias.');
}

if ($action !== 'sync_license') {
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
}

if ($action === 'sync_license') {
    $dasherId = null;
    $licenseResult = 'NO_EXISTE';

    try {
        $pdo->beginTransaction();
        $lookup = $pdo->prepare(
            'SELECT id, telefono, device_id, estado, expiracion,
                    CASE WHEN email_verified THEN 1 ELSE 0 END AS email_verified,
                    CASE WHEN expiracion > CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS vigente,
                    CASE WHEN expiracion > CURRENT_TIMESTAMP
                        THEN CEIL(EXTRACT(EPOCH FROM (expiracion - CURRENT_TIMESTAMP)) / 86400)
                        ELSE 0
                    END AS dias_restantes
             FROM dashers WHERE LOWER(email) = :email LIMIT 1 FOR UPDATE'
        );
        $lookup->execute([':email' => $email]);
        $dasher = $lookup->fetch();

        if ($dasher) {
            $dasherId = (int) $dasher['id'];
            if (!hash_equals((string) $dasher['telefono'], $telefono)) {
                $licenseResult = 'CREDENCIALES_NO_COINCIDEN';
            } elseif ((int) $dasher['email_verified'] !== 1) {
                $licenseResult = 'EMAIL_NO_VERIFICADO';
            } elseif ($dasher['estado'] !== 'ACTIVE') {
                $licenseResult = 'SUSPENDIDO';
            } elseif ((int) $dasher['vigente'] !== 1) {
                $licenseResult = 'EXPIRADO';
            } elseif (trim((string) $dasher['device_id']) === '') {
                $bindDevice = $pdo->prepare('UPDATE dashers SET device_id = :device_id WHERE id = :id');
                $bindDevice->execute([':device_id' => $deviceId, ':id' => $dasherId]);
                $licenseResult = 'OK';
            } elseif (!hash_equals((string) $dasher['device_id'], $deviceId)) {
                $licenseResult = 'DISPOSITIVO_NO_AUTORIZADO';
            } else {
                $licenseResult = 'OK';
            }
        }

        $log = $pdo->prepare(
            'INSERT INTO logs_acceso
                (dasher_id, email_intento, telefono_intento, device_id, resultado, ip)
             VALUES (:dasher_id, :email, :telefono, :device_id, :resultado, :ip)'
        );
        $log->execute([
            ':dasher_id' => $dasherId,
            ':email' => $email,
            ':telefono' => $telefono,
            ':device_id' => $deviceId,
            ':resultado' => $licenseResult,
            ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255),
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SuperDolar: error al sincronizar licencia: ' . $exception->getMessage());
        superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo sincronizar la licencia.');
    }

    if ($licenseResult !== 'OK') {
        $message = [
            'NO_EXISTE' => 'No existe una licencia para ese correo.',
            'CREDENCIALES_NO_COINCIDEN' => 'El correo y el teléfono no coinciden con la licencia.',
            'EMAIL_NO_VERIFICADO' => 'Verifica el correo electrónico antes de activar la licencia.',
            'SUSPENDIDO' => 'La licencia está suspendida.',
            'EXPIRADO' => 'La licencia ha expirado.',
            'DISPOSITIVO_NO_AUTORIZADO' => 'Este dispositivo no está autorizado para la licencia.',
        ][$licenseResult];
        superdolar_api_response(
            200,
            false,
            $licenseResult,
            $message,
            ['action' => 'sync_license']
        );
    }

    superdolar_api_authorized_response((int) $dasher['dias_restantes']);
}

if ($action === 'send_code') {
    $emailApiConfig = superdolar_email_api_config();
    if ($emailApiConfig['api_key'] === '') {
        superdolar_api_response(500, false, 'EMAIL_CONFIG_ERROR', 'Falta la variable de entorno BREVO_API_KEY.');
    }
    if (strpbrk($emailApiConfig['api_key'], "\r\n") !== false
        || strpbrk($emailApiConfig['sender_name'], "\r\n") !== false) {
        superdolar_api_response(500, false, 'EMAIL_CONFIG_ERROR', 'La configuración del remitente no es válida.');
    }
    if (!filter_var($emailApiConfig['sender_email'], FILTER_VALIDATE_EMAIL)) {
        superdolar_api_response(
            500,
            false,
            'EMAIL_CONFIG_ERROR',
            'Configura BREVO_SENDER_EMAIL con un remitente verificado.'
        );
    }
    if (!function_exists('curl_init')) {
        superdolar_api_response(500, false, 'EMAIL_CONFIG_ERROR', 'La extensión PHP cURL no está instalada.');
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

        if ($registrationProvided) {
            $lookup = $pdo->prepare(
                'SELECT id FROM dashers WHERE LOWER(email) = :email LIMIT 1 FOR UPDATE'
            );
            $lookup->execute([':email' => $email]);
            $registeredDasherId = $lookup->fetchColumn();

            if ($registeredDasherId !== false) {
                $register = $pdo->prepare(
                    "UPDATE dashers
                     SET nombre = :nombre, apellido = :apellido, email = :email,
                         telefono = :telefono, device_id = :device_id, estado = 'ACTIVE',
                         expiracion = CURRENT_TIMESTAMP + INTERVAL '3 days',
                         email_verified = FALSE
                     WHERE id = :id"
                );
                $register->execute([
                    ':nombre' => $nombre,
                    ':apellido' => $apellido,
                    ':email' => $email,
                    ':telefono' => $telefono,
                    ':device_id' => $deviceId,
                    ':id' => (int) $registeredDasherId,
                ]);
            } else {
                $register = $pdo->prepare(
                    "INSERT INTO dashers
                        (nombre, apellido, email, telefono, device_id, estado, expiracion, email_verified)
                     VALUES (:nombre, :apellido, :email, :telefono, :device_id, 'ACTIVE',
                             CURRENT_TIMESTAMP + INTERVAL '3 days', FALSE)
                     ON CONFLICT (email) DO UPDATE
                     SET nombre = EXCLUDED.nombre, apellido = EXCLUDED.apellido,
                         telefono = EXCLUDED.telefono, device_id = EXCLUDED.device_id,
                         estado = 'ACTIVE', expiracion = CURRENT_TIMESTAMP + INTERVAL '3 days',
                         email_verified = FALSE
                     RETURNING id"
                );
                $register->execute([
                    ':nombre' => $nombre,
                    ':apellido' => $apellido,
                    ':email' => $email,
                    ':telefono' => $telefono,
                    ':device_id' => $deviceId,
                ]);
                $registeredDasherId = $register->fetchColumn();
            }

            $log = $pdo->prepare(
                "INSERT INTO logs_acceso
                    (dasher_id, email_intento, telefono_intento, device_id, resultado, ip)
                 VALUES (:dasher_id, :email, :telefono, :device_id, 'PENDING_VERIFICATION', :ip)"
            );
            $log->execute([
                ':dasher_id' => (int) $registeredDasherId,
                ':email' => $email,
                ':telefono' => $telefono,
                ':device_id' => $deviceId,
                ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255),
            ]);
        }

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
        error_log('SuperDolar SMTP: ' . $exception->getMessage());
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
        ['authorized' => false, 'expires_in_seconds' => 600]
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
        $accountLookup = $pdo->prepare(
            'SELECT id, telefono
             FROM dashers WHERE LOWER(email) = :email LIMIT 1 FOR UPDATE'
        );
        $accountLookup->execute([':email' => $email]);
        $account = $accountLookup->fetch();
        if (!$account) {
            $pdo->commit();
            superdolar_api_response(404, false, 'NO_EXISTE', 'No existe una licencia para ese correo.');
        }
        $consume->execute([':id' => (int) $record['id']]);
        $activateLicense = $pdo->prepare(
            "UPDATE dashers
             SET device_id = :device_id, estado = 'ACTIVE',
                 expiracion = CURRENT_TIMESTAMP + INTERVAL '3 days',
                 email_verified = TRUE
             WHERE id = :id"
        );
        $activateLicense->execute([
            ':device_id' => $deviceId,
            ':id' => (int) $account['id'],
        ]);
        $log = $pdo->prepare(
            "INSERT INTO logs_acceso
                (dasher_id, email_intento, telefono_intento, device_id, resultado, ip)
             VALUES (:dasher_id, :email, :telefono, :device_id, 'OK', :ip)"
        );
        $log->execute([
            ':dasher_id' => (int) $account['id'],
            ':email' => $email,
            ':telefono' => (string) $account['telefono'],
            ':device_id' => $deviceId,
            ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255),
        ]);
        $pdo->commit();
        superdolar_api_authorized_response(3);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SuperDolar: error al validar código: ' . $exception->getMessage());
        superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo validar el código.');
    }
}

superdolar_api_response(400, false, 'INVALID_ACTION', 'Acción no válida.');
