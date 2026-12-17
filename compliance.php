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
require_once 'config_agencias.php';

if ($pdo) {
    asegurarTablasPermisos($pdo);
    asegurarTablaCompliance($pdo);
}

requerirPermiso('compliance', 'puede_ver');

$usuarioId = $_SESSION['usuario_id'];
$nombreUsuario = $_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? 'Colaborador');
$loginUsuario = $_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? 'usuario');
$rolActual = strtolower($_SESSION['usuario_rol'] ?? $_SESSION['rol'] ?? 'usuario');

$puedeCrear = tienePermiso('compliance', 'puede_crear') || in_array($rolActual, ['superadmin', 'admin', 'administrador']);
$puedeEditar = tienePermiso('compliance', 'puede_editar') || in_array($rolActual, ['superadmin', 'admin', 'administrador']);
$puedeEliminar = tienePermiso('compliance', 'puede_eliminar') || in_array($rolActual, ['superadmin', 'admin', 'administrador']);

$ipUsuario = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
if (strpos($ipUsuario, ',') !== false) {
    $ipUsuario = trim(explode(',', $ipUsuario)[0]);
}

$mensaje = '';
$error = '';

// Catálogo de agencias conectadas (proveniente del módulo de Agencias)
$agenciasConectadas = $CATALOGO_AGENCIAS ?? [];
$clavesAgencias = array_keys($agenciasConectadas);
$primeraAgenciaClave = !empty($clavesAgencias) ? $clavesAgencias[0] : 'divolavilla';

// Parámetros de navegación jerárquica: Inicio (PLD / Anticorrupción) -> Cursos / Documentos -> Agencias -> Expediente
$agenciaParam = trim($_GET['agencia'] ?? ($_POST['agencia_activa_nav'] ?? ''));
$ramaParam    = strtoupper(trim($_GET['rama'] ?? ($_POST['rama_activa_nav'] ?? '')));
$subParam     = strtoupper(trim($_GET['sub'] ?? ($_POST['sub_activa_nav'] ?? '')));

if ($agenciaParam !== '') {
    $agenciaActiva = $agenciaParam;
} elseif ($subParam !== '' && in_array($subParam, ['DOCUMENTOS', 'CURSOS'])) {
    $agenciaActiva = '_agencias';
} elseif ($ramaParam !== '' && in_array($ramaParam, ['PLD', 'ANTICORRUPCION'])) {
    $agenciaActiva = '_rama';
} else {
    $agenciaActiva = '_inicio';
}

if (!isset($agenciasConectadas[$agenciaActiva]) && !in_array($agenciaActiva, ['_inicio', '_rama', '_agencias', '_avance', '_conexion', '_subir'])) {
    $agenciaActiva = '_inicio';
}
$ramaActiva = in_array($ramaParam, ['PLD', 'ANTICORRUPCION']) ? $ramaParam : 'PLD';
$subActiva  = in_array($subParam, ['DOCUMENTOS', 'CURSOS']) ? $subParam : 'DOCUMENTOS';

// =============================================================================
// 2. ACCIONES ADMINISTRATIVAS (SOLO PERSONA AUTORIZADA EN PORTAL CENTRAL GH)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    $accion = $_POST['accion'] ?? '';

    // A. SUBIR DOCUMENTO / FORMATO / POLÍTICA / CURSO POR AGENCIA
    if ($accion === 'subir_item') {
        if (!$puedeCrear) {
            $error = "No tienes permisos para subir contenido en Compliance.";
        } else {
            $agenciasDestino = $_POST['agencias_destino'] ?? [];
            if (!is_array($agenciasDestino) || empty($agenciasDestino)) {
                $agUnica = trim($_POST['agencia_clave'] ?? $primeraAgenciaClave);
                $agenciasDestino = [$agUnica];
            }
            $rama = strtoupper(trim($_POST['rama'] ?? 'PLD'));
            if (!in_array($rama, ['PLD', 'ANTICORRUPCION'])) $rama = 'PLD';

            $subseccion = strtoupper(trim($_POST['subseccion'] ?? 'DOCUMENTOS'));
            if (!in_array($subseccion, ['DOCUMENTOS', 'CURSOS'])) $subseccion = 'DOCUMENTOS';

            $tipo = trim($_POST['tipo'] ?? ($subseccion === 'CURSOS' ? 'curso' : 'documento'));
            $tiposValidos = ['formato', 'politica', 'manual', 'documento', 'aviso', 'curso'];
            if (!in_array($tipo, $tiposValidos)) {
                $tipo = ($subseccion === 'CURSOS') ? 'curso' : 'documento';
            }

            $codigo = trim($_POST['codigo'] ?? '');
            $titulo = trim($_POST['titulo'] ?? '');
            $descripcion = trim($_POST['descripcion'] ?? '');
            $categoria = trim($_POST['categoria'] ?? ($rama === 'PLD' ? 'PLD' : 'Anticorrupción'));
            $version = trim($_POST['version'] ?? '1.0');
            $prioridad = trim($_POST['prioridad'] ?? 'Normal');
            $fechaVigencia = !empty($_POST['fecha_vigencia']) ? $_POST['fecha_vigencia'] : null;
            $obligatorio = isset($_POST['obligatorio_lectura']) ? 1 : 0;
            $cursoUrl = trim($_POST['curso_url'] ?? '');
            $duracionMin = intval($_POST['duracion_minutos'] ?? 0);
            $cursoContenido = trim($_POST['curso_contenido_json'] ?? '');

            if ($titulo === '') {
                $error = "El título es obligatorio.";
            } else {
                if ($codigo === '') {
                    $pref = ($subseccion === 'CURSOS') ? 'CUR' : 'DOC';
                    $codigo = $pref . '-' . substr($rama, 0, 3) . '-' . rand(100, 999);
                }

                $dirDestino = __DIR__ . '/uploads/compliance/';
                if (!file_exists($dirDestino)) {
                    @mkdir($dirDestino, 0755, true);
                }

                $rutaRelativa = '';
                $rutaImagen = '';
                $archivoTipo = ($subseccion === 'CURSOS') ? 'curso' : 'pdf';
                $archivoTamano = '0 KB';

                // Procesar archivo principal
                if (isset($_FILES['archivo']) && $_FILES['archivo']['error'] === UPLOAD_ERR_OK) {
                    $nombreOriginal = $_FILES['archivo']['name'];
                    $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
                    $permitidos = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'webp', 'svg', 'mp4', 'webm', 'mov'];

                    if (!in_array($ext, $permitidos)) {
                        $error = "Formato de archivo no permitido ($ext).";
                    } else {
                        $nombreLimpio = 'comp_' . $tipo . '_' . time() . '_' . rand(100, 999) . '.' . $ext;
                        $rutaFisica = $dirDestino . $nombreLimpio;
                        if (move_uploaded_file($_FILES['archivo']['tmp_name'], $rutaFisica)) {
                            $rutaRelativa = 'uploads/compliance/' . $nombreLimpio;
                            $archivoTipo = $ext;
                            $tamBytes = @filesize($rutaFisica);
                            $archivoTamano = ($tamBytes >= 1048576)
                                ? round($tamBytes / 1048576, 1) . ' MB'
                                : round($tamBytes / 1024, 0) . ' KB';
                        } else {
                            $error = "No fue posible guardar el archivo en el servidor.";
                        }
                    }
                }

                // Procesar Video dedicado del Curso (opcional)
                if (empty($error) && $subseccion === 'CURSOS' && isset($_FILES['video_curso']) && $_FILES['video_curso']['error'] === UPLOAD_ERR_OK) {
                    $extVid = strtolower(pathinfo($_FILES['video_curso']['name'], PATHINFO_EXTENSION));
                    if (!in_array($extVid, ['mp4', 'webm', 'mov'])) {
                        $error = "Formato de video no permitido ($extVid). Usa MP4, WebM o MOV.";
                    } else {
                        $nomVid = 'curso_vid_' . time() . '_' . rand(100, 999) . '.' . $extVid;
                        if (move_uploaded_file($_FILES['video_curso']['tmp_name'], $dirDestino . $nomVid)) {
                            $cursoUrl = 'uploads/compliance/' . $nomVid;
                        } else {
                            $error = "No fue posible guardar el video del curso.";
                        }
                    }
                }

                // Procesar imagen de aviso opcional
                $estiloFondo = trim($_POST['estilo_fondo'] ?? 'negro_oro');
                if (empty($error) && $tipo === 'aviso') {
                    if (isset($_FILES['imagen_aviso']) && $_FILES['imagen_aviso']['error'] === UPLOAD_ERR_OK) {
                        $extImg = strtolower(pathinfo($_FILES['imagen_aviso']['name'], PATHINFO_EXTENSION));
                        if (in_array($extImg, ['jpg', 'jpeg', 'png', 'webp', 'svg', 'gif'])) {
                            $nomImg = 'aviso_img_' . time() . '_' . rand(100, 999) . '.' . $extImg;
                            if (move_uploaded_file($_FILES['imagen_aviso']['tmp_name'], $dirDestino . $nomImg)) {
                                $rutaImagen = 'uploads/compliance/' . $nomImg;
                            }
                        }
                    }
                    if ($rutaImagen === '' && function_exists('generarImagenAvisoSVG')) {
                        $svgContenido = generarImagenAvisoSVG($titulo, $descripcion, $prioridad, $categoria, $codigo, date('d/m/Y'), $nombreUsuario, $estiloFondo);
                        $codLimpio = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $codigo);
                        $nomSvg = 'aviso_card_' . $codLimpio . '_' . time() . '_' . rand(100, 999) . '.svg';
                        if (@file_put_contents($dirDestino . $nomSvg, $svgContenido)) {
                            $rutaImagen = 'uploads/compliance/' . $nomSvg;
                        }
                    }
                }

                if (empty($error)) {
                    try {
                        $stmtIns = $pdo->prepare("
                            INSERT INTO compliance_documentos
                            (tipo, codigo, titulo, descripcion, categoria, agencia_clave, agencia_nombre, rama, subseccion, curso_contenido, curso_url, duracion_minutos, archivo_url, imagen_url, archivo_tipo, archivo_tamano, version, fecha_publicacion, fecha_vigencia, prioridad, obligatorio_lectura, estatus, creado_por, estilo_fondo)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
                        ");
                        $insertados = 0;
                        foreach ($agenciasDestino as $agKey) {
                            $agKey = trim($agKey);
                            if (!isset($agenciasConectadas[$agKey])) continue;
                            $agNom = $agenciasConectadas[$agKey]['nombre'] ?? $agKey;
                            $stmtIns->execute([
                                $tipo,
                                $codigo,
                                $titulo,
                                $descripcion,
                                $categoria,
                                $agKey,
                                $agNom,
                                $rama,
                                $subseccion,
                                $cursoContenido,
                                $cursoUrl,
                                $duracionMin,
                                $rutaRelativa,
                                $rutaImagen,
                                $archivoTipo,
                                $archivoTamano,
                                $version,
                                date('Y-m-d'),
                                $fechaVigencia,
                                $prioridad,
                                $obligatorio,
                                $nombreUsuario,
                                $estiloFondo
                            ]);
                            $insertados++;
                        }
                        if ($insertados > 0) {
                            $mensaje = "Se publicó [$codigo] $titulo en $insertados agencia(s) ($rama → $subseccion).";
                            $agenciaActiva = $agenciasDestino[0];
                            $ramaActiva = $rama;
                            $subActiva = $subseccion;
                        } else {
                            $error = "No se seleccionó ninguna agencia conectada válida.";
                        }
                    } catch (Throwable $eIns) {
                        $error = "Error al guardar en base de datos: " . $eIns->getMessage();
                    }
                }
            }
        }
    }

    // B. ELIMINAR REGISTRO
    if ($accion === 'eliminar_documento') {
        if (!$puedeEliminar) {
            $error = "No tienes permisos para eliminar registros de Compliance.";
        } else {
            $docId = (int)($_POST['documento_id'] ?? 0);
            if ($docId > 0) {
                try {
                    $stmtDoc = $pdo->prepare("SELECT id, codigo, titulo, archivo_url, imagen_url FROM compliance_documentos WHERE id = ?");
                    $stmtDoc->execute([$docId]);
                    $docFila = $stmtDoc->fetch(PDO::FETCH_ASSOC);
                    if ($docFila) {
                        $stmtDel = $pdo->prepare("DELETE FROM compliance_documentos WHERE id = ?");
                        $stmtDel->execute([$docId]);
                        // Solo borrar archivo físico si ningún otro registro lo referencia
                        if (!empty($docFila['archivo_url'])) {
                            $stRef = $pdo->prepare("SELECT COUNT(*) FROM compliance_documentos WHERE archivo_url = ?");
                            $stRef->execute([$docFila['archivo_url']]);
                            if ((int)$stRef->fetchColumn() === 0 && file_exists(__DIR__ . '/' . $docFila['archivo_url'])) {
                                @unlink(__DIR__ . '/' . $docFila['archivo_url']);
                            }
                        }
                        $mensaje = "Registro [" . htmlspecialchars($docFila['codigo'] ?? '') . "] eliminado exitosamente.";
                    }
                } catch (Throwable $eDel) {
                    $error = "Error al eliminar: " . $eDel->getMessage();
                }
            }
        }
    }

    // C. MARCAR COMENTARIO DE AGENCIA COMO ATENDIDO
    if ($accion === 'marcar_comentario_atendido') {
        $comId = (int)($_POST['comentario_id'] ?? 0);
        if ($comId > 0) {
            try {
                $stC = $pdo->prepare("UPDATE compliance_comentarios SET estado = 'Atendido' WHERE id = ?");
                $stC->execute([$comId]);
                $mensaje = "Notificación / comentario marcado como atendido.";
            } catch (Throwable $eC) {}
        }
    }
}

// =============================================================================
// 3. CONSULTA DE TODOS LOS ELEMENTOS Y CONSTRUCCIÓN DEL ÁRBOL POR AGENCIA
// =============================================================================
$todosItems = [];
$progresoCursos = [];
$lecturasDocs = [];
$comentariosAgencias = [];
$conteosArbol = [];

function formatearDuracionCompliance($seg) {
    $seg = max(0, intval($seg));
    if ($seg < 60) return $seg . 's';
    $m = floor($seg / 60);
    $s = $seg % 60;
    return $m . 'm ' . str_pad((string)$s, 2, '0', STR_PAD_LEFT) . 's';
}

foreach ($agenciasConectadas as $k => $agInfo) {
    $conteosArbol[$k] = [
        'PLD' => ['DOCUMENTOS' => 0, 'CURSOS' => 0],
        'ANTICORRUPCION' => ['DOCUMENTOS' => 0, 'CURSOS' => 0]
    ];
}

if ($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM compliance_documentos WHERE estatus = 1 ORDER BY id DESC");
        $todosItems = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        foreach ($todosItems as &$it) {
            $agK = trim($it['agencia_clave'] ?? '');
            $rm = strtoupper(trim($it['rama'] ?? 'PLD'));
            if ($rm !== 'ANTICORRUPCION') $rm = 'PLD';
            $sb = strtoupper(trim($it['subseccion'] ?? 'DOCUMENTOS'));
            if ($sb !== 'CURSOS') $sb = 'DOCUMENTOS';
            $it['rama'] = $rm;
            $it['subseccion'] = $sb;

            if ($agK !== '' && isset($conteosArbol[$agK])) {
                $conteosArbol[$agK][$rm][$sb]++;
            }
        }
        unset($it);

        $stmtProg = $pdo->query("SELECT * FROM compliance_cursos_progreso ORDER BY fecha_completado DESC LIMIT 200");
        $progresoCursos = $stmtProg ? $stmtProg->fetchAll(PDO::FETCH_ASSOC) : [];

        $stmtLec = $pdo->query("SELECT * FROM compliance_lecturas ORDER BY fecha_lectura DESC LIMIT 300");
        $lecturasDocs = $stmtLec ? $stmtLec->fetchAll(PDO::FETCH_ASSOC) : [];

        $stmtCom = $pdo->query("SELECT * FROM compliance_comentarios ORDER BY CASE WHEN estado = 'Pendiente' THEN 0 ELSE 1 END, creado_en DESC LIMIT 50");
        $comentariosAgencias = $stmtCom ? $stmtCom->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $eQ) {}
}

// Estadísticas globales de cursos
$totalCursosPublicados = 0;
foreach ($conteosArbol as $agK => $ramasCnt) {
    $totalCursosPublicados += ($ramasCnt['PLD']['CURSOS'] ?? 0) + ($ramasCnt['ANTICORRUPCION']['CURSOS'] ?? 0);
}
$totalCompletados = count($progresoCursos);
$sumaCalif = 0;
$avancePorAgencia = [];
foreach ($progresoCursos as $pr) {
    $sumaCalif += intval($pr['calificacion'] ?? 100);
    $ak = $pr['agencia_clave'] ?? 'general';
    if (!isset($avancePorAgencia[$ak])) {
        $avancePorAgencia[$ak] = [
            'nombre' => $pr['agencia_nombre'] ?? $ak,
            'completados' => 0,
            'suma_calif' => 0
        ];
    }
    $avancePorAgencia[$ak]['completados']++;
    $avancePorAgencia[$ak]['suma_calif'] += intval($pr['calificacion'] ?? 100);
}
$promedioCalificacion = $totalCompletados > 0 ? round($sumaCalif / $totalCompletados) : 0;

// Filtrar items para la vista actual del árbol
$itemsVista = [];
if ($agenciaActiva !== '_avance' && $agenciaActiva !== '_conexion') {
    foreach ($todosItems as $it) {
        if (trim($it['agencia_clave'] ?? '') === $agenciaActiva && $it['rama'] === $ramaActiva && $it['subseccion'] === $subActiva) {
            $itemsVista[] = $it;
        }
    }
}

$agenciaActualInfo = $agenciasConectadas[$agenciaActiva] ?? null;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Compliance Central | Grupo Huerta</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-page: #f4f7fb;
            --bg-panel: #ffffff;
            --bg-card: #ffffff;
            --blue-primary: #1d4ed8;
            --blue-accent: #2563eb;
            --blue-soft: #eff6ff;
            --border-blue: #bfdbfe;
            --border-light: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
        }
        body {
            background: var(--bg-page);
            color: var(--text-main);
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            margin: 0;
        }
        .topbar-gh {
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
        .brand-title {
            font-weight: 800;
            letter-spacing: 0.4px;
            color: #ffffff;
            font-size: 1.12rem;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .layout-compliance {
            display: grid;
            grid-template-columns: 330px 1fr;
            min-height: calc(100vh - 61px);
        }
        @media (max-width: 992px) {
            .layout-compliance {
                grid-template-columns: 1fr;
            }
        }
        .sidebar-tree {
            background: var(--bg-panel);
            border-right: 1px solid var(--border-light);
            padding: 20px 16px;
            overflow-y: auto;
        }
        .tree-root-title {
            font-size: 0.85rem;
            font-weight: 800;
            letter-spacing: 1.4px;
            color: var(--blue-primary);
            text-transform: uppercase;
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .tree-agency-box {
            margin-bottom: 14px;
            border: 1px solid var(--border-light);
            border-radius: 12px;
            background: #f8fafc;
            overflow: hidden;
        }
        .tree-agency-header {
            padding: 10px 12px;
            background: #eef2ff;
            border-bottom: 1px solid #dbeafe;
            font-weight: 700;
            font-size: 0.82rem;
            color: #1e40af;
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
        }
        .tree-agency-header.active-ag {
            background: var(--blue-primary);
            border-bottom-color: var(--blue-primary);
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
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .tree-leaf-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 6px 10px;
            margin: 3px 0 3px 10px;
            border-radius: 8px;
            color: #334155;
            text-decoration: none;
            font-size: 0.8rem;
            font-weight: 600;
            transition: all 0.15s;
        }
        .tree-leaf-link:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .tree-leaf-link.active {
            background: var(--blue-soft);
            color: var(--blue-primary);
            border: 1px solid var(--border-blue);
        }
        .main-content {
            padding: 26px 30px;
        }
        .hero-box {
            background: #ffffff;
            border: 1px solid var(--border-blue);
            border-left: 5px solid var(--blue-primary);
            border-radius: 16px;
            padding: 20px 24px;
            margin-bottom: 24px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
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
            transition: transform 0.18s, border-color 0.18s, box-shadow 0.18s;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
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
        .badge-tipo {
            font-size: 0.7rem;
            padding: 4px 9px;
            border-radius: 999px;
            font-weight: 700;
            text-transform: uppercase;
        }
        .modal-content {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid var(--border-blue);
        }
        .form-control, .form-select {
            background: #f8fafc;
            border-color: #cbd5e1;
            color: #0f172a;
        }
        .form-control:focus, .form-select:focus {
            background: #ffffff;
            color: #0f172a;
            border-color: var(--blue-accent);
            box-shadow: 0 0 0 0.2rem rgba(37, 99, 235, 0.18);
        }
        /* GALERÍA EN MOVIMIENTO DE EXPEDIENTES POR AGENCIA */
        .gallery-viewport {
            position: relative;
            overflow: hidden;
            padding: 14px 4px 24px 4px;
            mask-image: linear-gradient(to right, transparent, black 3%, black 97%, transparent);
            -webkit-mask-image: linear-gradient(to right, transparent, black 3%, black 97%, transparent);
        }
        .gallery-track {
            display: flex;
            gap: 22px;
            width: max-content;
            animation: deslizarAgencias 95s linear infinite;
        }
        .gallery-viewport:hover .gallery-track,
        .gallery-track.paused {
            animation-play-state: paused;
        }
        .gallery-viewport.search-mode {
            mask-image: none;
            -webkit-mask-image: none;
            overflow: visible;
        }
        .gallery-track.search-mode {
            animation: none !important;
            transform: none !important;
            width: 100%;
            justify-content: center;
            flex-wrap: wrap;
        }
        @keyframes deslizarAgencias {
            0% { transform: translateX(0); }
            100% { transform: translateX(-50%); }
        }
        .expediente-card {
            width: 410px;
            flex-shrink: 0;
            background: #ffffff;
            border: 1px solid var(--border-blue);
            border-radius: 20px;
            overflow: hidden;
            transition: transform 0.25s ease, border-color 0.25s ease, box-shadow 0.25s ease;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.08);
        }
        .expediente-card:hover {
            transform: translateY(-6px) scale(1.015);
            border-color: var(--blue-primary);
            box-shadow: 0 20px 38px rgba(37, 99, 235, 0.18);
        }
        .expediente-cover {
            height: 185px;
            position: relative;
            background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%);
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .expediente-cover img.bg-foto {
            width: 100%;
            height: 100%;
            object-fit: cover;
            opacity: 0.55;
            transition: transform 0.4s ease;
        }
        .expediente-card:hover .expediente-cover img.bg-foto {
            transform: scale(1.06);
        }
        .expediente-cover-overlay {
            position: absolute;
            inset: 0;
            background: linear-gradient(to top, rgba(15, 23, 42, 0.78) 0%, rgba(30, 58, 138, 0.18) 100%);
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            padding: 14px 18px;
        }
        .expediente-logo-pill {
            width: 62px;
            height: 62px;
            border-radius: 14px;
            background: #ffffff;
            padding: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 14px rgba(0,0,0,0.22);
        }
        .expediente-logo-pill img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .expediente-tree-mini {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 0.76rem;
        }
    </style>
</head>
<body>

<header class="topbar-gh">
    <div class="brand-title">
        <i class="bi bi-shield-check fs-4 text-white"></i>
        <span>COMPLIANCE CENTRAL · GRUPO HUERTA</span>
        <span class="badge bg-white text-primary ms-2" style="font-size:0.7rem;">portal.grupohuerta.mx</span>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <a href="?agencia=_inicio" class="btn btn-sm <?php echo in_array($agenciaActiva, ['_inicio', '_rama', '_agencias']) ? 'btn-light text-primary fw-bold' : 'btn-outline-light'; ?> rounded-pill px-3">
            <i class="bi bi-grid-fill me-1"></i> Inicio
        </a>
        <?php if ($puedeCrear): ?>
            <a href="?agencia=_subir" class="btn btn-sm btn-light text-primary fw-bold rounded-pill px-3">
                <i class="bi bi-cloud-upload me-1"></i> Subir Contenido
            </a>
        <?php endif; ?>
        <a href="?agencia=_avance" class="btn btn-sm <?php echo $agenciaActiva === '_avance' ? 'btn-light text-primary fw-bold' : 'btn-outline-light'; ?> rounded-pill px-3">
            <i class="bi bi-journal-text me-1"></i> Bitácora y Avance
        </a>
        <a href="?agencia=_conexion" class="btn btn-sm btn-outline-light rounded-pill px-3">
            <i class="bi bi-diagram-3 me-1"></i> Agencias Conectadas (<?php echo count($agenciasConectadas); ?>)
        </a>
        <a href="menu.php" class="btn btn-sm btn-outline-light rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i> Menú
        </a>
    </div>
</header>

<?php if ($agenciaActiva === '_inicio'):
    $totPld = 0; $totAnt = 0;
    foreach ($conteosArbol as $ak => $rCnt) {
        $totPld += ($rCnt['PLD']['DOCUMENTOS'] ?? 0) + ($rCnt['PLD']['CURSOS'] ?? 0);
        $totAnt += ($rCnt['ANTICORRUPCION']['DOCUMENTOS'] ?? 0) + ($rCnt['ANTICORRUPCION']['CURSOS'] ?? 0);
    }
?>
<!-- NIVEL 1: BOTONES GRANDES PLD Y ANTICORRUPCIÓN -->
<div class="container-fluid px-4 py-4">
    <?php if ($mensaje): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="bi bi-check-circle-fill me-2"></i><?php echo $mensaje; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo $error; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="hero-box">
        <div>
            <div class="text-uppercase small text-primary fw-bold mb-1">
                <i class="bi bi-shield-check me-1"></i> COMPLIANCE CENTRAL · GRUPO HUERTA
            </div>
            <h2 class="fw-bold mb-1 text-dark">Selecciona un Área de Compliance</h2>
            <p class="small text-secondary mb-0">
                Elige entre <strong>PLD</strong> o <strong>Anticorrupción</strong> para administrar cursos, documentos y consultar las agencias conectadas.
            </p>
        </div>
    </div>

    <!-- DOS BOTONES GRANDES: PLD | ANTICORRUPCIÓN -->
    <div class="row g-4 mb-4">
        <div class="col-md-6">
            <a href="?rama=PLD" class="text-decoration-none d-block h-100">
                <div class="bg-white border border-primary border-opacity-25 rounded-4 p-5 shadow-sm h-100 text-center item-card" style="border-top: 6px solid #1d4ed8 !important;">
                    <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-primary bg-opacity-10 text-primary" style="width:92px; height:92px;">
                        <i class="bi bi-bank2" style="font-size:2.8rem;"></i>
                    </div>
                    <h2 class="fw-bold text-dark mb-2">PLD</h2>
                    <p class="text-secondary mb-3">Prevención de Lavado de Dinero · Cursos y Documentos por Agencia</p>
                    <div class="mb-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                            <?php echo $totPld; ?> elemento(s) publicado(s)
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
                    <p class="text-secondary mb-3">Integridad y Anticorrupción · Cursos y Documentos por Agencia</p>
                    <div class="mb-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                            <?php echo $totAnt; ?> elemento(s) publicado(s)
                        </span>
                    </div>
                    <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                        Entrar a Anticorrupción <i class="bi bi-arrow-right ms-1"></i>
                    </span>
                </div>
            </a>
        </div>
    </div>

    <?php if (!empty($agenciasConectadas)): ?>
        <!-- PANEL INFERIOR DIVIDIDO EN DOS: ESTADÍSTICAS DE CURSOS | NOTIFICACIONES Y COMENTARIOS DE AGENCIAS -->
        <div class="row g-4 mt-1">
            <!-- COLUMNA IZQUIERDA: ESTADÍSTICAS DE CURSOS -->
            <div class="col-lg-6">
                <div class="bg-white border border-primary border-opacity-25 rounded-4 p-4 shadow-sm h-100">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h5 class="fw-bold text-primary m-0">
                            <i class="bi bi-bar-chart-line-fill me-2"></i>Estadísticas de Cursos
                        </h5>
                        <a href="?agencia=_avance" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                            Ver detalle <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    </div>

                    <div class="row g-2 mb-4">
                        <div class="col-4">
                            <div class="p-3 rounded-3 bg-primary bg-opacity-10 border border-primary border-opacity-25 text-center">
                                <div class="fs-4 fw-bold text-primary"><?php echo $totalCursosPublicados; ?></div>
                                <div class="small text-secondary fw-semibold">Cursos Activos</div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="p-3 rounded-3 bg-success bg-opacity-10 border border-success border-opacity-25 text-center">
                                <div class="fs-4 fw-bold text-success"><?php echo $totalCompletados; ?></div>
                                <div class="small text-secondary fw-semibold">Completados</div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="p-3 rounded-3 bg-info bg-opacity-10 border border-info border-opacity-25 text-center">
                                <div class="fs-4 fw-bold text-primary"><?php echo $promedioCalificacion; ?>%</div>
                                <div class="small text-secondary fw-semibold">Promedio</div>
                            </div>
                        </div>
                    </div>

                    <h6 class="fw-bold text-dark small text-uppercase mb-2">Avance por Agencia</h6>
                    <?php if (empty($avancePorAgencia)): ?>
                        <div class="p-4 text-center rounded-3 bg-light border border-light-subtle text-secondary small">
                            <i class="bi bi-mortarboard fs-3 d-block mb-1 text-primary opacity-50"></i>
                            Aún no hay cursos completados por las agencias.
                        </div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-2" style="max-height:260px; overflow-y:auto;">
                            <?php foreach ($avancePorAgencia as $agAv):
                                $promAg = $agAv['completados'] > 0 ? round($agAv['suma_calif'] / $agAv['completados']) : 0;
                            ?>
                            <div class="p-2 px-3 rounded-3 bg-light border border-light-subtle">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold text-dark small"><?php echo htmlspecialchars($agAv['nombre']); ?></span>
                                    <span class="small text-primary fw-bold"><?php echo $agAv['completados']; ?> completado(s) · <?php echo $promAg; ?>%</span>
                                </div>
                                <div class="progress" style="height: 7px;">
                                    <div class="progress-bar bg-primary" style="width: <?php echo min(100, $promAg); ?>%;"></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- COLUMNA DERECHA: NOTIFICACIONES Y COMENTARIOS DE AGENCIAS -->
            <div class="col-lg-6">
                <div class="bg-white border border-primary border-opacity-25 rounded-4 p-4 shadow-sm h-100">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h5 class="fw-bold text-primary m-0">
                            <i class="bi bi-bell-fill me-2"></i>Notificaciones y Comentarios de Agencias
                        </h5>
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25">
                            <?php echo count($comentariosAgencias); ?> mensaje(s)
                        </span>
                    </div>

                    <?php if (empty($comentariosAgencias) && empty($progresoCursos)): ?>
                        <div class="p-4 text-center rounded-3 bg-light border border-light-subtle text-secondary small">
                            <i class="bi bi-chat-square-text fs-3 d-block mb-1 text-primary opacity-50"></i>
                            Sin notificaciones ni comentarios recientes de las agencias.
                        </div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-2" style="max-height:360px; overflow-y:auto;">
                            <?php foreach ($comentariosAgencias as $com):
                                $esPend = ($com['estado'] ?? 'Pendiente') === 'Pendiente';
                            ?>
                            <div class="p-3 rounded-3 border <?php echo $esPend ? 'bg-primary bg-opacity-10 border-primary border-opacity-25' : 'bg-light border-light-subtle'; ?>">
                                <div class="d-flex justify-content-between align-items-start mb-1">
                                    <div>
                                        <span class="badge bg-primary me-1"><?php echo htmlspecialchars($com['agencia_nombre']); ?></span>
                                        <strong class="small text-dark"><?php echo htmlspecialchars($com['usuario_nombre']); ?></strong>
                                    </div>
                                    <span class="small text-secondary"><?php echo htmlspecialchars($com['creado_en']); ?></span>
                                </div>
                                <p class="small text-dark mb-2"><?php echo htmlspecialchars($com['mensaje']); ?></p>
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge <?php echo $esPend ? 'bg-warning text-dark' : 'bg-success'; ?>" style="font-size:0.68rem;">
                                        <?php echo htmlspecialchars($com['estado'] ?? 'Pendiente'); ?>
                                    </span>
                                    <?php if ($esPend): ?>
                                    <form method="POST" class="m-0">
                                        <input type="hidden" name="accion" value="marcar_comentario_atendido">
                                        <input type="hidden" name="comentario_id" value="<?php echo intval($com['id']); ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-primary rounded-pill px-2 py-0" style="font-size:0.72rem;">
                                            <i class="bi bi-check2 me-1"></i>Marcar atendido
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>

                            <?php foreach (array_slice($progresoCursos, 0, 5) as $prNotif): ?>
                            <div class="p-2 px-3 rounded-3 bg-light border border-light-subtle d-flex justify-content-between align-items-center">
                                <div class="small">
                                    <i class="bi bi-check-circle-fill text-success me-1"></i>
                                    <strong class="text-dark"><?php echo htmlspecialchars($prNotif['agencia_nombre']); ?>:</strong>
                                    <?php echo htmlspecialchars($prNotif['usuario_nombre']); ?> completó
                                    <em><?php echo htmlspecialchars($prNotif['curso_titulo']); ?></em>
                                </div>
                                <span class="badge bg-success ms-2"><?php echo intval($prNotif['calificacion']); ?>%</span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php elseif ($agenciaActiva === '_rama'):
    $ramaNom = ($ramaActiva === 'ANTICORRUPCION') ? 'ANTICORRUPCIÓN' : 'PLD';
    $totCursosRama = 0; $totDocsRama = 0;
    foreach ($conteosArbol as $ak => $rCnt) {
        $totCursosRama += ($rCnt[$ramaActiva]['CURSOS'] ?? 0);
        $totDocsRama   += ($rCnt[$ramaActiva]['DOCUMENTOS'] ?? 0);
    }
?>
<!-- NIVEL 2: BOTONES GRANDES CURSOS Y DOCUMENTOS -->
<div class="container py-4" style="max-width: 1100px;">
    <div class="hero-box">
        <div>
            <div class="text-uppercase small text-primary fw-bold mb-1">
                COMPLIANCE <i class="bi bi-chevron-right mx-1"></i> <?php echo $ramaNom; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1"><?php echo $ramaNom; ?> · Selecciona una Sección</h2>
            <p class="small text-secondary mb-0">Elige entre <strong>Cursos</strong> o <strong>Documentos</strong> para ver y administrar por agencia.</p>
        </div>
        <a href="?agencia=_inicio" class="btn btn-outline-primary rounded-pill px-4">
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
                    <p class="text-secondary mb-3">Capacitaciones con video, presentaciones y evaluación tipo Google Forms</p>
                    <div class="mb-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                            <?php echo $totCursosRama; ?> curso(s) en <?php echo $ramaNom; ?>
                        </span>
                    </div>
                    <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                        Ver Agencias en Cursos <i class="bi bi-arrow-right ms-1"></i>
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
                    <p class="text-secondary mb-3">Formatos, políticas, manuales y avisos oficiales protegidos</p>
                    <div class="mb-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-2 rounded-pill">
                            <?php echo $totDocsRama; ?> documento(s) en <?php echo $ramaNom; ?>
                        </span>
                    </div>
                    <span class="btn btn-blue rounded-pill px-5 py-2 fw-bold">
                        Ver Agencias en Documentos <i class="bi bi-arrow-right ms-1"></i>
                    </span>
                </div>
            </a>
        </div>
    </div>
</div>

<?php elseif ($agenciaActiva === '_agencias'):
    $ramaNom = ($ramaActiva === 'ANTICORRUPCION') ? 'ANTICORRUPCIÓN' : 'PLD';
?>
<!-- NIVEL 3: LISTADO DE AGENCIAS DENTRO DE RAMA + SECCIÓN -->
<div class="container-fluid px-4 py-4">
    <div class="hero-box">
        <div>
            <div class="text-uppercase small text-primary fw-bold mb-1">
                COMPLIANCE <i class="bi bi-chevron-right mx-1"></i> <?php echo $ramaNom; ?> <i class="bi bi-chevron-right mx-1"></i> <?php echo $subActiva; ?>
            </div>
            <h3 class="fw-bold text-dark mb-1">Agencias · <?php echo $ramaNom; ?> (<?php echo $subActiva; ?>)</h3>
            <p class="small text-secondary mb-0">Selecciona una agencia para ver o subir <?php echo strtolower($subActiva); ?> de esta sección.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <input type="text" class="form-control form-control-sm rounded-pill px-3" style="width:220px;" placeholder="Buscar agencia..." oninput="filtrarAgenciasNivel3(this.value)">
            <?php if ($puedeCrear): ?>
                <a href="?agencia=_subir&pre_rama=<?php echo urlencode($ramaActiva); ?>&pre_sub=<?php echo urlencode($subActiva); ?>" class="btn btn-blue btn-sm rounded-pill px-3">
                    <i class="bi bi-cloud-upload me-1"></i> Subir <?php echo $subActiva === 'CURSOS' ? 'Curso' : 'Documento'; ?>
                </a>
            <?php endif; ?>
            <a href="?rama=<?php echo urlencode($ramaActiva); ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-left me-1"></i> Volver
            </a>
        </div>
    </div>

    <div class="row g-3" id="gridAgenciasNivel3">
        <?php foreach ($agenciasConectadas as $agKey => $agData):
            $cntItems = $conteosArbol[$agKey][$ramaActiva][$subActiva] ?? 0;
            $logo = !empty($agData['logo_url']) ? $agData['logo_url'] : '';
        ?>
        <div class="col-md-6 col-lg-4 col-xl-3 card-agencia-n3" data-nombre="<?php echo htmlspecialchars(strtolower($agData['nombre'] . ' ' . ($agData['subdominio'] ?? ''))); ?>">
            <div class="item-card" style="cursor:pointer;" onclick="window.location.href='?agencia=<?php echo urlencode($agKey); ?>&rama=<?php echo urlencode($ramaActiva); ?>&sub=<?php echo urlencode($subActiva); ?>'">
                <div>
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <div class="expediente-logo-pill border" style="width:48px; height:48px;">
                            <?php if ($logo): ?>
                                <img src="<?php echo htmlspecialchars($logo); ?>" alt="Logo" onerror="this.outerHTML='<i class=\'bi bi-building text-primary fs-4\'></i>'">
                            <?php else: ?>
                                <i class="bi bi-building text-primary fs-4"></i>
                            <?php endif; ?>
                        </div>
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 rounded-pill px-3 py-1">
                            <?php echo $cntItems; ?> <?php echo $subActiva === 'CURSOS' ? 'curso(s)' : 'doc(s)'; ?>
                        </span>
                    </div>
                    <h5 class="fw-bold text-dark mb-1"><?php echo htmlspecialchars(mb_strtoupper($agData['nombre'])); ?></h5>
                    <div class="small text-primary mb-3 text-truncate">
                        <i class="bi bi-globe me-1"></i><?php echo htmlspecialchars($agData['subdominio'] ?: $agData['cpanel'] ?: 'Conectada'); ?>
                    </div>
                </div>
                <a href="?agencia=<?php echo urlencode($agKey); ?>&rama=<?php echo urlencode($ramaActiva); ?>&sub=<?php echo urlencode($subActiva); ?>" class="btn btn-blue btn-sm rounded-pill w-100">
                    Abrir <?php echo $subActiva === 'CURSOS' ? 'Cursos' : 'Documentos'; ?> <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<?php elseif ($agenciaActiva === '_subir' && $puedeCrear):
    $preAgencia = trim($_GET['pre_agencia'] ?? '');
    $preRama = strtoupper(trim($_GET['pre_rama'] ?? 'PLD'));
    if (!in_array($preRama, ['PLD', 'ANTICORRUPCION'])) $preRama = 'PLD';
    $preSub = strtoupper(trim($_GET['pre_sub'] ?? 'DOCUMENTOS'));
    if (!in_array($preSub, ['DOCUMENTOS', 'CURSOS'])) $preSub = 'DOCUMENTOS';
    $urlVolverSubir = ($preAgencia !== '' && isset($agenciasConectadas[$preAgencia]))
        ? ('?agencia=' . urlencode($preAgencia) . '&rama=' . urlencode($preRama) . '&sub=' . urlencode($preSub))
        : '?rama=' . urlencode($preRama) . '&sub=' . urlencode($preSub);
?>
<!-- VISTA PANTALLA COMPLETA: PUBLICAR DOCUMENTO O CURSO -->
<div class="container py-4" style="max-width: 1050px;">
    <?php if ($mensaje): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="bi bi-check-circle-fill me-2"></i><?php echo $mensaje; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo $error; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="hero-box">
        <div>
            <div class="text-uppercase small text-primary fw-bold mb-1">
                <i class="bi bi-cloud-upload me-1"></i> COMPLIANCE CENTRAL · NUEVA PUBLICACIÓN
            </div>
            <h3 class="fw-bold text-dark mb-1">Publicar Documento, Formato o Curso</h3>
            <p class="small text-secondary mb-0">Selecciona las agencias destino, la rama (PLD o Anticorrupción) y el material o evaluación.</p>
        </div>
        <a href="<?php echo htmlspecialchars($urlVolverSubir); ?>" class="btn btn-outline-primary rounded-pill px-4">
            <i class="bi bi-arrow-left me-1"></i> Volver
        </a>
    </div>

    <form method="POST" enctype="multipart/form-data" class="bg-white border border-primary border-opacity-25 rounded-4 p-4 shadow-sm" onsubmit="serializarPreguntasForm()">
        <input type="hidden" name="accion" value="subir_item">
        <div class="row g-3">
            <div class="col-md-12">
                <label class="form-label fw-bold text-primary">Agencia(s) Destino (solo lo verán las seleccionadas)</label>
                <div class="dropdown w-100">
                    <button class="form-select text-start d-flex justify-content-between align-items-center bg-light" type="button" id="btnDropdownAgencias" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                        <span id="lblAgenciasSeleccionadas" class="text-dark fw-semibold">Seleccionar agencia(s)...</span>
                    </button>
                    <div class="dropdown-menu w-100 p-2 shadow-lg border border-primary border-opacity-25" aria-labelledby="btnDropdownAgencias" style="max-height:280px; overflow-y:auto;">
                        <label class="dropdown-item rounded d-flex align-items-center gap-2 fw-bold text-primary bg-primary bg-opacity-10 mb-1 py-2" style="cursor:pointer;">
                            <input class="form-check-input m-0" type="checkbox" id="chkTodasAgencias" onchange="toggleTodasAgencias(this.checked)">
                            <span>Enviar a TODAS las agencias (<?php echo count($agenciasConectadas); ?>)</span>
                        </label>
                        <hr class="dropdown-divider my-1">
                        <?php foreach ($agenciasConectadas as $agK => $agV): ?>
                            <label class="dropdown-item rounded d-flex align-items-center gap-2 py-1" style="cursor:pointer;">
                                <input class="form-check-input m-0 chk-agencia-dest" type="checkbox" name="agencias_destino[]" value="<?php echo htmlspecialchars($agK); ?>" data-nombre="<?php echo htmlspecialchars($agV['nombre']); ?>" <?php echo ($preAgencia === $agK) ? 'checked' : ''; ?> onchange="actualizarTextoAgenciasDestino()">
                                <span class="text-dark small"><?php echo htmlspecialchars($agV['nombre']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Rama</label>
                <select name="rama" id="modalRama" class="form-select">
                    <option value="PLD" <?php echo $preRama === 'PLD' ? 'selected' : ''; ?>>PLD</option>
                    <option value="ANTICORRUPCION" <?php echo $preRama === 'ANTICORRUPCION' ? 'selected' : ''; ?>>ANTICORRUPCIÓN</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Sección</label>
                <select name="subseccion" id="modalSubseccion" class="form-select" onchange="toggleCamposCurso()">
                    <option value="DOCUMENTOS" <?php echo $preSub === 'DOCUMENTOS' ? 'selected' : ''; ?>>DOCUMENTOS</option>
                    <option value="CURSOS" <?php echo $preSub === 'CURSOS' ? 'selected' : ''; ?>>CURSOS</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Tipo</label>
                <select name="tipo" id="modalTipo" class="form-select">
                    <option value="formato">Formato</option>
                    <option value="politica">Política</option>
                    <option value="manual">Manual</option>
                    <option value="documento">Documento</option>
                    <option value="aviso">Aviso</option>
                    <option value="curso" <?php echo $preSub === 'CURSOS' ? 'selected' : ''; ?>>Curso</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Código</label>
                <input type="text" name="codigo" class="form-control" placeholder="Ej. PLD-DOC-01">
            </div>
            <div class="col-md-8">
                <label class="form-label fw-bold">Título *</label>
                <input type="text" name="titulo" class="form-control" required placeholder="Nombre del formato, política o curso">
            </div>
            <div class="col-12">
                <label class="form-label fw-bold">Descripción / Instrucciones</label>
                <textarea name="descripcion" class="form-control" rows="2"></textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-bold" id="lblArchivoPrincipal">Archivo (PDF, Word, Excel, PPT, Imagen)</label>
                <input type="file" name="archivo" class="form-control" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.webp,.svg,.mp4,.webm,.mov">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold">Versión</label>
                <input type="text" name="version" class="form-control" value="1.0">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold">Vigencia</label>
                <input type="date" name="fecha_vigencia" class="form-control">
            </div>

            <!-- Campos específicos para CURSOS (Video, Presentación y Formulario tipo Google Forms) -->
            <div class="col-12 d-none" id="bloqueCursoCampos">
                <div class="p-4 rounded-3 border border-primary border-opacity-25 bg-primary bg-opacity-10">
                    <h6 class="text-primary fw-bold mb-3"><i class="bi bi-mortarboard me-1"></i> Material y Evaluación del Curso (Estilo Google Forms)</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">Subir Video del Curso (MP4, WebM, MOV)</label>
                            <input type="file" name="video_curso" class="form-control form-control-sm" accept=".mp4,.webm,.mov">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">O Enlace de Video (YouTube / Vimeo / Drive)</label>
                            <input type="url" name="curso_url" class="form-control form-control-sm" placeholder="https://www.youtube.com/watch?v=...">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Duración (min)</label>
                            <input type="number" name="duracion_minutos" class="form-control form-control-sm" value="15" min="1">
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <span class="fw-bold text-dark"><i class="bi bi-ui-checks me-1 text-primary"></i>Preguntas de Evaluación</span>
                            <div class="small text-secondary">Para cada pregunta, decide y marca cuál es la respuesta <strong>Correcta</strong>.</div>
                        </div>
                        <button type="button" class="btn btn-sm btn-blue rounded-pill px-3" onclick="agregarPreguntaForm()">
                            <i class="bi bi-plus-lg me-1"></i> Agregar Pregunta
                        </button>
                    </div>
                    <input type="hidden" name="curso_contenido_json" id="cursoContenidoJsonInput" value="">
                    <div id="builderPreguntasContainer" class="d-flex flex-column gap-3"></div>
                </div>
            </div>

            <div class="col-12 d-flex justify-content-end gap-2 pt-3 border-top border-light-subtle mt-2">
                <a href="<?php echo htmlspecialchars($urlVolverSubir); ?>" class="btn btn-outline-secondary rounded-pill px-4">Cancelar</a>
                <button type="submit" class="btn btn-blue rounded-pill px-5">
                    <i class="bi bi-cloud-upload me-1"></i> Publicar en Agencia(s)
                </button>
            </div>
        </div>
    </form>
</div>

<?php else: ?>
<div class="layout-compliance">
    <!-- ÁRBOL LATERAL DEL EXPEDIENTE DE LA AGENCIA -->
    <aside class="sidebar-tree">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <div class="tree-root-title m-0">
                <i class="bi bi-diagram-3-fill"></i> COMPLIANCE
            </div>
            <a href="?rama=<?php echo urlencode($ramaActiva); ?>&sub=<?php echo urlencode($subActiva); ?>" class="btn btn-xs btn-outline-primary rounded-pill px-2 py-1" style="font-size:0.72rem;">
                <i class="bi bi-arrow-left me-1"></i> Agencias
            </a>
        </div>

        <?php if (empty($agenciasConectadas)): ?>
            <div class="alert alert-warning small">
                No hay agencias conectadas aún. Agrégalas en <a href="agencias.php" class="alert-link">Módulo Agencias</a>.
            </div>
        <?php else: ?>
            <?php
            // Si estamos dentro del expediente de una agencia, mostramos primero su expediente abierto y debajo las demás
            foreach ($agenciasConectadas as $agKey => $agData):
                $esAgActiva = ($agenciaActiva === $agKey);
                $cPldDoc = $conteosArbol[$agKey]['PLD']['DOCUMENTOS'] ?? 0;
                $cPldCur = $conteosArbol[$agKey]['PLD']['CURSOS'] ?? 0;
                $cAntDoc = $conteosArbol[$agKey]['ANTICORRUPCION']['DOCUMENTOS'] ?? 0;
                $cAntCur = $conteosArbol[$agKey]['ANTICORRUPCION']['CURSOS'] ?? 0;
            ?>
            <div class="tree-agency-box">
                <div class="tree-agency-header <?php echo $esAgActiva ? 'active-ag' : ''; ?>"
                     onclick="window.location.href='?agencia=<?php echo urlencode($agKey); ?>&rama=PLD&sub=DOCUMENTOS'">
                    <span>
                        <i class="bi bi-folder-fill me-1"></i>
                        AGENCIA: <?php echo htmlspecialchars(mb_strtoupper($agData['nombre'])); ?>
                    </span>
                    <span class="badge bg-dark text-info" style="font-size:0.65rem;" title="<?php echo htmlspecialchars($agData['subdominio'] ?? ''); ?>">
                        <i class="bi bi-link-45deg"></i>
                    </span>
                </div>

                <?php if ($esAgActiva || $agenciaActiva === '_avance' || $agenciaActiva === '_conexion'): ?>
                <!-- PLD -->
                <div class="tree-branch-group">
                    <div class="tree-branch-title">
                        <i class="bi bi-arrow-return-right"></i> PLD
                    </div>
                    <a href="?agencia=<?php echo urlencode($agKey); ?>&rama=PLD&sub=DOCUMENTOS"
                       class="tree-leaf-link <?php echo ($esAgActiva && $ramaActiva === 'PLD' && $subActiva === 'DOCUMENTOS') ? 'active' : ''; ?>">
                        <span><i class="bi bi-file-earmark-text me-1"></i> DOCUMENTOS</span>
                        <span class="badge bg-secondary"><?php echo $cPldDoc; ?></span>
                    </a>
                    <a href="?agencia=<?php echo urlencode($agKey); ?>&rama=PLD&sub=CURSOS"
                       class="tree-leaf-link <?php echo ($esAgActiva && $ramaActiva === 'PLD' && $subActiva === 'CURSOS') ? 'active' : ''; ?>">
                        <span><i class="bi bi-mortarboard me-1"></i> CURSOS</span>
                        <span class="badge bg-secondary"><?php echo $cPldCur; ?></span>
                    </a>
                </div>

                <!-- ANTICORRUPCIÓN -->
                <div class="tree-branch-group">
                    <div class="tree-branch-title">
                        <i class="bi bi-arrow-return-right"></i> ANTICORRUPCIÓN
                    </div>
                    <a href="?agencia=<?php echo urlencode($agKey); ?>&rama=ANTICORRUPCION&sub=DOCUMENTOS"
                       class="tree-leaf-link <?php echo ($esAgActiva && $ramaActiva === 'ANTICORRUPCION' && $subActiva === 'DOCUMENTOS') ? 'active' : ''; ?>">
                        <span><i class="bi bi-file-earmark-text me-1"></i> DOCUMENTOS</span>
                        <span class="badge bg-secondary"><?php echo $cAntDoc; ?></span>
                    </a>
                    <a href="?agencia=<?php echo urlencode($agKey); ?>&rama=ANTICORRUPCION&sub=CURSOS"
                       class="tree-leaf-link <?php echo ($esAgActiva && $ramaActiva === 'ANTICORRUPCION' && $subActiva === 'CURSOS') ? 'active' : ''; ?>">
                        <span><i class="bi bi-mortarboard me-1"></i> CURSOS</span>
                        <span class="badge bg-secondary"><?php echo $cAntCur; ?></span>
                    </a>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </aside>

    <!-- ÁREA PRINCIPAL -->
    <main class="main-content">
        <?php if ($mensaje): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="bi bi-check-circle-fill me-2"></i><?php echo $mensaje; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo $error; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($agenciaActiva === '_conexion'): ?>
            <!-- VISTA DE CONEXIÓN DE AGENCIAS -->
            <div class="hero-box">
                <div>
                    <h4 class="fw-bold text-primary mb-1"><i class="bi bi-diagram-3 me-2"></i>Agencias Conectadas a Compliance</h4>
                    <p class="text-secondary mb-0 small">Cada dominio listado abajo recibe únicamente sus propios documentos y cursos desde este portal central.</p>
                </div>
                <a href="agencias.php" class="btn btn-blue btn-sm rounded-pill px-3">
                    <i class="bi bi-plus-circle me-1"></i> Conectar Nueva Agencia
                </a>
            </div>

            <div class="table-responsive bg-white rounded-3 border shadow-sm">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr class="text-primary">
                            <th>Clave</th>
                            <th>Agencia</th>
                            <th>Dominio / Subdominio Conectado</th>
                            <th>PLD (Docs / Cursos)</th>
                            <th>Anticorrupción (Docs / Cursos)</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($agenciasConectadas as $agK => $agV): ?>
                        <tr>
                            <td><code><?php echo htmlspecialchars($agK); ?></code></td>
                            <td class="fw-bold text-dark"><?php echo htmlspecialchars($agV['nombre']); ?></td>
                            <td>
                                <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25">
                                    <i class="bi bi-globe me-1"></i><?php echo htmlspecialchars($agV['subdominio'] ?: $agV['cpanel'] ?: 'Sin dominio'); ?>
                                </span>
                            </td>
                            <td>
                                <?php echo $conteosArbol[$agK]['PLD']['DOCUMENTOS'] ?? 0; ?> docs /
                                <?php echo $conteosArbol[$agK]['PLD']['CURSOS'] ?? 0; ?> cursos
                            </td>
                            <td>
                                <?php echo $conteosArbol[$agK]['ANTICORRUPCION']['DOCUMENTOS'] ?? 0; ?> docs /
                                <?php echo $conteosArbol[$agK]['ANTICORRUPCION']['CURSOS'] ?? 0; ?> cursos
                            </td>
                            <td>
                                <a href="?agencia=<?php echo urlencode($agK); ?>&rama=PLD&sub=DOCUMENTOS" class="btn btn-sm btn-outline-primary rounded-pill">
                                    Abrir Expediente
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php elseif ($agenciaActiva === '_avance'):
            $filtroAgBitacora = trim($_GET['filtro_agencia'] ?? '');
            $cursosFiltrados = array_filter($progresoCursos, function($r) use ($filtroAgBitacora) {
                if ($filtroAgBitacora === '') return true;
                return ($r['agencia_clave'] ?? '') === $filtroAgBitacora;
            });
            $lecturasFiltradas = array_filter($lecturasDocs, function($r) use ($filtroAgBitacora, $agenciasConectadas) {
                if ($filtroAgBitacora === '') return true;
                if (($r['agencia_clave'] ?? '') === $filtroAgBitacora) return true;
                $nomAg = $agenciasConectadas[$filtroAgBitacora]['nombre'] ?? '';
                return $nomAg !== '' && strcasecmp(trim($r['agencia'] ?? ''), trim($nomAg)) === 0;
            });
        ?>
            <!-- VISTA DE BITÁCORA CENTRAL DE CURSOS Y LECTURA DE DOCUMENTOS -->
            <div class="hero-box">
                <div>
                    <h4 class="fw-bold text-primary mb-1"><i class="bi bi-journal-check me-2"></i>Bitácora Central de Compliance por Agencia</h4>
                    <p class="text-secondary mb-0 small">Control de quién realizó cada curso, tiempo empleado y lectura completa de documentos en cada portal de agencia.</p>
                </div>
                <form method="GET" class="d-flex align-items-center gap-2 m-0">
                    <input type="hidden" name="agencia" value="_avance">
                    <select name="filtro_agencia" class="form-select form-select-sm" style="min-width:220px;" onchange="this.form.submit()">
                        <option value="">Todas las agencias</option>
                        <?php foreach ($agenciasConectadas as $agK => $agV): ?>
                            <option value="<?php echo htmlspecialchars($agK); ?>" <?php echo $filtroAgBitacora === $agK ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($agV['nombre']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <!-- 1. BITÁCORA DE CURSOS -->
            <h5 class="fw-bold text-dark mb-2"><i class="bi bi-mortarboard-fill text-primary me-2"></i>Bitácora de Cursos Realizados (<?php echo count($cursosFiltrados); ?>)</h5>
            <div class="table-responsive bg-white rounded-3 border shadow-sm mb-4">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr class="text-primary">
                            <th>Fecha</th>
                            <th>Agencia</th>
                            <th>Colaborador</th>
                            <th>Curso</th>
                            <th>Tiempo</th>
                            <th>Calificación</th>
                            <th>Origen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($cursosFiltrados)): ?>
                            <tr><td colspan="7" class="text-center text-secondary py-4">No hay cursos completados para este filtro.</td></tr>
                        <?php else: ?>
                            <?php foreach ($cursosFiltrados as $pr): ?>
                            <tr>
                                <td class="small"><?php echo htmlspecialchars($pr['fecha_completado']); ?></td>
                                <td class="fw-bold text-primary"><?php echo htmlspecialchars($pr['agencia_nombre']); ?></td>
                                <td><?php echo htmlspecialchars($pr['usuario_nombre']); ?> <span class="text-secondary small">(<?php echo htmlspecialchars($pr['usuario_login']); ?>)</span></td>
                                <td><?php echo htmlspecialchars($pr['curso_titulo']); ?></td>
                                <td><span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25"><i class="bi bi-stopwatch me-1"></i><?php echo formatearDuracionCompliance($pr['tiempo_segundos'] ?? 0); ?></span></td>
                                <td><span class="badge bg-success"><?php echo intval($pr['calificacion']); ?>%</span></td>
                                <td class="small text-secondary"><?php echo htmlspecialchars($pr['origen']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- 2. BITÁCORA DE LECTURA DE DOCUMENTOS -->
            <h5 class="fw-bold text-dark mb-2"><i class="bi bi-file-earmark-check-fill text-primary me-2"></i>Bitácora de Lectura de Documentos (<?php echo count($lecturasFiltradas); ?>)</h5>
            <div class="table-responsive bg-white rounded-3 border shadow-sm">
                <table class="table table-striped table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr class="text-primary">
                            <th>Fecha</th>
                            <th>Agencia</th>
                            <th>Colaborador</th>
                            <th>Documento</th>
                            <th>Tiempo de Lectura</th>
                            <th>¿Lo vio todo?</th>
                            <th>Origen</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($lecturasFiltradas)): ?>
                            <tr><td colspan="7" class="text-center text-secondary py-4">No hay lecturas de documentos registradas para este filtro.</td></tr>
                        <?php else: ?>
                            <?php foreach ($lecturasFiltradas as $lec):
                                $vioTodo = intval($lec['vio_completo'] ?? 0) === 1;
                            ?>
                            <tr>
                                <td class="small"><?php echo htmlspecialchars($lec['fecha_lectura']); ?></td>
                                <td class="fw-bold text-primary"><?php echo htmlspecialchars($lec['agencia']); ?></td>
                                <td><?php echo htmlspecialchars($lec['usuario_nombre']); ?> <span class="text-secondary small">(<?php echo htmlspecialchars($lec['usuario_login']); ?>)</span></td>
                                <td><?php echo htmlspecialchars($lec['documento_titulo']); ?></td>
                                <td><span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25"><i class="bi bi-stopwatch me-1"></i><?php echo formatearDuracionCompliance($lec['tiempo_segundos'] ?? 0); ?></span></td>
                                <td>
                                    <?php if ($vioTodo): ?>
                                        <span class="badge bg-success"><i class="bi bi-check2-all me-1"></i>Sí, completo (100%)</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark"><i class="bi bi-eye me-1"></i>Parcial</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-secondary"><?php echo htmlspecialchars($lec['origen']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>
            <!-- VISTA DE CONTENIDO DEL NODO SELECCIONADO -->
            <div class="hero-box">
                <div>
                    <div class="text-uppercase small text-primary fw-bold mb-1">
                        COMPLIANCE <i class="bi bi-chevron-right mx-1"></i>
                        AGENCIA: <?php echo htmlspecialchars($agenciaActualInfo['nombre'] ?? $agenciaActiva); ?>
                        <i class="bi bi-chevron-right mx-1"></i>
                        <?php echo $ramaActiva === 'ANTICORRUPCION' ? 'ANTICORRUPCIÓN' : 'PLD'; ?>
                        <i class="bi bi-chevron-right mx-1"></i>
                        <?php echo $subActiva; ?>
                    </div>
                    <h3 class="fw-bold text-dark mb-1">
                        <?php echo $subActiva === 'CURSOS' ? 'Cursos de Capacitación' : 'Documentos, Formatos y Políticas'; ?>
                        (<?php echo $ramaActiva === 'ANTICORRUPCION' ? 'Anticorrupción' : 'PLD'; ?>)
                    </h3>
                    <div class="small text-secondary">
                        Dominio conectado: <code class="text-primary"><?php echo htmlspecialchars($agenciaActualInfo['subdominio'] ?? 'No configurado'); ?></code>
                        · Solo visible para esta agencia (lectura y cursos).
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="?agencia=_avance&filtro_agencia=<?php echo urlencode($agenciaActiva); ?>" class="btn btn-outline-primary rounded-pill px-3">
                        <i class="bi bi-journal-check me-1"></i> Bitácora de esta Agencia
                    </a>
                    <?php if ($puedeCrear): ?>
                    <a href="?agencia=_subir&pre_agencia=<?php echo urlencode($agenciaActiva); ?>&pre_rama=<?php echo urlencode($ramaActiva); ?>&pre_sub=<?php echo urlencode($subActiva); ?>" class="btn btn-blue rounded-pill px-4">
                        <i class="bi bi-plus-lg me-1"></i> Subir a <?php echo htmlspecialchars($agenciaActualInfo['nombre'] ?? ''); ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($itemsVista)): ?>
                <div class="text-center py-5 bg-white border border-primary border-opacity-25 rounded-4 shadow-sm">
                    <i class="bi bi-folder2-open display-4 text-primary opacity-50"></i>
                    <h5 class="mt-3 text-dark fw-bold">No hay <?php echo strtolower($subActiva); ?> en esta sección</h5>
                    <p class="text-secondary small mb-3">
                        Sube formatos, políticas, documentos o cursos para <strong><?php echo htmlspecialchars($agenciaActualInfo['nombre'] ?? ''); ?></strong>.
                    </p>
                    <?php if ($puedeCrear): ?>
                    <a href="?agencia=_subir&pre_agencia=<?php echo urlencode($agenciaActiva); ?>&pre_rama=<?php echo urlencode($ramaActiva); ?>&pre_sub=<?php echo urlencode($subActiva); ?>" class="btn btn-outline-primary btn-sm rounded-pill px-4">
                        <i class="bi bi-cloud-upload me-1"></i> Subir primer elemento
                    </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($itemsVista as $item):
                        $streamUrl = 'api_compliance.php?action=stream_archivo&id=' . intval($item['id']);
                    ?>
                    <div class="col-md-6 col-xl-4">
                        <div class="item-card">
                            <div>
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="badge-tipo bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25">
                                        <?php echo htmlspecialchars(strtoupper($item['tipo'])); ?>
                                    </span>
                                    <span class="small text-secondary fw-bold"><?php echo htmlspecialchars($item['codigo'] ?? ''); ?></span>
                                </div>
                                <h5 class="fw-bold text-dark mb-2"><?php echo htmlspecialchars($item['titulo']); ?></h5>
                                <p class="small text-secondary mb-3"><?php echo htmlspecialchars($item['descripcion'] ?? ''); ?></p>
                                <div class="d-flex flex-wrap gap-2 small text-secondary mb-3">
                                    <span><i class="bi bi-tag me-1"></i>v<?php echo htmlspecialchars($item['version'] ?? '1.0'); ?></span>
                                    <?php if (!empty($item['archivo_tamano']) && $item['archivo_tamano'] !== '0 KB'): ?>
                                        <span><i class="bi bi-hdd me-1"></i><?php echo htmlspecialchars($item['archivo_tamano']); ?></span>
                                    <?php endif; ?>
                                    <?php if ($subActiva === 'CURSOS' && intval($item['duracion_minutos'] ?? 0) > 0): ?>
                                        <span class="text-primary fw-semibold"><i class="bi bi-clock me-1"></i><?php echo intval($item['duracion_minutos']); ?> min</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="d-flex gap-2 pt-2 border-top border-light-subtle">
                                <?php if (!empty($item['archivo_url'])): ?>
                                    <a href="<?php echo $streamUrl; ?>" target="_blank" class="btn btn-sm btn-outline-primary flex-grow-1">
                                        <i class="bi bi-eye me-1"></i> Ver
                                    </a>
                                    <a href="<?php echo $streamUrl; ?>" download class="btn btn-sm btn-blue">
                                        <i class="bi bi-download"></i>
                                    </a>
                                <?php endif; ?>
                                <?php if (!empty($item['curso_url'])):
                                    $vidHref = (strpos($item['curso_url'], 'http') === 0) ? $item['curso_url'] : ('api_compliance.php?action=stream_archivo&id=' . intval($item['id']) . '&campo=video');
                                ?>
                                    <a href="<?php echo htmlspecialchars($vidHref); ?>" target="_blank" class="btn btn-sm btn-outline-primary flex-grow-1">
                                        <i class="bi bi-play-circle me-1"></i> Ver Video / Curso
                                    </a>
                                <?php endif; ?>
                                <?php if ($puedeEliminar): ?>
                                    <form method="POST" onsubmit="return confirm('¿Eliminar este elemento de Compliance?');" class="m-0">
                                        <input type="hidden" name="accion" value="eliminar_documento">
                                        <input type="hidden" name="documento_id" value="<?php echo intval($item['id']); ?>">
                                        <input type="hidden" name="agencia_activa_nav" value="<?php echo htmlspecialchars($agenciaActiva); ?>">
                                        <input type="hidden" name="rama_activa_nav" value="<?php echo htmlspecialchars($ramaActiva); ?>">
                                        <input type="hidden" name="sub_activa_nav" value="<?php echo htmlspecialchars($subActiva); ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Eliminar">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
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
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    if (document.getElementById('modalSubseccion')) {
        toggleCamposCurso();
        actualizarTextoAgenciasDestino();
    }
});

function toggleCamposCurso() {
    const sub = document.getElementById('modalSubseccion').value;
    const bloque = document.getElementById('bloqueCursoCampos');
    const tipo = document.getElementById('modalTipo');
    const lbl = document.getElementById('lblArchivoPrincipal');
    if (sub === 'CURSOS') {
        bloque.classList.remove('d-none');
        tipo.value = 'curso';
        if (lbl) lbl.textContent = 'Presentación o Material PDF (PPT, PPTX, PDF)';
    } else {
        bloque.classList.add('d-none');
        if (tipo.value === 'curso') tipo.value = 'documento';
        if (lbl) lbl.textContent = 'Archivo (PDF, Word, Excel, PPT, Imagen)';
    }
}

function crearFilaOpcionHtml(idx, num, checked) {
    const clsBtn = checked ? 'btn-success text-white' : 'btn-outline-secondary';
    const txtBtn = checked ? '<i class="bi bi-check-circle-fill me-1"></i>Correcta' : 'Marcar correcta';
    return `
        <div class="d-flex align-items-center gap-2 opcion-row">
            <label class="btn btn-sm ${clsBtn} rounded-pill px-3 py-1 d-flex align-items-center gap-1 m-0 flex-shrink-0 lbl-correcta-pill" style="cursor:pointer; font-size:0.75rem;">
                <input class="d-none" type="radio" name="correcta_${idx}" value="${num}" ${checked ? 'checked' : ''} onchange="actualizarEstilosCorrecta(${idx})">
                <span class="txt-correcta-pill">${txtBtn}</span>
            </label>
            <input type="text" class="form-control form-control-sm opcion-texto" placeholder="Opción ${num + 1}">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="this.closest('.opcion-row').remove()" title="Quitar opción"><i class="bi bi-x"></i></button>
        </div>
    `;
}

function actualizarEstilosCorrecta(idx) {
    document.querySelectorAll(`input[name="correcta_${idx}"]`).forEach(radio => {
        const pill = radio.closest('.lbl-correcta-pill');
        const txt = pill?.querySelector('.txt-correcta-pill');
        if (!pill || !txt) return;
        if (radio.checked) {
            pill.classList.remove('btn-outline-secondary');
            pill.classList.add('btn-success', 'text-white');
            txt.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Correcta';
        } else {
            pill.classList.remove('btn-success', 'text-white');
            pill.classList.add('btn-outline-secondary');
            txt.textContent = 'Marcar correcta';
        }
    });
}

let pregCounter = 0;
function agregarPreguntaForm() {
    const cont = document.getElementById('builderPreguntasContainer');
    if (!cont) return;
    const idx = pregCounter++;
    const div = document.createElement('div');
    div.className = 'card border border-primary border-opacity-25 bg-white p-3 pregunta-builder-card';
    div.dataset.idx = idx;
    div.innerHTML = `
        <div class="d-flex gap-2 align-items-center mb-2">
            <input type="text" class="form-control form-control-sm fw-semibold preg-texto" placeholder="Escribe la pregunta (estilo Google Forms)...">
            <select class="form-select form-select-sm preg-tipo" style="width:170px;" onchange="cambiarTipoPreguntaForm(this)">
                <option value="opcion_multiple">Opción múltiple</option>
                <option value="verdadero_falso">Verdadero / Falso</option>
                <option value="respuesta_corta">Respuesta corta</option>
            </select>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('.pregunta-builder-card').remove()" title="Eliminar pregunta">
                <i class="bi bi-trash"></i>
            </button>
        </div>
        <div class="preg-opciones-box">
            <div class="small fw-semibold text-success mb-2"><i class="bi bi-check2-circle me-1"></i>Decide cuál es la respuesta correcta:</div>
            <div class="d-flex flex-column gap-2 opciones-lista">
                ${crearFilaOpcionHtml(idx, 0, true)}
                ${crearFilaOpcionHtml(idx, 1, false)}
            </div>
            <button type="button" class="btn btn-link btn-sm text-primary p-0 mt-2 text-decoration-none fw-semibold" onclick="agregarOpcionPregunta(this, ${idx})">
                <i class="bi bi-plus-circle me-1"></i>Agregar opción
            </button>
        </div>
    `;
    cont.appendChild(div);
}

function agregarOpcionPregunta(btn, idx) {
    const box = btn.closest('.preg-opciones-box').querySelector('.opciones-lista');
    const count = box.querySelectorAll('.opcion-row').length;
    box.insertAdjacentHTML('beforeend', crearFilaOpcionHtml(idx, count, false));
}

function cambiarTipoPreguntaForm(sel) {
    const card = sel.closest('.pregunta-builder-card');
    const idx = card.dataset.idx;
    const box = card.querySelector('.preg-opciones-box');
    const tipo = sel.value;
    if (tipo === 'respuesta_corta') {
        box.innerHTML = '<div class="text-muted small fst-italic">El colaborador escribirá una respuesta abierta en este campo.</div>';
    } else if (tipo === 'verdadero_falso') {
        box.innerHTML = `
            <div class="small fw-semibold text-success mb-2"><i class="bi bi-check2-circle me-1"></i>Decide cuál es la respuesta correcta:</div>
            <div class="d-flex gap-3 align-items-center small">
                <label class="d-flex align-items-center gap-1 fw-semibold"><input type="radio" name="correcta_${idx}" value="0" checked> Verdadero (Correcta)</label>
                <label class="d-flex align-items-center gap-1 fw-semibold"><input type="radio" name="correcta_${idx}" value="1"> Falso (Correcta)</label>
            </div>
        `;
    } else {
        box.innerHTML = `
            <div class="small fw-semibold text-success mb-2"><i class="bi bi-check2-circle me-1"></i>Decide cuál es la respuesta correcta:</div>
            <div class="d-flex flex-column gap-2 opciones-lista">
                ${crearFilaOpcionHtml(idx, 0, true)}
                ${crearFilaOpcionHtml(idx, 1, false)}
            </div>
            <button type="button" class="btn btn-link btn-sm text-primary p-0 mt-2 text-decoration-none fw-semibold" onclick="agregarOpcionPregunta(this, ${idx})">
                <i class="bi bi-plus-circle me-1"></i>Agregar opción
            </button>
        `;
    }
}

function serializarPreguntasForm() {
    const input = document.getElementById('cursoContenidoJsonInput');
    if (!input) return;
    const preguntas = [];
    document.querySelectorAll('.pregunta-builder-card').forEach(card => {
        const texto = (card.querySelector('.preg-texto')?.value || '').trim();
        if (!texto) return;
        const tipo = card.querySelector('.preg-tipo')?.value || 'opcion_multiple';
        if (tipo === 'respuesta_corta') {
            preguntas.push({ tipo, pregunta: texto, opciones: [], correcta: null });
        } else if (tipo === 'verdadero_falso') {
            const checked = card.querySelector('input[type="radio"]:checked');
            preguntas.push({ tipo, pregunta: texto, opciones: ['Verdadero', 'Falso'], correcta: checked ? parseInt(checked.value, 10) : 0 });
        } else {
            const opciones = [];
            let correcta = 0;
            card.querySelectorAll('.opcion-row').forEach((row, i) => {
                const opTxt = (row.querySelector('.opcion-texto')?.value || '').trim();
                const radio = row.querySelector('input[type="radio"]');
                if (opTxt) {
                    if (radio && radio.checked) correcta = opciones.length;
                    opciones.push(opTxt);
                }
            });
            if (opciones.length > 0) {
                preguntas.push({ tipo, pregunta: texto, opciones, correcta });
            }
        }
    });
    input.value = preguntas.length > 0 ? JSON.stringify(preguntas) : '';
}

function toggleTodasAgencias(marcar) {
    document.querySelectorAll('.chk-agencia-dest').forEach(c => {
        c.checked = marcar;
    });
    actualizarTextoAgenciasDestino();
}

function actualizarTextoAgenciasDestino() {
    const chks = Array.from(document.querySelectorAll('.chk-agencia-dest'));
    const seleccionados = chks.filter(c => c.checked);
    const chkTodas = document.getElementById('chkTodasAgencias');
    const lbl = document.getElementById('lblAgenciasSeleccionadas');
    if (chkTodas) {
        chkTodas.checked = (chks.length > 0 && seleccionados.length === chks.length);
    }
    if (!lbl) return;
    if (seleccionados.length === 0) {
        lbl.textContent = 'Seleccionar agencia(s)...';
    } else if (seleccionados.length === chks.length && chks.length > 1) {
        lbl.textContent = `Todas las agencias (${seleccionados.length})`;
    } else if (seleccionados.length === 1) {
        lbl.textContent = seleccionados[0].dataset.nombre || seleccionados[0].value;
    } else {
        lbl.textContent = `${seleccionados.length} agencias seleccionadas`;
    }
}

function abrirModalSubir(agencia, rama, sub) {
    const chks = document.querySelectorAll('.chk-agencia-dest');
    chks.forEach(c => {
        c.checked = agencia ? (c.value === agencia) : false;
    });
    actualizarTextoAgenciasDestino();
    if (rama) document.getElementById('modalRama').value = rama;
    if (sub) document.getElementById('modalSubseccion').value = sub;
    toggleCamposCurso();
    const m = new bootstrap.Modal(document.getElementById('modalSubirCompliance'));
    m.show();
}

function togglePausaGaleria() {
    const track = document.getElementById('galeriaTrack');
    const btn = document.getElementById('btnToggleGaleria');
    if (!track || !btn) return;
    track.classList.toggle('paused');
    if (track.classList.contains('paused')) {
        btn.innerHTML = '<i class="bi bi-play-fill me-1"></i> Reanudar Galería';
    } else {
        btn.innerHTML = '<i class="bi bi-pause-fill me-1"></i> Pausar Galería';
    }
}

function filtrarAgenciasNivel3(q) {
    const filtro = (q || '').toLowerCase().trim();
    document.querySelectorAll('.card-agencia-n3').forEach(card => {
        const nom = card.getAttribute('data-nombre') || '';
        card.style.display = (filtro === '' || nom.includes(filtro)) ? '' : 'none';
    });
}

function filtrarGridAgencias(q) {
    const filtro = (q || '').toLowerCase().trim();
    const viewport = document.getElementById('galeriaViewport');
    const track = document.getElementById('galeriaTrack');
    const buscando = (filtro !== '');

    if (viewport && track) {
        if (buscando) {
            viewport.classList.add('search-mode');
            track.classList.add('search-mode');
        } else {
            viewport.classList.remove('search-mode');
            track.classList.remove('search-mode');
        }
    }

    document.querySelectorAll('.expediente-card').forEach(card => {
        const nom = card.getAttribute('data-nombre') || '';
        const esDup = card.getAttribute('data-dup') === '1';
        if (!buscando) {
            card.style.display = '';
        } else {
            card.style.display = (!esDup && nom.includes(filtro)) ? '' : 'none';
        }
    });
}
</script>
</body>
</html>
