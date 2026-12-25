<?php
/**
 * Servicio Finalizador de Firmas Criptográficas (SOL-0503)
 * SinNotario.cl - Keystone Advisors SpA
 *
 * Centraliza de forma idempotente:
 * - Almacenamiento del binario PDF firmado (FEA Spot X.509 o FES X.509) en Cloudflare R2
 *   SIN sobrescribir la firma criptográfica con FPDF cuando proviene de IDOK o es PDF propio.
 * - Actualización de `document_signers`, `documents`, `worker_documents` / `b2b_batch_items`
 * - Deducción de inventario en `StockAlertService` y registro forense en `audit_logs`.
 */

namespace Services\Signing;

use Database;
use DocumentPdfService;
use Exception;
use PDO;
use StockAlertService;
use StorageR2Adapter;

require_once __DIR__ . '/../../../database/Database.php';
require_once __DIR__ . '/../../../api/adapters/StorageR2Adapter.php';
require_once __DIR__ . '/../DocumentPdfService.php';
require_once __DIR__ . '/../StockAlertService.php';

class SignatureFinalizerService {

    /**
     * Recupera el binario PDF vigente de un documento desde Cloudflare R2 (o lo genera si es plantilla sin R2 previo)
     */
    public static function fetchCurrentDocumentPdf(int $documentId, ?string $existingR2Key = null): string {
        $r2 = new StorageR2Adapter();
        $pdfBinary = '';

        if (!empty($existingR2Key)) {
            $content = $r2->getDocumentContent($existingR2Key);
            if (!empty($content) && substr($content, 0, 4) === '%PDF') {
                $pdfBinary = $content;
            }
        }

        if ($pdfBinary === '') {
            $pdo = Database::getInstance();
            $stDoc = $pdo->prepare("SELECT template_id, pdf_r2_key FROM documents WHERE id = ?");
            $stDoc->execute([$documentId]);
            $docRow = $stDoc->fetch(PDO::FETCH_ASSOC);

            if (!empty($docRow['pdf_r2_key']) && $docRow['pdf_r2_key'] !== $existingR2Key) {
                $content = $r2->getDocumentContent($docRow['pdf_r2_key']);
                if (!empty($content) && substr($content, 0, 4) === '%PDF') {
                    $pdfBinary = $content;
                }
            }

            if ($pdfBinary === '' && !empty($docRow['template_id'])) {
                $vaultRes = DocumentPdfService::generateAndVaultDocument($documentId);
                if (!empty($vaultRes['pdf_binary']) && substr($vaultRes['pdf_binary'], 0, 4) === '%PDF') {
                    $pdfBinary = $vaultRes['pdf_binary'];
                }
            }
        }

        return $pdfBinary;
    }

    /**
     * Finaliza idempotentemente la firma de un compareciente y actualiza la bóveda R2.
     *
     * @param int         $signerId          ID en document_signers
     * @param string      $metodoRegistrado  Ej. 'FEA_CLAVEUNICA_SPOT', 'FES_FIRMAYA_X509', 'FES_FIRMAYA', 'FES_KEYSTONE_R2'
     * @param array       $evidencePayload   Evidencia JSON a guardar en document_signers.evidencia_firma
     * @param string|null $providerSignedPdf Binario PDF retornado por IDOK/FirmaYa con certificado X.509 incrustado (si existe)
     * @param string      $ip                IP de origen
     * @param string      $userAgent         User-Agent
     */
    public static function completeSignerSignature(
        int $signerId,
        string $metodoRegistrado,
        array $evidencePayload,
        ?string $providerSignedPdf = null,
        string $ip = '',
        string $userAgent = ''
    ): array {
        $pdo = Database::getInstance();

        $stmtSig = $pdo->prepare("
            SELECT s.*, d.codigo_verificacion, d.tipo_firma, d.template_id, d.pdf_r2_key, d.pdf_sha256, d.estado AS doc_estado
            FROM document_signers s
            JOIN documents d ON s.document_id = d.id
            WHERE s.id = ?
            LIMIT 1
        ");
        $stmtSig->execute([$signerId]);
        $signer = $stmtSig->fetch(PDO::FETCH_ASSOC);

        if (!$signer) {
            throw new Exception("Compareciente #{$signerId} no encontrado.");
        }

        $docId = (int)$signer['document_id'];
        $verifCode = (string)$signer['codigo_verificacion'];
        $tipoFirma = strtoupper((string)($signer['tipo_firma'] ?: 'FES'));
        $r2Key = !empty($signer['pdf_r2_key']) ? (string)$signer['pdf_r2_key'] : "documents/{$verifCode}.pdf";
        $hasRealX509Pdf = (!empty($providerSignedPdf) && substr($providerSignedPdf, 0, 4) === '%PDF');

        // Idempotencia: si ya estaba FIRMADO, solo actualizar el binario X.509 si recién llegó por callback
        $wasAlreadySigned = (($signer['estado_firma'] ?? '') === 'FIRMADO');

        if ($hasRealX509Pdf) {
            $r2 = new StorageR2Adapter();
            $r2->uploadDocument($r2Key, $providerSignedPdf, 'application/pdf');
            $newSha256 = hash('sha256', $providerSignedPdf);
            $pdo->prepare("UPDATE documents SET pdf_r2_key = ?, pdf_sha256 = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$r2Key, $newSha256, $docId]);
        }

        $now = date('Y-m-d H:i:s');
        $resolvedIp = $ip !== '' ? $ip : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $resolvedUa = $userAgent !== '' ? $userAgent : ($_SERVER['HTTP_USER_AGENT'] ?? 'FirmaYa-Webhook');

        if (!$wasAlreadySigned) {
            $stmtUpd = $pdo->prepare("
                UPDATE document_signers
                SET estado_firma = 'FIRMADO',
                    metodo_firma = ?,
                    fecha_firma = ?,
                    ip_firma = ?,
                    user_agent_firma = ?,
                    evidencia_firma = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([
                $metodoRegistrado,
                $now,
                $resolvedIp,
                $resolvedUa,
                json_encode($evidencePayload, JSON_UNESCAPED_UNICODE),
                $signerId
            ]);

            // Deducir 1 firma del stock contratado y evaluar alerta temprana al 30%
            try {
                StockAlertService::consumeSignature($tipoFirma, 1, $docId);
            } catch (\Throwable $eStock) {
                error_log("Aviso StockAlertService en firma #{$signerId}: " . $eStock->getMessage());
            }

            // Registrar en bitácora forense audit_logs
            try {
                $curHashStmt = $pdo->prepare("SELECT pdf_sha256 FROM documents WHERE id = ?");
                $curHashStmt->execute([$docId]);
                $curHash = (string)($curHashStmt->fetchColumn() ?: '');

                $pdo->prepare("
                    INSERT INTO audit_logs (document_id, evento, descripcion, ip, hash_estado)
                    VALUES (?, 'FIRMA_ESTAMPADA', ?, ?, ?)
                ")->execute([
                    $docId,
                    "Compareciente {$signer['nombre_completo']} ({$signer['rut']}) firmó mediante {$metodoRegistrado}.",
                    $resolvedIp,
                    $curHash
                ]);
            } catch (\Throwable $eAud) {
                error_log("Aviso audit_logs en firma #{$signerId}: " . $eAud->getMessage());
            }
        }

        // Verificar si quedan firmantes pendientes en el documento
        $stPend = $pdo->prepare("SELECT COUNT(*) FROM document_signers WHERE document_id = ? AND estado_firma != 'FIRMADO'");
        $stPend->execute([$docId]);
        $pendientes = (int)$stPend->fetchColumn();

        if ($pendientes === 0) {
            $pdo->prepare("UPDATE documents SET estado = 'COMPLETADO', updated_at = ? WHERE id = ?")
                ->execute([$now, $docId]);

            // Solo regenerar vía FPDF si:
            // 1) NO vino un PDF X.509 real desde FirmaYa/IDOK en esta firma,
            // 2) Ningún firmante previo estampó un certificado X.509 real (para jamás romper firmas criptográficas del PSC), y
            // 3) El documento proviene de una plantilla redactada (template_id IS NOT NULL), no de un PDF externo subido por el usuario.
            if (!$hasRealX509Pdf && !empty($signer['template_id'])) {
                $stAnyX509 = $pdo->prepare("
                    SELECT COUNT(*) FROM document_signers
                    WHERE document_id = ?
                      AND (metodo_firma IN ('FEA_CLAVEUNICA_SPOT', 'FES_FIRMAYA_X509') AND evidencia_firma LIKE '%\"simulated\":false%')
                ");
                $stAnyX509->execute([$docId]);
                $hasPriorX509 = ((int)$stAnyX509->fetchColumn()) > 0;

                if (!$hasPriorX509) {
                    try {
                        DocumentPdfService::generateAndVaultDocument($docId);
                    } catch (\Throwable $ePdf) {
                        error_log("Aviso regenerando PDF local completado #{$docId}: " . $ePdf->getMessage());
                    }
                }
            }

            // Sincronizar tablas B2B si el documento pertenece a una nómina o expediente laboral
            try {
                $stFinalDoc = $pdo->prepare("SELECT pdf_r2_key, pdf_sha256 FROM documents WHERE id = ?");
                $stFinalDoc->execute([$docId]);
                $finalDoc = $stFinalDoc->fetch(PDO::FETCH_ASSOC);

                $pdo->prepare("UPDATE worker_documents SET estado_firma = 'COMPLETADO', pdf_r2_key = COALESCE(?, pdf_r2_key), pdf_sha256 = COALESCE(?, pdf_sha256) WHERE document_id = ?")
                    ->execute([$finalDoc['pdf_r2_key'] ?? null, $finalDoc['pdf_sha256'] ?? null, $docId]);

                $pdo->prepare("UPDATE b2b_batch_items SET status = 'FIRMADO', fecha_firma = ? WHERE document_id = ?")
                    ->execute([$now, $docId]);
            } catch (\Throwable $eB2b) {
                // Silencioso si no aplica
            }
        }

        return [
            'signer_id' => $signerId,
            'document_id' => $docId,
            'codigo_verificacion' => $verifCode,
            'already_signed' => $wasAlreadySigned,
            'documento_completado' => ($pendientes === 0),
            'pendientes_restantes' => $pendientes,
            'metodo_firma' => $metodoRegistrado
        ];
    }
}
