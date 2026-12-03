<?php
// API de Compliance y Proxy con Portal Central GH (Portal Agencia - Rama main)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

require_once 'conexion.php';
require_once 'permisos_helper.php';

if ($pdo) {
    asegurarTablaCompliance($pdo);
}

function obtenerIdentidadAgenciaLocal($pdo) {
    $dominio = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    $clave = '';
    $nombre = $_SESSION['agencia'] ?? '';
    $token = '';

    if ($pdo) {
        try {
            $stmt = $pdo->query("SELECT clave, nombre, subdominio, cpanel, token, local_api_token FROM agencias ORDER BY id ASC LIMIT 1");
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if ($row) {
                if (!empty($row['nombre'])) $nombre = trim($row['nombre']);
                if (!empty($row['clave'])) $clave = trim($row['clave']);
                if (!empty($row['subdominio'])) $dominio = trim($row['subdominio']);
                elseif (!empty($row['cpanel']) && empty($dominio)) $dominio = trim($row['cpanel']);
                if (!empty($row['token'])) $token = trim($row['token']);
                elseif (!empty($row['local_api_token'])) $token = trim($row['local_api_token']);
            }
        } catch (Throwable $e) {}
    }

    if ($clave === '' && $nombre !== '') {
        $clave = preg_replace('/[^a-z0-9]/', '', strtolower($nombre));
    }

    return [
        'dominio' => $dominio,
        'agencia_clave' => $clave,
        'agencia_nombre' => $nombre,
        'agencia_token' => $token
    ];
}

function llamarCentralCompliance($url, $postData = null) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'PortalAgenciaCompliance/2.0'
        ];
        if ($postData !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postData);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $resp !== false) {
            return $resp;
        }
    }
    $httpOpts = ['timeout' => 12, 'header' => "User-Agent: PortalAgenciaCompliance/2.0\r\n"];
    if ($postData !== null) {
        $httpOpts['method'] = 'POST';
        $httpOpts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $httpOpts['content'] = http_build_query($postData);
    }
    $ctx = stream_context_create([
        'http' => $httpOpts,
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]
    ]);
    return @file_get_contents($url, false, $ctx);
}

$action = $_GET['action'] ?? ($_POST['action'] ?? 'listar');
$identidad = obtenerIdentidadAgenciaLocal($pdo);

// 1. STREAM SEGURO DE ARCHIVO O VIDEO (SOLO DE SU PROPIA AGENCIA)
if ($action === 'stream_archivo') {
    if (!isset($_SESSION['usuario_id'])) {
        http_response_code(403);
        die("Acceso no autorizado.");
    }

    $id = intval($_GET['id'] ?? 0);
    $campo = $_GET['campo'] ?? 'archivo';
    if ($id <= 0) {
        http_response_code(404);
        die("Documento no encontrado.");
    }

    $qs = http_build_query([
        'action' => 'stream_archivo',
        'id' => $id,
        'campo' => $campo,
        'token' => 'GH_COMPLIANCE_SEGURA_2026',
        'dominio' => $identidad['dominio'],
        'agencia_clave' => $identidad['agencia_clave'],
        'agencia_nombre' => $identidad['agencia_nombre'],
        'agencia_token' => $identidad['agencia_token']
    ]);
    $urlCentral = 'https://portal.grupohuerta.mx/api_compliance.php?' . $qs;
    $fileBytes = llamarCentralCompliance($urlCentral);

    if ($fileBytes !== false && strlen($fileBytes) > 10) {
        $ext = strtolower($_GET['ext'] ?? (($campo === 'imagen') ? 'svg' : 'pdf'));
        $mimes = [
            'pdf' => 'application/pdf',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'
        ];
        header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . strlen($fileBytes));
        $disposition = in_array($ext, ['pdf', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'mp4', 'webm']) ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="compliance_' . $id . '.' . $ext . '"');
        header('Cache-Control: private, max-age=3600');
        echo $fileBytes;
        exit();
    }

    http_response_code(404);
    die("Archivo no disponible para esta agencia en Portal Central GH.");
}

// 2. LISTADO JSON FILTRADO PARA ESTA AGENCIA
if ($action === 'listar') {
    header('Content-Type: application/json; charset=utf-8');
    $qs = http_build_query([
        'action' => 'listar',
        'token' => 'GH_COMPLIANCE_SEGURA_2026',
        'dominio' => $identidad['dominio'],
        'agencia_clave' => $identidad['agencia_clave'],
        'agencia_nombre' => $identidad['agencia_nombre'],
        'agencia_token' => $identidad['agencia_token']
    ]);
    $resp = llamarCentralCompliance('https://portal.grupohuerta.mx/api_compliance.php?' . $qs);
    if ($resp) {
        echo $resp;
        exit();
    }
    echo json_encode(['exito' => false, 'error' => 'No se pudo conectar con Portal Central GH (portal.grupohuerta.mx)']);
    exit();
}

// 3. REGISTRAR COMPLETADO DE CURSO (LOCAL + CENTRAL GH)
if ($action === 'registrar_curso' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id'])) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'Sesión no válida']);
        exit();
    }

    $cursoId = intval($_POST['curso_id'] ?? 0);
    $cursoTitulo = trim($_POST['curso_titulo'] ?? '');
    $calificacion = intval($_POST['calificacion'] ?? 100);
    $tiempoSeg = max(0, intval($_POST['tiempo_segundos'] ?? 0));
    $respuestas = $_POST['respuestas_json'] ?? '';
    $usrId = intval($_SESSION['usuario_id']);
    $usrNom = $_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? 'Colaborador');
    $usrLog = $_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? 'usuario');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    if ($pdo && $cursoId > 0) {
        try {
            $st = $pdo->prepare("INSERT INTO compliance_cursos_progreso (curso_id, curso_titulo, agencia_clave, agencia_nombre, usuario_id, usuario_nombre, usuario_login, calificacion, tiempo_segundos, completado, respuestas_json, ip, origen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)");
            $st->execute([$cursoId, $cursoTitulo, $identidad['agencia_clave'], $identidad['agencia_nombre'], $usrId, $usrNom, $usrLog, $calificacion, $tiempoSeg, $respuestas, $ip, $identidad['dominio']]);
        } catch (Throwable $e) {}
    }

    $respCentral = llamarCentralCompliance('https://portal.grupohuerta.mx/api_compliance.php?action=registrar_curso', [
        'token' => 'GH_COMPLIANCE_SEGURA_2026',
        'dominio' => $identidad['dominio'],
        'agencia_clave' => $identidad['agencia_clave'],
        'agencia_nombre' => $identidad['agencia_nombre'],
        'agencia_token' => $identidad['agencia_token'],
        'curso_id' => $cursoId,
        'curso_titulo' => $cursoTitulo,
        'usuario_id' => $usrId,
        'usuario_nombre' => $usrNom,
        'usuario_login' => $usrLog,
        'calificacion' => $calificacion,
        'tiempo_segundos' => $tiempoSeg,
        'respuestas_json' => $respuestas,
        'ip' => $ip,
        'origen' => $identidad['dominio']
    ]);

    echo $respCentral ?: json_encode(['exito' => true, 'mensaje' => 'Curso guardado localmente']);
    exit();
}

// 3b. REGISTRAR LECTURA Y TIEMPO DE DOCUMENTO (LOCAL + CENTRAL GH)
if ($action === 'registrar_lectura' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id'])) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'Sesión no válida']);
        exit();
    }

    $docId       = intval($_POST['documento_id'] ?? 0);
    $docTit      = trim($_POST['documento_titulo'] ?? '');
    $tiempoSeg   = max(0, intval($_POST['tiempo_segundos'] ?? 0));
    $vioCompleto = intval($_POST['vio_completo'] ?? 0) ? 1 : 0;
    $porcVisto   = max(0, min(100, intval($_POST['porcentaje_visto'] ?? ($vioCompleto ? 100 : 0))));
    $lecturaId   = intval($_POST['lectura_id'] ?? 0);
    $usrId       = intval($_SESSION['usuario_id']);
    $usrNom      = $_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? 'Colaborador');
    $usrLog      = $_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? 'usuario');
    $ip          = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    if ($pdo && $docId > 0) {
        try {
            $st = $pdo->prepare("INSERT INTO compliance_lecturas (documento_id, documento_titulo, usuario_id, usuario_nombre, usuario_login, agencia_clave, agencia, tiempo_segundos, vio_completo, porcentaje_visto, ip, origen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $st->execute([$docId, $docTit, $usrId, $usrNom, $usrLog, $identidad['agencia_clave'], $identidad['agencia_nombre'], $tiempoSeg, $vioCompleto, $porcVisto, $ip, $identidad['dominio']]);
        } catch (Throwable $e) {}
    }

    $respCentral = llamarCentralCompliance('https://portal.grupohuerta.mx/api_compliance.php?action=registrar_lectura', [
        'token' => 'GH_COMPLIANCE_SEGURA_2026',
        'dominio' => $identidad['dominio'],
        'agencia_clave' => $identidad['agencia_clave'],
        'agencia_nombre' => $identidad['agencia_nombre'],
        'agencia_token' => $identidad['agencia_token'],
        'documento_id' => $docId,
        'documento_titulo' => $docTit,
        'usuario_id' => $usrId,
        'usuario_nombre' => $usrNom,
        'usuario_login' => $usrLog,
        'agencia' => $identidad['agencia_nombre'],
        'tiempo_segundos' => $tiempoSeg,
        'vio_completo' => $vioCompleto,
        'porcentaje_visto' => $porcVisto,
        'lectura_id' => $lecturaId,
        'ip' => $ip,
        'origen' => $identidad['dominio']
    ]);

    echo $respCentral ?: json_encode(['exito' => true]);
    exit();
}

// 4. ENVIAR COMENTARIO O NOTIFICACIÓN A COMPLIANCE CENTRAL GH
if ($action === 'enviar_comentario' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['usuario_id'])) {
        http_response_code(403);
        echo json_encode(['exito' => false, 'error' => 'Sesión no válida']);
        exit();
    }
    $msg = trim($_POST['mensaje'] ?? '');
    if ($msg === '') {
        echo json_encode(['exito' => false, 'error' => 'Escribe un comentario antes de enviar.']);
        exit();
    }
    $usrNom = $_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? 'Colaborador');
    $usrLog = $_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? 'usuario');

    if ($pdo) {
        try {
            $st = $pdo->prepare("INSERT INTO compliance_comentarios (agencia_clave, agencia_nombre, usuario_nombre, usuario_login, mensaje, estado) VALUES (?, ?, ?, ?, ?, 'Pendiente')");
            $st->execute([$identidad['agencia_clave'], $identidad['agencia_nombre'], $usrNom, $usrLog, $msg]);
        } catch (Throwable $e) {}
    }

    $respCentral = llamarCentralCompliance('https://portal.grupohuerta.mx/api_compliance.php?action=enviar_comentario', [
        'token' => 'GH_COMPLIANCE_SEGURA_2026',
        'dominio' => $identidad['dominio'],
        'agencia_clave' => $identidad['agencia_clave'],
        'agencia_nombre' => $identidad['agencia_nombre'],
        'agencia_token' => $identidad['agencia_token'],
        'usuario_nombre' => $usrNom,
        'usuario_login' => $usrLog,
        'mensaje' => $msg
    ]);

    echo $respCentral ?: json_encode(['exito' => true, 'mensaje' => 'Comentario registrado localmente']);
    exit();
}

echo json_encode(['exito' => false, 'error' => 'Acción no válida']);
