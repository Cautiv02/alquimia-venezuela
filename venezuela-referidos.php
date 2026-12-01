<?php
/**
 * venezuela-referidos.php — programa de referidos.
 * Sin parámetros: explica el programa y pide el correo del cliente (con compra confirmada) para enviarle su enlace privado.
 * Con ?r=ID&k=TOKEN: panel del cliente (código, enlace, saldo, referidos y solicitud de cobro).
 */
require_once __DIR__ . '/venezuela-data.php';
header('Cache-Control: no-store');
$ready = ve_db_ready();
$rid = (int) ($_GET['r'] ?? $_POST['r'] ?? 0);
$me = null;
if ($ready && $rid) {
    $cand = ve_referrer_by_id($rid);
    if ($cand && hash_equals(ve_token('ref', $rid), (string) ($_GET['k'] ?? $_POST['k'] ?? ''))) $me = $cand;
}
$msg = ''; $msgErr = false;
$rate = get_bcv_rate();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = (string) ($_POST['action'] ?? '');
    if ($a === 'access') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        if (!empty($_POST['website'])) { http_response_code(204); exit; }
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // Respuesta idéntica exista o no el correo (no revelamos quién es cliente). Límite: 1 envío por correo cada 10 min.
            $last = (int) @file_get_contents(sys_get_temp_dir() . '/ve_ref_' . md5($email));
            if (time() - $last > 600) {
                @file_put_contents(sys_get_temp_dir() . '/ve_ref_' . md5($email), (string) time());
                $r = ve_referrer_ensure($email);
                if ($r) ve_ref_send_access($r);
            }
        }
        $msg = 'Si ese correo tiene una compra confirmada, te enviamos tu código y el enlace a tu panel. Revisa también la carpeta de spam.';
    } elseif ($a === 'payout' && $me) {
        $bal = ve_referrer_balance((int) $me['id']);
        $details = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['details'] ?? '')), 0, 400));
        $balBs = $rate > 0 ? $bal * $rate : 0;
        if ($rate <= 0) { $msg = 'No pudimos obtener la tasa BCV ahora. Inténtalo más tarde.'; $msgErr = true; }
        elseif ($bal <= 0 || $balBs < ve_ref_min_bs()) { $msg = 'Aún no alcanzas el mínimo para cobrar.'; $msgErr = true; }
        elseif (mb_strlen($details) < 10) { $msg = 'Escribe tus datos de PagoMóvil (banco, teléfono y cédula).'; $msgErr = true; }
        else {
            $pdo = ve_pdo();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('SELECT id FROM ve_referrers WHERE id = :i FOR UPDATE')->execute([':i' => $me['id']]);
                $bal = ve_referrer_balance((int) $me['id']);
                $open = $pdo->prepare("SELECT COUNT(*) FROM ve_ref_payouts WHERE referrer_id = :i AND status = 'pendiente'"); $open->execute([':i' => $me['id']]);
                if ($bal <= 0 || (int) $open->fetchColumn() > 0) throw new RuntimeException('dup');
                $bs = (int) (floor($bal * $rate / 10) * 10);
                $pdo->prepare('INSERT INTO ve_ref_payouts (referrer_id, amount_usd, amount_bs, rate, details, status, created_at) VALUES (:r,:u,:b,:t,:d,\'pendiente\',NOW())')
                    ->execute([':r' => $me['id'], ':u' => $bal, ':b' => $bs, ':t' => $rate, ':d' => $details]);
                $pid = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO ve_ref_ledger (referrer_id, order_id, type, amount_usd, note, created_at) VALUES (:r,NULL,'payout',:a,:n,NOW())")
                    ->execute([':r' => $me['id'], ':a' => -$bal, ':n' => 'Solicitud de cobro #' . $pid]);
                $pdo->commit();
                ve_notify('referido', 'Solicitud de cobro de referidos: ' . $me['email'] . ' — $' . number_format($bal, 2) . ' (≈ Bs. ' . number_format($bs, 0, ',', '.') . ')');
                $msg = 'Recibimos tu solicitud de cobro. Te pagamos por PagoMóvil y te avisamos por correo.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $msg = $e->getMessage() === 'dup' ? 'Ya tienes una solicitud de cobro en proceso.' : 'No pudimos registrar tu solicitud. Inténtalo de nuevo.'; $msgErr = true;
            }
        }
    }
}

$disc = rtrim(rtrim(number_format(ve_ref_discount_pct(), 1), '0'), '.'); $comm = rtrim(rtrim(number_format(ve_ref_commission_pct(), 1), '0'), '.');
$minBs = ve_ref_min_bs();
if ($ready && $me) {
    $bal = ve_referrer_balance((int) $me['id']); $balBs = $rate > 0 ? $bal * $rate : 0;
    $st = ve_pdo()->prepare("SELECT status, COUNT(*) n FROM ve_orders WHERE ref_code = :c AND kind = 'normal' GROUP BY status"); $st->execute([':c' => $me['code']]);
    $cnt = []; foreach ($st->fetchAll() as $r) $cnt[$r['status']] = (int) $r['n'];
    $confirmed = ($cnt['pagado'] ?? 0) + ($cnt['entregado'] ?? 0); $pendingN = $cnt['pendiente'] ?? 0;
    $hist = ve_pdo()->prepare('SELECT type, amount_usd, note, created_at FROM ve_ref_ledger WHERE referrer_id = :i ORDER BY id DESC LIMIT 15'); $hist->execute([':i' => $me['id']]); $hist = $hist->fetchAll();
    $po = ve_pdo()->prepare("SELECT COUNT(*) FROM ve_ref_payouts WHERE referrer_id = :i AND status = 'pendiente'"); $po->execute([':i' => $me['id']]); $hasOpen = (int) $po->fetchColumn() > 0;
}
?>
<!DOCTYPE html>
<html lang="es-VE">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if ($me): ?><meta name="robots" content="noindex,nofollow"><title>Mis referidos | Alquimia Digital Venezuela</title>
<?php else: ve_seo_head(['title' => 'Programa de referidos | Alquimia Digital Venezuela', 'desc' => 'Recomienda Alquimia Digital: tu amigo ahorra en su primera licencia y tú ganas saldo a favor que puedes cobrar en bolívares.', 'canonical' => ve_site_url() . '/venezuela-referidos.php']); endif; ?>
<link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,500;8..60,600;8..60,700&family=Manrope:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php include __DIR__ . '/venezuela-styles.php'; ?>
</head>
<body>
<?php include __DIR__ . '/venezuela-header.php'; ?>
<div class="wrap" style="max-width:820px;padding-top:28px;padding-bottom:50px">
  <h1 class="cart-title">Programa de referidos</h1>
  <?php if ($msg !== ''): ?><div class="alert <?= $msgErr ? 'err' : 'ok' ?>"><?= h($msg) ?></div><?php endif; ?>
<?php if (!$ready || !ve_ref_enabled()): ?>
  <div class="panel"><p class="lead" style="margin:0">El programa de referidos no está disponible por ahora.</p></div>
<?php elseif (!$me): ?>
  <div class="panel">
    <p class="lead" style="margin:0 0 12px">Recomienda Alquimia Digital a tus amigos: <b>ellos ahorran <?= h($disc) ?>%</b> en su primera compra y <b>tú ganas <?= h($comm) ?>%</b> de lo que paguen, como saldo a favor.</p>
    <ol style="margin:0 0 12px 18px;line-height:1.7;color:var(--text-dim)">
      <li>Pide tu código con el correo de tu compra.</li>
      <li>Comparte tu enlace con tus amigos.</li>
      <li>Cuando su pago se confirme, el saldo se suma a tu cuenta.</li>
      <li>Al llegar a <b>Bs. <?= h(number_format($minBs, 0, ',', '.')) ?></b> puedes cobrarlo por PagoMóvil.</li>
    </ol>
    <form method="post" action="venezuela-referidos.php" style="display:flex;gap:8px;flex-wrap:wrap">
      <input type="hidden" name="action" value="access"><div class="hp"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
      <input type="email" name="email" required maxlength="190" placeholder="Correo que usaste al comprar" style="flex:1;min-width:230px;padding:11px 14px;border:1px solid var(--line);border-radius:8px">
      <button class="btn-buy" type="submit" style="width:auto;padding:11px 20px">Recibir mi código</button>
    </form>
    <p style="font-size:.78rem;color:var(--ash);margin:10px 0 0">Disponible para clientes con al menos una compra confirmada. El descuento aplica solo a la primera compra del amigo y no se puede usar con tu propio código.</p>
  </div>
<?php else: ?>
  <div class="panel" style="margin-bottom:16px">
    <p style="margin:0 0 6px;color:var(--text-dim)">Tu código</p>
    <p style="font-size:1.8rem;font-weight:700;letter-spacing:.08em;margin:0 0 10px;font-family:var(--serif)"><?= h($me['code']) ?></p>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><input id="rlink" type="text" readonly value="<?= h(ve_referrer_link($me)) ?>" style="flex:1;min-width:240px;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:#fafafa">
      <button class="btn-sec" type="button" onclick="var i=document.getElementById('rlink');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent='¡Copiado!'">Copiar enlace</button></div>
    <p style="font-size:.84rem;color:var(--ash);margin:10px 0 0">Tu amigo recibe <?= h($disc) ?>% de descuento en su primera compra; tú ganas <?= h($comm) ?>% de su pedido cuando el pago se confirma.</p>
  </div>
  <div class="panel" style="margin-bottom:16px">
    <p style="margin:0 0 4px;color:var(--text-dim)">Saldo a favor</p>
    <p style="font-size:1.6rem;font-weight:700;margin:0">$<?= h(number_format($bal, 2)) ?> USD<?php if ($balBs > 0): ?> <span style="font-size:1rem;color:var(--ash);font-weight:500">≈ Bs. <?= h(number_format($balBs, 0, ',', '.')) ?></span><?php endif; ?></p>
    <p style="font-size:.84rem;color:var(--ash);margin:6px 0 12px">Referidos con pago confirmado: <b><?= (int) $confirmed ?></b> · Pedidos pendientes de pago: <b><?= (int) $pendingN ?></b></p>
    <?php if ($hasOpen): ?><div class="alert ok" style="margin:0">Tienes una solicitud de cobro en proceso. Te avisamos por correo cuando se pague.</div>
    <?php elseif ($balBs >= $minBs && $bal > 0): ?>
      <form method="post" action="venezuela-referidos.php">
        <input type="hidden" name="action" value="payout"><input type="hidden" name="r" value="<?= (int) $me['id'] ?>"><input type="hidden" name="k" value="<?= h(ve_token('ref', (int) $me['id'])) ?>">
        <div class="field"><label for="pd">Datos de PagoMóvil para cobrar (banco, teléfono y cédula)</label><input id="pd" type="text" name="details" maxlength="400" required placeholder="Banesco · 0412 0000000 · V-12345678"></div>
        <button class="btn-buy" type="submit" style="width:auto;padding:11px 20px">Cobrar mi saldo en bolívares</button>
      </form>
    <?php else: ?><p style="font-size:.86rem;color:var(--text-dim);margin:0">Puedes cobrar a partir de <b>Bs. <?= h(number_format($minBs, 0, ',', '.')) ?></b>.</p><?php endif; ?>
  </div>
  <?php if ($hist): ?><div class="panel"><h3 style="font-family:var(--serif);margin:0 0 8px">Movimientos</h3>
    <table class="pay-items"><?php foreach ($hist as $x): ?><tr><td><?= h($x['type'] === 'payout' ? 'Cobro' : ($x['type'] === 'commission' ? 'Comisión' : 'Ajuste')) ?><small><?= h($x['note']) ?> · <?= h(date('d/m/Y', strtotime($x['created_at']))) ?></small></td><td><?= $x['amount_usd'] < 0 ? '−' : '+' ?>$<?= h(number_format(abs((float) $x['amount_usd']), 2)) ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php endif; ?>
</div>
<?php include __DIR__ . '/venezuela-footer.php'; ?>
</body>
</html>
