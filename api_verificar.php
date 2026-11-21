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
        'authorized' => $success,
        'status' => $success ? 'success' : 'error',
        'message' => $message,
    ]);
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

function superdolar_api_authorized_response(): void
{
    http_response_code(200);
    echo '{"status":"success","authorized":true,"dias_restantes":3,"message":"Prueba gratuita de 3 días activada"}';
    exit;
}

function superdolar_api_expired_response(): void
{
    http_response_code(200);
    echo '{"status":"expired","authorized":false,"dias_restantes":0,"message":"Tu prueba de 3 días ha finalizado"}';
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
$supportedActions = ['send_code', 'register', 'sync_license'];
if (!is_string($action) || !in_array($action, $supportedActions, true)) {
    superdolar_api_response(
        400,
        false,
        'INVALID_ACTION',
        'Acción no válida. Usa send_code, register o sync_license.',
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

foreach (['telefono', 'nombre', 'apellido', 'device_id'] as $field) {
    if (array_key_exists($field, $input) && !is_string($input[$field])) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'El parámetro ' . $field . ' debe ser texto.');
    }
}

$telefono = trim((string) ($input['telefono'] ?? ''));
$nombre = trim((string) ($input['nombre'] ?? ''));
$apellido = trim((string) ($input['apellido'] ?? ''));
$deviceId = trim((string) ($input['device_id'] ?? ''));

if ($deviceId === '') {
    superdolar_api_response(
        400,
        false,
        'MISSING_PARAMETER',
        'Falta el parámetro obligatorio device_id.',
        ['required_fields' => ['email', 'device_id']]
    );
}
if (strlen($deviceId) > 255) {
    superdolar_api_response(400, false, 'INVALID_REQUEST', 'device_id no puede superar 255 caracteres.');
}

if ($telefono !== ''
    && (strlen($telefono) > 16 || preg_match('/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/', $telefono) !== 1)) {
    superdolar_api_response(400, false, 'INVALID_REQUEST', 'El teléfono no tiene un formato válido.');
}
if (strlen($nombre) > 255 || strlen($apellido) > 255) {
    superdolar_api_response(400, false, 'INVALID_REQUEST', 'Nombre y apellido no pueden superar 255 caracteres.');
}

$GLOBALS['superdolar_api_request'] = true;
require_once __DIR__ . '/conexion.php';

$dasherId = null;
$phoneForLog = $telefono;
$result = 'NO_EXISTE';
$expired = false;

try {
    $pdo->beginTransaction();
    $lookup = $pdo->prepare(
        'SELECT id, nombre, apellido, email, telefono, device_id, estado,
                CASE WHEN expiracion > CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS vigente
         FROM dashers
         WHERE LOWER(email) = :email OR device_id = :device_id
         ORDER BY id
         LIMIT 2
         FOR UPDATE'
    );
    $lookup->execute([
        ':email' => $email,
        ':device_id' => $deviceId,
    ]);
    $matches = $lookup->fetchAll();

    if (count($matches) > 1) {
        $pdo->rollBack();
        superdolar_api_response(
            409,
            false,
            'ACCOUNT_CONFLICT',
            'El correo y el dispositivo pertenecen a cuentas distintas.'
        );
    }

    if ($matches) {
        $dasher = $matches[0];
        $dasherId = (int) $dasher['id'];
        $phoneForLog = (string) $dasher['telefono'];

        if ((int) $dasher['vigente'] !== 1) {
            $expired = true;
            $result = 'EXPIRADO';
        } elseif ($dasher['estado'] !== 'ACTIVE') {
            $result = 'SUSPENDIDO';
        } else {
            $update = $pdo->prepare(
                'UPDATE dashers SET email = :email, device_id = :device_id WHERE id = :id'
            );
            $update->execute([
                ':email' => $email,
                ':device_id' => $deviceId,
                ':id' => $dasherId,
            ]);
            $result = 'OK';
        }
    } elseif ($action === 'sync_license') {
        $result = 'NO_EXISTE';
    } else {
        $missing = [];
        foreach (['nombre' => $nombre, 'apellido' => $apellido, 'telefono' => $telefono] as $field => $value) {
            if ($value === '') {
                $missing[] = $field;
            }
        }
        if ($missing) {
            $pdo->rollBack();
            superdolar_api_response(
                400,
                false,
                'MISSING_PARAMETER',
                'El registro requiere nombre, apellido, telefono y device_id.',
                ['required_fields' => array_merge(['email'], $missing, ['device_id'])]
            );
        }

        $insert = $pdo->prepare(
            "INSERT INTO dashers
                (nombre, apellido, email, telefono, device_id, estado, expiracion)
             VALUES (:nombre, :apellido, :email, :telefono, :device_id, 'ACTIVE',
                     CURRENT_TIMESTAMP + INTERVAL '3 days')
             RETURNING id"
        );
        $insert->execute([
            ':nombre' => $nombre,
            ':apellido' => $apellido,
            ':email' => $email,
            ':telefono' => $telefono,
            ':device_id' => $deviceId,
        ]);
        $dasherId = (int) $insert->fetchColumn();
        $phoneForLog = $telefono;
        $result = 'OK';
    }

    $log = $pdo->prepare(
        'INSERT INTO logs_acceso
            (dasher_id, email_intento, telefono_intento, device_id, resultado, ip)
         VALUES (:dasher_id, :email, :telefono, :device_id, :resultado, :ip)'
    );
    $log->execute([
        ':dasher_id' => $dasherId,
        ':email' => $email,
        ':telefono' => $phoneForLog,
        ':device_id' => $deviceId,
        ':resultado' => $result,
        ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255),
    ]);
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SuperDolar: error al registrar o sincronizar licencia: ' . $exception->getMessage());
    superdolar_api_response(500, false, 'DATABASE_ERROR', 'No se pudo activar o sincronizar la licencia.');
}

if ($expired) {
    superdolar_api_expired_response();
}
if ($result !== 'OK') {
    $messages = [
        'NO_EXISTE' => 'No existe una licencia para ese correo o dispositivo.',
        'SUSPENDIDO' => 'La licencia está suspendida.',
    ];
    superdolar_api_response(
        403,
        false,
        $result,
        $messages[$result] ?? 'La licencia no está autorizada.',
        ['dias_restantes' => 0]
    );
}

superdolar_api_authorized_response();
