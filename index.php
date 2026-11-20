<?php
declare(strict_types=1);

require_once __DIR__ . '/admin_helpers.php';
require_admin();
require_once __DIR__ . '/conexion.php';

$metrics = $pdo->query("SELECT
    COUNT(*) AS total,
    COUNT(*) FILTER (WHERE estado = 'ACTIVE' AND expiracion > NOW()) AS activos,
    COUNT(*) FILTER (WHERE expiracion <= NOW()) AS expirados
    FROM dashers")->fetch();
$accessToday = (int) $pdo->query('SELECT COUNT(*) FROM logs_acceso WHERE created_at >= CURRENT_DATE AND created_at < CURRENT_DATE + INTERVAL \'1 day\'')->fetchColumn();
$dashers = $pdo->query('SELECT id, nombre, apellido, email, telefono, device_id, estado, expiracion
    FROM dashers ORDER BY expiracion DESC, id DESC')->fetchAll();
$logs = $pdo->query('SELECT l.id, l.dasher_id, l.email_intento, l.telefono_intento, l.device_id,
    l.resultado, l.ip, l.created_at, d.nombre, d.apellido
    FROM logs_acceso l LEFT JOIN dashers d ON d.id = l.dasher_id
    ORDER BY l.created_at DESC, l.id DESC LIMIT 20')->fetchAll();
$csrfToken = csrf_token();
$notices = [
    'created' => ['success', 'Dasher registrado correctamente en SuperDolar.'],
    'updated' => ['success', 'La cuenta se actualizó correctamente en SuperDolar.'],
    'deleted' => ['success', 'Dasher eliminado de SuperDolar.'],
    'log_deleted' => ['success', 'Registro de acceso eliminado de SuperDolar.'],
    'duplicate' => ['error', 'No se pudo registrar: el email ya existe o hay datos duplicados.'],
    'error' => ['error', 'SuperDolar no pudo completar la acción. Revisa los datos e inténtalo de nuevo.'],
];
$notice = $notices[(string) ($_GET['notice'] ?? '')] ?? null;
$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="icon" type="image/png" href="logo.png">
  <title>SuperDolar | Panel administrativo</title>
  <style>
    :root{color-scheme:dark;--bg:#0a0a0a;--panel:#121212;--line:#262626;--muted:#9ca3af;--green:#00e676;--green2:#10b981;--red:#fb7185}
    *{box-sizing:border-box}body{margin:0;background:var(--bg);color:#f5f5f5;font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif}
    a{color:inherit;text-decoration:none}.wrap{max-width:1440px;margin:auto;padding:24px}.top{display:flex;justify-content:space-between;align-items:center;gap:16px;border-bottom:1px solid var(--line);padding-bottom:20px;margin-bottom:26px}
    .brand{display:flex;align-items:center;gap:8px;font-size:14px;letter-spacing:.18em;text-transform:uppercase;font-weight:800;color:#fff}.brand img{width:32px;height:32px;object-fit:contain}.brand b{color:var(--green)}h1{font-size:25px;margin:5px 0 0}.muted{color:var(--muted)}
    .grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:24px}.card,.section{background:var(--panel);border:1px solid var(--line);border-radius:14px}.card{padding:18px}.card span{display:block;color:var(--muted);font-size:13px}.card strong{display:block;font-size:30px;margin-top:8px;color:var(--green)}
    .section{margin-bottom:22px;overflow:hidden}.section-head{padding:17px 20px;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:12px}.section h2{font-size:18px;margin:0}.content{padding:20px}
    .form-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px;align-items:end}.field{display:flex;flex-direction:column;gap:6px}.field label{font-size:12px;color:var(--muted)}
    input{width:100%;padding:11px 12px;border:1px solid #343434;border-radius:8px;background:#090909;color:#fff;font:inherit;min-width:0}input:focus{outline:1px solid var(--green)}
    button,.button{border:1px solid #285b42;background:#10251a;color:#c7f9dc;border-radius:8px;padding:9px 11px;font:inherit;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap}button:hover,.button:hover{background:#163b28}.primary{background:var(--green);border-color:var(--green);color:#06140b;padding:11px 15px;font-size:14px}.danger{border-color:#62313b;background:#2c1519;color:#fecdd3}
    .table-wrap{overflow:auto}table{border-collapse:collapse;width:100%;min-width:980px;text-align:left}th,td{border-bottom:1px solid var(--line);padding:12px 14px;vertical-align:top}th{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.08em;background:#0e0e0e}td{font-size:13px}tbody tr:hover{background:#ffffff05}.badge{display:inline-block;border-radius:99px;padding:3px 9px;font-size:11px;font-weight:800}.active,.ok{color:#86efac;background:#052e1a}.inactive,.fail{color:#fda4af;background:#3a1018}.expired{color:var(--red);font-weight:700}.actions{display:flex;flex-wrap:wrap;gap:6px;max-width:350px}.inline{display:inline}.notice{padding:12px 15px;border-radius:9px;margin-bottom:18px}.notice.success{border:1px solid #14532d;background:#052e1a;color:#bbf7d0}.notice.error{border:1px solid #7f1d1d;background:#2a1010;color:#fecaca}.toolbar{display:flex;gap:8px}.search{max-width:320px}.empty{text-align:center;color:var(--muted);padding:24px}
    @media(max-width:850px){.grid{grid-template-columns:repeat(2,minmax(0,1fr))}.form-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.wrap{padding:16px}.top{align-items:flex-start}}
    @media(max-width:520px){.grid{gap:9px}.card{padding:13px}.card strong{font-size:24px}.top{flex-direction:column}.section-head{align-items:flex-start;flex-direction:column}.content{padding:14px}.form-grid{grid-template-columns:1fr}}
  </style>
</head>
<body>
<div class="wrap">
  <header class="top">
    <div><div class="brand"><img src="logo.png" alt=""><span><b>Super</b>Dolar</span></div><h1>Panel administrativo</h1></div>
    <form method="post" action="logout.php">
      <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
      <button type="submit">Cerrar sesión</button>
    </form>
  </header>
  <?php if ($notice !== null): ?><div class="notice <?= escape_html($notice[0]) ?>"><?= escape_html($notice[1]) ?></div><?php endif; ?>
  <section class="grid" aria-label="Métricas de SuperDolar">
    <div class="card"><span>Total de Dashers</span><strong><?= (int) $metrics['total'] ?></strong></div>
    <div class="card"><span>Activos</span><strong><?= (int) $metrics['activos'] ?></strong></div>
    <div class="card"><span>Expirados</span><strong><?= (int) $metrics['expirados'] ?></strong></div>
    <div class="card"><span>Accesos hoy</span><strong><?= $accessToday ?></strong></div>
  </section>
  <section class="section">
    <div class="section-head">
      <h2>Dashers registrados en SuperDolar</h2>
      <form method="get" class="toolbar"><input class="search" name="q" value="<?= escape_html($search) ?>" placeholder="Buscar nombre, email o teléfono"><button type="submit">Buscar</button></form>
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Dasher</th><th>Contacto</th><th>Device ID</th><th>Estado</th><th>Expiración</th><th>Acciones</th></tr></thead>
      <tbody>
      <?php $shown = 0; foreach ($dashers as $dasher):
          $haystack = strtolower(implode(' ', [$dasher['nombre'], $dasher['apellido'], $dasher['email'], $dasher['telefono']]));
          if ($search !== '' && strpos($haystack, strtolower($search)) === false) { continue; }
          $shown++;
          $isActive = $dasher['estado'] === 'ACTIVE' && strtotime((string) $dasher['expiracion']) > time();
          $isSuspended = $dasher['estado'] === 'SUSPENDED';
      ?>
        <tr>
          <td><strong><?= escape_html($dasher['nombre'] . ' ' . $dasher['apellido']) ?></strong><br><span class="muted">#<?= (int) $dasher['id'] ?></span></td>
          <td><?= escape_html($dasher['email']) ?><br><span class="muted"><?= escape_html($dasher['telefono']) ?></span></td>
          <td><?= escape_html($dasher['device_id'] ?? '') ?: '<span class="muted">Sin vincular</span>' ?></td>
          <td><span class="badge <?= $isActive ? 'active' : 'inactive' ?>"><?= $isSuspended ? 'SUSPENDED' : ($isActive ? 'ACTIVE' : 'EXPIRADO') ?></span></td>
          <td><span class="countdown" data-expiration="<?= (int) strtotime((string) $dasher['expiracion']) * 1000 ?>"><?= escape_html((string) $dasher['expiracion']) ?></span></td>
          <td><div class="actions">
            <?php foreach ([3, 7, 30] as $days): ?><form method="post" action="acciones.php" class="inline">
              <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="dasher_id" value="<?= (int) $dasher['id'] ?>"><input type="hidden" name="action" value="renew"><input type="hidden" name="days" value="<?= $days ?>"><button type="submit">+<?= $days ?> días</button>
            </form><?php endforeach; ?>
            <form method="post" action="acciones.php" class="inline">
              <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="dasher_id" value="<?= (int) $dasher['id'] ?>"><input type="hidden" name="action" value="<?= $isSuspended ? 'activate' : 'suspend' ?>"><button type="submit"><?= $isSuspended ? 'Activar' : 'Suspender' ?></button>
            </form>
            <form method="post" action="acciones.php" class="inline">
              <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="dasher_id" value="<?= (int) $dasher['id'] ?>"><input type="hidden" name="action" value="reset_device"><button type="submit">Reset device</button>
            </form>
            <form method="post" action="acciones.php" class="inline" onsubmit="return confirm('¿Eliminar este Dasher de SuperDolar?')">
              <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="dasher_id" value="<?= (int) $dasher['id'] ?>"><input type="hidden" name="action" value="delete"><button class="danger" type="submit">Eliminar</button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($shown === 0): ?><tr><td class="empty" colspan="6">No se encontraron Dashers en SuperDolar.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
  <section class="section">
    <div class="section-head"><h2>Últimos 20 accesos a SuperDolar</h2></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Fecha</th><th>Dasher / email</th><th>Teléfono</th><th>Device ID</th><th>Resultado</th><th>IP</th><th>Acciones</th></tr></thead>
      <tbody>
      <?php foreach ($logs as $log): ?>
        <tr>
          <td><?= escape_html((string) $log['created_at']) ?></td>
          <td><?= escape_html(trim(($log['nombre'] ?? '') . ' ' . ($log['apellido'] ?? ''))) ?><br><span class="muted"><?= escape_html($log['email_intento']) ?></span></td>
          <td><?= escape_html($log['telefono_intento']) ?></td><td><?= escape_html($log['device_id']) ?></td>
          <td><span class="badge <?= $log['resultado'] === 'OK' ? 'ok' : 'fail' ?>"><?= escape_html($log['resultado']) ?></span></td>
          <td><?= escape_html($log['ip']) ?></td>
          <td><form method="post" action="acciones.php" class="inline" onsubmit="return confirm('¿Eliminar este registro de acceso?')">
            <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="log_id" value="<?= (int) $log['id'] ?>"><input type="hidden" name="action" value="delete_log"><button class="danger" type="submit">Eliminar</button>
          </form></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$logs): ?><tr><td class="empty" colspan="7">SuperDolar aún no tiene registros de acceso.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
</div>
<script>
  const updateCountdowns = () => {
    const now = Date.now();
    document.querySelectorAll('.countdown').forEach((counter) => {
      const remaining = Number(counter.dataset.expiration) - now;
      if (remaining <= 0) {
        counter.textContent = 'Expirado';
        counter.classList.add('expired');
        return;
      }

      const seconds = Math.floor(remaining / 1000);
      const days = Math.floor(seconds / 86400);
      const hours = Math.floor((seconds % 86400) / 3600);
      const minutes = Math.floor((seconds % 3600) / 60);
      const remainingSeconds = seconds % 60;
      counter.textContent = `${days}d ${hours}h ${minutes}m ${remainingSeconds}s`;
    });
  };

  updateCountdowns();
  setInterval(updateCountdowns, 1000);
</script>
</body>
</html>
