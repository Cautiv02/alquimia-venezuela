<?php
require_once __DIR__ . '/_auth.php';
$pdo = ve_pdo();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $a = (string) ($_POST['action'] ?? '');
    if ($a === 'status') {
        $id = (int) ($_POST['id'] ?? 0); $to = (string) ($_POST['to'] ?? '');
        if (in_array($to, ['aprobado', 'suspendido', 'pendiente'], true) && ($r = ve_reseller_by_id($id))) {
            $pdo->prepare('UPDATE ve_resellers SET status = :s WHERE id = :i')->execute([':s' => $to, ':i' => $id]);
            if ($to === 'aprobado' && $r['status'] !== 'aprobado') ve_send_mail($r['email'], 'Tu cuenta de revendedor fue aprobada', ve_mail_html(
                '<p>Hola ' . h($r['name']) . ', ya puedes entrar a tu panel de revendedor con tu correo y la clave que elegiste.</p>' . ve_mail_button(ve_site_url() . '/venezuela-revendedores.php', 'Entrar al panel')), VE_NOTIFY_EMAIL);
            flash_set('Cuenta actualizada: ' . $to . '.');
        }
    } elseif ($a === 'prices') {
        $pdo->beginTransaction();
        $up = $pdo->prepare('INSERT INTO ve_reseller_prices (variant_id, price_usd) VALUES (:v,:p) ON DUPLICATE KEY UPDATE price_usd = VALUES(price_usd)');
        $del = $pdo->prepare('DELETE FROM ve_reseller_prices WHERE variant_id = :v');
        foreach ((array) ($_POST['price'] ?? []) as $vid => $pr) {
            $vid = (int) $vid; $pr = round((float) str_replace(',', '.', (string) $pr), 2);
            if ($pr > 0) $up->execute([':v' => $vid, ':p' => $pr]); else $del->execute([':v' => $vid]);
        }
        $pdo->commit(); flash_set('Precios mayoristas guardados. Las opciones sin precio no se muestran a los revendedores.');
    }
    header('Location: revendedores.php'); exit;
}
$rs = $pdo->query("SELECT r.*, (SELECT COUNT(*) FROM ve_activations a WHERE a.reseller_id = r.id AND a.status <> 'anulado') acts FROM ve_resellers r ORDER BY FIELD(r.status,'pendiente','aprobado','suspendido'), r.id DESC")->fetchAll();
$wh = []; foreach ($pdo->query('SELECT variant_id, price_usd FROM ve_reseller_prices')->fetchAll() as $x) $wh[(int) $x['variant_id']] = (float) $x['price_usd'];
admin_header('Revendedores'); flash_show(); ?>
<div class="box"><h2>Cuentas de revendedores</h2>
<table class="t"><tr><th>Revendedor</th><th>Contacto</th><th>Estado</th><th>Licencias activadas</th><th></th></tr>
<?php foreach ($rs as $r): $bal = ve_reseller_balance((int) $r['id']); $left = 0; foreach ($bal as $b) $left += $b['bought'] - $b['used']; ?>
  <tr<?= $r['status'] === 'pendiente' ? ' class="row-hl"' : '' ?>><td><b><?= h($r['name']) ?></b><br><span class="tag"><?= h($r['email']) ?></span><?= $r['about'] !== '' ? '<br><span class="tag">' . h($r['about']) . '</span>' : '' ?></td>
  <td><?= h($r['phone']) ?></td><td><span class="pill <?= $r['status'] === 'aprobado' ? 'entregado' : ($r['status'] === 'pendiente' ? 'pendiente' : 'anulado') ?>"><?= h(ucfirst($r['status'])) ?></span></td>
  <td><?= (int) $r['acts'] ?><br><span class="tag">Disponibles: <?= (int) $left ?></span></td>
  <td class="actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
    <?php if ($r['status'] !== 'aprobado'): ?><button class="btn-a green" name="to" value="aprobado">Aprobar</button><?php endif; ?>
    <?php if ($r['status'] === 'aprobado'): ?><button class="btn-a ghost" name="to" value="suspendido" onclick="return confirm('¿Suspender esta cuenta?')">Suspender</button><?php endif; ?></form></td></tr>
<?php endforeach; if (!$rs): ?><tr><td colspan="5" class="muted" style="text-align:center;padding:22px">Aún no hay solicitudes. Los revendedores se registran en <a href="../venezuela-revendedores.php" target="_blank">venezuela-revendedores.php</a>.</td></tr><?php endif; ?></table></div>

<div class="box"><h2>Precios mayoristas (USD por licencia)</h2>
<p class="tag" style="margin-top:0">Deja en blanco o 0 las opciones que no quieres vender a revendedores. Para comparar se muestra el precio público.</p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="prices">
<table class="t"><tr><th>Producto</th><th>Opción</th><th>Precio público</th><th>Mayorista</th></tr>
<?php foreach (ve_catalog() as $p): if (empty($p['pid'])) continue; foreach ($p['variants'] as $v): if (empty($v['id'])) continue; $vid = (int) $v['id']; ?>
  <tr><td><?= h($p['title']) ?></td><td><?= h($v['label']) ?></td><td>$<?= h(number_format((float) $v['price'], 2)) ?></td>
  <td><input type="number" step="0.01" min="0" name="price[<?= $vid ?>]" value="<?= isset($wh[$vid]) ? h(number_format($wh[$vid], 2, '.', '')) : '' ?>" style="width:100px;padding:6px"></td></tr>
<?php endforeach; endforeach; ?></table>
<p><button class="btn-a">Guardar precios</button></p></form></div>
<?php admin_footer();
