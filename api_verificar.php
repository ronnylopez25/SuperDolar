<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

function superdolar_api_response(
    int $httpCode,
    bool $authorized,
    string $status,
    string $message,
    ?string $expiresAt = null,
    array $extra = []
): void {
    http_response_code($httpCode);
    $response = [
        'authorized' => $authorized,
        'status' => $status,
        'message' => $message,
    ];
    if ($expiresAt !== null) {
        $response['expires_at'] = $expiresAt;
    }
    echo json_encode(array_merge($response, $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
if (strpos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody === false ? '' : $rawBody, true);
    if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
        superdolar_api_response(400, false, 'INVALID_REQUEST', 'SuperDolar recibió un JSON no válido.');
    }
} else {
    $input = $_POST;
}

$email = $input['email'] ?? null;
$telefono = $input['telefono'] ?? null;
$nombre = $input['nombre'] ?? null;
$apellido = $input['apellido'] ?? null;
$deviceId = $input['device_id'] ?? null;
if (!is_string($email) || !is_string($telefono) || !is_string($nombre)
    || !is_string($apellido) || !is_string($deviceId)) {
    superdolar_api_response(
        400,
        false,
        'INVALID_REQUEST',
        'SuperDolar requiere email, teléfono, nombre, apellido y device_id.'
    );
}

$email = strtolower(trim($email));
$telefono = trim($telefono);
$nombre = trim($nombre);
$apellido = trim($apellido);
$deviceId = trim($deviceId);

// E.164 para números NANP: +1 seguido de un código de área y número válidos.
$validUsPhone = preg_match('/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/', $telefono) === 1;
if ($email === '' || $nombre === '' || $apellido === '' || $deviceId === ''
    || strlen($email) > 255 || strlen($telefono) > 16
    || strlen($nombre) > 255 || strlen($apellido) > 255 || strlen($deviceId) > 255
    || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$validUsPhone) {
    superdolar_api_response(400, false, 'INVALID_REQUEST', 'SuperDolar recibió datos de acceso no válidos.');
}

$GLOBALS['superdolar_api_request'] = true;
require_once __DIR__ . '/conexion.php';

$ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255);
$dasherId = null;
$result = 'NO_EXISTE';

try {
    $pdo->beginTransaction();

    $lookup = $pdo->prepare(
        'SELECT id, nombre, apellido, email, telefono, device_id, estado, expiracion,
                CASE WHEN expiracion > NOW() THEN 1 ELSE 0 END AS vigente
         FROM dashers WHERE LOWER(email) = :email LIMIT 1 FOR UPDATE'
    );
    $lookup->execute([':email' => $email]);
    $dasher = $lookup->fetch();
    $newAccount = false;

    if (!$dasher) {
        $insert = $pdo->prepare(
            "INSERT INTO dashers
                (nombre, apellido, email, telefono, device_id, estado, expiracion)
             VALUES
                (:nombre, :apellido, :email, :telefono, :device_id, 'ACTIVE', NOW() + INTERVAL '72 hours')
             ON CONFLICT (email) DO NOTHING
             RETURNING id, nombre, apellido, email, telefono, device_id, estado, expiracion"
        );
        $insert->execute([
            ':nombre' => $nombre,
            ':apellido' => $apellido,
            ':email' => $email,
            ':telefono' => $telefono,
            ':device_id' => $deviceId,
        ]);
        $dasher = $insert->fetch();

        if ($dasher) {
            $newAccount = true;
        } else {
            // Otra solicitud pudo crear el mismo email mientras se hacía la consulta.
            $lookup->execute([':email' => $email]);
            $dasher = $lookup->fetch();
        }
    }

    if (!$dasher) {
        throw new RuntimeException('No se pudo obtener la cuenta después de insertar.');
    }

    $dasherId = (int) $dasher['id'];
    if ($newAccount) {
        $result = 'OK_NUEVA_CUENTA';
    } elseif (!hash_equals((string) $dasher['telefono'], $telefono)
        || !hash_equals((string) $dasher['nombre'], $nombre)
        || !hash_equals((string) $dasher['apellido'], $apellido)) {
        $result = 'CREDENCIALES_NO_COINCIDEN';
    } elseif ($dasher['estado'] !== 'ACTIVE') {
        $result = 'SUSPENDIDO';
    } elseif ((int) $dasher['vigente'] !== 1) {
        $result = 'EXPIRADO';
    } elseif (trim((string) $dasher['device_id']) === '') {
        $link = $pdo->prepare('UPDATE dashers SET device_id = :device_id WHERE id = :id');
        $link->execute([':device_id' => $deviceId, ':id' => $dasherId]);
        $dasher['device_id'] = $deviceId;
        $result = 'OK';
    } elseif (!hash_equals((string) $dasher['device_id'], $deviceId)) {
        $result = 'DISPOSITIVO_NO_AUTORIZADO';
    } else {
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
        ':telefono' => $telefono,
        ':device_id' => $deviceId,
        ':resultado' => $result,
        ':ip' => $ip,
    ]);
    $pdo->commit();

    if ($result === 'EXPIRADO') {
        superdolar_api_response(403, false, 'EXPIRED', 'Tu periodo de prueba ha finalizado.', (string) $dasher['expiracion']);
    }
    if ($result === 'SUSPENDIDO') {
        superdolar_api_response(403, false, 'SUSPENDED', 'La cuenta de SuperDolar está suspendida.', (string) $dasher['expiracion']);
    }
    if ($result !== 'OK' && $result !== 'OK_NUEVA_CUENTA') {
        superdolar_api_response(403, false, 'UNAUTHORIZED', 'Los datos de acceso no coinciden con la cuenta.');
    }

    superdolar_api_response(
        200,
        true,
        'ACTIVE',
        $result === 'OK_NUEVA_CUENTA' ? '¡Cuenta activada con éxito!' : 'Acceso autorizado por SuperDolar.',
        (string) $dasher['expiracion']
    );
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SuperDolar: fallo al validar acceso: ' . $exception->getMessage());
    superdolar_api_response(500, false, 'ERROR', 'SuperDolar no pudo procesar la solicitud.');
}
