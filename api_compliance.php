<?php
// API Central de Compliance (Portal Central GH - portal.grupohuerta.mx)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-GH-TOKEN');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once 'conexion.php';
require_once 'permisos_helper.php';
require_once 'config_agencias.php';

if ($pdo) {
    asegurarTablaCompliance($pdo);
}

function limpiarDominioCompliance($raw) {
    $raw = strtolower(trim((string)$raw));
    $raw = preg_replace('#^https?://#i', '', $raw);
    $raw = explode('/', $raw)[0];
    $raw = explode(':', $raw)[0];
    if (strpos($raw, 'www.') === 0) {
        $raw = substr($raw, 4);
    }
    return $raw;
}

function normalizarTextoCompliance($txt) {
    $txt = strtolower(trim((string)$txt));
    $txt = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $txt);
    return preg_replace('/[^a-z0-9]/', '', $txt);
}

function resolverAgenciaCompliance($catalogo, $dominio = '', $agenciaClave = '', $agenciaNombre = '', $tokenAgencia = '') {
    if (!is_array($catalogo) || empty($catalogo)) {
        return null;
    }

    $domLimpio = limpiarDominioCompliance($dominio);
    $claveNorm = normalizarTextoCompliance($agenciaClave);
    $nomNorm   = normalizarTextoCompliance($agenciaNombre);

    // 1. Coincidencia exacta por clave
    if ($agenciaClave !== '' && isset($catalogo[$agenciaClave])) {
        return $catalogo[$agenciaClave];
    }
    if ($claveNorm !== '') {
        foreach ($catalogo as $k => $ag) {
            if (normalizarTextoCompliance($k) === $claveNorm) {
                return $ag;
            }
        }
    }

    // 2. Coincidencia por dominio (subdominio, cpanel o host del endpoint)
    if ($domLimpio !== '' && $domLimpio !== 'localhost' && $domLimpio !== '127.0.0.1') {
        foreach ($catalogo as $k => $ag) {
            $sub = limpiarDominioCompliance($ag['subdominio'] ?? '');
            $cp  = limpiarDominioCompliance($ag['cpanel'] ?? '');
            $ep  = limpiarDominioCompliance($ag['endpoint'] ?? '');
            if (($sub !== '' && ($sub === $domLimpio || strpos($domLimpio, $sub) !== false || strpos($sub, $domLimpio) !== false)) ||
                ($cp  !== '' && ($cp === $domLimpio  || strpos($domLimpio, $cp) !== false  || strpos($cp, $domLimpio) !== false)) ||
                ($ep  !== '' && $ep === $domLimpio)) {
                return $ag;
            }
        }
    }

    // 3. Coincidencia por nombre de agencia
    if ($nomNorm !== '') {
        foreach ($catalogo as $k => $ag) {
            if (normalizarTextoCompliance($ag['nombre'] ?? '') === $nomNorm) {
                return $ag;
            }
        }
    }

    // 4. Coincidencia por token único de agencia (si no es el genérico)
    if ($tokenAgencia !== '' && $tokenAgencia !== 'GH_SISTEMAS_TICKETS_2026!' && $tokenAgencia !== 'GH_COMPLIANCE_SEGURA_2026') {
        foreach ($catalogo as $k => $ag) {
            if (!empty($ag['token']) && hash_equals((string)$ag['token'], (string)$tokenAgencia)) {
                return $ag;
            }
        }
    }

    return null;
}

$action = $_GET['action'] ?? ($_POST['action'] ?? 'listar');
$tokenCompliance = $_GET['token'] ?? ($_SERVER['HTTP_X_GH_TOKEN'] ?? ($_POST['token'] ?? ''));
$esPeticionAgenciaAutorizada = ($tokenCompliance === 'GH_COMPLIANCE_SEGURA_2026');

$dominioReq      = $_GET['dominio'] ?? ($_POST['dominio'] ?? '');
$agenciaClaveReq = $_GET['agencia_clave'] ?? ($_POST['agencia_clave'] ?? '');
$agenciaNomReq   = $_GET['agencia_nombre'] ?? ($_POST['agencia_nombre'] ?? '');
$agenciaTokReq   = $_GET['agencia_token'] ?? ($_POST['agencia_token'] ?? '');

// 1. STREAM SEGURO DE ARCHIVO / IMAGEN / VIDEO
if ($action === 'stream_archivo') {
    if (!isset($_SESSION['usuario_id']) && !$esPeticionAgenciaAutorizada) {
        http_response_code(403);
        die("Acceso no autorizado.");
    }

    $id = intval($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(404);
        die("Documento no encontrado.");
    }

    $agenciaResuelta = null;
    if ($esPeticionAgenciaAutorizada && ($dominioReq !== '' || $agenciaClaveReq !== '' || $agenciaNomReq !== '')) {
        $agenciaResuelta = resolverAgenciaCompliance($CATALOGO_AGENCIAS, $dominioReq, $agenciaClaveReq, $agenciaNomReq, $agenciaTokReq);
    }

    $filePath = null;
    $mimeType = 'application/octet-stream';
    $fileName = 'documento_' . $id;

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT archivo_url, imagen_url, curso_url, archivo_tipo, titulo, agencia_clave FROM compliance_documentos WHERE id = ? AND estatus = 1 LIMIT 1");
            $stmt->execute([$id]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($doc) {
                // Seguridad estricta: si la petición viene identificada por agencia, validar que el archivo pertenezca a esa agencia
                if ($agenciaResuelta !== null && !empty($doc['agencia_clave'])) {
                    if (normalizarTextoCompliance($doc['agencia_clave']) !== normalizarTextoCompliance($agenciaResuelta['id'])) {
                        http_response_code(403);
                        die("Este recurso pertenece a otra agencia.");
                    }
                }

                $campoRuta = !empty($doc['archivo_url']) ? $doc['archivo_url'] : ($doc['imagen_url'] ?? '');
                if (!empty($_GET['campo']) && $_GET['campo'] === 'imagen' && !empty($doc['imagen_url'])) {
                    $campoRuta = $doc['imagen_url'];
                } elseif (!empty($_GET['campo']) && $_GET['campo'] === 'video' && !empty($doc['curso_url'])) {
                    $campoRuta = $doc['curso_url'];
                }

                if (!empty($campoRuta)) {
                    $possiblePath = __DIR__ . '/' . $campoRuta;
                    if (file_exists($possiblePath)) {
                        $filePath = $possiblePath;
                    } else {
                        $altPath = __DIR__ . '/uploads/compliance/' . basename($campoRuta);
                        if (file_exists($altPath)) {
                            $filePath = $altPath;
                        }
                    }
                }
                $ext = strtolower(pathinfo($filePath ?: $campoRuta, PATHINFO_EXTENSION));
                $mimes = [
                    'pdf'  => 'application/pdf',
                    'svg'  => 'image/svg+xml',
                    'png'  => 'image/png',
                    'jpg'  => 'image/jpeg',
                    'jpeg' => 'image/jpeg',
                    'webp' => 'image/webp',
                    'gif'  => 'image/gif',
                    'mp4'  => 'video/mp4',
                    'webm' => 'video/webm',
                    'mov'  => 'video/quicktime',
                    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'doc'  => 'application/msword',
                    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'xls'  => 'application/vnd.ms-excel',
                    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                    'ppt'  => 'application/vnd.ms-powerpoint'
                ];
                $mimeType = $mimes[$ext] ?? 'application/octet-stream';
                $fileName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $doc['titulo']) . '.' . ($ext ?: 'pdf');
            }
        } catch (Throwable $e) {}
    }

    if ($filePath && file_exists($filePath)) {
        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($filePath));
        $extF = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $disposition = in_array($extF, ['pdf', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'mp4', 'webm']) ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="' . $fileName . '"');
        header('Cache-Control: private, max-age=3600');
        readfile($filePath);
        exit();
    }

    http_response_code(404);
    die("Archivo no disponible.");
}

// 2. LISTADO JSON FILTRADO POR AGENCIA CONECTADA
if ($action === 'listar') {
    header('Content-Type: application/json; charset=utf-8');

    if (!$pdo) {
        echo json_encode(['exito' => false, 'error' => 'No hay conexión a la base de datos', 'items' => [], 'formatos' => [], 'manuales' => [], 'avisos' => []]);
        exit();
    }

    try {
        $esConsultaRemota = ($dominioReq !== '' || $agenciaClaveReq !== '' || $agenciaNomReq !== '' || $esPeticionAgenciaAutorizada);
        $agenciaResuelta = null;

        if ($esConsultaRemota) {
            $agenciaResuelta = resolverAgenciaCompliance($CATALOGO_AGENCIAS, $dominioReq, $agenciaClaveReq, $agenciaNomReq, $agenciaTokReq);
            if (!$agenciaResuelta && !isset($_SESSION['usuario_id'])) {
                echo json_encode([
                    'exito' => false,
                    'error' => 'Agencia o dominio no conectado en el catálogo de Portal Central GH (' . htmlspecialchars($dominioReq ?: $agenciaNomReq ?: $agenciaClaveReq) . ').',
                    'items' => [],
                    'arbol' => [
                        'PLD' => ['DOCUMENTOS' => [], 'CURSOS' => []],
                        'ANTICORRUPCION' => ['DOCUMENTOS' => [], 'CURSOS' => []]
                    ],
                    'formatos' => [],
                    'manuales' => [],
                    'avisos' => []
                ], JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        if ($agenciaResuelta) {
            $stmt = $pdo->prepare("SELECT * FROM compliance_documentos WHERE estatus = 1 AND agencia_clave = ? ORDER BY rama ASC, subseccion ASC, codigo ASC, id DESC");
            $stmt->execute([$agenciaResuelta['id']]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($agenciaClaveReq !== '') {
            $stmt = $pdo->prepare("SELECT * FROM compliance_documentos WHERE estatus = 1 AND agencia_clave = ? ORDER BY rama ASC, subseccion ASC, codigo ASC, id DESC");
            $stmt->execute([$agenciaClaveReq]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif (isset($_SESSION['usuario_id'])) {
            $stmt = $pdo->query("SELECT * FROM compliance_documentos WHERE estatus = 1 ORDER BY agencia_clave ASC, rama ASC, subseccion ASC, codigo ASC, id DESC");
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } else {
            // Petición anónima sin agencia identificada: no exponer datos de ninguna agencia
            echo json_encode([
                'exito' => false,
                'error' => 'Se requiere identificar el dominio o clave de la agencia conectada.',
                'items' => [],
                'arbol' => [
                    'PLD' => ['DOCUMENTOS' => [], 'CURSOS' => []],
                    'ANTICORRUPCION' => ['DOCUMENTOS' => [], 'CURSOS' => []]
                ],
                'formatos' => [],
                'manuales' => [],
                'avisos' => []
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $baseUrl = 'https://portal.grupohuerta.mx/';
        $arbol = [
            'PLD' => ['DOCUMENTOS' => [], 'CURSOS' => []],
            'ANTICORRUPCION' => ['DOCUMENTOS' => [], 'CURSOS' => []]
        ];
        $formatos = [];
        $manuales = [];
        $avisos = [];

        foreach ($rows as &$item) {
            $rama = strtoupper(trim($item['rama'] ?? 'PLD'));
            if ($rama !== 'ANTICORRUPCION') $rama = 'PLD';
            $sub = strtoupper(trim($item['subseccion'] ?? 'DOCUMENTOS'));
            if ($sub !== 'CURSOS') $sub = 'DOCUMENTOS';
            $item['rama'] = $rama;
            $item['subseccion'] = $sub;

            if (!empty($item['archivo_url']) && strpos($item['archivo_url'], 'http') !== 0) {
                $item['archivo_url_completo'] = $baseUrl . ltrim($item['archivo_url'], '/');
            }
            if (!empty($item['imagen_url'])) {
                $item['imagen_url_completa'] = (strpos($item['imagen_url'], 'http') !== 0)
                    ? $baseUrl . ltrim($item['imagen_url'], '/')
                    : $item['imagen_url'];
            }

            if ($item['tipo'] === 'aviso') {
                $item['fondo_cls'] = function_exists('obtenerClaseFondoAviso') ? obtenerClaseFondoAviso($item) : '';
                $imgExt = strtolower(pathinfo($item['imagen_url'] ?? '', PATHINFO_EXTENSION));
                $item['es_fisica'] = !empty($item['imagen_url']) && in_array($imgExt, ['jpg', 'jpeg', 'png', 'webp', 'gif']) && (strpos($item['imagen_url'], 'aviso_card_') === false);
                $avisos[] = $item;
            } elseif ($item['tipo'] === 'manual') {
                $manuales[] = $item;
            } elseif ($item['tipo'] === 'formato') {
                $formatos[] = $item;
            }

            $arbol[$rama][$sub][] = $item;
        }
        unset($item);

        // Obtener progreso de cursos para esta agencia si aplica
        $progresoCursos = [];
        if ($agenciaResuelta) {
            $stmtP = $pdo->prepare("SELECT * FROM compliance_cursos_progreso WHERE agencia_clave = ? ORDER BY fecha_completado DESC");
            $stmtP->execute([$agenciaResuelta['id']]);
            $progresoCursos = $stmtP->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'exito' => true,
            'agencia' => $agenciaResuelta ? [
                'clave' => $agenciaResuelta['id'],
                'nombre' => $agenciaResuelta['nombre'],
                'subdominio' => $agenciaResuelta['subdominio'] ?? ''
            ] : null,
            'total_items' => count($rows),
            'total_formatos' => count($formatos),
            'total_manuales' => count($manuales),
            'total_avisos' => count($avisos),
            'items' => $rows,
            'arbol' => $arbol,
            'progreso_cursos' => $progresoCursos,
            'formatos' => $formatos,
            'manuales' => $manuales,
            'avisos' => $avisos,
            'servidor' => 'portal.grupohuerta.mx',
            'timestamp' => date('Y-m-d H:i:s')
        ], JSON_UNESCAPED_UNICODE);
        exit();

    } catch (Throwable $e) {
        echo json_encode(['exito' => false, 'error' => $e->getMessage()]);
        exit();
    }
}

// 3. REGISTRAR COMPLETADO DE CURSO DESDE AGENCIA O CENTRAL
if ($action === 'registrar_curso' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id']) && !$esPeticionAgenciaAutorizada) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'No autorizado']);
        exit();
    }
    if (!$pdo) {
        echo json_encode(['exito' => false, 'error' => 'Sin conexión a BD']);
        exit();
    }

    $cursoId       = intval($_POST['curso_id'] ?? 0);
    $cursoTitulo   = trim($_POST['curso_titulo'] ?? '');
    $usuarioId     = intval($_POST['usuario_id'] ?? ($_SESSION['usuario_id'] ?? 0));
    $usuarioNombre = trim($_POST['usuario_nombre'] ?? ($_SESSION['usuario_nombre'] ?? 'Colaborador'));
    $usuarioLogin  = trim($_POST['usuario_login'] ?? ($_SESSION['usuario_login'] ?? 'usuario'));
    $calificacion  = intval($_POST['calificacion'] ?? 100);
    $tiempoSeg     = max(0, intval($_POST['tiempo_segundos'] ?? 0));
    $respuestas    = $_POST['respuestas_json'] ?? '';
    $ip            = trim($_POST['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    $origen        = trim($_POST['origen'] ?? ($dominioReq ?: 'Portal Agencia'));

    $agenciaResuelta = resolverAgenciaCompliance($CATALOGO_AGENCIAS, $dominioReq, $agenciaClaveReq, $agenciaNomReq, $agenciaTokReq);
    $agClave  = $agenciaResuelta['id'] ?? ($agenciaClaveReq ?: 'desconocida');
    $agNombre = $agenciaResuelta['nombre'] ?? ($agenciaNomReq ?: $agClave);

    if ($cursoId <= 0) {
        echo json_encode(['exito' => false, 'error' => 'ID de curso inválido']);
        exit();
    }

    try {
        if ($cursoTitulo === '') {
            $stC = $pdo->prepare("SELECT titulo FROM compliance_documentos WHERE id = ? LIMIT 1");
            $stC->execute([$cursoId]);
            $cursoTitulo = $stC->fetchColumn() ?: ('Curso #' . $cursoId);
        }

        // Evitar duplicados si ya aprobó con >= 80, o actualizar si vuelve a presentarlo
        $stEx = $pdo->prepare("SELECT id FROM compliance_cursos_progreso WHERE curso_id = ? AND agencia_clave = ? AND usuario_login = ? LIMIT 1");
        $stEx->execute([$cursoId, $agClave, $usuarioLogin]);
        $existeId = $stEx->fetchColumn();

        if ($existeId) {
            $stUp = $pdo->prepare("UPDATE compliance_cursos_progreso SET calificacion = ?, tiempo_segundos = ?, completado = 1, respuestas_json = ?, ip = ?, origen = ?, fecha_completado = CURRENT_TIMESTAMP WHERE id = ?");
            $stUp->execute([$calificacion, $tiempoSeg, $respuestas, $ip, $origen, $existeId]);
        } else {
            $stIn = $pdo->prepare("INSERT INTO compliance_cursos_progreso (curso_id, curso_titulo, agencia_clave, agencia_nombre, usuario_id, usuario_nombre, usuario_login, calificacion, tiempo_segundos, completado, respuestas_json, ip, origen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)");
            $stIn->execute([$cursoId, $cursoTitulo, $agClave, $agNombre, $usuarioId, $usuarioNombre, $usuarioLogin, $calificacion, $tiempoSeg, $respuestas, $ip, $origen]);
        }

        echo json_encode(['exito' => true, 'mensaje' => 'Progreso de curso registrado en Portal Central GH']);
        exit();
    } catch (Throwable $e) {
        echo json_encode(['exito' => false, 'error' => $e->getMessage()]);
        exit();
    }
}

// 4. REGISTRAR LECTURA DE DOCUMENTO
if ($action === 'registrar_lectura' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id']) && !$esPeticionAgenciaAutorizada) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'No autorizado']);
        exit();
    }
    if (!$pdo) {
        echo json_encode(['exito' => false, 'error' => 'Sin conexión']);
        exit();
    }

    $docId       = intval($_POST['documento_id'] ?? 0);
    $docTit      = trim($_POST['documento_titulo'] ?? '');
    $usrId       = intval($_POST['usuario_id'] ?? ($_SESSION['usuario_id'] ?? 0));
    $usrNom      = trim($_POST['usuario_nombre'] ?? ($_SESSION['usuario_nombre'] ?? 'Colaborador'));
    $usrLog      = trim($_POST['usuario_login'] ?? ($_SESSION['usuario_login'] ?? 'usuario'));
    $agenciaRes  = resolverAgenciaCompliance($CATALOGO_AGENCIAS, $dominioReq, $agenciaClaveReq, $agenciaNomReq, $agenciaTokReq);
    $agClave     = $agenciaRes['id'] ?? ($agenciaClaveReq ?: '');
    $agencia     = $agenciaRes['nombre'] ?? trim($_POST['agencia'] ?? ($agenciaNomReq ?: 'Agencia'));
    $tiempoSeg   = max(0, intval($_POST['tiempo_segundos'] ?? 0));
    $vioCompleto = intval($_POST['vio_completo'] ?? 0) ? 1 : 0;
    $porcVisto   = max(0, min(100, intval($_POST['porcentaje_visto'] ?? ($vioCompleto ? 100 : 0))));
    $lecturaId   = intval($_POST['lectura_id'] ?? 0);
    $ip          = trim($_POST['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    $origen      = trim($_POST['origen'] ?? ($dominioReq ?: 'Portal Agencia'));

    try {
        if ($docTit === '' && $docId > 0) {
            $stT = $pdo->prepare("SELECT titulo FROM compliance_documentos WHERE id = ? LIMIT 1");
            $stT->execute([$docId]);
            $docTit = $stT->fetchColumn() ?: ('Documento #' . $docId);
        }
        if ($lecturaId > 0) {
            $stUp = $pdo->prepare("UPDATE compliance_lecturas SET tiempo_segundos = ?, vio_completo = CASE WHEN vio_completo = 1 THEN 1 ELSE ? END, porcentaje_visto = CASE WHEN ? > porcentaje_visto THEN ? ELSE porcentaje_visto END, fecha_lectura = CURRENT_TIMESTAMP WHERE id = ?");
            $stUp->execute([$tiempoSeg, $vioCompleto, $porcVisto, $porcVisto, $lecturaId]);
            echo json_encode(['exito' => true, 'lectura_id' => $lecturaId]);
        } else {
            $st = $pdo->prepare("INSERT INTO compliance_lecturas (documento_id, documento_titulo, usuario_id, usuario_nombre, usuario_login, agencia_clave, agencia, tiempo_segundos, vio_completo, porcentaje_visto, ip, origen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $st->execute([$docId, $docTit, $usrId, $usrNom, $usrLog, $agClave, $agencia, $tiempoSeg, $vioCompleto, $porcVisto, $ip, $origen]);
            echo json_encode(['exito' => true, 'lectura_id' => (int)$pdo->lastInsertId()]);
        }
        exit();
    } catch (Throwable $e) {
        echo json_encode(['exito' => false, 'error' => $e->getMessage()]);
        exit();
    }
}

// 5. ENVIAR COMENTARIO O NOTIFICACIÓN DESDE AGENCIA
if ($action === 'enviar_comentario' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id']) && !$esPeticionAgenciaAutorizada) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'No autorizado']);
        exit();
    }
    if (!$pdo) {
        echo json_encode(['exito' => false, 'error' => 'Sin conexión']);
        exit();
    }

    $msg = trim($_POST['mensaje'] ?? '');
    if ($msg === '') {
        echo json_encode(['exito' => false, 'error' => 'El mensaje no puede estar vacío']);
        exit();
    }

    $agenciaResuelta = resolverAgenciaCompliance($CATALOGO_AGENCIAS, $dominioReq, $agenciaClaveReq, $agenciaNomReq, $agenciaTokReq);
    $agClave  = $agenciaResuelta['id'] ?? ($agenciaClaveReq ?: 'general');
    $agNombre = $agenciaResuelta['nombre'] ?? ($agenciaNomReq ?: $agClave);
    $usrNom   = trim($_POST['usuario_nombre'] ?? ($_SESSION['usuario_nombre'] ?? 'Colaborador'));
    $usrLog   = trim($_POST['usuario_login'] ?? ($_SESSION['usuario_login'] ?? 'usuario'));

    try {
        $st = $pdo->prepare("INSERT INTO compliance_comentarios (agencia_clave, agencia_nombre, usuario_nombre, usuario_login, mensaje, estado) VALUES (?, ?, ?, ?, ?, 'Pendiente')");
        $st->execute([$agClave, $agNombre, $usrNom, $usrLog, $msg]);
        echo json_encode(['exito' => true, 'mensaje' => 'Comentario enviado a Compliance Central']);
        exit();
    } catch (Throwable $e) {
        echo json_encode(['exito' => false, 'error' => $e->getMessage()]);
        exit();
    }
}

echo json_encode(['exito' => false, 'error' => 'Acción no válida']);
