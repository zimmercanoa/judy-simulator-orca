<?php
// ============================================================
//  _diag_db.php — Diagnóstico TEMPORAL de la base de datos.
//  Protegido con token; se elimina del repositorio tras usarlo.
//  No borra tablas ni modifica datos existentes.
// ============================================================
declare(strict_types=1);

const DIAG_HASH = '$2y$10$rnYJnZriwF8i/9CYVS5Eu.vn/6xZUBpskLQ8cvHHiWAKcfuMnY2zO';

$clave = $_POST['k'] ?? $_GET['k'] ?? '';
if (!is_string($clave) || !password_verify($clave, DIAG_HASH)) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$salida = ['php' => PHP_VERSION];

$error_config = null;
try {
    require_once __DIR__ . '/config.php';
} catch (Throwable $e) {
    $error_config = get_class($e) . ': ' . $e->getMessage();
}
$salida['config_cargado'] = $error_config === null;
if ($error_config !== null) {
    $salida['config_error'] = $error_config;
}

$salida['conexion'] = isset($conexion) && $conexion instanceof mysqli;
if (!$salida['conexion']) {
    $salida['motivo'] = 'config.php no creó $conexion (constante/credenciales o bloque de conexión ausente).';
    echo json_encode($salida, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $res = $conexion->query('SELECT DATABASE() AS db');
    $salida['base_actual'] = $res ? ($res->fetch_assoc()['db'] ?? null) : null;

    $res = $conexion->query('SHOW TABLES');
    $tablas = [];
    while ($fila = $res->fetch_array(MYSQLI_NUM)) {
        $tablas[] = $fila[0];
    }
    $salida['tablas'] = $tablas;
} catch (Throwable $e) {
    $salida['db_error'] = get_class($e) . ': ' . $e->getMessage();
    echo json_encode($salida, JSON_UNESCAPED_UNICODE);
    exit;
}

$requeridas = [
    'usuarios' => ['id_usuario', 'matricula', 'nombre_completo', 'email', 'telefono', 'password', 'rol', 'estatus', 'token_aprobacion', 'token_expira_en'],
    'avances_vr' => ['id_avance', 'id_usuario', 'modulo', 'porcentaje', 'estado', 'retroalimentacion'],
    'api_tokens' => ['id_token', 'id_usuario', 'token_hash', 'creado_en', 'expira_en', 'ultimo_uso'],
    'api_rate_limits' => ['clave', 'ventana_inicio', 'contador'],
];

$salida['faltantes'] = [];
$salida['columnas_faltantes'] = [];
foreach ($requeridas as $tabla => $columnas) {
    if (!in_array($tabla, $tablas, true)) {
        $salida['faltantes'][] = $tabla;
        continue;
    }
    try {
        $res = $conexion->query("SHOW COLUMNS FROM `$tabla`");
        $existentes = [];
        while ($fila = $res->fetch_assoc()) {
            $existentes[] = $fila['Field'];
        }
        $faltan = array_values(array_diff($columnas, $existentes));
        if ($faltan !== []) {
            $salida['columnas_faltantes'][$tabla] = $faltan;
        }
    } catch (Throwable $e) {
        $salida['columnas_faltantes'][$tabla] = ['error: ' . $e->getMessage()];
    }
}

// ---- Acción de instalación: SOLO crea lo que falta, nunca borra ----
if (($_POST['action'] ?? '') === 'install') {
    $creadas = [];
    $errores = [];

    $ddl = [
        'usuarios' => "CREATE TABLE IF NOT EXISTS `usuarios` (
            `id_usuario` INT NOT NULL AUTO_INCREMENT,
            `matricula` VARCHAR(20) NOT NULL,
            `nombre_completo` VARCHAR(100) NOT NULL,
            `email` VARCHAR(100) DEFAULT NULL,
            `telefono` VARCHAR(15) DEFAULT NULL,
            `password` VARCHAR(255) NOT NULL,
            `rol` VARCHAR(20) NOT NULL DEFAULT 'por_asignar',
            `estatus` VARCHAR(20) NOT NULL DEFAULT 'pendiente',
            `token_aprobacion` VARCHAR(64) DEFAULT NULL,
            `token_expira_en` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id_usuario`),
            UNIQUE KEY `uq_matricula` (`matricula`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'avances_vr' => "CREATE TABLE IF NOT EXISTS `avances_vr` (
            `id_avance` INT NOT NULL AUTO_INCREMENT,
            `id_usuario` INT NOT NULL,
            `modulo` VARCHAR(100) NOT NULL,
            `porcentaje` INT NOT NULL DEFAULT 0,
            `estado` VARCHAR(50) NOT NULL DEFAULT 'En Progreso',
            `retroalimentacion` TEXT DEFAULT NULL,
            PRIMARY KEY (`id_avance`),
            KEY `fk_usuario` (`id_usuario`),
            CONSTRAINT `fk_avances_usuario` FOREIGN KEY (`id_usuario`)
                REFERENCES `usuarios` (`id_usuario`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'api_tokens' => "CREATE TABLE IF NOT EXISTS `api_tokens` (
            `id_token` INT NOT NULL AUTO_INCREMENT,
            `id_usuario` INT NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `creado_en` DATETIME NOT NULL,
            `expira_en` DATETIME NOT NULL,
            `ultimo_uso` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id_token`),
            UNIQUE KEY `uq_token_hash` (`token_hash`),
            KEY `idx_token_usuario` (`id_usuario`),
            KEY `idx_token_expira` (`expira_en`),
            CONSTRAINT `fk_api_tokens_usuario` FOREIGN KEY (`id_usuario`)
                REFERENCES `usuarios` (`id_usuario`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'api_rate_limits' => "CREATE TABLE IF NOT EXISTS `api_rate_limits` (
            `clave` CHAR(64) NOT NULL,
            `ventana_inicio` INT NOT NULL,
            `contador` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`clave`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($ddl as $tabla => $sql) {
        try {
            $conexion->query($sql);
            $creadas[] = $tabla;
        } catch (Throwable $e) {
            $errores[$tabla] = $e->getMessage();
        }
    }

    // Datos de demostración solo si usuarios quedó vacía.
    try {
        $res = $conexion->query('SELECT COUNT(*) AS total FROM `usuarios`');
        $total = (int)($res->fetch_assoc()['total'] ?? 0);
        if ($total === 0) {
            $conexion->query("INSERT INTO `usuarios`
                (`id_usuario`, `matricula`, `nombre_completo`, `email`, `telefono`, `password`, `rol`, `estatus`, `token_aprobacion`, `token_expira_en`)
                VALUES
                (1, 'GER-001', 'Gerente Ejemplo', 'ejemplo@example.com', '0000000000', '\$2y\$10\$hKbh6Fx2Ysb4fWEQN6X9AefLLe9giUQG7.zftDxIen46XJ1yBrVmO', 'gerencia', 'aprobado', NULL, NULL),
                (2, 'EMP-001', 'Operador Ejemplo', 'ejemplo@example.com', '0000000000', '\$2y\$10\$iIAJk9ueUEegycaSBQnLQ.zTIP8VmTlzmUYF1CuIMe7FXQScySX9C', 'empleado', 'aprobado', NULL, NULL),
                (3, 'PEND-001', 'Solicitante Ejemplo 1', 'ejemplo@example.com', '0000000000', '\$2y\$10\$iIAJk9ueUEegycaSBQnLQ.zTIP8VmTlzmUYF1CuIMe7FXQScySX9C', 'por_asignar', 'pendiente', NULL, NULL),
                (4, 'PEND-002', 'Solicitante Ejemplo 2', 'ejemplo@example.com', '0000000000', '\$2y\$10\$iIAJk9ueUEegycaSBQnLQ.zTIP8VmTlzmUYF1CuIMe7FXQScySX9C', 'por_asignar', 'pendiente', NULL, NULL)");
            $conexion->query("INSERT INTO `avances_vr`
                (`id_avance`, `id_usuario`, `modulo`, `porcentaje`, `estado`, `retroalimentacion`)
                VALUES
                (1, 2, 'Fase 1: Instalación (NOM-029)', 100, 'Completado', 'Excelente dominio de los procedimientos eléctricos y uso de equipo de protección básico.'),
                (2, 2, 'Fase 2: Mantenimiento (NOM-009)', 40, 'En Progreso', 'Buen control en altura, reforzar la revisión de líneas de vida antes de ascender.')");
            $salida['datos_demo'] = 'insertados';
        } else {
            $salida['datos_demo'] = 'omitidos (usuarios ya tenía datos)';
        }
    } catch (Throwable $e) {
        $errores['datos_demo'] = $e->getMessage();
    }

    $salida['instalacion'] = ['creadas' => $creadas, 'errores' => $errores];
}

// ---- Información segura de config.php (sin secretos) ----
if (($_POST['action'] ?? '') === 'config_info') {
    $ruta = __DIR__ . '/config.php';
    $src = @file_get_contents($ruta);
    if (!is_string($src)) {
        $salida['config_info'] = ['error' => 'No se pudo leer config.php'];
    } else {
        $leer = static function (string $nombre) use ($src): ?string {
            if (preg_match("~define\\s*\\(\\s*['\"]" . preg_quote($nombre, '~') . "['\"]\\s*,\\s*['\"]([^'\"]*)['\"]\\s*\\)~", $src, $m)) {
                return $m[1];
            }
            return null;
        };
        $dbUser = $leer('DB_USER') ?? '';
        $mailUser = $leer('MAIL_USER') ?? '';
        $mailPass = $leer('MAIL_PASS') ?? '';
        $gemini = $leer('GEMINI_API_KEY') ?? '';
        $salida['config_info'] = [
            'DB_HOST' => $leer('DB_HOST'),
            'DB_NAME' => $leer('DB_NAME'),
            'DB_USER' => $dbUser === '' ? null : substr($dbUser, 0, 5) . '***',
            'APP_URL' => $leer('APP_URL'),
            'MAIL_HOST' => $leer('MAIL_HOST'),
            'MAIL_PORT' => $leer('MAIL_PORT'),
            'MAIL_USER' => $mailUser === '' ? null : substr($mailUser, 0, 4) . '***',
            'MAIL_PASS_configurada' => $mailPass !== '' && stripos($mailPass, 'app_password') === false && $mailPass !== 'TU_PASSWORD',
            'GEMINI_MODEL' => $leer('GEMINI_MODEL'),
            'GEMINI_API_KEY_configurada' => $gemini !== '' && $gemini !== 'TU_GEMINI_API_KEY',
        ];
    }
}

// ---- Corrección puntual de config.php (modelo Gemini / APP_URL) ----
if (($_POST['action'] ?? '') === 'set_config') {
    $ruta = __DIR__ . '/config.php';
    $src = @file_get_contents($ruta);
    $cambios = [];
    $errores = [];

    if (!is_string($src)) {
        $errores[] = 'No se pudo leer config.php';
    } else {
        $modelo = isset($_POST['model']) ? trim((string)$_POST['model']) : '';
        if ($modelo !== '') {
            if (!preg_match('/^[a-z0-9][a-z0-9.\-]{2,60}$/', $modelo)) {
                $errores[] = 'Modelo con formato inválido';
            } else {
                $nuevo = preg_replace(
                    "~define\\s*\\(\\s*['\"]GEMINI_MODEL['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\)\\s*;~",
                    "define('GEMINI_MODEL', '" . $modelo . "');",
                    $src, 1, $cuenta
                );
                if ($cuenta !== 1) {
                    $errores[] = 'No se encontró un único define de GEMINI_MODEL';
                } else {
                    $src = $nuevo;
                    $cambios[] = 'GEMINI_MODEL=' . $modelo;
                }
            }
        }

        $appUrl = isset($_POST['app_url']) ? trim((string)$_POST['app_url']) : '';
        if ($appUrl !== '') {
            if ($appUrl !== 'https://judysimulator.wuaze.com') {
                $errores[] = 'APP_URL solo puede fijarse a https://judysimulator.wuaze.com';
            } else {
                $nuevo = preg_replace(
                    "~define\\s*\\(\\s*['\"]APP_URL['\"]\\s*,\\s*['\"][^'\"]*['\"]\\s*\\)\\s*;~",
                    "define('APP_URL', '" . $appUrl . "');",
                    $src, 1, $cuenta
                );
                if ($cuenta !== 1) {
                    $errores[] = 'No se encontró un único define de APP_URL';
                } else {
                    $src = $nuevo;
                    $cambios[] = 'APP_URL=' . $appUrl;
                }
            }
        }

        if ($errores === [] && $cambios !== []) {
            $escrito = @file_put_contents($ruta, $src, LOCK_EX);
            if ($escrito !== strlen($src)) {
                $errores[] = 'No se pudo escribir config.php';
            } elseif (function_exists('opcache_invalidate')) {
                @opcache_invalidate($ruta, true);
            }
        }
    }

    $salida['set_config'] = ['cambios' => $cambios, 'errores' => $errores];
}

// ---- Limpieza del usuario de prueba ----
if (($_POST['action'] ?? '') === 'delete_test') {
    $matricula = isset($_POST['matricula']) ? trim((string)$_POST['matricula']) : '';
    if (!preg_match('/^DIAG-[0-9A-Z-]{1,14}$/', $matricula)) {
        $salida['delete_test'] = ['error' => 'Matrícula de prueba inválida'];
    } else {
        try {
            $stmt = $conexion->prepare('DELETE FROM `usuarios` WHERE matricula = ?');
            $stmt->bind_param('s', $matricula);
            $stmt->execute();
            $salida['delete_test'] = ['eliminados' => $stmt->affected_rows];
            $stmt->close();
        } catch (Throwable $e) {
            $salida['delete_test'] = ['error' => $e->getMessage()];
        }
    }
}

// ---- Prueba de modelos alternativos ----
if (($_POST['action'] ?? '') === 'probe_models') {
    $clave_gemini = defined('GEMINI_API_KEY') ? (string)GEMINI_API_KEY : '';
    $modelos = ['gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'];
    $resultados = [];
    foreach ($modelos as $modelo) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelo) . ':generateContent';
        $cuerpo = json_encode([
            'contents' => [['role' => 'user', 'parts' => [['text' => 'Responde solo: ok']]]],
            'generationConfig' => ['maxOutputTokens' => 8],
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $cuerpo,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-goog-api-key: ' . $clave_gemini],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $inicio = microtime(true);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        $detalle = is_string($raw) ? substr($raw, 0, 180) : '';
        $detalle = str_replace($clave_gemini, '[CLAVE]', $detalle);
        $resultados[$modelo] = ['http' => $http, 'errno' => $errno, 'ms' => (int)round((microtime(true) - $inicio) * 1000), 'detalle' => $detalle];
    }
    $salida['probe_models'] = $resultados;
}

// ---- Prueba de Gemini (sin exponer la clave) ----
$clave_gemini = defined('GEMINI_API_KEY') ? (string)GEMINI_API_KEY : '';
if ($clave_gemini === '' || $clave_gemini === 'TU_GEMINI_API_KEY') {
    $salida['gemini'] = ['configurada' => false];
} else {
    $modelo = defined('GEMINI_MODEL') && GEMINI_MODEL !== '' ? GEMINI_MODEL : 'gemini-3.8-flash';
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelo) . ':generateContent';
    $cuerpo = json_encode([
        'contents' => [['role' => 'user', 'parts' => [['text' => 'Responde solo: ok']]]],
        'generationConfig' => ['maxOutputTokens' => 8],
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $cuerpo,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-goog-api-key: ' . $clave_gemini],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $inicio = microtime(true);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    curl_close($ch);

    $detalle = is_string($raw) ? substr($raw, 0, 300) : '';
    if ($clave_gemini !== '') {
        $detalle = str_replace($clave_gemini, '[CLAVE]', $detalle);
    }
    $detalle = preg_replace('/AIza[0-9A-Za-z_-]{10,}/', '[CLAVE]', $detalle);

    $salida['gemini'] = [
        'configurada' => true,
        'modelo' => $modelo,
        'http' => $http,
        'errno' => $errno,
        'error_curl' => substr($error, 0, 200),
        'ms' => (int)round((microtime(true) - $inicio) * 1000),
        'detalle' => $detalle,
    ];
}

echo json_encode($salida, JSON_UNESCAPED_UNICODE);
