<?php
/**
 * Conector de Integración Oficial con FirmaYa / IDOK (SOL-0503)
 * SinNotario.cl - Keystone Advisors SpA
 *
 * Homologado 1:1 con:
 * 1) FirmaYa Business API — Firma Spot v140.0.0 (https://firmaya.idok.cl/api_docs_spot.html):
 *    - Header Authorization: Bearer <token>
 *    - RUT con guion y sin puntos ("12345678-9")
 *    - spot: true y skin: "bpo_spot" (o skin corporativo acordado)
 *    - Paso 1: POST corp/invitations/create -> signup_url
 *    - Paso 2: POST corp/groups/create (en retorno enroll_success_redirect, ventana 10 min) -> group id
 *    - Paso 3: POST corp/groups/upload_pdf (opcional multi-doc)
 *    - Paso 4: POST corp/groups/massive_sign -> members[].sign_url (firma con PIN 2 chars, sin OTP)
 *    - Paso 5/6: Callback POST {id, rut} + POST corp/groups/download_document {mxml_id} -> pdf64
 *    - Opcional: POST corp/mxmls/turn_on_cve_verification y corp/groups/show
 *
 * 2) IDOK BPO-WebService FES v1.1 (BpoWsFes-0.1):
 *    - QA:   https://wspx.idok.cl:8080/BpoWsFes-0.1/bpoRequest/sign
 *    - PROD: https://fes-api-prod.idok.cl:8080/BpoWsFes-0.1/bpoRequest/sign
 *    - Header Authorization: <token>, payload {id_request, config_id, rut, nombre, apellido, email, object} -> return_object
 */

namespace Services\Signing;

use Database;
use Exception;
use PDO;

require_once __DIR__ . '/SigningProviderInterface.php';
require_once __DIR__ . '/../../../database/Database.php';

class IdokFirmaYaProvider implements SigningProviderInterface {
    private bool $enabled;
    private bool $isSandbox;

    // Configuración FEA Spot v140.0.0
    private string $feaBaseUrl;
    private string $feaBearerToken;
    private string $skin;
    private array $validations;
    private bool $enableCve;

    // Configuración FES BpoWsFes-0.1
    private string $fesBaseUrl;
    private string $fesAuthToken;
    private string $fesConfigId;

    public function __construct() {
        $pdo = Database::getInstance();
        $stmt = $pdo->query("SELECT key, value FROM system_settings WHERE key LIKE 'firmaya_%'");
        $settings = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];

        $this->enabled = ($settings['firmaya_enabled'] ?? '1') === '1';
        $this->isSandbox = ($settings['firmaya_mode'] ?? 'sandbox') === 'sandbox';

        $rawSkin = trim($settings['firmaya_skin'] ?? 'bpo_spot');
        $this->skin = $rawSkin !== '' ? $rawSkin : 'bpo_spot';
        $this->enableCve = ($settings['firmaya_enable_cve'] ?? '0') === '1';

        $rawValidations = trim($settings['firmaya_validations'] ?? '');
        if ($rawValidations === '' || strtolower($rawValidations) === 'none') {
            $this->validations = [];
        } else {
            $parts = array_filter(array_map('trim', explode(',', $rawValidations)));
            $allowedVals = ['email', 'birthdate', 'serie'];
            $filtered = [];
            foreach ($parts as $p) {
                if (in_array($p, $allowedVals, true)) {
                    $filtered[] = $p;
                }
            }
            $this->validations = array_values(array_unique($filtered));
        }

        if ($this->isSandbox) {
            $cfgUrl = trim($settings['firmaya_fea_url_sandbox'] ?? '');
            $this->feaBaseUrl = $this->normalizeSpotBaseUrl($cfgUrl ?: 'https://firmaya.idok.cl/api/');
            $this->feaBearerToken = trim(
                $settings['firmaya_fea_token_sandbox']
                ?? ($settings['firmaya_fea_key_sandbox'] ?? (getenv('FIRMAYA_FEA_TOKEN_SANDBOX') ?: ''))
            );

            $cfgFesUrl = trim($settings['firmaya_fes_url_sandbox'] ?? '');
            $this->fesBaseUrl = $this->normalizeFesBaseUrl($cfgFesUrl ?: 'https://wspx.idok.cl:8080/BpoWsFes-0.1/bpoRequest');
            $this->fesAuthToken = trim(
                $settings['firmaya_fes_token_sandbox']
                ?? ($settings['firmaya_fes_pass_sandbox'] ?? ($settings['firmaya_fes_user_sandbox'] ?? (getenv('FIRMAYA_FES_TOKEN_SANDBOX') ?: '')))
            );
            $this->fesConfigId = trim($settings['firmaya_fes_config_id_sandbox'] ?? '027') ?: '027';
        } else {
            $cfgUrl = trim($settings['firmaya_fea_url_production'] ?? '');
            $this->feaBaseUrl = $this->normalizeSpotBaseUrl($cfgUrl ?: 'https://firmaya.idok.cl/api/');
            $this->feaBearerToken = trim(
                $settings['firmaya_fea_token_production']
                ?? ($settings['firmaya_fea_key_production'] ?? (getenv('FIRMAYA_FEA_TOKEN_PRODUCTION') ?: ''))
            );

            $cfgFesUrl = trim($settings['firmaya_fes_url_production'] ?? '');
            $this->fesBaseUrl = $this->normalizeFesBaseUrl($cfgFesUrl ?: 'https://fes-api-prod.idok.cl:8080/BpoWsFes-0.1/bpoRequest');
            $this->fesAuthToken = trim(
                $settings['firmaya_fes_token_production']
                ?? ($settings['firmaya_fes_pass_production'] ?? ($settings['firmaya_fes_user_production'] ?? (getenv('FIRMAYA_FES_TOKEN_PRODUCTION') ?: '')))
            );
            $this->fesConfigId = trim($settings['firmaya_fes_config_id_production'] ?? '027') ?: '027';
        }
    }

    /**
     * Corrige URLs legacy (/api/v1/spot) a la Base URL oficial v140.0.0 (/api/)
     */
    private function normalizeSpotBaseUrl(string $url): string {
        $clean = rtrim(trim($url), '/');
        if (substr($clean, -12) === '/api/v1/spot') {
            $clean = substr($clean, 0, -12) . '/api';
        } elseif (substr($clean, -8) === '/v1/spot') {
            $clean = substr($clean, 0, -8);
        }
        return $clean . '/';
    }

    /**
     * Corrige URLs legacy de FES BPO al prefijo oficial BpoWsFes-0.1/bpoRequest
     */
    private function normalizeFesBaseUrl(string $url): string {
        $clean = rtrim(trim($url), '/');
        if (strpos($clean, '/bpo-ws/services/SignFES') !== false) {
            return $this->isSandbox
                ? 'https://wspx.idok.cl:8080/BpoWsFes-0.1/bpoRequest'
                : 'https://fes-api-prod.idok.cl:8080/BpoWsFes-0.1/bpoRequest';
        }
        if (substr($clean, -5) === '/sign') {
            $clean = substr($clean, 0, -5);
        } elseif (substr($clean, -8) === '/crtCert') {
            $clean = substr($clean, 0, -8);
        }
        return $clean;
    }

    /**
     * Formatea RUT chileno al estándar estricto exigido por FirmaYa Spot v140.0.0:
     * sin puntos y CON guion ("12345678-9" o "12345678-K") para evitar HTTP 422.
     */
    public static function formatRutForFirmaYa(string $rawRut): string {
        $alnum = strtoupper(preg_replace('/[^0-9kK]/', '', trim($rawRut)));
        if (strlen($alnum) < 2) {
            return $alnum;
        }
        $body = ltrim(substr($alnum, 0, -1), '0');
        if ($body === '') {
            $body = '0';
        }
        $dv = substr($alnum, -1);
        return $body . '-' . $dv;
    }

    /**
     * Resuelve dinámicamente el host activo (DEV / QA / PROD)
     */
    public static function resolveActiveBaseUrl(): string {
        if (class_exists('AppUrl')) {
            return rtrim(\AppUrl::getBaseUrl(), '/');
        }
        if (!empty($_SERVER['HTTP_HOST'])) {
            $host = strtolower(trim($_SERVER['HTTP_HOST']));
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
            return ($isHttps ? 'https://' : 'http://') . $host;
        }
        return rtrim(getenv('APP_URL') ?: 'https://sinnotario.cl', '/');
    }

    public function getProviderId(): string {
        return 'idok_firmaya';
    }

    public function getProviderName(): string {
        return 'FirmaYa / IDOK (FEA Spot v140 ClaveÚnica & FES BPO)';
    }

    public function isEnabled(): bool {
        return $this->enabled;
    }

    public function isSandbox(): bool {
        return $this->isSandbox;
    }

    public function getSkin(): string {
        return $this->skin;
    }

    public function isCveEnabled(): bool {
        return $this->enableCve;
    }

    public function isConfiguredFEA(): bool {
        return !empty($this->feaBearerToken);
    }

    public function isConfiguredFES(): bool {
        return !empty($this->fesAuthToken);
    }

    /**
     * Ejecuta petición HTTP POST autenticada contra FirmaYa Business API (TLS estricto verificado)
     */
    private function postSpotApi(string $endpointPath, array $payload): array {
        $url = $this->feaBaseUrl . ltrim($endpointPath, '/');
        $cleanToken = preg_replace('/^Bearer\s+/i', '', $this->feaBearerToken);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $cleanToken
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 45);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new Exception("Error de transporte TLS con FirmaYa Spot ({$endpointPath}): " . $err);
        }

        $decoded = json_decode((string)$resp, true);
        return [
            'http_code' => $httpCode,
            'data' => is_array($decoded) ? $decoded : [],
            'raw' => (string)$resp
        ];
    }

    // =========================================================================
    // 1. FIRMA ELECTRÓNICA SIMPLE ROBUSTA (FES — BpoWsFes-0.1 con Time Stamping)
    // =========================================================================

    public function signFES(int $documentId, array $signerData, string $pdfBinary): array {
        if (!$this->isEnabled()) {
            throw new Exception("El proveedor FirmaYa / IDOK está deshabilitado en la configuración general.");
        }

        $formattedRut = self::formatRutForFirmaYa((string)($signerData['rut'] ?? ''));

        // Si aún no se ha cargado el token comercial de FES, operar en Modo Emulador Certificado Sandbox
        if (!$this->isConfiguredFES()) {
            $simTrx = 'IDOK_FES_SIM_' . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 10));
            return [
                'success' => true,
                'simulated' => true,
                'provider' => $this->getProviderId(),
                'mode' => $this->isSandbox ? 'sandbox' : 'production',
                'transaction_id' => $simTrx,
                'metodo_firma' => 'FES_FIRMAYA',
                'signed_pdf' => null, // En simulación usa el motor PDF de SinNotario con constancia de firma
                'message' => 'Firma FES certificada en Modo Emulador Sandbox (pendiente token BpoWsFes-0.1).'
            ];
        }

        if ($formattedRut === '' || strpos($formattedRut, '-') === false) {
            throw new Exception("FirmaYa FES requiere un RUT chileno válido con dígito verificador (ej. 12345678-9).");
        }

        // Separar nombre y apellidos para BpoWsFes-0.1
        $fullName = trim((string)($signerData['nombre_completo'] ?? 'Compareciente SinNotario'));
        $parts = preg_split('/\s+/', $fullName);
        if (count($parts) >= 3) {
            $apellido = implode(' ', array_slice($parts, -2));
            $nombre = implode(' ', array_slice($parts, 0, -2));
        } elseif (count($parts) === 2) {
            $nombre = $parts[0];
            $apellido = $parts[1];
        } else {
            $nombre = $fullName;
            $apellido = '-';
        }

        $idRequest = 'SNFES' . $documentId . 'S' . ((int)($signerData['id'] ?? 0)) . 'T' . time();

        $payloadWs = [
            'id_request' => $idRequest,
            'config_id'  => $this->fesConfigId,
            'rut'        => $formattedRut,
            'nombre'     => $nombre,
            'apellido'   => $apellido,
            'email'      => trim((string)($signerData['email'] ?? 'contacto@sinnotario.cl')),
            'object'     => base64_encode($pdfBinary)
        ];

        $cleanFesToken = preg_replace('/^Bearer\s+/i', '', $this->fesAuthToken);
        $signEndpoint = rtrim($this->fesBaseUrl, '/') . '/sign';

        $ch = curl_init($signEndpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payloadWs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: ' . $cleanFesToken
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new Exception("Error de conexión con IDOK BpoWsFes-0.1: " . $err);
        }

        $json = json_decode((string)$resp, true);
        $b64Signed = $json['return_object'] ?? ($json['pdf_firmado_b64'] ?? '');

        if ($httpCode >= 200 && $httpCode < 300 && !empty($b64Signed)) {
            $decodedPdf = base64_decode((string)$b64Signed, true);
            if ($decodedPdf === false || substr($decodedPdf, 0, 4) !== '%PDF') {
                throw new Exception("IDOK FES devolvió un objeto base64 que no corresponde a un PDF válido.");
            }
            return [
                'success' => true,
                'simulated' => false,
                'provider' => $this->getProviderId(),
                'mode' => $this->isSandbox ? 'sandbox' : 'production',
                'transaction_id' => (string)($json['bpo_id'] ?? ($json['id_request'] ?? $idRequest)),
                'sign_count' => $json['sign_count'] ?? '1',
                'metodo_firma' => 'FES_FIRMAYA_X509',
                'signed_pdf' => $decodedPdf,
                'message' => (string)($json['message'] ?? 'Documento sellado exitosamente con Firma Simple X.509 + Time Stamping IDOK.')
            ];
        }

        $errMsg = $json['message'] ?? ($json['mensaje'] ?? "HTTP {$httpCode}");
        throw new Exception("IDOK FES rechazó la solicitud ({$httpCode}): " . $errMsg);
    }

    // =========================================================================
    // 2. FIRMA ELECTRÓNICA AVANZADA SPOT v140.0.0 (ClaveÚnica + VIMP + PIN 2 chars)
    // =========================================================================

    /**
     * PASO 1 del flujo Spot v140.0.0:
     * Crea la sesión local en `firmaya_spot_sessions` y llama a `POST corp/invitations/create`
     * con `spot: true` y `skin`, retornando la `signup_url` para redirigir al usuario a FirmaYa.
     */
    public function initiateFEASpot(int $documentId, array $signerData, string $pdfBinary, array $extraParams = []): array {
        if (!$this->isEnabled()) {
            throw new Exception("El proveedor FirmaYa / IDOK está deshabilitado en la consola administrativa.");
        }

        $signerId = (int)($signerData['id'] ?? 0);
        if ($signerId <= 0) {
            throw new Exception("ID de firmante inválido para iniciar flujo FEA Spot.");
        }

        $tipoDoc = strtoupper(trim((string)($signerData['tipo_documento'] ?? 'RUT')));
        if ($tipoDoc !== 'RUT') {
            throw new Exception("La Firma Electrónica Avanzada (FEA) con ClaveÚnica exige Cédula de Identidad / RUT chileno vigente.");
        }

        $formattedRut = self::formatRutForFirmaYa((string)($signerData['rut'] ?? ''));
        if ($formattedRut === '' || strpos($formattedRut, '-') === false) {
            throw new Exception("RUT del firmante inválido para FirmaYa Spot (formato requerido: 12345678-9).");
        }

        $email = trim((string)($signerData['email'] ?? ''));
        $phone = trim((string)($signerData['telefono'] ?? ''));
        $baseUrl = rtrim((string)($extraParams['base_url'] ?? self::resolveActiveBaseUrl()), '/');

        $sessionToken = bin2hex(random_bytes(24));
        $enrollSuccessUrl = "{$baseUrl}/firmaya-spot-return.php?action=enroll_success&st={$sessionToken}";
        $cancelEnrollUrl  = "{$baseUrl}/firmaya-spot-return.php?action=cancel_enroll&st={$sessionToken}";

        $pdo = Database::getInstance();

        // Modo Emulador Guiado E2E cuando aún no se ingresa el Bearer Token comercial de FirmaYa
        if (!$this->isConfiguredFEA()) {
            $simSignupUrl = "{$baseUrl}/firmaya-spot-return.php?action=sim_enrol&st={$sessionToken}";

            $stmtIns = $pdo->prepare("
                INSERT INTO firmaya_spot_sessions (
                    session_token, document_id, signer_id, rut_formatted, email, skin,
                    signup_url, is_simulated, status, raw_invitation_json
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'INVITED', ?)
            ");
            $stmtIns->execute([
                $sessionToken,
                $documentId,
                $signerId,
                $formattedRut,
                $email,
                $this->skin,
                $simSignupUrl,
                json_encode(['simulated' => true, 'mode' => $this->isSandbox ? 'sandbox' : 'production'])
            ]);

            return [
                'success' => true,
                'requires_redirect' => true,
                'simulated' => true,
                'provider' => $this->getProviderId(),
                'mode' => $this->isSandbox ? 'sandbox' : 'production',
                'session_token' => $sessionToken,
                'transaction_id' => 'SPOT_SIM_' . strtoupper(substr($sessionToken, 0, 12)),
                'metodo_firma' => 'FEA_CLAVEUNICA_SPOT',
                'signup_url' => $simSignupUrl,
                'auth_url' => $simSignupUrl,
                'message' => 'Redirigiendo a pasarela de enrolamiento FEA Spot (Modo Emulador Guiado Sandbox).'
            ];
        }

        // Validations dinámicas: solo incluir en validations los campos efectivamente presentes
        $activeValidations = [];
        foreach ($this->validations as $vField) {
            if ($vField === 'email' && $email !== '') {
                $activeValidations[] = 'email';
            } elseif ($vField === 'birthdate' && !empty($extraParams['birthdate'])) {
                $activeValidations[] = 'birthdate';
            } elseif ($vField === 'serie' && !empty($extraParams['serie'])) {
                $activeValidations[] = 'serie';
            }
        }

        // Payload oficial Paso 1 — 6.1.2 Crear invitación (v140.0.0)
        $invPayload = [
            'rut'                     => $formattedRut,
            'validations'             => $activeValidations,
            'cancel_enroll_redirect'  => $cancelEnrollUrl,
            'enroll_success_redirect' => $enrollSuccessUrl,
            'spot'                    => true,
            'skin'                    => $this->skin
        ];
        if ($email !== '') {
            $invPayload['email'] = $email;
        }
        if ($phone !== '') {
            $invPayload['phone'] = $phone;
        }
        if (!empty($extraParams['serie'])) {
            $invPayload['serie'] = preg_replace('/[^0-9A-Za-z]/', '', (string)$extraParams['serie']);
        }
        if (!empty($extraParams['birthdate'])) {
            $invPayload['birthdate'] = trim((string)$extraParams['birthdate']);
        }

        $res = $this->postSpotApi('corp/invitations/create', $invPayload);
        $httpCode = $res['http_code'];
        $data = $res['data'];

        if ($httpCode === 200 && !empty($data['signup_url'])) {
            $signupUrl = (string)$data['signup_url'];

            $stmtIns = $pdo->prepare("
                INSERT INTO firmaya_spot_sessions (
                    session_token, document_id, signer_id, rut_formatted, email, skin,
                    signup_url, is_simulated, status, raw_invitation_json
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 'INVITED', ?)
            ");
            $stmtIns->execute([
                $sessionToken,
                $documentId,
                $signerId,
                $formattedRut,
                $email,
                $this->skin,
                $signupUrl,
                $res['raw']
            ]);

            return [
                'success' => true,
                'requires_redirect' => true,
                'simulated' => false,
                'provider' => $this->getProviderId(),
                'mode' => $this->isSandbox ? 'sandbox' : 'production',
                'session_token' => $sessionToken,
                'transaction_id' => 'SPOT_' . strtoupper(substr($sessionToken, 0, 12)),
                'metodo_firma' => 'FEA_CLAVEUNICA_SPOT',
                'signup_url' => $signupUrl,
                'auth_url' => $signupUrl,
                'expires_in' => 600,
                'message' => 'Invitación FEA Spot creada en FirmaYa. Redirigiendo a enrolamiento ClaveÚnica + VIMP.'
            ];
        }

        $errDetail = $this->describeSpotHttpError($httpCode, $data, $res['raw']);
        throw new Exception("FirmaYa Spot (invitations/create) error: " . $errDetail);
    }

    /**
     * PASOS 2 y 4 del flujo Spot v140.0.0 (Ejecutados automáticamente al recibir `enroll_success_redirect`
     * dentro de la ventana activa de 10 minutos):
     * - Paso 2: `POST corp/groups/create` con `spot: true`, `skin` y PDF en base64 (`pdf`)
     * - Consulta `corp/groups/show` para capturar el `mxml_id` del documento creado
     * - Paso 4: `POST corp/groups/massive_sign` -> retorna `members[].sign_url`
     */
    public function createSpotGroupAndActivateSign(array $spotSession, string $docTitle, string $pdfBinary, string $postSignReturnUrl, string $cancelSignUrl = ''): array {
        $pdo = Database::getInstance();
        $sessionId = (int)$spotSession['id'];
        $sessionToken = (string)$spotSession['session_token'];
        $rut = (string)$spotSession['rut_formatted'];
        $email = (string)($spotSession['email'] ?? '');
        $skin = !empty($spotSession['skin']) ? (string)$spotSession['skin'] : $this->skin;

        // Si la sesión ya tenía sign_url generada dentro de los últimos 9 minutos (ej. recarga de página), reutilizarla
        if (
            ($spotSession['status'] ?? '') === 'SIGN_READY'
            && !empty($spotSession['sign_url'])
            && !empty($spotSession['window_expires_at'])
            && strtotime((string)$spotSession['window_expires_at']) > (time() + 30)
        ) {
            return [
                'success' => true,
                'group_id' => $spotSession['group_id'],
                'mxml_id' => $spotSession['mxml_id'],
                'sign_url' => $spotSession['sign_url'],
                'reused' => true
            ];
        }

        $enrolledAt = date('Y-m-d H:i:s');
        $windowExpiresAt = date('Y-m-d H:i:s', time() + 600);

        // Modo Emulador Guiado E2E
        if ((int)($spotSession['is_simulated'] ?? 0) === 1 || !$this->isConfiguredFEA()) {
            $baseUrl = self::resolveActiveBaseUrl();
            $simGroupId = 'sim_grp_' . substr($sessionToken, 0, 14);
            $simMxmlId  = 'sim_mxml_' . substr($sessionToken, 14, 14);
            $simSignUrl = "{$baseUrl}/firmaya-spot-return.php?action=sim_sign&st={$sessionToken}";

            $stmtUp = $pdo->prepare("
                UPDATE firmaya_spot_sessions
                SET group_id = ?,
                    mxml_id = ?,
                    sign_url = ?,
                    status = 'SIGN_READY',
                    enrolled_at = COALESCE(enrolled_at, ?),
                    window_expires_at = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $stmtUp->execute([$simGroupId, $simMxmlId, $simSignUrl, $enrolledAt, $windowExpiresAt, $sessionId]);

            return [
                'success' => true,
                'simulated' => true,
                'group_id' => $simGroupId,
                'mxml_id' => $simMxmlId,
                'sign_url' => $simSignUrl
            ];
        }

        // PASO 2: POST corp/groups/create (6.1.3)
        $cleanTitle = mb_substr(trim($docTitle) !== '' ? trim($docTitle) : "Documento SinNotario #{$spotSession['document_id']}", 0, 120);
        $groupName  = mb_substr("SinNotario #{$spotSession['document_id']} - {$rut} - " . date('Ymd_His'), 0, 120);

        $memberEntry = ['rut' => $rut];
        if ($email !== '') {
            $memberEntry['email'] = $email;
        }

        $groupPayload = [
            'group_name'    => $groupName,
            'document_name' => $cleanTitle,
            'members'       => [$memberEntry],
            'pdf'           => base64_encode($pdfBinary),
            'url_redirect'  => $postSignReturnUrl,
            'notify_users'  => false,
            'spot'          => true,
            'skin'          => $skin
        ];
        if ($cancelSignUrl !== '') {
            $groupPayload['cancel_url_redirect'] = $cancelSignUrl;
        }

        $grpRes = $this->postSpotApi('corp/groups/create', $groupPayload);
        if ($grpRes['http_code'] !== 200 || empty($grpRes['data']['id'])) {
            $errMsg = $this->describeSpotHttpError($grpRes['http_code'], $grpRes['data'], $grpRes['raw']);
            $pdo->prepare("UPDATE firmaya_spot_sessions SET status = 'ERROR', error_message = ?, raw_group_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$errMsg, $grpRes['raw'], $sessionId]);
            throw new Exception("FirmaYa Spot (groups/create): " . $errMsg);
        }

        $groupId = (string)$grpRes['data']['id'];

        // Verificar que el usuario figure en members (Enrolado) y no en nonexistent_members (6.1.3)
        if (!empty($grpRes['data']['nonexistent_members']) && empty($grpRes['data']['members'])) {
            $errMsg = "El RUT {$rut} no completó el enrolamiento Spot en FirmaYa o el certificado de 10 minutos expiró.";
            $pdo->prepare("UPDATE firmaya_spot_sessions SET group_id = ?, status = 'EXPIRED', error_message = ?, raw_group_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$groupId, $errMsg, $grpRes['raw'], $sessionId]);
            throw new Exception($errMsg);
        }

        // Capturar mxml_id del documento dentro del grupo (si viene en create o mediante groups/show 6.1.7)
        $mxmlId = null;
        if (!empty($grpRes['data']['documents'][0]['id'])) {
            $mxmlId = (string)$grpRes['data']['documents'][0]['id'];
        } else {
            try {
                $showData = $this->getSpotGroup($groupId);
                if (!empty($showData['documents'][0]['id'])) {
                    $mxmlId = (string)$showData['documents'][0]['id'];
                }
            } catch (\Throwable $eShow) {
                error_log("Aviso groups/show pre-massive_sign: " . $eShow->getMessage());
            }
        }

        // PASO 4: POST corp/groups/massive_sign (6.1.9)
        $massRes = $this->postSpotApi('corp/groups/massive_sign', ['id' => $groupId]);
        if ($massRes['http_code'] !== 200) {
            $errMsg = $this->describeSpotHttpError($massRes['http_code'], $massRes['data'], $massRes['raw']);
            $pdo->prepare("UPDATE firmaya_spot_sessions SET group_id = ?, mxml_id = ?, status = 'ERROR', error_message = ?, raw_group_json = ?, raw_massive_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$groupId, $mxmlId, $errMsg, $grpRes['raw'], $massRes['raw'], $sessionId]);
            throw new Exception("FirmaYa Spot (groups/massive_sign): " . $errMsg);
        }

        $signUrl = '';
        if (!empty($massRes['data']['members']) && is_array($massRes['data']['members'])) {
            foreach ($massRes['data']['members'] as $m) {
                $mRut = self::formatRutForFirmaYa((string)($m['rut'] ?? ''));
                if ($mRut === $rut && !empty($m['sign_url'])) {
                    $signUrl = (string)$m['sign_url'];
                    break;
                }
            }
            if ($signUrl === '' && !empty($massRes['data']['members'][0]['sign_url'])) {
                $signUrl = (string)$massRes['data']['members'][0]['sign_url'];
            }
        }

        if ($signUrl === '') {
            $errMsg = "FirmaYa massive_sign no retornó members[].sign_url para el firmante {$rut}.";
            $pdo->prepare("UPDATE firmaya_spot_sessions SET group_id = ?, mxml_id = ?, status = 'ERROR', error_message = ?, raw_group_json = ?, raw_massive_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$groupId, $mxmlId, $errMsg, $grpRes['raw'], $massRes['raw'], $sessionId]);
            throw new Exception($errMsg);
        }

        $stmtUpOk = $pdo->prepare("
            UPDATE firmaya_spot_sessions
            SET group_id = ?,
                mxml_id = ?,
                sign_url = ?,
                status = 'SIGN_READY',
                error_message = NULL,
                raw_group_json = ?,
                raw_massive_json = ?,
                enrolled_at = COALESCE(enrolled_at, ?),
                window_expires_at = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $stmtUpOk->execute([
            $groupId,
            $mxmlId,
            $signUrl,
            $grpRes['raw'],
            $massRes['raw'],
            $enrolledAt,
            $windowExpiresAt,
            $sessionId
        ]);

        return [
            'success' => true,
            'simulated' => false,
            'group_id' => $groupId,
            'mxml_id' => $mxmlId,
            'sign_url' => $signUrl
        ];
    }

    /**
     * 6.1.7 Obtener estado y documentos de un grupo (`POST corp/groups/show`)
     */
    public function getSpotGroup(string $groupId): array {
        $res = $this->postSpotApi('corp/groups/show', ['id' => $groupId]);
        if ($res['http_code'] === 200 && !empty($res['data'])) {
            return $res['data'];
        }
        throw new Exception("FirmaYa groups/show error: " . $this->describeSpotHttpError($res['http_code'], $res['data'], $res['raw']));
    }

    /**
     * PASO 6 — 6.1.11 Descargar documento PDF firmado (`POST corp/groups/download_document`)
     * Recibe `{ "mxml_id": "..." }` y retorna el binario decodificado desde `pdf64`.
     */
    public function downloadSpotDocument(string $mxmlId): string {
        $res = $this->postSpotApi('corp/groups/download_document', ['mxml_id' => $mxmlId]);
        if ($res['http_code'] === 200 && !empty($res['data']['pdf64'])) {
            $binary = base64_decode((string)$res['data']['pdf64'], true);
            if ($binary !== false && substr($binary, 0, 4) === '%PDF') {
                return $binary;
            }
            throw new Exception("El campo pdf64 retornado por FirmaYa no contiene un binario PDF válido.");
        }
        throw new Exception("FirmaYa download_document error: " . $this->describeSpotHttpError($res['http_code'], $res['data'], $res['raw']));
    }

    /**
     * 6.1.13 / 6.1.14 Activar o desactivar verificación pública mediante CVE en FirmaYa
     */
    public function setSpotCveVerification(string $mxmlId, bool $enable = true): array {
        $endpoint = $enable ? 'corp/mxmls/turn_on_cve_verification' : 'corp/mxmls/turn_off_cve_verification';
        $res = $this->postSpotApi($endpoint, ['mxml_id' => $mxmlId]);
        if ($res['http_code'] === 200) {
            return $res['data'];
        }
        throw new Exception("FirmaYa CVE toggle error: " . $this->describeSpotHttpError($res['http_code'], $res['data'], $res['raw']));
    }

    /**
     * Traduce códigos HTTP de la sección 6.3 de FirmaYa Business API v140.0.0
     */
    private function describeSpotHttpError(int $httpCode, array $data, string $raw): string {
        $apiMsg = $data['error'] ?? ($data['message'] ?? ($data['errors'] ?? ''));
        if (is_array($apiMsg)) {
            $apiMsg = json_encode($apiMsg, JSON_UNESCAPED_UNICODE);
        }
        $map = [
            400 => 'HTTP 400 Bad Request (falta cargo en grupo institucional o solicitud malformada)',
            401 => 'HTTP 401 Unauthorized (Bearer Token ausente, vencido o IP no autorizada en whitelist)',
            403 => 'HTTP 403 Forbidden (cuenta sin empresa asociada o modo opaco no habilitado)',
            404 => 'HTTP 404 Not Found (grupo o documento mxml_id no encontrado)',
            409 => 'HTTP 409 Conflict (el usuario de integración no tiene Unidad de Empresa asociada en FirmaYa)',
            422 => 'HTTP 422 Unprocessable Entity (RUT inválido sin guion, base64 inválido o falta spot/skin)',
            500 => 'HTTP 500 Error interno en FirmaYa',
            502 => 'HTTP 502 Bad Gateway (fallo de servicio externo en FirmaYa / ClaveÚnica)'
        ];
        $base = $map[$httpCode] ?? "HTTP {$httpCode}";
        $extra = trim((string)$apiMsg) !== '' ? trim((string)$apiMsg) : mb_substr(trim($raw), 0, 180);
        return $extra !== '' ? "{$base} — {$extra}" : $base;
    }

    public function checkStatus(string $transactionId): array {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("SELECT status, group_id, mxml_id, signed_at FROM firmaya_spot_sessions WHERE session_token = ? OR group_id = ? OR mxml_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$transactionId, $transactionId, $transactionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'provider' => $this->getProviderId(),
            'transaction_id' => $transactionId,
            'status' => $row['status'] ?? 'PENDING',
            'group_id' => $row['group_id'] ?? null,
            'mxml_id' => $row['mxml_id'] ?? null,
            'signed_at' => $row['signed_at'] ?? null,
            'checked_at' => date('Y-m-d H:i:s')
        ];
    }
}
