<?php
/**
 * ve-extra.php — Referidos y revendedores (tablas, reglas y correos).
 *
 * REFERIDOS: cada cliente con una compra confirmada tiene un código. El amigo que lo usa en su primera compra recibe un % de
 * descuento; quien refiere gana un % del pedido como saldo a favor (USD), que puede cobrar al llegar a un mínimo en Bs.
 * REVENDEDORES: cuenta con clave aprobada por el admin, precios mayoristas por opción, compra de paquetes (pedido normal de
 * tipo "pack" con el mismo flujo de pago) y activación de licencias de una en una desde su saldo de paquetes.
 */

function ve_extra_ensure_tables(PDO $pdo): void {
    $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    foreach (['ref_code VARCHAR(16) NULL', 'discount_usd DECIMAL(10,2) NOT NULL DEFAULT 0', 'reseller_id INT UNSIGNED NULL', "kind VARCHAR(10) NOT NULL DEFAULT 'normal'"] as $col) {
        try { $pdo->exec('ALTER TABLE ve_orders ADD COLUMN ' . $col); } catch (Throwable $e) { /* ya existe */ }
    }
    try { $pdo->exec('ALTER TABLE ve_order_items MODIFY qty SMALLINT UNSIGNED NOT NULL DEFAULT 1'); } catch (Throwable $e) { }
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_referrers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, name VARCHAR(120) NOT NULL DEFAULT '',
        code VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, UNIQUE KEY uq_email (email), UNIQUE KEY uq_code (code))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_ref_ledger (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, referrer_id INT UNSIGNED NOT NULL, order_id INT UNSIGNED NULL,
        type VARCHAR(12) NOT NULL, amount_usd DECIMAL(10,2) NOT NULL, note VARCHAR(200) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
        UNIQUE KEY uq_order_type (order_id, type), KEY (referrer_id))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_ref_payouts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, referrer_id INT UNSIGNED NOT NULL, amount_usd DECIMAL(10,2) NOT NULL,
        amount_bs BIGINT NOT NULL DEFAULT 0, rate DECIMAL(14,4) NOT NULL DEFAULT 0, details VARCHAR(400) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'pendiente', created_at DATETIME NOT NULL, paid_at DATETIME NULL, KEY (status), KEY (referrer_id))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_resellers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL DEFAULT '',
        about VARCHAR(400) NOT NULL DEFAULT '', pass_hash VARCHAR(255) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pendiente',
        created_at DATETIME NOT NULL, UNIQUE KEY uq_email (email), KEY (status))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_reseller_prices (variant_id INT UNSIGNED NOT NULL PRIMARY KEY, price_usd DECIMAL(10,2) NOT NULL)$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ve_activations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, reseller_id INT UNSIGNED NOT NULL, variant_id INT UNSIGNED NOT NULL,
        product_title VARCHAR(255) NOT NULL, variant_title VARCHAR(120) NOT NULL DEFAULT '', customer_name VARCHAR(120) NOT NULL,
        customer_contact VARCHAR(190) NOT NULL DEFAULT '', note VARCHAR(400) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL DEFAULT 'pendiente',
        delivery_msg TEXT NULL, created_at DATETIME NOT NULL, delivered_at DATETIME NULL, KEY (reseller_id), KEY (status, created_at))$t");
}

/* ═════════════════ REFERIDOS ═════════════════ */

function ve_ref_enabled(): bool { return ve_setting('ref_enabled') === '1'; }
function ve_ref_discount_pct(): float { return max(0, min(50, (float) str_replace(',', '.', ve_setting('ref_discount_pct')))); }
function ve_ref_commission_pct(): float { return max(0, min(50, (float) str_replace(',', '.', ve_setting('ref_commission_pct')))); }
function ve_ref_min_bs(): int { return max(0, (int) ve_setting('ref_min_payout_bs')); }
function ve_ref_valid_format(string $c): bool { return (bool) preg_match('/^[A-Z0-9]{4,16}$/', $c); }

/** Guarda en una cookie (30 días) el código del enlace ?ref=CODIGO. Se llama al inicio de cada página pública. */
function ve_ref_capture(): void {
    if (!isset($_GET['ref']) || headers_sent()) return;
    $c = strtoupper(trim((string) $_GET['ref']));
    if ($c === '') { setcookie('ve_ref', '', ['expires' => time() - 3600, 'path' => '/']); unset($_COOKIE['ve_ref']); return; }   // "Quitar código"
    if (!ve_ref_valid_format($c)) return;
    setcookie('ve_ref', $c, ['expires' => time() + 86400 * 30, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true]);
    $_COOKIE['ve_ref'] = $c;
}
function ve_ref_cookie(): string { $c = strtoupper(trim((string) ($_COOKIE['ve_ref'] ?? ''))); return ve_ref_valid_format($c) ? $c : ''; }

function ve_referrer_by_code(string $code): ?array {
    $st = ve_pdo()->prepare('SELECT * FROM ve_referrers WHERE code = :c LIMIT 1'); $st->execute([':c' => strtoupper(trim($code))]);
    $r = $st->fetch(); return $r ?: null;
}
function ve_referrer_by_id(int $id): ?array {
    $st = ve_pdo()->prepare('SELECT * FROM ve_referrers WHERE id = :i LIMIT 1'); $st->execute([':i' => $id]);
    $r = $st->fetch(); return $r ?: null;
}
function ve_referrer_url(array $r): string { return ve_site_url() . '/venezuela-referidos.php?r=' . (int) $r['id'] . '&k=' . ve_token('ref', (int) $r['id']); }
function ve_referrer_link(array $r): string { return ve_site_url() . '/?ref=' . urlencode($r['code']); }

/** El correo tiene al menos una compra confirmada (pagada o entregada) de tipo normal. */
function ve_email_has_paid(string $email): bool {
    $st = ve_pdo()->prepare("SELECT COUNT(*) FROM ve_orders WHERE email = :e AND status IN ('pagado','entregado') AND kind = 'normal'"); $st->execute([':e' => $email]);
    return (int) $st->fetchColumn() > 0;
}
/** Crea (si no existe) el código del cliente. Solo clientes con compra confirmada. */
function ve_referrer_ensure(string $email, string $name = ''): ?array {
    $email = strtolower(trim($email));
    $st = ve_pdo()->prepare('SELECT * FROM ve_referrers WHERE email = :e'); $st->execute([':e' => $email]);
    if ($r = $st->fetch()) return $r;
    if (!ve_email_has_paid($email)) return null;
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 8; $try++) {
        $code = ''; for ($i = 0; $i < 7; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
        try {
            ve_pdo()->prepare('INSERT INTO ve_referrers (email, name, code, created_at) VALUES (:e,:n,:c,NOW())')->execute([':e' => $email, ':n' => mb_substr($name, 0, 120), ':c' => $code]);
            return ve_referrer_by_id((int) ve_pdo()->lastInsertId());
        } catch (PDOException $e) { if ($e->getCode() !== '23000') throw $e; }
    }
    return null;
}
function ve_referrer_balance(int $id): float {
    $st = ve_pdo()->prepare('SELECT COALESCE(SUM(amount_usd),0) FROM ve_ref_ledger WHERE referrer_id = :i'); $st->execute([':i' => $id]);
    return round((float) $st->fetchColumn(), 2);
}

/**
 * Valida un código para este comprador. Devuelve ['ok'=>bool, 'referrer'=>array|null, 'msg'=>string].
 * Reglas: programa activo, código existente, primera compra del comprador, y que no sea el mismo dueño del código
 * (mismo correo, mismo teléfono o mismo dispositivo que algún pedido de quien refiere).
 */
function ve_ref_check(string $code, string $email, string $phone, string $ipHash): array {
    $code = strtoupper(trim($code));
    if ($code === '') return ['ok' => false, 'referrer' => null, 'msg' => ''];
    if (!ve_ref_enabled() || ve_ref_discount_pct() <= 0) return ['ok' => false, 'referrer' => null, 'msg' => 'El programa de referidos no está activo.'];
    $r = ve_ref_valid_format($code) ? ve_referrer_by_code($code) : null;
    if (!$r) return ['ok' => false, 'referrer' => null, 'msg' => 'Ese código de referido no existe.'];
    if ($email !== '') {
        if (ve_email_has_paid($email)) return ['ok' => false, 'referrer' => $r, 'msg' => 'El descuento de referido es solo para tu primera compra.'];
        $pd = preg_replace('/\D+/', '', $phone);
        $st = ve_pdo()->prepare("SELECT phone, ip_hash FROM ve_orders WHERE email = :e AND kind = 'normal'"); $st->execute([':e' => $r['email']]);
        $own = $r['email'] === $email;
        foreach ($st->fetchAll() as $o) {
            if ($pd !== '' && substr(preg_replace('/\D+/', '', (string) $o['phone']), -9) === substr($pd, -9)) $own = true;
            if ($ipHash !== '' && $o['ip_hash'] === $ipHash) $own = true;
        }
        if ($own) return ['ok' => false, 'referrer' => $r, 'msg' => 'No puedes usar tu propio código de referido.'];
    }
    return ['ok' => true, 'referrer' => $r, 'msg' => ''];
}

/** Acredita la comisión al pagarse un pedido con código de referido (se puede llamar varias veces: solo acredita una). */
function ve_ref_on_paid(array $o): void {
    if (($o['kind'] ?? 'normal') !== 'normal' || empty($o['ref_code']) || !ve_ref_enabled()) return;
    $r = ve_referrer_by_code((string) $o['ref_code']); if (!$r) return;
    $amount = round((float) $o['price_usd'] * ve_ref_commission_pct() / 100, 2);
    if ($amount <= 0) return;
    try {
        ve_pdo()->prepare("INSERT INTO ve_ref_ledger (referrer_id, order_id, type, amount_usd, note, created_at) VALUES (:r,:o,'commission',:a,:n,NOW())")
            ->execute([':r' => $r['id'], ':o' => $o['id'], ':a' => $amount, ':n' => 'Pedido ' . $o['order_number']]);
    } catch (PDOException $e) { if ($e->getCode() === '23000') return; throw $e; }   // ya acreditado
    ve_send_mail($r['email'], '¡Ganaste $' . number_format($amount, 2) . ' por un referido!', ve_mail_html(
        '<p>Un amigo compró con tu código <b>' . h($r['code']) . '</b>. Se sumaron <b>$' . number_format($amount, 2) . ' USD</b> a tu saldo a favor.</p>'
        . ve_mail_button(ve_referrer_url($r), 'Ver mi saldo')), VE_NOTIFY_EMAIL);
}

function ve_ref_send_access(array $r): bool {
    return ve_send_mail($r['email'], 'Tu código de referido — Alquimia Digital Venezuela', ve_mail_html(
        '<p>Tu código de referido es <b style="font-size:18px">' . h($r['code']) . '</b>.</p>'
        . '<p>Comparte este enlace: <a href="' . h(ve_referrer_link($r)) . '">' . h(ve_referrer_link($r)) . '</a><br>Tu amigo recibe <b>' . h(rtrim(rtrim(number_format(ve_ref_discount_pct(), 1), '0'), '.')) . '% de descuento</b> en su primera compra y tú ganas <b>'
        . h(rtrim(rtrim(number_format(ve_ref_commission_pct(), 1), '0'), '.')) . '%</b> de lo que pague, como saldo a favor.</p>'
        . ve_mail_button(ve_referrer_url($r), 'Ver mi saldo y cobrar')), VE_NOTIFY_EMAIL);
}

/* ═════════════════ REVENDEDORES ═════════════════ */

function ve_reseller_by_id(int $id): ?array {
    $st = ve_pdo()->prepare('SELECT * FROM ve_resellers WHERE id = :i'); $st->execute([':i' => $id]); $r = $st->fetch(); return $r ?: null;
}
/** Sesión propia de revendedores (cookie distinta a la del admin). */
function ve_rs_session(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']), 'path' => '/']);
    session_name('ve_reseller'); session_start();
}
function ve_rs_csrf(): string { if (empty($_SESSION['rs_csrf'])) $_SESSION['rs_csrf'] = bin2hex(random_bytes(16)); return $_SESSION['rs_csrf']; }
function ve_rs_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(ve_rs_csrf()) . '">'; }
function ve_rs_csrf_check(): void { if (!hash_equals($_SESSION['rs_csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Sesión expirada. Vuelve atrás y recarga la página.'); } }
/** Revendedor con sesión iniciada y aprobado (o null). */
function ve_rs_current(): ?array {
    ve_rs_session();
    $id = (int) ($_SESSION['rs_id'] ?? 0); if (!$id) return null;
    $r = ve_reseller_by_id($id);
    if (!$r || $r['status'] !== 'aprobado') { unset($_SESSION['rs_id']); return null; }
    return $r;
}

/** Precios mayoristas de las opciones activas de la tienda: [variant_id => [product, label, price_usd, retail_usd]]. */
function ve_reseller_catalog(): array {
    $out = [];
    $wh = [];
    try { foreach (ve_pdo()->query('SELECT variant_id, price_usd FROM ve_reseller_prices WHERE price_usd > 0')->fetchAll() as $r) $wh[(int) $r['variant_id']] = (float) $r['price_usd']; } catch (Throwable $e) { }
    if (!$wh) return [];
    foreach (ve_catalog() as $slug => $p) {
        if (empty($p['pid']) || !empty($p['soldout'])) continue;
        foreach ($p['variants'] as $v) {
            $vid = (int) ($v['id'] ?? 0);
            if ($vid && isset($wh[$vid]) && !empty($v['avail'])) $out[$vid] = ['pid' => (int) $p['pid'], 'product' => $p['title'], 'label' => $v['label'], 'price' => $wh[$vid], 'retail' => (float) $v['price'], 'stock' => $v['stock']];
        }
    }
    return $out;
}
/** Licencias compradas (pedidos de paquete pagados) por opción: [variant_id => ['bought'=>n,'used'=>n,'product'=>..,'label'=>..]] */
function ve_reseller_balance(int $rid): array {
    $pdo = ve_pdo(); $out = [];
    $st = $pdo->prepare("SELECT i.variant_id, MAX(i.product_title) pt, MAX(i.variant_title) vt, SUM(i.qty) n FROM ve_order_items i JOIN ve_orders o ON o.id = i.order_id
        WHERE o.reseller_id = :r AND o.kind = 'pack' AND o.status IN ('pagado','entregado') GROUP BY i.variant_id");
    $st->execute([':r' => $rid]);
    foreach ($st->fetchAll() as $r) $out[(int) $r['variant_id']] = ['bought' => (int) $r['n'], 'used' => 0, 'product' => $r['pt'], 'label' => $r['vt']];
    $st = $pdo->prepare("SELECT variant_id, COUNT(*) n FROM ve_activations WHERE reseller_id = :r AND status <> 'anulado' GROUP BY variant_id"); $st->execute([':r' => $rid]);
    foreach ($st->fetchAll() as $r) { $v = (int) $r['variant_id']; if (isset($out[$v])) $out[$v]['used'] = (int) $r['n']; }
    return $out;
}

/* ═════════════════ PROMOCIÓN (portada, pago y correos) ═════════════════ */
function ve_pct_text(float $n): string { return rtrim(rtrim(number_format($n, 1), '0'), '.'); }
function ve_reseller_min(): int { return max(0, (int) ve_setting('reseller_min_units')); }

/** Texto editable: escapa el HTML, convierte **negrita** y reemplaza {descuento}, {comision} y {minimo}. */
function ve_promo_text(string $t): string {
    $t = h($t);
    $t = preg_replace('/\*\*(.+?)\*\*/su', '<b>$1</b>', $t);
    return strtr($t, ['{descuento}' => h(ve_pct_text(ve_ref_discount_pct())), '{comision}' => h(ve_pct_text(ve_ref_commission_pct())), '{minimo}' => (string) max(1, ve_reseller_min()), '{minimo_bs}' => h(number_format(ve_ref_min_bs(), 0, ',', '.'))]);
}
/** Tarjetas de referidos y revendedores para la portada (textos editables en el panel). */
function ve_promo_cards_html(): string {
    if (ve_setting('promo_cards') !== '1') return '';
    $refOn = ve_ref_enabled() && ve_ref_discount_pct() > 0;
    $cards = '';
    if ($refOn) $cards .= '<div class="promo-card"><span class="promo-ic">🎁</span><h3>' . h(ve_setting('promo_ref_title')) . '</h3><p>' . ve_promo_text(ve_setting('promo_ref_text')) . '</p>'
        . '<a class="btn-sec" href="venezuela-referidos.php">' . h(ve_setting('promo_ref_btn')) . '</a></div>';
    $cards .= '<div class="promo-card"><span class="promo-ic">📦</span><h3>' . h(ve_setting('promo_rs_title')) . '</h3><p>' . ve_promo_text(ve_setting('promo_rs_text')) . '</p>'
        . '<a class="btn-sec" href="venezuela-revendedores.php">' . h(ve_setting('promo_rs_btn')) . '</a></div>';
    return '<section class="section"><div class="wrap"><div class="promo-grid">' . $cards . '</div></div></section>';
}

/** Bloque "recomienda" del correo de entrega (solo pedidos normales de clientes con compra confirmada). */
function ve_referral_mail_block(array $o): string {
    if (($o['kind'] ?? 'normal') !== 'normal' || !ve_ref_enabled() || ve_ref_discount_pct() <= 0) return '';
    try { $r = ve_referrer_ensure((string) $o['email'], (string) $o['name']); } catch (Throwable $e) { return ''; }
    if (!$r) return '';
    return '<div style="border:1px solid #eadfc4;border-radius:8px;padding:12px 14px;margin:14px 0"><b>🎁 Recomiéndanos y gana</b><br>Tu código: <b>' . h($r['code']) . '</b>. Tu amigo ahorra '
        . h(ve_pct_text(ve_ref_discount_pct())) . '% en su primera compra y tú ganas ' . h(ve_pct_text(ve_ref_commission_pct())) . '% como saldo a favor.<br>'
        . '<a href="' . h(ve_referrer_url($r)) . '">Ver mi panel de referidos</a></div>';
}

/** Líneas de un campo de texto (una por línea), ya con formato, para listas editables. */
function ve_promo_lines(string $t): array { $o = []; foreach (preg_split('/\R+/', trim($t)) as $l) { if (trim($l) !== '') $o[] = ve_promo_text(trim($l)); } return $o; }
