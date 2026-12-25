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

            // Firmante 1: Empleador (firmado en este acto por el representante legal)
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
                $batch['razon_social'] ?: 'Keystone Advisors SpA',
                $batch['empresa_rut'] ?: '78.089.686-8',
                $repEmail,
                $tokenRep,
                $now,
                $ip
            ]);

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
            try {
                $pdfResult = DocumentPdfService::generateAndVaultDocument($docId);

                if (!empty($pdfResult['pdf_sha256'])) {
                    $stmtUpdDoc = $pdo->prepare("UPDATE documents SET pdf_sha256 = ?, pdf_r2_key = ? WHERE id = ?");
                    $stmtUpdDoc->execute([$pdfResult['pdf_sha256'], $pdfResult['r2_key'] ?? null, $docId]);
                }
            } catch (Exception $ePdf) {
                error_log("Error generando PDF para batch item {$item['id']}: " . $ePdf->getMessage());
            }

            // Actualizar item
            $stmtUpdItem = $pdo->prepare("
                UPDATE b2b_batch_items
                SET document_id = ?, status = 'FIRMADO', fecha_firma = ?
                WHERE id = ?
            ");
            $stmtUpdItem->execute([$docId, $now, $item['id']]);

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
                        <div style='background-color:#2E1F05; border:1px dashed #F59E0B; border-radius:10px; padding:13px 16px; margin-bottom:18px;'>
                            <strong style='color:#FBBF24; font-size:12.5px; text-transform:uppercase; letter-spacing:0.6px;'>Modo Simulación / Piloto de Ensayo B2B</strong>
                            <p style='color:#FDE68A; font-size:12px; margin:5px 0 0; line-height:1.5;'>
                                Correo de prueba generado exclusivamente para validar el diseño, variables y flujo de firma antes de emitirlo formalmente a la nómina de trabajadores.
                            </p>
                        </div>
                        <p style='font-size:16px; color:#F8FAFC; font-weight:700; margin:0 0 10px;'>
                            Estimado(a) <strong style='color:#FFFFFF;'>" . htmlspecialchars($item['colaborador_nombre']) . "</strong>,
                        </p>
                        <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 16px;'>
                            <strong style='color:#38BDF8;'>" . htmlspecialchars($empresaNombre) . "</strong> ha preparado el siguiente documento contractual en el marco de la prueba piloto de emisión masiva:
                        </p>
                        <div style='background-color:#030816; border:1px solid #1E3A5F; border-left:4px solid #38BDF8; border-radius:10px; padding:14px 16px; margin:18px 0; font-size:13px; color:#CBD5E1; line-height:1.7;'>
                            <div>Documento: <strong style='color:#FFFFFF;'>" . htmlspecialchars($docTitle) . "</strong></div>
                            <div>Certificación: <strong style='color:#34D399;'>" . htmlspecialchars($tipoLabel) . "</strong></div>
                            <div>Folio Criptográfico: <strong style='color:#38BDF8; font-family:monospace;'>" . htmlspecialchars($code) . "</strong></div>
                        </div>
                        <div style='text-align:center; margin:26px 0;'>
                            <a href='{$signUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:13px 28px; border-radius:10px; font-weight:800; font-size:14px; display:inline-block;'>
                                Abrir y Probar Enlace de Firma
                            </a>
                        </div>
                        <p style='font-size:12px; color:#94A3B8; text-align:center; margin:0;'>
                            Enlace directo: <a href='{$signUrl}' style='color:#38BDF8; word-break:break-all;'>{$signUrl}</a>
                        </p>
                    ";
                } else {
                    $emailSubject = "Firma Requerida: {$docTitle} — {$empresaNombre}";
                    $emailBody = "
                        <div style='margin-bottom:16px;'>
                            <span style='display:inline-block; background-color:#0B2545; border:1px solid #38BDF8; color:#38BDF8; font-size:11px; font-weight:800; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                                Documento Laboral Listo para Firma
                            </span>
                        </div>
                        <p style='font-size:16px; color:#F8FAFC; font-weight:700; margin:0 0 10px;'>
                            Hola <strong style='color:#FFFFFF;'>" . htmlspecialchars($item['colaborador_nombre']) . "</strong>,
                        </p>
                        <p style='font-size:14px; color:#CBD5E1; line-height:1.65; margin:0 0 16px;'>
                            <strong style='color:#38BDF8;'>" . htmlspecialchars($empresaNombre) . "</strong> ha emitido tu documento <strong style='color:#FFFFFF;'>" . htmlspecialchars($docTitle) . "</strong> con firma electrónica certificada bajo la Ley N° 19.799.
                        </p>
                        <div style='background-color:#030816; border:1px solid #1E3A5F; border-left:4px solid #34D399; border-radius:10px; padding:14px 16px; margin:18px 0; font-size:13px; color:#CBD5E1; line-height:1.7;'>
                            <div>Documento: <strong style='color:#FFFFFF;'>" . htmlspecialchars($docTitle) . "</strong></div>
                            <div>Certificación: <strong style='color:#34D399;'>" . htmlspecialchars($tipoLabel) . "</strong></div>
                            <div>Folio Criptográfico: <strong style='color:#38BDF8; font-family:monospace;'>" . htmlspecialchars($code) . "</strong></div>
                        </div>
                        <div style='text-align:center; margin:26px 0;'>
                            <a href='{$signUrl}' style='background-color:#0284C7; background-image:linear-gradient(135deg, #0284C7 0%, #10B981 100%); color:#FFFFFF; text-decoration:none; padding:13px 28px; border-radius:10px; font-weight:800; font-size:14px; display:inline-block;'>
                                Revisar y Estampar Firma Digital
                            </a>
                        </div>
                        <p style='font-size:12px; color:#94A3B8; text-align:center; margin:0;'>
                            Enlace directo: <a href='{$signUrl}' style='color:#38BDF8; word-break:break-all;'>{$signUrl}</a>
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
        $stmtUpdBatch = $pdo->prepare("UPDATE b2b_batches SET status = 'EN_FIRMA', updated_at = datetime('now') WHERE id = ?");
        $stmtUpdBatch->execute([$batchId]);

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
    public static function getWorkerFolderDetail($folderId) {
        $pdo = Database::getInstance();
        $stmtF = $pdo->prepare("SELECT * FROM worker_folders WHERE id = ?");
        $stmtF->execute([$folderId]);
        $folder = $stmtF->fetch(PDO::FETCH_ASSOC);

        if (!$folder) {
            throw new Exception("Expediente no encontrado.");
        }

        $stmtDocs = $pdo->prepare("
            SELECT d.*, doc.codigo_verificacion, doc.pdf_sha256 as doc_sha, doc.pdf_r2_key as doc_r2
            FROM worker_documents d
            LEFT JOIN documents doc ON d.document_id = doc.id
            WHERE d.worker_folder_id = ?
            ORDER BY d.id DESC
        ");
        $stmtDocs->execute([$folderId]);
        $docs = $stmtDocs->fetchAll(PDO::FETCH_ASSOC);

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
     * Devuelve el texto legal base con variables de una plantilla oficial para clonar
     */
    public static function getOfficialTemplateCloneText($slug) {
        $slug = trim($slug);
        switch ($slug) {
            case 'contrato-individual-trabajo':
                return [
                    'titulo' => 'Contrato Individual de Trabajo - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: COMPARECENCIA Y ANTECEDENTES\n" .
                        "En Santiago de Chile, comparecen por una parte {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, en adelante el \"Empleador\", y por la otra don/doña {{NOMBRE}}, cédula nacional de identidad N° {{RUT}}, en adelante el \"Trabajador\".\n\n" .
                        "SEGUNDO: NATURALEZA DE LOS SERVICIOS Y CARGO\n" .
                        "El Trabajador se compromete a prestar servicios personales y subordinados para el Empleador desempeñando el cargo de {{CARGO}}.\n\n" .
                        "TERCERO: JORNADA DE TRABAJO (LEY N° 21.561 DE 40 HORAS)\n" .
                        "La jornada ordinaria semanal será de 40 horas semanales distribuidas de lunes a viernes, con un tiempo diario de colación no imputable a la jornada.\n\n" .
                        "CUARTO: REMUNERACIONES Y BENEFICIOS\n" .
                        "El Empleador pagará al Trabajador un Sueldo Base mensual bruto de {{SUELDO}} pagadero dentro de los últimos días hábiles de cada mes mediante transferencia bancaria.\n\n" .
                        "QUINTO: DESCUENTOS LEGALES Y SEGURIDAD SOCIAL\n" .
                        "De las remuneraciones se deducirán los impuestos aplicables, cotizaciones previsionales (AFP, Fonasa/Isapre) y Seguro de Cesantía Ley N° 19.728.\n\n" .
                        "SEXTO: DURACIÓN Y VIGENCIA\n" .
                        "El presente contrato tendrá una duración de modalidad indefinida a contar de la fecha de suscripción.\n\n" .
                        "SÉPTIMO: DOMICILIO Y JURISDICCIÓN\n" .
                        "Para todos los efectos legales, las partes fijan su domicilio en la ciudad del lugar de prestación de servicios y se someten a la competencia de sus Juzgados de Letras del Trabajo."
                ];

            case 'finiquito-laboral-mutuo-acuerdo':
                return [
                    'titulo' => 'Finiquito Laboral por Mutuo Acuerdo - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: ANTECEDENTES DE LA RELACIÓN LABORAL\n" .
                        "Comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, quienes declaran que con esta fecha se pone término a la relación laboral que los unía desempeñando el cargo de {{CARGO}}.\n\n" .
                        "SEGUNDO: CAUSAL DE TÉRMINO\n" .
                        "El contrato de trabajo termina de común acuerdo entre las partes conforme al Artículo 159 N° 1 del Código del Trabajo.\n\n" .
                        "TERCERO: LIQUIDACIÓN DE HABERES E INDEMNIZACIONES\n" .
                        "El Empleador paga en este acto al Trabajador la suma total líquida de {{MONTO_TOTAL_FINIQUITO}} por conceptos de remuneraciones pendientes, feriado proporcional e indemnizaciones legales.\n\n" .
                        "CUARTO: FINIQUITO Y PODER LIBERATORIO\n" .
                        "El Trabajador declara recibir dicha suma a su entera conformidad y otorga al Empleador el más amplio, completo y total finiquito, no teniendo reclamo alguno que formular en lo presente ni en lo futuro."
                ];

            case 'prestacion-servicios-honorarios':
                return [
                    'titulo' => 'Contrato de Prestación de Servicios Profesionales - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: COMPARECENCIA Y ENCARGO PROFESIONAL\n" .
                        "Comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, como el \"Cliente\", y don/doña {{NOMBRE}}, cédula N° {{RUT}}, como el \"Prestador\", conviniendo la prestación de servicios independientes y autónomos.\n\n" .
                        "SEGUNDO: DESCRIPCIÓN DEL SERVICIO Y AUTONOMÍA TÉCNICA\n" .
                        "El Prestador ejecutará de forma autónoma, sin sujeción a horario ni subordinación, los servicios consistentes en: {{SERVICIO_DESCRIPCION}}.\n\n" .
                        "TERCERO: HONORARIOS Y FORMA DE PAGO\n" .
                        "El Cliente pagará al Prestador la suma bruta de {{HONORARIO_MENSUAL}} contra entrega de la correspondiente Boleta de Honorarios Electrónica ante el SII.\n\n" .
                        "CUARTO: BLINDAJE Y EXCLUSIÓN LABORAL\n" .
                        "Las partes dejan expresa constancia de que el presente contrato es de naturaleza estrictamente civil, regulado por las normas del arrendamiento de servicios del Código Civil, sin constituir vínculo laboral."
                ];

            case 'acuerdo-confidencialidad-nda':
                return [
                    'titulo' => 'Acuerdo de Confidencialidad y No Divulgación (NDA) - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: ANTECEDENTES Y PARTES\n" .
                        "Comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, cédula N° {{RUT}}, cargo {{CARGO}}, con el objeto de intercambiar información técnica y comercial reservada para: {{FINALIDAD_REUNION}}.\n\n" .
                        "SEGUNDO: DEFINICIÓN DE INFORMACIÓN CONFIDENCIAL\n" .
                        "Se entenderá por información confidencial todo dato financiero, técnico, operativo, de clientes o código fuente revelado verbalmente o por escrito.\n\n" .
                        "TERCERO: OBLIGACIÓN DE RESERVA Y NO DIVULGACIÓN\n" .
                        "La parte receptora se obliga a custodiar la información confidencial con el más alto estándar de reserva, no pudiendo revelarla a terceros sin autorización previa y escrita.\n\n" .
                        "CUARTO: VIGENCIA Y PENALIDADES\n" .
                        "La obligación de reserva regirá por un plazo de 3 años contados desde la suscripción, indemnizándose los perjuicios ante cualquier divulgación no autorizada."
                ];

            case 'contrato-arriendo-ley-21461':
                return [
                    'titulo' => 'Contrato de Arriendo Residencial - Empresa',
                    'categoria' => 'arriendo',
                    'cuerpo_texto' => "PRIMERO: INMUEBLE Y DESTINO\n" .
                        "El Arrendador cede en arrendamiento al Arrendatario don/doña {{NOMBRE}}, RUT {{RUT}}, la propiedad ubicada en {{DIRECCION_INMUEBLE}}, para destino exclusivamente habitacional.\n\n" .
                        "SEGUNDO: RENTA Y REAJUSTE\n" .
                        "La renta mensual será la suma de {{CANON_ARRIENDO_MENSUAL}}, pagadera dentro de los primeros 5 días de cada mes mediante transferencia electrónica.\n\n" .
                        "TERCERO: PROCEDIMIENTO MONITORIO LEY N° 21.461\n" .
                        "Las partes se someten expresamente a la Ley N° 21.461 (\"Devuélveme Mi Casa\") para el cobro ágil de rentas y restitución judicial inmediata en caso de mora.\n\n" .
                        "CUARTO: GARANTÍA\n" .
                        "El Arrendatario entrega en este acto {{MESES_GARANTIA}} mes(es) de renta como garantía de conservación del inmueble."
                ];

            case 'anexo-modificacion-contrato':
                return [
                    'titulo' => 'Anexo de Modificación de Contrato (Art. 11 CdT) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: ANTECEDENTES\nComparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, quienes mantienen contrato de trabajo vigente desde el {{FECHA_CONTRATO_ORIGINAL}}.\n\nSEGUNDO: MODIFICACIONES ACORDADAS (ART. 11 CDT)\nA contar del {{FECHA_VIGENCIA}}, las partes acuerdan modificar el contrato en lo siguiente: {{DETALLE_MODIFICACION}}.\n\nTERCERO: CONTINUIDAD\nEn todo lo no modificado expresamente continúan vigentes las demás cláusulas del contrato original."
                ];

            case 'pacto-horas-extraordinarias':
                return [
                    'titulo' => 'Pacto Trimestral de Horas Extraordinarias (Art. 32 CdT) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: OBJETO (ART. 32 CODIGO DEL TRABAJO)\nEntre {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, se pactan horas extraordinarias para atender: {{MOTIVO_HORAS_EXTRA}}.\n\nSEGUNDO: TOPE Y RECARGO 50%\nMáximo {{HORAS_MAX_DIA}}, pagadas con el recargo legal del 50%.\n\nTERCERO: VIGENCIA MÁXIMA 3 MESES\nRige desde el {{FECHA_INICIO}} hasta el {{FECHA_TERMINO}}."
                ];

            case 'comprobante-feriado-legal':
                return [
                    'titulo' => 'Comprobante de Feriado Legal / Vacaciones - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: OTORGAMIENTO (ART. 67 CDT)\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, concede a don/doña {{NOMBRE}}, RUT {{RUT}}, {{DIAS_HABILES}} días hábiles de feriado anual.\n\nSEGUNDO: PERÍODO Y SALDO\nSalida: {{FECHA_SALIDA}} | Retorno: {{FECHA_RETORNO}} | Saldo pendiente: {{SALDO_PENDIENTE}}."
                ];

            case 'carta-amonestacion-laboral':
                return [
                    'titulo' => 'Carta de Amonestación Laboral (Art. 154 CdT) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: AMONESTACIÓN ESCRITA\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, notifica a don/doña {{NOMBRE}}, RUT {{RUT}}, amonestación formal por hechos ocurridos el {{FECHA_HECHOS}}: {{HECHOS_AMONESTACION}}.\n\nSEGUNDO: NORMATIVA INFRINGIDA\nContravención a: {{NORMA_INFRINGIDA}}.\n\nTERCERO: RECEPCIÓN\nLa firma acredita recepción conforme, quedando a salvo su derecho a descargos."
                ];

            case 'anexo-teletrabajo-ley-21220':
                return [
                    'titulo' => 'Anexo de Teletrabajo Ley N° 21.220 - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: MODALIDAD (LEY N° 21.220)\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, RUT {{RUT}}, pactan modalidad de teletrabajo: {{DISTRIBUCION_TELETRABAJO}}, desde {{LUGAR_TELETRABAJO}}.\n\nSEGUNDO: ASIGNACIÓN Y DESCONEXIÓN\nAsignación mensual de conectividad/energía: {{ASIGNACION_TELETRABAJO}}. Derecho irrenunciable a desconexión digital de {{DESCONEXION_HORAS}}."
                ];

            case 'constancia-odi-riesgos-ds44':
                return [
                    'titulo' => 'Constancia Obligación de Informar Riesgos (ODI DS N° 44) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: OBLIGACIÓN DE INFORMAR (DS N° 44 / LEY 16.744)\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, instruye a don/doña {{NOMBRE}}, RUT {{RUT}}, cargo {{CARGO}}, sobre los riesgos laborales: {{RIESGOS_IDENTIFICADOS}}.\n\nSEGUNDO: EPP ENTREGADOS\nSe hace entrega conforme de: {{EPP_ENTREGADOS}}."
                ];

            case 'acta-entrega-activos-ti':
                return [
                    'titulo' => 'Acta de Entrega de Activos Corporativos - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: ENTREGA DE ACTIVOS\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, entrega a don/doña {{NOMBRE}}, RUT {{RUT}}, los siguientes activos para uso laboral exclusivo: {{DETALLE_ACTIVOS}} (valor referencial: {{VALOR_REFERENCIAL}}).\n\nSEGUNDO: CUSTODIA Y RESTITUCIÓN\nEl trabajador se obliga a cuidarlos y restituirlos íntegramente al término del contrato."
                ];

            case 'consentimiento-datos-personales':
                return [
                    'titulo' => 'Consentimiento Datos Personales (Ley 21.719) - Empresa',
                    'categoria' => 'laboral',
                    'cuerpo_texto' => "PRIMERO: CONSENTIMIENTO INFORMADO (LEYES 19.628 Y 21.719)\nDon/doña {{NOMBRE}}, RUT {{RUT}}, autoriza expresamente a {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, para tratar {{CATEGORIAS_DATOS}} con la finalidad de: {{FINALIDAD_DATOS}}, manteniendo sus derechos ARCO vigentes."
                ];

            case 'acuerdo-sla-dpa':
                return [
                    'titulo' => 'Acuerdo SLA y Protección de Datos (DPA) - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: NIVEL DE SERVICIO (SLA)\nEntre {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y {{NOMBRE}}, RUT {{RUT}}, se acuerda disponibilidad: {{DISPONIBILIDAD_SLA}} y penalidad: {{PENALIDAD_SLA}}.\n\nSEGUNDO: ENCARGO DE DATOS (DPA LEY 21.719)\nAlcance: {{ALCANCE_DPA}}."
                ];

            case 'declaracion-conflicto-intereses-compliance':
                return [
                    'titulo' => 'Declaración de Conflicto de Intereses y Compliance (Ley 21.595) - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: CUMPLIMIENTO (LEYES 20.393 Y 21.595)\nDon/doña {{NOMBRE}}, RUT {{RUT}}, adhiere al Modelo de Prevención de Delitos de {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}: {{MODELO_PREVENCION}}.\n\nSEGUNDO: DECLARACIÓN DE VÍNCULOS\n{{DECLARACION_VINCULOS}}."
                ];

            case 'compraventa-bienes-muebles':
                return [
                    'titulo' => 'Compraventa de Bienes Muebles B2B - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: OBJETO\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y {{NOMBRE}}, RUT {{RUT}}, celebran compraventa mercantil de: {{DETALLE_BIENES}}.\n\nSEGUNDO: PRECIO Y GARANTÍA\nPrecio total: {{PRECIO_TOTAL}} | Garantía técnica: {{GARANTIA_BIENES}}."
                ];

            case 'orden-compra-aceptacion-comercial':
                return [
                    'titulo' => 'Orden de Compra y Aceptación Comercial - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: ACEPTACIÓN (ART. 97 CÓDIGO DE COMERCIO)\n{{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, formaliza Orden de Compra N° {{NUMERO_OC}} con {{NOMBRE}}, RUT {{RUT}}, por: {{ALCANCE_PROPUESTA}}.\n\nSEGUNDO: MONTO Y PLAZO\nMonto total: {{MONTO_TOTAL}} | Plazo de entrega: {{PLAZO_ENTREGA}}."
                ];

            default:
                return [
                    'titulo' => 'Contrato Base Personalizado - Empresa',
                    'categoria' => 'comercial',
                    'cuerpo_texto' => "PRIMERO: COMPARECENCIA\n" .
                        "En Santiago de Chile, comparecen {{EMPRESA_RAZON_SOCIAL}}, RUT {{EMPRESA_RUT}}, y don/doña {{NOMBRE}}, cédula de identidad N° {{RUT}}, correo {{EMAIL}}.\n\n" .
                        "SEGUNDO: OBJETO DEL ACUERDO\n" .
                        "Las partes convienen formalizar el presente acuerdo en el marco de sus relaciones corporativas, acordando las condiciones aquí estipuladas.\n\n" .
                        "TERCERO: OBLIGACIONES Y CUMPLIMIENTO\n" .
                        "Las partes se comprometen a ejecutar fielmente lo acordado bajo el principio de buena fe legal.\n\n" .
                        "CUARTO: FIRMA ELECTRÓNICA Y DOMICILIO\n" .
                        "El presente instrumento se suscribe con firma electrónica conforme a la Ley N° 19.799, fijando las partes su domicilio en la ciudad de Santiago."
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
     * Elimina un lote de simulación o lote no firmado para limpiar la vista e historial
     */
    public static function deleteBatch($batchId, $companyId) {
        $pdo = Database::getInstance();
        $stmtB = $pdo->prepare("SELECT * FROM b2b_batches WHERE id = ? AND company_id = ?");
        $stmtB->execute([$batchId, $companyId]);
        $batch = $stmtB->fetch(PDO::FETCH_ASSOC);

        if (!$batch) {
            throw new Exception("Lote no encontrado o no pertenece a la empresa.");
        }

        // Obtener documentos asociados
        $stmtDocs = $pdo->prepare("SELECT document_id FROM b2b_batch_items WHERE batch_id = ? AND document_id IS NOT NULL");
        $stmtDocs->execute([$batchId]);
        $docIds = $stmtDocs->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($docIds)) {
            $inClause = implode(',', array_map('intval', $docIds));
            // Eliminar firmantes y documentos generados en simulación
            $pdo->exec("DELETE FROM document_signers WHERE document_id IN ($inClause)");
            $pdo->exec("DELETE FROM documents WHERE id IN ($inClause)");
        }

        // Eliminar items y el lote
        $pdo->prepare("DELETE FROM b2b_batch_items WHERE batch_id = ?")->execute([$batchId]);
        $pdo->prepare("DELETE FROM b2b_batches WHERE id = ?")->execute([$batchId]);

        return ['success' => true, 'message' => "Lote #{$batchId} eliminado correctamente."];
    }
}
