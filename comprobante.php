<?php
/**
 * SinNotario.cl — Comprobante de Pago Electrónico (Spatial Vault V2)
 * Válido como Boleta de Ventas y Servicios (Res. Ex. SII N° 176/2020 — Código 48 RCV)
 * o Comprobante de Recaudación para Factura Electrónica Afecta (DTE 33).
 * Solución: SOL-0494
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';

$pdo = Database::getInstance();

$ref = isset($_GET['ref']) ? trim((string)$_GET['ref']) : '';
$orderIdParam = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;

$order = null;
if ($ref !== '') {
    $stmt = $pdo->prepare("
        SELECT po.*,
               d.titulo AS doc_titulo, d.codigo_verificacion AS doc_codigo, d.tipo_firma AS doc_tipo_firma,
               c.razon_social AS comp_razon_social, c.rut AS comp_rut, c.giro AS comp_giro,
               c.direccion AS comp_direccion, c.comuna AS comp_comuna, c.rep_legal_email AS comp_email,
               u.nombre AS usr_nombre, u.apellido AS usr_apellido, u.email AS usr_email, u.rut AS usr_rut
        FROM payment_orders po
        LEFT JOIN documents d ON po.document_id = d.id
        LEFT JOIN companies c ON po.company_id = c.id
        LEFT JOIN users u ON po.user_id = u.id
        WHERE po.external_reference = ?
        LIMIT 1
    ");
    $stmt->execute([$ref]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($orderIdParam > 0 && (!empty($_SESSION['admin_auth']) || !empty($_SESSION['admin_logged_in']))) {
    $stmt = $pdo->prepare("
        SELECT po.*,
               d.titulo AS doc_titulo, d.codigo_verificacion AS doc_codigo, d.tipo_firma AS doc_tipo_firma,
               c.razon_social AS comp_razon_social, c.rut AS comp_rut, c.giro AS comp_giro,
               c.direccion AS comp_direccion, c.comuna AS comp_comuna, c.rep_legal_email AS comp_email,
               u.nombre AS usr_nombre, u.apellido AS usr_apellido, u.email AS usr_email, u.rut AS usr_rut
        FROM payment_orders po
        LEFT JOIN documents d ON po.document_id = d.id
        LEFT JOIN companies c ON po.company_id = c.id
        LEFT JOIN users u ON po.user_id = u.id
        WHERE po.id = ?
        LIMIT 1
    ");
    $stmt->execute([$orderIdParam]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Configuraciones del Emisor
$stmtSys = $pdo->query("SELECT key, value FROM system_settings WHERE key IN ('dte_emisor_rut', 'dte_emisor_razon_social')");
$sysCfg = $stmtSys ? $stmtSys->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$emisorRazon = $sysCfg['dte_emisor_razon_social'] ?? 'Keystone Advisors SpA';
$emisorRut = $sysCfg['dte_emisor_rut'] ?? '78.089.686-8';

// Resolver datos de la orden si existe
$isPaid = false;
$isFactura = false;
$mpPaymentId = '';
$montoTotal = 0;
$montoNeto = 0;
$montoIva = 0;
$conceptoTitulo = '';
$conceptoSub = '';
$clienteNombre = 'Cliente SinNotario.cl';
$clienteRut = '—';
$clienteEmail = '—';
$clienteGiroDir = '';
$fechaPago = '';
$gatewayLabel = 'Mercado Pago Chile';

if ($order) {
    $isPaid = in_array(strtoupper((string)$order['estado']), ['PAGADO', 'APROBADO', 'CONCILIADO'], true);
    $isFactura = strtolower((string)($order['billing_doc_type'] ?? 'boleta')) === 'factura';
    $mpPaymentId = trim((string)($order['mp_payment_id'] ?? ''));
    $montoTotal = (int)($order['monto_total'] ?? 0);
    $montoNeto = (int)($order['monto_neto'] ?: round($montoTotal / 1.19));
    $montoIva = max(0, $montoTotal - $montoNeto);
    $fechaPago = !empty($order['updated_at']) ? $order['updated_at'] : ($order['created_at'] ?? date('Y-m-d H:i:s'));
    $gatewayLabel = strtoupper((string)($order['gateway'] ?? 'MERCADO_PAGO')) === 'KHIPU' ? 'Khipu (Transferencia Electrónica)' : 'Mercado Pago Chile (Pago Electrónico)';

    $packLabels = [
        'PACK_FES_10'  => 'Bolsa Corporativa 10 Firmas Electrónicas Simples (FES)',
        'PACK_FES_50'  => 'Bolsa Corporativa 50 Firmas Electrónicas Simples (FES)',
        'PACK_FES_200' => 'Bolsa Corporativa 200 Firmas Electrónicas Simples (FES)',
        'PACK_FES_500' => 'Bolsa Corporativa 500 Firmas Electrónicas Simples (FES)',
        'PACK_FEA_10'  => 'Bolsa Corporativa 10 Firmas Avanzadas ClaveÚnica (FEA)',
        'PACK_FEA_50'  => 'Bolsa Corporativa 50 Firmas Avanzadas ClaveÚnica (FEA)',
        'PACK_FEA_200' => 'Bolsa Corporativa 200 Firmas Avanzadas ClaveÚnica (FEA)',
        'PACK_FEA_500' => 'Bolsa Corporativa 500 Firmas Avanzadas ClaveÚnica (FEA)',
    ];

    if (($order['payment_type'] ?? '') === 'B2B_PACK') {
        $pk = (string)($order['pack_key'] ?? '');
        $conceptoTitulo = $packLabels[$pk] ?? "Recarga Bolsa Corporativa de Firmas ({$pk})";
        $conceptoSub = 'Modalidad Prepago Corporativo B2B — Certificación Ley N° 19.799';
    } else {
        $docTit = trim((string)($order['doc_titulo'] ?? 'Documento Legal Digital'));
        $docCod = trim((string)($order['doc_codigo'] ?? ''));
        $conceptoTitulo = "Certificación y Firma Electrónica: {$docTit}";
        $conceptoSub = ($docCod !== '' ? "Folio Criptográfico: {$docCod} • " : '') . 'Custodia en Bóveda Digital Ley N° 19.799';
    }

    // Resolver identificación del cliente/receptor
    if (!empty($order['billing_razon_social'])) {
        $clienteNombre = $order['billing_razon_social'];
    } elseif (!empty($order['comp_razon_social'])) {
        $clienteNombre = $order['comp_razon_social'];
    } elseif (!empty($order['usr_nombre']) || !empty($order['usr_apellido'])) {
        $clienteNombre = trim(($order['usr_nombre'] ?? '') . ' ' . ($order['usr_apellido'] ?? ''));
    } elseif (!empty($order['document_id'])) {
        $stSig = $pdo->prepare("SELECT nombre_completo, rut, email FROM document_signers WHERE document_id = ? ORDER BY id ASC LIMIT 1");
        $stSig->execute([$order['document_id']]);
        $firstSig = $stSig->fetch(PDO::FETCH_ASSOC);
        if ($firstSig) {
            if (!empty($firstSig['nombre_completo'])) $clienteNombre = $firstSig['nombre_completo'];
            if (!empty($firstSig['rut'])) $clienteRut = $firstSig['rut'];
            if (!empty($firstSig['email'])) $clienteEmail = $firstSig['email'];
        }
    }

    if (!empty($order['billing_rut'])) $clienteRut = $order['billing_rut'];
    elseif ($clienteRut === '—' && !empty($order['comp_rut'])) $clienteRut = $order['comp_rut'];
    elseif ($clienteRut === '—' && !empty($order['usr_rut'])) $clienteRut = $order['usr_rut'];

    if (!empty($order['billing_email'])) $clienteEmail = $order['billing_email'];
    elseif ($clienteEmail === '—' && !empty($order['usr_email'])) $clienteEmail = $order['usr_email'];
    elseif ($clienteEmail === '—' && !empty($order['comp_email'])) $clienteEmail = $order['comp_email'];

    if ($isFactura) {
        $parts = array_filter([
            $order['billing_giro'] ?? ($order['comp_giro'] ?? ''),
            $order['billing_direccion'] ?? ($order['comp_direccion'] ?? ''),
            $order['billing_comuna'] ?? ($order['comp_comuna'] ?? '')
        ]);
        $clienteGiroDir = implode(' • ', $parts);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante de Pago Electrónico <?= $order ? '— ' . htmlspecialchars($mpPaymentId ?: $order['external_reference']) : '' ?> | SinNotario.cl</title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="assets/logos/cropped-sinnotario-logo2-32x32.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vault-bg: #030816;
            --vault-card: rgba(7, 17, 38, 0.88);
            --vault-border: rgba(186, 230, 253, 0.22);
            --vault-sky: #38BDF8;
            --vault-emerald: #34D399;
            --font-display: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
        }
        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            padding: 0;
            min-height: 100vh;
            background-color: var(--vault-bg);
            color: #F8FAFC;
            font-family: var(--font-sans);
        }
        .sn-vault-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background:
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.16) 0%, transparent 65%),
                radial-gradient(ellipse 55% 55% at 100% 55%, rgba(52, 211, 153, 0.10) 0%, transparent 60%),
                linear-gradient(180deg, #030816 0%, #050E24 50%, #020611 100%);
        }
        .sn-wrap {
            position: relative;
            z-index: 1;
            max-width: 780px;
            margin: 0 auto;
            padding: 2.25rem 1.25rem 3.5rem;
        }
        .sn-topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
            gap: 0.75rem;
        }
        .sn-brand {
            font-family: var(--font-display);
            font-weight: 900;
            font-size: 1.45rem;
            letter-spacing: -0.03em;
            color: #FFFFFF;
            text-decoration: none;
        }
        .sn-brand span { color: var(--vault-sky); }
        .sn-actions {
            display: flex;
            gap: 0.65rem;
            flex-wrap: wrap;
        }
        .sn-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.62rem 1.15rem;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.86rem;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid rgba(186, 230, 253, 0.26);
            background: rgba(15, 23, 42, 0.75);
            color: #E2E8F0;
            transition: all 0.18s ease;
        }
        .sn-btn:hover { border-color: var(--vault-sky); color: #FFFFFF; }
        .sn-btn-primary {
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            border: none;
            color: #FFFFFF;
            box-shadow: 0 8px 24px rgba(16, 185, 129, 0.25);
        }
        .sn-voucher-card {
            background: var(--vault-card);
            border: 1px solid var(--vault-border);
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 25px 60px rgba(0, 0, 0, 0.55);
            backdrop-filter: blur(18px);
        }
        .sn-voucher-header {
            padding: 1.85rem 2rem;
            background: linear-gradient(135deg, rgba(14, 165, 233, 0.14) 0%, rgba(16, 185, 129, 0.10) 100%);
            border-bottom: 1px solid rgba(186, 230, 253, 0.16);
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 1.25rem;
        }
        .sn-sii-stamp {
            border: 2px solid <?= $isFactura ? '#38BDF8' : '#34D399' ?>;
            background: rgba(3, 8, 22, 0.75);
            border-radius: 12px;
            padding: 0.85rem 1.15rem;
            text-align: center;
            min-width: 245px;
        }
        .sn-sii-stamp .rut {
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.88rem;
            color: <?= $isFactura ? '#7DD3FC' : '#6EE7B7' ?>;
            letter-spacing: 0.04em;
        }
        .sn-sii-stamp .tipo {
            font-family: var(--font-display);
            font-weight: 900;
            font-size: 0.82rem;
            color: #FFFFFF;
            margin: 4px 0;
            text-transform: uppercase;
            line-height: 1.3;
        }
        .sn-sii-stamp .op {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-weight: 800;
            font-size: 0.95rem;
            color: <?= $isFactura ? '#38BDF8' : '#34D399' ?>;
        }
        .sn-voucher-body { padding: 1.85rem 2rem; }
        .sn-grid-2 {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .sn-box {
            background: rgba(3, 8, 22, 0.65);
            border: 1px solid rgba(148, 163, 184, 0.18);
            border-radius: 12px;
            padding: 1rem 1.15rem;
        }
        .sn-box-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #94A3B8;
            font-weight: 700;
            margin-bottom: 0.35rem;
        }
        .sn-box-val {
            font-size: 0.94rem;
            font-weight: 700;
            color: #F8FAFC;
            line-height: 1.45;
        }
        .sn-box-sub {
            font-size: 0.8rem;
            color: #94A3B8;
            margin-top: 3px;
        }
        .sn-table {
            width: 100%;
            border-collapse: collapse;
            margin: 1.25rem 0;
        }
        .sn-table th {
            text-align: left;
            font-size: 0.74rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #94A3B8;
            padding: 0.75rem 0.9rem;
            background: rgba(15, 23, 42, 0.7);
            border-bottom: 1px solid rgba(148, 163, 184, 0.2);
        }
        .sn-table td {
            padding: 1rem 0.9rem;
            border-bottom: 1px solid rgba(148, 163, 184, 0.14);
            font-size: 0.92rem;
        }
        .sn-totals {
            margin-left: auto;
            max-width: 310px;
            background: rgba(3, 8, 22, 0.75);
            border: 1px solid rgba(186, 230, 253, 0.2);
            border-radius: 12px;
            padding: 1rem 1.2rem;
        }
        .sn-tot-row {
            display: flex;
            justify-content: space-between;
            font-size: 0.86rem;
            color: #CBD5E1;
            margin-bottom: 0.45rem;
        }
        .sn-tot-row.grand {
            border-top: 1px solid rgba(186, 230, 253, 0.2);
            padding-top: 0.6rem;
            margin-top: 0.55rem;
            margin-bottom: 0;
            font-family: var(--font-display);
            font-size: 1.15rem;
            font-weight: 900;
            color: #FFFFFF;
        }
        .sn-tot-row.grand span:last-child { color: var(--vault-emerald); }
        .sn-legal-notice {
            margin-top: 1.6rem;
            padding: 1.1rem 1.25rem;
            border-radius: 12px;
            background: <?= $isFactura ? 'rgba(56, 189, 248, 0.10)' : 'rgba(16, 185, 129, 0.10)' ?>;
            border: 1px solid <?= $isFactura ? 'rgba(56, 189, 248, 0.32)' : 'rgba(52, 211, 153, 0.32)' ?>;
            font-size: 0.82rem;
            line-height: 1.55;
            color: #E2E8F0;
        }
        .sn-footer {
            padding: 1.1rem 2rem;
            background: rgba(2, 6, 17, 0.8);
            border-top: 1px solid rgba(148, 163, 184, 0.14);
            font-size: 0.76rem;
            color: #94A3B8;
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.5rem;
        }

        /* Modo Impresión Limpio en Papel Blanco — Calibrado a 1 Sola Página (SOL-0500) */
        @page {
            size: auto;
            margin: 10mm 12mm;
        }
        @media print {
            html, body {
                background: #FFFFFF !important;
                color: #0F172A !important;
                min-height: auto !important;
                height: auto !important;
                margin: 0 !important;
                padding: 0 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .sn-vault-backdrop, .sn-topbar { display: none !important; }
            .sn-wrap {
                padding: 0 !important;
                margin: 0 auto !important;
                max-width: 100% !important;
            }
            .sn-voucher-card {
                background: #FFFFFF !important;
                border: 1.5px solid #CBD5E1 !important;
                border-radius: 14px !important;
                box-shadow: none !important;
                backdrop-filter: none !important;
                color: #0F172A !important;
                break-inside: avoid !important;
                page-break-inside: avoid !important;
            }
            .sn-voucher-header {
                background: #F8FAFC !important;
                border-bottom: 2px solid #0F172A !important;
                padding: 1.15rem 1.45rem !important;
                gap: 0.85rem !important;
            }
            .sn-header-brand { color: #0F172A !important; font-size: 1.25rem !important; }
            .sn-header-brand span { color: #0284C7 !important; }
            .sn-header-emisor { color: #1E293B !important; }
            .sn-header-meta { color: #475569 !important; }
            .sn-voucher-header h1, .sn-box-val, .sn-table td, .sn-tot-row.grand, .sn-item-title, .sn-tx-date strong {
                color: #0F172A !important;
            }
            .sn-tot-row.grand span:last-child { color: #047857 !important; }
            .sn-sii-stamp {
                background: #FFFFFF !important;
                border-color: #0F172A !important;
                padding: 0.6rem 0.9rem !important;
                min-width: 225px !important;
            }
            .sn-sii-stamp .rut, .sn-sii-stamp .tipo, .sn-sii-stamp .op { color: #0F172A !important; }
            .sn-voucher-body { padding: 1.15rem 1.45rem !important; }
            .sn-status-row { margin-bottom: 0.85rem !important; }
            .sn-status-pill {
                background: #ECFDF5 !important;
                color: #047857 !important;
                border-color: #10B981 !important;
            }
            .sn-tx-date { color: #475569 !important; }
            .sn-grid-2 {
                grid-template-columns: 1fr 1fr !important;
                gap: 0.75rem !important;
                margin-bottom: 0.9rem !important;
            }
            .sn-box {
                background: #F8FAFC !important;
                border-color: #CBD5E1 !important;
                padding: 0.72rem 0.9rem !important;
            }
            .sn-box-sub strong { color: #047857 !important; }
            .sn-table { margin: 0.75rem 0 !important; }
            .sn-table th {
                color: #334155 !important;
                background: #F1F5F9 !important;
                padding: 0.5rem 0.75rem !important;
                border-bottom: 1px solid #CBD5E1 !important;
            }
            .sn-table td {
                padding: 0.65rem 0.75rem !important;
                border-bottom: 1px solid #E2E8F0 !important;
            }
            .sn-item-sub { color: #475569 !important; }
            .sn-totals {
                background: #F8FAFC !important;
                border-color: #CBD5E1 !important;
                padding: 0.7rem 0.95rem !important;
                max-width: 290px !important;
            }
            .sn-tot-row { margin-bottom: 0.3rem !important; font-size: 0.82rem !important; }
            .sn-tot-row.grand { padding-top: 0.45rem !important; margin-top: 0.4rem !important; font-size: 1.05rem !important; }
            .sn-box-label, .sn-box-sub, .sn-tot-row { color: #475569 !important; }
            .sn-legal-notice {
                margin-top: 0.9rem !important;
                padding: 0.75rem 0.95rem !important;
                background: #F8FAFC !important;
                border-color: #94A3B8 !important;
                color: #1E293B !important;
                font-size: 0.76rem !important;
                line-height: 1.42 !important;
            }
            .sn-footer {
                padding: 0.65rem 1.45rem !important;
                background: #F8FAFC !important;
                color: #475569 !important;
                border-top: 1px solid #CBD5E1 !important;
                font-size: 0.72rem !important;
            }
        }
    </style>
<?php
$compScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$compHost = $_SERVER['HTTP_HOST'] ?? 'sinnotario.cl';
$compBaseUrl = $compScheme . '://' . $compHost;
?>
    <meta property="og:type" content="website">
    <meta property="og:title" content="Comprobante Electrónico SII | SinNotario.cl">
    <meta property="og:description" content="Comprobante de pago electrónico y respaldo tributario emitido en SinNotario.cl.">
    <meta property="og:image" content="<?= htmlspecialchars($compBaseUrl) ?>/assets/logos/sinnotario-og-banner.png">
    <meta property="og:image:secure_url" content="<?= htmlspecialchars($compBaseUrl) ?>/assets/logos/sinnotario-og-banner.png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
</head>
<body>
    <div class="sn-vault-backdrop"></div>
    <div class="sn-wrap">
        <div class="sn-topbar">
            <a href="/" class="sn-brand">Sin<span>Notario</span>.cl</a>
            <div class="sn-actions">
                <?php if ($order && !empty($order['doc_codigo'])): ?>
                    <a href="firmar.php?code=<?= urlencode($order['doc_codigo']) ?>" class="sn-btn">
                        <i class="fas fa-file-signature"></i> Ir al Documento
                    </a>
                <?php elseif ($order && ($order['payment_type'] ?? '') === 'B2B_PACK'): ?>
                    <a href="empresas.php" class="sn-btn">
                        <i class="fas fa-building"></i> Volver al Panel Empresas
                    </a>
                <?php endif; ?>
                <?php if ($order && $isPaid): ?>
                    <button type="button" onclick="window.print()" class="sn-btn sn-btn-primary">
                        <i class="fas fa-print"></i> Imprimir / Guardar PDF
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$order): ?>
            <div class="sn-voucher-card" style="padding: 3rem 2rem; text-align: center;">
                <i class="fas fa-receipt" style="font-size: 2.6rem; color: #38BDF8; margin-bottom: 1rem;"></i>
                <h2 style="font-family: var(--font-display); margin: 0 0 0.5rem;">Comprobante no encontrado</h2>
                <p style="color: #94A3B8; font-size: 0.92rem; margin: 0;">Verifica el enlace de tu correo de confirmación o ingresa a tu cuenta en SinNotario.cl.</p>
            </div>
        <?php else: ?>
            <div class="sn-voucher-card">
                <div class="sn-voucher-header">
                    <div>
                        <div class="sn-header-brand" style="font-family: var(--font-display); font-size: 1.35rem; font-weight: 900; color: #FFFFFF; letter-spacing: -0.02em;">
                            Sin<span style="color: #38BDF8;">Notario</span>.cl
                        </div>
                        <div class="sn-header-emisor" style="font-size: 0.9rem; font-weight: 700; color: #E2E8F0; margin-top: 4px;">
                            <?= htmlspecialchars($emisorRazon) ?>
                        </div>
                        <div class="sn-header-meta" style="font-size: 0.8rem; color: #94A3B8; margin-top: 2px;">
                            Servicios Tecnológicos LegalTech y Certificación Digital Ley N° 19.799<br>
                            Santiago de Chile &bull; contacto@sinnotario.cl
                        </div>
                    </div>

                    <div class="sn-sii-stamp">
                        <div class="rut">R.U.T.: <?= htmlspecialchars($emisorRut) ?></div>
                        <div class="tipo">
                            <?php if ($isFactura): ?>
                                Comprobante de Pago Electrónico<br>(Solicitud Factura DTE 33)
                            <?php else: ?>
                                Comprobante de Pago Electrónico<br>(Voucher Válido como Boleta)
                            <?php endif; ?>
                        </div>
                        <div class="op">
                            <?php if ($mpPaymentId !== ''): ?>
                                OP. MP N° <?= htmlspecialchars($mpPaymentId) ?>
                            <?php else: ?>
                                REF: <?= htmlspecialchars($order['external_reference']) ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="sn-voucher-body">
                    <div class="sn-status-row" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1.35rem;">
                        <div>
                            <span class="sn-status-pill" style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: 0.76rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; <?= $isPaid ? 'background: rgba(16, 185, 129, 0.16); color: #34D399; border: 1px solid rgba(52, 211, 153, 0.35);' : 'background: rgba(245, 158, 11, 0.16); color: #FBBF24; border: 1px solid rgba(251, 191, 36, 0.35);' ?>">
                                <i class="fas <?= $isPaid ? 'fa-check-circle' : 'fa-clock' ?>"></i>
                                <?= $isPaid ? 'Pago Electrónico Acreditado' : 'Estado: ' . htmlspecialchars($order['estado']) ?>
                            </span>
                        </div>
                        <div class="sn-tx-date" style="font-size: 0.82rem; color: #94A3B8;">
                            Fecha de Transacción: <strong style="color: #E2E8F0;"><?= htmlspecialchars($fechaPago) ?> UTC</strong>
                        </div>
                    </div>

                    <div class="sn-grid-2">
                        <div class="sn-box">
                            <div class="sn-box-label">Titular / Pagador</div>
                            <div class="sn-box-val"><?= htmlspecialchars($clienteNombre) ?></div>
                            <div class="sn-box-sub">
                                RUT: <?= htmlspecialchars($clienteRut) ?> &bull; <?= htmlspecialchars($clienteEmail) ?>
                                <?php if ($clienteGiroDir !== ''): ?>
                                    <br><?= htmlspecialchars($clienteGiroDir) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="sn-box">
                            <div class="sn-box-label">Trazabilidad de Pasarela Electrónica</div>
                            <div class="sn-box-val"><?= htmlspecialchars($gatewayLabel) ?></div>
                            <div class="sn-box-sub">
                                N° Operación Mercado Pago: <strong style="color: #34D399; font-family: monospace;"><?= htmlspecialchars($mpPaymentId !== '' ? $mpPaymentId : 'En sincronización') ?></strong><br>
                                Orden Interna: <span style="font-family: monospace;"><?= htmlspecialchars($order['external_reference']) ?></span>
                            </div>
                        </div>
                    </div>

                    <table class="sn-table">
                        <thead>
                            <tr>
                                <th>Descripción del Servicio Digital</th>
                                <th style="text-align: center; width: 80px;">Cant.</th>
                                <th style="text-align: right; width: 140px;">Total CLP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>
                                    <div class="sn-item-title" style="font-weight: 700; color: #FFFFFF;"><?= htmlspecialchars($conceptoTitulo) ?></div>
                                    <div class="sn-item-sub" style="font-size: 0.8rem; color: #94A3B8; margin-top: 3px;"><?= htmlspecialchars($conceptoSub) ?></div>
                                </td>
                                <td style="text-align: center; font-weight: 600;">1</td>
                                <td style="text-align: right; font-weight: 800; font-family: monospace; font-size: 0.98rem;">
                                    $<?= number_format($montoTotal, 0, ',', '.') ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="sn-totals">
                        <div class="sn-tot-row">
                            <span>Monto Neto Afecto:</span>
                            <span style="font-family: monospace;">$<?= number_format($montoNeto, 0, ',', '.') ?> CLP</span>
                        </div>
                        <div class="sn-tot-row">
                            <span>I.V.A. (19%):</span>
                            <span style="font-family: monospace;">$<?= number_format($montoIva, 0, ',', '.') ?> CLP</span>
                        </div>
                        <div class="sn-tot-row grand">
                            <span>Total Pagado:</span>
                            <span style="font-family: monospace;">$<?= number_format($montoTotal, 0, ',', '.') ?> CLP</span>
                        </div>
                    </div>

                    <div class="sn-legal-notice">
                        <?php if ($isFactura): ?>
                            <?php if (($order['dte_status'] ?? '') === 'EMITTED' && !empty($order['dte_folio'])): ?>
                                <strong><i class="fas fa-file-invoice-dollar" style="color: #38BDF8;"></i> FACTURA ELECTRÓNICA SII EMITIDA (DTE 33 — FOLIO N° <?= htmlspecialchars($order['dte_folio']) ?>):</strong><br>
                                Este comprobante respalda el pago electrónico (Operación Mercado Pago N° <strong><?= htmlspecialchars($mpPaymentId ?: $order['external_reference']) ?></strong>) asociado a la Factura Electrónica Afecta Folio N° <strong><?= htmlspecialchars($order['dte_folio']) ?></strong> emitida ante el Servicio de Impuestos Internos a nombre de <strong><?= htmlspecialchars($clienteNombre) ?></strong> (RUT <?= htmlspecialchars($clienteRut) ?>).
                            <?php else: ?>
                                <strong><i class="fas fa-file-invoice-dollar" style="color: #38BDF8;"></i> COMPROBANTE DE PAGO ELECTRÓNICO — SOLICITUD DE FACTURA AFECTA (DTE 33):</strong><br>
                                Este documento certifica la recepción conforme de su pago electrónico vía Mercado Pago (Operación N° <strong><?= htmlspecialchars($mpPaymentId ?: $order['external_reference']) ?></strong>). La <strong>Factura Electrónica Afecta (Código 33 SII)</strong> solicitada para el RUT <strong><?= htmlspecialchars($clienteRut) ?></strong> (<?= htmlspecialchars($clienteNombre) ?>) es emitida directamente a través del portal del Servicio de Impuestos Internos y despachada a <strong><?= htmlspecialchars($clienteEmail) ?></strong>.
                                <div style="margin-top: 6px; padding-top: 6px; border-top: 1px dashed rgba(148,163,184,0.35); color: #F59E0B; font-size: 0.78rem;">
                                    <strong>Nota de Cierre Tributario:</strong> Todas las compras con solicitud de factura realizadas desde el <strong>día 27 de cada mes</strong> serán emitidas con fecha del <strong>mes siguiente</strong>.
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <strong><i class="fas fa-shield-alt" style="color: #34D399;"></i> VALIDEZ TRIBUTARIA SII — VOUCHER VÁLIDO COMO BOLETA DE VENTAS Y SERVICIOS:</strong><br>
                            De conformidad con la <strong>Resolución Exenta SII N° 176 del 31 de diciembre de 2020</strong> (modalidad <em>"No emito Boleta de Ventas y Servicios cuando recibo un pago electrónico"</em>), el comprobante de pago electrónico procesado por <strong>Mercado Pago Chile</strong> bajo el <strong>N° de Operación <?= htmlspecialchars($mpPaymentId ?: $order['external_reference']) ?></strong> reemplaza legalmente a la Boleta de Ventas y Servicios Electrónica y es informado automáticamente al Servicio de Impuestos Internos (Código 48 RCV).
                        <?php endif; ?>
                    </div>
                </div>

                <div class="sn-footer">
                    <span>SinNotario.cl &bull; <?= htmlspecialchars($emisorRazon) ?> (RUT <?= htmlspecialchars($emisorRut) ?>)</span>
                    <span>Orden #<?= (int)$order['id'] ?> &bull; Generado desde Bóveda Criptográfica</span>
                </div>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
