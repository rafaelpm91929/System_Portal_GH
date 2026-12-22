<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Protección de Sesión
if (!isset($_SESSION['usuario_id'])) {
    header("Location: login.php");
    exit();
}

require_once 'conexion.php';
require_once 'permisos_helper.php';

if ($pdo) {
    asegurarTablasPermisos($pdo);
    asegurarTablaCompliance($pdo);
}

requerirPermiso('compliance', 'puede_ver');

$usuarioId = $_SESSION['usuario_id'];
$nombreUsuario = $_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? 'Colaborador');
$loginUsuario = $_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? 'usuario');

// Identidad de esta agencia (para consultar exclusivamente lo de su propia agencia)
$dominioLocal = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
$agenciaClave = '';
$agenciaNombre = $_SESSION['agencia'] ?? 'Agencia Grupo Huerta';
$agenciaToken = '';

if ($pdo) {
    try {
        $stmtAg = $pdo->query("SELECT clave, nombre, subdominio, cpanel, token, local_api_token FROM agencias ORDER BY id ASC LIMIT 1");
        $agRow = $stmtAg ? $stmtAg->fetch(PDO::FETCH_ASSOC) : null;
        if ($agRow) {
            if (!empty($agRow['nombre'])) $agenciaNombre = trim($agRow['nombre']);
            if (!empty($agRow['clave'])) $agenciaClave = trim($agRow['clave']);
            if (!empty($agRow['subdominio'])) $dominioLocal = trim($agRow['subdominio']);
            elseif (!empty($agRow['cpanel']) && empty($dominioLocal)) $dominioLocal = trim($agRow['cpanel']);
            if (!empty($agRow['token'])) $agenciaToken = trim($agRow['token']);
            elseif (!empty($agRow['local_api_token'])) $agenciaToken = trim($agRow['local_api_token']);
        }
    } catch (Throwable $e) {}
}
if ($agenciaClave === '' && $agenciaNombre !== '') {
    $agenciaClave = preg_replace('/[^a-z0-9]/', '', strtolower($agenciaNombre));
}

$ramaParam = strtoupper(trim($_GET['rama'] ?? ''));
$subParam  = strtoupper(trim($_GET['sub'] ?? ''));

if ($subParam !== '' && in_array($subParam, ['DOCUMENTOS', 'CURSOS'])) {
    $vistaAgencia = '_contenido';
} elseif ($ramaParam !== '' && in_array($ramaParam, ['PLD', 'ANTICORRUPCION'])) {
    $vistaAgencia = '_rama';
} else {
    $vistaAgencia = '_inicio';
}

$ramaActiva = in_array($ramaParam, ['PLD', 'ANTICORRUPCION']) ? $ramaParam : 'PLD';
$subActiva  = in_array($subParam, ['DOCUMENTOS', 'CURSOS']) ? $subParam : 'DOCUMENTOS';

// =============================================================================
// 2. CONSULTAR PORTAL CENTRAL GH (SOLO DATOS DE ESTA AGENCIA)
// =============================================================================
$arbol = [
    'PLD' => ['DOCUMENTOS' => [], 'CURSOS' => []],
    'ANTICORRUPCION' => ['DOCUMENTOS' => [], 'CURSOS' => []]
];
$progresoUsuario = [];
$errorConexion = '';

$qs = http_build_query([
    'action' => 'listar',
    'token' => 'GH_COMPLIANCE_SEGURA_2026',
    'dominio' => $dominioLocal,
    'agencia_clave' => $agenciaClave,
    'agencia_nombre' => $agenciaNombre,
    'agencia_token' => $agenciaToken
]);
$urlCentral = 'https://portal.grupohuerta.mx/api_compliance.php?' . $qs;

$rawComp = false;
if (function_exists('curl_init')) {
    $ch = curl_init($urlCentral);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT      => 'PortalAgenciaCompliance/2.0'
    ]);
    $rawComp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200) $rawComp = false;
}
if ($rawComp === false) {
    $ctx = stream_context_create([
        'http' => ['timeout' => 6, 'header' => "User-Agent: PortalAgenciaCompliance/2.0\r\n"],
        'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false]
    ]);
    $rawComp = @file_get_contents($urlCentral, false, $ctx);
}

if ($rawComp) {
    $dataJson = json_decode($rawComp, true);
    if (!empty($dataJson['exito'])) {
        if (!empty($dataJson['agencia']['nombre'])) {
            $agenciaNombre = $dataJson['agencia']['nombre'];
        }
        if (!empty($dataJson['arbol'])) {
            $arbol = $dataJson['arbol'];
        }
        if (!empty($dataJson['progreso_cursos'])) {
            foreach ($dataJson['progreso_cursos'] as $pr) {
                if (($pr['usuario_login'] ?? '') === $loginUsuario) {
                    $progresoUsuario[intval($pr['curso_id'])] = $pr;
                }
            }
        }
    } else {
        $errorConexion = $dataJson['error'] ?? 'Esta agencia aún no está conectada en Portal Central GH.';
    }
} else {
    $errorConexion = 'No se pudo establecer conexión con Portal Central GH (portal.grupohuerta.mx).';
}

// También combinar progreso local por si se acaba de completar
if ($pdo) {
    try {
        $stLoc = $pdo->prepare("SELECT * FROM compliance_cursos_progreso WHERE usuario_login = ? ORDER BY fecha_completado DESC");
        $stLoc->execute([$loginUsuario]);
        foreach ($stLoc->fetchAll(PDO::FETCH_ASSOC) as $prL) {
            $cid = intval($prL['curso_id']);
            if (!isset($progresoUsuario[$cid])) {
                $progresoUsuario[$cid] = $prL;
            }
        }
    } catch (Throwable $e) {}
}

$itemsVista = $arbol[$ramaActiva][$subActiva] ?? [];

// Construir listado de notificaciones recientes de la agencia (documentos, políticas, formatos, cursos)
$notificacionesAgencia = [];
$todosAgItems = $dataJson['items'] ?? array_merge(
    $arbol['PLD']['DOCUMENTOS'] ?? [],
    $arbol['PLD']['CURSOS'] ?? [],
    $arbol['ANTICORRUPCION']['DOCUMENTOS'] ?? [],
    $arbol['ANTICORRUPCION']['CURSOS'] ?? []
);
usort($todosAgItems, function($a, $b) {
    return intval($b['id'] ?? 0) <=> intval($a['id'] ?? 0);
});
foreach (array_slice($todosAgItems, 0, 20) as $agIt) {
    $t = strtolower(trim($agIt['tipo'] ?? 'documento'));
    $pref = 'Se subió un documento: ';
    if ($t === 'curso') $pref = 'Se subió un curso: ';
    elseif ($t === 'politica') $pref = 'Se subió una política: ';
    elseif ($t === 'formato') $pref = 'Se subió un formato: ';
    elseif ($t === 'manual') $pref = 'Se subió un manual: ';
    elseif ($t === 'aviso') $pref = 'Se publicó un aviso: ';

    $notificacionesAgencia[] = [
        'id' => intval($agIt['id'] ?? 0),
        'tipo' => strtoupper($t),
        'mensaje' => $pref . ($agIt['titulo'] ?? ''),
        'rama' => strtoupper($agIt['rama'] ?? 'PLD'),
        'subseccion' => strtoupper($agIt['subseccion'] ?? 'DOCUMENTOS'),
        'fecha' => $agIt['fecha_publicacion'] ?? substr((string)($agIt['creado_en'] ?? ''), 0, 10)
    ];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Compliance | <?php echo htmlspecialchars($agenciaNombre); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
    <style>
        @media print {
            html, body { display: none !important; visibility: hidden !important; }
        }
        .shield-viewer-wrap {
            position: relative;
            user-select: none;
            -webkit-user-select: none;
        }
        .shield-blackout {
            position: absolute;
            inset: 0;
            background: #000000;
            color: #ffffff;
            z-index: 60;
            display: none;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 24px;
            border-radius: 8px;
        }
        .pdf-canvas-page {
            display: block;
            margin: 0 auto 14px auto;
            max-width: 100%;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.12);
            border-radius: 6px;
        }
        .shield-watermark {
            position: sticky;
            top: 40%;
            pointer-events: none;
            text-align: center;
            opacity: 0.14;
            font-size: 1.15rem;
            font-weight: 800;
            color: #1e3a8a;
            transform: rotate(-18deg);
            z-index: 10;
            height: 0;
            overflow: visible;
        }
        :root {
            --bg-page: #f4f7fb;
            --bg-panel: #ffffff;
            --bg-card: #ffffff;
            --blue-primary: #1d4ed8;
            --blue-accent: #2563eb;
            --blue-soft: #eff6ff;
            --border-blue: #bfdbfe;
            --border-light: #e2e8f0;
        }
        body {
            background: var(--bg-page);
            color: #0f172a;
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            margin: 0;
        }
        .topbar-ag {
            background: linear-gradient(90deg, #1e3a8a 0%, #1d4ed8 100%);
            border-bottom: 1px solid #1e40af;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 4px 14px rgba(30, 58, 138, 0.16);
        }
        .layout-compliance {
            display: grid;
            grid-template-columns: 310px 1fr;
            min-height: calc(100vh - 61px);
        }
        @media (max-width: 992px) {
            .layout-compliance { grid-template-columns: 1fr; }
        }
        .sidebar-tree {
            background: var(--bg-panel);
            border-right: 1px solid var(--border-light);
            padding: 20px 16px;
        }
        .tree-root-title {
            font-size: 0.85rem;
            font-weight: 800;
            letter-spacing: 1.4px;
            color: var(--blue-primary);
            text-transform: uppercase;
            margin-bottom: 14px;
        }
        .tree-agency-box {
            border: 1px solid var(--border-blue);
            border-radius: 12px;
            background: #f8fafc;
            overflow: hidden;
        }
        .tree-agency-header {
            padding: 10px 12px;
            background: var(--blue-primary);
            border-bottom: 1px solid var(--blue-primary);
            font-weight: 700;
            font-size: 0.84rem;
            color: #ffffff;
        }
        .tree-branch-group {
            padding: 8px 10px 10px 16px;
            border-left: 2px solid #cbd5e1;
            margin: 8px 0 8px 14px;
        }
        .tree-branch-title {
            font-size: 0.78rem;
            font-weight: 800;
            color: var(--blue-primary);
            margin-bottom: 6px;
        }
        .tree-leaf-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 7px 10px;
            margin: 3px 0 3px 10px;
            border-radius: 8px;
            color: #334155;
            text-decoration: none;
            font-size: 0.8rem;
            font-weight: 600;
            transition: all 0.15s;
        }
        .tree-leaf-link:hover { background: #e2e8f0; color: #0f172a; }
        .tree-leaf-link.active {
            background: var(--blue-soft);
            color: var(--blue-primary);
            border: 1px solid var(--border-blue);
        }
        .main-content { padding: 26px 30px; }
        .hero-box {
            background: #ffffff;
            border: 1px solid var(--border-blue);
            border-left: 5px solid var(--blue-primary);
            border-radius: 16px;
            padding: 20px 24px;
            margin-bottom: 24px;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);
        }
        .item-card {
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: 14px;
            padding: 18px;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
            transition: transform 0.18s, border-color 0.18s, box-shadow 0.18s;
        }
        .item-card:hover {
            transform: translateY(-2px);
            border-color: var(--blue-accent);
            box-shadow: 0 10px 24px rgba(37, 99, 235, 0.1);
        }
        .btn-blue {
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #ffffff;
            font-weight: 700;
            border: none;
        }
        .btn-blue:hover {
            background: linear-gradient(135deg, #1d4ed8, #1e40af);
            color: #ffffff;
        }
        .modal-content { background: #ffffff; color: #0f172a; border: 1px solid var(--border-blue); }
    </style>
</head>
<body oncontextmenu="return false;" ondragstart="return false;">

<header class="topbar-ag">
    <div class="d-flex align-items-center gap-2 fw-bold text-white">
        <i class="bi bi-shield-check fs-4"></i>
        <span>COMPLIANCE · <?php echo htmlspecialchars(mb_strtoupper($agenciaNombre)); ?></span>
        <span class="badge bg-white text-primary ms-2" style="font-size:0.7rem;">Solo Consulta y Cursos</span>
    </div>
    <div class="d-flex align-items-center gap-2">
        <a href="compliance.php" class="btn btn-sm <?php echo $vistaAgencia !== '_contenido' ? 'btn-light text-primary fw-bold' : 'btn-outline-light'; ?> rounded-pill px-3">
            <i class="bi bi-grid-fill me-1"></i> Inicio
        </a>
        <button type="button" class="btn btn-sm btn-light text-primary fw-bold rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#modalEnviarComentario">
            <i class="bi bi-chat-dots me-1"></i> Enviar Comentario
        </button>
        <span class="small text-white text-opacity-75 d-none d-md-inline">
            <i class="bi bi-person-circle me-1"></i><?php echo htmlspecialchars($nombreUsuario); ?>
        </span>
        <a href="menu.php" class="btn btn-sm btn-outline-light rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i> Menú
        </a>
    </div>
</header>

<div class="layout-compliance">
    <!-- ÁRBOL DE LA AGENCIA ACTUAL -->
    <aside class="sidebar-tree">
        <div class="tree-root-title">
            <i class="bi bi-diagram-3-fill"></i> COMPLIANCE
        </div>

        <div class="tree-agency-box">
            <div class="tree-agency-header">
                <i class="bi bi-folder-fill me-1"></i>
                AGENCIA: <?php echo htmlspecialchars(mb_strtoupper($agenciaNombre)); ?>
            </div>

            <div class="tree-branch-group">
                <div class="tree-branch-title"><i class="bi bi-arrow-return-right"></i> PLD</div>
                <a href="?rama=PLD&sub=DOCUMENTOS" class="tree-leaf-link <?php echo ($ramaActiva === 'PLD' && $subActiva === 'DOCUMENTOS') ? 'active' : ''; ?>">
                    <span><i class="bi bi-file-earmark-text me-1"></i> DOCUMENTOS</span>
                    <span class="badge bg-secondary"><?php echo count($arbol['PLD']['DOCUMENTOS'] ?? []); ?></span>
                </a>
                <a href="?rama=PLD&sub=CURSOS" class="tree-leaf-link <?php echo ($ramaActiva === 'PLD' && $subActiva === 'CURSOS') ? 'active' : ''; ?>">
                    <span><i class="bi bi-mortarboard me-1"></i> CURSOS</span>
                    <span class="badge bg-secondary"><?php echo count($arbol['PLD']['CURSOS'] ?? []); ?></span>
                </a>
            </div>

            <div class="tree-branch-group">
                <div class="tree-branch-title"><i class="bi bi-arrow-return-right"></i> ANTICORRUPCIÓN</div>
                <a href="?rama=ANTICORRUPCION&sub=DOCUMENTOS" class="tree-leaf-link <?php echo ($ramaActiva === 'ANTICORRUPCION' && $subActiva === 'DOCUMENTOS') ? 'active' : ''; ?>">
                    <span><i class="bi bi-file-earmark-text me-1"></i> DOCUMENTOS</span>
                    <span class="badge bg-secondary"><?php echo count($arbol['ANTICORRUPCION']['DOCUMENTOS'] ?? []); ?></span>
                </a>
                <a href="?rama=ANTICORRUPCION&sub=CURSOS" class="tree-leaf-link <?php echo ($ramaActiva === 'ANTICORRUPCION' && $subActiva === 'CURSOS') ? 'active' : ''; ?>">
                    <span><i class="bi bi-mortarboard me-1"></i> CURSOS</span>
                    <span class="badge bg-secondary"><?php echo count($arbol['ANTICORRUPCION']['CURSOS'] ?? []); ?></span>
                </a>
            </div>
        </div>

        <!-- NOTIFICACIONES / NOVEDADES DE LA AGENCIA -->
        <div class="mt-3 p-3 rounded-3 border border-primary border-opacity-25 bg-white shadow-sm" id="panelNotifAgencia">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="fw-bold text-primary small"><i class="bi bi-bell-fill me-1"></i>Novedades</span>
                <span class="badge bg-primary rounded-pill" id="notifPendientesBadge" style="font-size:0.68rem;">0</span>
            </div>
            <div id="notifMensajeBox" class="p-2 rounded bg-primary bg-opacity-10 border border-primary border-opacity-25 small text-dark mb-2" style="min-height: 68px;">
                Sin novedades nuevas.
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-circle" style="width:28px; height:28px; padding:0;" onclick="cambiarNotif(-1)" title="Anterior">
                    <i class="bi bi-chevron-left"></i>
                </button>
                <span class="small text-secondary fw-semibold" id="notifContadorTxt">0 / 0</span>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-circle" style="width:28px; height:28px; padding:0;" onclick="cambiarNotif(1)" title="Siguiente">
                    <i class="bi bi-chevron-right"></i>
                </button>
            </div>
            <button type="button" class="btn btn-sm btn-blue w-100 rounded-pill" id="btnMarcarNotifLeida" onclick="marcarNotifLeida()">
                <i class="bi bi-check2-circle me-1"></i> Marcar como leído
            </button>
        </div>
    </aside>

    <!-- CONTENIDO -->
    <main class="main-content">
        <?php if ($errorConexion): ?>
            <div class="alert alert-warning">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo htmlspecialchars($errorConexion); ?>
            </div>
        <?php endif; ?>

        <?php if ($vistaAgencia === '_inicio'):
            $totPldAg = count($arbol['PLD']['DOCUMENTOS'] ?? []) + count($arbol['PLD']['CURSOS'] ?? []);
            $totAntAg = count($arbol['ANTICORRUPCION']['DOCUMENTOS'] ?? []) + count($arbol['ANTICORRUPCION']['CURSOS'] ?? []);
        ?>
            <!-- NIVEL 1 AGENCIA: BOTONES GRANDES PLD Y ANTICORRUPCIÓN -->
            <div class="hero-box">
                <div class="text-uppercase small text-primary fw-bold mb-1">
                    COMPLIANCE <i class="bi bi-chevron-right mx-1"></i> AGENCIA: <?php echo htmlspecialchars($agenciaNombre); ?>
                </div>
                <h3 class="fw-bold text-dark mb-1">Selecciona un Área de Compliance</h3>
                <p class="small text-secondary mb-0">Elige entre <strong>PLD</strong> o <strong>Anticorrupción</strong> para consultar los documentos y realizar los cursos asignados a tu agencia.</p>
            </div>

            <div class="row g-4">
                <div class="col-md-6">
                    <a href="?rama=PLD" class="text-decoration-none d-block h-100">
                        <div class="bg-white border border-primary border-opacity-25 rounded-4 p-5 shadow-sm h-100 text-center item-card" style="border-top: 6px solid #1d4ed8 !important;">
                            <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-primary bg-opacity-10 text-primary" style="width:92px; height:92px;">
                                <i class="bi bi-bank2" style="font-size:2.8rem;"></i>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">PLD</h2>
                            <p class="text-secondary mb-3">Prevención de Lavado de Dinero · Cursos y Documentos de tu agencia</p>
                            <div class="mb-3">
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                                    <?php echo $totPldAg; ?> elemento(s) disponible(s)
                                </span>
                            </div>
                            <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                                Entrar a PLD <i class="bi bi-arrow-right ms-1"></i>
                            </span>
                        </div>
                    </a>
                </div>

                <div class="col-md-6">
                    <a href="?rama=ANTICORRUPCION" class="text-decoration-none d-block h-100">
                        <div class="bg-white border border-primary border-opacity-25 rounded-4 p-5 shadow-sm h-100 text-center item-card" style="border-top: 6px solid #0284c7 !important;">
                            <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-info bg-opacity-10 text-primary" style="width:92px; height:92px;">
                                <i class="bi bi-shield-fill-check" style="font-size:2.8rem;"></i>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">ANTICORRUPCIÓN</h2>
                            <p class="text-secondary mb-3">Integridad y Anticorrupción · Cursos y Documentos de tu agencia</p>
                            <div class="mb-3">
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                                    <?php echo $totAntAg; ?> elemento(s) disponible(s)
                                </span>
                            </div>
                            <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                                Entrar a Anticorrupción <i class="bi bi-arrow-right ms-1"></i>
                            </span>
                        </div>
                    </a>
                </div>
            </div>

        <?php elseif ($vistaAgencia === '_rama'):
            $ramaNomAg = ($ramaActiva === 'ANTICORRUPCION') ? 'ANTICORRUPCIÓN' : 'PLD';
            $cntCurAg = count($arbol[$ramaActiva]['CURSOS'] ?? []);
            $cntDocAg = count($arbol[$ramaActiva]['DOCUMENTOS'] ?? []);
        ?>
            <!-- NIVEL 2 AGENCIA: BOTONES GRANDES CURSOS Y DOCUMENTOS -->
            <div class="hero-box d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="text-uppercase small text-primary fw-bold mb-1">
                        COMPLIANCE <i class="bi bi-chevron-right mx-1"></i> AGENCIA: <?php echo htmlspecialchars($agenciaNombre); ?> <i class="bi bi-chevron-right mx-1"></i> <?php echo $ramaNomAg; ?>
                    </div>
                    <h3 class="fw-bold text-dark mb-1"><?php echo $ramaNomAg; ?> · Selecciona una Sección</h3>
                    <p class="small text-secondary mb-0">Elige entre <strong>Cursos</strong> para capacitarte o <strong>Documentos</strong> para revisar normativas de tu agencia.</p>
                </div>
                <a href="compliance.php" class="btn btn-outline-primary rounded-pill px-4">
                    <i class="bi bi-arrow-left me-1"></i> Volver
                </a>
            </div>

            <div class="row g-4">
                <div class="col-md-6">
                    <a href="?rama=<?php echo urlencode($ramaActiva); ?>&sub=CURSOS" class="text-decoration-none d-block h-100">
                        <div class="bg-white border border-primary border-opacity-25 rounded-4 p-5 shadow-sm h-100 text-center item-card" style="border-top: 6px solid #1d4ed8 !important;">
                            <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-primary bg-opacity-10 text-primary" style="width:92px; height:92px;">
                                <i class="bi bi-mortarboard-fill" style="font-size:2.8rem;"></i>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">CURSOS</h2>
                            <p class="text-secondary mb-3">Capacitaciones asignadas a <?php echo htmlspecialchars($agenciaNombre); ?></p>
                            <div class="mb-3">
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                                    <?php echo $cntCurAg; ?> curso(s) disponible(s)
                                </span>
                            </div>
                            <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                                Abrir Cursos <i class="bi bi-arrow-right ms-1"></i>
                            </span>
                        </div>
                    </a>
                </div>

                <div class="col-md-6">
                    <a href="?rama=<?php echo urlencode($ramaActiva); ?>&sub=DOCUMENTOS" class="text-decoration-none d-block h-100">
                        <div class="bg-white border border-primary border-opacity-25 rounded-4 p-5 shadow-sm h-100 text-center item-card" style="border-top: 6px solid #0284c7 !important;">
                            <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-info bg-opacity-10 text-primary" style="width:92px; height:92px;">
                                <i class="bi bi-file-earmark-text-fill" style="font-size:2.8rem;"></i>
                            </div>
                            <h2 class="fw-bold text-dark mb-2">DOCUMENTOS</h2>
                            <p class="text-secondary mb-3">Formatos, políticas y avisos asignados a <?php echo htmlspecialchars($agenciaNombre); ?></p>
                            <div class="mb-3">
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                                    <?php echo $cntDocAg; ?> documento(s) disponible(s)
                                </span>
                            </div>
                            <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                                Abrir Documentos <i class="bi bi-arrow-right ms-1"></i>
                            </span>
                        </div>
                    </a>
                </div>
            </div>

        <?php else: ?>
        <div class="hero-box d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="text-uppercase small text-primary fw-bold mb-1">
                    COMPLIANCE <i class="bi bi-chevron-right mx-1"></i>
                    AGENCIA: <?php echo htmlspecialchars($agenciaNombre); ?>
                    <i class="bi bi-chevron-right mx-1"></i>
                    <?php echo $ramaActiva === 'ANTICORRUPCION' ? 'ANTICORRUPCIÓN' : 'PLD'; ?>
                    <i class="bi bi-chevron-right mx-1"></i>
                    <?php echo $subActiva; ?>
                </div>
                <h3 class="fw-bold text-dark mb-1">
                    <?php echo $subActiva === 'CURSOS' ? 'Cursos de Capacitación' : 'Documentos, Formatos y Políticas'; ?>
                    (<?php echo $ramaActiva === 'ANTICORRUPCION' ? 'Anticorrupción' : 'PLD'; ?>)
                </h3>
                <p class="small text-secondary mb-0">
                    <?php echo $subActiva === 'CURSOS'
                        ? 'Visualiza el material de capacitación y completa la evaluación para registrar tu cumplimiento.'
                        : 'Consulta los formatos, políticas y documentos oficiales asignados a tu agencia.'; ?>
                </p>
            </div>
            <a href="?rama=<?php echo urlencode($ramaActiva); ?>" class="btn btn-outline-primary rounded-pill px-4">
                <i class="bi bi-arrow-left me-1"></i> Volver
            </a>
        </div>

        <?php if (empty($itemsVista)): ?>
            <div class="text-center py-5 bg-white border border-primary border-opacity-25 rounded-4 shadow-sm">
                <i class="bi bi-folder2-open display-4 text-primary opacity-50"></i>
                <h5 class="mt-3 text-dark fw-bold">No hay <?php echo strtolower($subActiva); ?> disponibles por el momento</h5>
                <p class="text-secondary small mb-0">Cuando el área autorizada en Grupo Huerta publique contenido para tu agencia, aparecerá aquí.</p>
            </div>
        <?php else: ?>
            <div class="row g-3">
                <?php foreach ($itemsVista as $item):
                    $ext = strtolower($item['archivo_tipo'] ?? 'pdf');
                    $streamUrl = 'api_compliance.php?action=stream_archivo&id=' . intval($item['id']) . '&ext=' . urlencode($ext);
                    $completado = $progresoUsuario[intval($item['id'])] ?? null;
                ?>
                <div class="col-md-6 col-xl-4">
                    <div class="item-card">
                        <div>
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25">
                                    <?php echo htmlspecialchars(strtoupper($item['tipo'])); ?>
                                </span>
                                <?php if ($subActiva === 'CURSOS' && $completado): ?>
                                    <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Completado (<?php echo intval($completado['calificacion']); ?>%)</span>
                                <?php else: ?>
                                    <span class="small text-secondary fw-bold"><?php echo htmlspecialchars($item['codigo'] ?? ''); ?></span>
                                <?php endif; ?>
                            </div>
                            <h5 class="fw-bold text-dark mb-2"><?php echo htmlspecialchars($item['titulo']); ?></h5>
                            <p class="small text-secondary mb-3"><?php echo htmlspecialchars($item['descripcion'] ?? ''); ?></p>
                            <div class="d-flex flex-wrap gap-2 small text-secondary mb-3">
                                <span><i class="bi bi-tag me-1"></i>v<?php echo htmlspecialchars($item['version'] ?? '1.0'); ?></span>
                                <?php if ($subActiva === 'CURSOS' && intval($item['duracion_minutos'] ?? 0) > 0): ?>
                                    <span class="text-primary fw-semibold"><i class="bi bi-clock me-1"></i><?php echo intval($item['duracion_minutos']); ?> min</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex gap-2 pt-2 border-top border-light-subtle">
                            <?php if ($subActiva === 'CURSOS'): ?>
                                <button type="button" class="btn btn-sm btn-blue flex-grow-1"
                                        onclick='abrirCurso(<?php echo htmlspecialchars(json_encode($item), ENT_QUOTES, "UTF-8"); ?>, <?php echo htmlspecialchars(json_encode($streamUrl), ENT_QUOTES, "UTF-8"); ?>)'>
                                    <i class="bi bi-play-circle-fill me-1"></i>
                                    <?php echo $completado ? 'Repasar Curso' : 'Realizar Curso'; ?>
                                </button>
                            <?php else: ?>
                                <?php if (!empty($item['archivo_url'])): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary flex-grow-1"
                                            onclick='abrirDocumentoVisor(<?php echo htmlspecialchars(json_encode($item), ENT_QUOTES, "UTF-8"); ?>, <?php echo htmlspecialchars(json_encode($streamUrl), ENT_QUOTES, "UTF-8"); ?>)'>
                                        <i class="bi bi-shield-lock me-1"></i> Visualizar (Protegido)
                                    </button>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>
</div>

<!-- MODAL PARA REALIZAR CURSO -->
<div class="modal fade" id="modalRealizarCurso" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header border-light-subtle bg-primary bg-opacity-10 d-flex justify-content-between align-items-center">
                <h5 class="modal-title text-primary fw-bold" id="cursoModalTitulo">Curso</h5>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25" id="cursoTimerBadge">
                        <i class="bi bi-stopwatch me-1"></i>00:00
                    </span>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body shield-viewer-wrap" id="cursoShieldWrap">
                <div class="shield-blackout" id="cursoBlackoutOverlay">
                    <i class="bi bi-shield-lock-fill fs-1 text-primary mb-2"></i>
                    <div class="fw-bold">Contenido Protegido</div>
                    <div class="small text-secondary mt-1">Mantén el cursor dentro del visor para continuar visualizando el curso.</div>
                </div>
                <p class="small text-secondary" id="cursoModalDesc"></p>
                <div id="cursoMaterialBox" class="mb-3"></div>
                <div id="cursoQuizBox" class="d-none">
                    <hr class="border-light-subtle">
                    <h6 class="text-primary fw-bold mb-3"><i class="bi bi-ui-checks me-1"></i> Evaluación del Curso</h6>
                    <div id="cursoPreguntasContainer"></div>
                </div>
                <div id="cursoResultadoMsg" class="alert d-none mt-3"></div>
            </div>
            <div class="modal-footer border-light-subtle">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-blue" id="btnCompletarCurso" onclick="enviarCursoCompletado()">
                    <i class="bi bi-check2-circle me-1"></i> Finalizar y Registrar Curso
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
let cursoActual = null;
let preguntasActuales = [];
let cursoInicioMs = 0;
let cursoTimerInt = null;

function formatearSegundos(seg) {
    const m = String(Math.floor(seg / 60)).padStart(2, '0');
    const s = String(seg % 60).padStart(2, '0');
    return `${m}:${s}`;
}

function abrirCurso(item, streamUrl) {
    cursoActual = item;
    preguntasActuales = [];
    cursoInicioMs = Date.now();
    if (cursoTimerInt) clearInterval(cursoTimerInt);
    const badgeTimer = document.getElementById('cursoTimerBadge');
    if (badgeTimer) badgeTimer.innerHTML = '<i class="bi bi-stopwatch me-1"></i>00:00';
    cursoTimerInt = setInterval(() => {
        const s = Math.max(0, Math.floor((Date.now() - cursoInicioMs) / 1000));
        if (badgeTimer) badgeTimer.innerHTML = `<i class="bi bi-stopwatch me-1"></i>${formatearSegundos(s)}`;
    }, 1000);
    document.getElementById('cursoModalTitulo').textContent = item.titulo || 'Curso';
    document.getElementById('cursoModalDesc').textContent = item.descripcion || '';
    const msgBox = document.getElementById('cursoResultadoMsg');
    msgBox.classList.add('d-none');

    // Material (Video + Presentación / PDF)
    let matHtml = '';
    if (item.curso_url) {
        const cUrl = item.curso_url.trim();
        if (cUrl.startsWith('uploads/')) {
            const vidExt = cUrl.split('.').pop().toLowerCase();
            const vidStream = `api_compliance.php?action=stream_archivo&id=${item.id}&campo=video&ext=${encodeURIComponent(vidExt)}`;
            matHtml += `<div class="mb-3"><label class="small fw-bold text-primary mb-1 d-block"><i class="bi bi-camera-video me-1"></i>Video del Curso</label><video controls controlsList="nodownload noplaybackrate" disablePictureInPicture oncontextmenu="return false;" class="w-100 rounded border border-light-subtle" style="max-height:360px;"><source src="${vidStream}" type="video/${vidExt === 'mov' ? 'mp4' : vidExt}"></video></div>`;
        } else {
            // Detectar YouTube para embed directo
            const ytMatch = cUrl.match(/(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]+)/);
            if (ytMatch) {
                matHtml += `<div class="ratio ratio-16x9 mb-3 rounded overflow-hidden border border-light-subtle"><iframe src="https://www.youtube.com/embed/${ytMatch[1]}" allowfullscreen></iframe></div>`;
            } else {
                matHtml += `<div class="mb-3"><a href="${cUrl}" target="_blank" class="btn btn-blue btn-sm"><i class="bi bi-play-circle me-1"></i>Abrir Video / Enlace del Curso</a></div>`;
            }
        }
    }

    let cursoTienePdf = false;
    if (item.archivo_url) {
        const ext = (item.archivo_tipo || '').toLowerCase();
        if (ext === 'mp4' || ext === 'webm' || ext === 'mov') {
            matHtml += `<video controls controlsList="nodownload noplaybackrate" disablePictureInPicture oncontextmenu="return false;" class="w-100 rounded mb-3 border border-light-subtle" style="max-height:360px;"><source src="${streamUrl}" type="video/${ext === 'mov' ? 'mp4' : ext}"></video>`;
        } else if (ext === 'pdf') {
            cursoTienePdf = true;
            matHtml += `<div class="mb-3"><label class="small fw-bold text-primary mb-1 d-block"><i class="bi bi-shield-lock me-1"></i>Presentación / Material PDF (Protegido)</label><div id="cursoPdfBlindadoBox" class="border border-light-subtle rounded p-2 bg-light" style="max-height:380px; overflow-y:auto;"></div></div>`;
        } else {
            matHtml += `<div class="mb-3 p-3 rounded bg-light border border-light-subtle">
                <span class="small fw-bold text-dark"><i class="bi bi-file-earmark-slides text-primary me-2"></i>Presentación / Material (${ext.toUpperCase()}) · Solo consulta en plataforma</span>
            </div>`;
        }
    }
    document.getElementById('cursoMaterialBox').innerHTML = matHtml || '<div class="text-secondary small">Lee las instrucciones y finaliza el curso para registrar tu cumplimiento.</div>';
    if (cursoTienePdf) {
        renderizarPdfBlindado(streamUrl, document.getElementById('cursoPdfBlindadoBox'));
    }

    // Preguntas estilo Google Forms (JSON o formato clásico con |)
    const rawQ = (item.curso_contenido || '').trim();
    const quizBox = document.getElementById('cursoQuizBox');
    const qCont = document.getElementById('cursoPreguntasContainer');
    qCont.innerHTML = '';

    if (rawQ !== '') {
        if (rawQ.startsWith('[')) {
            try {
                const parsed = JSON.parse(rawQ);
                if (Array.isArray(parsed)) {
                    preguntasActuales = parsed;
                }
            } catch (e) {}
        } else {
            const lines = rawQ.split(/\r?\n/).filter(l => l.trim() !== '');
            lines.forEach(line => {
                const parts = line.split('|').map(p => p.trim());
                if (parts.length >= 4) {
                    const correcta = Math.max(0, parseInt(parts[4] || '1', 10) - 1);
                    preguntasActuales.push({ tipo: 'opcion_multiple', pregunta: parts[0], opciones: [parts[1], parts[2], parts[3]], correcta });
                }
            });
        }

        preguntasActuales.forEach((preg, idx) => {
            let html = `<div class="mb-3 p-3 rounded-3 bg-light border border-primary border-opacity-25">
                <div class="fw-bold small text-dark mb-2">${idx + 1}. ${preg.pregunta}</div>`;
            if (preg.tipo === 'respuesta_corta') {
                html += `<input type="text" class="form-control form-control-sm" id="preg_txt_${idx}" placeholder="Escribe tu respuesta...">`;
            } else {
                (preg.opciones || []).forEach((op, opIdx) => {
                    html += `<div class="form-check small mb-1">
                        <input class="form-check-input" type="radio" name="preg_${idx}" id="p_${idx}_${opIdx}" value="${opIdx}">
                        <label class="form-check-label text-dark" for="p_${idx}_${opIdx}">${op}</label>
                    </div>`;
                });
            }
            html += `</div>`;
            qCont.innerHTML += html;
        });
    }

    const btnComp = document.getElementById('btnCompletarCurso');
    if (preguntasActuales.length > 0) {
        quizBox.classList.remove('d-none');
        if (btnComp) {
            btnComp.disabled = false;
            btnComp.className = 'btn btn-blue';
            btnComp.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Enviar evaluación y completar';
        }
    } else {
        quizBox.classList.add('d-none');
        if (btnComp) {
            btnComp.disabled = false;
            btnComp.className = 'btn btn-success fw-bold';
            btnComp.innerHTML = '<i class="bi bi-check2-all me-1"></i> Marcar como completado';
        }
    }

    new bootstrap.Modal(document.getElementById('modalRealizarCurso')).show();
}

function enviarCursoCompletado() {
    if (!cursoActual) return;
    let calificacion = 100;
    const respuestas = {};

    if (preguntasActuales.length > 0) {
        let calificables = 0;
        let aciertos = 0;
        for (let i = 0; i < preguntasActuales.length; i++) {
            const preg = preguntasActuales[i];
            if (preg.tipo === 'respuesta_corta') {
                const txt = (document.getElementById(`preg_txt_${i}`)?.value || '').trim();
                if (!txt) {
                    alert('Por favor responde todas las preguntas de la evaluación.');
                    return;
                }
                respuestas[i] = txt;
            } else {
                const sel = document.querySelector(`input[name="preg_${i}"]:checked`);
                if (!sel) {
                    alert('Por favor responde todas las preguntas de la evaluación.');
                    return;
                }
                const val = parseInt(sel.value, 10);
                respuestas[i] = val;
                calificables++;
                if (val === parseInt(preg.correcta, 10)) aciertos++;
            }
        }
        calificacion = calificables > 0 ? Math.round((aciertos / calificables) * 100) : 100;
    }

    const tiempoSeg = cursoInicioMs > 0 ? Math.max(1, Math.round((Date.now() - cursoInicioMs) / 1000)) : 1;
    if (cursoTimerInt) { clearInterval(cursoTimerInt); cursoTimerInt = null; }

    const fd = new FormData();
    fd.append('action', 'registrar_curso');
    fd.append('curso_id', cursoActual.id);
    fd.append('curso_titulo', cursoActual.titulo);
    fd.append('calificacion', calificacion);
    fd.append('tiempo_segundos', tiempoSeg);
    fd.append('respuestas_json', JSON.stringify(respuestas));

    fetch('api_compliance.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            const msgBox = document.getElementById('cursoResultadoMsg');
            msgBox.classList.remove('d-none', 'alert-danger', 'alert-success');
            if (res.exito) {
                msgBox.classList.add('alert-success');
                msgBox.innerHTML = `<i class="bi bi-check-circle-fill me-1"></i> ¡Curso registrado exitosamente! Calificación: <strong>${calificacion}%</strong>.`;
                setTimeout(() => window.location.reload(), 1400);
            } else {
                msgBox.classList.add('alert-danger');
                msgBox.textContent = res.error || 'No se pudo registrar el curso.';
            }
        })
        .catch(() => alert('Error de red al registrar el curso.'));
}

function enviarComentarioCentral() {
    const txt = document.getElementById('txtComentarioAgencia').value.trim();
    const box = document.getElementById('comentarioResultadoMsg');
    if (!txt) {
        alert('Escribe tu comentario o duda antes de enviar.');
        return;
    }
    const fd = new FormData();
    fd.append('action', 'enviar_comentario');
    fd.append('mensaje', txt);
    fetch('api_compliance.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            box.classList.remove('d-none', 'alert-danger', 'alert-success');
            if (res.exito) {
                box.classList.add('alert-success');
                box.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Comentario enviado a Compliance Central.';
                document.getElementById('txtComentarioAgencia').value = '';
                setTimeout(() => bootstrap.Modal.getInstance(document.getElementById('modalEnviarComentario')).hide(), 1200);
            } else {
                box.classList.add('alert-danger');
                box.textContent = res.error || 'No se pudo enviar el comentario.';
            }
        })
        .catch(() => alert('Error de red al enviar comentario.'));
}
</script>

<!-- MODAL ENVIAR COMENTARIO A CENTRAL GH -->
<div class="modal fade" id="modalEnviarComentario" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header border-light-subtle bg-primary bg-opacity-10">
                <h5 class="modal-title text-primary fw-bold"><i class="bi bi-chat-dots me-2"></i>Comentario a Compliance Central</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-secondary mb-2">Envía una duda, aviso o comentario sobre formatos o cursos al equipo de Compliance en Grupo Huerta.</p>
                <textarea id="txtComentarioAgencia" class="form-control" rows="4" placeholder="Escribe tu mensaje aquí..."></textarea>
                <div id="comentarioResultadoMsg" class="alert d-none mt-3 mb-0"></div>
            </div>
            <div class="modal-footer border-light-subtle">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-blue" onclick="enviarComentarioCentral()">
                    <i class="bi bi-send me-1"></i> Enviar
                </button>
            </div>
        </div>
    </div>
</div>
<!-- MODAL VISOR DE DOCUMENTOS CON BITÁCORA DE TIEMPO Y LECTURA COMPLETA -->
<div class="modal fade" id="modalVerDocumento" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header border-light-subtle bg-primary bg-opacity-10 d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="modal-title text-primary fw-bold m-0" id="docVisorTitulo">Documento</h5>
                    <div class="small text-secondary" id="docVisorSub"></div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25" id="docTimerBadge">
                        <i class="bi bi-stopwatch me-1"></i>00:00
                    </span>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body shield-viewer-wrap" id="docShieldWrap" style="min-height: 480px;">
                <div class="shield-blackout" id="docBlackoutOverlay">
                    <i class="bi bi-shield-lock-fill fs-1 text-primary mb-2"></i>
                    <div class="fw-bold">Documento Protegido por Copyright</div>
                    <div class="small text-secondary mt-1">Coloca el cursor dentro del documento para visualizarlo. Impresión, descarga y capturas deshabilitadas.</div>
                </div>
                <div id="docVisorBody"></div>
            </div>
            <div class="modal-footer border-light-subtle d-flex justify-content-between align-items-center">
                <div class="small text-secondary" id="docLecturaEstadoTxt">
                    <i class="bi bi-shield-lock text-primary me-1"></i> Visor protegido (sin descarga ni impresión). Tiempo registrado en bitácora.
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-success btn-sm fw-bold" id="btnConfirmarLecturaDoc" onclick="marcarLecturaCompleta()">
                        <i class="bi bi-check2-all me-1"></i> Confirmar lectura completa
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
if (typeof pdfjsLib !== 'undefined') {
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.worker.min.js';
}

const marcaAguaTexto = <?php echo json_encode($agenciaNombre . ' · ' . $nombreUsuario . ' · ' . date('d/m/Y')); ?>;

async function renderizarPdfBlindado(url, container) {
    if (!container) return;
    container.innerHTML = '<div class="text-center py-5 text-secondary"><div class="spinner-border text-primary mb-2"></div><div>Cargando documento protegido...</div></div>';
    if (typeof pdfjsLib === 'undefined') {
        container.innerHTML = '<div class="alert alert-warning">No se pudo cargar el visor protegido PDF.js.</div>';
        return;
    }
    try {
        const pdf = await pdfjsLib.getDocument({ url: url, withCredentials: true }).promise;
        container.innerHTML = `<div class="shield-watermark">${marcaAguaTexto}</div>`;
        for (let pageNum = 1; pageNum <= pdf.numPages; pageNum++) {
            const page = await pdf.getPage(pageNum);
            const viewport = page.getViewport({ scale: 1.35 });
            const canvas = document.createElement('canvas');
            canvas.className = 'pdf-canvas-page';
            canvas.height = viewport.height;
            canvas.width = viewport.width;
            canvas.oncontextmenu = () => false;
            const ctx = canvas.getContext('2d');
            await page.render({ canvasContext: ctx, viewport: viewport }).promise;
            container.appendChild(canvas);
        }
    } catch (e) {
        container.innerHTML = '<div class="alert alert-danger">No se pudo renderizar el documento protegido.</div>';
    }
}

// PROTECCIÓN ANTI-CAPTURAS, ANTI-IMPRPANT Y BLACKOUT FUERA DEL CURSOR
let shieldBloqueoManualMs = 0;

function mostrarBlackout(el, mostrar) {
    if (!el) return;
    if (mostrar || Date.now() < shieldBloqueoManualMs) {
        el.style.display = 'flex';
    } else {
        el.style.display = 'none';
    }
}

function conectarShieldVisor(wrapId, overlayId) {
    const wrap = document.getElementById(wrapId);
    const overlay = document.getElementById(overlayId);
    if (!wrap || !overlay) return;
    wrap.onmouseleave = () => mostrarBlackout(overlay, true);
    wrap.onmouseenter = () => {
        if (document.hasFocus()) mostrarBlackout(overlay, false);
    };
    wrap.onmousemove = () => {
        if (document.hasFocus() && Date.now() >= shieldBloqueoManualMs) mostrarBlackout(overlay, false);
    };
}

function blackoutTodosLosVisores(duracionMs) {
    if (duracionMs > 0) shieldBloqueoManualMs = Date.now() + duracionMs;
    ['docBlackoutOverlay', 'cursoBlackoutOverlay'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.style.display = 'flex';
    });
}

window.addEventListener('blur', () => blackoutTodosLosVisores(0));
document.addEventListener('visibilitychange', () => {
    if (document.hidden) blackoutTodosLosVisores(0);
});
document.addEventListener('keyup', (e) => {
    if (e.key === 'PrintScreen' || e.keyCode === 44 || e.key === 'Snapshot') {
        blackoutTodosLosVisores(3000);
        try { navigator.clipboard.writeText('Contenido protegido - Prohibida su captura'); } catch (err) {}
    }
});
document.addEventListener('keydown', (e) => {
    const k = (e.key || '').toLowerCase();
    if (
        e.key === 'PrintScreen' || e.keyCode === 44 ||
        (e.shiftKey && (e.metaKey || e.ctrlKey) && k === 's') ||
        ((e.ctrlKey || e.metaKey) && ['p', 's', 'u', 'c'].includes(k)) ||
        e.key === 'F12'
    ) {
        e.preventDefault();
        blackoutTodosLosVisores(3000);
        return false;
    }
});

document.addEventListener('DOMContentLoaded', () => {
    conectarShieldVisor('docShieldWrap', 'docBlackoutOverlay');
    conectarShieldVisor('cursoShieldWrap', 'cursoBlackoutOverlay');
});

let docActual = null;
let docInicioMs = 0;
let docTimerInt = null;
let docLecturaId = 0;
let docVioCompleto = 0;

function abrirDocumentoVisor(item, streamUrl) {
    docActual = item;
    docInicioMs = Date.now();
    docLecturaId = 0;
    docVioCompleto = 0;
    if (docTimerInt) clearInterval(docTimerInt);

    document.getElementById('docVisorTitulo').textContent = item.titulo || 'Documento';
    document.getElementById('docVisorSub').textContent = `${item.codigo || ''} · v${item.version || '1.0'}`;
    const btnConf = document.getElementById('btnConfirmarLecturaDoc');
    btnConf.disabled = false;
    btnConf.classList.remove('btn-outline-success');
    btnConf.classList.add('btn-success');
    btnConf.innerHTML = '<i class="bi bi-check2-all me-1"></i> Confirmar lectura completa';
    document.getElementById('docLecturaEstadoTxt').innerHTML = '<i class="bi bi-shield-lock text-primary me-1"></i> Visor protegido (sin descarga ni impresión). Tiempo registrado en bitácora.';

    const badge = document.getElementById('docTimerBadge');
    badge.innerHTML = '<i class="bi bi-stopwatch me-1"></i>00:00';
    docTimerInt = setInterval(() => {
        const s = Math.max(0, Math.floor((Date.now() - docInicioMs) / 1000));
        badge.innerHTML = `<i class="bi bi-stopwatch me-1"></i>${formatearSegundos(s)}`;
    }, 1000);

    const ext = (item.archivo_tipo || 'pdf').toLowerCase();
    const body = document.getElementById('docVisorBody');
    if (ext === 'pdf') {
        body.innerHTML = `<div id="docPdfCanvasWrap" class="bg-light rounded p-2 border border-light-subtle" style="max-height:540px; overflow-y:auto;"></div>`;
        renderizarPdfBlindado(streamUrl, document.getElementById('docPdfCanvasWrap'));
    } else if (['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif'].includes(ext)) {
        body.innerHTML = `<div class="text-center position-relative"><div class="shield-watermark">${marcaAguaTexto}</div><img src="${streamUrl}" draggable="false" oncontextmenu="return false;" class="img-fluid rounded border border-light-subtle" style="max-height:520px; pointer-events:none;"></div>`;
    } else {
        body.innerHTML = `<div class="text-center py-5">
            <i class="bi bi-shield-lock display-1 text-primary opacity-50"></i>
            <h5 class="mt-3 fw-bold text-dark">${item.titulo || 'Documento'} (${ext.toUpperCase()})</h5>
            <p class="text-secondary small mb-0">${item.descripcion || 'Documento protegido. Revisa la información y confirma tu lectura completa.'}</p>
        </div>`;
    }

    // Iniciar blackout si el cursor no está dentro del visor todavía
    mostrarBlackout(document.getElementById('docBlackoutOverlay'), false);

    // Registrar inicio de lectura
    enviarBitacoraLectura(0, 0);

    const modalEl = document.getElementById('modalVerDocumento');
    modalEl.removeEventListener('hidden.bs.modal', onCerrarVisorDocumento);
    modalEl.addEventListener('hidden.bs.modal', onCerrarVisorDocumento);
    new bootstrap.Modal(modalEl).show();
}

function marcarLecturaCompleta() {
    docVioCompleto = 1;
    const seg = docInicioMs > 0 ? Math.max(1, Math.round((Date.now() - docInicioMs) / 1000)) : 1;
    enviarBitacoraLectura(seg, 1);
    const btnConf = document.getElementById('btnConfirmarLecturaDoc');
    btnConf.disabled = true;
    btnConf.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Lectura completa confirmada';
    document.getElementById('docLecturaEstadoTxt').innerHTML = `<span class="text-success fw-semibold"><i class="bi bi-check-circle-fill me-1"></i>Lectura completa registrada (${formatearSegundos(seg)}).</span>`;
}

function onCerrarVisorDocumento() {
    if (docTimerInt) { clearInterval(docTimerInt); docTimerInt = null; }
    if (!docActual) return;
    const seg = docInicioMs > 0 ? Math.max(1, Math.round((Date.now() - docInicioMs) / 1000)) : 1;
    enviarBitacoraLectura(seg, docVioCompleto);
    docActual = null;
}

function enviarBitacoraLectura(tiempoSeg, vioCompleto) {
    if (!docActual) return;
    const fd = new FormData();
    fd.append('action', 'registrar_lectura');
    fd.append('documento_id', docActual.id);
    fd.append('documento_titulo', docActual.titulo || '');
    fd.append('tiempo_segundos', tiempoSeg);
    fd.append('vio_completo', vioCompleto);
    fd.append('porcentaje_visto', vioCompleto ? 100 : 50);
    if (docLecturaId > 0) fd.append('lectura_id', docLecturaId);

    fetch('api_compliance.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res && res.lectura_id) docLecturaId = res.lectura_id;
        })
        .catch(() => {});
}

// CARRUSEL DE NOTIFICACIONES EN BARRA LATERAL
const notifTodas = <?php echo json_encode($notificacionesAgencia, JSON_UNESCAPED_UNICODE); ?>;
const notifStorageKey = 'comp_notif_leidas_' + <?php echo json_encode($loginUsuario . '_' . $agenciaClave); ?>;
let notifIdx = 0;

function obtenerNotifLeidas() {
    try {
        return JSON.parse(localStorage.getItem(notifStorageKey) || '[]');
    } catch (e) { return []; }
}

function obtenerNotifNoLeidas() {
    const leidas = obtenerNotifLeidas();
    return notifTodas.filter(n => !leidas.includes(n.id));
}

function renderNotifActual() {
    const lista = obtenerNotifNoLeidas();
    const box = document.getElementById('notifMensajeBox');
    const badge = document.getElementById('notifPendientesBadge');
    const cont = document.getElementById('notifContadorTxt');
    const btnLeida = document.getElementById('btnMarcarNotifLeida');
    if (!box || !badge || !cont || !btnLeida) return;

    badge.textContent = lista.length;
    if (lista.length === 0) {
        box.innerHTML = '<div class="text-secondary text-center py-2"><i class="bi bi-check-circle text-success me-1"></i>Todo leído por ahora.</div>';
        cont.textContent = '0 / 0';
        btnLeida.disabled = true;
        return;
    }

    if (notifIdx >= lista.length) notifIdx = 0;
    if (notifIdx < 0) notifIdx = lista.length - 1;
    const actual = lista[notifIdx];
    const ramaLbl = actual.rama === 'ANTICORRUPCION' ? 'Anticorrupción' : 'PLD';
    const urlDestino = `?rama=${encodeURIComponent(actual.rama)}&sub=${encodeURIComponent(actual.subseccion)}`;

    box.innerHTML = `
        <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="badge bg-primary" style="font-size:0.65rem;">${ramaLbl} · ${actual.subseccion}</span>
            <span class="text-secondary" style="font-size:0.68rem;">${actual.fecha || ''}</span>
        </div>
        <a href="${urlDestino}" class="text-dark text-decoration-none fw-semibold d-block" style="line-height:1.35;">
            ${actual.mensaje}
        </a>
    `;
    cont.textContent = `${notifIdx + 1} / ${lista.length}`;
    btnLeida.disabled = false;
}

function cambiarNotif(delta) {
    const lista = obtenerNotifNoLeidas();
    if (lista.length === 0) return;
    notifIdx = (notifIdx + delta + lista.length) % lista.length;
    renderNotifActual();
}

function marcarNotifLeida() {
    const lista = obtenerNotifNoLeidas();
    if (lista.length === 0) return;
    const actual = lista[notifIdx];
    const leidas = obtenerNotifLeidas();
    if (!leidas.includes(actual.id)) {
        leidas.push(actual.id);
        localStorage.setItem(notifStorageKey, JSON.stringify(leidas));
    }
    renderNotifActual();
}

document.addEventListener('DOMContentLoaded', renderNotifActual);
</script>
</body>
</html>
