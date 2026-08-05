<?php

/*
|--------------------------------------------------------------------------
| SESIÓN
|--------------------------------------------------------------------------
| La sesión debe iniciarse antes de cargar cualquier archivo que pueda
| generar contenido, espacios o encabezados.
*/

ini_set("session.save_path", "/tmp");

session_name("TECNOFERIASESSID");

session_set_cookie_params([
    "lifetime" => 0,
    "path" => "/",
    "domain" => "",
    "secure" => !empty($_SERVER["HTTPS"])
        && $_SERVER["HTTPS"] !== "off",
    "httponly" => true,
    "samesite" => "Lax"
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    $sesionIniciada = session_start();

    if (!$sesionIniciada) {
        error_log(
            "No se pudo iniciar la sesión"
            . " | save_path=" . session_save_path()
            . " | writable="
            . (is_writable(session_save_path()) ? "si" : "no")
        );

        http_response_code(500);
        exit("No se pudo iniciar la sesión del sistema.");
    }
}

require_once("../config/app.php");
require_once("../config/database.php");
require_once("../config/image_upload.php");

function h($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, "UTF-8");
}

function validarCuit(string $cuit): bool
{
    $cuit = preg_replace('/\D/', '', $cuit);

    if (strlen($cuit) !== 11) {
        return false;
    }

    $multiplicadores = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
    $suma = 0;

    for ($i = 0; $i < 10; $i++) {
        $suma += ((int) $cuit[$i]) * $multiplicadores[$i];
    }

    $verificador = 11 - ($suma % 11);

    if ($verificador === 11) {
        $verificador = 0;
    } elseif ($verificador === 10) {
        $verificador = 9;
    }

    return $verificador === (int) $cuit[10];
}

function archivoImagenValido(array $archivo, int $maxBytes = 5242880): bool
{
    if (($archivo["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return false;
    }

    if (($archivo["size"] ?? 0) > $maxBytes) {
        return false;
    }

    $tiposPermitidos = ["image/jpeg", "image/png", "image/webp"];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($archivo["tmp_name"]);

    return in_array($mime, $tiposPermitidos, true);
}

if (empty($_SESSION["csrf_registro"])) {
    $_SESSION["csrf_registro"] = bin2hex(random_bytes(32));
}

$mensaje = null;
$tipo = "info";

$campos = [
    "tipo_cuenta",
    "tipo_participacion",
    "nombre",
    "apellido",
    "username",
    "dni",
    "email",
    "telefono",
    "fecha_nacimiento",
    "genero",
    "pais",
    "provincia",
    "municipio",
    "calle",
    "altura",
    "departamento",
    "institucion_nombre",
    "institucion_finalidad",
    "institucion_cuit",
    "institucion_email",
    "institucion_telefono",
    "institucion_pais",
    "institucion_provincia",
    "institucion_municipio",
    "institucion_calle",
    "institucion_altura",
    "institucion_latitud",
    "institucion_longitud"
];

$datos = array_fill_keys($campos, "");
$datos["tipo_cuenta"] = "persona";
$datos["tipo_participacion"] = "participante";
$datos["pais"] = "Argentina";
$datos["institucion_pais"] = "Argentina";

$postRechazadoPorTamano = false;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    /*
     * Cuando post_max_size es superado, PHP deja vacíos $_POST y $_FILES
     * antes de ejecutar este archivo. Detectamos esa situación para mostrar
     * el mensaje correcto y no confundirla con un vencimiento de sesión.
     */
    $contentLength = (int) ($_SERVER["CONTENT_LENGTH"] ?? 0);
    if ($contentLength > 0 && empty($_POST) && empty($_FILES)) {
        $postRechazadoPorTamano = true;
    }

    foreach ($campos as $campo) {
        $datos[$campo] = trim($_POST[$campo] ?? "");
    }

    $datos["institucion_cuit"] = preg_replace('/\D/', '', $datos["institucion_cuit"]);

    $password = $_POST["password"] ?? "";
    $confirmar = $_POST["password_confirmacion"] ?? "";

    if ($postRechazadoPorTamano) {
        $mensaje = "Los archivos seleccionados superan el tamaño total permitido por el servidor. Las fotos se optimizan automáticamente antes del envío, pero si el problema continúa seleccioná imágenes más livianas.";
        $tipo = "danger";
    } elseif (!hash_equals(
    $_SESSION["csrf_registro"] ?? "",
    $_POST["csrf_token"] ?? ""
)) {
    error_log(
        "Fallo CSRF registro"
        . " | session_id=" . session_id()
        . " | token_sesion=" . (!empty($_SESSION["csrf_registro"]) ? "si" : "no")
        . " | token_post=" . (!empty($_POST["csrf_token"]) ? "si" : "no")
        . " | post=" . count($_POST)
        . " | files=" . count($_FILES)
        . " | content_length=" . ($_SERVER["CONTENT_LENGTH"] ?? "0")
    );
        $mensaje = "La sesión del formulario venció. Recargá la página e intentá nuevamente.";
        $tipo = "danger";
    } elseif (!in_array($datos["tipo_cuenta"], ["persona", "institucion"], true)) {
        $mensaje = "Seleccioná un tipo de cuenta válido.";
        $tipo = "warning";
    } elseif (!in_array($datos["tipo_participacion"], ["participante", "publicador"], true)) {
        $mensaje = "Seleccioná si querés participar de las ferias o también publicarlas.";
        $tipo = "warning";
    } elseif (in_array("", [
        $datos["nombre"],
        $datos["apellido"],
        $datos["username"],
        $datos["dni"],
        $datos["email"],
        $password,
        $confirmar
    ], true)) {
        $mensaje = "Completá todos los campos personales obligatorios.";
        $tipo = "warning";
    } elseif (!filter_var($datos["email"], FILTER_VALIDATE_EMAIL)) {
        $mensaje = "El correo electrónico personal no es válido.";
        $tipo = "warning";
    } elseif (!preg_match('/^[a-zA-Z0-9_.-]{4,30}$/', $datos["username"])) {
        $mensaje = "El nombre de usuario debe tener entre 4 y 30 caracteres y solo puede contener letras, números, puntos, guiones y guion bajo.";
        $tipo = "warning";
    } elseif (!preg_match('/^[0-9]{7,10}$/', $datos["dni"])) {
        $mensaje = "El DNI debe contener entre 7 y 10 números.";
        $tipo = "warning";
    } elseif (strlen($password) < 8) {
        $mensaje = "La contraseña debe tener al menos 8 caracteres.";
        $tipo = "warning";
    } elseif ($password !== $confirmar) {
        $mensaje = "Las contraseñas no coinciden.";
        $tipo = "warning";
    } elseif ($datos["fecha_nacimiento"] !== "" && strtotime($datos["fecha_nacimiento"]) > time()) {
        $mensaje = "La fecha de nacimiento no puede ser futura.";
        $tipo = "warning";
    } elseif (!isset($_FILES["dni_frente"]) || !archivoImagenValido($_FILES["dni_frente"])) {
        $mensaje = "Subí una imagen válida del frente del DNI en formato JPG, PNG o WEBP, con un máximo de 5 MB.";
        $tipo = "warning";
    } elseif (!isset($_FILES["dni_reverso"]) || !archivoImagenValido($_FILES["dni_reverso"])) {
        $mensaje = "Subí una imagen válida del reverso del DNI en formato JPG, PNG o WEBP, con un máximo de 5 MB.";
        $tipo = "warning";
    } elseif (
        $datos["tipo_cuenta"] === "institucion" &&
        in_array("", [
            $datos["institucion_nombre"],
            $datos["institucion_finalidad"],
            $datos["institucion_cuit"],
            $datos["institucion_provincia"],
            $datos["institucion_municipio"],
            $datos["institucion_calle"],
            $datos["institucion_altura"],
            $datos["institucion_latitud"],
            $datos["institucion_longitud"]
        ], true)
    ) {
        $mensaje = "Completá todos los datos obligatorios de la institución y seleccioná su ubicación en el mapa.";
        $tipo = "warning";
    } elseif ($datos["tipo_cuenta"] === "institucion" && !validarCuit($datos["institucion_cuit"])) {
        $mensaje = "El CUIT de la institución no es válido.";
        $tipo = "warning";
    } elseif (
        $datos["tipo_cuenta"] === "institucion" &&
        $datos["institucion_email"] !== "" &&
        !filter_var($datos["institucion_email"], FILTER_VALIDATE_EMAIL)
    ) {
        $mensaje = "El correo electrónico institucional no es válido.";
        $tipo = "warning";
    } elseif (
        $datos["tipo_cuenta"] === "institucion" &&
        (!is_numeric($datos["institucion_latitud"]) || !is_numeric($datos["institucion_longitud"]))
    ) {
        $mensaje = "La ubicación seleccionada para la institución no es válida.";
        $tipo = "warning";
    } else {
        try {
            $stmt = $conn->prepare(
                "SELECT id, email, username, dni, tipo_cuenta, estado_verificacion
                 FROM users
                 WHERE LOWER(email) = LOWER(:email)
                    OR LOWER(username) = LOWER(:username)
                    OR dni = :dni
                 LIMIT 1"
            );

            $stmt->execute([
                ":email" => $datos["email"],
                ":username" => $datos["username"],
                ":dni" => $datos["dni"]
            ]);

            $existe = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existe) {
                $estadoExistente = (string) ($existe["estado_verificacion"] ?? "verificado");

                if ($estadoExistente === "pendiente") {
                    $mensaje = "Ya recibimos un registro con estos datos y actualmente está pendiente de verificación. No necesitás enviarlo nuevamente. Un administrador revisará la documentación presentada.";
                    $tipo = "info";
                } elseif ($estadoExistente === "rechazado") {
                    $mensaje = "Ya existe una solicitud asociada a estos datos y fue rechazada. Comunicate con la administración para conocer el motivo o actualizar la documentación.";
                    $tipo = "danger";
                } elseif (strcasecmp((string) ($existe["email"] ?? ""), $datos["email"]) === 0) {
                    $mensaje = "Ese correo electrónico ya pertenece a una cuenta verificada. Podés iniciar sesión o recuperar la contraseña.";
                    $tipo = "warning";
                } elseif (strcasecmp((string) ($existe["username"] ?? ""), $datos["username"]) === 0) {
                    $mensaje = "Ese nombre de usuario ya está en uso. Elegí uno diferente.";
                    $tipo = "warning";
                } else {
                    $mensaje = "Ese DNI ya pertenece a una cuenta verificada. No es necesario volver a registrarse.";
                    $tipo = "warning";
                }
            } else {
                if ($datos["tipo_cuenta"] === "institucion") {
                    $stmt = $conn->prepare(
                        "SELECT i.id, u.estado_verificacion
                         FROM instituciones i
                         INNER JOIN users u ON u.id = i.user_id
                         WHERE i.cuit = :cuit
                         LIMIT 1"
                    );
                    $stmt->execute([":cuit" => $datos["institucion_cuit"]]);
                    $institucionExistente = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($institucionExistente) {
                        $estadoInstitucion = (string) ($institucionExistente["estado_verificacion"] ?? "verificado");

                        if ($estadoInstitucion === "pendiente") {
                            $mensaje = "La institución con ese CUIT ya fue registrada y está pendiente de verificación. No necesitás enviar otra solicitud.";
                            $tipo = "info";
                        } elseif ($estadoInstitucion === "rechazado") {
                            $mensaje = "La solicitud de esa institución fue rechazada. Comunicate con la administración para revisar o actualizar la documentación.";
                            $tipo = "danger";
                        } else {
                            $mensaje = "Ya existe una institución verificada con ese CUIT.";
                            $tipo = "warning";
                        }
                    }
                }

                if ($mensaje === null) {
                    $fotoPerfil = null;
                    $dniFrente = null;
                    $dniReverso = null;

                    if (!empty($_FILES["foto_perfil"]["tmp_name"])) {
                        $fotoPerfil = subirImagen($_FILES["foto_perfil"], "tecnoferia/perfiles");
                    }

                    $dniFrente = subirImagen($_FILES["dni_frente"], "tecnoferia/documentacion/dni");
                    $dniReverso = subirImagen($_FILES["dni_reverso"], "tecnoferia/documentacion/dni");

                    $conn->beginTransaction();

                    $sqlUsuario = "INSERT INTO users (
                            nombre,
                            apellido,
                            username,
                            dni,
                            email,
                            password,
                            telefono,
                            fecha_nacimiento,
                            genero,
                            pais,
                            provincia,
                            municipio,
                            calle,
                            altura,
                            departamento,
                            foto_perfil,
                            tipo_cuenta,
                            tipo_participacion,
                            dni_frente,
                            dni_reverso,
                            estado_verificacion,
                            rol,
                            activo,
                            created_at,
                            updated_at
                        ) VALUES (
                            :nombre,
                            :apellido,
                            :username,
                            :dni,
                            :email,
                            :password,
                            :telefono,
                            :fecha_nacimiento,
                            :genero,
                            :pais,
                            :provincia,
                            :municipio,
                            :calle,
                            :altura,
                            :departamento,
                            :foto_perfil,
                            :tipo_cuenta,
                            :tipo_participacion,
                            :dni_frente,
                            :dni_reverso,
                            'pendiente',
                            'feriante',
                            TRUE,
                            CURRENT_TIMESTAMP,
                            CURRENT_TIMESTAMP
                        )
                        RETURNING id";

                    $stmt = $conn->prepare($sqlUsuario);
                    $stmt->execute([
                        ":nombre" => $datos["nombre"],
                        ":apellido" => $datos["apellido"],
                        ":username" => $datos["username"],
                        ":dni" => $datos["dni"],
                        ":email" => $datos["email"],
                        ":password" => password_hash($password, PASSWORD_DEFAULT),
                        ":telefono" => $datos["telefono"] ?: null,
                        ":fecha_nacimiento" => $datos["fecha_nacimiento"] ?: null,
                        ":genero" => $datos["genero"] ?: null,
                        ":pais" => $datos["pais"] ?: null,
                        ":provincia" => $datos["provincia"] ?: null,
                        ":municipio" => $datos["municipio"] ?: null,
                        ":calle" => $datos["calle"] ?: null,
                        ":altura" => $datos["altura"] ?: null,
                        ":departamento" => $datos["departamento"] ?: null,
                        ":foto_perfil" => $fotoPerfil,
                        ":tipo_cuenta" => $datos["tipo_cuenta"],
                        ":tipo_participacion" => $datos["tipo_participacion"],
                        ":dni_frente" => $dniFrente,
                        ":dni_reverso" => $dniReverso
                    ]);

                    $usuarioId = (int) $stmt->fetchColumn();

                    if ($datos["tipo_cuenta"] === "institucion") {
                        $sqlInstitucion = "INSERT INTO instituciones (
                                user_id,
                                nombre,
                                finalidad,
                                cuit,
                                email,
                                telefono,
                                pais,
                                provincia,
                                municipio,
                                calle,
                                altura,
                                latitud,
                                longitud,
                                created_at,
                                updated_at
                            ) VALUES (
                                :user_id,
                                :nombre,
                                :finalidad,
                                :cuit,
                                :email,
                                :telefono,
                                :pais,
                                :provincia,
                                :municipio,
                                :calle,
                                :altura,
                                :latitud,
                                :longitud,
                                CURRENT_TIMESTAMP,
                                CURRENT_TIMESTAMP
                            )";

                        $stmt = $conn->prepare($sqlInstitucion);
                        $stmt->execute([
                            ":user_id" => $usuarioId,
                            ":nombre" => $datos["institucion_nombre"],
                            ":finalidad" => $datos["institucion_finalidad"],
                            ":cuit" => $datos["institucion_cuit"],
                            ":email" => $datos["institucion_email"] ?: null,
                            ":telefono" => $datos["institucion_telefono"] ?: null,
                            ":pais" => $datos["institucion_pais"] ?: null,
                            ":provincia" => $datos["institucion_provincia"],
                            ":municipio" => $datos["institucion_municipio"],
                            ":calle" => $datos["institucion_calle"],
                            ":altura" => $datos["institucion_altura"],
                            ":latitud" => $datos["institucion_latitud"],
                            ":longitud" => $datos["institucion_longitud"]
                        ]);
                    }

                    $conn->commit();

                    $_SESSION["registro_success"] = $datos["tipo_cuenta"] === "institucion"
                        ? "La solicitud de registro de la institución fue enviada correctamente. La cuenta quedó pendiente de verificación por un administrador."
                        : "Tu solicitud de registro fue enviada correctamente. La cuenta quedó pendiente de verificación por un administrador.";
                    unset($_SESSION["csrf_registro"]);

                    header("Location: /login.php");
                    exit;
                }
            }
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log("Error en registro: " . $e->getMessage());
            $mensaje = "No se pudo completar el registro por un inconveniente del sistema. La operación fue cancelada y no se creó una cuenta incompleta. Revisá los datos e intentá nuevamente. Si el problema continúa, comunicate con la administración.";
            $tipo = "danger";
        }
    }
}

include("../templates/header.php");
?>

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIINfQ3ynhQpqo9jMZVx5rMZ/3ckG9gW7r0="
    crossorigin=""
>

<style>
    .tipo-cuenta-card {
        cursor: pointer;
        border: 2px solid #dee2e6;
        transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
    }

    .tipo-cuenta-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 .5rem 1rem rgba(0, 0, 0, .08);
    }

    .tipo-cuenta-card.seleccionada {
        border-color: var(--bs-primary);
        box-shadow: 0 0 0 .2rem rgba(var(--bs-primary-rgb), .15);
    }

    #mapaInstitucion {
        min-height: 380px;
        border-radius: .5rem;
        border: 1px solid #dee2e6;
    }

    .paso-registro {
        display: none;
    }

    .paso-registro.activo {
        display: block;
    }

    .indicador-paso {
        width: 38px;
        height: 38px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border-radius: 50%;
        background: #e9ecef;
        font-weight: 700;
    }

    .indicador-paso.activo {
        background: var(--bs-primary);
        color: #fff;
    }
    .participation-option {
        cursor: pointer;
        transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
    }

    .participation-option:hover {
        transform: translateY(-2px);
    }

    .participation-option.seleccionada {
        border-color: var(--bs-primary) !important;
        box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075);
    }
</style>

<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-xl-10">
            <?php
            $breadcrumb = ["Inicio" => "/index.php", "Registro" => null];
            require("../templates/breadcrumb.php");
            ?>

            <div class="card shadow-sm border-0">
                <div class="card-body p-4 p-lg-5">
                    <h1 class="h2">Crear una cuenta</h1>
                    <p class="text-muted">
                        Registrate como persona o como responsable de una institución y elegí si querés participar de la comunidad o también publicar ferias. Todas las cuentas nuevas quedan pendientes de verificación.
                    </p>

                    <?php if ($mensaje): ?>
                        <div class="alert alert-<?= h($tipo) ?>" role="alert" id="mensajeRegistro">
                            <div class="fw-semibold mb-1">
                                <?= $tipo === "danger" ? "No se pudo completar la solicitud" : ($tipo === "info" ? "Solicitud ya registrada" : "Revisá la información") ?>
                            </div>
                            <div><?= h($mensaje) ?></div>
                            <?php if (str_contains($mensaje, "verificada") || str_contains($mensaje, "iniciar sesión")): ?>
                                <div class="mt-3 d-flex gap-2 flex-wrap">
                                    <a href="/login.php" class="btn btn-sm btn-outline-dark">Iniciar sesión</a>
                                    <a href="/recuperar_password.php" class="btn btn-sm btn-outline-dark">Recuperar contraseña</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex justify-content-center gap-3 flex-wrap mb-4" aria-label="Progreso del registro">
                        <div><span class="indicador-paso activo" data-indicador="1">1</span> Tipo</div>
                        <div><span class="indicador-paso" data-indicador="2">2</span> Responsable</div>
                        <div><span class="indicador-paso" data-indicador="3">3</span> Documentación</div>
                        <div><span class="indicador-paso" data-indicador="4">4</span> Institución</div>
                        <div><span class="indicador-paso" data-indicador="5">5</span> Acceso</div>
                    </div>

                    <form id="formRegistro" method="POST" enctype="multipart/form-data" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION["csrf_registro"]) ?>">
                        <input type="hidden" id="tipo_cuenta" name="tipo_cuenta" value="<?= h($datos["tipo_cuenta"]) ?>">

                        <section class="paso-registro activo" data-paso="1">
                            <h2 class="h4 mb-4">¿Qué tipo de cuenta querés crear?</h2>

                            <div class="row g-4">
                                <div class="col-md-6">
                                    <button type="button" class="card tipo-cuenta-card h-100 w-100 text-start bg-transparent" data-tipo="persona">
                                        <div class="card-body p-4">
                                            <h3 class="h5">Persona</h3>
                                            <p class="text-muted mb-0">
                                                Para participar, crear ferias y publicar actividades a título personal.
                                            </p>
                                        </div>
                                    </button>
                                </div>

                                <div class="col-md-6">
                                    <button type="button" class="card tipo-cuenta-card h-100 w-100 text-start bg-transparent" data-tipo="institucion">
                                        <div class="card-body p-4">
                                            <h3 class="h5">Institución</h3>
                                            <p class="text-muted mb-0">
                                                La persona responsable quedará como administradora de la cuenta institucional.
                                            </p>
                                        </div>
                                    </button>
                                </div>
                            </div>

                            <div class="mt-5">
                                <h3 class="h5 mb-3">¿Cómo querés participar en TecnoFeria?</h3>
                                <p class="text-muted">
                                    Esta elección permitirá que el administrador identifique quién solicita autorización para publicar ferias.
                                </p>

                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="card h-100 border participation-option">
                                            <div class="card-body p-4">
                                                <div class="form-check">
                                                    <input
                                                        class="form-check-input"
                                                        type="radio"
                                                        name="tipo_participacion"
                                                        id="tipo_participacion_participante"
                                                        value="participante"
                                                        <?= $datos["tipo_participacion"] === "participante" ? "checked" : "" ?>
                                                        required
                                                    >
                                                    <span class="form-check-label fw-semibold">
                                                        Quiero explorar y participar
                                                    </span>
                                                </div>
                                                <p class="text-muted small mt-3 mb-0">
                                                    Podrás ver ferias, indicar que te gustan, comentar, guardarlas y confirmar tu asistencia.
                                                </p>
                                            </div>
                                        </label>
                                    </div>

                                    <div class="col-md-6">
                                        <label class="card h-100 border participation-option">
                                            <div class="card-body p-4">
                                                <div class="form-check">
                                                    <input
                                                        class="form-check-input"
                                                        type="radio"
                                                        name="tipo_participacion"
                                                        id="tipo_participacion_publicador"
                                                        value="publicador"
                                                        <?= $datos["tipo_participacion"] === "publicador" ? "checked" : "" ?>
                                                        required
                                                    >
                                                    <span class="form-check-label fw-semibold">
                                                        También quiero publicar ferias
                                                    </span>
                                                </div>
                                                <p class="text-muted small mt-3 mb-0">
                                                    Además de participar, podrás crear y administrar ferias cuando el administrador apruebe tu solicitud.
                                                </p>
                                            </div>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end mt-4">
                                <button type="button" class="btn btn-primary btn-siguiente">Siguiente</button>
                            </div>
                        </section>

                        <section class="paso-registro" data-paso="2">
                            <h2 class="h4 border-bottom pb-2 mb-4">Datos de la persona responsable</h2>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="nombre">Nombre *</label>
                                    <input class="form-control" id="nombre" name="nombre" value="<?= h($datos["nombre"]) ?>" required>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="apellido">Apellido *</label>
                                    <input class="form-control" id="apellido" name="apellido" value="<?= h($datos["apellido"]) ?>" required>
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="dni">DNI *</label>
                                    <input class="form-control" id="dni" name="dni" inputmode="numeric" maxlength="10" value="<?= h($datos["dni"]) ?>" required>
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="fecha_nacimiento">Fecha de nacimiento</label>
                                    <input class="form-control" id="fecha_nacimiento" name="fecha_nacimiento" type="date" max="<?= date("Y-m-d") ?>" value="<?= h($datos["fecha_nacimiento"]) ?>">
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="genero">Género</label>
                                    <select class="form-select" id="genero" name="genero">
                                        <option value="">Seleccionar</option>
                                        <?php foreach (["Masculino", "Femenino", "No binario", "Otro", "Prefiero no informar"] as $genero): ?>
                                            <option value="<?= h($genero) ?>" <?= $datos["genero"] === $genero ? "selected" : "" ?>>
                                                <?= h($genero) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="email">Correo electrónico *</label>
                                    <input class="form-control" id="email" type="email" name="email" value="<?= h($datos["email"]) ?>" required>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="telefono">Teléfono</label>
                                    <input class="form-control" id="telefono" name="telefono" value="<?= h($datos["telefono"]) ?>">
                                </div>

                                <div class="col-12 mb-3">
                                    <label class="form-label" for="foto_perfil">Foto de perfil</label>
                                    <input class="form-control" id="foto_perfil" type="file" name="foto_perfil" accept="image/jpeg,image/png,image/webp">
                                    <div class="form-text">Opcional. JPG, PNG o WEBP. Máximo 5 MB. Se optimiza automáticamente antes del envío.</div>
                                </div>
                            </div>

                            <h3 class="h5 border-bottom pb-2 mt-4">Domicilio personal</h3>
                            <div class="row">
                                <?php foreach ([
                                    ["pais", "País", "4"],
                                    ["provincia", "Provincia", "4"],
                                    ["municipio", "Municipio/localidad", "4"],
                                    ["calle", "Calle", "6"],
                                    ["altura", "Altura", "3"],
                                    ["departamento", "Departamento/piso/unidad", "3"]
                                ] as [$nombreCampo, $etiqueta, $columnas]): ?>
                                    <div class="col-md-<?= h($columnas) ?> mb-3">
                                        <label class="form-label" for="<?= h($nombreCampo) ?>"><?= h($etiqueta) ?></label>
                                        <input class="form-control" id="<?= h($nombreCampo) ?>" name="<?= h($nombreCampo) ?>" value="<?= h($datos[$nombreCampo]) ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="d-flex justify-content-between mt-4">
                                <button type="button" class="btn btn-outline-secondary btn-anterior">Anterior</button>
                                <button type="button" class="btn btn-primary btn-siguiente">Siguiente</button>
                            </div>
                        </section>

                        <section class="paso-registro" data-paso="3">
                            <h2 class="h4 border-bottom pb-2 mb-4">Verificación de identidad</h2>

                            <div class="alert alert-info">
                                Las imágenes del DNI serán utilizadas únicamente por los administradores para verificar la identidad de la persona responsable.
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="dni_frente">Frente del DNI *</label>
                                    <input class="form-control" id="dni_frente" type="file" name="dni_frente" accept="image/jpeg,image/png,image/webp" required>
                                    <div class="form-text">JPG, PNG o WEBP. Máximo 5 MB. Se optimiza automáticamente antes del envío.</div>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="dni_reverso">Reverso del DNI *</label>
                                    <input class="form-control" id="dni_reverso" type="file" name="dni_reverso" accept="image/jpeg,image/png,image/webp" required>
                                    <div class="form-text">JPG, PNG o WEBP. Máximo 5 MB. Se optimiza automáticamente antes del envío.</div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-between mt-4">
                                <button type="button" class="btn btn-outline-secondary btn-anterior">Anterior</button>
                                <button type="button" class="btn btn-primary btn-siguiente">Siguiente</button>
                            </div>
                        </section>

                        <section class="paso-registro" data-paso="4">
                            <div id="bloqueInstitucion">
                                <h2 class="h4 border-bottom pb-2 mb-4">Datos de la institución</h2>

                                <div class="row">
                                    <div class="col-md-8 mb-3">
                                        <label class="form-label" for="institucion_nombre">Nombre de la institución *</label>
                                        <input class="form-control campo-institucion" id="institucion_nombre" name="institucion_nombre" value="<?= h($datos["institucion_nombre"]) ?>">
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label" for="institucion_cuit">CUIT *</label>
                                        <input class="form-control campo-institucion" id="institucion_cuit" name="institucion_cuit" inputmode="numeric" maxlength="13" placeholder="30-12345678-9" value="<?= h($datos["institucion_cuit"]) ?>">
                                    </div>

                                    <div class="col-12 mb-3">
                                        <label class="form-label" for="institucion_finalidad">Finalidad de la institución *</label>
                                        <textarea class="form-control campo-institucion" id="institucion_finalidad" name="institucion_finalidad" rows="4" maxlength="1500"><?= h($datos["institucion_finalidad"]) ?></textarea>
                                        <div class="form-text">Describí brevemente su actividad, objetivos y público destinatario.</div>
                                    </div>

                                    <div class="col-md-6 mb-3">
                                        <label class="form-label" for="institucion_email">Correo institucional</label>
                                        <input class="form-control" id="institucion_email" type="email" name="institucion_email" value="<?= h($datos["institucion_email"]) ?>">
                                    </div>

                                    <div class="col-md-6 mb-3">
                                        <label class="form-label" for="institucion_telefono">Teléfono institucional</label>
                                        <input class="form-control" id="institucion_telefono" name="institucion_telefono" value="<?= h($datos["institucion_telefono"]) ?>">
                                    </div>
                                </div>

                                <h3 class="h5 border-bottom pb-2 mt-4">Domicilio institucional</h3>
                                <div class="row">
                                    <div class="col-md-4 mb-3">
                                        <label class="form-label" for="institucion_pais">País</label>
                                        <input class="form-control" id="institucion_pais" name="institucion_pais" value="<?= h($datos["institucion_pais"]) ?>">
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label" for="institucion_provincia">Provincia *</label>
                                        <input class="form-control campo-institucion" id="institucion_provincia" name="institucion_provincia" value="<?= h($datos["institucion_provincia"]) ?>">
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label" for="institucion_municipio">Municipio/localidad *</label>
                                        <input class="form-control campo-institucion" id="institucion_municipio" name="institucion_municipio" value="<?= h($datos["institucion_municipio"]) ?>">
                                    </div>

                                    <div class="col-md-8 mb-3">
                                        <label class="form-label" for="institucion_calle">Calle *</label>
                                        <input class="form-control campo-institucion" id="institucion_calle" name="institucion_calle" value="<?= h($datos["institucion_calle"]) ?>">
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label" for="institucion_altura">Altura *</label>
                                        <input class="form-control campo-institucion" id="institucion_altura" name="institucion_altura" value="<?= h($datos["institucion_altura"]) ?>">
                                    </div>
                                </div>

                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                    <label class="form-label mb-0">Ubicación en el mapa *</label>
                                    <button type="button" id="usarUbicacion" class="btn btn-sm btn-outline-primary">Usar mi ubicación</button>
                                </div>

                                <div id="mapaInstitucion"></div>
                                <div class="form-text mb-3">
                                    Hacé clic en el mapa para señalar el domicilio exacto de la institución.
                                </div>

                                <input type="hidden" class="campo-institucion" id="institucion_latitud" name="institucion_latitud" value="<?= h($datos["institucion_latitud"]) ?>">
                                <input type="hidden" class="campo-institucion" id="institucion_longitud" name="institucion_longitud" value="<?= h($datos["institucion_longitud"]) ?>">

                                <div id="coordenadasSeleccionadas" class="alert alert-secondary py-2 d-none"></div>
                            </div>

                            <div id="mensajePersona" class="alert alert-success d-none">
                                Elegiste una cuenta personal. No necesitás completar datos institucionales.
                            </div>

                            <div class="d-flex justify-content-between mt-4">
                                <button type="button" class="btn btn-outline-secondary btn-anterior">Anterior</button>
                                <button type="button" class="btn btn-primary btn-siguiente">Siguiente</button>
                            </div>
                        </section>

                        <section class="paso-registro" data-paso="5">
                            <h2 class="h4 border-bottom pb-2 mb-4">Datos de acceso</h2>

                            <div class="row">
                                <div class="col-12 mb-3">
                                    <label class="form-label" for="username">Nombre de usuario *</label>
                                    <input class="form-control" id="username" name="username" value="<?= h($datos["username"]) ?>" minlength="4" maxlength="30" required>
                                    <div class="form-text">Entre 4 y 30 caracteres.</div>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="password">Contraseña *</label>
                                    <input class="form-control" id="password" type="password" name="password" minlength="8" required>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label class="form-label" for="password_confirmacion">Confirmar contraseña *</label>
                                    <input class="form-control" id="password_confirmacion" type="password" name="password_confirmacion" minlength="8" required>
                                </div>
                            </div>

                            <div class="alert alert-warning">
                                Al enviar el formulario, la cuenta quedará en estado <strong>pendiente</strong> hasta que un administrador revise la documentación.
                            </div>

                            <div class="d-flex justify-content-between align-items-center gap-2 mt-4 flex-wrap">
                                <button type="button" class="btn btn-outline-secondary btn-anterior">Anterior</button>
                                <div class="d-flex gap-2">
                                    <a class="btn btn-outline-secondary" href="/login.php">Ya tengo una cuenta</a>
                                    <button type="submit" class="btn btn-primary" id="btnEnviarRegistro">
                                        <span class="spinner-border spinner-border-sm me-2 d-none" id="spinnerRegistro" aria-hidden="true"></span>
                                        <span id="textoBotonRegistro">Enviar registro</span>
                                    </button>
                                </div>
                            </div>

                            <div id="estadoEnvioRegistro" class="alert alert-info mt-3 d-none" role="status" aria-live="polite">
                                <strong>Procesando el registro...</strong><br>
                                Estamos validando los datos y cargando la documentación. No cierres esta página ni vuelvas a presionar el botón.
                            </div>
                        </section>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo="
    crossorigin=""
></script>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const formulario = document.getElementById("formRegistro");
    const campoTipo = document.getElementById("tipo_cuenta");
    const tarjetasTipo = document.querySelectorAll(".tipo-cuenta-card");
    const pasos = document.querySelectorAll(".paso-registro");
    const indicadores = document.querySelectorAll("[data-indicador]");
    const bloqueInstitucion = document.getElementById("bloqueInstitucion");
    const mensajePersona = document.getElementById("mensajePersona");
    const camposInstitucion = document.querySelectorAll(".campo-institucion");
    const opcionesParticipacion = document.querySelectorAll('input[name="tipo_participacion"]');

    function actualizarSeleccionParticipacion() {
        opcionesParticipacion.forEach(function (opcion) {
            const tarjeta = opcion.closest(".participation-option");
            if (tarjeta) {
                tarjeta.classList.toggle("seleccionada", opcion.checked);
            }
        });
    }

    opcionesParticipacion.forEach(function (opcion) {
        opcion.addEventListener("change", actualizarSeleccionParticipacion);
    });

    actualizarSeleccionParticipacion();

    let pasoActual = 1;
    let mapa = null;
    let marcador = null;

    function seleccionarTipo(tipo) {
        campoTipo.value = tipo;

        tarjetasTipo.forEach(function (tarjeta) {
            tarjeta.classList.toggle("seleccionada", tarjeta.dataset.tipo === tipo);
        });

        actualizarBloqueInstitucion();
    }

    function actualizarBloqueInstitucion() {
        const esInstitucion = campoTipo.value === "institucion";

        bloqueInstitucion.classList.toggle("d-none", !esInstitucion);
        mensajePersona.classList.toggle("d-none", esInstitucion);

        camposInstitucion.forEach(function (campo) {
            campo.required = esInstitucion;
        });

        if (esInstitucion) {
            setTimeout(inicializarMapa, 150);
        }
    }

    function mostrarPaso(numero) {
        pasoActual = numero;

        pasos.forEach(function (paso) {
            paso.classList.toggle("activo", Number(paso.dataset.paso) === numero);
        });

        indicadores.forEach(function (indicador) {
            indicador.classList.toggle("activo", Number(indicador.dataset.indicador) === numero);
        });

        if (numero === 4 && campoTipo.value === "institucion") {
            setTimeout(inicializarMapa, 150);
        }

        window.scrollTo({ top: 0, behavior: "smooth" });
    }

    function validarPaso(numero) {
        const paso = document.querySelector('[data-paso="' + numero + '"]');
        const campos = paso.querySelectorAll("input, select, textarea");

        for (const campo of campos) {
            if (campo.disabled || !campo.required || campo.closest(".d-none")) {
                continue;
            }

            if (!campo.checkValidity()) {
                campo.reportValidity();
                return false;
            }
        }

        if (numero === 1 && !["persona", "institucion"].includes(campoTipo.value)) {
            alert("Seleccioná si querés registrarte como persona o como institución.");
            return false;
        }

        if (numero === 1 && !formulario.querySelector('input[name="tipo_participacion"]:checked')) {
            alert("Seleccioná si querés participar de las ferias o también publicarlas.");
            return false;
        }

        if (numero === 4 && campoTipo.value === "institucion") {
            const latitud = document.getElementById("institucion_latitud").value;
            const longitud = document.getElementById("institucion_longitud").value;

            if (!latitud || !longitud) {
                alert("Seleccioná la ubicación de la institución en el mapa.");
                return false;
            }
        }

        return true;
    }

    function inicializarMapa() {
        if (mapa) {
            mapa.invalidateSize();
            return;
        }

        const latGuardada = parseFloat(document.getElementById("institucion_latitud").value);
        const lngGuardada = parseFloat(document.getElementById("institucion_longitud").value);
        const tieneCoordenadas = Number.isFinite(latGuardada) && Number.isFinite(lngGuardada);
        const centro = tieneCoordenadas ? [latGuardada, lngGuardada] : [-28.4696, -65.7852];
        const zoom = tieneCoordenadas ? 16 : 5;

        mapa = L.map("mapaInstitucion").setView(centro, zoom);

        L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: "&copy; OpenStreetMap"
        }).addTo(mapa);

        if (tieneCoordenadas) {
            colocarMarcador(latGuardada, lngGuardada);
        }

        mapa.on("click", function (evento) {
            colocarMarcador(evento.latlng.lat, evento.latlng.lng);
        });
    }

    function colocarMarcador(latitud, longitud) {
        if (!mapa) {
            return;
        }

        if (marcador) {
            marcador.setLatLng([latitud, longitud]);
        } else {
            marcador = L.marker([latitud, longitud]).addTo(mapa);
        }

        document.getElementById("institucion_latitud").value = latitud.toFixed(7);
        document.getElementById("institucion_longitud").value = longitud.toFixed(7);

        const coordenadas = document.getElementById("coordenadasSeleccionadas");
        coordenadas.textContent = "Ubicación seleccionada: " + latitud.toFixed(7) + ", " + longitud.toFixed(7);
        coordenadas.classList.remove("d-none");
    }

    tarjetasTipo.forEach(function (tarjeta) {
        tarjeta.addEventListener("click", function () {
            seleccionarTipo(tarjeta.dataset.tipo);
        });
    });

    document.querySelectorAll(".btn-siguiente").forEach(function (boton) {
        boton.addEventListener("click", function () {
            if (validarPaso(pasoActual)) {
                mostrarPaso(Math.min(5, pasoActual + 1));
            }
        });
    });

    document.querySelectorAll(".btn-anterior").forEach(function (boton) {
        boton.addEventListener("click", function () {
            mostrarPaso(Math.max(1, pasoActual - 1));
        });
    });

    document.getElementById("usarUbicacion").addEventListener("click", function () {
        if (!navigator.geolocation) {
            alert("Tu navegador no permite obtener la ubicación.");
            return;
        }

        navigator.geolocation.getCurrentPosition(
            function (posicion) {
                inicializarMapa();
                const latitud = posicion.coords.latitude;
                const longitud = posicion.coords.longitude;
                mapa.setView([latitud, longitud], 16);
                colocarMarcador(latitud, longitud);
            },
            function () {
                alert("No se pudo obtener tu ubicación. Podés seleccionarla manualmente en el mapa.");
            }
        );
    });

    function cargarImagenDesdeArchivo(archivo) {
        return new Promise(function (resolve, reject) {
            const imagen = new Image();
            const url = URL.createObjectURL(archivo);

            imagen.onload = function () {
                URL.revokeObjectURL(url);
                resolve(imagen);
            };

            imagen.onerror = function () {
                URL.revokeObjectURL(url);
                reject(new Error("No se pudo leer la imagen " + archivo.name));
            };

            imagen.src = url;
        });
    }

    async function optimizarImagen(archivo, maxDimension = 1600, calidad = 0.80) {
        if (!archivo || !archivo.type.startsWith("image/")) {
            return archivo;
        }

        const imagen = await cargarImagenDesdeArchivo(archivo);
        let ancho = imagen.naturalWidth || imagen.width;
        let alto = imagen.naturalHeight || imagen.height;

        const escala = Math.min(1, maxDimension / ancho, maxDimension / alto);
        ancho = Math.max(1, Math.round(ancho * escala));
        alto = Math.max(1, Math.round(alto * escala));

        const canvas = document.createElement("canvas");
        canvas.width = ancho;
        canvas.height = alto;

        const contexto = canvas.getContext("2d");
        if (!contexto) {
            throw new Error("El navegador no pudo preparar la imagen.");
        }

        contexto.drawImage(imagen, 0, 0, ancho, alto);

        const blob = await new Promise(function (resolve, reject) {
            canvas.toBlob(
                function (resultado) {
                    if (resultado) {
                        resolve(resultado);
                    } else {
                        reject(new Error("No se pudo optimizar la imagen."));
                    }
                },
                "image/jpeg",
                calidad
            );
        });

        /*
         * Si la conversión excepcionalmente genera un archivo mayor,
         * conservamos el original.
         */
        if (blob.size >= archivo.size) {
            return archivo;
        }

        const nombreBase = archivo.name.replace(/\.[^.]+$/, "") || "imagen";
        return new File([blob], nombreBase + ".jpg", {
            type: "image/jpeg",
            lastModified: Date.now()
        });
    }

    function formatearTamano(bytes) {
        if (bytes < 1024) return bytes + " B";
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + " KB";
        return (bytes / (1024 * 1024)).toFixed(1) + " MB";
    }

    let envioEnCurso = false;

    formulario.addEventListener("submit", async function (evento) {
        evento.preventDefault();

        if (envioEnCurso) {
            return;
        }

        if (!validarPaso(5) || !formulario.checkValidity()) {
            formulario.classList.add("was-validated");
            return;
        }

        const botonEnviar = document.getElementById("btnEnviarRegistro");
        const spinner = document.getElementById("spinnerRegistro");
        const textoBoton = document.getElementById("textoBotonRegistro");
        const estadoEnvio = document.getElementById("estadoEnvioRegistro");

        envioEnCurso = true;
        botonEnviar.disabled = true;
        spinner.classList.remove("d-none");
        textoBoton.textContent = "Optimizando imágenes...";
        estadoEnvio.classList.remove("d-none");
        estadoEnvio.innerHTML =
            "<strong>Optimizando documentación...</strong><br>" +
            "Estamos reduciendo el tamaño de las imágenes para enviarlas de forma segura. No cierres esta página.";

        try {
            const formData = new FormData(formulario);
            const nombresImagenes = ["foto_perfil", "dni_frente", "dni_reverso"];
            let totalOriginal = 0;
            let totalOptimizado = 0;

            for (const nombreCampo of nombresImagenes) {
                const input = formulario.querySelector('input[name="' + nombreCampo + '"]');

                if (!input || !input.files || !input.files[0]) {
                    continue;
                }

                const original = input.files[0];
                totalOriginal += original.size;

                const optimizado = await optimizarImagen(original, 1600, 0.80);
                totalOptimizado += optimizado.size;
                formData.set(nombreCampo, optimizado, optimizado.name);
            }

            /*
             * Dejamos margen para los demás campos y límites habituales
             * de PHP. Si aun optimizado supera 7 MB, no lo enviamos.
             */
            const limiteSeguroTotal = 7 * 1024 * 1024;
            if (totalOptimizado > limiteSeguroTotal) {
                throw new Error(
                    "Las imágenes optimizadas todavía pesan " +
                    formatearTamano(totalOptimizado) +
                    ". Seleccioná imágenes más livianas."
                );
            }

            textoBoton.textContent = "Enviando solicitud...";
            estadoEnvio.innerHTML =
                "<strong>Enviando solicitud...</strong><br>" +
                "Tamaño original: " + formatearTamano(totalOriginal) +
                ". Tamaño optimizado: " + formatearTamano(totalOptimizado) +
                ". No cierres esta página.";

            const respuesta = await fetch(formulario.action || window.location.href, {
                method: "POST",
                body: formData,
                credentials: "same-origin",
                redirect: "follow",
                headers: {
                    "X-Requested-With": "XMLHttpRequest"
                }
            });

            if (!respuesta.ok) {
                throw new Error("El servidor respondió con el código " + respuesta.status + ".");
            }

            if (respuesta.redirected) {
                window.location.href = respuesta.url;
                return;
            }

            const html = await respuesta.text();
            document.open();
            document.write(html);
            document.close();
        } catch (error) {
            console.error("Error al enviar el registro:", error);

            envioEnCurso = false;
            botonEnviar.disabled = false;
            spinner.classList.add("d-none");
            textoBoton.textContent = "Enviar registro";

            estadoEnvio.classList.remove("alert-info");
            estadoEnvio.classList.add("alert-danger");
            estadoEnvio.innerHTML =
                "<strong>No se pudo enviar el registro.</strong><br>" +
                (error.message || "Revisá las imágenes e intentá nuevamente.");
        }
    });

    seleccionarTipo(campoTipo.value || "persona");
});
</script>

<?php include("../templates/footer.php"); ?>
