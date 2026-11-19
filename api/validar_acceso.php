<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

function superdolar_api_response(int $httpCode, string $status, string $message, ?array $data = null): void
{
    http_response_code($httpCode);
    echo json_encode([
        'status' => $status,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    superdolar_api_response(405, 'error', 'SuperDolar solo acepta solicitudes POST.');
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (strpos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody === false ? '' : $rawBody, true);
    if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
        superdolar_api_response(400, 'error', 'SuperDolar recibió un JSON no válido.');
    }
} else {
    $input = $_POST;
}

$email = $input['email'] ?? null;
$telefono = $input['telefono'] ?? null;
$deviceId = $input['device_id'] ?? null;
if (!is_string($email) || !is_string($telefono) || !is_string($deviceId)) {
    superdolar_api_response(400, 'error', 'SuperDolar requiere email, teléfono y device_id.');
}

$email = trim($email);
$telefono = trim($telefono);
$deviceId = trim($deviceId);
if ($email === '' || $telefono === '' || $deviceId === ''
    || strlen($email) > 255 || strlen($telefono) > 255 || strlen($deviceId) > 255
    || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    superdolar_api_response(400, 'error', 'SuperDolar recibió datos de acceso no válidos.');
}

$GLOBALS['superdolar_api_request'] = true;
require_once __DIR__ . '/../conexion.php';

$ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 255);
try {
    $pdo->beginTransaction();
    $lookup = $pdo->prepare('SELECT id, nombre, apellido, email, telefono, device_id, estado, expiracion,
        CASE WHEN expiracion > NOW() THEN 1 ELSE 0 END AS vigente
        FROM dashers WHERE email = :email LIMIT 1 FOR UPDATE');
    $lookup->execute([':email' => $email]);
    $dasher = $lookup->fetch();
    $result = 'NO_EXISTE';

    if (!$dasher) {
        $dasherId = null;
        $result = 'NO_EXISTE';
    } else {
        $dasherId = (int) $dasher['id'];
        if ($dasher['estado'] !== 'ACTIVE') {
            $result = 'SUSPENDIDO';
        } elseif ((int) $dasher['vigente'] !== 1) {
            $result = 'EXPIRADO';
        } elseif (trim((string) ($dasher['device_id'] ?? '')) === '') {
            $link = $pdo->prepare('UPDATE dashers SET device_id = :device_id WHERE id = :id');
            $link->execute([':device_id' => $deviceId, ':id' => $dasherId]);
            $result = 'OK';
        } elseif (!hash_equals((string) $dasher['device_id'], $deviceId)) {
            $result = 'DISPOSITIVO_NO_AUTORIZADO';
        } else {
            $result = 'OK';
        }
    }

    $log = $pdo->prepare('INSERT INTO logs_acceso
        (dasher_id, email_intento, telefono_intento, device_id, resultado, ip)
        VALUES (:dasher_id, :email, :telefono, :device_id, :resultado, :ip)');
    $log->execute([
        ':dasher_id' => $dasherId,
        ':email' => $email,
        ':telefono' => $telefono,
        ':device_id' => $deviceId,
        ':resultado' => $result,
        ':ip' => $ip,
    ]);
    $pdo->commit();

    if ($result !== 'OK') {
        $messages = [
            'NO_EXISTE' => 'El usuario no existe en SuperDolar.',
            'SUSPENDIDO' => 'La cuenta de SuperDolar está suspendida.',
            'EXPIRADO' => 'La licencia de SuperDolar ha expirado.',
            'DISPOSITIVO_NO_AUTORIZADO' => 'Este dispositivo no está autorizado en SuperDolar.',
        ];
        superdolar_api_response(403, 'error', $messages[$result], ['reason' => $result]);
    }

    superdolar_api_response(200, 'success', 'Acceso autorizado por SuperDolar.', [
        'dasher' => [
            'id' => $dasherId,
            'nombre' => $dasher['nombre'],
            'apellido' => $dasher['apellido'],
            'email' => $dasher['email'],
            'estado' => 'ACTIVE',
            'expiracion' => $dasher['expiracion'],
        ],
        'reason' => 'OK',
    ]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('SuperDolar: fallo al validar acceso: ' . $exception->getMessage());
    superdolar_api_response(500, 'error', 'SuperDolar no pudo procesar la solicitud.');
}
