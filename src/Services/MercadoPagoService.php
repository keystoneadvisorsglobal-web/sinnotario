<?php
/**
 * Servicio de Integración con Mercado Pago Chile (Checkout Pro)
 * SinNotario.cl - Keystone Advisors SpA
 */

require_once __DIR__ . '/../../database/Database.php';

class MercadoPagoService {
    private string $accessToken;
    private string $publicKey;
    private bool $isSandbox;
    private string $sandboxBuyerEmail;

    public function __construct() {
        $pdo = Database::getInstance();
        $stmt = $pdo->query("SELECT key, value FROM system_settings WHERE key LIKE 'mp_%'");
        $settings = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];

        $this->isSandbox = ($settings['mp_mode'] ?? 'production') === 'sandbox';
        $this->enabled = ($settings['mp_enabled'] ?? '1') === '1';
        $this->sandboxBuyerEmail = trim($settings['mp_sandbox_buyer_email'] ?? 'test_user_8484486429645028104@testuser.com');

        // Selección inteligente según ambiente activo
        if ($this->isSandbox) {
            $this->accessToken = trim($settings['mp_access_token_sandbox'] ?? ($settings['mp_access_token'] ?? (getenv('MP_ACCESS_TOKEN_SANDBOX') ?: getenv('MP_ACCESS_TOKEN') ?: '')));
            $this->publicKey = trim($settings['mp_public_key_sandbox'] ?? ($settings['mp_public_key'] ?? (getenv('MP_PUBLIC_KEY_SANDBOX') ?: getenv('MP_PUBLIC_KEY') ?: '')));
        } else {
            $this->accessToken = trim($settings['mp_access_token_production'] ?? ($settings['mp_access_token'] ?? (getenv('MP_ACCESS_TOKEN_PROD') ?: getenv('MP_ACCESS_TOKEN') ?: '')));
            $this->publicKey = trim($settings['mp_public_key_production'] ?? ($settings['mp_public_key'] ?? (getenv('MP_PUBLIC_KEY_PROD') ?: getenv('MP_PUBLIC_KEY') ?: '')));
        }
    }

    private bool $enabled;

    public function isConfigured(): bool {
        return $this->enabled && !empty($this->accessToken);
    }

    public function isEnabled(): bool {
        return $this->enabled;
    }

    public function getPublicKey(): string {
        return $this->publicKey;
    }

    /**
     * En modo Sandbox de Mercado Pago, evita enviar correos de cuentas reales en payer.email
     * (que provocan el bloqueo "Una de las partes con la que intentas hacer el pago es de prueba"),
     * sustituyéndolo solo hacia la pasarela por un Comprador de Prueba MLC (@testuser.com) oficial,
     * mientras SinNotario conserva el email real en BD para enviar comprobantes y enlaces de firma (SOL-0498).
     */
    private function resolveGatewayPayerEmail(string $realEmail): string {
        $clean = trim($realEmail);
        if (!$this->isSandbox) {
            return $clean !== '' ? $clean : 'contacto@sinnotario.cl';
        }
        if ($clean !== '' && substr(strtolower($clean), -13) === '@testuser.com') {
            return $clean;
        }
        return $this->sandboxBuyerEmail ?: 'test_user_8484486429645028104@testuser.com';
    }

    /**
     * Resuelve dinámicamente la URL base según el ambiente activo (DEV, QA o PROD - SOL-0494)
     */
    public static function resolveSiteUrl(): string {
        if (class_exists('AppUrl')) {
            return rtrim(AppUrl::getBaseUrl(), '/');
        }
        if (!empty($_SERVER['HTTP_HOST'])) {
            $host = strtolower(trim($_SERVER['HTTP_HOST']));
            $allowed = ['sinnotario.cl', 'www.sinnotario.cl', 'qa.sinnotario.cl', 'dev.sinnotario.cl'];
            if (in_array($host, $allowed, true)) {
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443;
                return ($isHttps ? 'https://' : 'http://') . $host;
            }
        }
        return rtrim(getenv('APP_URL') ?: 'https://sinnotario.cl', '/');
    }

    /**
     * Consulta el estado y detalle de un pago en la API v1 de Mercado Pago
     */
    public function getPayment(int $paymentId): array {
        $res = $this->request("/v1/payments/{$paymentId}", 'GET');
        if (!$res['success']) {
            throw new Exception("Error consultando pago #{$paymentId} en Mercado Pago: " . ($res['error'] ?? 'Desconocido'));
        }
        return $res['data'] ?? [];
    }

    /**
     * Consulta y sincroniza el estado de una Orden en Orders API (/v1/orders/{id})
     * Implementa la buena práctica de Backup de Notificaciones ante eventual retraso del Webhook
     */
    public function getOrder(string $orderId): array {
        $res = $this->request("/v1/orders/{$orderId}", 'GET');
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'No se pudo obtener la orden'];
        }
        return ['success' => true, 'data' => $res['data'] ?? []];
    }

    /**
     * Busca pagos recientes en la API de Mercado Pago
     */
    public function searchPayments(int $limit = 50, string $sort = 'date_created', string $criteria = 'desc'): array {
        $endpoint = "/v1/payments/search?sort={$sort}&criteria={$criteria}&limit={$limit}";
        $res = $this->request($endpoint, 'GET');
        if (!$res['success']) {
            return ['success' => false, 'error' => $res['error'] ?? 'Error al buscar pagos en Mercado Pago'];
        }
        return ['success' => true, 'results' => $res['data']['results'] ?? []];
    }

    /**
     * Sincroniza y concilia automáticamente pagos de SinNotario contra la API de Mercado Pago (SOL-0348)
     */
    public static function syncAndReconcileWithMercadoPago(int $limit = 50): array {
        $pdo = Database::getInstance();
        $mp = new self();
        if (!$mp->isConfigured()) {
            return ['success' => false, 'error' => 'Mercado Pago no está configurado. Ingrese el Access Token en Pasarelas & Integraciones.'];
        }

        $search = $mp->searchPayments($limit);
        if (!$search['success']) {
            return ['success' => false, 'error' => $search['error']];
        }

        $results = $search['results'] ?? [];
        $reconciledCount = 0;
        $creditedCount = 0;
        $details = [];

        foreach ($results as $p) {
            $extRef = trim($p['external_reference'] ?? '');
            $payId = (string)($p['id'] ?? '');
            $status = $p['status'] ?? '';
            $statusDetail = $p['status_detail'] ?? '';

            if (empty($extRef) || $status !== 'approved') {
                continue;
            }

            // Buscar la orden correspondiente en SinNotario
            $stmt = $pdo->prepare("SELECT * FROM payment_orders WHERE external_reference = ?");
            $stmt->execute([$extRef]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                continue;
            }

            // Si estaba pendiente, procesar la acreditación primero
            if ($order['estado'] === 'PENDIENTE') {
                try {
                    self::processApprovedPayment($extRef, $payId, $p);
                    $creditedCount++;
                } catch (\Throwable $eProc) {
                    error_log("Error acreditando orden {$extRef} en sincronización: " . $eProc->getMessage());
                }
            }

            // Si está pagada o aprobada, conciliar con cartola bancaria de MP
            if ($order['estado'] !== 'CONCILIADO') {
                $stmtConc = $pdo->prepare("
                    UPDATE payment_orders 
                    SET estado = 'CONCILIADO', 
                        mp_payment_id = COALESCE(NULLIF(mp_payment_id, ''), ?),
                        updated_at = datetime('now') 
                    WHERE id = ?
                ");
                $stmtConc->execute([$payId, $order['id']]);
                $reconciledCount++;
                $details[] = [
                    'order_id' => $order['id'],
                    'external_reference' => $extRef,
                    'mp_payment_id' => $payId,
                    'monto' => $order['monto_total']
                ];
            }
        }

        return [
            'success' => true,
            'total_inspected' => count($results),
            'reconciled_count' => $reconciledCount,
            'credited_count' => $creditedCount,
            'details' => $details
        ];
    }

    /**
     * Petición HTTP a la API v1 de Mercado Pago
     */
    private function request(string $endpoint, string $method = 'GET', array $data = []): array {
        if (!$this->isConfigured()) {
            throw new Exception("Mercado Pago no está configurado. Ingrese el Access Token en la consola administrativa.");
        }

        $url = 'https://api.mercadopago.com' . $endpoint;
        $ch = curl_init($url);

        $headers = [
            'Authorization: Bearer ' . $this->accessToken,
            'Content-Type: application/json',
            'X-Idempotency-Key: ' . bin2hex(random_bytes(16))
        ];

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            return ['success' => false, 'error' => "Error de conexión con Mercado Pago: {$error}"];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['success' => true, 'data' => $decoded];
        }

        $msg = $decoded['message'] ?? 'Error en la API de Mercado Pago';
        return ['success' => false, 'error' => $msg, 'http_code' => $httpCode, 'raw' => $response];
    }

    /**
     * Crea una preferencia de pago para comprar una Bolsa Prepagada B2B
     */
    public function createB2BPackPreference(int $companyId, string $packKey, array $packData, array $companyData, ?int $userId = null): array {
        $externalReference = "B2B_PACK_{$companyId}_{$packKey}_" . time();
        $totalConIva = (int)round($packData['total'] * 1.19); // Valores B2B son + IVA

        $siteUrl = self::resolveSiteUrl();

        // Desglosar nombres del pagador y teléfono
        $fullName = trim($companyData['rep_legal_nombre'] ?? $companyData['razon_social'] ?? 'Representante Legal');
        $nameParts = preg_split('/\s+/', $fullName, 2);
        $firstName = $nameParts[0] ?? 'Representante';
        $lastName = $nameParts[1] ?? 'Legal';
        $cleanRut = preg_replace('/[^0-9kK]/', '', $companyData['rut'] ?? '');

        $phoneRaw = $companyData['telefono'] ?? ($companyData['rep_legal_telefono'] ?? '');
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);
        $areaCode = '56';
        $phoneNumber = '999999999';
        if (!empty($phoneDigits)) {
            if (strlen($phoneDigits) >= 9) {
                $phoneNumber = substr($phoneDigits, -9);
            } else {
                $phoneNumber = $phoneDigits;
            }
        }

        $pdo = Database::getInstance();

        // Historial del cliente para preferencias de pago
        $stmtHistory = $pdo->prepare("SELECT COUNT(*) as total_orders, MAX(created_at) as last_date FROM payment_orders WHERE company_id = ? AND estado IN ('APROBADO', 'PAGADO')");
        $stmtHistory->execute([$companyId]);
        $history = $stmtHistory->fetch(PDO::FETCH_ASSOC) ?: ['total_orders' => 0, 'last_date' => null];
        $isFirstPurchase = ((int)($history['total_orders'] ?? 0)) === 0;

        $preferenceData = [
            'items' => [
                [
                    'id' => $packKey,
                    'title' => "SinNotario - {$packData['nombre']} ({$packData['firmas']} firmas)",
                    'description' => "Bolsa prepagada de certificación digital Ley N° 19.799 para {$companyData['razon_social']}",
                    'category_id' => 'services',
                    'quantity' => 1,
                    'currency_id' => 'CLP',
                    'unit_price' => $totalConIva
                ]
            ],
            'payer' => [
                'name' => $firstName,
                'surname' => $lastName,
                'email' => $this->resolveGatewayPayerEmail((string)($companyData['rep_legal_email'] ?: ($companyData['email'] ?: 'contacto@empresa.cl'))),
                'phone' => [
                    'area_code' => $areaCode,
                    'number' => $phoneNumber
                ],
                'identification' => [
                    'type' => 'RUT',
                    'number' => $cleanRut ?: '111111111'
                ]
            ],
            'additional_info' => [
                'payer' => [
                    'is_first_purchase_online' => $isFirstPurchase,
                    'authentication_type' => 'native',
                    'registration_date' => date('Y-m-d\TH:i:s.000P', strtotime($companyData['created_at'] ?? 'now')),
                    'last_purchase' => !empty($history['last_date']) ? date('Y-m-d\TH:i:s.000P', strtotime($history['last_date'])) : null
                ]
            ],
            'back_urls' => [
                'success' => "{$siteUrl}/empresas.php?payment_status=success&external_ref={$externalReference}",
                'pending' => "{$siteUrl}/empresas.php?payment_status=pending&external_ref={$externalReference}",
                'failure' => "{$siteUrl}/empresas.php?payment_status=failure&external_ref={$externalReference}"
            ],
            'auto_return' => 'approved',
            'external_reference' => $externalReference,
            'statement_descriptor' => 'SINNOTARIO',
            'metadata' => [
                'payment_type' => 'B2B_PACK',
                'company_id' => $companyId,
                'pack_key' => $packKey,
                'firmas' => $packData['firmas'],
                'precio_neto' => $packData['total'],
                'user_id' => $userId
            ]
        ];

        // Registrar orden previa en base de datos
        $pdo = Database::getInstance();
        $validUserId = ($userId && $userId > 0) ? $userId : null;

        $stmtOrder = $pdo->prepare("
            INSERT INTO payment_orders (
                external_reference, payment_type, company_id, user_id,
                pack_key, monto_neto, monto_total, moneda, estado, metadata_json,
                billing_doc_type, billing_rut, billing_razon_social, billing_giro,
                billing_direccion, billing_comuna, billing_ciudad, billing_email
            ) VALUES (?, 'B2B_PACK', ?, ?, ?, ?, ?, 'CLP', 'PENDIENTE', ?, 'factura', ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtOrder->execute([
            $externalReference,
            $companyId,
            $validUserId,
            $packKey,
            $packData['total'],
            $totalConIva,
            json_encode($preferenceData['metadata'], JSON_UNESCAPED_UNICODE),
            $companyData['rut'] ?? null,
            $companyData['razon_social'] ?? null,
            $companyData['giro'] ?? 'Servicios',
            $companyData['direccion'] ?? 'Santiago',
            $companyData['comuna'] ?? 'Santiago',
            $companyData['ciudad'] ?? 'Santiago',
            $companyData['email'] ?? ($companyData['rep_legal_email'] ?? null)
        ]);
        $orderId = $pdo->lastInsertId();

        // Si Mercado Pago no está configurado (por ejemplo antes de pegar las credenciales), retornar orden en modo simulador/pendiente
        if (!$this->isConfigured()) {
            return [
                'success' => true,
                'configured' => false,
                'order_id' => $orderId,
                'external_reference' => $externalReference,
                'monto_total' => $totalConIva,
                'init_point' => null,
                'message' => 'Orden de pago generada. Ingrese las credenciales de Mercado Pago en admin.php para habilitar la redirección automática.'
            ];
        }

        // 1. Intentar creación nativa vía Orders API (/v1/orders) oficial de la aplicación
        // Desglosar nombres del pagador
        $fullName = trim($companyData['rep_legal_nombre'] ?? $companyData['razon_social'] ?? 'Representante Legal');
        $nameParts = preg_split('/\s+/', $fullName, 2);
        $firstName = $nameParts[0] ?? 'Representante';
        $lastName = $nameParts[1] ?? 'Legal';
        $cleanRut = preg_replace('/[^0-9kK]/', '', $companyData['rut'] ?? '');

        // Obtener teléfono de la empresa o usuario
        $phoneRaw = $companyData['telefono'] ?? ($companyData['rep_legal_telefono'] ?? '');
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);
        $areaCode = '56';
        $phoneNumber = '999999999';
        if (!empty($phoneDigits)) {
            if (strlen($phoneDigits) >= 9) {
                $phoneNumber = substr($phoneDigits, -9);
            } else {
                $phoneNumber = $phoneDigits;
            }
        }

        // Historial del pagador para additional_info (Anti-fraude y Scoring MP)
        $stmtHistory = $pdo->prepare("SELECT COUNT(*) as total_orders, MAX(created_at) as last_date FROM payment_orders WHERE company_id = ? AND estado IN ('APROBADO', 'PAGADO')");
        $stmtHistory->execute([$companyId]);
        $history = $stmtHistory->fetch(PDO::FETCH_ASSOC) ?: ['total_orders' => 0, 'last_date' => null];
        $isFirstPurchase = ((int)($history['total_orders'] ?? 0)) === 0;

        $orderPayload = [
            'type' => 'online',
            'processing_mode' => 'manual',
            'external_reference' => $externalReference,
            'total_amount' => (string)$totalConIva,
            'items' => [
                [
                    'external_code' => "PACK-{$packKey}",
                    'title' => "SinNotario - {$packData['nombre']}",
                    'description' => "Bolsa prepagada de certificación digital Ley 19.799 ({$packData['firmas']} firmas)",
                    'category_id' => 'services',
                    'unit_price' => (string)$totalConIva,
                    'quantity' => 1
                ]
            ],
            'payer' => [
                'email' => $this->resolveGatewayPayerEmail((string)($companyData['rep_legal_email'] ?: ($companyData['email'] ?: 'contacto@keystoneadvisors.cl'))),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'phone' => [
                    'area_code' => $areaCode,
                    'number' => $phoneNumber
                ],
                'identification' => [
                    'type' => 'RUT',
                    'number' => $cleanRut ?: '111111111'
                ]
            ],
            'config' => [
                'statement_descriptor' => 'SINNOTARIO',
                'online' => [
                    'success_url' => "{$siteUrl}/empresas.php?payment_status=success&external_ref={$externalReference}",
                    'pending_url' => "{$siteUrl}/empresas.php?payment_status=pending&external_ref={$externalReference}",
                    'failure_url' => "{$siteUrl}/empresas.php?payment_status=failure&external_ref={$externalReference}",
                    'auto_return' => 'approved'
                ]
            ]
        ];

        $resOrder = $this->request('/v1/orders', 'POST', $orderPayload);
        if ($resOrder['success'] && !empty($resOrder['data']['checkout_url'])) {
            $orderMPId = $resOrder['data']['id'] ?? '';
            $stmtUpd = $pdo->prepare("UPDATE payment_orders SET preference_id = ? WHERE id = ?");
            $stmtUpd->execute([$orderMPId, $orderId]);

            return [
                'success' => true,
                'configured' => true,
                'order_id' => $orderId,
                'preference_id' => $orderMPId,
                'init_point' => $resOrder['data']['checkout_url'],
                'external_reference' => $externalReference,
                'monto_total' => $totalConIva
            ];
        }

        // 2. Fallback clásico vía Preferences API (/checkout/preferences)
        $res = $this->request('/checkout/preferences', 'POST', $preferenceData);
        if (!$res['success']) {
            return $res;
        }

        $initPoint = $this->isSandbox ? ($res['data']['sandbox_init_point'] ?? $res['data']['init_point']) : $res['data']['init_point'];

        // Guardar preference_id en la orden
        $stmtUpd = $pdo->prepare("UPDATE payment_orders SET preference_id = ? WHERE id = ?");
        $stmtUpd->execute([$res['data']['id'], $orderId]);

        return [
            'success' => true,
            'configured' => true,
            'order_id' => $orderId,
            'preference_id' => $res['data']['id'],
            'init_point' => $initPoint,
            'external_reference' => $externalReference,
            'monto_total' => $totalConIva
        ];
    }

    /**
     * Crea una preferencia de pago para documentos de Personas Naturales (Redactar o Subir PDF)
     */
    public function createRetailDocumentPreference(int $docId, string $verifCode, string $docTitle, int $montoTotal, array $payerData, ?int $userId = null): array {
        $externalReference = "RETAIL_DOC_{$docId}_" . time();
        $siteUrl = self::resolveSiteUrl();

        // Desglosar nombres del pagador y documento de identidad (RUT o Pasaporte)
        $fullName = trim($payerData['nombre'] ?? 'Cliente SinNotario');
        $nameParts = preg_split('/\s+/', $fullName, 2);
        $firstName = $nameParts[0] ?? 'Cliente';
        $lastName = $nameParts[1] ?? 'SinNotario';

        $idType = !empty($payerData['tipo_documento']) ? strtoupper($payerData['tipo_documento']) : 'RUT';
        $idNum = !empty($payerData['numero_documento']) ? $payerData['numero_documento'] : ($payerData['rut'] ?? '');
        $idNumClean = preg_replace('/[^a-zA-Z0-9]/', '', $idNum);
        if (empty($idNumClean)) {
            $idNumClean = '111111111';
        }

        // Obtener teléfono del pagador (WhatsApp / Móvil con código de país)
        $phoneRaw = $payerData['telefono'] ?? ($payerData['phone'] ?? '');
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);
        $areaCode = '56';
        $phoneNumber = '999999999';
        if (!empty($phoneDigits)) {
            if (strlen($phoneDigits) >= 9) {
                $phoneNumber = substr($phoneDigits, -9);
                if (strlen($phoneDigits) > 9) {
                    $areaCode = substr($phoneDigits, 0, strlen($phoneDigits) - 9);
                }
            } else {
                $phoneNumber = $phoneDigits;
            }
        }

        $payerEmail = $payerData['email'] ?: 'contacto@sinnotario.cl';

        // Determinar historial del cliente para additional_info
        $pdo = Database::getInstance();
        $stmtHistory = $pdo->prepare("
            SELECT COUNT(*) as total_orders, MAX(created_at) as last_date 
            FROM payment_orders 
            WHERE (user_id = ? AND user_id IS NOT NULL) 
               OR metadata_json LIKE ?
        ");
        $stmtHistory->execute([$userId, '%' . $payerEmail . '%']);
        $history = $stmtHistory->fetch(PDO::FETCH_ASSOC) ?: ['total_orders' => 0, 'last_date' => null];
        $isFirstPurchase = ((int)($history['total_orders'] ?? 0)) === 0;

        // Tipo de autenticación (Google OAuth vs formulario nativo)
        $authType = 'native';
        if ($userId) {
            $stmtUser = $pdo->prepare("SELECT google_id FROM users WHERE id = ?");
            $stmtUser->execute([$userId]);
            $uRow = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if (!empty($uRow['google_id'])) {
                $authType = 'gmail';
            }
        }

        // Determinar si el documento tiene upgrade a FEA (Firma Avanzada Spot)
        $pdo = Database::getInstance();
        $stmtDocType = $pdo->prepare("SELECT tipo_firma FROM documents WHERE id = ?");
        $stmtDocType->execute([$docId]);
        $tipoFirmaDoc = $stmtDocType->fetchColumn() ?: 'FES';
        $esFea = ($tipoFirmaDoc === 'FEA');

        $descFirma = $esFea 
            ? "Firma Electrónica Avanzada (FEA Ley 19.799 con ClaveÚnica Idok) - Cód: {$verifCode}"
            : "Certificación digital de documento privado Ley N° 19.799 (Cód: {$verifCode})";

        $preferenceData = [
            'items' => [
                [
                    'id' => "DOC-{$docId}",
                    'title' => "SinNotario - {$docTitle}" . ($esFea ? ' [Firma Avanzada FEA]' : ''),
                    'description' => $descFirma,
                    'category_id' => 'services',
                    'quantity' => 1,
                    'currency_id' => 'CLP',
                    'unit_price' => $montoTotal
                ]
            ],
            'payer' => [
                'name' => $firstName,
                'surname' => $lastName,
                'email' => $this->resolveGatewayPayerEmail((string)$payerEmail),
                'phone' => [
                    'area_code' => $areaCode,
                    'number' => $phoneNumber
                ],
                'identification' => [
                    'type' => ($idType === 'PASAPORTE') ? 'PASAPORTE' : 'RUT',
                    'number' => $idNumClean
                ]
            ],
            'additional_info' => [
                'payer' => [
                    'is_first_purchase_online' => $isFirstPurchase,
                    'authentication_type' => $authType,
                    'registration_date' => date('Y-m-d\TH:i:s.000P'),
                    'last_purchase' => !empty($history['last_date']) ? date('Y-m-d\TH:i:s.000P', strtotime($history['last_date'])) : null
                ]
            ],
            'back_urls' => [
                'success' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=success&external_ref={$externalReference}",
                'pending' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=pending&external_ref={$externalReference}",
                'failure' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=failure&external_ref={$externalReference}"
            ],
            'auto_return' => 'approved',
            'external_reference' => $externalReference,
            'statement_descriptor' => 'SINNOTARIO',
            'metadata' => [
                'payment_type' => 'DOCUMENT_RETAIL',
                'document_id' => $docId,
                'codigo_verificacion' => $verifCode,
                'tipo_firma' => $tipoFirmaDoc,
                'monto_total' => $montoTotal,
                'user_id' => $userId
            ]
        ];

        $pdo = Database::getInstance();
        $validUserId = ($userId && $userId > 0) ? $userId : null;

        $stmtOrder = $pdo->prepare("
            INSERT INTO payment_orders (
                external_reference, payment_type, document_id, user_id,
                monto_neto, monto_total, moneda, estado, metadata_json,
                billing_doc_type, billing_rut, billing_razon_social, billing_giro,
                billing_direccion, billing_comuna, billing_ciudad, billing_email
            ) VALUES (?, 'DOCUMENT_RETAIL', ?, ?, ?, ?, 'CLP', 'PENDIENTE', ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtOrder->execute([
            $externalReference,
            $docId,
            $validUserId,
            (int)round($montoTotal / 1.19),
            $montoTotal,
            json_encode($preferenceData['metadata'], JSON_UNESCAPED_UNICODE),
            $payerData['billing_doc_type'] ?? 'boleta',
            $payerData['billing_rut'] ?? ($payerData['rut'] ?? null),
            $payerData['billing_razon_social'] ?? ($payerData['nombre'] ?? null),
            $payerData['billing_giro'] ?? null,
            $payerData['billing_direccion'] ?? null,
            $payerData['billing_comuna'] ?? null,
            $payerData['billing_ciudad'] ?? null,
            $payerData['billing_email'] ?? ($payerData['email'] ?? null)
        ]);
        $orderId = $pdo->lastInsertId();

        if (!$this->isConfigured()) {
            return [
                'success' => true,
                'configured' => false,
                'order_id' => $orderId,
                'external_reference' => $externalReference,
                'monto_total' => $montoTotal,
                'init_point' => null,
                'message' => 'Orden de pago registrada. Configura Mercado Pago en la administración para cobro automático.'
            ];
        }

        // 1. Intentar creación nativa vía Orders API (/v1/orders) oficial de la aplicación
        // Desglosar nombres del pagador y documento de identidad (RUT o Pasaporte)
        $fullName = trim($payerData['nombre'] ?? 'Cliente SinNotario');
        $nameParts = preg_split('/\s+/', $fullName, 2);
        $firstName = $nameParts[0] ?? 'Cliente';
        $lastName = $nameParts[1] ?? 'SinNotario';

        $idType = !empty($payerData['tipo_documento']) ? strtoupper($payerData['tipo_documento']) : 'RUT';
        $idNum = !empty($payerData['numero_documento']) ? $payerData['numero_documento'] : ($payerData['rut'] ?? '');
        $idNumClean = preg_replace('/[^a-zA-Z0-9]/', '', $idNum);
        if (empty($idNumClean)) {
            $idNumClean = '111111111';
        }

        // Obtener teléfono del pagador (WhatsApp / Móvil con código de país)
        $phoneRaw = $payerData['telefono'] ?? ($payerData['phone'] ?? '');
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);
        $areaCode = '56';
        $phoneNumber = '999999999';
        if (!empty($phoneDigits)) {
            if (strlen($phoneDigits) >= 9) {
                $phoneNumber = substr($phoneDigits, -9);
                if (strlen($phoneDigits) > 9) {
                    $areaCode = substr($phoneDigits, 0, strlen($phoneDigits) - 9);
                }
            } else {
                $phoneNumber = $phoneDigits;
            }
        }

        // Determinar historial del cliente para additional_info (Anti-fraude y scoring MP)
        $payerEmail = $payerData['email'] ?: 'contacto@keystoneadvisors.cl';
        $stmtHistory = $pdo->prepare("
            SELECT COUNT(*) as total_orders, MAX(created_at) as last_date 
            FROM payment_orders 
            WHERE (user_id = ? AND user_id IS NOT NULL) 
               OR metadata_json LIKE ?
        ");
        $stmtHistory->execute([$userId, '%' . $payerEmail . '%']);
        $history = $stmtHistory->fetch(PDO::FETCH_ASSOC) ?: ['total_orders' => 0, 'last_date' => null];
        $isFirstPurchase = ((int)($history['total_orders'] ?? 0)) === 0;

        // Tipo de autenticación (Google OAuth vs formulario nativo)
        $authType = 'native';
        if ($userId) {
            $stmtUser = $pdo->prepare("SELECT google_id FROM users WHERE id = ?");
            $stmtUser->execute([$userId]);
            $uRow = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if (!empty($uRow['google_id'])) {
                $authType = 'gmail';
            }
        }

        $orderPayload = [
            'type' => 'online',
            'processing_mode' => 'manual',
            'external_reference' => $externalReference,
            'total_amount' => (string)$montoTotal,
            'items' => [
                [
                    'external_code' => "DOC-{$docId}",
                    'title' => "SinNotario - {$docTitle}",
                    'description' => "Certificación digital de documento privado Ley 19.799 (Cód: {$verifCode})",
                    'category_id' => 'services',
                    'unit_price' => (string)$montoTotal,
                    'quantity' => 1
                ]
            ],
            'payer' => [
                'email' => $this->resolveGatewayPayerEmail((string)$payerEmail),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'phone' => [
                    'area_code' => $areaCode,
                    'number' => $phoneNumber
                ],
                'identification' => [
                    'type' => ($idType === 'PASAPORTE') ? 'PASAPORTE' : 'RUT',
                    'number' => $idNumClean
                ]
            ],
            'config' => [
                'statement_descriptor' => 'SINNOTARIO',
                'online' => [
                    'success_url' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=success&external_ref={$externalReference}",
                    'pending_url' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=pending&external_ref={$externalReference}",
                    'failure_url' => "{$siteUrl}/firmar.php?code={$verifCode}&payment_status=failure&external_ref={$externalReference}",
                    'auto_return' => 'approved'
                ]
            ]
        ];

        $resOrder = $this->request('/v1/orders', 'POST', $orderPayload);
        if ($resOrder['success'] && !empty($resOrder['data']['checkout_url'])) {
            $orderMPId = $resOrder['data']['id'] ?? '';
            $stmtUpd = $pdo->prepare("UPDATE payment_orders SET preference_id = ? WHERE id = ?");
            $stmtUpd->execute([$orderMPId, $orderId]);

            return [
                'success' => true,
                'configured' => true,
                'order_id' => $orderId,
                'preference_id' => $orderMPId,
                'init_point' => $resOrder['data']['checkout_url'],
                'external_reference' => $externalReference,
                'monto_total' => $montoTotal
            ];
        }

        // 2. Fallback clásico vía Preferences API (/checkout/preferences)
        $res = $this->request('/checkout/preferences', 'POST', $preferenceData);
        if (!$res['success']) {
            return $res;
        }

        $initPoint = $this->isSandbox ? ($res['data']['sandbox_init_point'] ?? $res['data']['init_point']) : $res['data']['init_point'];

        $stmtUpd = $pdo->prepare("UPDATE payment_orders SET preference_id = ? WHERE id = ?");
        $stmtUpd->execute([$res['data']['id'], $orderId]);

        return [
            'success' => true,
            'configured' => true,
            'order_id' => $orderId,
            'preference_id' => $res['data']['id'],
            'init_point' => $initPoint,
            'external_reference' => $externalReference,
            'monto_total' => $montoTotal
        ];
    }

    /**
     * Procesa la confirmación de pago (Webhook de Mercado Pago o retorno verificado)
     */
    public static function processApprovedPayment(string $externalRef, string $paymentId = null, array $rawPayload = []): array {
        $pdo = Database::getInstance();

        $stmt = $pdo->prepare("SELECT * FROM payment_orders WHERE external_reference = ?");
        $stmt->execute([$externalRef]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            throw new Exception("Orden de pago no encontrada: {$externalRef}");
        }

        if ($order['estado'] === 'PAGADO' || $order['estado'] === 'CONCILIADO' || $order['estado'] === 'APROBADO') {
            return ['success' => true, 'already_processed' => true, 'order' => $order];
        }

        $pdo->beginTransaction();
        try {
            // SOL-0498: Si el payload proviene de Orders API (/v1/orders), extraer el reference_id numérico oficial del pago MP
            $resolvedMpId = $paymentId;
            if (!empty($rawPayload['transactions']['payments'][0])) {
                $firstPay = $rawPayload['transactions']['payments'][0];
                if (!empty($firstPay['reference_id'])) {
                    $resolvedMpId = (string)$firstPay['reference_id'];
                } elseif (!empty($firstPay['id']) && (empty($resolvedMpId) || strpos((string)$resolvedMpId, 'ORD') === 0)) {
                    $resolvedMpId = (string)$firstPay['id'];
                }
            }

            // Actualizar estado de orden a PAGADO (nomenclatura financiera oficial)
            $stmtUpd = $pdo->prepare("
                UPDATE payment_orders
                SET estado = 'PAGADO', mp_payment_id = COALESCE(?, mp_payment_id), raw_response = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmtUpd->execute([$resolvedMpId, json_encode($rawPayload, JSON_UNESCAPED_UNICODE), $order['id']]);

            // Hidratar en memoria el ID de pago de Mercado Pago para que correos y comprobantes lo incluyan (SOL-0494)
            if (!empty($resolvedMpId)) {
                $order['mp_payment_id'] = $resolvedMpId;
            }
            $order['estado'] = 'PAGADO';

            // Si es recarga B2B, acreditar firmas a la empresa (FES o FEA según corresponda)
            if ($order['payment_type'] === 'B2B_PACK' && !empty($order['company_id'])) {
                require_once __DIR__ . '/B2BService.php';
                $packs = B2BService::getPrepaidPacks();
                $packKey = $order['pack_key'];
                $firmasAcreditar = isset($packs[$packKey]) ? $packs[$packKey]['firmas'] : 50;

                $isFea = false;
                if (isset($packs[$packKey])) {
                    $isFea = ($packs[$packKey]['tipo_firma'] ?? 'FES') === 'FEA' || strpos($packKey, 'FEA') !== false;
                } else {
                    $isFea = strpos($packKey, 'FEA') !== false;
                }
                $saldoCol = $isFea ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';
                $tipoLabel = $isFea ? 'FEA (Avanzada ClaveÚnica)' : 'FES (Simple)';

                $stmtC = $pdo->prepare("SELECT {$saldoCol} FROM companies WHERE id = ?");
                $stmtC->execute([$order['company_id']]);
                $saldoActual = (int)$stmtC->fetchColumn();
                $nuevoSaldo = $saldoActual + $firmasAcreditar;

                $stmtUpdComp = $pdo->prepare("
                    UPDATE companies
                    SET {$saldoCol} = ?, updated_at = datetime('now')
                    WHERE id = ?
                ");
                $stmtUpdComp->execute([$nuevoSaldo, $order['company_id']]);

                // Registrar en log de auditoría
                $stmtLog = $pdo->prepare("
                    INSERT INTO b2b_billing_logs (
                        company_id, tipo_movimiento, modalidad, cantidad_firmas,
                        monto_clp, saldo_anterior, saldo_nuevo, descripcion
                    ) VALUES (?, 'RECARGA_PREPAGO', 'PREPAGO', ?, ?, ?, ?, ?)
                ");
                $stmtLog->execute([
                    $order['company_id'],
                    $firmasAcreditar,
                    $order['monto_total'],
                    $saldoActual,
                    $nuevoSaldo,
                    "Pago acreditado vía Mercado Pago ({$tipoLabel}) (ID: {$paymentId}, Ref: {$externalRef})"
                ]);

                // Notificación automática por Email y WhatsApp a la Empresa B2B (SOL-0107)
                try {
                    self::sendB2BPaymentConfirmation((int)$order['company_id'], $order, $firmasAcreditar, $nuevoSaldo);
                } catch (\Throwable $eB2BNotif) {
                    error_log("Error enviando notificaciones B2B post-pago: " . $eB2BNotif->getMessage());
                }
            }

            // Si es trámite particular (DOCUMENT_RETAIL), pasar documento a EN_FIRMA y estado_pago a PAGADO
            if ($order['payment_type'] === 'DOCUMENT_RETAIL' && !empty($order['document_id'])) {
                $stmtDoc = $pdo->prepare("
                    UPDATE documents
                    SET estado = 'PENDIENTE_FIRMA',
                        estado_pago = 'PAGADO',
                        monto_pagado = ?,
                        updated_at = datetime('now')
                    WHERE id = ?
                ");
                $stmtDoc->execute([$order['monto_total'], $order['document_id']]);

                // Notificación automática de Rescate y Enlace de Firma (Email + WhatsApp)
                try {
                    self::sendPaymentConfirmationAndSigningLinks((int)$order['document_id'], $order);
                } catch (\Throwable $eNotif) {
                    error_log("Error enviando notificaciones post-pago: " . $eNotif->getMessage());
                }
            }

            $pdo->commit();

            // Emisión Automática y Conmutada de Boleta o Factura Electrónica DTE ante el SII (SOL-0248)
            try {
                require_once __DIR__ . '/Dte/DteManager.php';
                $dteManager = new \Services\Dte\DteManager();
                $dteManager->emitirComprobanteOrden((int)$order['id']);
            } catch (\Throwable $eDte) {
                error_log("Error emitiendo DTE para orden {$order['id']}: " . $eDte->getMessage());
            }

            return ['success' => true, 'order' => $order];
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Envío automático de comprobante de pago y enlace de firma digital a los firmantes (Email + WhatsApp)
     */
    private static function sendPaymentConfirmationAndSigningLinks(int $docId, array $order): void {
        $pdo = Database::getInstance();
        $stmtDoc = $pdo->prepare("SELECT * FROM documents WHERE id = ?");
        $stmtDoc->execute([$docId]);
        $doc = $stmtDoc->fetch(PDO::FETCH_ASSOC);
        if (!$doc) return;

        $stmtSigners = $pdo->prepare("SELECT * FROM document_signers WHERE document_id = ? ORDER BY id ASC");
        $stmtSigners->execute([$docId]);
        $signers = $stmtSigners->fetchAll(PDO::FETCH_ASSOC);
        if (empty($signers)) return;

        $vCode = $doc['codigo_verificacion'];
        $docTitle = $doc['titulo'] ?: 'Documento Legal';
        $siteUrl = self::resolveSiteUrl();
        $extRef = $order['external_reference'] ?? '';
        $mpPayId = trim((string)($order['mp_payment_id'] ?? ''));
        $isFactura = strtolower((string)($order['billing_doc_type'] ?? 'boleta')) === 'factura';
        $signingUrl = "{$siteUrl}/firmar.php?code={$vCode}&payment_status=success" . ($extRef !== '' ? "&external_ref=" . urlencode($extRef) : '');
        $voucherUrl = "{$siteUrl}/comprobante.php?ref=" . urlencode($extRef);
        $montoFmt = '$' . number_format((int)$order['monto_total'], 0, ',', '.');
        $montoNeto = (int)($order['monto_neto'] ?: round(((int)$order['monto_total']) / 1.19));
        $montoIva = max(0, ((int)$order['monto_total']) - $montoNeto);

        require_once __DIR__ . '/MailService.php';
        require_once __DIR__ . '/WhatsAppService.php';

        $ws = new WhatsAppService();

        foreach ($signers as $idx => $sig) {
            $email = trim($sig['email'] ?? '');
            $tel = trim($sig['telefono'] ?? '');
            $nombre = trim($sig['nombre_completo'] ?? 'Estimado(a)');
            $isPrimaryPayer = ($idx === 0);

            // 1. Envío por Correo Electrónico (Look & Feel Spatial Vault V2 + Comprobante Voucher SII)
            if (!empty($email)) {
                $asunto = "Pago Confirmado y Comprobante: Enlace para firmar {$docTitle} ({$vCode})";
                $opDisplay = $mpPayId !== '' ? htmlspecialchars($mpPayId) : htmlspecialchars($extRef);
                $siiLegend = $isFactura
                    ? "Solicitud de <strong style='color:#38BDF8;'>Factura Electrónica Afecta (DTE 33)</strong> registrada para RUT <strong>" . htmlspecialchars($order['billing_rut'] ?? '') . "</strong>. El documento tributario oficial SII será remitido al correo de facturación. <span style='color:#FBBF24;'>(Nota: compras realizadas desde el día 27 de cada mes se facturan con fecha del mes siguiente).</span>"
                    : "Comprobante de pago electrónico procesado por <strong style='color:#FFFFFF;'>Mercado Pago Chile</strong> (<strong style='color:#34D399;'>Operación N° {$opDisplay}</strong>), <strong style='color:#34D399;'>válido legalmente como Boleta de Ventas y Servicios</strong> e informado al SII (Código 48 RCV) según <strong>Res. Ex. SII N° 176/2020</strong>.";

                $voucherBlock = $isPrimaryPayer ? "
                    <div style='background-color:#030816; border:1px solid #1E3A5F; border-left:4px solid #34D399; border-radius:12px; padding:16px 18px; margin:20px 0;'>
                        <div style='font-size:11px; color:#34D399; font-weight:800; text-transform:uppercase; letter-spacing:0.8px; margin-bottom:8px;'>
                            Comprobante de Pago Electrónico &bull; " . ($isFactura ? "DTE 33 SII" : "Voucher SII Res. Ex. 176/2020") . "
                        </div>
                        <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size:13px; color:#CBD5E1;'>
                            <tr>
                                <td style='padding:3px 0; color:#94A3B8;'>N° Operación Mercado Pago:</td>
                                <td align='right' style='padding:3px 0; font-family:monospace; font-weight:800; color:#34D399;'>{$opDisplay}</td>
                            </tr>
                            <tr>
                                <td style='padding:3px 0; color:#94A3B8;'>Orden Interna / Folio Doc:</td>
                                <td align='right' style='padding:3px 0; font-family:monospace; color:#F8FAFC;'>" . htmlspecialchars($extRef) . " / " . htmlspecialchars($vCode) . "</td>
                            </tr>
                            <tr>
                                <td style='padding:3px 0; color:#94A3B8;'>Neto / IVA (19%):</td>
                                <td align='right' style='padding:3px 0; font-family:monospace; color:#CBD5E1;'>$" . number_format($montoNeto, 0, ',', '.') . " / $" . number_format($montoIva, 0, ',', '.') . " CLP</td>
                            </tr>
                            <tr>
                                <td style='padding:6px 0 2px; border-top:1px solid #162B4D; font-weight:700; color:#FFFFFF;'>Total Pagado:</td>
                                <td align='right' style='padding:6px 0 2px; border-top:1px solid #162B4D; font-family:monospace; font-weight:900; font-size:15px; color:#34D399;'>{$montoFmt} CLP</td>
                            </tr>
                        </table>
                        <p style='margin:10px 0 0; font-size:11.5px; color:#94A3B8; line-height:1.5; border-top:1px dashed #1E293B; padding-top:8px;'>
                            {$siiLegend}
                        </p>
                    </div>
                " : "";

                $voucherCta = ($isPrimaryPayer && $extRef !== '') ? "
                    <div style='text-align:center; margin:0 0 22px;'>
                        <a href='{$voucherUrl}' style='background-color:#0F172A; border:1px solid #38BDF8; color:#7DD3FC; text-decoration:none; padding:9px 20px; border-radius:8px; font-weight:700; font-size:13px; display:inline-block;'>
                            Ver / Imprimir Comprobante de Pago (PDF)
                        </a>
                    </div>
                " : "";

                $htmlBody = "
                    <div style='margin-bottom:16px;'>
                        <span style='display:inline-block; background-color:#063229; border:1px solid #10B981; color:#34D399; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                            Pago Electrónico Acreditado &bull; Enlace de Firma
                        </span>
                    </div>
                    <p style='font-size:17px; color:#F8FAFC; margin:0 0 12px; font-weight:700;'>Hola <strong style='color:#FFFFFF;'>" . htmlspecialchars($nombre) . "</strong>,</p>
                    <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 16px;'>
                        Confirmamos la acreditación del pago por <strong style='color:#34D399;'>{$montoFmt} CLP</strong> para la certificación y firma digital del documento <strong style='color:#FFFFFF;'>" . htmlspecialchars($docTitle) . "</strong> (Folio: <strong style='color:#38BDF8;'>" . htmlspecialchars($vCode) . "</strong>).
                    </p>
                    {$voucherBlock}
                    <div style='background-color:#040B1A; border:1px solid #1E3A5F; border-left:4px solid #38BDF8; padding:14px 16px; margin:18px 0; border-radius:10px;'>
                        <p style='margin:0; font-size:13.5px; font-weight:800; color:#F8FAFC;'>Tu trámite está 100% resguardado en Bóveda Criptográfica</p>
                        <p style='margin:5px 0 0; font-size:13px; color:#CBD5E1; line-height:1.55;'>Puedes ingresar o reanudar el estampado de tu firma electrónica en cualquier momento desde el siguiente acceso seguro:</p>
                    </div>

                    <div style='text-align:center; margin:24px 0 14px;'>
                        <a href='{$signingUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:13px 28px; border-radius:10px; font-weight:800; display:inline-block; font-size:15px;'>
                            Continuar y Firmar Documento
                        </a>
                    </div>
                    {$voucherCta}
                    <p style='font-size:12px; color:#94A3B8; margin:16px 0 0; border-top:1px solid #1E293B; padding-top:14px;'>
                        Verificación pública permanente con el código <strong style='color:#F8FAFC;'>" . htmlspecialchars($vCode) . "</strong> en <a href='{$siteUrl}/verificar.php' style='color:#38BDF8;'>{$siteUrl}/verificar.php</a>.
                    </p>
                ";
                MailService::send($email, $asunto, $htmlBody);
            }

            // 2. Envío por WhatsApp
            if (!empty($tel)) {
                $cleanTel = preg_replace('/[^0-9]/', '', $tel);
                if (strlen($cleanTel) === 9 && substr($cleanTel, 0, 1) === '9') {
                    $cleanTel = '56' . $cleanTel;
                }
                $mpLine = ($isPrimaryPayer && $mpPayId !== '') ? "\n🧾 Operación Mercado Pago N° *{$mpPayId}* (Comprobante SII: {$voucherUrl})" : "";
                $msgWs = "Hola *{$nombre}*, en SinNotario.cl confirmamos el pago de tu trámite: *{$docTitle}* (Folio: *{$vCode}*).{$mpLine}\n\nPuedes continuar con la firma digital de inmediato en este enlace seguro:\n👉 {$signingUrl}\n\n_Tu documento cuenta con respaldo criptográfico bajo Ley N° 19.799._";
                $ws->sendTextMessage($cleanTel, $msgWs, 'keystone-general', (int)$docId, $nombre, 'CONFIRMACION_PAGO_FIRMA');
            }
        }
    }

    /**
     * Envío automático de confirmación de recarga y activación de bolsa de firmas a Empresa B2B (Email + WhatsApp)
     */
    public static function sendB2BPaymentConfirmation(int $companyId, array $order, int $firmasAcreditadas, int $nuevoSaldo): void {
        $pdo = Database::getInstance();
        $stmtC = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
        $stmtC->execute([$companyId]);
        $comp = $stmtC->fetch(PDO::FETCH_ASSOC);
        if (!$comp) return;

        $razonSocial = $comp['razon_social'] ?: 'Empresa Cliente';
        $repNombre = $comp['rep_legal_nombre'] ?: 'Representante Legal';
        $email = trim($comp['rep_legal_email'] ?? '');
        $tel = trim($comp['whatsapp_phone'] ?? '');

        // Si la orden tiene user_id o billing_email, priorizar el correo de quien compró
        if (!empty($order['billing_email']) && filter_var($order['billing_email'], FILTER_VALIDATE_EMAIL)) {
            $email = trim($order['billing_email']);
        } elseif (!empty($order['user_id'])) {
            $stmtU = $pdo->prepare("SELECT email, nombre, apellido, telefono FROM users WHERE id = ?");
            $stmtU->execute([$order['user_id']]);
            $u = $stmtU->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                if (!empty($u['email'])) $email = trim($u['email']);
                if (empty($repNombre) || $repNombre === 'Representante Legal') $repNombre = trim("{$u['nombre']} {$u['apellido']}");
                if (empty($tel) && !empty($u['telefono'])) $tel = trim($u['telefono']);
            }
        }

        // Si el email de la empresa sigue siendo el fallback genérico contacto@sinnotario.cl y hay un user_id asociado a la empresa
        if (($email === 'contacto@sinnotario.cl' || empty($email)) && !empty($comp['user_id'])) {
            $stmtUC = $pdo->prepare("SELECT email, nombre, apellido FROM users WHERE id = ?");
            $stmtUC->execute([$comp['user_id']]);
            $uC = $stmtUC->fetch(PDO::FETCH_ASSOC);
            if ($uC && !empty($uC['email'])) {
                $email = trim($uC['email']);
                if (empty($repNombre) || $repNombre === 'Representante Legal') $repNombre = trim("{$uC['nombre']} {$uC['apellido']}");
            }
        }
        $montoTotalInt = (int)$order['monto_total'];
        $montoNetoInt = (int)($order['monto_neto'] ?: round($montoTotalInt / 1.19));
        $montoIvaInt = max(0, $montoTotalInt - $montoNetoInt);
        $montoTotalFmt = '$' . number_format($montoTotalInt, 0, ',', '.');
        $siteUrl = self::resolveSiteUrl();
        $b2bUrl = "{$siteUrl}/empresas.php";
        $extRef = $order['external_reference'] ?? '';
        $mpPayId = trim((string)($order['mp_payment_id'] ?? ''));
        $opDisplay = $mpPayId !== '' ? htmlspecialchars($mpPayId) : htmlspecialchars($extRef);
        $voucherUrl = "{$siteUrl}/comprobante.php?ref=" . urlencode($extRef);

        require_once __DIR__ . '/MailService.php';
        require_once __DIR__ . '/WhatsAppService.php';

        // 1. Envío por Correo Electrónico (Look & Feel Spatial Vault V2 + Comprobante de Pago Electrónico)
        if (!empty($email)) {
            $asunto = "Recarga Acreditada y Comprobante: Se han abonado {$firmasAcreditadas} firmas a {$razonSocial}";
            $htmlBody = "
                <div style='margin-bottom:16px;'>
                    <span style='display:inline-block; background-color:#063229; border:1px solid #10B981; color:#34D399; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                        Recarga B2B Acreditada &bull; Comprobante Electrónico
                    </span>
                </div>
                <p style='font-size:17px; color:#F8FAFC; margin:0 0 12px; font-weight:700;'>Estimado(a) <strong style='color:#FFFFFF;'>" . htmlspecialchars($repNombre) . "</strong>,</p>
                <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 18px;'>
                    Confirmamos la recepción del pago electrónico por <strong style='color:#34D399;'>{$montoTotalFmt} CLP</strong> para la recarga corporativa de firmas digitales de <strong style='color:#38BDF8;'>" . htmlspecialchars($razonSocial) . "</strong> (RUT: <strong style='color:#FFFFFF;'>" . htmlspecialchars($comp['rut']) . "</strong>).
                </p>
                
                <div style='background-color:#030816; border:1px solid #1E3A5F; border-left:4px solid #34D399; padding:16px 18px; margin:20px 0; border-radius:12px;'>
                    <div style='margin:0 0 8px; font-size:12px; font-weight:800; color:#34D399; text-transform:uppercase; letter-spacing:0.8px;'>Detalle de Bolsa &amp; Comprobante Mercado Pago</div>
                    <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size:13px; color:#CBD5E1;'>
                        <tr>
                            <td style='padding:3px 0; color:#94A3B8;'>N° Operación Mercado Pago:</td>
                            <td align='right' style='padding:3px 0; font-family:monospace; font-weight:800; color:#34D399;'>{$opDisplay}</td>
                        </tr>
                        <tr>
                            <td style='padding:3px 0; color:#94A3B8;'>Firmas Acreditadas / Nuevo Saldo:</td>
                            <td align='right' style='padding:3px 0; font-weight:700; color:#FFFFFF;'>+{$firmasAcreditadas} firmas (Disponible: {$nuevoSaldo})</td>
                        </tr>
                        <tr>
                            <td style='padding:3px 0; color:#94A3B8;'>Monto Neto / IVA (19%):</td>
                            <td align='right' style='padding:3px 0; font-family:monospace; color:#CBD5E1;'>$" . number_format($montoNetoInt, 0, ',', '.') . " / $" . number_format($montoIvaInt, 0, ',', '.') . " CLP</td>
                        </tr>
                        <tr>
                            <td style='padding:6px 0 2px; border-top:1px solid #162B4D; font-weight:700; color:#FFFFFF;'>Total Pagado:</td>
                            <td align='right' style='padding:6px 0 2px; border-top:1px solid #162B4D; font-family:monospace; font-weight:900; font-size:15px; color:#34D399;'>{$montoTotalFmt} CLP</td>
                        </tr>
                    </table>
                    <p style='margin:10px 0 0; font-size:11.5px; color:#94A3B8; line-height:1.5; border-top:1px dashed #1E293B; padding-top:8px;'>
                        Transacción acreditada electrónicamente vía Mercado Pago Chile (Operación N° <strong style='color:#FFFFFF;'>{$opDisplay}</strong>). La <strong style='color:#38BDF8;'>Factura Electrónica Afecta (DTE 33)</strong> correspondiente a <strong style='color:#FFFFFF;'>" . htmlspecialchars($razonSocial) . "</strong> (RUT " . htmlspecialchars($comp['rut']) . ") será emitida a través del portal SII. <span style='color:#FBBF24;'>(Aviso: compras realizadas desde el día 27 de cada mes serán facturadas con fecha del mes siguiente).</span>
                    </p>
                </div>

                <div style='text-align:center; margin:24px 0 14px;'>
                    <a href='{$b2bUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:12px 26px; border-radius:10px; font-weight:800; display:inline-block; font-size:14px; margin:4px;'>
                        Ir al Panel Corporativo de Empresas
                    </a>
                    <a href='{$voucherUrl}' style='background-color:#0F172A; border:1px solid #38BDF8; color:#7DD3FC; text-decoration:none; padding:11px 22px; border-radius:10px; font-weight:700; display:inline-block; font-size:13px; margin:4px;'>
                        Ver Comprobante de Pago (PDF)
                    </a>
                </div>

                <p style='font-size:12.5px; color:#94A3B8; margin:16px 0 0; border-top:1px solid #1E293B; padding-top:14px;'>
                    Ya puedes emitir contratos masivos vía nómina Excel/CSV y gestionar las carpetas digitales de tus colaboradores bajo la Ley N° 19.799.
                </p>
            ";
            MailService::send($email, $asunto, $htmlBody);
        }

        // 2. Envío por WhatsApp
        if (!empty($tel)) {
            $cleanTel = preg_replace('/[^0-9]/', '', $tel);
            if (strlen($cleanTel) === 9 && substr($cleanTel, 0, 1) === '9') {
                $cleanTel = '56' . $cleanTel;
            }

            $ws = new WhatsAppService();
            $msgWs = "Hola *{$repNombre}*, en SinNotario.cl confirmamos la recarga de tu empresa *{$razonSocial}*.\n\n" .
                     "✅ *+{$firmasAcreditadas} firmas* acreditadas exitosamente ({$montoTotalFmt} CLP).\n" .
                     "📊 *Saldo actual disponible:* {$nuevoSaldo} firmas.\n\n" .
                     "Ya puedes continuar con la emisión masiva en tu panel:\n👉 {$b2bUrl}\n\n" .
                     "_Certificación digital laboral bajo Ley N° 19.799 y DT._";

            $ws->sendTextMessage($cleanTel, $msgWs, 'keystone-general', null, $repNombre, 'B2B_CONFIRMACION_RECARGA', $companyId);
        }
    }

    /**
     * Rescate de Intentos de Compra y Carritos Pendientes (SOL-0108)
     * Envía recordatorio por Email y WhatsApp para reanudar el pago pendiente.
     */
    public static function sendPendingOrderRescue(int $orderId): array {
        $pdo = Database::getInstance();
        $stmtOrder = $pdo->prepare("SELECT * FROM payment_orders WHERE id = ?");
        $stmtOrder->execute([$orderId]);
        $order = $stmtOrder->fetch(PDO::FETCH_ASSOC);

        if (!$order || $order['estado'] !== 'PENDIENTE') {
            return ['success' => false, 'error' => 'La orden no existe o ya no está en estado pendiente'];
        }

        require_once __DIR__ . '/MailService.php';
        require_once __DIR__ . '/WhatsAppService.php';

        $ws = new WhatsAppService();
        $siteUrl = self::resolveSiteUrl();
        $montoFmt = '$' . number_format($order['monto_total'], 0, ',', '.');
        $resumeUrl = '';
        $destinatarioNombre = '';
        $destinatarioEmail = '';
        $destinatarioTel = '';
        $itemDesc = '';
        $companyId = !empty($order['company_id']) ? (int)$order['company_id'] : null;

        // Deserializar raw_response o preference_id para obtener el checkout_url directo de Mercado Pago
        $rawRes = !empty($order['raw_response']) ? json_decode($order['raw_response'], true) : [];
        $checkoutUrl = $rawRes['checkout_url'] ?? ($rawRes['data']['checkout_url'] ?? null);

        if ($order['payment_type'] === 'B2B_PACK') {
            // Caso Empresa B2B
            $stmtC = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
            $stmtC->execute([$companyId]);
            $comp = $stmtC->fetch(PDO::FETCH_ASSOC);

            if ($comp) {
                $destinatarioNombre = $comp['rep_legal_nombre'] ?: $comp['razon_social'];
                $destinatarioEmail = trim($comp['rep_legal_email'] ?? '');
                $destinatarioTel = trim($comp['whatsapp_phone'] ?? '');
            }

            // Fallback al usuario dueño si la empresa no tiene datos
            if (empty($destinatarioEmail) && !empty($order['user_id'])) {
                $stmtU = $pdo->prepare("SELECT email, telefono, nombre, apellido FROM users WHERE id = ?");
                $stmtU->execute([$order['user_id']]);
                $u = $stmtU->fetch(PDO::FETCH_ASSOC);
                if ($u) {
                    if (empty($destinatarioNombre)) $destinatarioNombre = trim("{$u['nombre']} {$u['apellido']}");
                    $destinatarioEmail = trim($u['email'] ?? '');
                    if (empty($destinatarioTel)) $destinatarioTel = trim($u['telefono'] ?? '');
                }
            }

            $packs = [
                'PACK_FES_10' => 'Bolsa Simple (10 Firmas FES)',
                'PACK_FES_50' => 'Bolsa Simple (50 Firmas FES)',
                'PACK_FES_200' => 'Bolsa Simple (200 Firmas FES)',
                'PACK_FES_500' => 'Bolsa Simple (500 Firmas FES)',
                'PACK_FEA_10' => 'Bolsa Avanzada ClaveÚnica (10 Firmas FEA)',
                'PACK_FEA_50' => 'Bolsa Avanzada ClaveÚnica (50 Firmas FEA)',
                'PACK_FEA_200' => 'Bolsa Avanzada ClaveÚnica (200 Firmas FEA)',
                'PACK_FEA_500' => 'Bolsa Avanzada ClaveÚnica (500 Firmas FEA)',
                'PACK_10' => 'Bolsa de Bienvenida (10 Firmas)',
                'PACK_50' => 'Bolsa de 50 Firmas',
                'PACK_200' => 'Bolsa de 200 Firmas',
                'PACK_500' => 'Bolsa Enterprise de 500 Firmas'
            ];
            $packName = $packs[$order['pack_key']] ?? "Bolsa de Firmas ({$order['pack_key']})";
            $itemDesc = "la recarga de {$packName} para " . ($comp['razon_social'] ?? 'tu empresa');
            $resumeUrl = $checkoutUrl ?: "{$siteUrl}/empresas.php";

            // 1. Envío Correo B2B Rescate (Spatial Vault V2)
            if (!empty($destinatarioEmail)) {
                $asunto = "Rescata tu compra: Completa la activación de {$packName} en SinNotario.cl";
                $htmlBody = "
                    <div style='margin-bottom:16px;'>
                        <span style='display:inline-block; background-color:#2E1F05; border:1px solid #F59E0B; color:#FBBF24; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                            Orden Reservada &bull; Pendiente de Pago
                        </span>
                    </div>
                    <p style='font-size:17px; color:#F8FAFC; margin:0 0 12px; font-weight:700;'>Hola <strong style='color:#FFFFFF;'>" . htmlspecialchars($destinatarioNombre) . "</strong>,</p>
                    <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 16px;'>
                        Notamos que iniciaste el proceso de activación de <strong style='color:#38BDF8;'>" . htmlspecialchars($packName) . "</strong> por <strong style='color:#FFFFFF;'>{$montoFmt} CLP</strong> para tu empresa.
                    </p>
                    
                    <div style='background-color:#030816; border:1px solid #3B2F13; border-left:4px solid #F59E0B; padding:15px 18px; margin:20px 0; border-radius:10px;'>
                        <p style='margin:0; font-size:14px; font-weight:800; color:#FBBF24;'>Tu bolsa de firmas sigue reservada y lista para activar</p>
                        <p style='margin:6px 0 0; font-size:13px; color:#CBD5E1; line-height:1.55;'>Puedes retomar tu pago electrónico de forma 100% segura mediante Tarjeta de Débito, Crédito en cuotas o Saldo Mercado Pago.</p>
                    </div>

                    <div style='text-align:center; margin:26px 0;'>
                        <a href='{$resumeUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:13px 30px; border-radius:10px; font-weight:800; display:inline-block; font-size:15px;'>
                            Completar Pago y Activar Firmas
                        </a>
                    </div>

                    <p style='font-size:12px; color:#94A3B8; margin:16px 0 0; border-top:1px solid #1E293B; padding-top:14px;'>
                        Si necesitas asistencia ejecutiva para tu empresa, responde a este correo o contáctanos por WhatsApp al +56 9 8418 0479.
                    </p>
                ";
                MailService::send($destinatarioEmail, $asunto, $htmlBody);
            }

            // 2. Envío WhatsApp B2B Rescate
            if (!empty($destinatarioTel)) {
                $cleanTel = preg_replace('/[^0-9]/', '', $destinatarioTel);
                if (strlen($cleanTel) === 9 && substr($cleanTel, 0, 1) === '9') {
                    $cleanTel = '56' . $cleanTel;
                }
                $msgWs = "Hola *{$destinatarioNombre}*, vimos que iniciaste la compra de *{$packName}* ({$montoFmt} CLP) en SinNotario.cl.\n\n" .
                         "¿Tuviste algún inconveniente con el banco o la pasarela? Tu orden sigue reservada y puedes completar el pago de forma segura aquí:\n" .
                         "👉 {$resumeUrl}\n\n" .
                         "Si prefieres pagar vía transferencia directa o necesitas factura anticipada, cuéntanos por aquí.";

                $ws->sendTextMessage($cleanTel, $msgWs, 'keystone-general', null, $destinatarioNombre, 'RESCATE_COMPRA_PENDIENTE_B2B', $companyId);
            }

        } else {
            // Caso Persona Natural (DOCUMENT_RETAIL)
            $docId = (int)$order['document_id'];
            $stmtDoc = $pdo->prepare("SELECT * FROM documents WHERE id = ?");
            $stmtDoc->execute([$docId]);
            $doc = $stmtDoc->fetch(PDO::FETCH_ASSOC);

            if ($doc) {
                $stmtSig = $pdo->prepare("SELECT * FROM document_signers WHERE document_id = ? ORDER BY id ASC LIMIT 1");
                $stmtSig->execute([$docId]);
                $sig = $stmtSig->fetch(PDO::FETCH_ASSOC);

                if ($sig) {
                    $destinatarioNombre = trim($sig['nombre_completo'] ?? 'Cliente');
                    $destinatarioEmail = trim($sig['email'] ?? '');
                    $destinatarioTel = trim($sig['telefono'] ?? '');
                }

                $docTitle = $doc['titulo'] ?: 'Documento Legal';
                $vCode = $doc['codigo_verificacion'];
                $itemDesc = "la certificación de tu trámite: {$docTitle} (Folio: {$vCode})";
                $resumeUrl = $checkoutUrl ?: "{$siteUrl}/redactar.php?slug={$doc['template_id']}";

                // 1. Envío Correo Rescate Persona (Spatial Vault V2)
                if (!empty($destinatarioEmail)) {
                    $asunto = "Rescata tu trámite: Completa la certificación de tu {$docTitle}";
                    $htmlBody = "
                        <div style='margin-bottom:16px;'>
                            <span style='display:inline-block; background-color:#2E1F05; border:1px solid #F59E0B; color:#FBBF24; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                                Borrador Resguardado en Bóveda
                            </span>
                        </div>
                        <p style='font-size:17px; color:#F8FAFC; margin:0 0 12px; font-weight:700;'>Hola <strong style='color:#FFFFFF;'>" . htmlspecialchars($destinatarioNombre) . "</strong>,</p>
                        <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 16px;'>
                            Tu borrador de <strong style='color:#FFFFFF;'>" . htmlspecialchars($docTitle) . "</strong> (Folio: <strong style='color:#38BDF8;'>" . htmlspecialchars($vCode) . "</strong>) ya está redactado y resguardado en SinNotario.cl.
                        </p>
                        
                        <div style='background-color:#030816; border:1px solid #3B2F13; border-left:4px solid #F59E0B; padding:15px 18px; margin:20px 0; border-radius:10px;'>
                            <p style='margin:0; font-size:14px; font-weight:800; color:#FBBF24;'>No necesitas redactar nada de nuevo</p>
                            <p style='margin:6px 0 0; font-size:13px; color:#CBD5E1; line-height:1.55;'>Puedes retomar tu pago electrónico de <strong style='color:#FFFFFF;'>{$montoFmt} CLP</strong> en cualquier momento para habilitar las firmas digitales certificadas (Ley N° 19.799) y recibir tu comprobante válido ante el SII.</p>
                        </div>

                        <div style='text-align:center; margin:26px 0;'>
                            <a href='{$resumeUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:13px 30px; border-radius:10px; font-weight:800; display:inline-block; font-size:15px;'>
                                Reanudar Pago y Firmar Documento
                            </a>
                        </div>

                        <p style='font-size:12px; color:#94A3B8; margin:16px 0 0; border-top:1px solid #1E293B; padding-top:14px;'>
                            También puedes consultar tu trámite con el código <strong style='color:#F8FAFC;'>" . htmlspecialchars($vCode) . "</strong> en <a href='{$siteUrl}/verificar.php' style='color:#38BDF8;'>{$siteUrl}/verificar.php</a>.
                        </p>
                    ";
                    MailService::send($destinatarioEmail, $asunto, $htmlBody);
                }

                // 2. Envío WhatsApp Rescate Persona
                if (!empty($destinatarioTel)) {
                    $cleanTel = preg_replace('/[^0-9]/', '', $destinatarioTel);
                    if (strlen($cleanTel) === 9 && substr($cleanTel, 0, 1) === '9') {
                        $cleanTel = '56' . $cleanTel;
                    }
                    $msgWs = "Hola *{$destinatarioNombre}*, vimos que iniciaste la certificación de tu *{$docTitle}* (Folio: *{$vCode}*) en SinNotario.cl.\n\n" .
                             "Tu borrador está 100% guardado. Puedes reanudar y completar tu pago ({$montoFmt} CLP) aquí para continuar con las firmas electrónicas:\n" .
                             "👉 {$resumeUrl}\n\n" .
                             "_Plena validez legal bajo Ley N° 19.799._";

                    $ws->sendTextMessage($cleanTel, $msgWs, 'keystone-general', $docId, $destinatarioNombre, 'RESCATE_COMPRA_PENDIENTE_RETAIL');
                }
            }
        }

        // Marcar fecha de rescate en la orden
        $stmtUpd = $pdo->prepare("UPDATE payment_orders SET rescue_sent_at = datetime('now') WHERE id = ?");
        $stmtUpd->execute([$orderId]);

        return [
            'success' => true,
            'order_id' => $orderId,
            'destinatario' => $destinatarioNombre,
            'email' => $destinatarioEmail,
            'telefono' => $destinatarioTel,
            'monto' => $order['monto_total'],
            'resume_url' => $resumeUrl
        ];
    }
}

