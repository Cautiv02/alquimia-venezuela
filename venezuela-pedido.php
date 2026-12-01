<?php
/**
 * venezuela-pedido.php — convierte el carrito en un pedido (POST desde venezuela-carrito.php).
 * Varios productos, un solo pago. Precios, stock y tasa se leen SIEMPRE del servidor (nunca del navegador).
 * Crea el pedido "pendiente", reserva el stock, avisa al admin, envía los datos de pago al cliente
 * y lo lleva a venezuela-pago.php para subir su comprobante.
 */
require_once __DIR__ . '/venezuela-data.php';

function ve_order_fail(string $msg): void {
    header('Location: venezuela-carrito.php?error=' . urlencode($msg));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: venezuela-carrito.php'); exit; }
if (!empty($_POST['website'])) { http_response_code(204); exit; } // campo trampa para bots
if (!ve_db_ready()) ve_order_fail('La tienda está en mantenimiento. Escríbenos por WhatsApp y te atendemos.');

$cartData = ve_cart_lines();
$lines = $cartData['lines']; $totalUsd = $cartData['total'];
if (!$lines) ve_order_fail('Tu carrito está vacío o los productos ya no están disponibles.');

$method = (string) ($_POST['method'] ?? '');
if (!ve_method_enabled($method)) ve_order_fail('Elige un medio de pago disponible.');
$name  = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')), 0, 120));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$phone = trim(mb_substr((string) ($_POST['phone'] ?? ''), 0, 40));
if (mb_strlen($name) < 2) ve_order_fail('Escribe tu nombre.');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) ve_order_fail('Escribe un correo válido: ahí te enviamos los datos de pago y tus licencias.');
if (ve_phone_intl($phone) === '') ve_order_fail('Escribe tu número de WhatsApp (ej. 0412 5859613).');

$rate = get_bcv_rate();
if ($method === 'pagomovil' && $rate <= 0) ve_order_fail('No pudimos obtener la tasa BCV en este momento. Elige Binance o escríbenos por WhatsApp.');

$pdo = ve_pdo();
$ipHash = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (VE_SECRET !== '' ? VE_SECRET : VE_DB_PASS)), 0, 16);
// Límite sencillo contra abuso: máximo 5 pedidos pendientes por dispositivo en la última hora
$cnt = $pdo->prepare("SELECT COUNT(*) FROM ve_orders WHERE ip_hash = :h AND status = 'pendiente' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
$cnt->execute([':h' => $ipHash]);
if ((int) $cnt->fetchColumn() >= 5) ve_order_fail('Tienes varios pedidos pendientes. Págalos o espera a que venzan antes de hacer otro, o escríbenos por WhatsApp.');

// Código de referido (opcional): descuento para el amigo en su primera compra
$refCode = strtoupper(trim((string) ($_POST['ref'] ?? ''))); $discount = 0.0;
if ($refCode !== '') {
    $chk = ve_ref_check($refCode, $email, $phone, $ipHash);
    if ($chk['ok']) $discount = round($totalUsd * ve_ref_discount_pct() / 100, 2);
    else { $refCode = ''; if ($chk['msg'] !== '') ve_order_fail($chk['msg'] . ' Quita el código para continuar con tu pedido.'); }
}

try {
    $made = ve_create_order($lines, ['method' => $method, 'name' => $name, 'email' => $email, 'phone' => $phone, 'rate' => $rate, 'ip_hash' => $ipHash,
        'kind' => 'normal', 'ref_code' => $refCode, 'discount_usd' => $discount]);
    $orderId = $made['id']; $code = $made['code'];
} catch (Throwable $e) {
    error_log('[ve] crear pedido: ' . $e->getMessage());
    $msg = $e->getMessage();
    ve_order_fail(strpos($msg, 'agotado:') === 0 ? 'Se acaba de agotar: ' . substr($msg, 8) . '. Ajusta tu carrito e inténtalo de nuevo.'
        : 'No pudimos crear tu pedido. Inténtalo de nuevo en unos minutos o escríbenos por WhatsApp.');
}

ve_cart_save([]); // el carrito ya se convirtió en pedido
$order = ve_order_by_id($orderId);
ve_notify('venta', 'Nuevo pedido ' . $order['order_number'] . ' — ' . ve_items_text(ve_order_items($order)) . ' — ' . ve_method_label($method) . ' — ' . ve_order_total_text($order) . ' — ' . $order['name'], $orderId);
ve_mail_order_created($order);

header('Location: venezuela-pago.php?c=' . urlencode($code));
exit;
