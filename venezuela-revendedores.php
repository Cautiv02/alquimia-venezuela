<?php
/**
 * venezuela-revendedores.php — área de revendedores: información, solicitud de cuenta e inicio de sesión.
 * Las cuentas las aprueba el admin. Ya con sesión, lleva al panel (venezuela-revendedor.php).
 */
require_once __DIR__ . '/venezuela-data.php';
header('Cache-Control: no-store');
$ready = ve_db_ready();
if ($ready) ve_rs_session();
$msg = ''; $msgErr = false; $tab = (string) ($_GET['t'] ?? 'login');

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!empty($_POST['website'])) { http_response_code(204); exit; }
    ve_rs_csrf_check();
    $a = (string) ($_POST['action'] ?? '');
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    if ($a === 'login') {
        $tab = 'login';
        $_SESSION['rs_fail'] = (int) ($_SESSION['rs_fail'] ?? 0);
        if ($_SESSION['rs_fail'] >= 8) { $msg = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.'; $msgErr = true; }
        else {
            $st = ve_pdo()->prepare('SELECT * FROM ve_resellers WHERE email = :e'); $st->execute([':e' => $email]); $r = $st->fetch();
            if ($r && password_verify((string) ($_POST['password'] ?? ''), $r['pass_hash'])) {
                if ($r['status'] === 'aprobado') { session_regenerate_id(true); $_SESSION['rs_id'] = (int) $r['id']; $_SESSION['rs_fail'] = 0; header('Location: venezuela-revendedor.php'); exit; }
                $msg = $r['status'] === 'pendiente' ? 'Tu solicitud aún está en revisión. Te avisamos por correo cuando se apruebe.' : 'Esta cuenta está suspendida. Escríbenos para más información.'; $msgErr = true;
            } else { $_SESSION['rs_fail']++; usleep(600000); $msg = 'Correo o clave incorrectos.'; $msgErr = true; }
        }
    } elseif ($a === 'register') {
        $tab = 'register';
        $name = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')), 0, 120));
        $phone = trim(mb_substr((string) ($_POST['phone'] ?? ''), 0, 40));
        $about = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['about'] ?? '')), 0, 400));
        $pass = (string) ($_POST['password'] ?? '');
        if (mb_strlen($name) < 2) { $msg = 'Escribe tu nombre o el de tu negocio.'; $msgErr = true; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $msg = 'Escribe un correo válido.'; $msgErr = true; }
        elseif (ve_phone_intl($phone) === '') { $msg = 'Escribe tu número de WhatsApp (ej. 0412 5859613).'; $msgErr = true; }
        elseif (strlen($pass) < 8) { $msg = 'La clave debe tener al menos 8 caracteres.'; $msgErr = true; }
        else {
            try {
                ve_pdo()->prepare("INSERT INTO ve_resellers (email, name, phone, about, pass_hash, status, created_at) VALUES (:e,:n,:p,:a,:h,'pendiente',NOW())")
                    ->execute([':e' => $email, ':n' => $name, ':p' => $phone, ':a' => $about, ':h' => password_hash($pass, PASSWORD_DEFAULT)]);
                ve_notify('revendedor', 'Nueva solicitud de revendedor: ' . $name . ' (' . $email . ')');
                $msg = '¡Solicitud enviada! La revisamos y te avisamos por correo cuando tu cuenta esté aprobada.'; $tab = 'login';
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') { $msg = 'Ya existe una solicitud con ese correo. Inicia sesión o escríbenos.'; $msgErr = true; } else throw $e;
            }
        }
    }
}
if ($ready && ve_rs_current()) { header('Location: venezuela-revendedor.php'); exit; }
?>
<!DOCTYPE html>
<html lang="es-VE">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php ve_seo_head(['title' => 'Revendedores de licencias originales en Venezuela | Alquimia Digital', 'desc' => 'Compra paquetes de licencias originales a precio mayorista y actívalas una a una según las vendas. Panel para revendedores en Venezuela.', 'canonical' => ve_site_url() . '/venezuela-revendedores.php']); ?>
<link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,500;8..60,600;8..60,700&family=Manrope:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php include __DIR__ . '/venezuela-styles.php'; ?>
</head>
<body>
<?php include __DIR__ . '/venezuela-header.php'; ?>
<div class="wrap" style="max-width:860px;padding-top:28px;padding-bottom:50px">
  <h1 class="cart-title">Revendedores</h1>
  <div class="panel" style="margin-bottom:16px">
    <p class="lead" style="margin:0 0 10px">Compra <b>paquetes de licencias a precio mayorista</b> (por ejemplo, 10 de Windows 11) y actívalas <b>una por una</b> a medida que las vendes.</p>
    <ul style="margin:0 0 0 18px;line-height:1.7;color:var(--text-dim)">
      <li>Precios especiales por producto, visibles al iniciar sesión.</li>
      <li>Pagas el paquete por Binance Pay (USDT) o PagoMóvil, como cualquier pedido.</li>
      <li>Cuando vendes, solicitas la activación desde tu panel con los datos de tu cliente.</li>
      <li>Historial de activaciones y licencias disponibles siempre a la vista.</li>
    </ul>
  </div>
<?php if (!$ready): ?><div class="panel"><p class="lead" style="margin:0">El área de revendedores no está disponible por ahora.</p></div>
<?php else: ?>
  <?php if ($msg !== ''): ?><div class="alert <?= $msgErr ? 'err' : 'ok' ?>"><?= h($msg) ?></div><?php endif; ?>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:16px">
    <form method="post" class="panel" action="venezuela-revendedores.php">
      <h3 style="font-family:var(--serif);margin:0 0 10px">Iniciar sesión</h3>
      <input type="hidden" name="action" value="login"><?= ve_rs_csrf_field() ?><div class="hp"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
      <div class="field"><label for="l-e">Correo</label><input id="l-e" type="email" name="email" required maxlength="190" autocomplete="username"></div>
      <div class="field"><label for="l-p">Clave</label><input id="l-p" type="password" name="password" required autocomplete="current-password" style="width:100%;padding:11px 14px;border:1px solid var(--line);border-radius:8px"></div>
      <button class="btn-buy" type="submit">Entrar</button>
    </form>
    <form method="post" class="panel" action="venezuela-revendedores.php?t=register">
      <h3 style="font-family:var(--serif);margin:0 0 10px">Solicitar cuenta</h3>
      <input type="hidden" name="action" value="register"><?= ve_rs_csrf_field() ?><div class="hp"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
      <div class="field"><label for="r-n">Nombre o negocio</label><input id="r-n" type="text" name="name" required maxlength="120"></div>
      <div class="field"><label for="r-e">Correo</label><input id="r-e" type="email" name="email" required maxlength="190"></div>
      <div class="field"><label for="r-t">WhatsApp</label><input id="r-t" type="tel" name="phone" required maxlength="40" placeholder="0412 5859613"></div>
      <div class="field"><label for="r-p">Clave (mínimo 8 caracteres)</label><input id="r-p" type="password" name="password" required minlength="8" autocomplete="new-password" style="width:100%;padding:11px 14px;border:1px solid var(--line);border-radius:8px"></div>
      <div class="field"><label for="r-a">¿Cómo vas a vender? (opcional)</label><input id="r-a" type="text" name="about" maxlength="400" placeholder="Tienda, redes, clientes…"></div>
      <button class="btn-buy" type="submit">Enviar solicitud</button>
    </form>
  </div>
<?php endif; ?>
</div>
<?php include __DIR__ . '/venezuela-footer.php'; ?>
</body>
</html>
