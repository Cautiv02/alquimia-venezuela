<?php
require_once __DIR__ . '/_auth.php';
$pdo = ve_pdo();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $a = (string) ($_POST['action'] ?? '');
    if ($a === 'settings') {
        $num = function ($k, $max) { return (string) max(0, min($max, (float) str_replace(',', '.', (string) ($_POST[$k] ?? 0)))); };
        ve_settings_save(['ref_enabled' => !empty($_POST['ref_enabled']) ? '1' : '0', 'ref_discount_pct' => $num('ref_discount_pct', 50), 'ref_commission_pct' => $num('ref_commission_pct', 50),
            'ref_min_payout_bs' => (string) max(0, (int) ($_POST['ref_min_payout_bs'] ?? 0)),
            'promo_cards' => !empty($_POST['promo_cards']) ? '1' : '0', 'reseller_min_units' => (string) max(0, min(200, (int) ($_POST['reseller_min_units'] ?? 0)))]);
        $d = ve_setting_defaults(); $t = [];
        foreach (['page_ref_title' => 80, 'page_ref_intro' => 400, 'page_rs_title' => 80, 'page_rs_intro' => 400, 'promo_ref_title' => 80, 'promo_ref_text' => 300, 'promo_ref_btn' => 40, 'promo_rs_title' => 80, 'promo_rs_text' => 300, 'promo_rs_btn' => 40] as $k => $max) {
            $v = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST[$k] ?? '')), 0, $max)); $t[$k] = $v !== '' ? $v : $d[$k];
        }
        foreach (['page_ref_steps' => 800, 'page_ref_note' => 400, 'page_rs_points' => 800] as $k => $max) {
            $v = trim(mb_substr(str_replace("\r", '', (string) ($_POST[$k] ?? '')), 0, $max)); $t[$k] = $v !== '' ? $v : $d[$k];
        }
        ve_settings_save($t);
        flash_set('Ajustes de referidos guardados.');
    } elseif (in_array($a, ['paid', 'reject'], true)) {
        $pid = (int) ($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM ve_ref_payouts WHERE id = :i AND status = 'pendiente'"); $st->execute([':i' => $pid]); $po = $st->fetch();
        if ($po) {
            $r = ve_referrer_by_id((int) $po['referrer_id']);
            if ($a === 'paid') {
                $pdo->prepare("UPDATE ve_ref_payouts SET status = 'pagado', paid_at = NOW() WHERE id = :i")->execute([':i' => $pid]);
                if ($r) ve_send_mail($r['email'], 'Te pagamos tu saldo de referidos', ve_mail_html('<p>Te enviamos <b>Bs. ' . number_format((float) $po['amount_bs'], 0, ',', '.') . '</b> por PagoMóvil (' . h($po['details']) . ') por tu saldo de referidos. ¡Gracias por recomendarnos!</p>'), VE_NOTIFY_EMAIL);
                flash_set('Cobro marcado como pagado y avisado al cliente.');
            } else {
                $pdo->prepare("UPDATE ve_ref_payouts SET status = 'rechazado', paid_at = NOW() WHERE id = :i")->execute([':i' => $pid]);
                $pdo->prepare("INSERT INTO ve_ref_ledger (referrer_id, order_id, type, amount_usd, note, created_at) VALUES (:r,NULL,'adjust',:a,:n,NOW())")->execute([':r' => $po['referrer_id'], ':a' => $po['amount_usd'], ':n' => 'Cobro #' . $pid . ' devuelto al saldo']);
                flash_set('Cobro rechazado: el monto volvió al saldo del cliente.');
            }
        }
    } elseif ($a === 'adjust') {
        $rid = (int) ($_POST['id'] ?? 0); $amt = round((float) str_replace(',', '.', (string) ($_POST['amount'] ?? 0)), 2); $note = trim(mb_substr((string) ($_POST['note'] ?? ''), 0, 200));
        if ($rid && $amt != 0 && $note !== '') { $pdo->prepare("INSERT INTO ve_ref_ledger (referrer_id, order_id, type, amount_usd, note, created_at) VALUES (:r,NULL,'adjust',:a,:n,NOW())")->execute([':r' => $rid, ':a' => $amt, ':n' => $note]); flash_set('Saldo ajustado.'); }
        else flash_set('Escribe un monto distinto de 0 y un motivo.', true);
    }
    header('Location: referidos.php'); exit;
}
$pays = $pdo->query("SELECT p.*, r.email, r.code FROM ve_ref_payouts p JOIN ve_referrers r ON r.id = p.referrer_id WHERE p.status = 'pendiente' ORDER BY p.id")->fetchAll();
$refs = $pdo->query("SELECT r.*, COALESCE((SELECT SUM(amount_usd) FROM ve_ref_ledger l WHERE l.referrer_id = r.id),0) bal,
    (SELECT COUNT(*) FROM ve_orders o WHERE o.ref_code = r.code AND o.status IN ('pagado','entregado')) n FROM ve_referrers r ORDER BY n DESC, r.id DESC LIMIT 200")->fetchAll();
$rate = get_bcv_rate();
admin_header('Referidos'); flash_show(); ?>
<div class="box"><h2>Programa de referidos</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <p><label><input type="checkbox" name="ref_enabled" value="1" <?= ve_ref_enabled() ? 'checked' : '' ?>> Programa activo</label></p>
    <div class="grid2">
      <div class="field"><label>Descuento para el amigo (% en su primera compra)</label><input type="number" step="0.5" min="0" max="50" name="ref_discount_pct" value="<?= h(ve_setting('ref_discount_pct')) ?>"></div>
      <div class="field"><label>Comisión para quien refiere (% del pedido, como saldo)</label><input type="number" step="0.5" min="0" max="50" name="ref_commission_pct" value="<?= h(ve_setting('ref_commission_pct')) ?>"></div>
    </div>
    <div class="field"><label>Mínimo para cobrar (Bs)</label><input type="number" min="0" name="ref_min_payout_bs" value="<?= h(ve_setting('ref_min_payout_bs')) ?>"></div>
    <h2 style="margin-top:18px">Promoción en la portada</h2>
    <p><label><input type="checkbox" name="promo_cards" value="1" <?= ve_setting('promo_cards') === '1' ? 'checked' : '' ?>> Mostrar las tarjetas «Recomienda y gana» y «Hazte revendedor» en la portada</label></p>
    <div class="field"><label>Mínimo de licencias por pedido de revendedor (0 = sin mínimo)</label><input type="number" min="0" max="200" name="reseller_min_units" value="<?= h(ve_setting('reseller_min_units')) ?>"></div>
    <h2 style="margin-top:18px">Textos de las tarjetas</h2>
    <p class="tag" style="margin-top:0">Escribe **así** para negrita. Puedes usar {descuento}, {comision} y {minimo}: se reemplazan por los valores de arriba. Si dejas un campo vacío, vuelve el texto original.</p>
    <div class="grid2">
      <div><div class="field"><label>Tarjeta de referidos — título</label><input type="text" name="promo_ref_title" maxlength="80" value="<?= h(ve_setting('promo_ref_title')) ?>"></div>
        <div class="field"><label>Texto</label><textarea name="promo_ref_text" rows="3" maxlength="300"><?= h(ve_setting('promo_ref_text')) ?></textarea></div>
        <div class="field"><label>Botón</label><input type="text" name="promo_ref_btn" maxlength="40" value="<?= h(ve_setting('promo_ref_btn')) ?>"></div></div>
      <div><div class="field"><label>Tarjeta de revendedores — título</label><input type="text" name="promo_rs_title" maxlength="80" value="<?= h(ve_setting('promo_rs_title')) ?>"></div>
        <div class="field"><label>Texto</label><textarea name="promo_rs_text" rows="3" maxlength="300"><?= h(ve_setting('promo_rs_text')) ?></textarea></div>
        <div class="field"><label>Botón</label><input type="text" name="promo_rs_btn" maxlength="40" value="<?= h(ve_setting('promo_rs_btn')) ?>"></div></div>
    </div>
    <h2 style="margin-top:18px">Páginas «Programa de referidos» y «Revendedores»</h2>
    <p class="tag" style="margin-top:0">Mismas reglas: **negrita**, {descuento}, {comision}, {minimo} (licencias) y {minimo_bs} (Bs de cobro). En las listas, un punto por línea.</p>
    <div class="grid2">
      <div><div class="field"><label>Referidos — título</label><input type="text" name="page_ref_title" maxlength="80" value="<?= h(ve_setting('page_ref_title')) ?>"></div>
        <div class="field"><label>Introducción</label><textarea name="page_ref_intro" rows="3"><?= h(ve_setting('page_ref_intro')) ?></textarea></div>
        <div class="field"><label>Pasos (uno por línea)</label><textarea name="page_ref_steps" rows="5"><?= h(ve_setting('page_ref_steps')) ?></textarea></div>
        <div class="field"><label>Nota al pie</label><textarea name="page_ref_note" rows="3"><?= h(ve_setting('page_ref_note')) ?></textarea></div></div>
      <div><div class="field"><label>Revendedores — título</label><input type="text" name="page_rs_title" maxlength="80" value="<?= h(ve_setting('page_rs_title')) ?>"></div>
        <div class="field"><label>Introducción</label><textarea name="page_rs_intro" rows="3"><?= h(ve_setting('page_rs_intro')) ?></textarea></div>
        <div class="field"><label>Beneficios (uno por línea)</label><textarea name="page_rs_points" rows="6"><?= h(ve_setting('page_rs_points')) ?></textarea></div></div>
    </div>
    <button class="btn-a">Guardar</button> <a class="btn-a ghost" href="../venezuela-referidos.php" target="_blank">Ver página pública</a>
  </form>
  <p class="tag" style="margin-top:10px">La comisión se suma cuando marcas el pedido como pagado o entregado. El código solo lo obtienen clientes con una compra confirmada.</p>
</div>
<?php if ($pays): ?><div class="box"><h2>Cobros por pagar</h2>
  <table class="t"><tr><th>Cliente</th><th>Monto</th><th>Datos PagoMóvil</th><th></th></tr>
  <?php foreach ($pays as $p): ?><tr><td><?= h($p['email']) ?><br><span class="tag"><?= h($p['code']) ?> · <?= h(ve_fmt_dt($p['created_at'])) ?></span></td>
    <td><b>Bs. <?= h(number_format((float) $p['amount_bs'], 0, ',', '.')) ?></b><br><span class="tag">$<?= h(number_format((float) $p['amount_usd'], 2)) ?> a Bs. <?= h(number_format((float) $p['rate'], 2, ',', '.')) ?></span></td>
    <td><?= h($p['details']) ?></td>
    <td class="actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn-a green" name="action" value="paid" onclick="return confirm('¿Ya hiciste el PagoMóvil?')">Ya pagué</button>
      <button class="btn-a ghost" name="action" value="reject" onclick="return confirm('¿Rechazar y devolver el monto al saldo?')">Rechazar</button></form></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<div class="box"><h2>Clientes con código</h2>
<table class="t"><tr><th>Cliente</th><th>Código</th><th>Referidos pagados</th><th>Saldo</th><th>Ajustar saldo</th></tr>
<?php foreach ($refs as $r): ?><tr><td><?= h($r['email']) ?></td><td><b><?= h($r['code']) ?></b></td><td><?= (int) $r['n'] ?></td>
  <td>$<?= h(number_format((float) $r['bal'], 2)) ?><?= $rate > 0 ? '<br><span class="tag">≈ Bs. ' . h(number_format((float) $r['bal'] * $rate, 0, ',', '.')) . '</span>' : '' ?></td>
  <td><form method="post" style="display:flex;gap:4px"><?= csrf_field() ?><input type="hidden" name="action" value="adjust"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="text" name="amount" placeholder="±USD" style="width:70px"><input type="text" name="note" placeholder="Motivo" style="width:120px"><button class="btn-a ghost">OK</button></form></td></tr>
<?php endforeach; if (!$refs): ?><tr><td colspan="5" class="muted" style="text-align:center;padding:22px">Todavía nadie pidió su código.</td></tr><?php endif; ?></table></div>
<?php admin_footer();
