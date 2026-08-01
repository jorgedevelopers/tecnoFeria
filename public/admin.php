<?php
require_once("../config/app.php");
require_once("../config/database.php");
require_once("../config/helpers.php");

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION["user_id"])) {
    header("Location: /login.php");
    exit;
}

if (!isset($_SESSION["user_rol"]) || $_SESSION["user_rol"] !== "admin") {
    header("Location: /index.php");
    exit;
}

/* =========================================================
   FUNCIONES AUXILIARES
========================================================= */

if (!function_exists("e")) {
    function e(?string $valor): string
    {
        return htmlspecialchars((string) $valor, ENT_QUOTES, "UTF-8");
    }
}

function redirigirAdmin(string $mensaje, string $tipo = "success", string $seccion = "resumen"): void
{
    $_SESSION["admin_mensaje"] = $mensaje;
    $_SESSION["admin_tipo"] = $tipo;

    $seccionesPermitidas = [
        "resumen",
        "usuarios",
        "ferias",
        "publicaciones",
        "comentarios",
        "participaciones"
    ];

    if (!in_array($seccion, $seccionesPermitidas, true)) {
        $seccion = "resumen";
    }

    header("Location: /admin.php#" . $seccion);
    exit;
}

function contarSeguro(PDO $conn, string $sql, array $parametros = []): int
{
    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute($parametros);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function tablaExiste(PDO $conn, string $tabla): bool
{
    $stmt = $conn->prepare("
        SELECT EXISTS (
            SELECT 1
            FROM information_schema.tables
            WHERE table_schema = 'public'
              AND table_name = :tabla
        )
    ");
    $stmt->execute([":tabla" => $tabla]);

    return (bool) $stmt->fetchColumn();
}

function columnaExiste(PDO $conn, string $tabla, string $columna): bool
{
    $stmt = $conn->prepare("
        SELECT EXISTS (
            SELECT 1
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name = :tabla
              AND column_name = :columna
        )
    ");
    $stmt->execute([
        ":tabla" => $tabla,
        ":columna" => $columna
    ]);

    return (bool) $stmt->fetchColumn();
}

function primeraColumnaDisponible(PDO $conn, string $tabla, array $candidatas): ?string
{
    foreach ($candidatas as $columna) {
        if (columnaExiste($conn, $tabla, $columna)) {
            return $columna;
        }
    }

    return null;
}

function badgeEstadoUsuario(string $estado): string
{
    return match ($estado) {
        "verificado" => '<span class="badge bg-success">Verificado</span>',
        "rechazado"  => '<span class="badge bg-danger">Rechazado</span>',
        default      => '<span class="badge bg-warning text-dark">Pendiente</span>',
    };
}

function badgeEstadoFeria(string $estado): string
{
    return match ($estado) {
        "publicada" => '<span class="badge bg-success">Publicada</span>',
        "rechazada" => '<span class="badge bg-danger">Rechazada</span>',
        default     => '<span class="badge bg-warning text-dark">Pendiente</span>',
    };
}

function urlArchivo(?string $ruta): ?string
{
    if (!$ruta) {
        return null;
    }

    if (preg_match('#^https?://#i', $ruta)) {
        return $ruta;
    }

    return "/" . ltrim($ruta, "/");
}

/* =========================================================
   DETECCIÓN DE ESTRUCTURA
========================================================= */

$tienePublicaciones = tablaExiste($conn, "publicaciones");
$tieneComentarios = tablaExiste($conn, "comentarios");
$tieneParticipaciones = tablaExiste($conn, "participaciones");
$tieneInstituciones = tablaExiste($conn, "instituciones");

$colPublicacionUsuario = $tienePublicaciones
    ? primeraColumnaDisponible($conn, "publicaciones", ["user_id", "usuario_id", "autor_id"])
    : null;

$colPublicacionFeria = $tienePublicaciones
    ? primeraColumnaDisponible($conn, "publicaciones", ["feria_id"])
    : null;

$colPublicacionContenido = $tienePublicaciones
    ? primeraColumnaDisponible($conn, "publicaciones", ["contenido", "texto", "descripcion"])
    : null;

$colPublicacionFecha = $tienePublicaciones
    ? primeraColumnaDisponible($conn, "publicaciones", ["created_at", "fecha", "fecha_publicacion"])
    : null;

$colComentarioUsuario = $tieneComentarios
    ? primeraColumnaDisponible($conn, "comentarios", ["user_id", "usuario_id", "autor_id"])
    : null;

$colComentarioPublicacion = $tieneComentarios
    ? primeraColumnaDisponible($conn, "comentarios", ["publicacion_id"])
    : null;

$colComentarioContenido = $tieneComentarios
    ? primeraColumnaDisponible($conn, "comentarios", ["contenido", "texto", "comentario"])
    : null;

$colComentarioFecha = $tieneComentarios
    ? primeraColumnaDisponible($conn, "comentarios", ["created_at", "fecha", "fecha_comentario"])
    : null;

$colParticipacionUsuario = $tieneParticipaciones
    ? primeraColumnaDisponible($conn, "participaciones", ["user_id", "usuario_id"])
    : null;

$colParticipacionFeria = $tieneParticipaciones
    ? primeraColumnaDisponible($conn, "participaciones", ["feria_id"])
    : null;

$colParticipacionFecha = $tieneParticipaciones
    ? primeraColumnaDisponible($conn, "participaciones", ["created_at", "fecha", "fecha_participacion"])
    : null;

/* =========================================================
   CSRF
========================================================= */

if (empty($_SESSION["csrf_admin"])) {
    $_SESSION["csrf_admin"] = bin2hex(random_bytes(32));
}

/* =========================================================
   ACCIONES
========================================================= */

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $csrfRecibido = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_admin"], $csrfRecibido)) {
        redirigirAdmin(
            "La sesión del formulario venció. Recargá la página e intentá nuevamente.",
            "danger"
        );
    }

    $accion = $_POST["accion"] ?? "";
    $adminId = (int) $_SESSION["user_id"];

    try {
        /* ---------------- USUARIOS ---------------- */

        if ($accion === "aprobar_usuario") {
            $usuarioId = filter_input(INPUT_POST, "usuario_id", FILTER_VALIDATE_INT);

            if (!$usuarioId) {
                redirigirAdmin("El usuario seleccionado no es válido.", "danger", "usuarios");
            }

            $stmt = $conn->prepare("
                SELECT id, rol, tipo_participacion
                FROM users
                WHERE id = :id
                LIMIT 1
            ");
            $stmt->execute([":id" => $usuarioId]);
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$usuario) {
                redirigirAdmin("El usuario no existe.", "danger", "usuarios");
            }

            if ($usuario["rol"] === "admin") {
                redirigirAdmin(
                    "Las cuentas administradoras no se modifican desde esta opción.",
                    "warning",
                    "usuarios"
                );
            }

            $stmt = $conn->prepare("
                UPDATE users
                SET estado_verificacion = 'verificado',
                    motivo_rechazo = NULL,
                    fecha_verificacion = CURRENT_TIMESTAMP,
                    verificado_por = :admin_id
                WHERE id = :usuario_id
            ");
            $stmt->execute([
                ":admin_id" => $adminId,
                ":usuario_id" => $usuarioId
            ]);

            $mensaje = ($usuario["tipo_participacion"] ?? "") === "publicador"
                ? "El usuario fue verificado y podrá enviar ferias a revisión."
                : "El usuario fue verificado como participante.";

            redirigirAdmin($mensaje, "success", "usuarios");
        }

        if ($accion === "rechazar_usuario") {
            $usuarioId = filter_input(INPUT_POST, "usuario_id", FILTER_VALIDATE_INT);
            $motivo = trim($_POST["motivo_rechazo"] ?? "");

            if (!$usuarioId) {
                redirigirAdmin("El usuario seleccionado no es válido.", "danger", "usuarios");
            }

            if ($usuarioId === $adminId) {
                redirigirAdmin(
                    "No podés rechazar tu propia cuenta administradora.",
                    "warning",
                    "usuarios"
                );
            }

            if (mb_strlen($motivo) < 5) {
                redirigirAdmin(
                    "Escribí un motivo de rechazo de al menos 5 caracteres.",
                    "warning",
                    "usuarios"
                );
            }

            $stmt = $conn->prepare("
                UPDATE users
                SET estado_verificacion = 'rechazado',
                    motivo_rechazo = :motivo,
                    fecha_verificacion = CURRENT_TIMESTAMP,
                    verificado_por = :admin_id
                WHERE id = :usuario_id
                  AND rol <> 'admin'
            ");
            $stmt->execute([
                ":motivo" => $motivo,
                ":admin_id" => $adminId,
                ":usuario_id" => $usuarioId
            ]);

            redirigirAdmin("La solicitud del usuario fue rechazada.", "success", "usuarios");
        }

        if ($accion === "volver_usuario_pendiente") {
            $usuarioId = filter_input(INPUT_POST, "usuario_id", FILTER_VALIDATE_INT);

            if (!$usuarioId) {
                redirigirAdmin("El usuario seleccionado no es válido.", "danger", "usuarios");
            }

            $stmt = $conn->prepare("
                UPDATE users
                SET estado_verificacion = 'pendiente',
                    motivo_rechazo = NULL,
                    fecha_verificacion = NULL,
                    verificado_por = NULL
                WHERE id = :usuario_id
                  AND rol <> 'admin'
            ");
            $stmt->execute([":usuario_id" => $usuarioId]);

            redirigirAdmin(
                "El usuario volvió al estado pendiente de revisión.",
                "success",
                "usuarios"
            );
        }

        /* ---------------- FERIAS ---------------- */

        if ($accion === "publicar_feria") {
            $feriaId = filter_input(INPUT_POST, "feria_id", FILTER_VALIDATE_INT);

            if (!$feriaId) {
                redirigirAdmin("La feria seleccionada no es válida.", "danger", "ferias");
            }

            $stmt = $conn->prepare("
                UPDATE ferias
                SET estado_publicacion = 'publicada',
                    motivo_rechazo = NULL,
                    fecha_revision = CURRENT_TIMESTAMP,
                    revisado_por = :admin_id
                WHERE id = :feria_id
            ");
            $stmt->execute([
                ":admin_id" => $adminId,
                ":feria_id" => $feriaId
            ]);

            redirigirAdmin("La feria fue aprobada y publicada.", "success", "ferias");
        }

        if ($accion === "rechazar_feria") {
            $feriaId = filter_input(INPUT_POST, "feria_id", FILTER_VALIDATE_INT);
            $motivo = trim($_POST["motivo_rechazo"] ?? "");

            if (!$feriaId) {
                redirigirAdmin("La feria seleccionada no es válida.", "danger", "ferias");
            }

            if (mb_strlen($motivo) < 5) {
                redirigirAdmin(
                    "Escribí un motivo de rechazo de al menos 5 caracteres.",
                    "warning",
                    "ferias"
                );
            }

            $stmt = $conn->prepare("
                UPDATE ferias
                SET estado_publicacion = 'rechazada',
                    motivo_rechazo = :motivo,
                    fecha_revision = CURRENT_TIMESTAMP,
                    revisado_por = :admin_id
                WHERE id = :feria_id
            ");
            $stmt->execute([
                ":motivo" => $motivo,
                ":admin_id" => $adminId,
                ":feria_id" => $feriaId
            ]);

            redirigirAdmin("La feria fue rechazada.", "success", "ferias");
        }

        if ($accion === "despublicar_feria") {
            $feriaId = filter_input(INPUT_POST, "feria_id", FILTER_VALIDATE_INT);

            if (!$feriaId) {
                redirigirAdmin("La feria seleccionada no es válida.", "danger", "ferias");
            }

            $stmt = $conn->prepare("
                UPDATE ferias
                SET estado_publicacion = 'pendiente',
                    motivo_rechazo = NULL,
                    fecha_revision = CURRENT_TIMESTAMP,
                    revisado_por = :admin_id
                WHERE id = :feria_id
            ");
            $stmt->execute([
                ":admin_id" => $adminId,
                ":feria_id" => $feriaId
            ]);

            redirigirAdmin(
                "La feria fue retirada de la galería y volvió a revisión.",
                "success",
                "ferias"
            );
        }

        /* ---------------- PUBLICACIONES ---------------- */

        if ($accion === "editar_publicacion") {
            if (!$tienePublicaciones || !$colPublicacionContenido) {
                redirigirAdmin(
                    "La tabla de publicaciones no tiene una estructura compatible.",
                    "danger",
                    "publicaciones"
                );
            }

            $publicacionId = filter_input(INPUT_POST, "publicacion_id", FILTER_VALIDATE_INT);
            $contenido = trim($_POST["contenido"] ?? "");

            if (!$publicacionId || $contenido === "") {
                redirigirAdmin(
                    "La publicación y su contenido son obligatorios.",
                    "warning",
                    "publicaciones"
                );
            }

            $sql = "UPDATE publicaciones
                    SET {$colPublicacionContenido} = :contenido
                    WHERE id = :id";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ":contenido" => $contenido,
                ":id" => $publicacionId
            ]);

            redirigirAdmin("La publicación fue actualizada.", "success", "publicaciones");
        }

        if ($accion === "eliminar_publicacion") {
            if (!$tienePublicaciones) {
                redirigirAdmin("La tabla publicaciones no existe.", "danger", "publicaciones");
            }

            $publicacionId = filter_input(INPUT_POST, "publicacion_id", FILTER_VALIDATE_INT);

            if (!$publicacionId) {
                redirigirAdmin("La publicación no es válida.", "danger", "publicaciones");
            }

            $conn->beginTransaction();

            if ($tieneComentarios && $colComentarioPublicacion) {
                $stmt = $conn->prepare("
                    DELETE FROM comentarios
                    WHERE {$colComentarioPublicacion} = :publicacion_id
                ");
                $stmt->execute([":publicacion_id" => $publicacionId]);
            }

            $stmt = $conn->prepare("DELETE FROM publicaciones WHERE id = :id");
            $stmt->execute([":id" => $publicacionId]);

            $conn->commit();

            redirigirAdmin(
                "La publicación y sus comentarios asociados fueron eliminados.",
                "success",
                "publicaciones"
            );
        }

        /* ---------------- COMENTARIOS ---------------- */

        if ($accion === "editar_comentario") {
            if (!$tieneComentarios || !$colComentarioContenido) {
                redirigirAdmin(
                    "La tabla de comentarios no tiene una estructura compatible.",
                    "danger",
                    "comentarios"
                );
            }

            $comentarioId = filter_input(INPUT_POST, "comentario_id", FILTER_VALIDATE_INT);
            $contenido = trim($_POST["contenido"] ?? "");

            if (!$comentarioId || $contenido === "") {
                redirigirAdmin(
                    "El comentario y su contenido son obligatorios.",
                    "warning",
                    "comentarios"
                );
            }

            $sql = "UPDATE comentarios
                    SET {$colComentarioContenido} = :contenido
                    WHERE id = :id";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ":contenido" => $contenido,
                ":id" => $comentarioId
            ]);

            redirigirAdmin("El comentario fue actualizado.", "success", "comentarios");
        }

        if ($accion === "eliminar_comentario") {
            if (!$tieneComentarios) {
                redirigirAdmin("La tabla comentarios no existe.", "danger", "comentarios");
            }

            $comentarioId = filter_input(INPUT_POST, "comentario_id", FILTER_VALIDATE_INT);

            if (!$comentarioId) {
                redirigirAdmin("El comentario no es válido.", "danger", "comentarios");
            }

            $stmt = $conn->prepare("DELETE FROM comentarios WHERE id = :id");
            $stmt->execute([":id" => $comentarioId]);

            redirigirAdmin("El comentario fue eliminado.", "success", "comentarios");
        }

        /* ---------------- PARTICIPACIONES ---------------- */

        if ($accion === "eliminar_participacion") {
            if (!$tieneParticipaciones) {
                redirigirAdmin(
                    "La tabla participaciones no existe.",
                    "danger",
                    "participaciones"
                );
            }

            $participacionId = filter_input(INPUT_POST, "participacion_id", FILTER_VALIDATE_INT);

            if (!$participacionId) {
                redirigirAdmin(
                    "La participación seleccionada no es válida.",
                    "danger",
                    "participaciones"
                );
            }

            $stmt = $conn->prepare("DELETE FROM participaciones WHERE id = :id");
            $stmt->execute([":id" => $participacionId]);

            redirigirAdmin("La participación fue eliminada.", "success", "participaciones");
        }

        redirigirAdmin("La acción solicitada no es válida.", "danger");
    } catch (PDOException $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        error_log("Error en admin.php: " . $e->getMessage());

        redirigirAdmin(
            "No se pudo completar la operación. Revisá la estructura de la base de datos.",
            "danger"
        );
    }
}

/* =========================================================
   MENSAJES
========================================================= */

$mensajeAdmin = $_SESSION["admin_mensaje"] ?? null;
$tipoMensajeAdmin = $_SESSION["admin_tipo"] ?? "success";

unset($_SESSION["admin_mensaje"], $_SESSION["admin_tipo"]);

if (isset($_GET["eliminada"]) && $_GET["eliminada"] === "1") {
    $mensajeAdmin = "La feria fue eliminada correctamente.";
    $tipoMensajeAdmin = "success";
}

if (isset($_GET["usuario_eliminado"]) && $_GET["usuario_eliminado"] === "1") {
    $mensajeAdmin = "El usuario fue eliminado correctamente.";
    $tipoMensajeAdmin = "success";
}

if (isset($_GET["error"]) && $_GET["error"] === "autoeliminar") {
    $mensajeAdmin = "No podés eliminar tu propio usuario administrador.";
    $tipoMensajeAdmin = "warning";
}

/* =========================================================
   FILTROS
========================================================= */

$filtroUsuario = $_GET["estado_usuario"] ?? "todos";
$filtroParticipacion = $_GET["participacion"] ?? "todos";
$buscarUsuario = trim($_GET["buscar_usuario"] ?? "");

$estadosUsuarioPermitidos = ["todos", "pendiente", "verificado", "rechazado"];
$participacionesPermitidas = ["todos", "participante", "publicador"];

if (!in_array($filtroUsuario, $estadosUsuarioPermitidos, true)) {
    $filtroUsuario = "todos";
}

if (!in_array($filtroParticipacion, $participacionesPermitidas, true)) {
    $filtroParticipacion = "todos";
}

$filtroFeria = $_GET["estado_feria"] ?? "todos";
$buscarFeria = trim($_GET["buscar_feria"] ?? "");

$estadosFeriaPermitidos = ["todos", "pendiente", "publicada", "rechazada"];

if (!in_array($filtroFeria, $estadosFeriaPermitidos, true)) {
    $filtroFeria = "todos";
}

$buscarPublicacion = trim($_GET["buscar_publicacion"] ?? "");
$buscarComentario = trim($_GET["buscar_comentario"] ?? "");
$buscarParticipacion = trim($_GET["buscar_participacion"] ?? "");

/* =========================================================
   ESTADÍSTICAS
========================================================= */

$totalUsuarios = contarSeguro($conn, "SELECT COUNT(*) FROM users");
$usuariosPendientes = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM users WHERE estado_verificacion = 'pendiente'"
);
$usuariosVerificados = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM users WHERE estado_verificacion = 'verificado'"
);
$publicadoresPendientes = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM users
     WHERE estado_verificacion = 'pendiente'
       AND tipo_participacion = 'publicador'"
);

$totalFerias = contarSeguro($conn, "SELECT COUNT(*) FROM ferias");
$feriasPendientes = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM ferias WHERE estado_publicacion = 'pendiente'"
);
$feriasPublicadas = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM ferias WHERE estado_publicacion = 'publicada'"
);
$feriasRechazadas = contarSeguro(
    $conn,
    "SELECT COUNT(*) FROM ferias WHERE estado_publicacion = 'rechazada'"
);

$totalPublicaciones = $tienePublicaciones
    ? contarSeguro($conn, "SELECT COUNT(*) FROM publicaciones")
    : 0;

$totalComentarios = $tieneComentarios
    ? contarSeguro($conn, "SELECT COUNT(*) FROM comentarios")
    : 0;

$totalParticipaciones = $tieneParticipaciones
    ? contarSeguro($conn, "SELECT COUNT(*) FROM participaciones")
    : 0;

/* =========================================================
   CONSULTA DE USUARIOS
========================================================= */

$condicionesUsuarios = [];
$parametrosUsuarios = [];

if ($filtroUsuario !== "todos") {
    $condicionesUsuarios[] = "u.estado_verificacion = :estado_usuario";
    $parametrosUsuarios[":estado_usuario"] = $filtroUsuario;
}

if ($filtroParticipacion !== "todos") {
    $condicionesUsuarios[] = "u.tipo_participacion = :participacion";
    $parametrosUsuarios[":participacion"] = $filtroParticipacion;
}

if ($buscarUsuario !== "") {
    $condicionesUsuarios[] = "(
        u.nombre ILIKE :buscar_usuario
        OR u.email ILIKE :buscar_usuario
        OR CAST(u.id AS TEXT) ILIKE :buscar_usuario
    )";
    $parametrosUsuarios[":buscar_usuario"] = "%" . $buscarUsuario . "%";
}

$whereUsuarios = $condicionesUsuarios
    ? "WHERE " . implode(" AND ", $condicionesUsuarios)
    : "";

$joinInstituciones = $tieneInstituciones
    ? "LEFT JOIN instituciones i ON i.user_id = u.id"
    : "";

$selectInstituciones = $tieneInstituciones
    ? ",
        i.nombre AS institucion_nombre,
        i.cuit AS institucion_cuit,
        i.email AS institucion_email,
        i.telefono AS institucion_telefono,
        i.provincia AS institucion_provincia,
        i.municipio AS institucion_municipio"
    : ",
        NULL AS institucion_nombre,
        NULL AS institucion_cuit,
        NULL AS institucion_email,
        NULL AS institucion_telefono,
        NULL AS institucion_provincia,
        NULL AS institucion_municipio";

$sqlUsuarios = "
    SELECT
        u.id,
        u.nombre,
        u.email,
        u.rol,
        u.created_at,
        u.tipo_cuenta,
        u.tipo_participacion,
        u.estado_verificacion,
        u.motivo_rechazo,
        u.fecha_verificacion,
        u.dni_frente,
        u.dni_reverso
        {$selectInstituciones}
    FROM users u
    {$joinInstituciones}
    {$whereUsuarios}
    ORDER BY
        CASE u.estado_verificacion
            WHEN 'pendiente' THEN 1
            WHEN 'rechazado' THEN 2
            ELSE 3
        END,
        u.created_at DESC,
        u.id DESC
";

$stmt = $conn->prepare($sqlUsuarios);
$stmt->execute($parametrosUsuarios);
$usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================================
   CONSULTA DE FERIAS
========================================================= */

$condicionesFerias = [];
$parametrosFerias = [];

if ($filtroFeria !== "todos") {
    $condicionesFerias[] = "f.estado_publicacion = :estado_feria";
    $parametrosFerias[":estado_feria"] = $filtroFeria;
}

if ($buscarFeria !== "") {
    $condicionesFerias[] = "(
        f.titulo ILIKE :buscar_feria
        OR f.descripcion ILIKE :buscar_feria
        OR f.ubicacion ILIKE :buscar_feria
        OR u.nombre ILIKE :buscar_feria
    )";
    $parametrosFerias[":buscar_feria"] = "%" . $buscarFeria . "%";
}

$whereFerias = $condicionesFerias
    ? "WHERE " . implode(" AND ", $condicionesFerias)
    : "";

$sqlFerias = "
    SELECT
        f.*,
        u.nombre AS organizador,
        u.email AS organizador_email,
        u.estado_verificacion AS organizador_verificacion,
        u.tipo_participacion AS organizador_participacion
    FROM ferias f
    LEFT JOIN users u ON f.organizador_id = u.id
    {$whereFerias}
    ORDER BY
        CASE f.estado_publicacion
            WHEN 'pendiente' THEN 1
            WHEN 'rechazada' THEN 2
            ELSE 3
        END,
        f.created_at DESC,
        f.id DESC
";

$stmt = $conn->prepare($sqlFerias);
$stmt->execute($parametrosFerias);
$ferias = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================================
   CONSULTA DE PUBLICACIONES
========================================================= */

$publicaciones = [];

if (
    $tienePublicaciones &&
    $colPublicacionContenido
) {
    $joinUsuarioPublicacion = $colPublicacionUsuario
        ? "LEFT JOIN users u ON u.id = p.{$colPublicacionUsuario}"
        : "";

    $joinFeriaPublicacion = $colPublicacionFeria
        ? "LEFT JOIN ferias f ON f.id = p.{$colPublicacionFeria}"
        : "";

    $selectUsuarioPublicacion = $colPublicacionUsuario
        ? "u.nombre AS autor, u.email AS autor_email"
        : "NULL AS autor, NULL AS autor_email";

    $selectFeriaPublicacion = $colPublicacionFeria
        ? "f.titulo AS feria_titulo"
        : "NULL AS feria_titulo";

    $selectFechaPublicacion = $colPublicacionFecha
        ? "p.{$colPublicacionFecha} AS fecha_publicacion"
        : "NULL AS fecha_publicacion";

    $wherePublicacion = "";
    $parametrosPublicaciones = [];

    if ($buscarPublicacion !== "") {
        $partesBusqueda = ["p.{$colPublicacionContenido} ILIKE :buscar_publicacion"];

        if ($colPublicacionUsuario) {
            $partesBusqueda[] = "u.nombre ILIKE :buscar_publicacion";
            $partesBusqueda[] = "u.email ILIKE :buscar_publicacion";
        }

        if ($colPublicacionFeria) {
            $partesBusqueda[] = "f.titulo ILIKE :buscar_publicacion";
        }

        $wherePublicacion = "WHERE (" . implode(" OR ", $partesBusqueda) . ")";
        $parametrosPublicaciones[":buscar_publicacion"] = "%" . $buscarPublicacion . "%";
    }

    $ordenPublicacion = $colPublicacionFecha
        ? "p.{$colPublicacionFecha} DESC"
        : "p.id DESC";

    $sqlPublicaciones = "
        SELECT
            p.id,
            p.{$colPublicacionContenido} AS contenido,
            {$selectFechaPublicacion},
            {$selectUsuarioPublicacion},
            {$selectFeriaPublicacion}
        FROM publicaciones p
        {$joinUsuarioPublicacion}
        {$joinFeriaPublicacion}
        {$wherePublicacion}
        ORDER BY {$ordenPublicacion}, p.id DESC
    ";

    $stmt = $conn->prepare($sqlPublicaciones);
    $stmt->execute($parametrosPublicaciones);
    $publicaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =========================================================
   CONSULTA DE COMENTARIOS
========================================================= */

$comentarios = [];

if (
    $tieneComentarios &&
    $colComentarioContenido
) {
    $joinUsuarioComentario = $colComentarioUsuario
        ? "LEFT JOIN users u ON u.id = c.{$colComentarioUsuario}"
        : "";

    $joinPublicacionComentario = $colComentarioPublicacion && $tienePublicaciones
        ? "LEFT JOIN publicaciones p ON p.id = c.{$colComentarioPublicacion}"
        : "";

    $joinFeriaComentario = (
        $colComentarioPublicacion &&
        $tienePublicaciones &&
        $colPublicacionFeria
    )
        ? "LEFT JOIN ferias f ON f.id = p.{$colPublicacionFeria}"
        : "";

    $selectUsuarioComentario = $colComentarioUsuario
        ? "u.nombre AS autor, u.email AS autor_email"
        : "NULL AS autor, NULL AS autor_email";

    $selectPublicacionComentario = $colComentarioPublicacion
        ? "c.{$colComentarioPublicacion} AS publicacion_id"
        : "NULL AS publicacion_id";

    $selectFeriaComentario = (
        $colComentarioPublicacion &&
        $tienePublicaciones &&
        $colPublicacionFeria
    )
        ? "f.titulo AS feria_titulo"
        : "NULL AS feria_titulo";

    $selectFechaComentario = $colComentarioFecha
        ? "c.{$colComentarioFecha} AS fecha_comentario"
        : "NULL AS fecha_comentario";

    $whereComentario = "";
    $parametrosComentarios = [];

    if ($buscarComentario !== "") {
        $partesBusqueda = ["c.{$colComentarioContenido} ILIKE :buscar_comentario"];

        if ($colComentarioUsuario) {
            $partesBusqueda[] = "u.nombre ILIKE :buscar_comentario";
            $partesBusqueda[] = "u.email ILIKE :buscar_comentario";
        }

        if (
            $colComentarioPublicacion &&
            $tienePublicaciones &&
            $colPublicacionFeria
        ) {
            $partesBusqueda[] = "f.titulo ILIKE :buscar_comentario";
        }

        $whereComentario = "WHERE (" . implode(" OR ", $partesBusqueda) . ")";
        $parametrosComentarios[":buscar_comentario"] = "%" . $buscarComentario . "%";
    }

    $ordenComentario = $colComentarioFecha
        ? "c.{$colComentarioFecha} DESC"
        : "c.id DESC";

    $sqlComentarios = "
        SELECT
            c.id,
            c.{$colComentarioContenido} AS contenido,
            {$selectFechaComentario},
            {$selectUsuarioComentario},
            {$selectPublicacionComentario},
            {$selectFeriaComentario}
        FROM comentarios c
        {$joinUsuarioComentario}
        {$joinPublicacionComentario}
        {$joinFeriaComentario}
        {$whereComentario}
        ORDER BY {$ordenComentario}, c.id DESC
    ";

    $stmt = $conn->prepare($sqlComentarios);
    $stmt->execute($parametrosComentarios);
    $comentarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =========================================================
   CONSULTA DE PARTICIPACIONES
========================================================= */

$participaciones = [];

if (
    $tieneParticipaciones &&
    $colParticipacionUsuario &&
    $colParticipacionFeria
) {
    $selectFechaParticipacion = $colParticipacionFecha
        ? "p.{$colParticipacionFecha} AS fecha_participacion"
        : "NULL AS fecha_participacion";

    $whereParticipacion = "";
    $parametrosParticipaciones = [];

    if ($buscarParticipacion !== "") {
        $whereParticipacion = "
            WHERE (
                u.nombre ILIKE :buscar_participacion
                OR u.email ILIKE :buscar_participacion
                OR f.titulo ILIKE :buscar_participacion
            )
        ";
        $parametrosParticipaciones[":buscar_participacion"] =
            "%" . $buscarParticipacion . "%";
    }

    $ordenParticipacion = $colParticipacionFecha
        ? "p.{$colParticipacionFecha} DESC"
        : "p.id DESC";

    $sqlParticipaciones = "
        SELECT
            p.id,
            {$selectFechaParticipacion},
            u.id AS usuario_id,
            u.nombre AS usuario_nombre,
            u.email AS usuario_email,
            f.id AS feria_id,
            f.titulo AS feria_titulo,
            f.fecha AS feria_fecha
        FROM participaciones p
        LEFT JOIN users u ON u.id = p.{$colParticipacionUsuario}
        LEFT JOIN ferias f ON f.id = p.{$colParticipacionFeria}
        {$whereParticipacion}
        ORDER BY {$ordenParticipacion}, p.id DESC
    ";

    $stmt = $conn->prepare($sqlParticipaciones);
    $stmt->execute($parametrosParticipaciones);
    $participaciones = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>

<?php include("../templates/header.php"); ?>

<style>
    .admin-stat-card {
        border: 0;
        height: 100%;
    }

    .admin-stat-number {
        font-size: 2rem;
        font-weight: 700;
        line-height: 1;
    }

    .admin-table th {
        white-space: nowrap;
    }

    .admin-actions {
        min-width: 260px;
    }

    .detalle-admin {
        background: #f8f9fa;
    }

    .motivo-rechazo {
        max-width: 350px;
        white-space: normal;
    }

    .texto-administrable {
        min-width: 300px;
        max-width: 520px;
        white-space: normal;
    }

    .admin-nav {
        position: sticky;
        top: 1rem;
        z-index: 10;
    }
</style>

<main class="container py-5">
    <div class="row">
        <?php require_once("../templates/sidebar.php"); ?>

        <section class="col-lg-9">
            <?php
            $breadcrumb = [
                "Inicio" => "/index.php",
                "Administración" => null
            ];

            require_once("../templates/breadcrumb.php");
            ?>

            <div class="mb-4">
                <h1 class="mb-1">⚙️ Panel de Administración</h1>
                <p class="text-muted mb-0">
                    Verificación de usuarios, moderación de ferias y control del contenido comunitario.
                </p>
            </div>

            <?php if ($mensajeAdmin) : ?>
                <div class="alert alert-<?= e($tipoMensajeAdmin) ?> alert-dismissible fade show" role="alert">
                    <?= e($mensajeAdmin) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <nav class="admin-nav bg-white border rounded shadow-sm p-2 mb-4">
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-sm btn-outline-secondary" href="#resumen">Resumen</a>
                    <a class="btn btn-sm btn-outline-secondary" href="#usuarios">Usuarios</a>
                    <a class="btn btn-sm btn-outline-secondary" href="#ferias">Ferias</a>
                    <a class="btn btn-sm btn-outline-secondary" href="#publicaciones">Publicaciones</a>
                    <a class="btn btn-sm btn-outline-secondary" href="#comentarios">Comentarios</a>
                    <a class="btn btn-sm btn-outline-secondary" href="#participaciones">Participaciones</a>
                </div>
            </nav>

            <!-- RESUMEN -->
            <div id="resumen" class="row g-3 mb-5">
                <div class="col-sm-6 col-xl-3">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $usuariosPendientes ?></div>
                            <div class="text-muted mt-2">Usuarios pendientes</div>
                            <small><?= $publicadoresPendientes ?> solicitan publicar</small>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $usuariosVerificados ?></div>
                            <div class="text-muted mt-2">Usuarios verificados</div>
                            <small>Total: <?= $totalUsuarios ?></small>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $feriasPendientes ?></div>
                            <div class="text-muted mt-2">Ferias pendientes</div>
                            <small><?= $feriasPublicadas ?> publicadas</small>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $feriasRechazadas ?></div>
                            <div class="text-muted mt-2">Ferias rechazadas</div>
                            <small>Total: <?= $totalFerias ?></small>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-4">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $totalPublicaciones ?></div>
                            <div class="text-muted mt-2">Publicaciones</div>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-4">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $totalComentarios ?></div>
                            <div class="text-muted mt-2">Comentarios</div>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-4">
                    <div class="card shadow-sm admin-stat-card">
                        <div class="card-body">
                            <div class="admin-stat-number"><?= $totalParticipaciones ?></div>
                            <div class="text-muted mt-2">Participaciones</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- USUARIOS -->
            <div id="usuarios" class="card shadow-sm mb-5">
                <div class="card-body">
                    <h2 class="h3 mb-1">👥 Verificación de usuarios</h2>
                    <p class="text-muted mb-4">
                        Revisá la documentación y la participación solicitada.
                    </p>

                    <form method="GET" action="/admin.php#usuarios" class="row g-2 mb-4">
                        <div class="col-md-5">
                            <label class="form-label" for="buscar_usuario">Buscar usuario</label>
                            <input
                                type="search"
                                class="form-control"
                                id="buscar_usuario"
                                name="buscar_usuario"
                                value="<?= e($buscarUsuario) ?>"
                                placeholder="Nombre, email o ID"
                            >
                        </div>

                        <div class="col-md-3">
                            <label class="form-label" for="estado_usuario">Verificación</label>
                            <select class="form-select" id="estado_usuario" name="estado_usuario">
                                <option value="todos" <?= $filtroUsuario === "todos" ? "selected" : "" ?>>Todos</option>
                                <option value="pendiente" <?= $filtroUsuario === "pendiente" ? "selected" : "" ?>>Pendientes</option>
                                <option value="verificado" <?= $filtroUsuario === "verificado" ? "selected" : "" ?>>Verificados</option>
                                <option value="rechazado" <?= $filtroUsuario === "rechazado" ? "selected" : "" ?>>Rechazados</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label" for="participacion">Participación</label>
                            <select class="form-select" id="participacion" name="participacion">
                                <option value="todos" <?= $filtroParticipacion === "todos" ? "selected" : "" ?>>Todos</option>
                                <option value="participante" <?= $filtroParticipacion === "participante" ? "selected" : "" ?>>Participantes</option>
                                <option value="publicador" <?= $filtroParticipacion === "publicador" ? "selected" : "" ?>>Publicadores</option>
                            </select>
                        </div>

                        <div class="col-md-1 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100">🔎</button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle admin-table">
                            <thead>
                                <tr>
                                    <th>Usuario</th>
                                    <th>Cuenta</th>
                                    <th>Solicitud</th>
                                    <th>Verificación</th>
                                    <th>Alta</th>
                                    <th class="admin-actions">Acciones</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (!$usuarios) : ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            No se encontraron usuarios.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($usuarios as $usuario) : ?>
                                    <?php
                                    $estadoUsuario = $usuario["estado_verificacion"] ?: "pendiente";
                                    $tipoCuenta = $usuario["tipo_cuenta"] ?: "persona";
                                    $tipoParticipacion = $usuario["tipo_participacion"] ?: "participante";
                                    $idDetalleUsuario = "detalle-usuario-" . (int) $usuario["id"];
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($usuario["nombre"]) ?></strong>
                                            <div class="small text-muted"><?= e($usuario["email"]) ?></div>
                                            <div class="small text-muted">ID: <?= (int) $usuario["id"] ?></div>
                                        </td>

                                        <td>
                                            <?php if ($tipoCuenta === "institucion") : ?>
                                                <span class="badge bg-info text-dark">Institución</span>
                                            <?php else : ?>
                                                <span class="badge bg-secondary">Persona</span>
                                            <?php endif; ?>

                                            <?php if ($usuario["rol"] === "admin") : ?>
                                                <div class="mt-1">
                                                    <span class="badge bg-warning text-dark">Administrador</span>
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?php if ($tipoParticipacion === "publicador") : ?>
                                                <span class="badge bg-primary">Quiere publicar</span>
                                            <?php else : ?>
                                                <span class="badge bg-light text-dark border">Participante</span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?= badgeEstadoUsuario($estadoUsuario) ?>

                                            <?php if (!empty($usuario["motivo_rechazo"])) : ?>
                                                <div class="small text-danger motivo-rechazo mt-2">
                                                    <?= e($usuario["motivo_rechazo"]) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <td><?= e(formatearFecha($usuario["created_at"] ?? null)) ?></td>

                                        <td>
                                            <div class="d-flex flex-wrap gap-2">
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-primary"
                                                    data-bs-toggle="collapse"
                                                    data-bs-target="#<?= e($idDetalleUsuario) ?>"
                                                >
                                                    Revisar
                                                </button>

                                                <a
                                                    href="/perfil.php?id=<?= (int) $usuario["id"] ?>"
                                                    class="btn btn-sm btn-outline-secondary"
                                                >
                                                    Perfil
                                                </a>

                                                <a
                                                    href="/admin_editar_usuario.php?id=<?= (int) $usuario["id"] ?>"
                                                    class="btn btn-sm btn-outline-warning"
                                                >
                                                    Editar
                                                </a>

                                                <?php if ($usuario["rol"] !== "admin" && $estadoUsuario !== "verificado") : ?>
                                                    <form method="POST" action="/admin.php#usuarios">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                        <input type="hidden" name="accion" value="aprobar_usuario">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $usuario["id"] ?>">

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-success"
                                                            onclick="return confirm('¿Confirmás la aprobación de este usuario?')"
                                                        >
                                                            Aprobar
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                                <?php if (
                                                    $usuario["rol"] !== "admin" &&
                                                    $estadoUsuario !== "pendiente"
                                                ) : ?>
                                                    <form method="POST" action="/admin.php#usuarios">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                        <input type="hidden" name="accion" value="volver_usuario_pendiente">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $usuario["id"] ?>">

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-outline-warning"
                                                            onclick="return confirm('¿Volver esta cuenta a revisión?')"
                                                        >
                                                            Revisar otra vez
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                                <?php if ($_SESSION["user_id"] != $usuario["id"]) : ?>
                                                    <a
                                                        href="/admin_eliminar_usuario.php?id=<?= (int) $usuario["id"] ?>"
                                                        class="btn btn-sm btn-outline-danger"
                                                        onclick="return confirm('¿Seguro que querés eliminar este usuario?')"
                                                    >
                                                        Eliminar
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>

                                    <tr class="collapse detalle-admin" id="<?= e($idDetalleUsuario) ?>">
                                        <td colspan="6">
                                            <div class="p-3">
                                                <div class="row g-4">
                                                    <div class="col-lg-7">
                                                        <h3 class="h5">Datos para verificación</h3>

                                                        <dl class="row mb-0">
                                                            <dt class="col-sm-4">Nombre</dt>
                                                            <dd class="col-sm-8"><?= e($usuario["nombre"]) ?></dd>

                                                            <dt class="col-sm-4">Email</dt>
                                                            <dd class="col-sm-8"><?= e($usuario["email"]) ?></dd>

                                                            <dt class="col-sm-4">Cuenta</dt>
                                                            <dd class="col-sm-8"><?= e(ucfirst($tipoCuenta)) ?></dd>

                                                            <dt class="col-sm-4">Participación</dt>
                                                            <dd class="col-sm-8">
                                                                <?= $tipoParticipacion === "publicador"
                                                                    ? "Solicita publicar ferias"
                                                                    : "Solo participar de la comunidad" ?>
                                                            </dd>

                                                            <?php if ($tipoCuenta === "institucion") : ?>
                                                                <dt class="col-sm-4">Institución</dt>
                                                                <dd class="col-sm-8"><?= e($usuario["institucion_nombre"] ?? "-") ?></dd>

                                                                <dt class="col-sm-4">CUIT</dt>
                                                                <dd class="col-sm-8"><?= e($usuario["institucion_cuit"] ?? "-") ?></dd>

                                                                <dt class="col-sm-4">Contacto</dt>
                                                                <dd class="col-sm-8">
                                                                    <?= e($usuario["institucion_email"] ?? "-") ?><br>
                                                                    <?= e($usuario["institucion_telefono"] ?? "-") ?>
                                                                </dd>

                                                                <dt class="col-sm-4">Ubicación</dt>
                                                                <dd class="col-sm-8">
                                                                    <?= e($usuario["institucion_municipio"] ?? "-") ?>,
                                                                    <?= e($usuario["institucion_provincia"] ?? "-") ?>
                                                                </dd>
                                                            <?php endif; ?>
                                                        </dl>
                                                    </div>

                                                    <div class="col-lg-5">
                                                        <h3 class="h5">Documentación</h3>

                                                        <div class="d-flex flex-wrap gap-2">
                                                            <?php $dniFrente = urlArchivo($usuario["dni_frente"] ?? null); ?>
                                                            <?php $dniReverso = urlArchivo($usuario["dni_reverso"] ?? null); ?>

                                                            <?php if ($dniFrente) : ?>
                                                                <a
                                                                    href="<?= e($dniFrente) ?>"
                                                                    target="_blank"
                                                                    rel="noopener"
                                                                    class="btn btn-outline-primary btn-sm"
                                                                >
                                                                    Ver DNI frente
                                                                </a>
                                                            <?php else : ?>
                                                                <span class="badge bg-danger">Sin DNI frente</span>
                                                            <?php endif; ?>

                                                            <?php if ($dniReverso) : ?>
                                                                <a
                                                                    href="<?= e($dniReverso) ?>"
                                                                    target="_blank"
                                                                    rel="noopener"
                                                                    class="btn btn-outline-primary btn-sm"
                                                                >
                                                                    Ver DNI reverso
                                                                </a>
                                                            <?php else : ?>
                                                                <span class="badge bg-danger">Sin DNI reverso</span>
                                                            <?php endif; ?>
                                                        </div>

                                                        <?php if ($usuario["rol"] !== "admin") : ?>
                                                            <hr>

                                                            <form method="POST" action="/admin.php#usuarios">
                                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                                <input type="hidden" name="accion" value="rechazar_usuario">
                                                                <input type="hidden" name="usuario_id" value="<?= (int) $usuario["id"] ?>">

                                                                <label
                                                                    for="motivo-usuario-<?= (int) $usuario["id"] ?>"
                                                                    class="form-label"
                                                                >
                                                                    Motivo del rechazo
                                                                </label>

                                                                <textarea
                                                                    class="form-control"
                                                                    id="motivo-usuario-<?= (int) $usuario["id"] ?>"
                                                                    name="motivo_rechazo"
                                                                    rows="3"
                                                                    minlength="5"
                                                                    required
                                                                    placeholder="Ejemplo: la imagen del DNI no es legible."
                                                                ></textarea>

                                                                <button
                                                                    type="submit"
                                                                    class="btn btn-danger btn-sm mt-2"
                                                                    onclick="return confirm('¿Confirmás el rechazo?')"
                                                                >
                                                                    Rechazar usuario
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- FERIAS -->
            <div id="ferias" class="card shadow-sm mb-5">
                <div class="card-body">
                    <h2 class="h3 mb-1">🎪 Moderación de ferias</h2>
                    <p class="text-muted mb-4">
                        Solo las ferias aprobadas deben aparecer en la galería pública.
                    </p>

                    <form method="GET" action="/admin.php#ferias" class="row g-2 mb-4">
                        <div class="col-md-7">
                            <label class="form-label" for="buscar_feria">Buscar feria</label>
                            <input
                                type="search"
                                class="form-control"
                                id="buscar_feria"
                                name="buscar_feria"
                                value="<?= e($buscarFeria) ?>"
                                placeholder="Título, organizador o ubicación"
                            >
                        </div>

                        <div class="col-md-4">
                            <label class="form-label" for="estado_feria">Estado</label>
                            <select class="form-select" id="estado_feria" name="estado_feria">
                                <option value="todos" <?= $filtroFeria === "todos" ? "selected" : "" ?>>Todas</option>
                                <option value="pendiente" <?= $filtroFeria === "pendiente" ? "selected" : "" ?>>Pendientes</option>
                                <option value="publicada" <?= $filtroFeria === "publicada" ? "selected" : "" ?>>Publicadas</option>
                                <option value="rechazada" <?= $filtroFeria === "rechazada" ? "selected" : "" ?>>Rechazadas</option>
                            </select>
                        </div>

                        <div class="col-md-1 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100">🔎</button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle admin-table">
                            <thead>
                                <tr>
                                    <th>Feria</th>
                                    <th>Organizador</th>
                                    <th>Fecha</th>
                                    <th>Estado</th>
                                    <th class="admin-actions">Acciones</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (!$ferias) : ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-4">
                                            No se encontraron ferias.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($ferias as $feria) : ?>
                                    <?php
                                    $estadoFeria = $feria["estado_publicacion"] ?: "pendiente";
                                    $idDetalleFeria = "detalle-feria-" . (int) $feria["id"];
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($feria["titulo"]) ?></strong>
                                            <div class="small text-muted">
                                                <?= e($feria["categoria"] ?? "Sin categoría") ?>
                                            </div>
                                            <div class="small text-muted">
                                                ID: <?= (int) $feria["id"] ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= e($feria["organizador"] ?? "Sin organizador") ?>
                                            <div class="small text-muted">
                                                <?= e($feria["organizador_email"] ?? "") ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= e(formatearFecha($feria["fecha"] ?? null)) ?>
                                            <div class="small text-muted">
                                                <?= e($feria["ubicacion"] ?? "") ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= badgeEstadoFeria($estadoFeria) ?>

                                            <?php if (!empty($feria["motivo_rechazo"])) : ?>
                                                <div class="small text-danger motivo-rechazo mt-2">
                                                    <?= e($feria["motivo_rechazo"]) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <div class="d-flex flex-wrap gap-2">
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-primary"
                                                    data-bs-toggle="collapse"
                                                    data-bs-target="#<?= e($idDetalleFeria) ?>"
                                                >
                                                    Revisar
                                                </button>

                                                <a
                                                    href="/feria.php?id=<?= (int) $feria["id"] ?>"
                                                    class="btn btn-sm btn-outline-secondary"
                                                >
                                                    Ver
                                                </a>

                                                <a
                                                    href="/editar_feria.php?id=<?= (int) $feria["id"] ?>"
                                                    class="btn btn-sm btn-outline-warning"
                                                >
                                                    Editar
                                                </a>

                                                <?php if ($estadoFeria !== "publicada") : ?>
                                                    <form method="POST" action="/admin.php#ferias">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                        <input type="hidden" name="accion" value="publicar_feria">
                                                        <input type="hidden" name="feria_id" value="<?= (int) $feria["id"] ?>">

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-success"
                                                            onclick="return confirm('¿Publicar esta feria?')"
                                                        >
                                                            Publicar
                                                        </button>
                                                    </form>
                                                <?php else : ?>
                                                    <form method="POST" action="/admin.php#ferias">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                        <input type="hidden" name="accion" value="despublicar_feria">
                                                        <input type="hidden" name="feria_id" value="<?= (int) $feria["id"] ?>">

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-outline-warning"
                                                            onclick="return confirm('¿Despublicar esta feria?')"
                                                        >
                                                            Despublicar
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                                <a
                                                    href="/eliminar_feria.php?id=<?= (int) $feria["id"] ?>"
                                                    class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('¿Eliminar definitivamente esta feria?')"
                                                >
                                                    Eliminar
                                                </a>
                                            </div>
                                        </td>
                                    </tr>

                                    <tr class="collapse detalle-admin" id="<?= e($idDetalleFeria) ?>">
                                        <td colspan="5">
                                            <div class="p-3">
                                                <div class="row g-4">
                                                    <div class="col-lg-7">
                                                        <h3 class="h5">Contenido de la feria</h3>

                                                        <dl class="row mb-0">
                                                            <dt class="col-sm-4">Título</dt>
                                                            <dd class="col-sm-8"><?= e($feria["titulo"]) ?></dd>

                                                            <dt class="col-sm-4">Descripción</dt>
                                                            <dd class="col-sm-8"><?= nl2br(e($feria["descripcion"] ?? "-")) ?></dd>

                                                            <dt class="col-sm-4">Categoría</dt>
                                                            <dd class="col-sm-8"><?= e($feria["categoria"] ?? "-") ?></dd>

                                                            <dt class="col-sm-4">Fecha</dt>
                                                            <dd class="col-sm-8"><?= e(formatearFecha($feria["fecha"] ?? null)) ?></dd>

                                                            <dt class="col-sm-4">Ubicación</dt>
                                                            <dd class="col-sm-8"><?= e($feria["ubicacion"] ?? "-") ?></dd>
                                                        </dl>
                                                    </div>

                                                    <div class="col-lg-5">
                                                        <h3 class="h5">Rechazar feria</h3>

                                                        <form method="POST" action="/admin.php#ferias">
                                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                            <input type="hidden" name="accion" value="rechazar_feria">
                                                            <input type="hidden" name="feria_id" value="<?= (int) $feria["id"] ?>">

                                                            <textarea
                                                                class="form-control"
                                                                name="motivo_rechazo"
                                                                rows="4"
                                                                minlength="5"
                                                                required
                                                                placeholder="Motivo del rechazo"
                                                            ></textarea>

                                                            <button
                                                                type="submit"
                                                                class="btn btn-danger btn-sm mt-2"
                                                                onclick="return confirm('¿Rechazar esta feria?')"
                                                            >
                                                                Rechazar feria
                                                            </button>
                                                        </form>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- PUBLICACIONES -->
            <div id="publicaciones" class="card shadow-sm mb-5">
                <div class="card-body">
                    <h2 class="h3 mb-1">📝 Publicaciones</h2>
                    <p class="text-muted mb-4">
                        Podés revisar, editar o eliminar publicaciones.
                    </p>

                    <?php if (!$tienePublicaciones || !$colPublicacionContenido) : ?>
                        <div class="alert alert-warning">
                            No se encontró una tabla de publicaciones compatible.
                        </div>
                    <?php else : ?>
                        <form method="GET" action="/admin.php#publicaciones" class="row g-2 mb-4">
                            <div class="col-md-10">
                                <label class="form-label" for="buscar_publicacion">Buscar publicación</label>
                                <input
                                    type="search"
                                    class="form-control"
                                    id="buscar_publicacion"
                                    name="buscar_publicacion"
                                    value="<?= e($buscarPublicacion) ?>"
                                    placeholder="Contenido, autor o feria"
                                >
                            </div>

                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100">Buscar</button>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle admin-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Autor</th>
                                        <th>Feria</th>
                                        <th>Contenido</th>
                                        <th>Fecha</th>
                                        <th class="admin-actions">Acciones</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <?php if (!$publicaciones) : ?>
                                        <tr>
                                            <td colspan="6" class="text-center text-muted py-4">
                                                No se encontraron publicaciones.
                                            </td>
                                        </tr>
                                    <?php endif; ?>

                                    <?php foreach ($publicaciones as $publicacion) : ?>
                                        <tr>
                                            <td><?= (int) $publicacion["id"] ?></td>

                                            <td>
                                                <?= e($publicacion["autor"] ?? "Sin autor") ?>
                                                <div class="small text-muted">
                                                    <?= e($publicacion["autor_email"] ?? "") ?>
                                                </div>
                                            </td>

                                            <td><?= e($publicacion["feria_titulo"] ?? "Sin feria") ?></td>

                                            <td class="texto-administrable">
                                                <form method="POST" action="/admin.php#publicaciones">
                                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                    <input type="hidden" name="accion" value="editar_publicacion">
                                                    <input type="hidden" name="publicacion_id" value="<?= (int) $publicacion["id"] ?>">

                                                    <textarea
                                                        class="form-control"
                                                        name="contenido"
                                                        rows="3"
                                                        required
                                                    ><?= e($publicacion["contenido"]) ?></textarea>

                                                    <button type="submit" class="btn btn-sm btn-outline-warning mt-2">
                                                        Guardar cambios
                                                    </button>
                                                </form>
                                            </td>

                                            <td><?= e(formatearFecha($publicacion["fecha_publicacion"] ?? null)) ?></td>

                                            <td>
                                                <form method="POST" action="/admin.php#publicaciones">
                                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                    <input type="hidden" name="accion" value="eliminar_publicacion">
                                                    <input type="hidden" name="publicacion_id" value="<?= (int) $publicacion["id"] ?>">

                                                    <button
                                                        type="submit"
                                                        class="btn btn-sm btn-danger"
                                                        onclick="return confirm('¿Eliminar esta publicación y sus comentarios?')"
                                                    >
                                                        Eliminar
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- COMENTARIOS -->
            <div id="comentarios" class="card shadow-sm mb-5">
                <div class="card-body">
                    <h2 class="h3 mb-1">💬 Comentarios</h2>
                    <p class="text-muted mb-4">
                        Podés corregir o eliminar comentarios inapropiados.
                    </p>

                    <?php if (!$tieneComentarios || !$colComentarioContenido) : ?>
                        <div class="alert alert-warning">
                            No se encontró una tabla de comentarios compatible.
                        </div>
                    <?php else : ?>
                        <form method="GET" action="/admin.php#comentarios" class="row g-2 mb-4">
                            <div class="col-md-10">
                                <label class="form-label" for="buscar_comentario">Buscar comentario</label>
                                <input
                                    type="search"
                                    class="form-control"
                                    id="buscar_comentario"
                                    name="buscar_comentario"
                                    value="<?= e($buscarComentario) ?>"
                                    placeholder="Contenido, autor o feria"
                                >
                            </div>

                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100">Buscar</button>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle admin-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Autor</th>
                                        <th>Publicación</th>
                                        <th>Feria</th>
                                        <th>Comentario</th>
                                        <th>Fecha</th>
                                        <th class="admin-actions">Acciones</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <?php if (!$comentarios) : ?>
                                        <tr>
                                            <td colspan="7" class="text-center text-muted py-4">
                                                No se encontraron comentarios.
                                            </td>
                                        </tr>
                                    <?php endif; ?>

                                    <?php foreach ($comentarios as $comentario) : ?>
                                        <tr>
                                            <td><?= (int) $comentario["id"] ?></td>

                                            <td>
                                                <?= e($comentario["autor"] ?? "Sin autor") ?>
                                                <div class="small text-muted">
                                                    <?= e($comentario["autor_email"] ?? "") ?>
                                                </div>
                                            </td>

                                            <td>
                                                <?= $comentario["publicacion_id"]
                                                    ? "#" . (int) $comentario["publicacion_id"]
                                                    : "-" ?>
                                            </td>

                                            <td><?= e($comentario["feria_titulo"] ?? "Sin feria") ?></td>

                                            <td class="texto-administrable">
                                                <form method="POST" action="/admin.php#comentarios">
                                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                    <input type="hidden" name="accion" value="editar_comentario">
                                                    <input type="hidden" name="comentario_id" value="<?= (int) $comentario["id"] ?>">

                                                    <textarea
                                                        class="form-control"
                                                        name="contenido"
                                                        rows="3"
                                                        required
                                                    ><?= e($comentario["contenido"]) ?></textarea>

                                                    <button type="submit" class="btn btn-sm btn-outline-warning mt-2">
                                                        Guardar cambios
                                                    </button>
                                                </form>
                                            </td>

                                            <td><?= e(formatearFecha($comentario["fecha_comentario"] ?? null)) ?></td>

                                            <td>
                                                <form method="POST" action="/admin.php#comentarios">
                                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                    <input type="hidden" name="accion" value="eliminar_comentario">
                                                    <input type="hidden" name="comentario_id" value="<?= (int) $comentario["id"] ?>">

                                                    <button
                                                        type="submit"
                                                        class="btn btn-sm btn-danger"
                                                        onclick="return confirm('¿Eliminar este comentario?')"
                                                    >
                                                        Eliminar
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- PARTICIPACIONES -->
            <div id="participaciones" class="card shadow-sm">
                <div class="card-body">
                    <h2 class="h3 mb-1">🙋 Participaciones</h2>
                    <p class="text-muted mb-4">
                        Consultá quién confirmó asistencia y eliminá participaciones incorrectas.
                    </p>

                    <?php if (
                        !$tieneParticipaciones ||
                        !$colParticipacionUsuario ||
                        !$colParticipacionFeria
                    ) : ?>
                        <div class="alert alert-warning">
                            No se encontró una tabla de participaciones compatible.
                        </div>
                    <?php else : ?>
                        <form method="GET" action="/admin.php#participaciones" class="row g-2 mb-4">
                            <div class="col-md-10">
                                <label class="form-label" for="buscar_participacion">Buscar participación</label>
                                <input
                                    type="search"
                                    class="form-control"
                                    id="buscar_participacion"
                                    name="buscar_participacion"
                                    value="<?= e($buscarParticipacion) ?>"
                                    placeholder="Usuario, email o feria"
                                >
                            </div>

                            <div class="col-md-2 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100">Buscar</button>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle admin-table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Usuario</th>
                                        <th>Feria</th>
                                        <th>Fecha de feria</th>
                                        <th>Fecha de participación</th>
                                        <th class="admin-actions">Acciones</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <?php if (!$participaciones) : ?>
                                        <tr>
                                            <td colspan="6" class="text-center text-muted py-4">
                                                No se encontraron participaciones.
                                            </td>
                                        </tr>
                                    <?php endif; ?>

                                    <?php foreach ($participaciones as $participacion) : ?>
                                        <tr>
                                            <td><?= (int) $participacion["id"] ?></td>

                                            <td>
                                                <?= e($participacion["usuario_nombre"] ?? "Sin usuario") ?>
                                                <div class="small text-muted">
                                                    <?= e($participacion["usuario_email"] ?? "") ?>
                                                </div>
                                            </td>

                                            <td>
                                                <?= e($participacion["feria_titulo"] ?? "Sin feria") ?>
                                            </td>

                                            <td><?= e(formatearFecha($participacion["feria_fecha"] ?? null)) ?></td>

                                            <td><?= e(formatearFecha($participacion["fecha_participacion"] ?? null)) ?></td>

                                            <td>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <?php if (!empty($participacion["usuario_id"])) : ?>
                                                        <a
                                                            href="/perfil.php?id=<?= (int) $participacion["usuario_id"] ?>"
                                                            class="btn btn-sm btn-outline-primary"
                                                        >
                                                            Ver perfil
                                                        </a>
                                                    <?php endif; ?>

                                                    <?php if (!empty($participacion["feria_id"])) : ?>
                                                        <a
                                                            href="/feria.php?id=<?= (int) $participacion["feria_id"] ?>"
                                                            class="btn btn-sm btn-outline-secondary"
                                                        >
                                                            Ver feria
                                                        </a>
                                                    <?php endif; ?>

                                                    <form method="POST" action="/admin.php#participaciones">
                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_admin"]) ?>">
                                                        <input type="hidden" name="accion" value="eliminar_participacion">
                                                        <input type="hidden" name="participacion_id" value="<?= (int) $participacion["id"] ?>">

                                                        <button
                                                            type="submit"
                                                            class="btn btn-sm btn-danger"
                                                            onclick="return confirm('¿Eliminar esta participación?')"
                                                        >
                                                            Eliminar
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </div>
</main>

<?php include("../templates/footer.php"); ?>