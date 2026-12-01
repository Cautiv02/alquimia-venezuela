<?php
require_once __DIR__ . '/_auth.php';
$pdo = ve_pdo();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $a = (string) ($_POST['action'] ?? ''); $id = (int) ($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT a.*, r.email AS remail, r.name AS rname FROM ve_activations a JOIN ve_resellers r ON r.id = a.reseller_id WHERE a.id = :i AND a.status = 'pendiente'"); $st->execute([':i' => $id]); $x = $st->fetch();
    if ($x && $a === 'deliver') {
        $msg = trim((string) ($_POST['message'] ?? ''));
        if ($msg === '') { flash_set('Escribe la licencia o las instrucciones de activación.', true); header('Location: activaciones.php'); exit; }
        $pdo->prepare("UPDATE ve_activations SET status = 'entregado', delivery_msg = :m, delivered_at = NOW() WHERE id = :i")->execute([':m' => $msg, ':i' => $id]);
        $body = '<p>Activación lista: <b>' . h($x['product_title']) . '</b> (' . h($x['variant_title']) . ') para <b>' . h($x['customer_name']) . '</b>.</p><div style="background:#f6f2e6;padding:12px 14px;border-radius:8px;">' . nl2br(h($msg)) . '</div>';
        ve_send_mail($x['remail'], 'Activación lista — ' . $x['product_title'], ve_mail_html($body . ve_mail_button(ve_site_url() . '/venezuela-revendedor.php', 'Ver mi panel')), VE_NOTIFY_EMAIL);
        if (filter_var($x['customer_contact'], FILTER_VALIDATE_EMAIL) && !empty($_POST['to_customer'])) ve_send_mail($x['customer_contact'], 'Tu licencia — ' . $x['product_title'], ve_mail_html('<p>Hola ' . h($x['customer_name']) . ', aquí está tu licencia:</p><div style="background:#f6f2e6;padding:12px 14px;border-radius:8px;">' . nl2br(h($msg)) . '</div><p>Para soporte, escribe a quien te la vendió o a ' . h(ve_support_email()) . '.</p>'), VE_NOTIFY_EMAIL);
        flash_set('Activación entregada y avisada al revendedor.');
    } elseif ($x && $a === 'void') {
        $pdo->prepare("UPDATE ve_activations SET status = 'anulado', delivery_msg = :m, delivered_at = NOW() WHERE id = :i")->execute([':m' => trim((string) ($_POST['message'] ?? '')), ':i' => $id]);
        ve_send_mail($x['remail'], 'Activación anulada — ' . $x['product_title'], ve_mail_html('<p>Anulamos la solicitud de activación de <b>' . h($x['product_title']) . '</b> para ' . h($x['customer_name']) . '. La licencia volvió a tu saldo.</p>' . (trim((string) ($_POST['message'] ?? '')) !== '' ? '<p>' . h($_POST['message']) . '</p>' : '')), VE_NOTIFY_EMAIL);
        flash_set('Activación anulada: la licencia volvió al saldo del revendedor.');
    }
    header('Location: activaciones.php'); exit;
}
$pend = $pdo->query("SELECT a.*, r.name AS rname, r.phone AS rphone FROM ve_activations a JOIN ve_resellers r ON r.id = a.reseller_id WHERE a.status = 'pendiente' ORDER BY a.id")->fetchAll();
$done = $pdo->query("SELECT a.*, r.name AS rname FROM ve_activations a JOIN ve_resellers r ON r.id = a.reseller_id WHERE a.status <> 'pendiente' ORDER BY a.id DESC LIMIT 40")->fetchAll();
admin_header('Activaciones'); flash_show(); ?>
<div class="box"><h2>Activaciones pendientes</h2>
<?php foreach ($pend as $x): ?>
  <div style="border:1px solid var(--line);border-radius:10px;padding:14px;margin-bottom:12px">
    <p style="margin:0 0 6px"><b><?= h($x['product_title']) ?></b> <span class="tag"><?= h($x['variant_title']) ?></span> · pedido por <b><?= h($x['rname']) ?></b> (<?= h($x['rphone']) ?>) · <span class="tag"><?= h(ve_fmt_dt($x['created_at'])) ?></span></p>
    <p style="margin:0 0 10px">Cliente final: <b><?= h($x['customer_name']) ?></b> — <?= h($x['customer_contact']) ?><?= $x['note'] !== '' ? '<br><span class="tag">Nota: ' . h($x['note']) . '</span>' : '' ?></p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
      <div class="field"><label>Licencia / instrucciones (se envían al revendedor)</label><textarea name="message" rows="3" placeholder="Clave, enlace de descarga, pasos de activación…"></textarea></div>
      <?php if (filter_var($x['customer_contact'], FILTER_VALIDATE_EMAIL)): ?><p><label><input type="checkbox" name="to_customer" value="1"> Enviar también al correo del cliente final</label></p><?php endif; ?>
      <button class="btn-a green" name="action" value="deliver">Entregar</button> <button class="btn-a ghost" name="action" value="void" onclick="return confirm('¿Anular? La licencia vuelve al saldo del revendedor (puedes escribir el motivo arriba).')">Anular</button>
    </form></div>
<?php endforeach; if (!$pend): ?><p class="muted">No hay activaciones pendientes.</p><?php endif; ?></div>
<div class="box"><h2>Últimas activaciones</h2><table class="t"><tr><th>Producto</th><th>Revendedor</th><th>Cliente final</th><th>Estado</th></tr>
<?php foreach ($done as $x): ?><tr><td><?= h($x['product_title']) ?><br><span class="tag"><?= h($x['variant_title']) ?></span></td><td><?= h($x['rname']) ?></td><td><?= h($x['customer_name']) ?></td><td><span class="pill <?= $x['status'] === 'entregado' ? 'entregado' : 'anulado' ?>"><?= h(ucfirst($x['status'])) ?></span><br><span class="tag"><?= h(ve_fmt_dt($x['delivered_at'])) ?></span></td></tr>
<?php endforeach; if (!$done): ?><tr><td colspan="4" class="muted" style="text-align:center;padding:20px">Sin historial todavía.</td></tr><?php endif; ?></table></div>
<?php admin_footer();
