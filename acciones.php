<?php
declare(strict_types=1);

require_once __DIR__ . '/admin_helpers.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('SuperDolar rechazó la solicitud por seguridad.');
}

$action = $_POST['action'] ?? '';
$dasherId = filter_var($_POST['dasher_id'] ?? null, FILTER_VALIDATE_INT);
require_once __DIR__ . '/conexion.php';

try {
    if ($action === 'create') {
        $fields = ['nombre', 'apellido', 'email', 'telefono', 'device_id'];
        foreach ($fields as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                header('Location: index.php?notice=error');
                exit;
            }
        }
        $nombre = trim($_POST['nombre'] ?? '');
        $apellido = trim($_POST['apellido'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $telefono = trim($_POST['telefono'] ?? '');
        $deviceId = trim($_POST['device_id'] ?? '');
        $days = filter_var($_POST['dias'] ?? 30, FILTER_VALIDATE_INT);
        if ($nombre === '' || $apellido === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $telefono === '' || strlen($nombre) > 255 || strlen($apellido) > 255
            || strlen($email) > 255 || strlen($telefono) > 255 || strlen($deviceId) > 255
            || $days === false || $days < 1 || $days > 3650) {
            header('Location: index.php?notice=error');
            exit;
        }
        $insert = $pdo->prepare("INSERT INTO dashers (nombre, apellido, email, telefono, device_id, estado, expiracion)
            VALUES (:nombre, :apellido, :email, :telefono, :device_id, 'ACTIVE', NOW() + make_interval(days => CAST(:days AS integer)))");
        $insert->execute([
            ':nombre' => $nombre,
            ':apellido' => $apellido,
            ':email' => $email,
            ':telefono' => $telefono,
            ':device_id' => $deviceId,
            ':days' => $days,
        ]);
        header('Location: index.php?notice=created');
        exit;
    }

    if ($action === 'delete_log') {
        $logId = filter_var($_POST['log_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$logId || $logId < 1) {
            http_response_code(400);
            exit('SuperDolar recibió un registro de acceso no válido.');
        }

        $statement = $pdo->prepare('DELETE FROM logs_acceso WHERE id = :id');
        $statement->execute([':id' => $logId]);
        if ($statement->rowCount() === 0) {
            http_response_code(404);
            exit('SuperDolar no encontró ese registro de acceso.');
        }

        header('Location: index.php?notice=log_deleted');
        exit;
    }

    if (!$dasherId || !in_array($action, ['renew', 'activate', 'suspend', 'reset_device', 'delete'], true)) {
        http_response_code(400);
        exit('SuperDolar recibió una acción o un Dasher no válido.');
    }

    if ($action === 'renew') {
        $days = filter_var($_POST['days'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($days, [3, 7, 30], true)) {
            http_response_code(400);
            exit('SuperDolar recibió un período de renovación no válido.');
        }
        $statement = $pdo->prepare("UPDATE dashers SET expiracion = GREATEST(expiracion, NOW())
            + make_interval(days => CAST(:days AS integer)), estado = 'ACTIVE' WHERE id = :id");
        $statement->execute([':days' => $days, ':id' => $dasherId]);
    } elseif ($action === 'activate') {
        $statement = $pdo->prepare("UPDATE dashers SET estado = 'ACTIVE' WHERE id = :id");
        $statement->execute([':id' => $dasherId]);
    } elseif ($action === 'suspend') {
        $statement = $pdo->prepare("UPDATE dashers SET estado = 'SUSPENDED' WHERE id = :id");
        $statement->execute([':id' => $dasherId]);
    } elseif ($action === 'reset_device') {
        $statement = $pdo->prepare("UPDATE dashers SET device_id = '' WHERE id = :id");
        $statement->execute([':id' => $dasherId]);
    } else {
        $statement = $pdo->prepare('DELETE FROM dashers WHERE id = :id');
        $statement->execute([':id' => $dasherId]);
        header('Location: index.php?notice=deleted');
        exit;
    }

    if ($statement->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT 1 FROM dashers WHERE id = :id');
        $exists->execute([':id' => $dasherId]);
        if (!$exists->fetchColumn()) {
            http_response_code(404);
            exit('SuperDolar no encontró ese Dasher.');
        }
    }
    header('Location: index.php?notice=updated');
    exit;
} catch (PDOException $exception) {
    error_log('SuperDolar: error en acciones administrativas: ' . $exception->getMessage());
    $notice = $action === 'create' && $exception->getCode() === '23505' ? 'duplicate' : 'error';
    header('Location: index.php?notice=' . $notice);
    exit;
}
