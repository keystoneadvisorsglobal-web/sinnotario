<?php
/**
 * Servicio de Gestión y Procesamiento B2B Corporativo - SinNotario.cl
 * Keystone Advisors
 */

require_once __DIR__ . '/../../database/Database.php';
require_once __DIR__ . '/DocumentPdfService.php';

class B2BService {

    /**
     * Valida y formatea un RUT chileno usando Módulo 11
     */
    public static function validateAndFormatRut($rutRaw) {
        $clean = preg_replace('/[^0-9kK]/', '', (string)$rutRaw);
        if (strlen($clean) < 2) {
            return ['valid' => false, 'rut' => $rutRaw, 'clean' => $clean];
        }

        $cuerpo = substr($clean, 0, -1);
        $dv = strtoupper(substr($clean, -1));

        $suma = 0;
        $multiplo = 2;
        for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
            $suma += (int)$cuerpo[$i] * $multiplo;
            $multiplo = $multiplo < 7 ? $multiplo + 1 : 2;
        }

        $dvEsperado = 11 - ($suma % 11);
        $dvCalculado = $dvEsperado == 11 ? '0' : ($dvEsperado == 10 ? 'K' : (string)$dvEsperado);

        $isValid = ($dv === $dvCalculado && (int)$cuerpo > 50000);
        $formatted = number_format((int)$cuerpo, 0, '', '.') . '-' . $dv;

        return [
            'valid' => $isValid,
            'rut' => $formatted,
            'clean' => $cuerpo . $dv
        ];
    }

    /**
     * Obtiene o crea la empresa vinculada a un usuario o por RUT
     */
    public static function getOrCreateCompany($userId, $companyData) {
        $pdo = Database::getInstance();

        $rutRes = self::validateAndFormatRut($companyData['rut'] ?? '');
        $rut = $rutRes['rut'];
        $razonSocial = trim($companyData['razon_social'] ?? 'Empresa Sin Notario');

        $stmt = $pdo->prepare("SELECT * FROM companies WHERE rut = ? OR (user_id IS NOT NULL AND user_id = ?)");
        $stmt->execute([$rut, $userId]);
        $company = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$company) {
            // Obtener el precio base configurado para carga de PDF propio como tarifa estándar por defecto
            $stmtBaseTarifa = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_base_subir_pdf'");
            $stmtBaseTarifa->execute();
            $baseTarifaVal = $stmtBaseTarifa->fetchColumn();
            $tarifaInicialClp = ($baseTarifaVal !== false && is_numeric($baseTarifaVal)) ? (int)$baseTarifaVal : 7990;

            $stmtIns = $pdo->prepare("
                INSERT INTO companies (
                    user_id, rut, razon_social, giro, direccion, comuna, ciudad,
                    rep_legal_nombre, rep_legal_rut, rep_legal_email,
                    whatsapp_phone, whatsapp_instance_id,
                    plan_nombre, plan_estado, firmas_totales_plan, firmas_utilizadas, costo_mensual_uf, costo_firma_extra_clp,
                    modalidad_cobro, saldo_firmas_prepago, umbral_max_postpago, gasto_acumulado_periodo, tarifa_tramo_clp
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PLAN_INICIAL', 'ACTIVO', 0, 0, 0, ?, 'PREPAGO', 0, 0, 0, ?)
            ");
            $stmtIns->execute([
                $userId,
                $rut,
                $razonSocial,
                $companyData['giro'] ?? 'Servicios Generales',
                $companyData['direccion'] ?? 'Av. Providencia 1208',
                $companyData['comuna'] ?? 'Providencia',
                $companyData['ciudad'] ?? 'Santiago',
                $companyData['rep_legal_nombre'] ?? 'Representante Legal',
                $companyData['rep_legal_rut'] ?? $rut,
                $companyData['rep_legal_email'] ?? 'contacto@empresa.cl',
                $companyData['whatsapp_phone'] ?? '+56984180479',
                'sinnotario-b2b-' . substr(md5(uniqid()), 0, 8),
                $tarifaInicialClp,
                $tarifaInicialClp
            ]);
            $companyId = $pdo->lastInsertId();
            $stmt = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
            $stmt->execute([$companyId]);
            $company = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            // Actualizar si viene data nueva
            if (!empty($companyData['razon_social'])) {
                $stmtUpd = $pdo->prepare("
                    UPDATE companies SET
                        razon_social = COALESCE(?, razon_social),
                        rep_legal_nombre = COALESCE(?, rep_legal_nombre),
                        rep_legal_rut = COALESCE(?, rep_legal_rut),
                        rep_legal_email = COALESCE(?, rep_legal_email),
                        updated_at = datetime('now')
                    WHERE id = ?
                ");
                $stmtUpd->execute([
                    $companyData['razon_social'] ?? null,
                    $companyData['rep_legal_nombre'] ?? null,
                    $companyData['rep_legal_rut'] ?? null,
                    $companyData['rep_legal_email'] ?? null,
                    $company['id']
                ]);
            }
        }

        return $company;
    }

    /**
     * Procesa y valida un lote de registros (filas de nómina)
     */
    public static function processBatchUpload($userId, $companyId, $titulo, $templateSlug, array $rows, $tipoFirma = 'FES', $isSimulation = 0, $simulationEmail = null) {
        $pdo = Database::getInstance();
        $tipoFirma = strtoupper($tipoFirma) === 'FEA' ? 'FEA' : 'FES';
        $isSimulation = !empty($isSimulation) ? 1 : 0;
        $simulationEmail = $simulationEmail ? trim($simulationEmail) : null;

        $totalRecords = count($rows);
        $validRecords = 0;
        $invalidRecords = 0;
        $processedRows = [];

        foreach ($rows as $idx => $r) {
            $filaNum = $idx + 1;
            $nombre = trim($r['nombre'] ?? ($r['colaborador_nombre'] ?? ''));
            $rawRut = trim($r['rut'] ?? ($r['colaborador_rut'] ?? ''));
            $email = trim($r['email'] ?? ($r['colaborador_email'] ?? ''));
            // En modo simulación, el correo de destino siempre es el correo indicado para el ensayo
            if ($isSimulation && !empty($simulationEmail)) {
                $email = $simulationEmail;
            }
            $tel = trim($r['telefono'] ?? ($r['colaborador_telefono'] ?? ($r['tel'] ?? '')));
            $cargo = trim($r['cargo'] ?? 'Colaborador');
            $sueldo = trim($r['sueldo'] ?? '500.000');

            $rutInfo = self::validateAndFormatRut($rawRut);
            $isValid = true;
            $errors = [];

            if (empty($nombre)) {
                $isValid = false;
                $errors[] = 'Nombre obligatorio';
            }
            if (!$rutInfo['valid']) {
                $isValid = false;
                $errors[] = 'RUT inválido (Módulo 11)';
            }
            if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $isValid = false;
                $errors[] = 'Email con formato inválido';
            }

            if ($isValid) {
                $validRecords++;
            } else {
                $invalidRecords++;
            }

            $processedRows[] = [
                'fila_num' => $filaNum,
                'colaborador_nombre' => $nombre,
                'colaborador_rut' => $rutInfo['rut'],
                'colaborador_email' => $email,
                'colaborador_telefono' => $tel,
                'cargo' => $cargo,
                'sueldo' => $sueldo,
                'is_valid' => $isValid ? 1 : 0,
                'error_detalle' => !empty($errors) ? implode(', ', $errors) : null,
                'datos_extra' => json_encode($r, JSON_UNESCAPED_UNICODE)
            ];
        }

        $batchHash = hash('sha256', $titulo . microtime(true) . json_encode($rows));

        // Insertar cabecera de lote
        $stmtBatch = $pdo->prepare("
            INSERT INTO b2b_batches (
                company_id, user_id, titulo, template_slug, tipo_firma,
                total_records, valid_records, invalid_records,
                status, batch_hash, is_simulation, simulation_email
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'BORRADOR', ?, ?, ?)
        ");
        $stmtBatch->execute([
            $companyId,
            $userId,
            $titulo,
            $templateSlug,
            $tipoFirma,
            $totalRecords,
            $validRecords,
            $invalidRecords,
            $batchHash,
            $isSimulation,
            $simulationEmail
        ]);
        $batchId = $pdo->lastInsertId();

        // Insertar items de lote
        $stmtItem = $pdo->prepare("
            INSERT INTO b2b_batch_items (
                batch_id, fila_num, colaborador_nombre, colaborador_rut,
                colaborador_email, colaborador_telefono, cargo, sueldo,
                datos_extra, is_valid, error_detalle, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDIENTE')
        ");

        foreach ($processedRows as &$pr) {
            $stmtItem->execute([
                $batchId,
                $pr['fila_num'],
                $pr['colaborador_nombre'],
                $pr['colaborador_rut'],
                $pr['colaborador_email'],
                $pr['colaborador_telefono'],
                $pr['cargo'],
                $pr['sueldo'],
                $pr['datos_extra'],
                $pr['is_valid'],
                $pr['error_detalle']
            ]);
            $pr['id'] = $pdo->lastInsertId();
        }

        return [
            'batch_id' => $batchId,
            'titulo' => $titulo,
            'template_slug' => $templateSlug,
            'total_records' => $totalRecords,
            'valid_records' => $validRecords,
            'invalid_records' => $invalidRecords,
            'batch_hash' => $batchHash,
            'items' => $processedRows
        ];
    }

    /**
     * Genera y firma en lote todos los contratos válidos de un batch
     */
    public static function signBatch($batchId, $repLegalData) {
        $pdo = Database::getInstance();

        $stmtBatch = $pdo->prepare("
            SELECT b.*, c.id as comp_id, c.razon_social, c.rut as empresa_rut, c.direccion as empresa_dir,
                   c.rep_legal_nombre, c.rep_legal_rut, c.plan_nombre, c.plan_estado,
                   c.firmas_totales_plan, c.firmas_utilizadas, c.costo_firma_extra_clp,
                   c.modalidad_cobro, c.saldo_firmas_prepago, c.saldo_firmas_fea, c.umbral_max_postpago,
                   c.gasto_acumulado_periodo, c.tarifa_tramo_clp
            FROM b2b_batches b
            LEFT JOIN companies c ON b.company_id = c.id
            WHERE b.id = ?
        ");
        $stmtBatch->execute([$batchId]);
        $batch = $stmtBatch->fetch(PDO::FETCH_ASSOC);

        if (!$batch) {
            throw new Exception("Lote B2B no encontrado.");
        }

        // Obtener items válidos
        $stmtItems = $pdo->prepare("SELECT * FROM b2b_batch_items WHERE batch_id = ? AND is_valid = 1");
        $stmtItems->execute([$batchId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        if (empty($items)) {
            throw new Exception("El lote no contiene registros válidos para emitir contratos.");
        }

        $itemsCount = count($items);

        // Validar estado del plan de la empresa
        if ($batch['plan_estado'] === 'SUSPENDIDO' || $batch['plan_estado'] === 'VENCIDO') {
            throw new Exception("El plan corporativo de su empresa se encuentra " . $batch['plan_estado'] . ". Regularice su suscripción para continuar firmando.");
        }

        // Validar Financieramente: PREPAGO vs POSTPAGO (Dual FES / FEA)
        $isSimulation = !empty($batch['is_simulation']);
        $tipoFirma = strtoupper($batch['tipo_firma'] ?? 'FES') === 'FEA' ? 'FEA' : 'FES';
        $modalidad = $batch['modalidad_cobro'] ?: 'PREPAGO';
        $saldoCol = $tipoFirma === 'FEA' ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';
        $saldoDisponible = (int)($batch[$saldoCol] ?? 0);
        $tipoLabel = $tipoFirma === 'FEA' ? 'Firma Avanzada ClaveÚnica (FEA)' : 'Firma Simple (FES)';

        $umbralPostpago = (int)($batch['umbral_max_postpago'] ?? 200);
        $firmasUsadas = (int)($batch['firmas_utilizadas'] ?? 0);
        $tarifaUnit = (int)($batch['tarifa_tramo_clp'] ?: 2490);

        if (!$isSimulation) {
            if ($modalidad === 'PREPAGO') {
                if ($saldoDisponible < $itemsCount) {
                    throw new Exception("Saldo de firmas prepagadas insuficiente. Su bolsa actual de {$tipoLabel} tiene {$saldoDisponible} firmas disponibles y el lote requiere {$itemsCount}. Por favor recargue un pack de {$tipoLabel}.");
                }
            } else {
                // POSTPAGO: Validar que no sobrepase el umbral de crédito
                if (($firmasUsadas + $itemsCount) > $umbralPostpago) {
                    throw new Exception("Límite de sobregiro alcanzado para modalidad Postpago ({$umbralPostpago} firmas). Consumo proyectado: " . ($firmasUsadas + $itemsCount) . ". Solicite ampliación de umbral a Keystone Advisors.");
                }
            }
        }

        // Obtener template (soporta oficiales y company_templates personalizadas)
        $templateSlug = $batch['template_slug'] ?: 'contrato-individual-trabajo';
        $companyTemplate = null;
        $templateId = 1;

        if (is_numeric($templateSlug)) {
            $stmtCustomTpl = $pdo->prepare("SELECT * FROM company_templates WHERE id = ?");
            $stmtCustomTpl->execute([(int)$templateSlug]);
            $companyTemplate = $stmtCustomTpl->fetch(PDO::FETCH_ASSOC);
        }

        if (!$companyTemplate) {
            $stmtTpl = $pdo->prepare("SELECT * FROM templates WHERE slug = ?");
            $stmtTpl->execute([$templateSlug]);
            $template = $stmtTpl->fetch(PDO::FETCH_ASSOC);
            $templateId = $template ? $template['id'] : 1;
        } else {
            $template = ['id' => 1, 'nombre' => $companyTemplate['titulo'], 'slug' => $companyTemplate['slug']];
            $templateId = 1;
        }

        $signedCount = 0;
        $batchDocsMeta = [];
        $now = date('Y-m-d H:i:s');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $repNombre = !empty($repLegalData['nombre']) ? $repLegalData['nombre'] : ($batch['rep_legal_nombre'] ?: 'Representante Legal');
        $repRut = !empty($repLegalData['rut']) ? $repLegalData['rut'] : ($batch['rep_legal_rut'] ?: '17.297.004-4');
        
        // En simulación, el correo del representante y el del trabajador deben ser el correo del usuario que simula
        if ($isSimulation) {
            $simMail = !empty($batch['simulation_email']) ? $batch['simulation_email'] : (!empty($repLegalData['email']) ? $repLegalData['email'] : '');
            $repEmail = !empty($simMail) ? $simMail : (!empty($repLegalData['email']) ? $repLegalData['email'] : 'contacto@sinnotario.cl');
        } else {
            $repEmail = !empty($repLegalData['email']) ? $repLegalData['email'] : ($batch['rep_legal_email'] ?: 'contacto@sinnotario.cl');
        }

        foreach ($items as $item) {
            $code = 'SN-B2B-' . strtoupper(substr(md5(uniqid($item['id'], true)), 0, 8));
            $docTitle = $companyTemplate ? ($companyTemplate['titulo'] . ' - ' . $item['colaborador_nombre']) : ("Contrato Individual de Trabajo - {$item['colaborador_nombre']}");

            $extraCols = !empty($item['datos_extra']) ? json_decode($item['datos_extra'], true) : [];
            if (!is_array($extraCols)) $extraCols = [];

            $formData = array_merge($extraCols, [
                'f_modalidad' => 'estandar',
                'f_empleador_razon' => $batch['razon_social'] ?: 'Keystone Advisors SpA',
                'f_empleador_rut' => $batch['empresa_rut'] ?: '78.089.686-8',
                'f_empleador_rep_nombre' => $repNombre,
                'f_empleador_rep_rut' => $repRut,
                'f_trabajador_nombre' => $item['colaborador_nombre'],
                'f_trabajador_rut' => $item['colaborador_rut'],
                'f_trabajador_email' => $item['colaborador_email'],
                'f_trabajador_cargo' => $item['cargo'],
                'f_trabajador_sueldo' => $item['sueldo'],
                'company_template_id' => $companyTemplate ? $companyTemplate['id'] : null,
                'f_custom_body' => $companyTemplate ? $companyTemplate['cuerpo_texto'] : null
            ]);

            // Crear documento individual en tabla documents
            $stmtDoc = $pdo->prepare("
                INSERT INTO documents (
                    codigo_verificacion, template_id, user_id, titulo,
                    estado, datos_formulario, estado_pago, monto_pagado, tipo_firma, is_simulation
                ) VALUES (?, ?, ?, ?, 'PENDIENTE_FIRMAS', ?, 'PAGADO', 4990, ?, ?)
            ");
            $stmtDoc->execute([
                $code,
                $templateId,
                $batch['user_id'],
                $docTitle,
                json_encode($formData, JSON_UNESCAPED_UNICODE),
                $tipoFirma,
                $isSimulation ? 1 : 0
            ]);
            $docId = $pdo->lastInsertId();

            // Firmante 1: Empleador (en FEA real queda PENDIENTE hasta completar FirmaYa Spot en 1 solo acto)
            $isRealBatchFea = ($tipoFirma === 'FEA' && !$isSimulation);
            $repEstado = $isRealBatchFea ? 'PENDIENTE' : 'FIRMADO';
            $repMetodo = $isRealBatchFea ? 'FEA_CLAVEUNICA_SPOT' : 'FEA';
            $tokenRep = bin2hex(random_bytes(16));
            $stmtRep = $pdo->prepare("
                INSERT INTO document_signers (
                    document_id, rol_firmante, rut, tipo_documento, nombre_completo,
                    es_representante, empresa_razon_social, empresa_rut,
                    email, telefono, orden_firma, token_acceso, estado_firma,
                    metodo_firma, fecha_firma, ip_firma
                ) VALUES (?, 'EMPLEADOR', ?, 'RUT', ?, 1, ?, ?, ?, '+56984180479', 1, ?, ?, ?, ?, ?)
            ");
            $stmtRep->execute([
                $docId,
                $repRut,
                $repNombre,
                $batch['razon_social'] ?: 'Keystone Advisors SpA',
                $batch['empresa_rut'] ?: '78.089.686-8',
                $repEmail,
                $tokenRep,
                $repEstado,
                $repMetodo,
                $isRealBatchFea ? null : $now,
                $isRealBatchFea ? null : $ip
            ]);
            $repSignerId = (int)$pdo->lastInsertId();

            // Firmante 2: Colaborador (convocado por correo/WhatsApp con FES o FEA según lote)
            $tokenColab = bin2hex(random_bytes(16));
            $stmtColab = $pdo->prepare("
                INSERT INTO document_signers (
                    document_id, rol_firmante, rut, tipo_documento, nombre_completo,
                    es_representante, email, telefono, orden_firma, token_acceso,
                    estado_firma, metodo_firma
                ) VALUES (?, 'TRABAJADOR', ?, 'RUT', ?, 0, ?, ?, 2, ?, 'NOTIFICADO', ?)
            ");
            $stmtColab->execute([
                $docId,
                $item['colaborador_rut'],
                $item['colaborador_nombre'],
                $item['colaborador_email'],
                $item['colaborador_telefono'],
                $tokenColab,
                $tipoFirma
            ]);

            // Generar PDF y almacenar en R2/Local
            $pdfResult = [];
            try {
                $pdfResult = DocumentPdfService::generateAndVaultDocument($docId);

                if (!empty($pdfResult['pdf_sha256'])) {
                    $stmtUpdDoc = $pdo->prepare("UPDATE documents SET pdf_sha256 = ?, pdf_r2_key = ? WHERE id = ?");
                    $stmtUpdDoc->execute([$pdfResult['pdf_sha256'], $pdfResult['r2_key'] ?? null, $docId]);
                }
            } catch (Exception $ePdf) {
                error_log("Error generando PDF para batch item {$item['id']}: " . $ePdf->getMessage());
            }

            if ($isRealBatchFea) {
                $batchDocsMeta[] = [
                    'document_id' => (int)$docId,
                    'signer_id'   => $repSignerId,
                    'titulo'      => $docTitle,
                    'pdf_r2_key'  => $pdfResult['r2_key'] ?? null
                ];
            }

            // Actualizar item
            $stmtUpdItem = $pdo->prepare("
                UPDATE b2b_batch_items
                SET document_id = ?, status = ?, fecha_firma = ?
                WHERE id = ?
            ");
            $stmtUpdItem->execute([
                $docId,
                $isRealBatchFea ? 'PENDIENTE_FIRMA_GERENTE' : 'FIRMADO',
                $isRealBatchFea ? null : $now,
                $item['id']
            ]);

            // Paso 2: Vincular o actualizar Expediente Digital del Trabajador (worker_folders) - Solo si NO es simulación
            if (!$isSimulation) {
                try {
                    self::linkWorkerFolderDocument(
                        $batch['company_id'],
                        $item['colaborador_rut'],
                        $item['colaborador_nombre'],
                        $item['colaborador_email'],
                        $item['colaborador_telefono'],
                        $item['cargo'],
                        $docId,
                        'CONTRATO_INICIAL',
                        $docTitle,
                        $pdfResult['pdf_sha256'] ?? null,
                        $pdfResult['r2_key'] ?? null
                    );
                } catch (Exception $eExp) {
                    error_log("Error vinculando expediente digital: " . $eExp->getMessage());
                }
            }

            // Paso 3: Despacho de notificación de firma
            $destEmail = $isSimulation ? ($batch['simulation_email'] ?: $item['colaborador_email']) : $item['colaborador_email'];
            if (!empty($destEmail) && filter_var($destEmail, FILTER_VALIDATE_EMAIL)) {
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443;
                $host = $_SERVER['HTTP_HOST'] ?? '';
                $baseUrl = !empty($host) ? (($isHttps ? 'https://' : 'http://') . $host) : (getenv('APP_URL') ?: 'https://sinnotario.cl');
                $signUrl = rtrim($baseUrl, '/') . "/firmar.php?code={$code}&token={$tokenColab}";
                $empresaNombre = $batch['razon_social'] ?: 'Keystone Advisors SpA';
                
                if ($isSimulation) {
                    $emailSubject = "[PILOTO DE PRUEBA] Simulación de Firma: {$docTitle}";
                    $emailBody = "
                        <div style='background-color:#FFFBEB; border:1px dashed #D97706; border-radius:10px; padding:13px 16px; margin-bottom:18px;'>
                            <strong style='color:#B45309; font-size:12px; text-transform:uppercase; letter-spacing:0.6px;'>Modo Simulación / Piloto de Ensayo B2B</strong>
                            <p style='color:#92400E; font-size:12.5px; margin:5px 0 0; line-height:1.5;'>
                                Correo de prueba generado exclusivamente para validar el diseño, variables y flujo de firma antes de emitirlo formalmente a la nómina de trabajadores.
                            </p>
                        </div>
                        <p style='font-size:16px; color:#0F172A; font-weight:700; margin:0 0 10px;'>
                            Estimado(a) <strong style='color:#0F172A;'>" . htmlspecialchars($item['colaborador_nombre']) . "</strong>,
                        </p>
                        <p style='font-size:14.5px; color:#334155; line-height:1.65; margin:0 0 16px;'>
                            <strong style='color:#0284C7;'>" . htmlspecialchars($empresaNombre) . "</strong> ha preparado el siguiente documento contractual en el marco de la prueba piloto de emisión masiva:
                        </p>
                        <div style='background-color:#F8FAFC; border:1px solid #E2E8F0; border-left:4px solid #0284C7; border-radius:10px; padding:14px 16px; margin:18px 0; font-size:13.5px; color:#334155; line-height:1.7;'>
                            <div>Documento: <strong style='color:#0F172A;'>" . htmlspecialchars($docTitle) . "</strong></div>
                            <div>Certificación: <strong style='color:#059669;'>" . htmlspecialchars($tipoLabel) . "</strong></div>
                            <div>Folio Criptográfico: <strong style='color:#0284C7; font-family:monospace;'>" . htmlspecialchars($code) . "</strong></div>
                        </div>
                        <div style='text-align:center; margin:26px 0;'>
                            <a href='{$signUrl}' style='background-color:#0284C7; color:#FFFFFF; text-decoration:none; padding:13px 28px; border-radius:8px; font-weight:700; font-size:14.5px; display:inline-block;'>
                                Abrir y Probar Enlace de Firma
                            </a>
                        </div>
                        <p style='font-size:12px; color:#64748B; text-align:center; margin:0;'>
                            Enlace directo: <a href='{$signUrl}' style='color:#0284C7; word-break:break-all;'>{$signUrl}</a>
                        </p>
                    ";
                } else {
                    $emailSubject = "Firma Requerida: {$docTitle} — {$empresaNombre}";
                    $emailBody = "
                        <div style='margin-bottom:16px;'>
                            <span style='display:inline-block; background-color:#E0F2FE; border:1px solid #BAE6FD; color:#0369A1; font-size:11px; font-weight:700; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                                Documento Laboral Listo para Firma
                            </span>
                        </div>
                        <p style='font-size:16px; color:#0F172A; font-weight:700; margin:0 0 10px;'>
                            Hola <strong style='color:#0F172A;'>" . htmlspecialchars($item['colaborador_nombre']) . "</strong>,
                        </p>
                        <p style='font-size:14.5px; color:#334155; line-height:1.65; margin:0 0 16px;'>
                            <strong style='color:#0284C7;'>" . htmlspecialchars($empresaNombre) . "</strong> ha emitido tu documento <strong style='color:#0F172A;'>" . htmlspecialchars($docTitle) . "</strong> con firma electrónica certificada bajo la Ley N° 19.799.
                        </p>
                        <div style='background-color:#F0FDF4; border:1px solid #BBF7D0; border-left:4px solid #059669; border-radius:10px; padding:14px 16px; margin:18px 0; font-size:13.5px; color:#334155; line-height:1.7;'>
                            <div>Documento: <strong style='color:#0F172A;'>" . htmlspecialchars($docTitle) . "</strong></div>
                            <div>Certificación: <strong style='color:#059669;'>" . htmlspecialchars($tipoLabel) . "</strong></div>
                            <div>Folio Criptográfico: <strong style='color:#0284C7; font-family:monospace;'>" . htmlspecialchars($code) . "</strong></div>
                        </div>
                        <div style='text-align:center; margin:26px 0;'>
                            <a href='{$signUrl}' style='background-color:#0284C7; color:#FFFFFF; text-decoration:none; padding:13px 28px; border-radius:8px; font-weight:700; font-size:14.5px; display:inline-block;'>
                                Revisar y Estampar Firma Digital
                            </a>
                        </div>
                        <p style='font-size:12px; color:#64748B; text-align:center; margin:0;'>
                            Enlace directo: <a href='{$signUrl}' style='color:#0284C7; word-break:break-all;'>{$signUrl}</a>
                        </p>
                    ";
                }

                try {
                    require_once __DIR__ . '/MailService.php';
                    MailService::sendEmail($destEmail, $emailSubject, $emailBody);
                } catch (\Throwable $eMail) {
                    error_log("Error enviando correo de firma a {$destEmail}: " . $eMail->getMessage());
                }
            }

            $signedCount++;
        }

        // Actualizar estado del lote
        $isBatchSpotFlow = ($tipoFirma === 'FEA' && !$isSimulation && !empty($batchDocsMeta));
        $stmtUpdBatch = $pdo->prepare("UPDATE b2b_batches SET status = ?, updated_at = datetime('now') WHERE id = ?");
        $stmtUpdBatch->execute([$isBatchSpotFlow ? 'PENDIENTE_FIRMA_GERENTE' : 'EN_FIRMA', $batchId]);

        // Incrementar firmas consumidas en la empresa para control de plan y gastos (SOLO SI NO ES SIMULACIÓN)
        if (!empty($batch['company_id']) && !$isSimulation) {
            $nuevoGastoPeriodo = (int)($batch['gasto_acumulado_periodo'] ?? 0) + ($signedCount * $tarifaUnit);

            if ($modalidad === 'PREPAGO') {
                $nuevoSaldo = max(0, $saldoDisponible - $signedCount);
                $stmtUpdComp = $pdo->prepare("
                    UPDATE companies 
                    SET firmas_utilizadas = COALESCE(firmas_utilizadas, 0) + ?,
                        {$saldoCol} = ?,
                        updated_at = datetime('now') 
                    WHERE id = ?
                ");
                $stmtUpdComp->execute([$signedCount, $nuevoSaldo, $batch['company_id']]);

                // Registrar en log contable
                $stmtLog = $pdo->prepare("
                    INSERT INTO b2b_billing_logs (
                        company_id, tipo_movimiento, modalidad, cantidad_firmas,
                        monto_clp, saldo_anterior, saldo_nuevo, descripcion
                    ) VALUES (?, 'CONSUMO_FIRMA', 'PREPAGO', ?, 0, ?, ?, ?)
                ");
                $stmtLog->execute([
                    $batch['company_id'],
                    $signedCount,
                    $saldoDisponible,
                    $nuevoSaldo,
                    "Consumo masivo de {$signedCount} firmas ({$tipoLabel}) en Lote #{$batchId}"
                ]);

            } else {
                // Modalidad POSTPAGO
                $stmtUpdComp = $pdo->prepare("
                    UPDATE companies 
                    SET firmas_utilizadas = COALESCE(firmas_utilizadas, 0) + ?,
                        gasto_acumulado_periodo = ?,
                        updated_at = datetime('now') 
                    WHERE id = ?
                ");
                $stmtUpdComp->execute([$signedCount, $nuevoGastoPeriodo, $batch['company_id']]);

                // Registrar en log contable para Factura DTE 33 fin de mes
                $stmtLog = $pdo->prepare("
                    INSERT INTO b2b_billing_logs (
                        company_id, tipo_movimiento, modalidad, cantidad_firmas,
                        monto_clp, saldo_anterior, saldo_nuevo, descripcion
                    ) VALUES (?, 'CONSUMO_FIRMA', 'POSTPAGO', ?, ?, ?, ?, ?)
                ");
                $stmtLog->execute([
                    $batch['company_id'],
                    $signedCount,
                    $signedCount * $tarifaUnit,
                    $firmasUsadas,
                    $firmasUsadas + $signedCount,
                    "Consumo devengado postpago: {$signedCount} firmas a \${$tarifaUnit} CLP"
                ]);
            }
        }

        if ($isBatchSpotFlow) {
            require_once __DIR__ . '/Signing/IdokFirmaYaProvider.php';
            $spotProvider = new \Services\Signing\IdokFirmaYaProvider();
            $spotInv = $spotProvider->initiateBatchSpotInvitation(
                (int)$batchId,
                [
                    'rut'    => $repRut,
                    'email'  => $repEmail,
                    'nombre' => $repNombre
                ],
                $batchDocsMeta
            );

            return [
                'batch_id' => $batchId,
                'signed_count' => $signedCount,
                'is_simulation' => false,
                'requires_spot_redirect' => true,
                'spot_signup_url' => $spotInv['signup_url'],
                'spot_session_token' => $spotInv['session_token'],
                'simulated' => !empty($spotInv['simulated']),
                'status' => 'PENDIENTE_FIRMA_GERENTE',
                'message' => "Lote preparado ({$signedCount} documentos). Redirigiendo al Representante Legal a FirmaYa ClaveÚnica para estampar la firma masiva con 1 solo PIN."
            ];
        }

        return [
            'batch_id' => $batchId,
            'signed_count' => $signedCount,
            'is_simulation' => $isSimulation,
            'status' => 'EN_FIRMA',
            'message' => $isSimulation 
                ? "Simulación Piloto ejecutada con éxito. Se generó el documento de prueba sin consumir firmas de su bolsa y se despachó al correo configurado."
                : "Se firmaron masivamente {$signedCount} contratos con certificación legal. Los colaboradores han sido convocados vía correo y WhatsApp."
        ];
    }

    /**
     * Vincula o crea el expediente digital de un trabajador y registra un nuevo documento
     */
    public static function linkWorkerFolderDocument($companyId, $rut, $nombre, $email, $tel, $cargo, $docId, $tipoDoc, $tituloDoc, $sha256 = null, $r2Key = null) {
        $pdo = Database::getInstance();

        // 1. Obtener o crear carpeta del trabajador
        $stmtFolder = $pdo->prepare("SELECT * FROM worker_folders WHERE company_id = ? AND colaborador_rut = ?");
        $stmtFolder->execute([$companyId, $rut]);
        $folder = $stmtFolder->fetch(PDO::FETCH_ASSOC);

        if (!$folder) {
            $stmtInsFolder = $pdo->prepare("
                INSERT INTO worker_folders (
                    company_id, colaborador_rut, colaborador_nombre, colaborador_email,
                    colaborador_telefono, cargo_actual, fecha_ingreso, total_documentos
                ) VALUES (?, ?, ?, ?, ?, ?, date('now'), 1)
            ");
            $stmtInsFolder->execute([$companyId, $rut, $nombre, $email, $tel, $cargo]);
            $folderId = $pdo->lastInsertId();
        } else {
            $folderId = $folder['id'];
            $stmtUpdFolder = $pdo->prepare("
                UPDATE worker_folders
                SET colaborador_nombre = COALESCE(?, colaborador_nombre),
                    colaborador_email = COALESCE(?, colaborador_email),
                    cargo_actual = COALESCE(?, cargo_actual),
                    total_documentos = total_documentos + 1,
                    updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmtUpdFolder->execute([$nombre, $email, $cargo, $folderId]);
        }

        // 2. Insertar documento en el expediente
        $stmtDoc = $pdo->prepare("
            INSERT INTO worker_documents (
                worker_folder_id, document_id, tipo_documento, titulo,
                fecha_emision, estado_firma, pdf_r2_key, pdf_sha256
            ) VALUES (?, ?, ?, ?, date('now'), 'FIRMADO', ?, ?)
        ");
        $stmtDoc->execute([$folderId, $docId, $tipoDoc, $tituloDoc, $r2Key, $sha256]);

        return $folderId;
    }

    /**
     * Obtiene el listado de expedientes digitales de la empresa
     */
    public static function getCompanyWorkerFolders($companyId) {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("
            SELECT f.*,
                   (SELECT COUNT(*) FROM worker_documents WHERE worker_folder_id = f.id) as docs_count
            FROM worker_folders f
            WHERE f.company_id = ?
            ORDER BY f.colaborador_nombre ASC
        ");
        $stmt->execute([$companyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Obtiene el expediente digital detallado de un trabajador
     */
    /**
     * Obtiene el detalle de un expediente digital y sus documentos (SOL-0519: aislamiento estricto B2B vs Persona Natural)
     */
    public static function getWorkerFolderDetail($folderId, $currentUser = null) {
        $pdo = Database::getInstance();
        $stmtF = $pdo->prepare("
            SELECT wf.*, c.user_id AS company_user_id, c.rut AS company_rut
            FROM worker_folders wf
            JOIN companies c ON wf.company_id = c.id
            WHERE wf.id = ?
        ");
        $stmtF->execute([$folderId]);
        $folder = $stmtF->fetch(PDO::FETCH_ASSOC);

        if (!$folder) {
            throw new Exception("Expediente no encontrado.");
        }

        // Control de pertenencia multi-tenant (solo la empresa dueña o admin)
        if ($currentUser !== null && ($currentUser['role'] ?? '') !== 'admin') {
            $uId = (int)($currentUser['id'] ?? 0);
            $uRut = trim((string)($currentUser['empresa_rut'] ?? ''));
            if ((int)$folder['company_user_id'] !== $uId && ($uRut === '' || $folder['company_rut'] !== $uRut)) {
                throw new Exception("Acceso denegado al expediente de otra organización.");
            }
        }

        $companyId = (int)$folder['company_id'];
        $companyUserId = (int)$folder['company_user_id'];

        // Solo enlazar documentos emitidos formalmente por esta empresa (SN-B2B- o lote b2b_batches de esta empresa),
        // bloqueando cualquier cruce con documentos privados de Persona Natural.
        $stmtDocs = $pdo->prepare("
            SELECT d.*,
                   CASE
                       WHEN doc.id IS NOT NULL
                            AND COALESCE(doc.is_simulation, 0) = 0
                            AND (
                                doc.codigo_verificacion LIKE 'SN-B2B-%'
                                OR EXISTS (
                                    SELECT 1 FROM b2b_batch_items bi
                                    JOIN b2b_batches b ON bi.batch_id = b.id
                                    WHERE bi.document_id = doc.id AND b.company_id = ?
                                )
                            )
                            AND (doc.user_id = ? OR EXISTS (
                                SELECT 1 FROM b2b_batch_items bi2
                                JOIN b2b_batches b2 ON bi2.batch_id = b2.id
                                WHERE bi2.document_id = doc.id AND b2.company_id = ?
                            ))
                       THEN doc.codigo_verificacion
                       ELSE NULL
                   END AS codigo_verificacion,
                   doc.pdf_sha256 AS doc_sha,
                   doc.pdf_r2_key AS doc_r2,
                   doc.estado AS doc_estado,
                   doc.tipo_firma AS doc_tipo_firma,
                   doc.titulo AS doc_titulo_real
            FROM worker_documents d
            LEFT JOIN documents doc ON d.document_id = doc.id
            WHERE d.worker_folder_id = ?
            ORDER BY d.id DESC
        ");
        $stmtDocs->execute([$companyId, $companyUserId, $companyId, $folderId]);
        $docs = $stmtDocs->fetchAll(PDO::FETCH_ASSOC);

        $stmtSigners = $pdo->prepare("
            SELECT rol_firmante, nombre_completo, estado_firma, fecha_firma, metodo_firma
            FROM document_signers
            WHERE document_id = ?
            ORDER BY orden_firma ASC, id ASC
        ");

        foreach ($docs as &$docRow) {
            $signers = [];
            // Si el documento fue aislado por no pertenecer al flujo B2B de la empresa, limpiar metadatos del doc privado
            if (empty($docRow['codigo_verificacion'])) {
                $docRow['doc_sha'] = null;
                $docRow['doc_r2'] = null;
                $docRow['doc_estado'] = null;
                $docRow['signers'] = [];
                $docRow['signed_count'] = 0;
                $docRow['total_signers'] = 0;
                $docRow['is_fully_signed'] = false;
                $docRow['estado_real'] = 'SIN_PDF_B2B';
                continue;
            }

            if (!empty($docRow['doc_titulo_real'])) {
                $docRow['titulo'] = $docRow['doc_titulo_real'];
            }

            if (!empty($docRow['document_id'])) {
                $stmtSigners->execute([$docRow['document_id']]);
                $signers = $stmtSigners->fetchAll(PDO::FETCH_ASSOC);
            }
            $totalS = count($signers);
            $signedS = 0;
            foreach ($signers as $sg) {
                if (($sg['estado_firma'] ?? '') === 'FIRMADO') {
                    $signedS++;
                }
            }
            $docEstado = (string)($docRow['doc_estado'] ?? '');
            $isAllSigned = ($docEstado === 'COMPLETADO') || ($totalS > 0 && $signedS === $totalS);

            $docRow['signers'] = $signers;
            $docRow['signed_count'] = $signedS;
            $docRow['total_signers'] = $totalS;
            $docRow['is_fully_signed'] = $isAllSigned;
            $docRow['estado_real'] = $isAllSigned ? 'FIRMADO' : ($signedS > 0 ? 'FIRMA_PARCIAL' : 'PENDIENTE_FIRMA');
        }
        unset($docRow);

        return [
            'folder' => $folder,
            'documents' => $docs
        ];
    }

    /**
     * Guarda o actualiza una plantilla propia de la empresa con detección de variables {{...}}
     */
    public static function saveCompanyTemplate($companyId, $titulo, $cuerpoTexto, $categoria = 'laboral', $templateId = null) {
        $pdo = Database::getInstance();

        // Detectar variables encerradas en {{...}}
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $cuerpoTexto, $matches);
        $rawVars = array_unique($matches[1] ?? []);
        $variables = array_values($rawVars);

        $slug = 'custom-' . strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $titulo)) . '-' . substr(md5(uniqid()), 0, 4);

        if ($templateId) {
            $stmt = $pdo->prepare("
                UPDATE company_templates
                SET titulo = ?, cuerpo_texto = ?, variables_json = ?, categoria = ?, updated_at = datetime('now')
                WHERE id = ? AND company_id = ?
            ");
            $stmt->execute([$titulo, $cuerpoTexto, json_encode($variables, JSON_UNESCAPED_UNICODE), $categoria, $templateId, $companyId]);
            $id = $templateId;
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO company_templates (
                    company_id, slug, titulo, categoria, cuerpo_texto, variables_json
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$companyId, $slug, $titulo, $categoria, $cuerpoTexto, json_encode($variables, JSON_UNESCAPED_UNICODE)]);
            $id = $pdo->lastInsertId();
        }

        return [
            'id' => $id,
            'titulo' => $titulo,
            'slug' => $slug,
            'categoria' => $categoria,
            'variables' => $variables,
            'total_variables' => count($variables)
        ];
    }

    /**
     * Obtiene las plantillas propias de una empresa
     */
    public static function getCompanyTemplates($companyId) {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("SELECT * FROM company_templates WHERE company_id = ? AND is_active = 1 ORDER BY id DESC");
        $stmt->execute([$companyId]);
        $templates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($templates as &$t) {
            $t['variables'] = !empty($t['variables_json']) ? json_decode($t['variables_json'], true) : [];
        }

        return $templates;
    }

    /**
     * Devuelve el texto legal base con variables de una plantilla oficial para clonar y previsualizar (SOL-0514)
     */
    public static function getOfficialTemplateCloneText($slug) {
        $slug = trim($slug);
        $sigBilateral = "\n\nFIRMAS DE LAS PARTES Y FECHA DE SUSCRIPCIÓN\n" .
            "En comprobante y señal de íntegra aceptación, las partes suscriben electrónicamente el presente instrumento en {{CIUDAD_FIRMA}}, con fecha {{FECHA_FIRMA}}, quedando custodiado con sello criptográfico SHA-256 bajo la Ley N° 19.799.\n\n" .
            "FIRMA EMPLEADOR / MANDANTE / EMPRESA:\n" .
            "________________________________________\n" .
            "{{EMPRESA_RAZON_SOCIAL}}\n" .
            "Rep. Legal: {{REPRESENTANTE_LEGAL}}\n" .
            "RUT Empresa: {{EMPRESA_RUT}}\n" .
            "Fecha de firma: {{FECHA_FIRMA}}\n\n" .
            "FIRMA TRABAJADOR / PRESTADOR / CONTRAPARTE:\n" .
            "________________________________________\n" .
            "{{NOMBRE}}\n" .
            "RUT: {{RUT}}\n" .
            "Fecha de firma: {{FECHA_FIRMA}}";

        $sigUnilateral = "\n\nFIRMA DEL DECLARANTE Y FECHA DE SUSCRIPCIÓN\n" .
            "En señal de veracidad y plena conformidad legal, suscribe electrónicamente el presente instrumento en {{CIUDAD_FIRMA}}, con fecha {{FECHA_FIRMA}}, bajo custodia criptográfica Ley N° 19.799.\n\n" .
            "FIRMA DEL DECLARANTE / TITULAR:\n" .
            "________________________________________\n" .
            "{{NOMBRE}}\n" .
            "RUT: {{RUT}}\n" .
            "En relación con: {{EMPRESA_RAZON_SOCIAL}} (RUT {{EMPRESA_RUT}})\n" .
            "Fecha de firma: {{FECHA_FIRMA}}";

        switch ($slug) {
            case 'contrato-individual-trabajo':
                return [
                    'titulo' => 'Contrato Individual de Trabajo - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "CONTRATO INDIVIDUAL DE TRABAJO (CÓDIGO DEL TRABAJO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen por una parte {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada legalmente por don/doña {{REPRESENTANTE_LEGAL}}, en adelante el \"Empleador\", y por la otra don/doña {{NOMBRE}}, de nacionalidad {{NACIONALIDAD}}, nacido(a) el {{FECHA_NACIMIENTO}}, estado civil {{ESTADO_CIVIL}}, profesión u oficio {{PROFESION}}, cédula nacional de identidad N° {{RUT}}, correo electrónico {{EMAIL}}, en adelante el \"Trabajador\", quienes convienen el siguiente Contrato Individual de Trabajo:\n\n" .
                        "PRIMERO: NATURALEZA DE LOS SERVICIOS Y CARGO\n" .
                        "El Trabajador se compromete a prestar servicios personales bajo vínculo de subordinación y dependencia para el Empleador, desempeñando el cargo de {{CARGO}}, ejecutando todas las funciones inherentes a dicho puesto con diligencia y probidad.\n\n" .
                        "SEGUNDO: LUGAR DE PRESTACIÓN DE SERVICIOS\n" .
                        "Los servicios se prestarán en las dependencias del Empleador ubicadas en {{CIUDAD_FIRMA}}, sin perjuicio de la facultad contemplada en el Artículo 12 del Código del Trabajo.\n\n" .
                        "TERCERO: JORNADA DE TRABAJO (LEY N° 21.561 DE 40 HORAS)\n" .
                        "La jornada ordinaria semanal será de 40 horas semanales distribuidas de lunes a viernes, con un descanso diario de colación no imputable a la jornada.\n\n" .
                        "CUARTO: REMUNERACIONES Y BENEFICIOS\n" .
                        "El Empleador pagará al Trabajador un Sueldo Base mensual bruto de {{SUELDO}} ({{SUELDO_EN_LETRAS}}), liquidado y pagado por períodos mensuales vencidos y en forma proporcional a los días trabajados mediante transferencia electrónica, más la gratificación legal conforme al Artículo 50 del Código del Trabajo cuando proceda.\n\n" .
                        "QUINTO: DESCUENTOS LEGALES Y SEGURIDAD SOCIAL\n" .
                        "De las remuneraciones se deducirán los impuestos aplicables, las cotizaciones previsionales (AFP, Fonasa/Isapre) y Seguro de Cesantía (Ley N° 19.728) conforme al Art. 58 del Código del Trabajo.\n\n" .
                        "SEXTO: REGLAMENTO INTERNO (RIOHS), CONFIDENCIALIDAD Y LEY KARIN (N° 21.643)\n" .
                        "El Trabajador se obliga a acatar las órdenes de su jefatura y las normas del Reglamento Interno de Orden, Higiene y Seguridad (cuyo ejemplar declara recibir en este acto), guardar estricta reserva de la información comercial y técnica del Empleador y cumplir los protocolos de prevención del acoso sexual, laboral y violencia en el trabajo (Ley N° 21.643).\n\n" .
                        "SÉPTIMO: DURACIÓN, FECHA DE INGRESO, REGISTRO MI DT Y JURISDICCIÓN\n" .
                        "El presente contrato tendrá una duración {{DURACION_CONTRATO}} (si fuere a Plazo Fijo, se regirá íntegramente por el Art. 159 N° 4 del Código del Trabajo). Se deja constancia expresa de que el Trabajador ingresó a prestar servicios al Empleador el {{FECHA_INGRESO}}. El Empleador registrará el contrato en el portal Mi DT (Ley N° 21.327), declarando el Trabajador recibir su ejemplar íntegro en este acto. Para todos los efectos legales, las partes fijan domicilio en {{CIUDAD_FIRMA}} y se someten a sus Juzgados de Letras del Trabajo." . $sigBilateral
                ];

            case 'finiquito-laboral-mutuo-acuerdo':
                return [
                    'titulo' => 'Finiquito Laboral por Mutuo Acuerdo (Art. 177 CdT) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "FINIQUITO DE CONTRATO DE TRABAJO\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada legalmente por {{REPRESENTANTE_LEGAL}} (\"Empleador\"), y don/doña {{NOMBRE}}, RUT {{RUT}} (\"Trabajador\"), quienes acuerdan el siguiente finiquito laboral:\n\n" .
                        "PRIMERO: ANTECEDENTES DE LA RELACIÓN LABORAL\n" .
                        "Las partes dejan constancia de que el Trabajador prestó servicios para el Empleador desempeñando el cargo de {{CARGO}}, relación laboral que concluye con esta fecha.\n\n" .
                        "SEGUNDO: CAUSAL DE TÉRMINO\n" .
                        "El contrato de trabajo termina por mutuo acuerdo de las partes conforme al Artículo 159 N° 1 del Código del Trabajo.\n\n" .
                        "TERCERO: LIQUIDACIÓN DE HABERES E INDEMNIZACIONES\n" .
                        "El Empleador paga al Trabajador la suma total líquida de {{MONTO_TOTAL_FINIQUITO}}, comprensiva de remuneraciones pendientes, feriado proporcional e indemnizaciones acordadas, declarando no existir deuda previsional pendiente (Ley Bustos).\n\n" .
                        "CUARTO: PODER LIBERATORIO Y RATIFICACIÓN (ART. 177 CDT & LEY N° 21.389)\n" .
                        "El Trabajador declara recibir dicha suma a su entera conformidad y otorga al Empleador el más amplio, completo y total finiquito, sin perjuicio de la ratificación ante Ministro de Fe o portal Mi DT exigida por el Artículo 177 del Código del Trabajo para su pleno poder liberatorio." . $sigBilateral
                ];

            case 'prestacion-servicios-honorarios':
                return [
                    'titulo' => 'Contrato Civil de Prestación de Servicios Profesionales Independientes',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "CONTRATO CIVIL DE PRESTACIÓN DE SERVICIOS PROFESIONALES INDEPENDIENTES\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen:\n" .
                        "POR UNA PARTE: {{EMPRESA_RAZON_SOCIAL}}, RUT N° {{EMPRESA_RUT}}, debidamente representada legalmente por don/doña {{REPRESENTANTE_LEGAL}}, en adelante indistintamente el \"Mandante\" o \"Cliente\"; y\n" .
                        "POR LA OTRA PARTE: Don/Doña {{NOMBRE}}, cédula nacional de identidad N° {{RUT}}, correo electrónico {{EMAIL}}, en adelante el \"Profesional\" o \"Prestador\";\n" .
                        "Quienes en pleno ejercicio de sus facultades civiles convienen en celebrar el presente Contrato de Prestación de Servicios Profesionales regulado por el Artículo 2006 y siguientes del Código Civil:\n\n" .
                        "PRIMERO: OBJETO Y ENCARGO PROFESIONAL\n" .
                        "El Mandante encomienda al Prestador, quien acepta para sí, la ejecución independiente y especializada de los siguientes servicios profesionales: {{SERVICIO_DESCRIPCION}}. El alcance, entregables y estándares de calidad serán coordinados directamente conforme a los requerimientos técnicos del encargo.\n\n" .
                        "SEGUNDO: HONORARIOS, BHE Y RÉGIMEN TRIBUTARIO (LEY N° 21.133)\n" .
                        "Por la íntegra y oportuna ejecución de los servicios, el Mandante pagará al Prestador la suma bruta de {{HONORARIO_MENSUAL}}, previa emisión de la correspondiente Boleta de Honorarios Electrónica (BHE) ante el Servicio de Impuestos Internos (SII). El Mandante efectuará la retención tributaria progresiva vigente conforme al Artículo 74 N° 2 de la Ley sobre Impuesto a la Renta y la Ley N° 21.133.\n\n" .
                        "TERCERO: EXCLUSIÓN CATEGÓRICA DE SUBORDINACIÓN Y DEPENDENCIA\n" .
                        "Las partes declaran expresamente que este contrato es de naturaleza estrictamente civil (Art. 2006 CC), sin vínculo laboral alguno. En consecuencia, el Prestador: a) no está sujeto a jornada de trabajo, registro de asistencia ni horario impuesto; b) no recibe órdenes jerárquicas patronales ni potestad disciplinaria; c) conserva plena autonomía técnica y metodológica; y d) no tiene exclusividad, pudiendo prestar servicios a terceros.\n\n" .
                        "CUARTO: PROVISIÓN DE MEDIOS PROPIOS E INDEMNIDAD\n" .
                        "El Prestador ejecutará las labores con sus propios equipos, licencias y herramientas de trabajo, no teniendo derecho a prestaciones laborales tales como feriado legal, gratificaciones, colación, movilización ni cotizaciones patronales, siendo de su exclusivo cargo sus obligaciones previsionales y de salud.\n\n" .
                        "QUINTO: PROPIEDAD INTELECTUAL DE LOS ENTREGABLES (LEY N° 17.336)\n" .
                        "Una vez satisfechos íntegramente los honorarios acordados, todos los informes, desarrollos, diseños, código fuente, planos y documentación generados con ocasión de este encargo pertenecerán en dominio patrimonial exclusivo al Mandante, en conformidad a la Ley N° 17.336 sobre Propiedad Intelectual.\n\n" .
                        "SEXTO: CONFIDENCIALIDAD, SECRETO PROFESIONAL Y DATOS PERSONALES (LEY N° 21.719)\n" .
                        "El Prestador se obliga a mantener estricta reserva sobre toda información técnica, comercial, financiera o datos personales del Mandante y sus clientes a que acceda en virtud de este contrato, subsistiendo esta obligación por al menos tres (3) años tras su término.\n\n" .
                        "SÉPTIMO: RESPONSABILIDAD, VIGENCIA Y TÉRMINO ANTICIPADO\n" .
                        "El presente contrato rige a contar del {{FECHA_INICIO}} y tendrá vigencia indefinida (o hasta la conclusión del encargo). Cualquiera de las partes podrá ponerle término anticipado sin expresión de causa ni indemnización, dando aviso escrito con a lo menos quince (15) días corridos de anticipación, liquidándose exclusivamente los servicios efectivamente prestados.\n\n" .
                        "OCTAVO: DOMICILIO CONVENCIONAL Y JURISDICCIÓN\n" .
                        "Para todos los efectos legales, las partes fijan domicilio en {{CIUDAD_FIRMA}} y se someten a la competencia de sus Tribunales Ordinarios de Justicia en lo Civil." . $sigBilateral
                ];

            case 'acuerdo-confidencialidad-nda':
                return [
                    'titulo' => 'Acuerdo Bilateral de Confidencialidad y No Divulgación (NDA)',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "ACUERDO BILATERAL DE CONFIDENCIALIDAD Y NO DIVULGACIÓN (NDA)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada legalmente por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, cargo {{CARGO}}, quienes acuerdan las siguientes estipulaciones:\n\n" .
                        "PRIMERO: ANTECEDENTES Y FINALIDAD\n" .
                        "Las partes intercambiarán información técnica, financiera y comercial reservada con el exclusivo objeto de evaluar y ejecutar: {{FINALIDAD_REUNION}}.\n\n" .
                        "SEGUNDO: DEFINICIÓN DE INFORMACIÓN CONFIDENCIAL\n" .
                        "Comprende todo dato financiero, estratégico, listado de clientes, know-how, algoritmo, código fuente, diseño o antecedente comercial revelado por escrito, verbalmente o en soporte digital.\n\n" .
                        "TERCERO: OBLIGACIÓN DE RESERVA, NO DIVULGACIÓN Y PROTECCIÓN DE DATOS\n" .
                        "La parte receptora custodiará la información con estricta diligencia, absteniéndose de divulgarla a terceros o usarla en beneficio propio o ajeno, cumpliendo además la Ley N° 19.628 y la Ley N° 21.719 sobre Protección de Datos Personales.\n\n" .
                        "CUARTO: VIGENCIA, CLÁUSULA PENAL (ART. 1542 CC) Y JURISDICCIÓN\n" .
                        "La obligación de reserva regirá por un plazo de tres (3) años contados desde la suscripción. Toda infracción facultará a exigir la indemnización de perjuicios y sanciones conforme al Artículo 1542 del Código Civil ante los Tribunales Civiles de {{CIUDAD_FIRMA}}." . $sigBilateral
                ];

            case 'contrato-arriendo-ley-21461':
                return [
                    'titulo' => 'Contrato de Arrendamiento Urbano (Ley N° 18.101 y Ley N° 21.461)',
                    'categoria' => 'arriendo',
                    'cuerpo_texto' => "CONTRATO DE ARRENDAMIENTO URBANO (LEY N° 18.101 Y LEY N° 21.461)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}} (\"Arrendador\"), y don/doña {{NOMBRE}}, RUT {{RUT}} (\"Arrendatario\"), quienes convienen el siguiente contrato de arrendamiento regido por la Ley N° 18.101, Ley N° 21.461 y el Código Civil:\n\n" .
                        "1.- PROPIEDAD Y TÍTULOS DE DOMINIO\n" .
                        "El Arrendador declara ser propietario del inmueble ubicado en {{DIRECCION_INMUEBLE}}, Rol SII {{ROL_SII}}, títulos inscritos a {{INSCRIPCION_CBR}}.\n\n" .
                        "2.- ARRIENDO Y DESTINO DEL INMUEBLE\n" .
                        "El Arrendador da en arrendamiento al Arrendatario la propiedad singularizada para destino {{DESTINO_INMUEBLE}}, quedando prohibido destinarla a otro fin.\n\n" .
                        "3.- DURACIÓN, ENTREGA Y RENOVACIÓN\n" .
                        "El contrato regirá desde el {{FECHA_INICIO}} por un período inicial de {{DURACION_MESES}} meses, renovable tácitamente por períodos iguales salvo aviso escrito con al menos 60 días de anticipación.\n\n" .
                        "4.- RESTITUCIÓN Y CLÁUSULA PENAL MORATORIA\n" .
                        "Al término del contrato, el Arrendatario restituirá el inmueble desocupado y con sus consumos al día. El retardo en la restitución devengará una cláusula penal moratoria del 5% de la renta por cada día de atraso.\n\n" .
                        "5.- RENTA, CUENTA BANCARIA Y REAJUSTE\n" .
                        "La renta mensual será de {{CANON_ARRIENDO_MENSUAL}}, pagadera dentro de los primeros 5 días de cada mes en {{CUENTA_BANCARIA}}, reajustable anualmente según IPC.\n\n" .
                        "6.- CONSUMOS, MULTAS Y PROCEDIMIENTO MONITORIO (LEY N° 21.461)\n" .
                        "Serán de cargo del Arrendatario los consumos básicos y gastos comunes. El retardo en el pago devengará multa de 0,5 UF diaria, facultando el término inmediato y el procedimiento monitorio de la Ley N° 21.461.\n\n" .
                        "7.- PROHIBICIONES, MASCOTAS Y OBLIGACIONES DE CONSERVACIÓN\n" .
                        "Se prohíbe subarrendar, ceder, efectuar modificaciones estructurales o imputar la garantía al último mes de arriendo (multa de hasta 3 meses). El Arrendatario mantendrá en buen estado llaves, artefactos, válvulas e instalaciones y permitirá visitas previa coordinación.\n\n" .
                        "8.- REPARACIONES LOCATIVAS, MEJORAS Y GARANTÍA\n" .
                        "Las reparaciones locativas serán de cargo del Arrendatario; las reparaciones necesarias o estructurales serán de cargo del Arrendador; las mejoras voluntarias quedarán a beneficio de la propiedad. Garantía entregada: {{MESES_GARANTIA}} mes(es) de renta, reajustable y restituible dentro de 30 días tras la entrega conforme.\n\n" .
                        "9.- ACTA DE ENTREGA E INFORME COMERCIAL (SICOM / DICOM)\n" .
                        "Forma parte integrante el Acta de Entrega e Inventario, con 30 días corridos para observaciones. Conforme a la Ley N° 19.628 / 21.719, la morosidad podrá informarse a registros comerciales (SICOM/DICOM)." . $sigBilateral
                ];

            case 'anexo-modificacion-contrato':
                return [
                    'titulo' => 'Anexo de Modificación de Contrato Individual de Trabajo (Art. 11 CdT)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "ANEXO DE MODIFICACIÓN DE CONTRATO DE TRABAJO (ART. 11 CÓDIGO DEL TRABAJO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}} (\"Empleador\"), y don/doña {{NOMBRE}}, RUT {{RUT}} (\"Trabajador\"), quienes acuerdan:\n\n" .
                        "PRIMERO: ANTECEDENTES CONTRACTUALES\n" .
                        "Las partes mantienen vigente un contrato individual de trabajo suscrito con fecha {{FECHA_CONTRATO_ORIGINAL}}.\n\n" .
                        "SEGUNDO: MODIFICACIONES ACORDADAS (ART. 11 CDT)\n" .
                        "A contar del {{FECHA_VIGENCIA}}, las partes modifican de mutuo acuerdo las estipulaciones del contrato original en los siguientes términos específicos: {{DETALLE_MODIFICACION}}.\n\n" .
                        "TERCERO: SUBSISTENCIA E INALTERABILIDAD\n" .
                        "En todo lo no modificado expresamente por el presente anexo, continúan vigentes e inalteradas todas las demás cláusulas del contrato de trabajo original y sus anexos anteriores." . $sigBilateral
                ];

            case 'pacto-horas-extraordinarias':
                return [
                    'titulo' => 'Pacto Trimestral de Horas Extraordinarias (Art. 32 CdT)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PACTO DE HORAS EXTRAORDINARIAS (ARTÍCULO 32 CÓDIGO DEL TRABAJO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, entre {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, se conviene:\n\n" .
                        "PRIMERO: NECESIDADES TEMPORALES DE LA EMPRESA (ART. 32 CDT)\n" .
                        "Las partes pactan la realización de jornada extraordinaria únicamente para atender necesidades o situaciones temporales de la empresa consistentes en: {{MOTIVO_HORAS_EXTRA}}.\n\n" .
                        "SEGUNDO: LÍMITE DIARIO Y RECARGO LEGAL DEL 50%\n" .
                        "Las horas extraordinarias no podrán exceder de {{HORAS_MAX_DIA}} diarias (tope legal de 2 horas por día) y se liquidarán y pagarán conjuntamente con la remuneración ordinaria mensual, con un recargo legal del cincuenta por ciento (50%) sobre el sueldo convenido.\n\n" .
                        "TERCERO: VIGENCIA TRANSITORIA MÁXIMA (3 MESES)\n" .
                        "El presente pacto regirá desde el {{FECHA_INICIO}} hasta el {{FECHA_TERMINO}}, sin que pueda exceder de tres meses de duración, pudiendo renovarse por acuerdo expreso si persisten las necesidades." . $sigBilateral
                ];

            case 'comprobante-feriado-legal':
                return [
                    'titulo' => 'Comprobante de Otorgamiento de Feriado Legal (Art. 67 CdT / DS 969)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "COMPROBANTE DE FERIADO ANUAL (ART. 67 CÓDIGO DEL TRABAJO Y DS N° 969)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, dejan constancia de:\n\n" .
                        "PRIMERO: CONCESIÓN DE FERIADO LEGAL\n" .
                        "El Empleador concede al Trabajador {{DIAS_HABILES}} días hábiles de feriado anual remunerado conforme al Artículo 67 del Código del Trabajo y el Decreto Supremo N° 969.\n\n" .
                        "SEGUNDO: PERÍODO DE USO Y SALDO DISPONIBLE\n" .
                        "El descanso se hará efectivo desde el {{FECHA_SALIDA}}, debiendo reincorporarse a sus labores habituales el {{FECHA_RETORNO}}. Con posterioridad a este período, resta un saldo de {{SALDO_PENDIENTE}} días hábiles acumulados.\n\n" .
                        "TERCERO: REMUNERACIÓN ÍNTEGRA\n" .
                        "Durante el feriado el Trabajador percibirá su remuneración íntegra conforme a la ley." . $sigBilateral
                ];

            case 'carta-amonestacion-laboral':
                return [
                    'titulo' => 'Carta de Amonestación Laboral Escrita (Art. 154 N° 10 CdT)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "CARTA DE AMONESTACIÓN LABORAL ESCRITA (ART. 154 CÓDIGO DEL TRABAJO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, notifica a don/doña {{NOMBRE}}, RUT {{RUT}}, la presente amonestación:\n\n" .
                        "PRIMERO: EXPOSICIÓN DE LOS HECHOS\n" .
                        "Se deja constancia formal de los hechos ocurridos con fecha {{FECHA_HECHOS}}, consistentes en: {{HECHOS_AMONESTACION}}.\n\n" .
                        "SEGUNDO: NORMATIVA CONTRACTUAL O REGLAMENTARIA INFRINGIDA\n" .
                        "La conducta descrita constituye contravención a: {{NORMA_INFRINGIDA}}, conforme al contrato de trabajo y al Reglamento Interno de Orden, Higiene y Seguridad.\n\n" .
                        "TERCERO: EXHORTACIÓN Y DERECHO A DESCARGOS\n" .
                        "Se exhorta al Trabajador a ajustar su desempeño y conducta laboral en lo sucesivo. La firma del Trabajador acredita únicamente recepción de copia, quedando íntegramente a salvo su derecho a formular descargos escritos." . $sigBilateral
                ];

            case 'anexo-teletrabajo-ley-21220':
                return [
                    'titulo' => 'Anexo de Trabajo a Distancia y Teletrabajo (Ley N° 21.220)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "ANEXO DE TRABAJO A DISTANCIA O TELETRABAJO (LEY N° 21.220)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, quienes pactan:\n\n" .
                        "PRIMERO: MODALIDAD Y LUGAR DE EJECUCIÓN (ART. 152 QUÁTER G CDT)\n" .
                        "Las partes acuerdan modalidad de teletrabajo bajo la distribución {{DISTRIBUCION_TELETRABAJO}}, desempeñándose desde {{LUGAR_TELETRABAJO}}.\n\n" .
                        "SEGUNDO: EQUIPAMIENTO Y ASIGNACIÓN DE CONECTIVIDAD\n" .
                        "El Empleador proveerá los equipos y herramientas necesarios y pagará una asignación mensual de conectividad y energía eléctrica de {{ASIGNACION_TELETRABAJO}}.\n\n" .
                        "TERCERO: DERECHO A DESCONEXIÓN DIGITAL Y REVERSIBILIDAD\n" .
                        "Se garantiza el derecho irrenunciable a desconexión digital de a lo menos {{DESCONEXION_HORAS}} horas continuas entre jornadas (mínimo 12 horas), más las normas de seguridad DS N° 18 y registro en Dirección del Trabajo." . $sigBilateral
                ];

            case 'constancia-odi-riesgos-ds44':
                return [
                    'titulo' => 'Constancia Obligación de Informar Riesgos Laborales (ODI - DS N° 44)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "CONSTANCIA DE OBLIGACIÓN DE INFORMAR RIESGOS LABORALES (DS N° 44 / LEY 16.744)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, cargo {{CARGO}}, dejan constancia:\n\n" .
                        "PRIMERO: INSTRUCCIÓN DE RIESGOS Y MEDIDAS PREVENTIVAS\n" .
                        "En cumplimiento del Decreto Supremo N° 44 del Ministerio del Trabajo y la Ley N° 16.744, el Empleador ha informado oportuna y detalladamente al Trabajador sobre los riesgos inherentes a sus labores, medidas de control y métodos correctos de trabajo: {{RIESGOS_IDENTIFICADOS}}.\n\n" .
                        "SEGUNDO: ENTREGA DE ELEMENTOS DE PROTECCIÓN PERSONAL (EPP)\n" .
                        "El Trabajador declara recibir gratuitamente y en buen estado los siguientes EPP obligatorios: {{EPP_ENTREGADOS}}, comprometiéndose a utilizarlos permanentemente durante su jornada." . $sigBilateral
                ];

            case 'acta-entrega-activos-ti':
                return [
                    'titulo' => 'Acta de Entrega y Custodia de Activos Tecnológicos y Corporativos',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "ACTA DE ENTREGA Y CUSTODIA DE ACTIVOS CORPORATIVOS\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, hace entrega a don/doña {{NOMBRE}}, RUT {{RUT}}, de los bienes detallados a continuación:\n\n" .
                        "PRIMERO: INDIVIDUALIZACIÓN DE ACTIVOS ENTREGADOS\n" .
                        "Se entregan para uso exclusivamente laboral los siguientes equipos y accesorios en perfecto estado de funcionamiento: {{DETALLE_ACTIVOS}} (valor referencial de reposición: {{VALOR_REFERENCIAL}}).\n\n" .
                        "SEGUNDO: DEBER DE CUSTODIA, SEGURIDAD TI Y RESTITUCIÓN\n" .
                        "El Trabajador asume la custodia diligente de los activos, obligándose a no instalar software no autorizado, reportar de inmediato fallas o extravíos y restituirlos íntegramente al primer requerimiento o al término de la relación laboral." . $sigBilateral
                ];

            case 'consentimiento-datos-personales':
                return [
                    'titulo' => 'Consentimiento Informado de Tratamiento de Datos Personales (Ley N° 21.719)',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "AUTORIZACIÓN Y CONSENTIMIENTO DE TRATAMIENTO DE DATOS PERSONALES (LEYES N° 19.628 Y N° 21.719)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, don/doña {{NOMBRE}}, RUT {{RUT}}, otorga el siguiente consentimiento expreso e informado a {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}:\n\n" .
                        "PRIMERO: CATEGORÍAS DE DATOS Y FINALIDAD LÍCITA\n" .
                        "El Titular autoriza expresamente el tratamiento de las siguientes categorías de datos: {{CATEGORIAS_DATOS}}, exclusivamente para la finalidad de: {{FINALIDAD_DATOS}}.\n\n" .
                        "SEGUNDO: SEGURIDAD Y DERECHOS ARCO-P (ACCESO, RECTIFICACIÓN, SUPRESIÓN, OPOSICIÓN Y PORTABILIDAD)\n" .
                        "El Responsable garantiza confidencialidad y medidas de seguridad técnicas. El Titular podrá ejercer en todo momento sus derechos de acceso, rectificación, cancelación, oposición y portabilidad o revocar este consentimiento." . $sigUnilateral
                ];

            case 'acuerdo-sla-dpa':
                return [
                    'titulo' => 'Acuerdo de Nivel de Servicio (SLA) y Encargo de Datos (DPA - Ley N° 21.719)',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "ACUERDO DE NIVEL DE SERVICIO (SLA) Y PROTECCIÓN DE DATOS (DPA)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}} (\"Cliente\"), y {{NOMBRE}}, RUT {{RUT}} (\"Proveedor\"), acordando:\n\n" .
                        "PRIMERO: NIVELES DE SERVICIO (SLA) Y PENALIDADES\n" .
                        "El Proveedor compromete una disponibilidad operativa mínima de {{DISPONIBILIDAD_SLA}}. El incumplimiento devengará los descuentos y penalidades establecidos: {{PENALIDAD_SLA}}.\n\n" .
                        "SEGUNDO: ENCARGO DE TRATAMIENTO DE DATOS PERSONALES (DPA LEY N° 21.719)\n" .
                        "En calidad de encargado de tratamiento, el Proveedor ejecutará medidas de ciberseguridad, notificación de brechas en 24 horas y prohibición de subcontratación sin autorización respecto de: {{ALCANCE_DPA}}.\n\n" .
                        "TERCERO: DOMICILIO Y JURISDICCIÓN\n" .
                        "Las partes fijan domicilio en {{CIUDAD_FIRMA}} para todos los efectos legales." . $sigBilateral
                ];

            case 'declaracion-conflicto-intereses-compliance':
                return [
                    'titulo' => 'Declaración Jurada de Conflicto de Intereses y Compliance (Leyes 20.393 y 21.595)',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "DECLARACIÓN JURADA DE CONFLICTO DE INTERESES Y ADHESIÓN COMPLIANCE (LEYES N° 20.393 Y N° 21.595)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, don/doña {{NOMBRE}}, cédula de identidad N° {{RUT}}, formula la presente declaración ante {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}:\n\n" .
                        "PRIMERO: ADHESIÓN AL MODELO DE PREVENCIÓN DE DELITOS\n" .
                        "El declarante conoce y adhiere íntegramente al Código de Ética y Modelo de Prevención de Delitos (Leyes N° 20.393 y N° 21.595 de Delitos Económicos): {{MODELO_PREVENCION}}.\n\n" .
                        "SEGUNDO: DECLARACIÓN DE VÍNCULOS E INTERESES\n" .
                        "Respecto de eventuales conflictos de interés, parentescos o vínculos societarios con clientes, proveedores o funcionarios públicos, declara: {{DECLARACION_VINCULOS}}." . $sigUnilateral
                ];

            case 'compraventa-bienes-muebles':
                return [
                    'titulo' => 'Contrato de Compraventa de Bienes Muebles B2B',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "CONTRATO DE COMPRAVENTA DE BIENES MUEBLES (CÓDIGO DE COMERCIO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y {{NOMBRE}}, RUT {{RUT}}, quienes acuerdan:\n\n" .
                        "PRIMERO: OBJETO Y ENTREGA\n" .
                        "El Vendedor vende, cede y transfiere al Comprador los siguientes bienes muebles libres de gravámenes: {{DETALLE_BIENES}}, entregándose materialmente a entera conformidad.\n\n" .
                        "SEGUNDO: PRECIO Y GARANTÍA TÉCNICA\n" .
                        "El precio total convenido es de {{PRECIO_TOTAL}}. El Vendedor otorga garantía técnica y de saneamiento por vicios ocultos conforme a: {{GARANTIA_BIENES}}.\n\n" .
                        "TERCERO: DOMICILIO\n" .
                        "Las partes fijan domicilio en {{CIUDAD_FIRMA}}." . $sigBilateral
                ];

            case 'orden-compra-aceptacion-comercial':
                return [
                    'titulo' => 'Orden de Compra y Aceptación Comercial Vinculante (Art. 97 C. de Comercio)',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "ORDEN DE COMPRA Y ACEPTACIÓN COMERCIAL (ART. 97 CÓDIGO DE COMERCIO)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada por {{REPRESENTANTE_LEGAL}}, y {{NOMBRE}}, RUT {{RUT}}, formalizan:\n\n" .
                        "PRIMERO: ACEPTACIÓN COMERCIAL Y ALCANCE\n" .
                        "Se aprueba y acepta la Orden de Compra N° {{NUMERO_OC}}, por el siguiente suministro o servicio: {{ALCANCE_PROPUESTA}}.\n\n" .
                        "SEGUNDO: MONTO, PLAZO DE ENTREGA Y FACTURACIÓN\n" .
                        "Monto total convenido: {{MONTO_TOTAL}}. Plazo máximo de entrega o ejecución: {{PLAZO_ENTREGA}}, contra emisión de factura electrónica conforme a la Ley N° 19.983." . $sigBilateral
                ];

            default:
                return [
                    'titulo' => 'Instrumento Legal Corporativo - SinNotario.cl',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "INSTRUMENTO PRIVADO CORPORATIVO (LEY N° 19.799)\n\n" .
                        "En {{CIUDAD_FIRMA}}, República de Chile, a {{FECHA_FIRMA}}, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, representada legalmente por {{REPRESENTANTE_LEGAL}}, y don/doña {{NOMBRE}}, cédula de identidad N° {{RUT}}, correo {{EMAIL}}.\n\n" .
                        "PRIMERO: OBJETO DEL ACUERDO\n" .
                        "Las partes convienen formalizar el presente acuerdo en el marco de sus relaciones corporativas, acordando las condiciones estipuladas en este documento.\n\n" .
                        "SEGUNDO: OBLIGACIONES Y CUMPLIMIENTO DE BUENA FE\n" .
                        "Las partes se obligan a ejecutar fielmente lo acordado conforme al Artículo 1545 y 1546 del Código Civil.\n\n" .
                        "TERCERO: VALIDEZ ELECTRÓNICA Y DOMICILIO\n" .
                        "El presente instrumento se suscribe con firma electrónica conforme a la Ley N° 19.799, fijando las partes domicilio en {{CIUDAD_FIRMA}}." . $sigBilateral
                ];
        }
    }

    /**
     * Obtiene el catálogo de packs prepagados configurados en el sistema
     */
    public static function getPrepaidPacks() {
        $pdo = Database::getInstance();
        $stmt = $pdo->query("SELECT key, value FROM system_settings WHERE key LIKE 'b2b_pack_%'");
        $settings = $stmt ? $stmt->fetchAll(PDO::FETCH_KEY_PAIR) : [];

        // 4 Packs Firma Electrónica Simple (FES) + 4 Packs Firma Avanzada (FEA)
        $packsRet = [
            // --- LÍNEA FIRMA ELECTRÓNICA SIMPLE (FES) ---
            'PACK_FES_10' => [
                'id' => 'PACK_FES_10',
                'tipo_firma' => 'FES',
                'nombre' => $settings['b2b_pack_fes_10_nombre'] ?? 'Pack FES Bienvenida 10',
                'firmas' => (int)($settings['b2b_pack_fes_10_firmas'] ?? 10),
                'precio_unit' => (int)($settings['b2b_pack_fes_10_precio_unit'] ?? 1990),
                'total' => (int)($settings['b2b_pack_fes_10_firmas'] ?? 10) * (int)($settings['b2b_pack_fes_10_precio_unit'] ?? 1990),
                'ahorro_desc' => $settings['b2b_pack_fes_10_ahorro'] ?? 'Firma Simple de inicio sin compromisos',
                'badge' => $settings['b2b_pack_fes_10_badge'] ?? '🚀 STARTER FES'
            ],
            'PACK_FES_50' => [
                'id' => 'PACK_FES_50',
                'tipo_firma' => 'FES',
                'nombre' => $settings['b2b_pack_fes_50_nombre'] ?? 'Pack FES 50 Firmas',
                'firmas' => (int)($settings['b2b_pack_fes_50_firmas'] ?? 50),
                'precio_unit' => (int)($settings['b2b_pack_fes_50_precio_unit'] ?? 1690),
                'total' => (int)($settings['b2b_pack_fes_50_firmas'] ?? 50) * (int)($settings['b2b_pack_fes_50_precio_unit'] ?? 1690),
                'ahorro_desc' => $settings['b2b_pack_fes_50_ahorro'] ?? 'Ahorro 40% vs trámite individual',
                'badge' => $settings['b2b_pack_fes_50_badge'] ?? 'PACK 50 FES'
            ],
            'PACK_FES_200' => [
                'id' => 'PACK_FES_200',
                'tipo_firma' => 'FES',
                'nombre' => $settings['b2b_pack_fes_200_nombre'] ?? 'Pack FES 200 Firmas',
                'firmas' => (int)($settings['b2b_pack_fes_200_firmas'] ?? 200),
                'precio_unit' => (int)($settings['b2b_pack_fes_200_precio_unit'] ?? 1290),
                'total' => (int)($settings['b2b_pack_fes_200_firmas'] ?? 200) * (int)($settings['b2b_pack_fes_200_precio_unit'] ?? 1290),
                'ahorro_desc' => $settings['b2b_pack_fes_200_ahorro'] ?? 'Ahorro 55% para nómina y trámites',
                'badge' => $settings['b2b_pack_fes_200_badge'] ?? 'MÁS POPULAR FES'
            ],
            'PACK_FES_500' => [
                'id' => 'PACK_FES_500',
                'tipo_firma' => 'FES',
                'nombre' => $settings['b2b_pack_fes_500_nombre'] ?? 'Pack FES 500 Enterprise',
                'firmas' => (int)($settings['b2b_pack_fes_500_firmas'] ?? 500),
                'precio_unit' => (int)($settings['b2b_pack_fes_500_precio_unit'] ?? 990),
                'total' => (int)($settings['b2b_pack_fes_500_firmas'] ?? 500) * (int)($settings['b2b_pack_fes_500_precio_unit'] ?? 990),
                'ahorro_desc' => $settings['b2b_pack_fes_500_ahorro'] ?? 'Tarifa mínima corporativa ($990 c/u)',
                'badge' => $settings['b2b_pack_fes_500_badge'] ?? 'ESCALA CORPORATIVA'
            ],

            // --- LÍNEA FIRMA ELECTRÓNICA AVANZADA (FEA SPOT / CLAVEÚNICA / DT) ---
            'PACK_FEA_10' => [
                'id' => 'PACK_FEA_10',
                'tipo_firma' => 'FEA',
                'nombre' => $settings['b2b_pack_fea_10_nombre'] ?? ($settings['b2b_pack_10_nombre'] ?? 'Pack FEA Bienvenida 10'),
                'firmas' => (int)($settings['b2b_pack_fea_10_firmas'] ?? ($settings['b2b_pack_10_firmas'] ?? 10)),
                'precio_unit' => (int)($settings['b2b_pack_fea_10_precio_unit'] ?? ($settings['b2b_pack_10_precio_unit'] ?? 3990)),
                'total' => (int)($settings['b2b_pack_fea_10_firmas'] ?? 10) * (int)($settings['b2b_pack_fea_10_precio_unit'] ?? 3990),
                'ahorro_desc' => $settings['b2b_pack_fea_10_ahorro'] ?? 'Firma Avanzada con ClaveÚnica para probar',
                'badge' => $settings['b2b_pack_fea_10_badge'] ?? '🚀 STARTER FEA'
            ],
            'PACK_FEA_50' => [
                'id' => 'PACK_FEA_50',
                'tipo_firma' => 'FEA',
                'nombre' => $settings['b2b_pack_fea_50_nombre'] ?? ($settings['b2b_pack_50_nombre'] ?? 'Pack FEA 50 Firmas'),
                'firmas' => (int)($settings['b2b_pack_fea_50_firmas'] ?? ($settings['b2b_pack_50_firmas'] ?? 50)),
                'precio_unit' => (int)($settings['b2b_pack_fea_50_precio_unit'] ?? ($settings['b2b_pack_50_precio_unit'] ?? 3490)),
                'total' => (int)($settings['b2b_pack_fea_50_firmas'] ?? 50) * (int)($settings['b2b_pack_fea_50_precio_unit'] ?? 3490),
                'ahorro_desc' => $settings['b2b_pack_fea_50_ahorro'] ?? 'Ahorro 30% en Firma Avanzada',
                'badge' => $settings['b2b_pack_fea_50_badge'] ?? 'PACK 50 FEA'
            ],
            'PACK_FEA_200' => [
                'id' => 'PACK_FEA_200',
                'tipo_firma' => 'FEA',
                'nombre' => $settings['b2b_pack_fea_200_nombre'] ?? ($settings['b2b_pack_200_nombre'] ?? 'Pack FEA 200 Firmas'),
                'firmas' => (int)($settings['b2b_pack_fea_200_firmas'] ?? ($settings['b2b_pack_200_firmas'] ?? 200)),
                'precio_unit' => (int)($settings['b2b_pack_fea_200_precio_unit'] ?? ($settings['b2b_pack_200_precio_unit'] ?? 2790)),
                'total' => (int)($settings['b2b_pack_fea_200_firmas'] ?? 200) * (int)($settings['b2b_pack_fea_200_precio_unit'] ?? 2790),
                'ahorro_desc' => $settings['b2b_pack_fea_200_ahorro'] ?? 'Ahorro 45% para contratos de trabajo',
                'badge' => $settings['b2b_pack_fea_200_badge'] ?? 'MÁS POPULAR FEA'
            ],
            'PACK_FEA_500' => [
                'id' => 'PACK_FEA_500',
                'tipo_firma' => 'FEA',
                'nombre' => $settings['b2b_pack_fea_500_nombre'] ?? ($settings['b2b_pack_500_nombre'] ?? 'Pack FEA 500 Enterprise'),
                'firmas' => (int)($settings['b2b_pack_fea_500_firmas'] ?? ($settings['b2b_pack_500_firmas'] ?? 500)),
                'precio_unit' => (int)($settings['b2b_pack_fea_500_precio_unit'] ?? ($settings['b2b_pack_500_precio_unit'] ?? 1990)),
                'total' => (int)($settings['b2b_pack_fea_500_firmas'] ?? 500) * (int)($settings['b2b_pack_fea_500_precio_unit'] ?? 1990),
                'ahorro_desc' => $settings['b2b_pack_fea_500_ahorro'] ?? 'Tarifa mínima FEA garantizada',
                'badge' => $settings['b2b_pack_fea_500_badge'] ?? 'FEA ENTERPRISE'
            ]
        ];

        // Aliases retrocompatibles
        $packsRet['PACK_10'] = &$packsRet['PACK_FEA_10'];
        $packsRet['PACK_50'] = &$packsRet['PACK_FEA_50'];
        $packsRet['PACK_200'] = &$packsRet['PACK_FEA_200'];
        $packsRet['PACK_500'] = &$packsRet['PACK_FEA_500'];

        return $packsRet;
    }

    /**
     * Recargar bolsa de firmas prepagadas
     */
    public static function rechargePrepagoBag($companyId, $packType) {
        $pdo = Database::getInstance();

        $packs = self::getPrepaidPacks();

        if (!isset($packs[$packType])) {
            throw new Exception("Tipo de bolsa no válida.");
        }

        $pack = $packs[$packType];
        $isFea = ($pack['tipo_firma'] ?? 'FES') === 'FEA' || strpos($packType, 'FEA') !== false;
        $saldoCol = $isFea ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';

        $stmtC = $pdo->prepare("SELECT {$saldoCol} FROM companies WHERE id = ?");
        $stmtC->execute([$companyId]);
        $saldoActual = (int)$stmtC->fetchColumn();
        $nuevoSaldo = $saldoActual + $pack['firmas'];

        $stmtUpd = $pdo->prepare("
            UPDATE companies 
            SET {$saldoCol} = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmtUpd->execute([$nuevoSaldo, $companyId]);

        // Registrar movimiento
        $tipoLabel = $isFea ? 'FEA (Avanzada)' : 'FES (Simple)';
        $stmtLog = $pdo->prepare("
            INSERT INTO b2b_billing_logs (
                company_id, tipo_movimiento, modalidad, cantidad_firmas,
                monto_clp, saldo_anterior, saldo_nuevo, descripcion
            ) VALUES (?, 'RECARGA_PREPAGO', 'PREPAGO', ?, ?, ?, ?, ?)
        ");
        $stmtLog->execute([
            $companyId,
            $pack['firmas'],
            $pack['total'],
            $saldoActual,
            $nuevoSaldo,
            "Recarga de {$pack['nombre']} ({$tipoLabel}) a \${$pack['precio_unit']} c/u"
        ]);

        return [
            'success' => true,
            'pack' => $pack,
            'tipo_firma' => $isFea ? 'FEA' : 'FES',
            'saldo_anterior' => $saldoActual,
            'saldo_nuevo' => $nuevoSaldo,
            'message' => "Bolsa de {$pack['firmas']} firmas ({$tipoLabel}) activada exitosamente."
        ];
    }

    /**
     * Actualiza la configuración de WhatsApp Oficial Dedicado de la empresa
     */
    public static function updateCompanyWhatsApp($companyId, $phone, $instanceId) {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("
            UPDATE companies
            SET whatsapp_phone = ?, whatsapp_instance_id = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([$phone, $instanceId, $companyId]);

        return [
            'success' => true,
            'whatsapp_phone' => $phone,
            'whatsapp_instance_id' => $instanceId,
            'message' => 'Configuración de WhatsApp Oficial Dedicado actualizada.'
        ];
    }

    /**
     * Emite y difunde un PDF Único Masivo (Reglamento Interno, Ley Karin, EPP, etc.)
     * Almacena el PDF común en R2 y crea los documentos individuales en cada expediente con convocatoria por WhatsApp y Email.
     */
    public static function broadcastPdfBatch(int $companyId, int $userId, string $titulo, string $categoria, string $pdfBase64, string $fileName, array $workers, array $repLegal, string $tipoFirma = 'FES') {
        $pdo = Database::getInstance();
        $tipoFirma = strtoupper($tipoFirma) === 'FEA' ? 'FEA' : 'FES';

        if (empty($pdfBase64)) {
            throw new Exception("El archivo PDF es requerido.");
        }

        $binaryPdf = base64_decode($pdfBase64);
        if (!$binaryPdf || strlen($binaryPdf) < 10 || substr($binaryPdf, 0, 4) !== '%PDF') {
            throw new Exception("El archivo proporcionado no es un documento PDF válido.");
        }

        if (strlen($binaryPdf) > 15 * 1024 * 1024) {
            throw new Exception("El archivo PDF supera el tamaño máximo permitido de 15 MB. Comprímelo antes de emitir.");
        }

        if (preg_match('/\/Encrypt\b/', $binaryPdf)) {
            throw new Exception("El archivo PDF está protegido con contraseña o cifrado. Quita la clave antes de emitir el lote.");
        }

        if (!preg_match('/\/Type\s*\/Page\b/', $binaryPdf) && !preg_match('/\/Count\s+[1-9]/', $binaryPdf)) {
            throw new Exception("El archivo PDF no contiene páginas legibles o se encuentra dañado.");
        }

        $pdfSha256 = hash('sha256', $binaryPdf);
        $totalWorkers = count($workers);
        if ($totalWorkers === 0) {
            throw new Exception("Debes incluir al menos un trabajador en la nómina destinataria.");
        }

        // 1. Obtener y validar datos de la empresa y saldo de firmas (Dual FES / FEA)
        $stmtC = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
        $stmtC->execute([$companyId]);
        $company = $stmtC->fetch(PDO::FETCH_ASSOC);

        if (!$company) {
            throw new Exception("Empresa no encontrada.");
        }

        $modalidad = strtoupper($company['modalidad_cobro'] ?? 'PREPAGO');
        $saldoCol = $tipoFirma === 'FEA' ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';
        $saldoDisponible = (int)($company[$saldoCol] ?? 0);
        $tarifaUnit = (int)($company['tarifa_tramo_clp'] ?? 2490);
        $tipoLabel = $tipoFirma === 'FEA' ? 'Firma Avanzada ClaveÚnica (FEA)' : 'Firma Simple (FES)';

        if ($modalidad === 'PREPAGO' && $saldoDisponible < $totalWorkers) {
            throw new Exception("Saldo de firmas prepago insuficiente. Tienes {$saldoDisponible} firmas disponibles de {$tipoLabel} y necesitas {$totalWorkers}. Por favor, recarga una bolsa de firmas de {$tipoLabel}.");
        }

        // 2. Almacenar PDF maestro en Cloudflare R2
        require_once __DIR__ . '/../../api/adapters/StorageR2Adapter.php';
        $r2 = new StorageR2Adapter();
        $safeName = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', $fileName ?: 'documento_difusion.pdf');
        $r2Key = "b2b/broadcast/{$companyId}/" . date('Ymd_His') . "_{$safeName}";

        if ($r2->isConfigured()) {
            $r2Uploaded = $r2->uploadFile($r2Key, $binaryPdf, 'application/pdf');
            if (!$r2Uploaded) {
                // Fallback local
                $localDir = __DIR__ . '/../../storage/documents/broadcast/';
                if (!is_dir($localDir)) mkdir($localDir, 0755, true);
                file_put_contents($localDir . basename($r2Key), $binaryPdf);
            }
        } else {
            $localDir = __DIR__ . '/../../storage/documents/broadcast/';
            if (!is_dir($localDir)) mkdir($localDir, 0755, true);
            file_put_contents($localDir . basename($r2Key), $binaryPdf);
        }

        // 3. Crear Lote B2B tipo BROADCAST_PDF
        $batchHash = hash('sha256', $titulo . '_' . $pdfSha256 . '_' . time());
        $stmtBatch = $pdo->prepare("
            INSERT INTO b2b_batches (
                company_id, user_id, titulo, template_slug, tipo_firma,
                total_records, valid_records, invalid_records,
                status, batch_hash, batch_type, pdf_r2_key, pdf_sha256
            ) VALUES (?, ?, ?, 'pdf-difusion-masiva', ?, ?, ?, 0, 'EN_FIRMA', ?, 'BROADCAST_PDF', ?, ?)
        ");
        $stmtBatch->execute([
            $companyId,
            $userId,
            $titulo,
            $tipoFirma,
            $totalWorkers,
            $totalWorkers,
            $batchHash,
            $r2Key,
            $pdfSha256
        ]);
        $batchId = $pdo->lastInsertId();

        $repNombre = !empty($repLegal['nombre']) ? trim($repLegal['nombre']) : ($company['rep_legal_nombre'] ?: 'Representante Legal');
        $repRut = !empty($repLegal['rut']) ? trim($repLegal['rut']) : ($company['rep_legal_rut'] ?: '17.297.004-4');
        $repEmail = !empty($repLegal['email']) ? trim($repLegal['email']) : ($company['rep_legal_email'] ?: 'contacto@keystoneadvisors.cl');
        $now = date('Y-m-d H:i:s');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        // 4. Procesar cada trabajador: crear document, signers y vincular a worker_folder
        $processedCount = 0;
        require_once __DIR__ . '/WhatsAppService.php';
        $wa = new WhatsAppService();
        $waInstance = !empty($company['whatsapp_instance_id']) ? $company['whatsapp_instance_id'] : null;

        $stmtItem = $pdo->prepare("
            INSERT INTO b2b_batch_items (
                batch_id, fila_num, colaborador_nombre, colaborador_rut,
                colaborador_email, colaborador_telefono, cargo, sueldo,
                is_valid, status, document_id, fecha_firma
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'FIRMADO', ?, ?)
        ");

        foreach ($workers as $idx => $w) {
            $filaNum = $idx + 1;
            $rut = self::formatRut($w['rut'] ?? '');
            $nombre = trim($w['nombre'] ?? '');
            $email = trim($w['email'] ?? '');
            $tel = trim($w['telefono'] ?? '');
            $cargo = trim($w['cargo'] ?? 'Colaborador');

            $verifCode = 'SN-DIF-' . strtoupper(substr(md5(uniqid($rut, true)), 0, 10));

            // Crear documento de acuse de recibo y firma
            $stmtDoc = $pdo->prepare("
                INSERT INTO documents (
                    codigo_verificacion, user_id, titulo,
                    estado, pdf_sha256, pdf_r2_key, estado_pago, monto_pagado, tipo_firma
                ) VALUES (?, ?, ?, 'PENDIENTE_FIRMAS', ?, ?, 'PAGADO', 4990, ?)
            ");
            $docTitle = "{$titulo} - {$nombre}";
            $stmtDoc->execute([$verifCode, $userId, $docTitle, $pdfSha256, $r2Key, $tipoFirma]);
            $docId = $pdo->lastInsertId();

            // Firmante 1: Empleador (firmado por representante)
            $tokenRep = bin2hex(random_bytes(16));
            $stmtRep = $pdo->prepare("
                INSERT INTO document_signers (
                    document_id, rol_firmante, rut, tipo_documento, nombre_completo,
                    es_representante, empresa_razon_social, empresa_rut,
                    email, telefono, orden_firma, token_acceso, estado_firma,
                    metodo_firma, fecha_firma, ip_firma
                ) VALUES (?, 'EMPLEADOR', ?, 'RUT', ?, 1, ?, ?, ?, '+56984180479', 1, ?, 'FIRMADO', 'FEA', ?, ?)
            ");
            $stmtRep->execute([
                $docId,
                $repRut,
                $repNombre,
                $company['razon_social'] ?: 'Keystone Advisors SpA',
                $company['rut'] ?: '78.089.686-8',
                $repEmail,
                $tokenRep,
                $now,
                $ip
            ]);

            // Firmante 2: Colaborador
            $tokenColab = bin2hex(random_bytes(16));
            $stmtColab = $pdo->prepare("
                INSERT INTO document_signers (
                    document_id, rol_firmante, rut, tipo_documento, nombre_completo,
                    es_representante, email, telefono, orden_firma, token_acceso,
                    estado_firma, metodo_firma
                ) VALUES (?, 'TRABAJADOR', ?, 'RUT', ?, 0, ?, ?, 2, ?, 'NOTIFICADO', ?)
            ");
            $stmtColab->execute([
                $docId,
                $rut,
                $nombre,
                $email,
                $tel,
                $tokenColab,
                $tipoFirma
            ]);

            // Vincular al lote
            $stmtItem->execute([
                $batchId,
                $filaNum,
                $nombre,
                $rut,
                $email,
                $tel,
                $cargo,
                '0',
                $docId,
                $now
            ]);

            // Vincular al Expediente Digital del Trabajador
            try {
                self::linkWorkerFolderDocument(
                    $companyId,
                    $rut,
                    $nombre,
                    $email,
                    $tel,
                    $cargo,
                    $docId,
                    $categoria,
                    $docTitle,
                    $pdfSha256,
                    $r2Key
                );
            } catch (Exception $eFolder) {
                error_log("Error vinculando expediente para {$rut}: " . $eFolder->getMessage());
            }

            // Despacho de notificación WhatsApp si la empresa tiene WhatsApp Oficial conectado
            if (!empty($waInstance) && !empty($tel)) {
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443;
                $host = $_SERVER['HTTP_HOST'] ?? '';
                $baseUrl = !empty($host) ? (($isHttps ? 'https://' : 'http://') . $host) : (getenv('APP_URL') ?: 'https://sinnotario.cl');
                $signUrl = rtrim($baseUrl, '/') . "/firmar.php?code={$verifCode}&token={$tokenColab}";
                $waMsg = "Hola {$nombre}. {$company['razon_social']} ha emitido el documento corporativo oficial: *{$titulo}*.\n\n" .
                         "Conforme a la normativa laboral, puedes revisar el PDF certificado y estampar tu firma de recepción conforme aquí:\n" .
                         "👉 {$signUrl}\n\n" .
                         "_Documento seguro certificado por SinNotario.cl bajo Ley N° 19.799._";
                try {
                    $wa->sendTextMessage($tel, $waMsg, $waInstance, (int)$docId, $nombre, 'B2B_NOTIFICACION_LABORAL', (int)$companyId);
                } catch (Exception $eWa) {
                    error_log("Error enviando WhatsApp a {$tel}: " . $eWa->getMessage());
                }
            }

            $processedCount++;
        }

        // 5. Descontar firmas de la bolsa prepagada (Dual FES / FEA)
        if ($modalidad === 'PREPAGO') {
            $nuevoSaldo = max(0, $saldoDisponible - $processedCount);
            $stmtUpdComp = $pdo->prepare("
                UPDATE companies 
                SET firmas_utilizadas = COALESCE(firmas_utilizadas, 0) + ?,
                    {$saldoCol} = ?,
                    updated_at = datetime('now') 
                WHERE id = ?
            ");
            $stmtUpdComp->execute([$processedCount, $nuevoSaldo, $companyId]);

            // Registrar en auditoría contable
            $stmtLog = $pdo->prepare("
                INSERT INTO b2b_billing_logs (
                    company_id, tipo_movimiento, modalidad, cantidad_firmas,
                    monto_clp, saldo_anterior, saldo_nuevo, descripcion
                ) VALUES (?, 'CONSUMO_FIRMA', 'PREPAGO', ?, 0, ?, ?, ?)
            ");
            $stmtLog->execute([
                $companyId,
                $processedCount,
                $saldoDisponible,
                $nuevoSaldo,
                "Difusión Masiva PDF '{$titulo}' ({$tipoLabel}) para {$processedCount} colaboradores (Lote #{$batchId})"
            ]);
        } else {
            // Postpago
            $gastoAcumulado = (int)($company['gasto_acumulado_periodo'] ?? 0) + ($processedCount * $tarifaUnit);
            $stmtUpdComp = $pdo->prepare("
                UPDATE companies 
                SET firmas_utilizadas = COALESCE(firmas_utilizadas, 0) + ?,
                    gasto_acumulado_periodo = ?,
                    updated_at = datetime('now') 
                WHERE id = ?
            ");
            $stmtUpdComp->execute([$processedCount, $gastoAcumulado, $companyId]);
        }

        return [
            'success' => true,
            'batch_id' => $batchId,
            'titulo' => $titulo,
            'total_workers' => $processedCount,
            'pdf_sha256' => $pdfSha256,
            'saldo_anterior' => $saldoPrepago,
            'saldo_restante' => ($modalidad === 'PREPAGO') ? max(0, $saldoPrepago - $processedCount) : null,
            'message' => "Se emitieron y difundieron exitosamente {$processedCount} documentos. Cada trabajador ha sido convocado y el PDF quedó archivado en su Expediente Digital."
        ];
    }

    /**
     * Exporta el lote al formato oficial del Registro Electrónico Laboral de la Dirección del Trabajo (Ley N° 21.327)
     */
    public static function exportDtCsv($batchId) {
        $pdo = Database::getInstance();

        $stmt = $pdo->prepare("
            SELECT i.*, b.titulo, b.created_at as batch_date,
                   c.rut as empresa_rut, c.razon_social
            FROM b2b_batch_items i
            JOIN b2b_batches b ON i.batch_id = b.id
            LEFT JOIN companies c ON b.company_id = c.id
            WHERE i.batch_id = ?
            ORDER BY i.fila_num ASC
        ");
        $stmt->execute([$batchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            throw new Exception("Lote sin datos para exportar.");
        }

        // Encabezado oficial estándar DT (Separado por punto y coma conforme a Libro Digital DT)
        $csv = "RUT_EMPLEADOR;RAZON_SOCIAL;RUT_TRABAJADOR;NOMBRE_TRABAJADOR;CARGO;SUELDO_BASE;FECHA_INICIO;JORNADA;ESTADO_CONTRATO;CODIGO_SINNOTARIO\r\n";

        foreach ($rows as $r) {
            $rutEmp = str_replace(['.', '-'], '', $r['empresa_rut'] ?: '780896868');
            $razon = str_replace(';', ',', $r['razon_social'] ?: 'Keystone Advisors SpA');
            $rutTrab = str_replace(['.', '-'], '', $r['colaborador_rut']);
            $nomTrab = str_replace(';', ',', $r['colaborador_nombre']);
            $cargo = str_replace(';', ',', $r['cargo'] ?: 'Operador');
            $sueldo = preg_replace('/[^0-9]/', '', $r['sueldo'] ?: '500000');
            $fecha = date('d/m/Y', strtotime($r['batch_date']));
            $jornada = "Ordinaria 40 Horas (Ley 21.561)";
            $estado = ($r['status'] === 'FIRMADO') ? 'FIRMADO_EMPLEADOR' : 'PENDIENTE';
            $codigo = $r['document_id'] ? ('SN-DOC-' . $r['document_id']) : 'SN-PENDIENTE';

            $csv .= "{$rutEmp};{$razon};{$rutTrab};{$nomTrab};{$cargo};{$sueldo};{$fecha};{$jornada};{$estado};{$codigo}\r\n";
        }

        return $csv;
    }

    /**
     * Elimina EXCLUSIVAMENTE un lote piloto de simulación sin firmas registradas.
     * Bloquea cualquier eliminación de lotes oficiales o documentos ya firmados (parcial o totalmente).
     */
    public static function deleteBatch($batchId, $companyId) {
        $pdo = Database::getInstance();
        $stmtB = $pdo->prepare("SELECT * FROM b2b_batches WHERE id = ? AND company_id = ?");
        $stmtB->execute([$batchId, $companyId]);
        $batch = $stmtB->fetch(PDO::FETCH_ASSOC);

        if (!$batch) {
            throw new Exception("Lote no encontrado o no pertenece a la empresa.");
        }

        // Blindaje 1: Solo se permite limpiar lotes de simulación/piloto
        if (strtoupper((string)($batch['status'] ?? '')) !== 'SIMULACION') {
            throw new Exception("Por integridad legal y probatoria, no se pueden eliminar lotes oficiales emitidos. Solo es posible limpiar lotes piloto de simulación.");
        }

        // Obtener documentos asociados
        $stmtDocs = $pdo->prepare("SELECT document_id FROM b2b_batch_items WHERE batch_id = ? AND document_id IS NOT NULL");
        $stmtDocs->execute([$batchId]);
        $docIds = $stmtDocs->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($docIds)) {
            $inClause = implode(',', array_map('intval', $docIds));

            // Blindaje 2: Jamás eliminar si algún documento tiene estado firmado o al menos 1 firma estampada
            $signedDocs = (int)$pdo->query("
                SELECT COUNT(*) FROM documents
                WHERE id IN ($inClause)
                  AND UPPER(COALESCE(estado, '')) IN ('FIRMADO', 'FIRMADO_PARCIAL', 'PARCIAL', 'COMPLETADO', 'SIGNED', 'PARTIAL', 'COMPLETED')
            ")->fetchColumn();

            $signedSigners = (int)$pdo->query("
                SELECT COUNT(*) FROM document_signers
                WHERE document_id IN ($inClause)
                  AND (UPPER(COALESCE(estado_firma, '')) = 'FIRMADO' OR fecha_firma IS NOT NULL)
            ")->fetchColumn();

            if ($signedDocs > 0 || $signedSigners > 0) {
                throw new Exception("Operación bloqueada: el lote contiene documentos con al menos una firma registrada y son inmutables bajo Ley N° 19.799.");
            }

            // Eliminar firmantes y documentos generados en simulación sin firmas
            $pdo->exec("DELETE FROM document_signers WHERE document_id IN ($inClause)");
            $pdo->exec("DELETE FROM documents WHERE id IN ($inClause)");
        }

        // Eliminar items y el lote
        $pdo->prepare("DELETE FROM b2b_batch_items WHERE batch_id = ?")->execute([$batchId]);
        $pdo->prepare("DELETE FROM b2b_batches WHERE id = ?")->execute([$batchId]);

        return ['success' => true, 'message' => "Lote #{$batchId} eliminado correctamente."];
    }
}
