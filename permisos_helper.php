<?php
// Helper de Permisos y Control de Acceso Granular (RBAC)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Auto-Instala o asegura la existencia de las tablas de permisos dinámicos en MySQL
 */
function asegurarTablasPermisos($pdo) {
    if (!$pdo) return;

    try {
        $driver = '';
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $ed) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS usuarios (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              usuario VARCHAR(50) NOT NULL UNIQUE,
              nombre VARCHAR(100) NOT NULL,
              email VARCHAR(100) NOT NULL UNIQUE,
              password VARCHAR(255) NOT NULL,
              agencia VARCHAR(100) DEFAULT 'VW Divol La Villa',
              rol VARCHAR(20) DEFAULT 'Admin',
              activo INTEGER DEFAULT 1,
              areas_tickets VARCHAR(255) DEFAULT 'TODOS',
              creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS modulos (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              clave VARCHAR(50) NOT NULL UNIQUE,
              nombre VARCHAR(100) NOT NULL,
              descripcion TEXT,
              icono VARCHAR(50) DEFAULT 'bi-app-indicator',
              orden INTEGER DEFAULT 0,
              estatus INTEGER DEFAULT 1,
              creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS usuario_permisos (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              usuario_id INTEGER NOT NULL,
              modulo_clave VARCHAR(50) NOT NULL,
              puede_ver INTEGER DEFAULT 0,
              puede_crear INTEGER DEFAULT 0,
              puede_editar INTEGER DEFAULT 0,
              puede_eliminar INTEGER DEFAULT 0,
              puede_exportar INTEGER DEFAULT 0,
              actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
              UNIQUE (usuario_id, modulo_clave)
            );");
        } else {
            // 1. Tabla usuarios MySQL
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS `usuarios` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `usuario` VARCHAR(50) NOT NULL UNIQUE,
              `nombre` VARCHAR(100) NOT NULL,
              `email` VARCHAR(100) NOT NULL UNIQUE,
              `password` VARCHAR(255) NOT NULL,
              `agencia` VARCHAR(100) DEFAULT 'VW Divol La Villa',
              `rol` ENUM('SuperAdmin', 'Admin', 'Usuario') DEFAULT 'Admin',
              `activo` TINYINT(1) DEFAULT 1,
              `areas_tickets` VARCHAR(255) DEFAULT 'TODOS',
              `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            // 2. Tabla modulos MySQL
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS `modulos` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `clave` VARCHAR(50) NOT NULL UNIQUE,
              `nombre` VARCHAR(100) NOT NULL,
              `descripcion` TEXT,
              `icono` VARCHAR(50) DEFAULT 'bi-app-indicator',
              `orden` INT DEFAULT 0,
              `estatus` TINYINT(1) DEFAULT 1,
              `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            // 3. Tabla usuario_permisos MySQL
            $pdo->exec("
            CREATE TABLE IF NOT EXISTS `usuario_permisos` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `usuario_id` INT NOT NULL,
              `modulo_clave` VARCHAR(50) NOT NULL,
              `puede_ver` TINYINT(1) DEFAULT 0,
              `puede_crear` TINYINT(1) DEFAULT 0,
              `puede_editar` TINYINT(1) DEFAULT 0,
              `puede_eliminar` TINYINT(1) DEFAULT 0,
              `puede_exportar` TINYINT(1) DEFAULT 0,
              `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY `uq_usuario_modulo` (`usuario_id`, `modulo_clave`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        }

        // Asegurar columna areas_tickets en usuarios existentes
        try {
            $pdo->exec("ALTER TABLE usuarios ADD COLUMN areas_tickets VARCHAR(255) DEFAULT 'TODOS'");
        } catch (Throwable $eAlter) {}

        // Migración transparente si existía 'agencias'
        try {
            $pdo->exec("UPDATE modulos SET clave = 'agencia', nombre = 'Datos de la Agencia', icono = 'bi-building' WHERE clave = 'agencias'");
            $pdo->exec("UPDATE usuario_permisos SET modulo_clave = 'agencia' WHERE modulo_clave = 'agencias'");
        } catch (Throwable $tMig) {}

        // 4. Sembrado Inicial de Módulos (Catálogo completo de módulos del portal)
        $modulosBase = [
            ['agencia',          'Datos de la Agencia',                'Ficha oficial de la sucursal, datos de la agencia y encargado de sistemas', 'bi-building',               1, 1],
            ['usuarios',         'Gestión de Usuarios',                'Administración de usuarios, roles y permisos del portal',                   'bi-people-fill',          2, 1],
            ['equipos',          'Inventario de Equipos',              'Control de PCs, laptops, servidores e impresoras',                          'bi-display',              3, 1],
            ['infraestructura',   'Infraestructura (SITE / IDF)',       'Control de racks, switches y cableado estructurado',                        'bi-hdd-rack',             4, 1],
            ['politicas',        'Políticas Corporativas',             'Políticas institucionales, reglamentos y normativas en visor blindado',     'bi-file-earmark-lock2-fill', 5, 1],
            ['compliance',       'Compliance',                         'Formatos oficiales, manuales operativos y avisos institucionales',          'bi-journal-check',        6, 1],
            ['tickets',          'Tickets Soporte Dirección Sistemas', 'Recepción y seguimiento de tickets para las áreas de Sistemas',            'bi-ticket-detailed-fill', 7, 1],
            ['directorio',       'Directorio',                         'Directorio oficial de colaboradores, correos y extensiones',                'bi-telephone-inbound-fill', 8, 1],
            ['reportes_agencia', 'Reportes Agencia',                   'Reportes de la base de datos del servidor local / DMS de la agencia',       'bi-bar-chart-line-fill', 9, 1],
            ['ordenes_servicio', 'Órdenes de Servicio',               'Resumen de órdenes abiertas, cerradas y montos acumulados',                 'bi-file-earmark-bar-graph', 10, 1],
            ['celulares',        'Inventario de Celulares',            'Control de equipos móviles y líneas corporativas',                          'bi-phone-fill',              11, 1],
            ['licencias',        'Licencias de Software',             'Matriz de licenciamiento corporativo y vencimientos',                        'bi-key-fill',                12, 1],
            ['respaldos',        'Monitoreo de Respaldos (NAS)',      'Monitoreo en tiempo real de respaldos en NAS locales con semáforo y auditoría', 'bi-cloud-arrow-up-fill',    13, 1],
            ['auditoria_interna', 'Auditoría Interna',                 'Gestión de infraestructura, responsivas, mantenimientos y seguridad de la información (GDS/GRP)', 'bi-shield-check', 14, 1]
        ];

        foreach ($modulosBase as $m) {
            $stmtCheck = $pdo->prepare("SELECT id FROM modulos WHERE clave = ?");
            $stmtCheck->execute([$m[0]]);
            if ($stmtCheck->fetch()) {
                $stmtUpd = $pdo->prepare("UPDATE modulos SET nombre=?, descripcion=?, icono=?, orden=?, estatus=1 WHERE clave=?");
                $stmtUpd->execute([$m[1], $m[2], $m[3], $m[4], $m[0]]);
            } else {
                $stmtIns = $pdo->prepare("INSERT INTO modulos (clave, nombre, descripcion, icono, orden, estatus) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$m[0], $m[1], $m[2], $m[3], $m[4], $m[5]]);
            }
        }

        asegurarTablasReportesAgencia($pdo);
        asegurarTablasRespaldos($pdo);
        asegurarTablasAuditoriaInterna($pdo);
    } catch (Throwable $e) {
        // Evitar interrumpir flujo si falla parcialmente
    }
}

/**
 * Obtiene el catálogo oficial de módulos del sistema, garantizando datos siempre.
 */
function obtenerCatalogoModulos($pdo = null) {
    if ($pdo) {
        try {
            $stmt = $pdo->query("SELECT * FROM modulos WHERE estatus = 1 ORDER BY orden ASC");
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if (!empty($rows)) {
                return $rows;
            }
        } catch (Throwable $e) {}
    }
    return [
        ['clave' => 'agencia',          'nombre' => 'Datos de la Agencia',                'descripcion' => 'Ficha oficial de la sucursal, datos de la agencia y encargado de sistemas', 'icono' => 'bi-building',               'orden' => 1, 'estatus' => 1],
        ['clave' => 'usuarios',         'nombre' => 'Gestión de Usuarios',                'descripcion' => 'Administración de usuarios, roles y permisos del portal',                   'icono' => 'bi-people-fill',          'orden' => 2, 'estatus' => 1],
        ['clave' => 'equipos',          'nombre' => 'Inventario de Equipos',              'descripcion' => 'Control de PCs, laptops, servidores e impresoras',                          'icono' => 'bi-display',              'orden' => 3, 'estatus' => 1],
        ['clave' => 'infraestructura',   'nombre' => 'Infraestructura (SITE / IDF)',       'descripcion' => 'Control de racks, switches y cableado estructurado',                        'icono' => 'bi-hdd-rack',             'orden' => 4, 'estatus' => 1],
        ['clave' => 'politicas',        'nombre' => 'Políticas Corporativas',             'descripcion' => 'Políticas institucionales, reglamentos y normativas en visor blindado',     'icono' => 'bi-file-earmark-lock2-fill', 'orden' => 5, 'estatus' => 1],
        ['clave' => 'compliance',       'nombre' => 'Compliance',                         'descripcion' => 'Formatos oficiales, manuales operativos y avisos institucionales',          'icono' => 'bi-journal-check',        'orden' => 6, 'estatus' => 1],
        ['clave' => 'tickets',          'nombre' => 'Tickets Soporte Dirección Sistemas', 'descripcion' => 'Recepción y seguimiento de tickets para las áreas de Sistemas',            'icono' => 'bi-ticket-detailed-fill', 'orden' => 7, 'estatus' => 1],
        ['clave' => 'directorio',       'nombre' => 'Directorio',                         'descripcion' => 'Directorio oficial de colaboradores, correos y extensiones',                'icono' => 'bi-telephone-inbound-fill', 'orden' => 8, 'estatus' => 1],
        ['clave' => 'reportes_agencia', 'nombre' => 'Reportes Agencia',                   'descripcion' => 'Reportes de la base de datos del servidor local / DMS de la agencia',       'icono' => 'bi-bar-chart-line-fill', 'orden' => 9, 'estatus' => 1],
        ['clave' => 'ordenes_servicio', 'nombre' => 'Órdenes de Servicio',               'descripcion' => 'Resumen de órdenes abiertas, cerradas y montos acumulados',                 'icono' => 'bi-file-earmark-bar-graph', 'orden' => 10, 'estatus' => 1],
        ['clave' => 'celulares',        'nombre' => 'Inventario de Celulares',            'descripcion' => 'Control de equipos móviles y líneas corporativas',                          'icono' => 'bi-phone-fill',              'orden' => 11, 'estatus' => 1],
        ['clave' => 'licencias',        'nombre' => 'Licencias de Software',             'descripcion' => 'Matriz de licenciamiento corporativo y vencimientos',                        'icono' => 'bi-key-fill',                'orden' => 12, 'estatus' => 1],
        ['clave' => 'respaldos',        'nombre' => 'Monitoreo de Respaldos (NAS)',      'descripcion' => 'Monitoreo en tiempo real de respaldos en NAS locales con semáforo y auditoría', 'icono' => 'bi-cloud-arrow-up-fill',    'orden' => 13, 'estatus' => 1],
        ['clave' => 'auditoria_interna', 'nombre' => 'Auditoría Interna',                 'descripcion' => 'Gestión de infraestructura, responsivas, mantenimientos y seguridad de la información (GDS/GRP)', 'icono' => 'bi-shield-check', 'orden' => 14, 'estatus' => 1]
    ];
}

/**
 * Carga los permisos del usuario en la sesión desde la base de datos
 */
function cargarPermisosSesion($pdo, $usuario_id) {
    if (!$pdo || !$usuario_id) return;

    try {
        // Cargar datos de perfil, rol y áreas autorizadas de tickets
        $stmtU = $pdo->prepare("SELECT usuario, nombre, email, rol, agencia, areas_tickets FROM usuarios WHERE id = ?");
        $stmtU->execute([$usuario_id]);
        $uInfo = $stmtU->fetch(PDO::FETCH_ASSOC);
        if ($uInfo) {
            if (!empty($uInfo['usuario'])) $_SESSION['usuario_login'] = $uInfo['usuario'];
            if (!empty($uInfo['nombre']))  $_SESSION['usuario_nombre'] = $uInfo['nombre'];
            if (!empty($uInfo['email']))   $_SESSION['usuario_email']  = $uInfo['email'];
            if (!empty($uInfo['agencia'])) $_SESSION['agencia']        = $uInfo['agencia'];
            $_SESSION['usuario_rol'] = $uInfo['rol'] ?? ($_SESSION['usuario_rol'] ?? 'Usuario');
            $_SESSION['areas_tickets'] = $uInfo['areas_tickets'] ?? 'TODOS';
        }

        $stmt = $pdo->prepare("
            SELECT modulo_clave, puede_ver, puede_crear, puede_editar, puede_eliminar, puede_exportar 
            FROM usuario_permisos 
            WHERE usuario_id = ?
        ");
        $stmt->execute([$usuario_id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $_SESSION['permisos'] = [];
        foreach ($rows as $row) {
            $pData = [
                'puede_ver'      => (int)$row['puede_ver'],
                'puede_crear'    => (int)$row['puede_crear'],
                'puede_editar'   => (int)$row['puede_editar'],
                'puede_eliminar' => (int)$row['puede_eliminar'],
                'puede_exportar' => (int)$row['puede_exportar']
            ];
            $_SESSION['permisos'][$row['modulo_clave']] = $pData;

            // Aliasing transparente para compatibilidad bidireccional agencia / agencias
            if ($row['modulo_clave'] === 'agencia') {
                $_SESSION['permisos']['agencias'] = $pData;
            } elseif ($row['modulo_clave'] === 'agencias') {
                $_SESSION['permisos']['agencia'] = $pData;
            }
        }
    } catch (Throwable $e) {
        // En caso de que las tablas aún no existan, auto-crearlas
        asegurarTablasPermisos($pdo);
        $_SESSION['permisos'] = [];
    }
}

/**
 * Verifica si el usuario actual tiene un permiso específico sobre un módulo
 */
function tienePermiso($modulo_clave, $accion = 'puede_ver') {
    // Si no hay sesión iniciada, denegar
    if (!isset($_SESSION['usuario_id'])) {
        return false;
    }

    $rol = strtolower($_SESSION['usuario_rol'] ?? $_SESSION['rol'] ?? 'usuario');

    // SuperAdmin tiene acceso total a todos los módulos
    if ($rol === 'superadmin') {
        return true;
    }

    // Normalizar claves si es necesario (ej: agencia / agencias)
    $claves = [$modulo_clave];
    if ($modulo_clave === 'agencia') $claves[] = 'agencias';
    if ($modulo_clave === 'agencias') $claves[] = 'agencia';

    // Verificar en la matriz de permisos de la sesión
    $permisos = $_SESSION['permisos'] ?? [];
    foreach ($claves as $k) {
        if (isset($permisos[$k])) {
            return !empty($permisos[$k][$accion]);
        }
    }

    // Si es Admin pero aún no tiene configuración explícita guardada
    if ($rol === 'admin') {
        return true;
    }

    // Si es Usuario y no tiene el permiso explícito: DENEGADO
    return false;
}

/**
 * Exige un permiso o bloquea la ejecución con mensaje de Acceso Denegado (403)
 */
function requerirPermiso($modulo_clave, $accion = 'puede_ver') {
    if (!tienePermiso($modulo_clave, $accion)) {
        header("HTTP/1.1 403 Forbidden");
        echo '<!DOCTYPE html>
        <html lang="es">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Acceso Restringido - 403 Forbidden</title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
            <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
            <style>
                body {
                    background-color: #040d1a;
                    background-image: radial-gradient(#0b223e 1px, transparent 1px);
                    background-size: 28px 28px;
                    color: #ffffff;
                    font-family: \'Segoe UI\', system-ui, sans-serif;
                    min-height: 100vh;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    padding: 20px;
                }
                .error-card {
                    background: #0a192e;
                    border: 1px solid rgba(239, 68, 68, 0.4);
                    border-radius: 24px;
                    padding: 45px 35px;
                    max-width: 520px;
                    text-align: center;
                    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.7);
                }
            </style>
        </head>
        <body>
            <div class="error-card">
                <div class="mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger bg-opacity-15 text-danger p-3" style="width: 86px; height: 86px; font-size: 2.8rem;">
                        <i class="bi bi-shield-lock-fill"></i>
                    </span>
                </div>
                <h3 class="fw-bold text-white mb-2">Acceso No Autorizado (403)</h3>
                <div class="badge bg-danger bg-opacity-25 text-danger border border-danger px-3 py-1 mb-3">Módulo: ' . htmlspecialchars($modulo_clave) . '</div>
                <p class="text-secondary small mb-4">
                    Tu usuario no tiene permisos asignados para ver o utilizar este módulo. Si requieres acceso para tus funciones, solicita la autorización al <strong>Administrador de Sistemas</strong> en Gestión de Usuarios.
                </p>
                <div class="d-grid gap-2">
                    <a href="menu.php" class="btn btn-primary rounded-3 py-2 fw-semibold">
                        <i class="bi bi-arrow-left me-2"></i>Volver al Menú Principal
                    </a>
                    <a href="logout.php" class="btn btn-outline-secondary rounded-3 py-2 text-white">
                        <i class="bi bi-box-arrow-right me-2"></i>Cerrar Sesión
                    </a>
                </div>
            </div>
        </body>
        </html>';
        exit();
    }
}

/**
 * Asegura la existencia de la tabla tickets_soporte
 */
function asegurarTablaTickets($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tickets_soporte (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    folio TEXT,
                    area_sistemas TEXT NOT NULL,
                    titulo TEXT NOT NULL,
                    descripcion TEXT NOT NULL,
                    prioridad TEXT DEFAULT 'Media',
                    estado TEXT DEFAULT 'Abierto',
                    solicitante_id INTEGER,
                    solicitante_usuario TEXT,
                    solicitante_nombre TEXT,
                    solicitante_email TEXT,
                    solicitante_agencia TEXT,
                    asignado_a TEXT,
                    archivo_adjunto TEXT,
                    notas_resolucion TEXT,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `tickets_soporte` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `folio` VARCHAR(50),
                    `area_sistemas` VARCHAR(100) NOT NULL,
                    `titulo` VARCHAR(255) NOT NULL,
                    `descripcion` TEXT NOT NULL,
                    `prioridad` VARCHAR(50) DEFAULT 'Media',
                    `estado` VARCHAR(50) DEFAULT 'Abierto',
                    `solicitante_id` INT NULL,
                    `solicitante_usuario` VARCHAR(100) NULL,
                    `solicitante_nombre` VARCHAR(150),
                    `solicitante_email` VARCHAR(150),
                    `solicitante_agencia` VARCHAR(100),
                    `asignado_a` VARCHAR(150),
                    `archivo_adjunto` VARCHAR(255),
                    `notas_resolucion` TEXT,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}

        // Migración automática de columna solicitante_usuario
        try {
            $pdo->exec("ALTER TABLE tickets_soporte ADD COLUMN solicitante_usuario VARCHAR(100) NULL;");
        } catch (Throwable $eAlt) {}

        // Migración automática de columna evidencia_resolucion
        try {
            $pdo->exec("ALTER TABLE tickets_soporte ADD COLUMN evidencia_resolucion VARCHAR(255) NULL;");
        } catch (Throwable $eAlt2) {}

        // Migración automática de columnas para Reporte de Servicio y Firma Digital (Infraestructura)
        $columnasReporte = [
            'requiere_firma_reporte'      => "TINYINT(1) DEFAULT 0",
            'reporte_orden_no'            => "VARCHAR(50) NULL",
            'reporte_problema'            => "TEXT NULL",
            'reporte_trabajo_solicitado'  => "TEXT NULL",
            'reporte_observaciones'       => "TEXT NULL",
            'reporte_trabajos_realizados' => "TEXT NULL",
            'reporte_tecnico_nombre'      => "VARCHAR(150) NULL",
            'reporte_firmado'             => "TINYINT(1) DEFAULT 0",
            'reporte_firma_digital'       => ($driver === 'sqlite' ? "TEXT NULL" : "MEDIUMTEXT NULL"),
            'reporte_firmado_por'         => "VARCHAR(150) NULL",
            'reporte_firmado_en'          => "DATETIME NULL"
        ];
        foreach ($columnasReporte as $col => $tipoCol) {
            try {
                $pdo->exec("ALTER TABLE tickets_soporte ADD COLUMN `{$col}` {$tipoCol};");
            } catch (Throwable $eCol) {
                try {
                    $pdo->exec("ALTER TABLE tickets_soporte ADD COLUMN {$col} {$tipoCol};");
                } catch (Throwable $eCol2) {}
            }
        }

        // Tabla de mensajes / contestaciones de chat de soporte
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tickets_mensajes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ticket_id INTEGER NOT NULL,
                    folio TEXT NULL,
                    autor_id INTEGER NULL,
                    autor_usuario TEXT NULL,
                    autor_nombre TEXT NOT NULL,
                    autor_email TEXT NULL,
                    autor_rol TEXT DEFAULT 'usuario',
                    autor_agencia TEXT NULL,
                    mensaje TEXT NOT NULL,
                    archivo_adjunto TEXT NULL,
                    es_nota_interna INTEGER DEFAULT 0,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `tickets_mensajes` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `ticket_id` INT NOT NULL,
                    `folio` VARCHAR(50) NULL,
                    `autor_id` INT NULL,
                    `autor_usuario` VARCHAR(100) NULL,
                    `autor_nombre` VARCHAR(150) NOT NULL,
                    `autor_email` VARCHAR(150) NULL,
                    `autor_rol` VARCHAR(50) DEFAULT 'usuario',
                    `autor_agencia` VARCHAR(100) NULL,
                    `mensaje` TEXT NOT NULL,
                    `archivo_adjunto` VARCHAR(255) NULL,
                    `es_nota_interna` TINYINT(1) DEFAULT 0,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_tk_id` (`ticket_id`),
                    INDEX `idx_folio` (`folio`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `autor_agencia` VARCHAR(100) NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `autor_id` INT NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `autor_usuario` VARCHAR(100) NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `autor_email` VARCHAR(150) NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `es_nota_interna` TINYINT(1) DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `archivo_adjunto` VARCHAR(255) NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE `tickets_mensajes` ADD COLUMN `folio` VARCHAR(50) NULL"); } catch (Throwable $t) {}
    } catch (Throwable $e) {}
}

/**
 * Asegura la existencia de la tabla citas_soporte
 */
function asegurarTablaCitas($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS citas_soporte (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    folio TEXT,
                    ticket_id INTEGER NULL,
                    ticket_folio TEXT NULL,
                    agencia TEXT NOT NULL,
                    area_sistemas TEXT DEFAULT 'INFRAESTRUCTURA',
                    tipo_cita TEXT DEFAULT 'Presencial',
                    asunto TEXT NOT NULL,
                    descripcion TEXT,
                    solicitante_nombre TEXT,
                    solicitante_usuario TEXT,
                    solicitante_email TEXT,
                    tecnico_asignado TEXT,
                    fecha_cita DATE NOT NULL,
                    hora_cita TEXT NOT NULL,
                    estado TEXT DEFAULT 'Programada',
                    notas_atencion TEXT,
                    motivo_reprogramacion TEXT NULL,
                    historial_cambios TEXT NULL,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `citas_soporte` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `folio` VARCHAR(50),
                    `ticket_id` INT NULL,
                    `ticket_folio` VARCHAR(50) NULL,
                    `agencia` VARCHAR(100) NOT NULL,
                    `area_sistemas` VARCHAR(100) DEFAULT 'INFRAESTRUCTURA',
                    `tipo_cita` VARCHAR(50) DEFAULT 'Presencial',
                    `asunto` VARCHAR(255) NOT NULL,
                    `descripcion` TEXT,
                    `solicitante_nombre` VARCHAR(150),
                    `solicitante_usuario` VARCHAR(100),
                    `solicitante_email` VARCHAR(150),
                    `tecnico_asignado` VARCHAR(150),
                    `fecha_cita` DATE NOT NULL,
                    `hora_cita` VARCHAR(20) NOT NULL,
                    `estado` VARCHAR(50) DEFAULT 'Programada',
                    `notas_atencion` TEXT,
                    `motivo_reprogramacion` TEXT NULL,
                    `historial_cambios` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}

        // Auto-migración si la tabla ya existía previamente
        $cols = [];
        try {
            $stmtCols = $pdo->query("PRAGMA table_info(citas_soporte)");
            if ($stmtCols) {
                while ($r = $stmtCols->fetch(PDO::FETCH_ASSOC)) {
                    $cols[] = strtolower($r['name'] ?? '');
                }
            }
        } catch (Throwable $eColsSqlite) {
            try {
                $stmtCols = $pdo->query("SHOW COLUMNS FROM citas_soporte");
                if ($stmtCols) {
                    while ($r = $stmtCols->fetch(PDO::FETCH_ASSOC)) {
                        $cols[] = strtolower($r['Field'] ?? '');
                    }
                }
            } catch (Throwable $eColsMysql) {}
        }

        if (!empty($cols)) {
            if (!in_array('ticket_id', $cols)) {
                @$pdo->exec("ALTER TABLE citas_soporte ADD COLUMN ticket_id INT NULL");
            }
            if (!in_array('ticket_folio', $cols)) {
                @$pdo->exec("ALTER TABLE citas_soporte ADD COLUMN ticket_folio VARCHAR(50) NULL");
            }
            if (!in_array('motivo_reprogramacion', $cols)) {
                @$pdo->exec("ALTER TABLE citas_soporte ADD COLUMN motivo_reprogramacion TEXT NULL");
            }
            if (!in_array('historial_cambios', $cols)) {
                @$pdo->exec("ALTER TABLE citas_soporte ADD COLUMN historial_cambios TEXT NULL");
            }
        }
    } catch (Throwable $e) {}
}

/**
 * Auto-Instala o asegura la existencia de la tabla politicas_corporativas en MySQL o SQLite
 */
function asegurarTablaPoliticas($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS politicas_corporativas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    titulo TEXT NOT NULL,
                    descripcion TEXT,
                    categoria TEXT DEFAULT 'General',
                    area TEXT,
                    subarea TEXT,
                    archivo_pdf TEXT NOT NULL,
                    version TEXT DEFAULT '1.0',
                    fecha_vigencia DATE,
                    obligatorio_lectura INTEGER DEFAULT 0,
                    estatus INTEGER DEFAULT 1,
                    creado_por TEXT,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS politicas_lecturas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    politica_id INTEGER NOT NULL,
                    politica_titulo TEXT NOT NULL,
                    usuario_id INTEGER,
                    usuario_nombre TEXT NOT NULL,
                    usuario_login TEXT NOT NULL,
                    agencia TEXT NOT NULL,
                    ip TEXT NOT NULL,
                    origen TEXT DEFAULT 'Portal Central GH',
                    fecha_lectura DATETIME DEFAULT CURRENT_TIMESTAMP,
                    fecha_fin DATETIME NULL,
                    duracion_segundos INTEGER DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS politicas_terminos_aceptados (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    usuario_id INTEGER,
                    usuario_nombre TEXT NOT NULL,
                    usuario_login TEXT NOT NULL,
                    agencia TEXT NOT NULL,
                    ip TEXT NOT NULL,
                    origen TEXT DEFAULT 'Portal Agencia',
                    version_terminos TEXT DEFAULT '1.0',
                    fecha_aceptacion DATETIME DEFAULT CURRENT_TIMESTAMP,
                    user_agent TEXT
                );
            ");
            // Auto-migración SQLite: Asegurar columnas en caso de tabla preexistente
            $colsSqlite = ['area', 'subarea', 'categoria', 'version', 'fecha_vigencia', 'obligatorio_lectura', 'creado_por', 'estatus'];
            foreach ($colsSqlite as $col) {
                try {
                    $pdo->exec("ALTER TABLE politicas_corporativas ADD COLUMN {$col} TEXT");
                } catch (Throwable $t) {}
            }
            try { $pdo->exec("ALTER TABLE politicas_lecturas ADD COLUMN fecha_fin DATETIME NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE politicas_lecturas ADD COLUMN duracion_segundos INTEGER DEFAULT 0"); } catch (Throwable $t) {}
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `politicas_corporativas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `titulo` VARCHAR(255) NOT NULL,
                    `descripcion` TEXT NULL,
                    `categoria` VARCHAR(100) DEFAULT 'General',
                    `area` VARCHAR(100) NULL,
                    `subarea` VARCHAR(100) NULL,
                    `archivo_pdf` VARCHAR(255) NOT NULL,
                    `version` VARCHAR(20) DEFAULT '1.0',
                    `fecha_vigencia` DATE NULL,
                    `obligatorio_lectura` TINYINT(1) DEFAULT 0,
                    `estatus` TINYINT(1) DEFAULT 1,
                    `creado_por` VARCHAR(100) NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `politicas_lecturas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `politica_id` INT NOT NULL,
                    `politica_titulo` VARCHAR(255) NOT NULL,
                    `usuario_id` INT NULL,
                    `usuario_nombre` VARCHAR(150) NOT NULL,
                    `usuario_login` VARCHAR(100) NOT NULL,
                    `agencia` VARCHAR(100) NOT NULL,
                    `ip` VARCHAR(50) NOT NULL,
                    `origen` VARCHAR(50) DEFAULT 'Portal Central GH',
                    `fecha_lectura` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `fecha_fin` DATETIME NULL,
                    `duracion_segundos` INT DEFAULT 0,
                    INDEX `idx_politica` (`politica_id`),
                    INDEX `idx_usuario` (`usuario_login`),
                    INDEX `idx_fecha` (`fecha_lectura`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `politicas_terminos_aceptados` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `usuario_id` INT NULL,
                    `usuario_nombre` VARCHAR(150) NOT NULL,
                    `usuario_login` VARCHAR(100) NOT NULL,
                    `agencia` VARCHAR(150) NOT NULL,
                    `ip` VARCHAR(50) NOT NULL,
                    `origen` VARCHAR(100) DEFAULT 'Portal Agencia',
                    `version_terminos` VARCHAR(20) DEFAULT '1.0',
                    `fecha_aceptacion` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `user_agent` TEXT NULL,
                    INDEX `idx_terminos_login` (`usuario_login`),
                    INDEX `idx_terminos_agencia` (`agencia`),
                    INDEX `idx_terminos_fecha` (`fecha_aceptacion`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
            try { $pdo->exec("ALTER TABLE `politicas_corporativas` ADD COLUMN `area` VARCHAR(100) NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE `politicas_corporativas` ADD COLUMN `subarea` VARCHAR(100) NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE `politicas_lecturas` ADD COLUMN `fecha_fin` DATETIME NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE `politicas_lecturas` ADD COLUMN `duracion_segundos` INT DEFAULT 0"); } catch (Throwable $t) {}
        }

        // Auto-ajuste de zona horaria única vez para registros históricos guardados previamente en UTC (+00:00 -> -06:00 CDMX)
        $flagFileTz = __DIR__ . '/.tz_migrated_mx_2026';
        if (!file_exists($flagFileTz)) {
            try {
                $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'mysql') {
                    $pdo->exec("
                        UPDATE politicas_lecturas 
                        SET fecha_lectura = DATE_SUB(fecha_lectura, INTERVAL 6 HOUR),
                            fecha_fin = CASE WHEN fecha_fin IS NOT NULL THEN DATE_SUB(fecha_fin, INTERVAL 6 HOUR) ELSE NULL END
                        WHERE fecha_lectura IS NOT NULL
                    ");
                } else {
                    $pdo->exec("
                        UPDATE politicas_lecturas 
                        SET fecha_lectura = datetime(fecha_lectura, '-6 hours'),
                            fecha_fin = CASE WHEN fecha_fin IS NOT NULL THEN datetime(fecha_fin, '-6 hours') ELSE NULL END
                        WHERE fecha_lectura IS NOT NULL
                    ");
                }
                @file_put_contents($flagFileTz, date('Y-m-d H:i:s'));
            } catch (Throwable $tzMig) {}
        }
    } catch (Throwable $e) {}
}

/**
 * Auto-Instala o asegura la existencia de las tablas de compliance en MySQL o SQLite
 */
function asegurarTablaCompliance($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS compliance_documentos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tipo TEXT NOT NULL,
                    codigo TEXT,
                    titulo TEXT NOT NULL,
                    descripcion TEXT,
                    categoria TEXT DEFAULT 'General',
                    agencia_clave TEXT DEFAULT '',
                    agencia_nombre TEXT DEFAULT '',
                    rama TEXT DEFAULT 'PLD',
                    subseccion TEXT DEFAULT 'DOCUMENTOS',
                    curso_contenido TEXT,
                    curso_url TEXT,
                    duracion_minutos INTEGER DEFAULT 0,
                    archivo_url TEXT,
                    imagen_url TEXT,
                    archivo_tipo TEXT DEFAULT 'pdf',
                    archivo_tamano TEXT,
                    version TEXT DEFAULT '1.0',
                    fecha_publicacion DATE,
                    fecha_vigencia DATE,
                    prioridad TEXT DEFAULT 'Normal',
                    obligatorio_lectura INTEGER DEFAULT 0,
                    estatus INTEGER DEFAULT 1,
                    creado_por TEXT,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS compliance_lecturas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    documento_id INTEGER NOT NULL,
                    documento_titulo TEXT NOT NULL,
                    usuario_id INTEGER,
                    usuario_nombre TEXT NOT NULL,
                    usuario_login TEXT NOT NULL,
                    agencia_clave TEXT DEFAULT '',
                    agencia TEXT NOT NULL,
                    tiempo_segundos INTEGER DEFAULT 0,
                    vio_completo INTEGER DEFAULT 0,
                    porcentaje_visto INTEGER DEFAULT 0,
                    ip TEXT NOT NULL,
                    origen TEXT DEFAULT 'Portal Central GH',
                    fecha_lectura DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS compliance_cursos_progreso (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    curso_id INTEGER NOT NULL,
                    curso_titulo TEXT NOT NULL,
                    agencia_clave TEXT NOT NULL,
                    agencia_nombre TEXT NOT NULL,
                    usuario_id INTEGER,
                    usuario_nombre TEXT NOT NULL,
                    usuario_login TEXT NOT NULL,
                    calificacion INTEGER DEFAULT 100,
                    tiempo_segundos INTEGER DEFAULT 0,
                    completado INTEGER DEFAULT 1,
                    respuestas_json TEXT,
                    ip TEXT NOT NULL,
                    origen TEXT DEFAULT 'Portal Agencia',
                    fecha_completado DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS compliance_comentarios (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    agencia_clave TEXT NOT NULL,
                    agencia_nombre TEXT NOT NULL,
                    usuario_nombre TEXT NOT NULL,
                    usuario_login TEXT NOT NULL,
                    mensaje TEXT NOT NULL,
                    estado TEXT DEFAULT 'Pendiente',
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `compliance_documentos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `tipo` VARCHAR(50) NOT NULL,
                    `codigo` VARCHAR(50) NULL,
                    `titulo` VARCHAR(255) NOT NULL,
                    `descripcion` TEXT NULL,
                    `categoria` VARCHAR(100) DEFAULT 'General',
                    `agencia_clave` VARCHAR(100) DEFAULT '',
                    `agencia_nombre` VARCHAR(150) DEFAULT '',
                    `rama` VARCHAR(50) DEFAULT 'PLD',
                    `subseccion` VARCHAR(50) DEFAULT 'DOCUMENTOS',
                    `curso_contenido` LONGTEXT NULL,
                    `curso_url` TEXT NULL,
                    `duracion_minutos` INT DEFAULT 0,
                    `archivo_url` VARCHAR(255) NULL,
                    `imagen_url` VARCHAR(255) NULL,
                    `archivo_tipo` VARCHAR(20) DEFAULT 'pdf',
                    `archivo_tamano` VARCHAR(50) NULL,
                    `version` VARCHAR(20) DEFAULT '1.0',
                    `fecha_publicacion` DATE NULL,
                    `fecha_vigencia` DATE NULL,
                    `prioridad` VARCHAR(20) DEFAULT 'Normal',
                    `obligatorio_lectura` TINYINT(1) DEFAULT 0,
                    `estatus` TINYINT(1) DEFAULT 1,
                    `creado_por` VARCHAR(100) NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX `idx_comp_tipo` (`tipo`),
                    INDEX `idx_comp_cat` (`categoria`),
                    INDEX `idx_comp_est` (`estatus`),
                    INDEX `idx_comp_ag` (`agencia_clave`),
                    INDEX `idx_comp_rama` (`rama`, `subseccion`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `compliance_lecturas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `documento_id` INT NOT NULL,
                    `documento_titulo` VARCHAR(255) NOT NULL,
                    `usuario_id` INT NULL,
                    `usuario_nombre` VARCHAR(150) NOT NULL,
                    `usuario_login` VARCHAR(100) NOT NULL,
                    `agencia_clave` VARCHAR(100) DEFAULT '',
                    `agencia` VARCHAR(100) NOT NULL,
                    `tiempo_segundos` INT DEFAULT 0,
                    `vio_completo` TINYINT(1) DEFAULT 0,
                    `porcentaje_visto` INT DEFAULT 0,
                    `ip` VARCHAR(50) NOT NULL,
                    `origen` VARCHAR(100) DEFAULT 'Portal Central GH',
                    `fecha_lectura` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_comp_doc` (`documento_id`),
                    INDEX `idx_comp_usr` (`usuario_login`),
                    INDEX `idx_comp_ag_lec` (`agencia_clave`),
                    INDEX `idx_comp_fec` (`fecha_lectura`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `compliance_cursos_progreso` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `curso_id` INT NOT NULL,
                    `curso_titulo` VARCHAR(255) NOT NULL,
                    `agencia_clave` VARCHAR(100) NOT NULL,
                    `agencia_nombre` VARCHAR(150) NOT NULL,
                    `usuario_id` INT NULL,
                    `usuario_nombre` VARCHAR(150) NOT NULL,
                    `usuario_login` VARCHAR(100) NOT NULL,
                    `calificacion` INT DEFAULT 100,
                    `tiempo_segundos` INT DEFAULT 0,
                    `completado` TINYINT(1) DEFAULT 1,
                    `respuestas_json` LONGTEXT NULL,
                    `ip` VARCHAR(50) NOT NULL,
                    `origen` VARCHAR(100) DEFAULT 'Portal Agencia',
                    `fecha_completado` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_cur_id` (`curso_id`),
                    INDEX `idx_cur_ag` (`agencia_clave`),
                    INDEX `idx_cur_usr` (`usuario_login`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `compliance_comentarios` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `agencia_clave` VARCHAR(100) NOT NULL,
                    `agencia_nombre` VARCHAR(150) NOT NULL,
                    `usuario_nombre` VARCHAR(150) NOT NULL,
                    `usuario_login` VARCHAR(100) NOT NULL,
                    `mensaje` TEXT NOT NULL,
                    `estado` VARCHAR(30) DEFAULT 'Pendiente',
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_com_ag` (`agencia_clave`),
                    INDEX `idx_com_est` (`estado`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}

        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN imagen_url VARCHAR(255) NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN estilo_fondo VARCHAR(50) DEFAULT 'negro_oro'"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN agencia_clave VARCHAR(100) DEFAULT ''"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN agencia_nombre VARCHAR(150) DEFAULT ''"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN rama VARCHAR(50) DEFAULT 'PLD'"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN subseccion VARCHAR(50) DEFAULT 'DOCUMENTOS'"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN curso_contenido TEXT NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN curso_url TEXT NULL"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos ADD COLUMN duracion_minutos INT DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_cursos_progreso ADD COLUMN tiempo_segundos INT DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_lecturas ADD COLUMN agencia_clave VARCHAR(100) DEFAULT ''"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_lecturas ADD COLUMN tiempo_segundos INT DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_lecturas ADD COLUMN vio_completo TINYINT(1) DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_lecturas ADD COLUMN porcentaje_visto INT DEFAULT 0"); } catch (Throwable $t) {}
        try { $pdo->exec("ALTER TABLE compliance_documentos CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch (Throwable $t) {}
        try {
            $pdo->exec("UPDATE compliance_documentos SET imagen_url = 'uploads/compliance/aviso_AV-01.svg' WHERE codigo = 'AV-01' AND (imagen_url IS NULL OR imagen_url = '')");
            $pdo->exec("UPDATE compliance_documentos SET imagen_url = 'uploads/compliance/aviso_AV-02.svg' WHERE codigo = 'AV-02' AND (imagen_url IS NULL OR imagen_url = '')");
            $pdo->exec("UPDATE compliance_documentos SET imagen_url = 'uploads/compliance/aviso_AV-03.svg' WHERE codigo = 'AV-03' AND (imagen_url IS NULL OR imagen_url = '')");
            $pdo->exec("UPDATE compliance_documentos SET imagen_url = 'uploads/compliance/aviso_AV-04.svg' WHERE codigo = 'AV-04' AND (imagen_url IS NULL OR imagen_url = '')");
        } catch (Throwable $t) {}

        // Sembrado inicial si está vacía
        $stmtCount = $pdo->query("SELECT COUNT(*) FROM compliance_documentos");
        $totalDocs = $stmtCount ? (int)$stmtCount->fetchColumn() : 0;
        if ($totalDocs === 0) {
            $semillas = [
                // FORMATOS
                [
                    'formato', 'FR-TI-01', 'Carta Responsiva de Asignación de Equipo de Cómputo y Telefonía',
                    'Documento legal y administrativo para la entrega formal de equipos de cómputo, laptops, periféricos y líneas móviles a colaboradores con compromiso de resguardo y buen uso.',
                    'Tecnologías de la Información', 'uploads/compliance/FR-TI-01_Responsiva_Equipos.pdf', 'pdf', '480 KB', '2.1', date('Y-01-15'), '2027-12-31', 'Alta', 1, 'Dirección de Sistemas'
                ],
                [
                    'formato', 'FR-TI-02', 'Solicitud de Cuentas, Permisos y Accesos a Sistemas',
                    'Formato oficial para requerir altas de correos institucionales, accesos a ERP/DMS, carpetas compartidas y plataformas operativas con autorización del titular de área.',
                    'Tecnologías de la Información', 'uploads/compliance/FR-TI-02_Solicitud_Cuentas.pdf', 'pdf', '320 KB', '1.5', date('Y-02-01'), '2027-12-31', 'Normal', 0, 'Seguridad TI'
                ],
                [
                    'formato', 'FR-RH-01', 'Notificación Oficial de Altas, Bajas y Movimientos de Personal',
                    'Control y formalización de altas y bajas laborales para sincronización inmediata de nómina, entrega de credenciales y cancelación de credenciales lógicas y físicas.',
                    'Recursos Humanos', 'uploads/compliance/FR-RH-01_Altas_Bajas_Personal.pdf', 'pdf', '395 KB', '2.0', date('Y-01-10'), '2027-12-31', 'Alta', 1, 'Dirección de Capital Humano'
                ],
                [
                    'formato', 'FR-LEG-01', 'Solicitud para Ejercicio de Derechos ARCO (Datos Personales)',
                    'Formato regulatorio para la atención de solicitudes de Acceso, Rectificación, Cancelación u Oposición conforme a la legislación de protección de datos personales.',
                    'Legal & Cumplimiento', 'uploads/compliance/FR-LEG-01_Derechos_ARCO.pdf', 'pdf', '285 KB', '1.2', date('Y-03-01'), '2027-12-31', 'Alta', 0, 'Comité de Cumplimiento'
                ],
                [
                    'formato', 'FR-SG-01', 'Bitácora y Pase de Salida Temporal de Activos y Equipamiento',
                    'Autorización formal para la salida temporal de activos de la agencia con fines de mantenimiento, eventos externos o trabajo remoto supervisado.',
                    'Seguridad Patrimonial', 'uploads/compliance/FR-SG-01_Pase_Salida_Activos.pdf', 'pdf', '210 KB', '1.1', date('Y-02-20'), '2027-12-31', 'Normal', 0, 'Seguridad Patrimonial'
                ],

                // MANUALES
                [
                    'manual', 'MN-TI-01', 'Manual Institucional de Uso del Portal de Sistemas Grupo Huerta',
                    'Guía integral para usuarios y administradores sobre navegación, gestión de inventarios, reportes de infraestructura, catálogo de sucursales y permisos RBAC.',
                    'Tecnologías de la Información', 'uploads/compliance/MN-TI-01_Manual_Portal_Sistemas.pdf', 'pdf', '1.4 MB', '2.0', date('Y-01-20'), '2027-12-31', 'Normal', 0, 'Dirección de Sistemas'
                ],
                [
                    'manual', 'MN-CY-01', 'Manual y Buenas Prácticas de Ciberseguridad y Manejo de Contraseñas',
                    'Manual corporativo para la prevención de intrusiones, creación de contraseñas robustas, doble factor de autenticación (2FA) y detección de correos maliciosos.',
                    'Ciberseguridad', 'uploads/compliance/MN-CY-01_Manual_Ciberseguridad.pdf', 'pdf', '2.1 MB', '3.0', date('Y-01-05'), '2027-12-31', 'Alta', 1, 'Oficina de Ciberseguridad'
                ],
                [
                    'manual', 'MN-OP-01', 'Manual Operativo del Sistema de Tickets y Mesa de Ayuda',
                    'Procedimiento institucional para el levantamiento de tickets, priorización de incidentes, niveles de servicio (SLA) y flujo de resolución en sucursales.',
                    'Operaciones & Soporte', 'uploads/compliance/MN-OP-01_Manual_Tickets_MesaAyuda.pdf', 'pdf', '980 KB', '1.8', date('Y-02-15'), '2027-12-31', 'Normal', 0, 'Mesa de Ayuda Central'
                ],
                [
                    'manual', 'MN-BC-01', 'Protocolo de Continuidad de Negocio y Respaldo de Información Crítica',
                    'Manual de contingencia operativa y esquemas de respaldo local y remoto de bases de datos, configuraciones de red y expedientes digitales.',
                    'Infraestructura', 'uploads/compliance/MN-BC-01_Continuidad_Negocio_Respaldos.pdf', 'pdf', '1.8 MB', '1.3', date('Y-03-10'), '2027-12-31', 'Alta', 0, 'Dirección de Sistemas'
                ],

                // AVISOS
                [
                    'aviso', 'AV-01', 'Aviso de Privacidad Integral Institucional para Colaboradores y Clientes',
                    'Lineamiento maestro del tratamiento, confidencialidad, resguardo y transferencia legítima de datos personales y sensibles dentro de las entidades de Grupo Huerta.',
                    'Legal & Cumplimiento', 'uploads/compliance/AV-01_Aviso_Privacidad_Integral.pdf', 'pdf', '540 KB', '2026.1', date('Y-01-01'), '2027-12-31', 'Alta', 1, 'Comité de Cumplimiento'
                ],
                [
                    'aviso', 'AV-02', 'Alerta de Ciberseguridad: Protocolo Preventivo Anti-Phishing y Suplantación',
                    'Comunicado oficial sobre vectores de ataque recientes por correo electrónico, SMS y WhatsApp. Se recuerda la prohibición de compartir claves por cualquier medio.',
                    'Ciberseguridad', 'uploads/compliance/AV-02_Alerta_AntiPhishing.pdf', 'pdf', '410 KB', '2026.2', date('Y-03-15'), '2027-12-31', 'Alta', 1, 'Oficina de Ciberseguridad'
                ],
                [
                    'aviso', 'AV-03', 'Lineamientos Institucionales para Uso de Redes WiFi e Internet Corporativo',
                    'Disposiciones de navegación segura, prohibición de descargas no autorizadas, uso de ancho de banda y monitoreo preventivo de la red de datos.',
                    'Auditoría TI', 'uploads/compliance/AV-03_Lineamientos_Uso_Internet.pdf', 'pdf', '365 KB', '1.4', date('Y-02-01'), '2027-12-31', 'Media', 0, 'Dirección de Sistemas'
                ],
                [
                    'aviso', 'AV-04', 'Circular de Alta Dirección: Resguardo de Información Confidencial del Negocio',
                    'Disposición de confidencialidad estricta respecto a cifras comerciales, bases de clientes, costos y estrategias operativas del consorcio.',
                    'Dirección General', 'uploads/compliance/AV-04_Circular_Confidencialidad.pdf', 'pdf', '290 KB', '1.0', date('Y-01-02'), '2027-12-31', 'Alta', 1, 'Presidencia & Dirección General'
                ]
            ];

            $stmtIns = $pdo->prepare("
                INSERT INTO compliance_documentos 
                (tipo, codigo, titulo, descripcion, categoria, archivo_url, archivo_tipo, archivo_tamano, version, fecha_publicacion, fecha_vigencia, prioridad, obligatorio_lectura, estatus, creado_por)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");

            foreach ($semillas as $s) {
                $stmtIns->execute($s);
            }
        }
    } catch (Throwable $e) {}
}

/**
 * Genera una tarjeta gráfica vectorial oficial (SVG 1200x675) para un Aviso o Comunicado Institucional.
 * Convierte el texto y descripción en una imagen institucional de alta resolución con sellos corporativos.
 */
function generarImagenAvisoSVG($titulo, $descripcion, $prioridad = 'Alta', $categoria = 'General', $codigo = 'AV-01', $fecha = null, $emisor = 'Dirección General', $estiloFondo = 'negro_oro') {
    if (!$fecha) $fecha = date('d/m/Y');
    
    $badgeBg = '#ef4444';
    $badgeText = '#ffffff';
    $badgeLabel = 'PRIORIDAD ALTA';
    if ($prioridad === 'Media') {
        $badgeBg = '#f59e0b';
        $badgeLabel = 'PRIORIDAD MEDIA';
    } elseif ($prioridad === 'Normal') {
        $badgeBg = '#0284c7';
        $badgeLabel = 'COMUNICADO OFICIAL';
    } elseif ($prioridad === 'Urgente') {
        $badgeBg = '#b91c1c';
        $badgeLabel = 'COMUNICADO URGENTE';
    }

    // Configuración de Paletas de Fondo Estilo Facebook
    switch ($estiloFondo) {
        case 'azul_zafiro':
            $bgStop1 = '#031024'; $bgStop2 = '#0a254d'; $bgStop3 = '#020914';
            $cardStop1 = 'rgba(10, 37, 77, 0.88)'; $cardStop2 = 'rgba(3, 16, 36, 0.95)';
            $goldColor = '#38bdf8'; $goldLight = '#bae6fd';
            $strokeBorder = 'rgba(56, 189, 248, 0.45)';
            break;
        case 'rojo_rubi':
            $bgStop1 = '#200505'; $bgStop2 = '#450f0f'; $bgStop3 = '#110202';
            $cardStop1 = 'rgba(69, 15, 15, 0.88)'; $cardStop2 = 'rgba(17, 2, 2, 0.95)';
            $goldColor = '#f87171'; $goldLight = '#fecaca';
            $strokeBorder = 'rgba(248, 113, 113, 0.45)';
            break;
        case 'esmeralda':
            $bgStop1 = '#031a11'; $bgStop2 = '#0a3a27'; $bgStop3 = '#020f09';
            $cardStop1 = 'rgba(10, 58, 39, 0.88)'; $cardStop2 = 'rgba(2, 15, 9, 0.95)';
            $goldColor = '#34d399'; $goldLight = '#a7f3d0';
            $strokeBorder = 'rgba(52, 211, 153, 0.45)';
            break;
        case 'purpura':
            $bgStop1 = '#13061d'; $bgStop2 = '#2d1242'; $bgStop3 = '#0a0210';
            $cardStop1 = 'rgba(45, 18, 66, 0.88)'; $cardStop2 = 'rgba(10, 2, 16, 0.95)';
            $goldColor = '#c084fc'; $goldLight = '#f3e8ff';
            $strokeBorder = 'rgba(192, 132, 252, 0.45)';
            break;
        case 'negro_oro':
        default:
            $bgStop1 = '#040d1a'; $bgStop2 = '#081a33'; $bgStop3 = '#020812';
            $cardStop1 = 'rgba(11, 26, 48, 0.88)'; $cardStop2 = 'rgba(4, 13, 26, 0.95)';
            $goldColor = '#d4af37'; $goldLight = '#f5df9e';
            $strokeBorder = 'rgba(212, 175, 55, 0.45)';
            break;
    }

    // Procesar título con salto de línea automático
    $palabrasTit = explode(' ', trim($titulo));
    $tLines = [];
    $currTit = '';
    foreach ($palabrasTit as $w) {
        if ($w === '') continue;
        if (mb_strlen($currTit . ' ' . $w) <= 36) {
            $currTit = trim($currTit . ' ' . $w);
        } else {
            if ($currTit !== '') $tLines[] = $currTit;
            $currTit = $w;
        }
    }
    if ($currTit !== '') $tLines[] = $currTit;
    $tLines = array_slice($tLines, 0, 3);

    // Procesar descripción respetando párrafos y saltos de línea del usuario
    $parrafos = preg_split('/\r\n|\r|\n/', trim($descripcion));
    $dLines = [];
    $maxCharsLine = 66;

    foreach ($parrafos as $p) {
        $p = trim($p);
        if ($p === '') {
            if (!empty($dLines) && end($dLines) !== '') {
                $dLines[] = ''; // Espacio en blanco entre párrafos
            }
            continue;
        }
        $palabras = explode(' ', $p);
        $curr = '';
        foreach ($palabras as $word) {
            if ($word === '') continue;
            if (mb_strlen($curr . ' ' . $word) <= $maxCharsLine) {
                $curr = trim($curr . ' ' . $word);
            } else {
                if ($curr !== '') $dLines[] = $curr;
                $curr = $word;
            }
        }
        if ($curr !== '') $dLines[] = $curr;
    }

    // Ajuste dinámico de tamaño de fuente estilo Facebook
    $cantLineasDesc = count($dLines);
    $dLines = array_slice($dLines, 0, 11);
    
    if ($cantLineasDesc <= 2 && mb_strlen($descripcion) <= 120) {
        $fontSizeDesc = 24;
        $lineHeightDesc = 38;
    } elseif ($cantLineasDesc <= 4) {
        $fontSizeDesc = 21;
        $lineHeightDesc = 34;
    } elseif ($cantLineasDesc > 7) {
        $fontSizeDesc = 16;
        $lineHeightDesc = 26;
    } else {
        $fontSizeDesc = 18;
        $lineHeightDesc = 30;
    }

    // Escapado seguro para SVG/XML
    $xmlEsc = function($str) {
        return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');
    };

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 675" width="1200" height="675">' . "\n";
    $svg .= '  <defs>' . "\n";
    $svg .= '    <linearGradient id="bgGrad" x1="0%" y1="0%" x2="100%" y2="100%">' . "\n";
    $svg .= '      <stop offset="0%" stop-color="' . $bgStop1 . '" />' . "\n";
    $svg .= '      <stop offset="50%" stop-color="' . $bgStop2 . '" />' . "\n";
    $svg .= '      <stop offset="100%" stop-color="' . $bgStop3 . '" />' . "\n";
    $svg .= '    </linearGradient>' . "\n";
    $svg .= '    <linearGradient id="cardGrad" x1="0%" y1="0%" x2="0%" y2="100%">' . "\n";
    $svg .= '      <stop offset="0%" stop-color="' . $cardStop1 . '" />' . "\n";
    $svg .= '      <stop offset="100%" stop-color="' . $cardStop2 . '" />' . "\n";
    $svg .= '    </linearGradient>' . "\n";
    $svg .= '    <linearGradient id="goldGrad" x1="0%" y1="0%" x2="100%" y2="0%">' . "\n";
    $svg .= '      <stop offset="0%" stop-color="' . $goldColor . '" />' . "\n";
    $svg .= '      <stop offset="50%" stop-color="' . $goldLight . '" />' . "\n";
    $svg .= '      <stop offset="100%" stop-color="' . $goldColor . '" />' . "\n";
    $svg .= '    </linearGradient>' . "\n";
    $svg .= '  </defs>' . "\n";

    // Fondo y marcos decorativos
    $svg .= '  <rect width="1200" height="675" fill="url(#bgGrad)" />' . "\n";
    $svg .= '  <rect x="25" y="25" width="1150" height="625" rx="20" fill="none" stroke="' . $strokeBorder . '" stroke-width="2" />' . "\n";
    $svg .= '  <rect x="35" y="35" width="1130" height="605" rx="14" fill="none" stroke="rgba(255, 255, 255, 0.08)" stroke-width="1" />' . "\n";

    // Cantoneras ornamentales
    $svg .= '  <path d="M 25 65 L 25 25 L 65 25" fill="none" stroke="' . $goldColor . '" stroke-width="4" />' . "\n";
    $svg .= '  <path d="M 1175 65 L 1175 25 L 1135 25" fill="none" stroke="' . $goldColor . '" stroke-width="4" />' . "\n";
    $svg .= '  <path d="M 25 610 L 25 650 L 65 650" fill="none" stroke="' . $goldColor . '" stroke-width="4" />' . "\n";
    $svg .= '  <path d="M 1175 610 L 1175 650 L 1135 650" fill="none" stroke="' . $goldColor . '" stroke-width="4" />' . "\n";

    // Membrete Superior: Marca Grupo Huerta
    $svg .= '  <g transform="translate(60, 60)">' . "\n";
    $svg .= '    <path d="M 0 0 L 24 -8 L 48 0 L 48 24 Q 48 48 24 58 Q 0 48 0 24 Z" fill="rgba(255, 255, 255, 0.15)" stroke="' . $goldColor . '" stroke-width="2" />' . "\n";
    $svg .= '    <path d="M 24 16 L 24 40 M 16 28 L 32 28" stroke="' . $goldLight . '" stroke-width="2.5" stroke-linecap="round" />' . "\n";
    $svg .= '    <text x="65" y="24" font-family="Plus Jakarta Sans, sans-serif" font-size="20" font-weight="800" fill="#ffffff" letter-spacing="2">GRUPO HUERTA</text>' . "\n";
    $svg .= '    <text x="65" y="46" font-family="Plus Jakarta Sans, sans-serif" font-size="12" font-weight="600" fill="#94a3b8" letter-spacing="1">GOBIERNO CORPORATIVO &amp; COMPLIANCE INSTITUCIONAL</text>' . "\n";
    $svg .= '  </g>' . "\n";

    // Badge de Prioridad
    $svg .= '  <g transform="translate(860, 60)">' . "\n";
    $svg .= '    <rect x="0" y="0" width="280" height="42" rx="10" fill="' . $badgeBg . '" />' . "\n";
    $svg .= '    <text x="140" y="26" font-family="Plus Jakarta Sans, sans-serif" font-size="14" font-weight="800" fill="' . $badgeText . '" text-anchor="middle" letter-spacing="1">' . $xmlEsc($badgeLabel) . '</text>' . "\n";
    $svg .= '  </g>' . "\n";

    // Divisor
    $svg .= '  <line x1="60" y1="130" x2="1140" y2="130" stroke="url(#goldGrad)" stroke-width="2" />' . "\n";

    // Metadatos: Código, Categoría y Fecha
    $svg .= '  <g transform="translate(60, 160)">' . "\n";
    $svg .= '    <rect x="0" y="0" width="130" height="30" rx="6" fill="rgba(255, 255, 255, 0.1)" stroke="' . $goldColor . '" stroke-width="1" />' . "\n";
    $svg .= '    <text x="65" y="20" font-family="Plus Jakarta Sans, sans-serif" font-size="13" font-weight="800" fill="' . $goldLight . '" text-anchor="middle">' . $xmlEsc($codigo) . '</text>' . "\n";
    $svg .= '    <text x="150" y="20" font-family="Plus Jakarta Sans, sans-serif" font-size="14" font-weight="700" fill="#38bdf8">&#8226; ' . $xmlEsc($categoria) . '</text>' . "\n";
    $svg .= '    <text x="1080" y="20" font-family="Plus Jakarta Sans, sans-serif" font-size="13" font-weight="500" fill="#94a3b8" text-anchor="end">Fecha de Emisión: ' . $xmlEsc($fecha) . '</text>' . "\n";
    $svg .= '  </g>' . "\n";

    // Contenedor interno estilizado para el contenido
    $svg .= '  <rect x="55" y="205" width="1090" height="375" rx="14" fill="url(#cardGrad)" stroke="' . $strokeBorder . '" stroke-width="1.2" />' . "\n";

    // Título Oficial en la Tarjeta
    $yTitulo = 250;
    $svg .= '  <text x="85" y="' . $yTitulo . '" font-family="Plus Jakarta Sans, sans-serif" font-size="30" font-weight="800" fill="#ffffff" letter-spacing="0.3">' . "\n";
    foreach ($tLines as $idx => $lt) {
        $dy = $idx === 0 ? 0 : 38;
        $svg .= '    <tspan x="85" dy="' . $dy . '">' . $xmlEsc($lt) . '</tspan>' . "\n";
    }
    $svg .= '  </text>' . "\n";

    // Texto del Aviso / Descripción
    $yDesc = $yTitulo + (count($tLines) * 38) + 20;
    $svg .= '  <text x="85" y="' . $yDesc . '" font-family="Plus Jakarta Sans, sans-serif" font-size="' . $fontSizeDesc . '" font-weight="400" fill="#e2e8f0" letter-spacing="0.2">' . "\n";
    foreach ($dLines as $idx => $ld) {
        $dy = $idx === 0 ? 0 : $lineHeightDesc;
        if ($ld === '') {
            $svg .= '    <tspan x="85" dy="' . ($lineHeightDesc * 0.6) . '"> </tspan>' . "\n";
        } else {
            $svg .= '    <tspan x="85" dy="' . $dy . '">' . $xmlEsc($ld) . '</tspan>' . "\n";
        }
    }
    $svg .= '  </text>' . "\n";

    // Pie institucional
    $svg .= '  <line x1="60" y1="595" x2="1140" y2="595" stroke="' . $strokeBorder . '" stroke-width="1" />' . "\n";
    $svg .= '  <g transform="translate(60, 625)">' . "\n";
    $svg .= '    <text x="0" y="0" font-family="Plus Jakarta Sans, sans-serif" font-size="13" font-weight="700" fill="' . $goldColor . '">EMISOR: ' . $xmlEsc($emisor) . '</text>' . "\n";
    $svg .= '    <text x="1080" y="0" font-family="Plus Jakarta Sans, sans-serif" font-size="12" font-weight="600" fill="#64748b" text-anchor="end">COMUNICADO OFICIAL AUDITADO &#8226; GRUPO HUERTA</text>' . "\n";
    $svg .= '  </g>' . "\n";

    $svg .= '</svg>' . "\n";
    return $svg;
}

/**
 * Retorna la clase CSS de degradado/color para la tarjeta de aviso según el estilo guardado,
 * inspección de SVG o prioridad corporativa.
 */
function obtenerClaseFondoAviso($aviso) {
    $estilo = trim($aviso['estilo_fondo'] ?? '');
    if ($estilo === 'rojo_rubi' || $estilo === 'rojo') return 'swatch-rojo';
    if ($estilo === 'azul_zafiro' || $estilo === 'azul') return 'swatch-azul';
    if ($estilo === 'esmeralda' || $estilo === 'verde') return 'swatch-verde';
    if ($estilo === 'purpura') return 'swatch-purpura';
    if ($estilo === 'negro_oro' || $estilo === 'negro') return 'swatch-negro';

    // Si tiene archivo SVG generado en disco, leer el color guardado
    $img = $aviso['imagen_url'] ?? '';
    if (!empty($img) && strpos($img, '.svg') !== false && file_exists(__DIR__ . '/' . $img)) {
        $svgRaw = @file_get_contents(__DIR__ . '/' . $img);
        if ($svgRaw) {
            if (strpos($svgRaw, '#400b11') !== false || strpos($svgRaw, '#70131e') !== false) return 'swatch-rojo';
            if (strpos($svgRaw, '#0a1e3f') !== false || strpos($svgRaw, '#0d3b66') !== false) return 'swatch-azul';
            if (strpos($svgRaw, '#092b1a') !== false || strpos($svgRaw, '#0f5132') !== false) return 'swatch-verde';
            if (strpos($svgRaw, '#230c33') !== false || strpos($svgRaw, '#4a154b') !== false) return 'swatch-purpura';
            if (strpos($svgRaw, '#050b14') !== false || strpos($svgRaw, '#101c30') !== false) return 'swatch-negro';
        }
    }

    // Fallback por prioridad y categoría
    $prio = strtolower(trim($aviso['prioridad'] ?? 'normal'));
    if ($prio === 'alta' || $prio === 'urgente') return 'swatch-rojo';
    if ($prio === 'media') return 'swatch-azul';

    $cat = strtolower(trim($aviso['categoria'] ?? ''));
    if (strpos($cat, 'ciber') !== false) return 'swatch-azul';
    if (strpos($cat, 'legal') !== false || strpos($cat, 'alta') !== false) return 'swatch-rojo';
    if (strpos($cat, 'normat') !== false || strpos($cat, 'ecolog') !== false) return 'swatch-verde';

    return 'swatch-negro';
}

/**
 * Auto-Instala o asegura la existencia de la tabla notificaciones y notificaciones_lecturas
 */
function asegurarTablaNotificaciones($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?: '');
        } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS notificaciones (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    modulo VARCHAR(50) NOT NULL,
                    tipo VARCHAR(50) NOT NULL,
                    titulo VARCHAR(255) NOT NULL,
                    mensaje TEXT NOT NULL,
                    enlace VARCHAR(255) DEFAULT '',
                    icono VARCHAR(50) DEFAULT 'bi-bell-fill',
                    color VARCHAR(30) DEFAULT 'primary',
                    referencia_id INTEGER NULL,
                    usuario_id INTEGER NULL,
                    solicitante_usuario TEXT NULL,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    estatus INTEGER DEFAULT 1
                );
                CREATE TABLE IF NOT EXISTS notificaciones_lecturas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    notificacion_id INTEGER NOT NULL,
                    usuario_id INTEGER NOT NULL,
                    leido_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (notificacion_id, usuario_id)
                );
            ");
            try { $pdo->exec("ALTER TABLE notificaciones ADD COLUMN usuario_id INTEGER NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE notificaciones ADD COLUMN solicitante_usuario TEXT NULL"); } catch (Throwable $t) {}
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `notificaciones` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `modulo` VARCHAR(50) NOT NULL,
                    `tipo` VARCHAR(50) NOT NULL,
                    `titulo` VARCHAR(255) NOT NULL,
                    `mensaje` TEXT NOT NULL,
                    `enlace` VARCHAR(255) DEFAULT '',
                    `icono` VARCHAR(50) DEFAULT 'bi-bell-fill',
                    `color` VARCHAR(30) DEFAULT 'primary',
                    `referencia_id` INT NULL,
                    `usuario_id` INT NULL,
                    `solicitante_usuario` VARCHAR(100) NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `estatus` TINYINT(1) DEFAULT 1,
                    INDEX `idx_notif_modulo` (`modulo`),
                    INDEX `idx_notif_usr_id` (`usuario_id`),
                    INDEX `idx_notif_estatus` (`estatus`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `notificaciones_lecturas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `notificacion_id` INT NOT NULL,
                    `usuario_id` INT NOT NULL,
                    `leido_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY `uq_notif_usuario` (`notificacion_id`, `usuario_id`),
                    INDEX `idx_notif_usr` (`usuario_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
            try { $pdo->exec("ALTER TABLE `notificaciones` ADD COLUMN `usuario_id` INT NULL"); } catch (Throwable $t) {}
            try { $pdo->exec("ALTER TABLE `notificaciones` ADD COLUMN `solicitante_usuario` VARCHAR(100) NULL"); } catch (Throwable $t) {}
        }

        // Sembrar notificaciones iniciales a partir de políticas existentes si no hay registros
        try {
            $stmtCount = $pdo->query("SELECT COUNT(*) FROM notificaciones WHERE modulo = 'politicas'");
            $totalNotifPol = $stmtCount ? (int)$stmtCount->fetchColumn() : 0;
            if ($totalNotifPol === 0) {
                $stmtPol = $pdo->query("SELECT id, titulo, COALESCE(area, categoria) as area_nom, version, creado_en FROM politicas_corporativas WHERE estatus = 1 ORDER BY id DESC LIMIT 5");
                if ($stmtPol) {
                    $pols = $stmtPol->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($pols as $p) {
                        $fec = !empty($p['creado_en']) ? $p['creado_en'] : date('Y-m-d H:i:s');
                        $stmtInsN = $pdo->prepare("
                            INSERT INTO notificaciones (modulo, tipo, titulo, mensaje, enlace, icono, color, referencia_id, usuario_id, creado_en, estatus)
                            VALUES ('politicas', 'nueva_politica', 'Nueva Política Publicada', ?, 'politicas.php', 'bi-shield-shaded', '#9333ea', ?, NULL, ?, 1)
                        ");
                        $stmtInsN->execute([
                            'Se subió nueva política oficial: ' . $p['titulo'] . ' (' . ($p['area_nom'] ?: 'General') . ')',
                            $p['id'],
                            $fec
                        ]);
                    }
                }
            }
        } catch (Throwable $eSeed) {}

    } catch (Throwable $e) {}
}

/**
 * Registra una nueva notificación en el sistema con soporte de destinatario específico
 */
function crearNotificacion($modulo, $tipo, $titulo, $mensaje, $enlace = '', $icono = 'bi-bell-fill', $color = 'primary', $referenciaId = null, $usuarioId = null, $pdo = null) {
    if ($usuarioId instanceof PDO) {
        $pdo = $usuarioId;
        $usuarioId = null;
    }
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return false;
    asegurarTablaNotificaciones($pdo);
    try {
        $targetUsr = ($usuarioId !== null && (int)$usuarioId > 0) ? (int)$usuarioId : null;
        $stmt = $pdo->prepare("
            INSERT INTO notificaciones (modulo, tipo, titulo, mensaje, enlace, icono, color, referencia_id, usuario_id, creado_en, estatus)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
        ");
        return $stmt->execute([
            $modulo,
            $tipo,
            $titulo,
            $mensaje,
            $enlace,
            $icono,
            $color,
            $referenciaId,
            $targetUsr,
            date('Y-m-d H:i:s')
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Obtiene las notificaciones disponibles para el usuario actual respetando sus permisos
 * y aplicando aislamiento estricto para tickets: SOLO el creador/solicitante ve su propio ticket.
 */
function obtenerNotificacionesUsuario($usuarioId = null, $limite = 30, $pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return ['notificaciones' => [], 'total_no_leidas' => 0];
    asegurarTablaNotificaciones($pdo);

    if ($usuarioId === null) {
        $usuarioId = $_SESSION['usuario_id'] ?? 0;
    }
    $usuarioId = (int)$usuarioId;
    $usuarioLogin = strtolower(trim($_SESSION['usuario_login'] ?? ($_SESSION['usuario'] ?? '')));
    $usuarioEmail = strtolower(trim($_SESSION['usuario_email'] ?? ($_SESSION['email'] ?? '')));
    $usuarioNombre = strtolower(trim($_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? '')));

    try {
        $sql = "
            SELECT n.*, 
                   CASE WHEN nl.id IS NOT NULL THEN 1 ELSE 0 END AS leido,
                   nl.leido_en
            FROM notificaciones n
            LEFT JOIN notificaciones_lecturas nl 
                   ON nl.notificacion_id = n.id AND nl.usuario_id = ?
            WHERE n.estatus = 1
              AND (n.usuario_id IS NULL OR n.usuario_id = ? OR n.modulo = 'tickets')
            ORDER BY n.creado_en DESC, n.id DESC
            LIMIT 100";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$usuarioId, $usuarioId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $permitidas = [];
        $noLeidas = 0;

        foreach ($rows as $r) {
            $modulo = strtolower(trim($r['modulo'] ?? ''));
            $targetUsr = !empty($r['usuario_id']) ? (int)$r['usuario_id'] : null;

            // 1. Si la notificación tiene destinatario específico y no es este usuario -> OMITIR
            if ($targetUsr !== null && $targetUsr > 0 && $targetUsr !== $usuarioId) {
                continue;
            }

            // 2. REGLA ESTRICTA DE TICKETS PARA PORTAL DE AGENCIA:
            // Que no le lleguen a todos al portal de agencia, SOLO al que lo envió / subió el ticket,
            // y no todos los tickets: SOLO EL SUYO.
            if ($modulo === 'tickets') {
                $refTicketId = !empty($r['referencia_id']) ? (int)$r['referencia_id'] : 0;
                $folioEnlace = '';
                if (preg_match('/(?:ver=|folio=)(TK-[A-Z0-9\-]+|[0-9]+)/i', $r['enlace'] ?? '', $mF)) {
                    $folioEnlace = $mF[1];
                }
                if (empty($folioEnlace) && preg_match('/#(TK-[A-Z0-9\-]+)/i', ($r['titulo'] ?? '') . ' ' . ($r['mensaje'] ?? ''), $mT)) {
                    $folioEnlace = $mT[1];
                }

                $esCreador = false;
                try {
                    $tkInfo = null;
                    if (!empty($folioEnlace)) {
                        $stmtTk = $pdo->prepare("SELECT id, solicitante_id, solicitante_usuario, solicitante_email, solicitante_nombre FROM tickets_soporte WHERE folio = ? OR id = ? LIMIT 1");
                        $stmtTk->execute([$folioEnlace, is_numeric($folioEnlace) ? (int)$folioEnlace : 0]);
                        $tkInfo = $stmtTk->fetch(PDO::FETCH_ASSOC);
                    }
                    if (!$tkInfo && $refTicketId > 0) {
                        $stmtTk = $pdo->prepare("SELECT id, solicitante_id, solicitante_usuario, solicitante_email, solicitante_nombre FROM tickets_soporte WHERE id = ? LIMIT 1");
                        $stmtTk->execute([$refTicketId]);
                        $tkInfo = $stmtTk->fetch(PDO::FETCH_ASSOC);
                    }
                    if ($tkInfo) {
                        $solId = !empty($tkInfo['solicitante_id']) ? (int)$tkInfo['solicitante_id'] : 0;
                        $solUsr = strtolower(trim($tkInfo['solicitante_usuario'] ?? ''));
                        $solMail = strtolower(trim($tkInfo['solicitante_email'] ?? ''));
                        $solNom = strtolower(trim($tkInfo['solicitante_nombre'] ?? ''));

                        if ($solId > 0 && $solId === $usuarioId) {
                            $esCreador = true;
                        } elseif (!empty($solUsr) && !empty($usuarioLogin) && ($solUsr === $usuarioLogin || strpos($solUsr, $usuarioLogin) !== false || strpos($usuarioLogin, $solUsr) !== false)) {
                            $esCreador = true;
                        } elseif (!empty($solMail) && !empty($usuarioEmail) && ($solMail === $usuarioEmail || strpos($solMail, $usuarioEmail) !== false || strpos($usuarioEmail, $solMail) !== false)) {
                            $esCreador = true;
                        } elseif (!empty($solNom) && !empty($usuarioNombre) && ($solNom === $usuarioNombre || strpos($solNom, $usuarioNombre) !== false || strpos($usuarioNombre, $solNom) !== false)) {
                            $esCreador = true;
                        }
                    } elseif ($targetUsr !== null && $targetUsr === $usuarioId) {
                        $esCreador = true;
                    }
                } catch (Throwable $eTk) {}

                // Si NO es el creador/solicitante del ticket, NUNCA mostrarle la notificación
                if (!$esCreador) {
                    continue;
                }
            } else {
                // Otros módulos (políticas, compliance, etc.): verificar permisos RBAC normales
                if (!empty($modulo) && !tienePermiso($modulo, 'puede_ver')) {
                    continue;
                }
            }

            $esLeido = !empty($r['leido']);
            if (!$esLeido) {
                $noLeidas++;
            }

            $tiempo = 'Reciente';
            if (!empty($r['creado_en'])) {
                $ts = strtotime($r['creado_en']);
                $diff = time() - $ts;
                if ($diff < 60) {
                    $tiempo = 'Hace un momento';
                } elseif ($diff < 3600) {
                    $mins = max(1, floor($diff / 60));
                    $tiempo = "Hace {$mins} min";
                } elseif ($diff < 86400) {
                    $hrs = floor($diff / 3600);
                    $tiempo = "Hace {$hrs} h";
                } else {
                    $dias = floor($diff / 86400);
                    if ($dias < 7) {
                        $tiempo = "Hace {$dias} d";
                    } else {
                        $tiempo = date('d/m/Y', $ts);
                    }
                }
            }
            $r['tiempo_relativo'] = $tiempo;
            $permitidas[] = $r;

            if (count($permitidas) >= (int)$limite) {
                break;
            }
        }

        return [
            'notificaciones' => $permitidas,
            'total_no_leidas' => $noLeidas
        ];
    } catch (Throwable $e) {
        return ['notificaciones' => [], 'total_no_leidas' => 0];
    }
}

function marcarNotificacionLeida($notificacionId, $usuarioId = null, $pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return false;
    asegurarTablaNotificaciones($pdo);

    if ($usuarioId === null) {
        $usuarioId = $_SESSION['usuario_id'] ?? 0;
    }
    $usuarioId = (int)$usuarioId;
    $notificacionId = (int)$notificacionId;
    if ($notificacionId <= 0 || $usuarioId <= 0) return false;

    try {
        $driver = '';
        try { $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?: ''); } catch (Throwable $t) {}

        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("INSERT OR IGNORE INTO notificaciones_lecturas (notificacion_id, usuario_id, leido_en) VALUES (?, ?, ?)");
        } else {
            $stmt = $pdo->prepare("INSERT INTO notificaciones_lecturas (notificacion_id, usuario_id, leido_en) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE leido_en = VALUES(leido_en)");
        }
        return $stmt->execute([$notificacionId, $usuarioId, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Marca todas las notificaciones permitidas como leídas para un usuario
 */
function marcarTodasNotificacionesLeidas($usuarioId = null, $pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return false;
    $res = obtenerNotificacionesUsuario($usuarioId, 100, $pdo);
    $notifs = $res['notificaciones'] ?? [];
    foreach ($notifs as $n) {
        if (empty($n['leido'])) {
            marcarNotificacionLeida($n['id'], $usuarioId, $pdo);
        }
    }
    return true;
}

/**
 * Auto-Instala o asegura la existencia de campos del Servidor Local en agencias y tabla de reportes_agencia_datos
 */
function asegurarTablasReportesAgencia($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?: '');
        } catch (Throwable $t) {}

        // 1. Columnas para enlace con Servidor Local en agencias
        $cols = [
            'local_db_host'               => 'VARCHAR(150) DEFAULT "127.0.0.1"',
            'local_db_port'               => 'VARCHAR(10) DEFAULT "3306"',
            'local_db_name'               => 'VARCHAR(100) NULL',
            'local_db_user'               => 'VARCHAR(100) NULL',
            'local_db_pass'               => 'VARCHAR(255) NULL',
            'local_tipo_db'               => 'VARCHAR(50) DEFAULT "mysql"',
            'local_api_token'             => 'VARCHAR(150) NULL',
            'local_servidor_url'          => 'TEXT NULL',
            'local_ultima_sincronizacion' => 'DATETIME NULL',
            'local_ultimo_estado_sync'    => 'TEXT NULL'
        ];

        foreach ($cols as $colName => $colDef) {
            try {
                if ($driver === 'sqlite') {
                    $pdo->exec("ALTER TABLE agencias ADD COLUMN {$colName} TEXT");
                } else {
                    $pdo->exec("ALTER TABLE `agencias` ADD COLUMN `{$colName}` {$colDef}");
                }
            } catch (Throwable $t) {}
        }

        // 2. Tabla para almacenar datos de reportes recibidos desde el servidor local
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS reportes_agencia_datos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tipo_reporte TEXT NOT NULL,
                    folio_referencia TEXT,
                    titulo TEXT NOT NULL,
                    datos_json TEXT,
                    resumen TEXT,
                    monto REAL DEFAULT 0.0,
                    fecha_documento DATE,
                    estatus TEXT DEFAULT 'Activo',
                    sincronizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS reportes_inventario_autos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    cve_almacen TEXT,
                    nombre_almacen TEXT,
                    inventario TEXT,
                    descripcion TEXT,
                    chasis TEXT UNIQUE,
                    color TEXT,
                    motor TEXT,
                    equipamiento TEXT,
                    marca TEXT,
                    anio TEXT,
                    status TEXT DEFAULT 'Disponible',
                    precio_venta REAL DEFAULT 0.0,
                    costo_inventario REAL DEFAULT 0.0,
                    importe_inventario REAL DEFAULT 0.0,
                    fecha_alta DATETIME,
                    datos_json TEXT,
                    sincronizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS reportes_ordenes_servicio (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    almacen TEXT,
                    no_orden TEXT UNIQUE,
                    cve_estatus TEXT,
                    descripcion_estatus TEXT,
                    cve_tipo_orden TEXT,
                    tipo_orden TEXT,
                    tipo_pago TEXT,
                    no_factura TEXT,
                    fecha_alta DATETIME,
                    hora_inicio TEXT,
                    fecha_promesa DATETIME,
                    fecha_entrega DATETIME,
                    hora_fin TEXT,
                    num_cliente TEXT,
                    cliente TEXT,
                    rfc TEXT,
                    telefono TEXT,
                    vin_chasis TEXT,
                    placas TEXT,
                    modelo TEXT,
                    ano TEXT,
                    color TEXT,
                    kilometraje TEXT,
                    cve_asesor TEXT,
                    nombre_asesor TEXT,
                    usuario_registro TEXT,
                    dias_abierta INTEGER DEFAULT 0,
                    estatus_tiempo TEXT,
                    datos_json TEXT,
                    sincronizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `reportes_agencia_datos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `tipo_reporte` VARCHAR(100) NOT NULL,
                    `folio_referencia` VARCHAR(100) NULL,
                    `titulo` VARCHAR(255) NOT NULL,
                    `datos_json` LONGTEXT NULL,
                    `resumen` TEXT NULL,
                    `monto` DECIMAL(14,2) DEFAULT 0.00,
                    `fecha_documento` DATE NULL,
                    `estatus` VARCHAR(50) DEFAULT 'Activo',
                    `sincronizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_rep_tipo` (`tipo_reporte`),
                    INDEX `idx_rep_folio` (`folio_referencia`),
                    INDEX `idx_rep_fecha` (`fecha_documento`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `reportes_inventario_autos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `cve_almacen` VARCHAR(50) NULL,
                    `nombre_almacen` VARCHAR(150) NULL,
                    `inventario` VARCHAR(50) NULL,
                    `descripcion` VARCHAR(255) NULL,
                    `chasis` VARCHAR(100) NULL,
                    `color` VARCHAR(50) NULL,
                    `motor` VARCHAR(100) NULL,
                    `equipamiento` TEXT NULL,
                    `marca` VARCHAR(50) NULL,
                    `anio` VARCHAR(20) NULL,
                    `status` VARCHAR(50) DEFAULT 'Disponible',
                    `precio_venta` DECIMAL(14,2) DEFAULT 0.00,
                    `costo_inventario` DECIMAL(14,2) DEFAULT 0.00,
                    `importe_inventario` DECIMAL(14,2) DEFAULT 0.00,
                    `fecha_alta` DATETIME NULL,
                    `datos_json` LONGTEXT NULL,
                    `sincronizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY `uk_chasis` (`chasis`),
                    INDEX `idx_inv_alm` (`cve_almacen`),
                    INDEX `idx_inv_marca` (`marca`),
                    INDEX `idx_inv_anio` (`anio`),
                    INDEX `idx_inv_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `reportes_ordenes_servicio` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `almacen` VARCHAR(50) NULL,
                    `no_orden` VARCHAR(50) NOT NULL,
                    `cve_estatus` VARCHAR(20) NULL,
                    `descripcion_estatus` VARCHAR(100) NULL,
                    `cve_tipo_orden` VARCHAR(20) NULL,
                    `tipo_orden` VARCHAR(100) NULL,
                    `tipo_pago` VARCHAR(50) NULL,
                    `no_factura` VARCHAR(50) NULL,
                    `fecha_alta` DATETIME NULL,
                    `hora_inicio` VARCHAR(20) NULL,
                    `fecha_promesa` DATETIME NULL,
                    `fecha_entrega` DATETIME NULL,
                    `hora_fin` VARCHAR(20) NULL,
                    `num_cliente` VARCHAR(50) NULL,
                    `cliente` VARCHAR(255) NULL,
                    `rfc` VARCHAR(30) NULL,
                    `telefono` VARCHAR(50) NULL,
                    `vin_chasis` VARCHAR(100) NULL,
                    `placas` VARCHAR(50) NULL,
                    `modelo` VARCHAR(150) NULL,
                    `ano` VARCHAR(20) NULL,
                    `color` VARCHAR(50) NULL,
                    `kilometraje` VARCHAR(50) NULL,
                    `cve_asesor` VARCHAR(50) NULL,
                    `nombre_asesor` VARCHAR(200) NULL,
                    `usuario_registro` VARCHAR(100) NULL,
                    `dias_abierta` INT DEFAULT 0,
                    `estatus_tiempo` VARCHAR(50) NULL,
                    `datos_json` LONGTEXT NULL,
                    `sincronizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY `uk_no_orden` (`no_orden`),
                    INDEX `idx_ord_alm` (`almacen`),
                    INDEX `idx_ord_status` (`cve_estatus`),
                    INDEX `idx_ord_tipo` (`cve_tipo_orden`),
                    INDEX `idx_ord_fecha` (`fecha_alta`),
                    INDEX `idx_ord_asesor` (`cve_asesor`),
                    INDEX `idx_ord_dias` (`dias_abierta`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}

        // 3. Generar token por defecto si la agencia no tiene uno
        try {
            $stmtTk = $pdo->query("SELECT id, local_api_token FROM agencias ORDER BY id ASC LIMIT 1");
            $ag = $stmtTk ? $stmtTk->fetch(PDO::FETCH_ASSOC) : null;
            if ($ag && empty($ag['local_api_token'])) {
                $tokenGen = 'TK_LOCAL_' . strtoupper(bin2hex(random_bytes(8)));
                $stmtUp = $pdo->prepare("UPDATE agencias SET local_api_token = ? WHERE id = ?");
                $stmtUp->execute([$tokenGen, $ag['id']]);
            }
        } catch (Throwable $t) {}

    } catch (Throwable $e) {}
}

/**
 * Auto-Instala o asegura la existencia de las 10 tablas de inventario en MySQL / SQLite
 */
function asegurarTablasEquipos($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $drvErr) {}

        if ($driver === 'sqlite') {
            // Tablas SQLite Directas para Entorno Local
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS inv_equipos_vw (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, usuario TEXT, nombre_equipo TEXT,
                    estado TEXT DEFAULT 'Activo', tipo_equipo TEXT DEFAULT 'Desktop', marca TEXT, modelo TEXT, expediente_completo TEXT, dominio TEXT,
                    logmein TEXT, serie TEXT, dd TEXT, procesador TEXT, ghz TEXT, ram TEXT, direccion_mac TEXT, mac_wifi TEXT,
                    mac_ethernet TEXT, sistema_op TEXT, fecha_compra DATE, folio_factura TEXT, inicio_garantia DATE,
                    fin_garantia DATE, garantia2 TEXT, renovacion_equipo TEXT, usuario_equipo_dominio TEXT, contrasena TEXT,
                    office TEXT, serie_office TEXT, costo_licencia_office TEXT, clave_candado TEXT, gds TEXT, por_usuario TEXT, equipo TEXT, remoto TEXT,
                    contrasena_remoto TEXT, correo TEXT, correo_oficial_vw TEXT, correo_oficial_seat TEXT,
                    correo_oficial_planta TEXT, extension TEXT, compra TEXT, proveedor TEXT, antivirus TEXT,
                    dia_respaldo TEXT, hora_respaldo TEXT, no_break TEXT, modelo_nobreak TEXT, serie_nobreak TEXT,
                    columna1 TEXT, motivo_baja TEXT, puerto_patch_panel TEXT, puerto_sw TEXT, numero_nodo TEXT,
                    factura_url TEXT, responsiva_url TEXT, costo TEXT, foto_equipo TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_equipos_baja (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, usuario TEXT, nombre_equipo TEXT,
                    estado TEXT DEFAULT 'Baja', tipo_equipo TEXT, marca TEXT, modelo TEXT, expediente_completo TEXT, dominio TEXT, logmein TEXT,
                    serie TEXT, dd TEXT, procesador TEXT, ghz TEXT, ram TEXT, direccion_mac TEXT, mac_wifi TEXT,
                    mac_ethernet TEXT, sistema_op TEXT, fecha_compra DATE, folio_factura TEXT, inicio_garantia DATE,
                    fin_garantia DATE, garantia2 TEXT, renovacion_equipo TEXT, usuario_equipo_dominio TEXT, contrasena TEXT,
                    office TEXT, serie_office TEXT, costo_licencia_office TEXT, clave_candado TEXT, gds TEXT, por_usuario TEXT, equipo TEXT, remoto TEXT,
                    contrasena_remoto TEXT, correo TEXT, correo_oficial_vw TEXT, correo_oficial_seat TEXT,
                    correo_oficial_planta TEXT, extension TEXT, compra TEXT, proveedor TEXT, antivirus TEXT,
                    dia_respaldo TEXT, hora_respaldo TEXT, no_break TEXT, modelo_nobreak TEXT, serie_nobreak TEXT,
                    columna1 TEXT, motivo_baja TEXT, puerto_patch_panel TEXT, puerto_sw TEXT, numero_nodo TEXT,
                    factura_url TEXT, responsiva_url TEXT, costo TEXT, foto_equipo TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_nobreak_baja (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, usuario TEXT, nombre_equipo TEXT,
                    serie_nobreak TEXT, modelo_nobreak TEXT, motivo_baja TEXT, fecha_baja DATE,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_equipos_corp (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, usuario TEXT, nombre_equipo TEXT,
                    estado TEXT DEFAULT 'Activo', tipo_equipo TEXT, dominio TEXT, logmein TEXT, serie TEXT, dd TEXT,
                    procesador TEXT, ghz TEXT, ram TEXT, direccion_mac TEXT, mac_wifi TEXT, mac_ethernet TEXT,
                    sistema_op TEXT, fecha_compra DATE, folio_factura TEXT, inicio_garantia DATE, fin_garantia DATE,
                    garantia TEXT, renovacion_equipo TEXT, usuario_equipo TEXT, contrasena TEXT, office TEXT,
                    serie_office TEXT, clave_candado TEXT, gds TEXT, correo TEXT, correo_oficial_vw TEXT,
                    correo_oficial_seat TEXT, extension TEXT, compra TEXT, proveedor TEXT, antivirus TEXT,
                    dia_respaldo TEXT, hora_respaldo TEXT, no_break TEXT, modelo_nobreak TEXT, serie_nobreak TEXT,
                    expediente_completo TEXT, columna1 TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_dispositivos_moviles (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, nombre TEXT, tablet TEXT,
                    celular TEXT, pantalla TEXT, contrasena TEXT, serie TEXT, rom TEXT, ram TEXT, android TEXT,
                    mail TEXT, mac TEXT, plan TEXT, factura TEXT, fecha_compra DATE, proveedor TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_archivo (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, nombre TEXT, monitor TEXT,
                    pulgadas TEXT, serie TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_monitores (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, nombre TEXT, monitor TEXT,
                    pulgadas TEXT, serie TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_dvr_camaras (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, camaras TEXT, dvr TEXT, ip TEXT, numero_serie TEXT,
                    almacenamiento TEXT, contrasena_dvr TEXT, contrasena_camara TEXT, cam_totales_ip INTEGER DEFAULT 0,
                    disponibles_ip INTEGER DEFAULT 0, cam_totales_analogicas INTEGER DEFAULT 0, disponibles INTEGER DEFAULT 0,
                    modelo TEXT, nombre TEXT, capacidad_actual TEXT, cotizar TEXT, maximo_por_disco TEXT,
                    capacidad_discos TEXT, tiene_actual TEXT, numero_discos TEXT, usuario_dvr TEXT, dias_grabacion TEXT,
                    tipo_registro TEXT, dvr_vinculado TEXT, costo TEXT, foto_equipo TEXT, columna1 TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_site_vw (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, departamento TEXT, puesto TEXT, usuario TEXT, nombre_equipo TEXT,
                    estado TEXT DEFAULT 'Activo', equipo TEXT, modelo TEXT, serie TEXT, fecha_compra DATE,
                    folio_factura TEXT, actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS inv_licencias_office (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, licencia TEXT, area TEXT, puesto TEXT, nombre TEXT,
                    serie_equipo TEXT, nombre_equipo TEXT, serie_licencia TEXT, factura TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            // MySQL cPanel execution
            $sqlPath = __DIR__ . '/database/schema_equipos.sql';
            if (file_exists($sqlPath)) {
                $sql = file_get_contents($sqlPath);
                $queries = array_filter(array_map('trim', explode(';', $sql)));
                foreach ($queries as $q) {
                    if (!empty($q)) {
                        try {
                            $pdo->exec($q);
                        } catch (Throwable $qErr) {}
                    }
                }
            }
        }

        // Asegurar la existencia de las nuevas columnas para compatibilidad
        $nuevasColumnas = ['garantia2', 'garantia', 'contrasena_remoto', 'contrasena_gds', 'correo_oficial_planta', 'motivo_baja', 'puerto_patch_panel', 'puerto_sw', 'numero_nodo', 'factura_url', 'responsiva_url', 'costo', 'foto_equipo', 'dvr_vinculado', 'tipo_registro', 'dias_grabacion', 'usuario_dvr', 'numero_discos', 'canal_analogico', 'canal_ip', 'ubicacion', 'foto_vista_camara', 'subtipo_camara', 'fabricante', 'folio_factura', 'mac_ethernet', 'mac_wifi', 'cantidad_puertos', 'velocidad_puertos', 'tipo_switch', 'firmware_version', 'posicion_rack', 'sistema_op', 'procesador', 'ram', 'almacenamiento', 'cantidad_discos', 'tipo_servidor', 'funcion_servicio', 'ambiente', 'criticidad', 'bahias_nas', 'capacidad_disco_ind', 'capacidad_disponible', 'config_raid', 'tipo_discos', 'protocolos_nas', 'proveedor', 'tipo_enlace', 'ancho_banda', 'simetria_enlace', 'tipo_conexion', 'numero_contrato', 'numero_cuenta', 'circuit_id', 'soporte_contacto', 'ip_publica', 'ip_local', 'unifi_os_ver', 'controller_ver', 'velocidad_enlace', 'ssids', 'vlans', 'poe', 'controlador_ap', 'capacidad_va', 'capacidad_w', 'tipo_ups', 'voltaje_entrada', 'voltaje_salida', 'cant_baterias', 'specs_baterias', 'fecha_bateria', 'autonomia', 'imei_1', 'imei_2', 'numero_telefonico', 'color', 'accesorios', 'fecha_asignacion', 'tiene_plan_celular', 'vencimiento_plan', 'proveedor_plan', 'numero_contrato_plan', 'estado_fisico', 'tamano_pantalla', 'resolucion', 'subtipo_dispositivo', 'especificaciones', 'observaciones', 'marca', 'modelo', 'modelo_exacto', 'fecha_adquisicion', 'contrato', 'usuario_impresora', 'contrasena_impresora', 'usuario_impresora_web', 'contrasena_impresora_web', 'ip', 'usuario_equipo_dominio', 'costo_licencia_office', 'costo_office'];
        $todasLasTablasInv = ['inv_equipos_vw', 'inv_equipos_baja', 'inv_equipos_corp', 'inv_nobreak_baja', 'inv_site_vw', 'inv_dispositivos_moviles', 'inv_archivo', 'inv_monitores', 'inv_dvr_camaras', 'inv_licencias_office'];
        foreach ($todasLasTablasInv as $tbl) {
            foreach ($nuevasColumnas as $col) {
                try {
                    $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `$col` TEXT");
                } catch (Throwable $e) {}
            }
        }
    } catch (Throwable $e) {
        // Fallback silencioso
    }
}

/**
 * Auto-Instala o asegura la existencia de las tablas del módulo de Infraestructura de TI
 */
function asegurarTablasInfraestructura($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $drvErr) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS infra_diagramas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    titulo TEXT NOT NULL,
                    tipo TEXT DEFAULT 'Red / Topología',
                    version TEXT DEFAULT '1.0',
                    archivo_url TEXT NOT NULL,
                    descripcion TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS infra_site (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre_site TEXT NOT NULL,
                    ubicacion TEXT,
                    tipo_espacio TEXT DEFAULT 'SITE Principal',
                    temperatura_objetivo TEXT,
                    aire_acondicionado TEXT,
                    btu TEXT,
                    aire_estatus TEXT DEFAULT 'Operativo',
                    ups_principal TEXT,
                    cap_ups TEXT,
                    planta_luz TEXT,
                    control_acceso TEXT,
                    contra_incendio TEXT,
                    foto_site TEXT,
                    observaciones TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS infra_red_idf (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre_idf TEXT NOT NULL,
                    ubicacion TEXT,
                    rango_ips TEXT,
                    vlans TEXT,
                    switch_principal TEXT,
                    no_puertos TEXT,
                    no_racks TEXT,
                    estatus TEXT DEFAULT 'Activo',
                    foto_idf TEXT,
                    notas TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS infra_planos_2d (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre_plano TEXT NOT NULL,
                    imagen_fondo_url TEXT,
                    ancho_canvas INTEGER DEFAULT 1200,
                    alto_canvas INTEGER DEFAULT 800,
                    elementos_json TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS infra_nodos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    codigo_nodo TEXT NOT NULL,
                    tipo_nodo TEXT DEFAULT 'Voz y Datos',
                    ubicacion TEXT,
                    patch_panel TEXT,
                    switch_puerto TEXT,
                    vlan TEXT,
                    estatus TEXT DEFAULT 'Activo',
                    notas TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS infra_vlans (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    vlan_id INTEGER NOT NULL,
                    nombre_vlan TEXT NOT NULL,
                    subred TEXT,
                    gateway TEXT,
                    dhcp_rango TEXT,
                    descripcion TEXT,
                    estatus TEXT DEFAULT 'Activa',
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `infra_diagramas` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `titulo` VARCHAR(150) NOT NULL,
                  `tipo` VARCHAR(100) DEFAULT 'Red / Topología',
                  `version` VARCHAR(50) DEFAULT '1.0',
                  `archivo_url` VARCHAR(255) NOT NULL,
                  `descripcion` TEXT,
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `infra_site` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `nombre_site` VARCHAR(150) NOT NULL,
                  `ubicacion` VARCHAR(200),
                  `tipo_espacio` VARCHAR(100) DEFAULT 'SITE Principal',
                  `temperatura_objetivo` VARCHAR(100),
                  `aire_acondicionado` VARCHAR(150),
                  `btu` VARCHAR(50),
                  `aire_estatus` VARCHAR(50) DEFAULT 'Operativo',
                  `ups_principal` VARCHAR(150),
                  `cap_ups` VARCHAR(50),
                  `planta_luz` VARCHAR(150),
                  `control_acceso` VARCHAR(150),
                  `contra_incendio` VARCHAR(150),
                  `foto_site` VARCHAR(255),
                  `observaciones` TEXT,
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `infra_red_idf` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `nombre_idf` VARCHAR(150) NOT NULL,
                  `ubicacion` VARCHAR(200),
                  `rango_ips` VARCHAR(150),
                  `vlans` VARCHAR(200),
                  `switch_principal` VARCHAR(150),
                  `no_puertos` VARCHAR(50),
                  `no_racks` VARCHAR(50),
                  `estatus` VARCHAR(50) DEFAULT 'Activo',
                  `foto_idf` VARCHAR(255),
                  `notas` TEXT,
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `infra_planos_2d` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `nombre_plano` VARCHAR(150) NOT NULL,
                  `imagen_fondo_url` VARCHAR(255),
                  `ancho_canvas` INT DEFAULT 1200,
                  `alto_canvas` INT DEFAULT 800,
                  `elementos_json` LONGTEXT,
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `infra_nodos` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `codigo_nodo` VARCHAR(100) NOT NULL,
                  `tipo_nodo` VARCHAR(100) DEFAULT 'Voz y Datos',
                  `ubicacion` VARCHAR(200),
                  `patch_panel` VARCHAR(150),
                  `switch_puerto` VARCHAR(150),
                  `vlan` VARCHAR(100),
                  `estatus` VARCHAR(50) DEFAULT 'Activo',
                  `notas` TEXT,
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `infra_vlans` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `vlan_id` INT NOT NULL,
                  `nombre_vlan` VARCHAR(150) NOT NULL,
                  `subred` VARCHAR(100),
                  `gateway` VARCHAR(100),
                  `dhcp_rango` VARCHAR(150),
                  `descripcion` TEXT,
                  `estatus` VARCHAR(50) DEFAULT 'Activa',
                  `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar que la columna monitorear exista en respaldos_equipos
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}
    } catch (Throwable $e) {}
}

/**
 * Catálogo maestro de paletas y temas obscuros institucionales
 */
/**
 * Auto-Instala o asegura la existencia de las tablas del módulo de Respaldos NAS
 */
function asegurarTablasRespaldos($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;
    try {
        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $drvErr) {}

        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS respaldos_nas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre TEXT NOT NULL,
                    ip_ruta_red TEXT NOT NULL,
                    usuario_smb TEXT,
                    password_smb TEXT,
                    marca TEXT DEFAULT 'QNAP',
                    estatus INTEGER DEFAULT 1,
                    notas TEXT,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS respaldos_carpetas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nas_id INTEGER NOT NULL,
                    nombre_carpeta TEXT NOT NULL,
                    ruta_relativa TEXT,
                    area_nombre TEXT DEFAULT 'General',
                    monitorear INTEGER DEFAULT 1,
                    es_sistema INTEGER DEFAULT 0,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS respaldos_equipos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre_equipo TEXT NOT NULL UNIQUE,
                    usuario_responsable TEXT,
                    area_nombre TEXT DEFAULT 'General',
                    nas_id INTEGER,
                    carpeta_id INTEGER,
                    ruta_origen TEXT,
                    ultimo_respaldo DATETIME,
                    archivo_reciente TEXT,
                    tamano_bytes INTEGER DEFAULT 0,
                    estado TEXT DEFAULT 'critico',
                    dias_sin_respaldo INTEGER DEFAULT 0,
                    tiene_temporales INTEGER DEFAULT 0,
                    detalles_temporales TEXT,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS respaldos_historial (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    equipo_id INTEGER,
                    nombre_equipo TEXT NOT NULL,
                    nas_id INTEGER,
                    fecha DATE NOT NULL,
                    fecha_hora DATETIME NOT NULL,
                    estado TEXT NOT NULL,
                    archivo_nombre TEXT,
                    tamano_bytes INTEGER DEFAULT 0,
                    duracion_seg INTEGER DEFAULT 0,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS respaldos_config (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    clave TEXT NOT NULL UNIQUE,
                    valor TEXT NOT NULL,
                    descripcion TEXT
                );

                CREATE TABLE IF NOT EXISTS respaldos_areas_politicas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    area_nombre TEXT NOT NULL UNIQUE,
                    dias_programados TEXT DEFAULT 'Vie',
                    frecuencia TEXT DEFAULT 'semanal',
                    aplica_esta_semana INTEGER DEFAULT 1,
                    semanas_mes_aplica TEXT DEFAULT 'S1,S2,S3,S4,S5',
                    motivo_exencion TEXT,
                    notas TEXT,
                    creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `respaldos_nas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `nombre` VARCHAR(100) NOT NULL,
                    `ip_ruta_red` VARCHAR(255) NOT NULL,
                    `usuario_smb` VARCHAR(100) NULL,
                    `password_smb` VARCHAR(255) NULL,
                    `marca` VARCHAR(50) DEFAULT 'QNAP',
                    `estatus` TINYINT(1) DEFAULT 1,
                    `notas` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `respaldos_carpetas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `nas_id` INT NOT NULL,
                    `nombre_carpeta` VARCHAR(255) NOT NULL,
                    `ruta_relativa` VARCHAR(255) NULL,
                    `area_nombre` VARCHAR(100) DEFAULT 'General',
                    `monitorear` TINYINT(1) DEFAULT 1,
                    `es_sistema` TINYINT(1) DEFAULT 0,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX `idx_nas_monitorear` (`nas_id`, `monitorear`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `respaldos_equipos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `nombre_equipo` VARCHAR(100) NOT NULL,
                    `usuario_responsable` VARCHAR(150) NULL,
                    `area_nombre` VARCHAR(100) DEFAULT 'General',
                    `nas_id` INT NULL,
                    `carpeta_id` INT NULL,
                    `ruta_origen` VARCHAR(255) NULL,
                    `ultimo_respaldo` DATETIME NULL,
                    `archivo_reciente` VARCHAR(255) NULL,
                    `tamano_bytes` BIGINT DEFAULT 0,
                    `estado` ENUM('exitoso', 'vencido', 'critico', 'incompleto') DEFAULT 'critico',
                    `dias_sin_respaldo` INT DEFAULT 0,
                    `tiene_temporales` TINYINT(1) DEFAULT 0,
                    `detalles_temporales` TEXT NULL,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `uq_nombre_equipo` (`nombre_equipo`),
                    INDEX `idx_estado` (`estado`),
                    INDEX `idx_area` (`area_nombre`),
                    INDEX `idx_nas` (`nas_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `respaldos_historial` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `equipo_id` INT NULL,
                    `nombre_equipo` VARCHAR(100) NOT NULL,
                    `nas_id` INT NULL,
                    `fecha` DATE NOT NULL,
                    `fecha_hora` DATETIME NOT NULL,
                    `estado` ENUM('exitoso', 'vencido', 'critico', 'incompleto') NOT NULL,
                    `archivo_nombre` VARCHAR(255) NULL,
                    `tamano_bytes` BIGINT DEFAULT 0,
                    `duracion_seg` INT DEFAULT 0,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_historial_equipo` (`nombre_equipo`, `fecha`),
                    INDEX `idx_historial_fecha` (`fecha`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `respaldos_config` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `clave` VARCHAR(50) NOT NULL UNIQUE,
                    `valor` TEXT NOT NULL,
                    `descripcion` VARCHAR(255) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `respaldos_areas_politicas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `area_nombre` VARCHAR(100) NOT NULL UNIQUE,
                    `dias_programados` VARCHAR(150) DEFAULT 'Vie',
                    `frecuencia` VARCHAR(50) DEFAULT 'semanal',
                    `aplica_esta_semana` TINYINT(1) DEFAULT 1,
                    `semanas_mes_aplica` VARCHAR(100) DEFAULT 'S1,S2,S3,S4,S5',
                    `motivo_exencion` VARCHAR(255) NULL,
                    `notas` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX `idx_area_nombre` (`area_nombre`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Asegurar columnas requeridas en tablas
        try {
            $pdo->exec("ALTER TABLE `respaldos_equipos` ADD COLUMN `monitorear` TINYINT(1) DEFAULT 1 AFTER `area_nombre`");
        } catch (Throwable $eMon) {}

        try {
            $pdo->exec("ALTER TABLE `respaldos_areas_politicas` ADD COLUMN `semanas_mes_aplica` VARCHAR(100) DEFAULT 'S1,S2,S3,S4,S5' AFTER `aplica_esta_semana`");
        } catch (Throwable $eSem) {}

        // Sembrar configuraciones iniciales
        $tokenDef = bin2hex(random_bytes(24));
        $configsDef = [
            'token_api_colector' => [$tokenDef, 'Token secreto Bearer para autenticación de scripts colectores LAN'],
            'umbral_alerta_horas' => ['168', 'Horas transcurridas para considerar un respaldo semanal como en alerta (7 días / Amarillo)'],
            'umbral_critico_horas' => ['240', 'Horas transcurridas para considerar un respaldo semanal como crítico (10 días / Rojo)'],
            'tamano_minimo_valido_mb' => ['1', 'Tamaño mínimo en MB para validar que un archivo no está vacío o corrupto'],
            'patrones_descarte' => ['@Recycle,#snapshot,@Recently-Snapshot,.dropbox.cache,aquota.user,aquota.group,Thumbs.db,desktop.ini,.DS_Store', 'Carpetas y archivos del sistema a descartar automáticamente']
        ];

        foreach ($configsDef as $k => $c) {
            $stC = $pdo->prepare("SELECT id FROM respaldos_config WHERE clave = ?");
            $stC->execute([$k]);
            if (!$stC->fetch()) {
                $stIns = $pdo->prepare("INSERT INTO respaldos_config (clave, valor, descripcion) VALUES (?, ?, ?)");
                $stIns->execute([$k, $c[0], $c[1]]);
            }
        }

        // Mantenimiento y limpieza automática:
        // 1. Limpieza de respaldos y reparación automática de NAS IDs huérfanos
        try {
            $nasActivoId = $pdo->query("SELECT id FROM respaldos_nas WHERE estatus = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
            if ($nasActivoId) {
                $pdo->exec("UPDATE respaldos_equipos SET nas_id = $nasActivoId WHERE nas_id IS NULL OR nas_id NOT IN (SELECT id FROM respaldos_nas)");
                $pdo->exec("UPDATE respaldos_carpetas SET nas_id = $nasActivoId WHERE nas_id IS NULL OR nas_id NOT IN (SELECT id FROM respaldos_nas)");
            }
        } catch (Throwable $eClean1) {}

        // 2. Descartar cualquier carpeta o equipo detectado que NO pertenezca a NetBak
        try {
            $pdo->exec("DELETE FROM respaldos_carpetas WHERE LOWER(nombre_carpeta) NOT LIKE '%netbak%' AND LOWER(ruta_relativa) NOT LIKE '%netbak%'");
            $pdo->exec("DELETE FROM respaldos_equipos WHERE LOWER(ruta_origen) NOT LIKE '%netbak%' AND ruta_origen IS NOT NULL AND ruta_origen != ''");
        } catch (Throwable $eClean2) {}

        // 3. REGLA ESTRICTA: Eliminar carpetas o equipos que contengan '@' (ej. usuario@equipo)
        try {
            $pdo->exec("DELETE FROM respaldos_historial WHERE nombre_equipo LIKE '%@%'");
            $pdo->exec("DELETE FROM respaldos_equipos WHERE nombre_equipo LIKE '%@%' OR ruta_origen LIKE '%@%'");
            $pdo->exec("DELETE FROM respaldos_carpetas WHERE nombre_carpeta LIKE '%@%'");
        } catch (Throwable $eCleanAt) {}

        // 4. Estandarizar nombres de Áreas según la ruta UNC compartida (ej. CRMVw -> CRM, HyPVw -> HyP)
        try {
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'CRM' WHERE (ruta_origen LIKE '%CRMVw%' OR ruta_origen LIKE '%\\CRM%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'HyP' WHERE (ruta_origen LIKE '%HyPVw%' OR ruta_origen LIKE '%\\HyP%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Administración' WHERE (ruta_origen LIKE '%Administra%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Ventas' WHERE (ruta_origen LIKE '%Ventas%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Servicio' WHERE (ruta_origen LIKE '%ServicioVw%' OR ruta_origen LIKE '%\\Servicio\\%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Refacciones' WHERE (ruta_origen LIKE '%Refacciones%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Sistemas' WHERE (ruta_origen LIKE '%Sistemas%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Seminuevos' WHERE (ruta_origen LIKE '%Seminuevos%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'Servicios Financieros' WHERE (ruta_origen LIKE '%ServiciosFinancieros%')");
            $pdo->exec("UPDATE respaldos_equipos SET area_nombre = 'PLD' WHERE (ruta_origen LIKE '%\\PLD%')");

            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'CRM' WHERE nombre_carpeta LIKE '%CRM%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'HyP' WHERE nombre_carpeta LIKE '%HyP%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Administración' WHERE nombre_carpeta LIKE '%Administra%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Ventas' WHERE nombre_carpeta LIKE '%Ventas%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Servicio' WHERE nombre_carpeta LIKE '%ServicioVw%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Refacciones' WHERE nombre_carpeta LIKE '%Refacciones%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Sistemas' WHERE nombre_carpeta LIKE '%Sistemas%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Seminuevos' WHERE nombre_carpeta LIKE '%Seminuevos%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'Servicios Financieros' WHERE nombre_carpeta LIKE '%ServiciosFinancieros%'");
            $pdo->exec("UPDATE respaldos_carpetas SET area_nombre = 'PLD' WHERE nombre_carpeta LIKE '%PLD%'");
        } catch (Throwable $eAreas) {}

        // 5. Registrar y sincronizar automáticamente las áreas en respaldos_areas_politicas
        try {
            $stmtDistAreas = $pdo->query("
                SELECT DISTINCT area_nombre FROM respaldos_carpetas WHERE area_nombre IS NOT NULL AND area_nombre != ''
                UNION 
                SELECT DISTINCT area_nombre FROM respaldos_equipos WHERE area_nombre IS NOT NULL AND area_nombre != ''
            ");
            $distAreas = $stmtDistAreas ? $stmtDistAreas->fetchAll(PDO::FETCH_COLUMN) : [];
            $stmtCheckPol = $pdo->prepare("SELECT id FROM respaldos_areas_politicas WHERE area_nombre = ? LIMIT 1");
            $stmtInsPol = $pdo->prepare("INSERT INTO respaldos_areas_politicas (area_nombre, dias_programados, frecuencia, aplica_esta_semana, semanas_mes_aplica) VALUES (?, 'Vie', 'semanal', 1, 'S1,S2,S3,S4,S5')");
            foreach ($distAreas as $dA) {
                $dA = trim($dA);
                if (empty($dA)) continue;
                $stmtCheckPol->execute([$dA]);
                if (!$stmtCheckPol->fetchColumn()) {
                    $stmtInsPol->execute([$dA]);
                }
            }
        } catch (Throwable $eSyncPol) {}
    } catch (Throwable $e) {}
}

/**
 * Asegura la creación y auto-población de tablas del módulo Auditoría Interna
 * Soporta MySQL (cPanel) y SQLite (desarrollo local)
 */
function asegurarTablasAuditoriaInterna($pdo = null) {
    if (!$pdo) {
        global $pdo;
    }
    if (!$pdo) return;

    try {
        // 1. Asegurar directorios de almacenamiento de evidencias y responsivas firmadas
        $dirs = [
            __DIR__ . '/uploads/auditoria',
            __DIR__ . '/uploads/auditoria/responsivas',
            __DIR__ . '/uploads/auditoria/mantenimiento',
            __DIR__ . '/uploads/auditoria/gds_usuarios',
            __DIR__ . '/uploads/auditoria/gds_passwords',
            __DIR__ . '/uploads/auditoria/grp'
        ];
        foreach ($dirs as $d) {
            if (!is_dir($d)) {
                @mkdir($d, 0777, true);
            }
        }

        $driver = '';
        try {
            $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        } catch (Throwable $drvErr) {}

        if ($driver === 'sqlite') {
            // SQLite
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS audit_mantenimientos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    equipo_id INTEGER,
                    nombre_equipo TEXT NOT NULL,
                    area TEXT,
                    usuario_responsable TEXT,
                    tipo_mantenimiento TEXT DEFAULT 'Preventivo',
                    fecha_programada TEXT NOT NULL,
                    fecha_realizada TEXT,
                    frecuencia TEXT DEFAULT 'Semestral',
                    estado TEXT DEFAULT 'Programado',
                    tecnico_responsable TEXT,
                    observaciones TEXT,
                    evidencia_pdf_url TEXT,
                    creado_por TEXT,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS audit_correos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    nombre_colaborador TEXT NOT NULL,
                    correo TEXT NOT NULL,
                    area TEXT,
                    puesto TEXT,
                    tipo_cuenta TEXT DEFAULT 'Corporativo',
                    estado TEXT DEFAULT 'Activo',
                    fecha_alta TEXT,
                    fecha_baja TEXT,
                    motivo_baja TEXT,
                    contrasena_guardada TEXT,
                    observaciones TEXT,
                    usuario_id INTEGER,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS audit_licencias_office (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    codigo_licencia TEXT NOT NULL,
                    nombre_producto TEXT NOT NULL,
                    tipo_licencia TEXT DEFAULT 'Digital / ESD',
                    cuenta_microsoft TEXT,
                    equipo_asignado TEXT,
                    usuario_asignado TEXT,
                    area TEXT,
                    estado TEXT DEFAULT 'Activa',
                    fecha_compra TEXT,
                    fecha_vencimiento TEXT,
                    notas TEXT,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS audit_gds_usuarios (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    colaborador TEXT NOT NULL,
                    usuario_id INTEGER,
                    area TEXT,
                    puesto TEXT,
                    usuario_gds TEXT NOT NULL,
                    password_gds TEXT NOT NULL,
                    perfil_gds TEXT,
                    sucursal TEXT DEFAULT 'Matriz',
                    estado TEXT DEFAULT 'Activo',
                    fecha_asignacion TEXT,
                    responsiva_firmada_url TEXT,
                    notas TEXT,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS audit_gds_passwords_movimientos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tipo_movimiento TEXT NOT NULL,
                    descripcion_movimiento TEXT,
                    password_movimiento TEXT NOT NULL,
                    usuario_autorizado TEXT NOT NULL,
                    puesto_autorizado TEXT,
                    area TEXT,
                    nivel_seguridad TEXT DEFAULT 'Alto',
                    fecha_actualizacion TEXT,
                    fecha_vigencia TEXT,
                    estado TEXT DEFAULT 'Activo',
                    responsiva_firmada_url TEXT,
                    notas TEXT,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS audit_grp_usuarios (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    colaborador TEXT NOT NULL,
                    usuario_id INTEGER,
                    area TEXT,
                    puesto TEXT,
                    usuario_grp TEXT NOT NULL,
                    password_grp TEXT NOT NULL,
                    roles_grp TEXT NOT NULL,
                    modulos_permitidos TEXT,
                    fecha_alta TEXT,
                    estado TEXT DEFAULT 'Activo',
                    responsiva_firmada_url TEXT,
                    notas_auditoria TEXT,
                    creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
                    actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            // MySQL
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `audit_mantenimientos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `equipo_id` INT NULL,
                    `nombre_equipo` VARCHAR(100) NOT NULL,
                    `area` VARCHAR(100) NULL,
                    `usuario_responsable` VARCHAR(150) NULL,
                    `tipo_mantenimiento` VARCHAR(50) DEFAULT 'Preventivo',
                    `fecha_programada` DATE NOT NULL,
                    `fecha_realizada` DATE NULL,
                    `frecuencia` VARCHAR(50) DEFAULT 'Semestral',
                    `estado` VARCHAR(50) DEFAULT 'Programado',
                    `tecnico_responsable` VARCHAR(150) NULL,
                    `observaciones` TEXT NULL,
                    `evidencia_pdf_url` VARCHAR(255) NULL,
                    `creado_por` VARCHAR(100) NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `audit_correos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `nombre_colaborador` VARCHAR(150) NOT NULL,
                    `correo` VARCHAR(150) NOT NULL,
                    `area` VARCHAR(100) NULL,
                    `puesto` VARCHAR(100) NULL,
                    `tipo_cuenta` VARCHAR(50) DEFAULT 'Corporativo',
                    `estado` VARCHAR(50) DEFAULT 'Activo',
                    `fecha_alta` DATE NULL,
                    `fecha_baja` DATE NULL,
                    `motivo_baja` TEXT NULL,
                    `contrasena_guardada` VARCHAR(255) NULL,
                    `observaciones` TEXT NULL,
                    `usuario_id` INT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `audit_licencias_office` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `codigo_licencia` VARCHAR(100) NOT NULL,
                    `nombre_producto` VARCHAR(100) NOT NULL,
                    `tipo_licencia` VARCHAR(50) DEFAULT 'Digital / ESD',
                    `cuenta_microsoft` VARCHAR(150) NULL,
                    `equipo_asignado` VARCHAR(100) NULL,
                    `usuario_asignado` VARCHAR(150) NULL,
                    `area` VARCHAR(100) NULL,
                    `estado` VARCHAR(50) DEFAULT 'Activa',
                    `fecha_compra` DATE NULL,
                    `fecha_vencimiento` DATE NULL,
                    `notas` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `audit_gds_usuarios` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `colaborador` VARCHAR(150) NOT NULL,
                    `usuario_id` INT NULL,
                    `area` VARCHAR(100) NULL,
                    `puesto` VARCHAR(100) NULL,
                    `usuario_gds` VARCHAR(100) NOT NULL,
                    `password_gds` VARCHAR(255) NOT NULL,
                    `perfil_gds` VARCHAR(100) NULL,
                    `sucursal` VARCHAR(100) DEFAULT 'Matriz',
                    `estado` VARCHAR(50) DEFAULT 'Activo',
                    `fecha_asignacion` DATE NULL,
                    `responsiva_firmada_url` VARCHAR(255) NULL,
                    `notas` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `audit_gds_passwords_movimientos` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `tipo_movimiento` VARCHAR(150) NOT NULL,
                    `descripcion_movimiento` TEXT NULL,
                    `password_movimiento` VARCHAR(255) NOT NULL,
                    `usuario_autorizado` VARCHAR(150) NOT NULL,
                    `puesto_autorizado` VARCHAR(100) NULL,
                    `area` VARCHAR(100) NULL,
                    `nivel_seguridad` VARCHAR(50) DEFAULT 'Alto',
                    `fecha_actualizacion` DATE NULL,
                    `fecha_vigencia` DATE NULL,
                    `estado` VARCHAR(50) DEFAULT 'Activo',
                    `responsiva_firmada_url` VARCHAR(255) NULL,
                    `notas` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS `audit_grp_usuarios` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `colaborador` VARCHAR(150) NOT NULL,
                    `usuario_id` INT NULL,
                    `area` VARCHAR(100) NULL,
                    `puesto` VARCHAR(100) NULL,
                    `usuario_grp` VARCHAR(100) NOT NULL,
                    `password_grp` VARCHAR(255) NOT NULL,
                    `roles_grp` TEXT NOT NULL,
                    `modulos_permitidos` TEXT NULL,
                    `fecha_alta` DATE NULL,
                    `estado` VARCHAR(50) DEFAULT 'Activo',
                    `responsiva_firmada_url` VARCHAR(255) NULL,
                    `notas_auditoria` TEXT NULL,
                    `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // =====================================================================
        // AUTO-POBLACIÓN INTELIGENTE INICIAL (Evita que el módulo arranque vacío)
        // =====================================================================

        // 1. Población inicial de Correos (desde usuarios y equipos)
        try {
            $cantCorreos = (int)$pdo->query("SELECT COUNT(*) FROM audit_correos")->fetchColumn();
            if ($cantCorreos === 0) {
                $stmtInsC = $pdo->prepare("
                    INSERT INTO audit_correos (nombre_colaborador, correo, area, puesto, tipo_cuenta, estado, fecha_alta, contrasena_guardada, usuario_id)
                    VALUES (?, ?, ?, ?, ?, 'Activo', ?, ?, ?)
                ");

                // Desde usuarios
                try {
                    $stmtU = $pdo->query("SELECT id, nombre, email, area, puesto, contrasena_correo, creado_en FROM usuarios WHERE email IS NOT NULL AND email != ''");
                    if ($stmtU) {
                        $procesados = [];
                        while ($u = $stmtU->fetch(PDO::FETCH_ASSOC)) {
                            $em = strtolower(trim($u['email']));
                            if (!empty($em) && !isset($procesados[$em])) {
                                $procesados[$em] = true;
                                $nom = !empty($u['nombre']) ? trim($u['nombre']) : 'Colaborador';
                                $fAlta = !empty($u['creado_en']) ? substr($u['creado_en'], 0, 10) : date('Y-m-d');
                                $stmtInsC->execute([$nom, $em, $u['area'] ?: 'General', $u['puesto'] ?: 'Colaborador', 'Corporativo', $fAlta, $u['contrasena_correo'] ?? '', $u['id']]);
                            }
                        }
                    }
                } catch (Throwable $tu) {}

                // Desde inventario de equipos (si no estaba en usuarios)
                try {
                    $stmtEqC = $pdo->query("SELECT DISTINCT usuario, correo, departamento, puesto FROM inv_equipos_vw WHERE correo IS NOT NULL AND correo != ''");
                    if ($stmtEqC) {
                        while ($eq = $stmtEqC->fetch(PDO::FETCH_ASSOC)) {
                            $em = strtolower(trim($eq['correo']));
                            if (!empty($em) && !isset($procesados[$em])) {
                                $procesados[$em] = true;
                                $nom = !empty($eq['usuario']) ? trim($eq['usuario']) : 'Usuario Equipo';
                                $stmtInsC->execute([$nom, $em, $eq['departamento'] ?: 'General', $eq['puesto'] ?: 'Usuario', 'Corporativo', date('Y-m-d'), '', null]);
                            }
                        }
                    }
                } catch (Throwable $teq) {}
            }
        } catch (Throwable $eCorr) {}

        // 2. Población inicial de Contraseñas de Movimientos GDS (Operaciones Críticas)
        try {
            $cantPassGds = (int)$pdo->query("SELECT COUNT(*) FROM audit_gds_passwords_movimientos")->fetchColumn();
            if ($cantPassGds === 0) {
                $movimientosIniciales = [
                    [
                        'tipo' => 'Cancelación de Facturas y Notas de Crédito',
                        'desc' => 'Autorización requerida para anular comprobantes fiscales timbrados y refacturación.',
                        'pass' => 'CAN-FACT*' . date('Y'),
                        'usr'  => 'Gerente de Administración / Contabilidad',
                        'puesto' => 'Gerente Administrativo',
                        'area' => 'Administración',
                        'nivel' => 'Crítico'
                    ],
                    [
                        'tipo' => 'Modificación de Precios y Descuentos en Refacciones',
                        'desc' => 'Autorización de porcentajes de descuento sobre mostrador y taller que superen margen mínimo.',
                        'pass' => 'DESC-REF*' . date('Y'),
                        'usr'  => 'Gerente de Refacciones',
                        'puesto' => 'Gerente de Refacciones',
                        'area' => 'Refacciones',
                        'nivel' => 'Alto'
                    ],
                    [
                        'tipo' => 'Traspaso de Unidades e Inventario de Autos',
                        'desc' => 'Movimiento de vehículos nuevos o seminuevos entre agencias, bodegas o consignación.',
                        'pass' => 'TRASP-AUTO*' . date('Y'),
                        'usr'  => 'Gerente de Ventas / Logística',
                        'puesto' => 'Gerente de Ventas',
                        'area' => 'Ventas',
                        'nivel' => 'Crítico'
                    ],
                    [
                        'tipo' => 'Reapertura de Órdenes de Servicio Extemporáneas',
                        'desc' => 'Apertura de órdenes cerradas o concluidas para reclamos de garantía o ajustes técnicos.',
                        'pass' => 'ORD-SERV*' . date('Y'),
                        'usr'  => 'Gerente de Servicio',
                        'puesto' => 'Gerente de Servicio',
                        'area' => 'Servicio',
                        'nivel' => 'Alto'
                    ],
                    [
                        'tipo' => 'Corte de Caja y Ajustes de Saldos',
                        'desc' => 'Cierre forzoso de caja chica, diferencias de corte y condonación de recargos a clientes.',
                        'pass' => 'CAJA-AJUST*' . date('Y'),
                        'usr'  => 'Jefa de Caja General',
                        'puesto' => 'Encargada de Caja',
                        'area' => 'Administración',
                        'nivel' => 'Crítico'
                    ]
                ];

                $stmtInsP = $pdo->prepare("
                    INSERT INTO audit_gds_passwords_movimientos 
                    (tipo_movimiento, descripcion_movimiento, password_movimiento, usuario_autorizado, puesto_autorizado, area, nivel_seguridad, fecha_actualizacion, estado)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Activo')
                ");
                $hoy = date('Y-m-d');
                foreach ($movimientosIniciales as $m) {
                    $stmtInsP->execute([$m['tipo'], $m['desc'], $m['pass'], $m['usr'], $m['puesto'], $m['area'], $m['nivel'], $hoy]);
                }
            }
        } catch (Throwable $ePass) {}

        // 3. Población inicial de Usuarios GDS
        try {
            $cantGdsUsr = (int)$pdo->query("SELECT COUNT(*) FROM audit_gds_usuarios")->fetchColumn();
            if ($cantGdsUsr === 0) {
                // Si hay usuarios del portal, sembrar los primeros como usuarios GDS
                $stmtUsersG = $pdo->query("SELECT id, nombre, area, puesto FROM usuarios WHERE activo = 1 LIMIT 5");
                if ($stmtUsersG) {
                    $stmtInsG = $pdo->prepare("
                        INSERT INTO audit_gds_usuarios 
                        (colaborador, usuario_id, area, puesto, usuario_gds, password_gds, perfil_gds, sucursal, estado, fecha_asignacion)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'Matriz', 'Activo', ?)
                    ");
                    $hoy = date('Y-m-d');
                    while ($ug = $stmtUsersG->fetch(PDO::FETCH_ASSOC)) {
                        $loginGds = strtolower(substr(preg_replace('/[^a-zA-Z]/', '', $ug['nombre']), 0, 8));
                        if (empty($loginGds)) $loginGds = 'usr' . $ug['id'];
                        $stmtInsG->execute([
                            $ug['nombre'],
                            $ug['id'],
                            $ug['area'] ?: 'General',
                            $ug['puesto'] ?: 'Operativo',
                            $loginGds,
                            'Gds.' . date('Y') . '*' . $ug['id'],
                            'Acceso Operativo ' . ($ug['area'] ?: 'General'),
                            $hoy
                        ]);
                    }
                }
            }
        } catch (Throwable $eGdsUsr) {}

        // 4. Población inicial de Usuarios GRP
        try {
            $cantGrp = (int)$pdo->query("SELECT COUNT(*) FROM audit_grp_usuarios")->fetchColumn();
            if ($cantGrp === 0) {
                $stmtUsersGrp = $pdo->query("SELECT id, nombre, area, puesto FROM usuarios WHERE activo = 1 LIMIT 4");
                if ($stmtUsersGrp) {
                    $stmtInsGrp = $pdo->prepare("
                        INSERT INTO audit_grp_usuarios 
                        (colaborador, usuario_id, area, puesto, usuario_grp, password_grp, roles_grp, modulos_permitidos, fecha_alta, estado)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Activo')
                    ");
                    $hoy = date('Y-m-d');
                    while ($ugp = $stmtUsersGrp->fetch(PDO::FETCH_ASSOC)) {
                        $loginGrp = 'grp_' . strtolower(substr(preg_replace('/[^a-zA-Z]/', '', $ugp['nombre']), 0, 7));
                        $stmtInsGrp->execute([
                            $ugp['nombre'],
                            $ugp['id'],
                            $ugp['area'] ?: 'General',
                            $ugp['puesto'] ?: 'Analista',
                            $loginGrp,
                            'Grp#' . date('Y') . '$' . $ugp['id'],
                            'Consultas, Reportes, ' . ($ugp['area'] ?: 'General'),
                            'Facturación, Cobranza, Inventarios',
                            $hoy
                        ]);
                    }
                }
            }
        } catch (Throwable $eGrp) {}

        // 5. Población inicial de Licencias de Office (desde inv_licencias_office o baseline)
        try {
            $cantLic = (int)$pdo->query("SELECT COUNT(*) FROM audit_licencias_office")->fetchColumn();
            if ($cantLic === 0) {
                $stmtInsL = $pdo->prepare("
                    INSERT INTO audit_licencias_office 
                    (codigo_licencia, nombre_producto, tipo_licencia, cuenta_microsoft, equipo_asignado, usuario_asignado, area, estado, fecha_compra)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $hoy = date('Y-m-d');

                // Si existe inv_licencias_office
                $importado = false;
                try {
                    $stmtExistLic = $pdo->query("SELECT * FROM inv_licencias_office LIMIT 10");
                    if ($stmtExistLic) {
                        while ($lic = $stmtExistLic->fetch(PDO::FETCH_ASSOC)) {
                            $cod = $lic['clave_producto'] ?? ($lic['codigo'] ?? ($lic['serial'] ?? ''));
                            if (!empty($cod)) {
                                $stmtInsL->execute([
                                    $cod,
                                    $lic['producto'] ?? 'Microsoft 365 Business Standard',
                                    $lic['tipo'] ?? 'Digital / ESD',
                                    $lic['correo_cuenta'] ?? '',
                                    $lic['equipo'] ?? '',
                                    $lic['usuario'] ?? '',
                                    $lic['departamento'] ?? 'General',
                                    'Activa',
                                    $hoy
                                ]);
                                $importado = true;
                            }
                        }
                    }
                } catch (Throwable $teLic) {}

                if (!$importado) {
                    $baselineLics = [
                        ['M365-BS-9842-8812-7741', 'Microsoft 365 Business Standard', 'Suscripción Anual', 'sistemas@agenciagrupohuerta.com', 'SRV-AD-01', 'Administrador Sistemas', 'Sistemas', 'Activa'],
                        ['OF21-HB-4412-9981-3312', 'Office Hogar y Empresas 2021', 'Digital / ESD', 'gerencia.gral@agenciagrupohuerta.com', 'DIR-PC-01', 'Dirección General', 'Dirección', 'Activa'],
                        ['OF21-HB-8891-2244-1109', 'Office Hogar y Empresas 2021', 'Digital / ESD', 'contabilidad@agenciagrupohuerta.com', 'ADM-PC-02', 'Jefe Contabilidad', 'Administración', 'Activa'],
                        ['OF19-PR-5521-7711-4432', 'Office Professional Plus 2019', 'OEM / Volumen', 'ventas.coord@agenciagrupohuerta.com', 'VTA-PC-05', 'Coordinador Ventas', 'Ventas', 'Activa'],
                        ['M365-AP-3321-9988-5521', 'Microsoft 365 Apps for Enterprise', 'Suscripción Anual', 'refacciones@agenciagrupohuerta.com', 'REF-PC-01', 'Mostrador Refacciones', 'Refacciones', 'Activa']
                    ];
                    foreach ($baselineLics as $bl) {
                        $stmtInsL->execute([$bl[0], $bl[1], $bl[2], $bl[3], $bl[4], $bl[5], $bl[6], $bl[7], $hoy]);
                    }
                }
            }
        } catch (Throwable $eLic) {}

        // 6. Población inicial de Planes de Mantenimiento
        try {
            $cantMant = (int)$pdo->query("SELECT COUNT(*) FROM audit_mantenimientos")->fetchColumn();
            if ($cantMant === 0) {
                // Obtener algunos equipos del inventario
                $stmtEqM = null;
                try {
                    $stmtEqM = $pdo->query("SELECT id, nombre_equipo, departamento, usuario FROM inv_equipos_vw LIMIT 8");
                } catch (Throwable $te) {}

                $stmtInsM = $pdo->prepare("
                    INSERT INTO audit_mantenimientos 
                    (equipo_id, nombre_equipo, area, usuario_responsable, tipo_mantenimiento, fecha_programada, frecuencia, estado, tecnico_responsable, observaciones)
                    VALUES (?, ?, ?, ?, ?, ?, 'Semestral', ?, 'Soporte Sistemas', ?)
                ");

                $mesActual = date('Y-m');
                $diasProg = ['05', '12', '18', '24', '28'];

                if ($stmtEqM && ($rowsM = $stmtEqM->fetchAll(PDO::FETCH_ASSOC)) && count($rowsM) > 0) {
                    $idx = 0;
                    foreach ($rowsM as $em) {
                        $dia = $diasProg[$idx % count($diasProg)];
                        $fProg = "$mesActual-$dia";
                        $estado = ($idx === 0) ? 'Realizado' : (($idx === 1) ? 'En Proceso' : 'Programado');
                        $obs = ($idx === 0) ? 'Limpieza interna de disipadores, soplado, actualización de parches y antivirus completados.' : 'Mantenimiento preventivo semestral programado para hardware y software.';
                        $stmtInsM->execute([
                            $em['id'],
                            $em['nombre_equipo'],
                            $em['departamento'] ?: 'General',
                            $em['usuario'] ?: 'Responsable de área',
                            'Preventivo',
                            $fProg,
                            $estado,
                            $obs
                        ]);
                        $idx++;
                    }
                } else {
                    // Sembrar equipos muestra
                    $equiposMuestra = [
                        ['SRV-DATACENTER-01', 'Sistemas', 'Encargado de Sistemas', 'Preventivo', "$mesActual-08", 'Realizado', 'Limpieza y verificación de temperaturas de CPUs, ventiladores y discos.'],
                        ['ADM-FACT-01', 'Administración', 'Contadora General', 'Preventivo', "$mesActual-15", 'En Proceso', 'Mantenimiento preventivo, optimización de temporales de Windows y revisión de disco.'],
                        ['VTA-GERENCIA-01', 'Ventas', 'Gerente de Ventas', 'Preventivo', "$mesActual-22", 'Programado', 'Limpieza profunda de chasis y formateo preventivo programado.'],
                        ['REF-MOSTRADOR-01', 'Refacciones', 'Asesor de Mostrador', 'Correctivo', "$mesActual-25", 'Programado', 'Cambio de pasta térmica y revisión de fuente de poder.'],
                        ['SRV-TALLER-01', 'Servicio', 'Jefe de Taller', 'Preventivo', "$mesActual-28", 'Programado', 'Soplado de polvo ambiental de taller y lubricación de ventiladores.']
                    ];
                    foreach ($equiposMuestra as $eqM) {
                        $stmtInsM->execute([null, $eqM[0], $eqM[1], $eqM[2], $eqM[3], $eqM[4], $eqM[5], $eqM[6]]);
                    }
                }
            }
        } catch (Throwable $eMant) {}

    } catch (Throwable $eGlobal) {}
}

function obtenerCatalogoTemasOscuros() {
    return [
        'azul' => [
            'clave' => 'azul',
            'nombre' => 'Azul Obscuro (Medianoche)',
            'bg_dark' => '#040d1a',
            'bg_deep' => '#02070e',
            'bg_card' => '#08162a',
            'primary' => '#0284c7',
            'accent' => '#38bdf8',
            'secondary' => '#2563eb',
            'glow' => 'rgba(2, 132, 199, 0.45)',
            'glow_soft' => 'rgba(56, 189, 248, 0.22)',
            'border' => 'rgba(56, 189, 248, 0.25)',
            'three_p1' => '0x38bdf8',
            'three_p2' => '0x2563eb',
            'three_p3' => '0x818cf8',
            'hex_swatch' => '#0284c7'
        ],
        'rojo' => [
            'clave' => 'rojo',
            'nombre' => 'Rojo Obscuro (Borgoña / Carmesí)',
            'bg_dark' => '#140306',
            'bg_deep' => '#0a0103',
            'bg_card' => '#20080e',
            'primary' => '#e11d48',
            'accent' => '#fb7185',
            'secondary' => '#be123c',
            'glow' => 'rgba(225, 29, 72, 0.45)',
            'glow_soft' => 'rgba(251, 113, 133, 0.22)',
            'border' => 'rgba(251, 113, 133, 0.25)',
            'three_p1' => '0xfb7185',
            'three_p2' => '0xe11d48',
            'three_p3' => '0xf43f5e',
            'hex_swatch' => '#e11d48'
        ],
        'verde' => [
            'clave' => 'verde',
            'nombre' => 'Verde Obscuro (Esmeralda / Bosque)',
            'bg_dark' => '#03140c',
            'bg_deep' => '#010a06',
            'bg_card' => '#071f14',
            'primary' => '#059669',
            'accent' => '#34d399',
            'secondary' => '#047857',
            'glow' => 'rgba(5, 150, 105, 0.45)',
            'glow_soft' => 'rgba(52, 211, 153, 0.22)',
            'border' => 'rgba(52, 211, 153, 0.25)',
            'three_p1' => '0x34d399',
            'three_p2' => '0x10b981',
            'three_p3' => '0x059669',
            'hex_swatch' => '#059669'
        ],
        'morado' => [
            'clave' => 'morado',
            'nombre' => 'Morado Obscuro (Púrpura / Amatista)',
            'bg_dark' => '#0e041c',
            'bg_deep' => '#07010e',
            'bg_card' => '#170a2c',
            'primary' => '#7c3aed',
            'accent' => '#a78bfa',
            'secondary' => '#6d28d9',
            'glow' => 'rgba(124, 58, 237, 0.45)',
            'glow_soft' => 'rgba(167, 139, 250, 0.22)',
            'border' => 'rgba(167, 139, 250, 0.25)',
            'three_p1' => '0xa78bfa',
            'three_p2' => '0x8b5cf6',
            'three_p3' => '0xc084fc',
            'hex_swatch' => '#7c3aed'
        ],
        'ambar' => [
            'clave' => 'ambar',
            'nombre' => 'Ámbar Obscuro (Bronce / Oro Ejecutivo)',
            'bg_dark' => '#140d02',
            'bg_deep' => '#0a0601',
            'bg_card' => '#211606',
            'primary' => '#d97706',
            'accent' => '#fbbf24',
            'secondary' => '#b45309',
            'glow' => 'rgba(217, 119, 6, 0.45)',
            'glow_soft' => 'rgba(251, 191, 36, 0.22)',
            'border' => 'rgba(251, 191, 36, 0.25)',
            'three_p1' => '0xfbbf24',
            'three_p2' => '0xf59e0b',
            'three_p3' => '0xd97706',
            'hex_swatch' => '#d97706'
        ],
        'grafito' => [
            'clave' => 'grafito',
            'nombre' => 'Grafito Obscuro (Obsidiana / Titanio)',
            'bg_dark' => '#0a0c10',
            'bg_deep' => '#040507',
            'bg_card' => '#13161c',
            'primary' => '#475569',
            'accent' => '#94a3b8',
            'secondary' => '#334155',
            'glow' => 'rgba(71, 85, 105, 0.45)',
            'glow_soft' => 'rgba(148, 163, 184, 0.22)',
            'border' => 'rgba(148, 163, 184, 0.25)',
            'three_p1' => '0xe2e8f0',
            'three_p2' => '0x94a3b8',
            'three_p3' => '0x64748b',
            'hex_swatch' => '#475569'
        ]
    ];
}

/**
 * Obtiene el tema activo de la agencia desde BD o sesión
 */
function obtenerTemaColorActivo($pdo = null) {
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }

    $clave = 'azul';
    if (!empty($_SESSION['color_tema'])) {
        $clave = $_SESSION['color_tema'];
    } elseif ($pdo) {
        try {
            try { $pdo->exec("ALTER TABLE agencias ADD COLUMN color_tema VARCHAR(50) DEFAULT 'azul'"); } catch (Throwable $t) {}
            $stmt = $pdo->query("SELECT color_tema FROM agencias ORDER BY id ASC LIMIT 1");
            $col = $stmt ? $stmt->fetchColumn() : null;
            if (!empty($col)) {
                $clave = strtolower(trim($col));
                $_SESSION['color_tema'] = $clave;
            }
        } catch (Throwable $e) {}
    }

    $catalogo = obtenerCatalogoTemasOscuros();
    return $catalogo[$clave] ?? $catalogo['azul'];
}

/**
 * Inyecta los estilos CSS dinámicos para teñir el fondo y los componentes de todos los módulos
 */
function renderizarEstilosTemaGlobal($pdo = null) {
    $t = obtenerTemaColorActivo($pdo);
    ?>
    <style id="estilos-tema-portal-obscuro">
        :root {
            --portal-theme-bg: <?= $t['bg_dark']; ?>;
            --portal-theme-bg-deep: <?= $t['bg_deep']; ?>;
            --portal-theme-card-bg: <?= $t['bg_card']; ?>;
            --portal-theme-primary: <?= $t['primary']; ?>;
            --portal-theme-accent: <?= $t['accent']; ?>;
            --portal-theme-secondary: <?= $t['secondary']; ?>;
            --portal-theme-glow: <?= $t['glow']; ?>;
            --portal-theme-glow-soft: <?= $t['glow_soft']; ?>;
            --portal-theme-border: <?= $t['border']; ?>;
        }

        body {
            background-color: var(--portal-theme-bg) !important;
            background-image: radial-gradient(var(--portal-theme-bg-deep) 1px, transparent 1px) !important;
        }

        .top-navbar, .navbar-custom {
            background: var(--portal-theme-bg-deep) !important;
            border-bottom: 1px solid var(--portal-theme-border) !important;
        }

        .card-custom, .module-card, .portal-card {
            background: var(--portal-theme-card-bg) !important;
            border-color: var(--portal-theme-border) !important;
        }

        .card-custom:hover, .module-card:hover {
            border-color: var(--portal-theme-accent) !important;
            box-shadow: 0 10px 30px var(--portal-theme-glow-soft) !important;
        }

        .hero-banner {
            background: linear-gradient(135deg, var(--portal-theme-card-bg) 0%, var(--portal-theme-bg-deep) 100%) !important;
            border-color: var(--portal-theme-border) !important;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.6), 0 0 25px var(--portal-theme-glow-soft) !important;
        }

        .hero-overlay {
            background: linear-gradient(90deg, var(--portal-theme-bg) 0%, rgba(0, 0, 0, 0.65) 100%) !important;
        }

        .logo-container {
            background: var(--portal-theme-bg-deep) !important;
            border-color: var(--portal-theme-border) !important;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--portal-theme-primary) 0%, var(--portal-theme-secondary) 100%) !important;
            border-color: var(--portal-theme-secondary) !important;
            box-shadow: 0 4px 15px var(--portal-theme-glow-soft);
        }

        .btn-primary:hover {
            box-shadow: 0 6px 20px var(--portal-theme-glow);
        }

        .text-primary, .text-info {
            color: var(--portal-theme-accent) !important;
        }

        .badge.bg-primary {
            background-color: var(--portal-theme-primary) !important;
        }

        .badge.bg-info.bg-opacity-25 {
            background-color: var(--portal-theme-glow-soft) !important;
            color: var(--portal-theme-accent) !important;
            border-color: var(--portal-theme-accent) !important;
        }

        .form-control:focus, .form-select:focus {
            background-color: var(--portal-theme-card-bg) !important;
            border-color: var(--portal-theme-accent) !important;
            box-shadow: 0 0 0 0.25rem var(--portal-theme-glow-soft) !important;
        }
    </style>
    <?php
}
?>
