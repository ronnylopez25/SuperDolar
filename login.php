<?php
declare(strict_types=1);

require_once __DIR__ . '/admin_helpers.php';

if (!empty($_SESSION['admin_authenticated'])) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    if (SUPERDOLAR_ADMIN_PASSWORD === ''
        || !is_string($username) || !is_string($password)
        || !hash_equals(SUPERDOLAR_ADMIN_USERNAME, $username)
        || !hash_equals(SUPERDOLAR_ADMIN_PASSWORD, $password)) {
        $error = SUPERDOLAR_ADMIN_PASSWORD === ''
            ? 'Configura SUPERDOLAR_ADMIN_PASSWORD para habilitar el acceso a SuperDolar.'
            : 'Usuario o contraseña incorrectos para SuperDolar.';
    } else {
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header('Location: index.php');
        exit;
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="icon" type="image/png" href="logo.png">
  <title>Acceso administrativo | SuperDolar</title>
  <style>
    *{box-sizing:border-box}body{min-height:100vh;margin:0;padding:20px;display:grid;place-items:center;background:#0a0a0a;color:#f5f5f5;font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif}
    main{width:100%;max-width:420px;padding:32px;border:1px solid #262626;border-radius:16px;background:#121212;box-shadow:0 24px 70px #0008}
    .brand{display:flex;align-items:center;gap:8px;margin:0 0 5px;font-size:15px;font-weight:800;letter-spacing:.18em;text-transform:uppercase}.brand img{width:32px;height:32px;object-fit:contain}.brand b{color:#00e676}h1{font-size:23px;margin:0 0 24px}
    label{display:block;margin:16px 0 6px;color:#c4c4c4;font-size:13px}input{width:100%;padding:12px;border:1px solid #343434;border-radius:8px;background:#090909;color:#fff;font:inherit}input:focus{outline:1px solid #00e676}
    button{width:100%;margin-top:22px;padding:12px;border:0;border-radius:8px;background:#00e676;color:#06140b;font:inherit;font-weight:800;cursor:pointer}.error{padding:10px 12px;border:1px solid #7f1d1d;border-radius:8px;background:#2a1010;color:#fecaca}
  </style>
</head>
<body>
  <main>
    <p class="brand"><img src="logo.png" alt=""><span><b>Super</b>Dolar</span></p>
    <h1>Panel administrativo</h1>
    <?php if ($error !== ''): ?>
      <p class="error"><?= escape_html($error) ?></p>
    <?php endif; ?>
    <form method="post">
      <label for="username">Usuario</label>
        <input id="username" name="username" required autocomplete="username">
      <label for="password">Contraseña</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
      <button type="submit">Iniciar sesión en SuperDolar</button>
    </form>
  </main>
</body>
</html>
