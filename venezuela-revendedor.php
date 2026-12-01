<?php
/**
 * venezuela-revendedor.php — panel del revendedor (requiere sesión aprobada).
 * 1) Licencias disponibles (compradas − activadas)  2) Comprar paquetes a precio mayorista (pedido normal tipo "pack")
 * 3) Solicitar la activación de una licencia para un cliente  4) Historial.
 */
require_once __DIR__ . '/venezuela-data.php';
header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
if (!ve_db_ready()) { header('Location: venezuela-revendedores.php'); exit; }
$me = ve_rs_current();
if (!$me) { header('Location: venezuela-revendedores.php'); exit; }
$rid = (int) $me['id'];
$msg = (string) ($_GET['ok'] ?? ''); $msgErr = false;
$pdo = ve_pdo();

function ve_rs_back(string $m, bool $err = false): void { header('Location: venezuela-revendedor.php?' . ($err ? 'err=' : 'ok=') . urlencode($m) . '#' . ($err ? 'top' : 'top')); exit; }
if (isset($_GET['err'])) { $msg = (string) $_GET['err']; $msgErr = true; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ve_rs_csrf_check();
    $a = (string) ($_POST['action'] ?? '');
    if ($a === 'logout') { unset($_SESSION['rs_id']); header('Location: venezuela-revendedores.php'); exit; }

    if ($a === 'buy') {
        $cat = ve_reseller_catalog(); $lines = [];
        foreach ((array) ($_POST['qty'] ?? []) as $vid => $q) {
            $vid = (int) $vid; $q = (int) $q;
            if ($q < 1 || !isset($cat[$vid])) continue;
            $c = $cat[$vid];
            if ($c['stock'] !== null) $q = min($q, (int) $c['stock']);
            $q = min($q, 200); if ($q < 1) continue;
            $lines[] = ['vid' => $vid, 'pid' => $c['pid'], 'qty' => $q, 'title' => $c['product'], 'label' => $c['label'], 'unit' => $c['price'], 'stock' => $c['stock']];
        }
        $method = (string) ($_POST['method'] ?? '');
        if (!$lines) ve_rs_back('Elige al menos un producto y la cantidad de licencias.', true);
        if (ve_reseller_min() > 0 && array_sum(array_column($lines, 'qty')) < ve_reseller_min()) ve_rs_back('El pedido mínimo de revendedor es de ' . ve_reseller_min() . ' licencias en total.', true);
        if (count($lines) > 20) ve_rs_back('Máximo 20 productos distintos por pedido.', true);
        if (!ve_method_enabled($method)) ve_rs_back('Elige un medio de pago disponible.', true);
        $rate = get_bcv_rate();
        if ($method === 'pagomovil' && $rate <= 0) ve_rs_back('No pudimos obtener la tasa BCV ahora. Elige Binance o inténtalo más tarde.', true);
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM ve_orders WHERE reseller_id = :r AND kind = 'pack' AND status = 'pendiente'"); $cnt->execute([':r' => $rid]);
        if ((int) $cnt->fetchColumn() >= 3) ve_rs_back('Tienes varios pedidos de paquete pendientes. Págalos o espera a que venzan.', true);
        try {
            $made = ve_create_order($lines, ['method' => $method, 'name' => $me['name'], 'email' => $me['email'], 'phone' => $me['phone'], 'rate' => $rate,
                'ip_hash' => substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (VE_SECRET !== '' ? VE_SECRET : VE_DB_PASS)), 0, 16), 'kind' => 'pack', 'reseller_id' => $rid]);
        } catch (Throwable $e) {
            error_log('[ve] pedido paquete: ' . $e->getMessage());
            ve_rs_back(strpos($e->getMessage(), 'agotado:') === 0 ? 'Se acaba de agotar: ' . substr($e->getMessage(), 8) . '.' : 'No pudimos crear el pedido. Inténtalo de nuevo.', true);
        }
        $order = ve_order_by_id($made['id']);
        ve_notify('venta', 'Nuevo PAQUETE de revendedor ' . $order['order_number'] . ' — ' . $me['name'] . ' — ' . ve_items_text(ve_order_items($order)) . ' — ' . ve_order_total_text($order), (int) $made['id']);
        ve_mail_order_created($order);
        header('Location: venezuela-pago.php?c=' . urlencode($made['code'])); exit;
    }

    if ($a === 'activate') {
        $vid = (int) ($_POST['variant_id'] ?? 0);
        $cn = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['customer_name'] ?? '')), 0, 120));
        $cc = trim(mb_substr((string) ($_POST['customer_contact'] ?? ''), 0, 190));
        $note = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['note'] ?? '')), 0, 400));
        if (mb_strlen($cn) < 2) ve_rs_back('Escribe el nombre de tu cliente.', true);
        if (mb_strlen($cc) < 5) ve_rs_back('Escribe el WhatsApp o correo de tu cliente.', true);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM ve_resellers WHERE id = :i FOR UPDATE')->execute([':i' => $rid]);   // evita activar de más con dos clics a la vez
            $bal = ve_reseller_balance($rid);
            if (!isset($bal[$vid]) || $bal[$vid]['bought'] - $bal[$vid]['used'] < 1) throw new RuntimeException('Ya no tienes licencias disponibles de esa opción.');
            $pdo->prepare('INSERT INTO ve_activations (reseller_id, variant_id, product_title, variant_title, customer_name, customer_contact, note, status, created_at) VALUES (:r,:v,:p,:l,:n,:c,:o,\'pendiente\',NOW())')
                ->execute([':r' => $rid, ':v' => $vid, ':p' => $bal[$vid]['product'], ':l' => $bal[$vid]['label'], ':n' => $cn, ':c' => $cc, ':o' => $note]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ve_rs_back($e instanceof RuntimeException ? $e->getMessage() : 'No pudimos registrar la activación. Inténtalo de nuevo.', true);
        }
        ve_notify('activacion', 'Activación pedida por ' . $me['name'] . ': ' . $bal[$vid]['product'] . ' (' . $bal[$vid]['label'] . ') para ' . $cn);
        ve_rs_back('Activación solicitada. Te enviamos la licencia en cuanto esté lista; verás el estado abajo.');
    }
}

$bal = ve_reseller_balance($rid);
$cat = ve_reseller_catalog();
$rate = get_bcv_rate();
$methods = []; if (ve_method_enabled('binance')) $methods[] = 'binance'; if (ve_method_enabled('pagomovil') && $rate > 0) $methods[] = 'pagomovil';
$acts = $pdo->prepare('SELECT * FROM ve_activations WHERE reseller_id = :r ORDER BY id DESC LIMIT 60'); $acts->execute([':r' => $rid]); $acts = $acts->fetchAll();
$orders = $pdo->prepare("SELECT order_number, code, status, price_usd, created_at, product_title, variant_title FROM ve_orders WHERE reseller_id = :r AND kind = 'pack' ORDER BY id DESC LIMIT 15"); $orders->execute([':r' => $rid]); $orders = $orders->fetchAll();
$avail = array_filter($bal, function ($b) { return $b['bought'] - $b['used'] > 0; });
?>
<!DOCTYPE html>
<html lang="es-VE">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title>Panel de revendedor | Alquimia Digital Venezuela</title>
<link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,500;8..60,600;8..60,700&family=Manrope:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php include __DIR__ . '/venezuela-styles.php'; ?>
<style> .rs-in { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:8px; } .rs-q { width:84px; padding:8px; border:1px solid var(--line); border-radius:8px; }
  .rs-pill { display:inline-block; padding:2px 10px; border-radius:20px; font-size:.74rem; font-weight:600; color:#fff; background:var(--ash); } .rs-pill.entregado,.rs-pill.pagado { background:var(--teal); } .rs-pill.pendiente { background:var(--gold); } .rs-pill.anulado { background:#8a4b4b; } </style>
</head>
<body>
<?php include __DIR__ . '/venezuela-header.php'; ?>
<div class="wrap" id="top" style="max-width:940px;padding-top:28px;padding-bottom:50px">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
    <h1 class="cart-title" style="margin:0">Panel de revendedor</h1>
    <form method="post" action="venezuela-revendedor.php"><input type="hidden" name="action" value="logout"><?= ve_rs_csrf_field() ?><span style="color:var(--text-dim);font-size:.88rem;margin-right:10px"><?= h($me['name']) ?></span><button class="cart-del" type="submit">Cerrar sesión</button></form>
  </div>
  <?php if ($msg !== ''): ?><div class="alert <?= $msgErr ? 'err' : 'ok' ?>"><?= h($msg) ?></div><?php endif; ?>

  <div class="panel" style="margin:16px 0">
    <h3 style="font-family:var(--serif);margin:0 0 8px">Mis licencias disponibles</h3>
    <?php if (!$bal): ?><p class="lead" style="margin:0">Aún no tienes paquetes pagados. Compra uno abajo; cuando confirmemos el pago, tus licencias aparecen aquí.</p>
    <?php else: ?><table class="pay-items"><?php foreach ($bal as $b): ?><tr><td><?= h($b['product']) ?><small><?= h($b['label']) ?></small></td><td style="white-space:nowrap"><b><?= (int) ($b['bought'] - $b['used']) ?></b> disponibles<br><small>de <?= (int) $b['bought'] ?> compradas</small></td></tr><?php endforeach; ?></table><?php endif; ?>
  </div>

  <?php if ($avail): ?>
  <form method="post" class="panel" action="venezuela-revendedor.php" style="margin-bottom:16px">
    <h3 style="font-family:var(--serif);margin:0 0 4px">Activar una licencia para un cliente</h3>
    <p style="margin:0 0 12px;font-size:.86rem;color:var(--text-dim)">Se descuenta 1 de tu saldo. Te enviamos la licencia por correo en cuanto esté lista.</p>
    <input type="hidden" name="action" value="activate"><?= ve_rs_csrf_field() ?>
    <div class="field"><label for="a-v">Licencia</label><select id="a-v" name="variant_id" class="rs-in"><?php foreach ($avail as $vid => $b): ?><option value="<?= (int) $vid ?>"><?= h($b['product'] . ' — ' . $b['label']) ?> (<?= (int) ($b['bought'] - $b['used']) ?>)</option><?php endforeach; ?></select></div>
    <div class="field"><label for="a-n">Nombre de tu cliente</label><input id="a-n" type="text" name="customer_name" required maxlength="120"></div>
    <div class="field"><label for="a-c">WhatsApp o correo de tu cliente</label><input id="a-c" type="text" name="customer_contact" required maxlength="190"></div>
    <div class="field"><label for="a-o">Nota (opcional)</label><input id="a-o" type="text" name="note" maxlength="400" placeholder="Ej.: Windows 11 Pro, equipo nuevo"></div>
    <button class="btn-buy" type="submit" style="width:auto;padding:11px 22px">Solicitar activación</button>
  </form>
  <?php endif; ?>

  <form method="post" class="panel" action="venezuela-revendedor.php" style="margin-bottom:16px">
    <h3 style="font-family:var(--serif);margin:0 0 4px">Comprar paquetes (precio mayorista)</h3>
    <?php if (!$cat): ?><p class="lead" style="margin:6px 0 0">Los precios mayoristas se están actualizando. Vuelve pronto o escríbenos.</p>
    <?php else: ?>
    <p style="margin:0 0 12px;font-size:.86rem;color:var(--text-dim)">Indica cuántas licencias quieres de cada opción<?= ve_reseller_min() > 0 ? ' (mínimo ' . ve_reseller_min() . ' en total)' : '' ?>. Pagas todo en un solo pedido y, al confirmarse el pago, quedan en tu saldo.</p>
    <input type="hidden" name="action" value="buy"><?= ve_rs_csrf_field() ?>
    <table class="pay-items"><?php foreach ($cat as $vid => $c): ?><tr>
      <td><?= h($c['product']) ?><small><?= h($c['label']) ?> · público $<?= h(number_format($c['retail'], 2)) ?></small></td>
      <td style="white-space:nowrap;text-align:right"><b>$<?= h(number_format($c['price'], 2)) ?></b> c/u<br><input class="rs-q" type="number" name="qty[<?= (int) $vid ?>]" min="0" max="<?= $c['stock'] !== null ? (int) min(200, $c['stock']) : 200 ?>" value="0" aria-label="Cantidad"></td></tr><?php endforeach; ?></table>
    <?php if ($methods): ?>
      <div class="pay-methods" style="margin:12px 0"><?php foreach ($methods as $i => $m): ?><label class="pay-method"><input type="radio" name="method" value="<?= h($m) ?>" <?= $i === 0 ? 'checked' : '' ?>><span><b><?= $m === 'binance' ? 'Binance Pay (USDT)' : 'PagoMóvil (Bs)' ?></b><span><?= $m === 'binance' ? 'Pagas en dólares' : 'A tasa BCV del día' ?></span></span></label><?php endforeach; ?></div>
      <button class="btn-buy" type="submit" style="width:auto;padding:11px 22px">Hacer pedido del paquete</button>
    <?php else: ?><p class="lead">Los pagos en línea no están disponibles ahora. Escríbenos por WhatsApp.</p><?php endif; ?>
    <?php endif; ?>
  </form>

  <?php if ($orders): ?><div class="panel" style="margin-bottom:16px"><h3 style="font-family:var(--serif);margin:0 0 8px">Mis pedidos de paquetes</h3>
    <table class="pay-items"><?php foreach ($orders as $o): ?><tr><td><a href="venezuela-pago.php?c=<?= urlencode($o['code']) ?>"><?= h($o['order_number']) ?></a> <span class="rs-pill <?= h($o['status']) ?>"><?= h(ucfirst($o['status'])) ?></span><small><?= h($o['product_title']) ?> · <?= h($o['variant_title']) ?> · <?= h(date('d/m/Y', strtotime($o['created_at']))) ?></small></td><td>$<?= h(number_format((float) $o['price_usd'], 2)) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>

  <?php if ($acts): ?><div class="panel"><h3 style="font-family:var(--serif);margin:0 0 8px">Mis activaciones</h3>
    <table class="pay-items"><?php foreach ($acts as $x): ?><tr><td><?= h($x['product_title']) ?> <span class="rs-pill <?= h($x['status']) ?>"><?= h(ucfirst($x['status'])) ?></span><small><?= h($x['variant_title']) ?> · <?= h($x['customer_name']) ?> · <?= h(date('d/m/Y H:i', strtotime($x['created_at']))) ?></small>
      <?php if ($x['status'] === 'entregado' && trim((string) $x['delivery_msg']) !== ''): ?><div style="background:var(--surface-tint);border-radius:8px;padding:8px 10px;margin-top:6px;font-size:.84rem"><?= nl2br(h($x['delivery_msg'])) ?></div><?php endif; ?></td><td></td></tr><?php endforeach; ?></table></div><?php endif; ?>
</div>
<?php include __DIR__ . '/venezuela-footer.php'; ?>
</body>
</html>
