<?php
require_once("../config/app.php");
require_once("../config/database.php");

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

if (!isset($_GET["id"]) || !filter_var($_GET["id"], FILTER_VALIDATE_INT)) {
    header("Location: /admin.php");
    exit;
}

$usuario_id = (int) $_GET["id"];
$mensaje = null;
$tipoMensaje = "info";

/* =========================================================
   FUNCIONES AUXILIARES
========================================================= */

function e(?string $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, "UTF-8");
}

/* =========================================================
   CSRF
========================================================= */

if (empty($_SESSION["csrf_editar_usuario"])) {
    $_SESSION["csrf_editar_usuario"] = bin2hex(random_bytes(32));
}

/* =========================================================
   BUSCAR USUARIO
========================================================= */

$sql = "
    SELECT
        id,
        nombre,
        email,
        rol
    FROM users
    WHERE id = :id
    LIMIT 1
";

$stmt = $conn->prepare($sql);
$stmt->execute([":id" => $usuario_id]);

$usuario = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$usuario) {
    include("../templates/header.php");

    echo "
        <div class='container py-5'>
            <div class='alert alert-danger'>
                Usuario no encontrado.
            </div>

            <a href='/admin.php#usuarios' class='btn btn-outline-secondary'>
                ← Volver al panel
            </a>
        </div>
    ";

    include("../templates/footer.php");
    exit;
}

/* =========================================================
   ACTUALIZAR USUARIO
========================================================= */

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $csrfRecibido = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_editar_usuario"], $csrfRecibido)) {
        $mensaje = "La sesión del formulario venció. Recargá la página e intentá nuevamente.";
        $tipoMensaje = "danger";
    } else {
        $nombre = trim($_POST["nombre"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $rol = $_POST["rol"] ?? "feriante";
        $nuevaPassword = $_POST["nueva_password"] ?? "";
        $confirmarPassword = $_POST["confirmar_password"] ?? "";

        if ($nombre === "") {
            $mensaje = "El nombre es obligatorio.";
            $tipoMensaje = "danger";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $mensaje = "El email ingresado no es válido.";
            $tipoMensaje = "danger";
        } elseif (!in_array($rol, ["admin", "feriante"], true)) {
            $mensaje = "El rol seleccionado no es válido.";
            $tipoMensaje = "danger";
        } elseif (
            ($nuevaPassword !== "" || $confirmarPassword !== "") &&
            $nuevaPassword !== $confirmarPassword
        ) {
            $mensaje = "Las contraseñas no coinciden.";
            $tipoMensaje = "danger";
        } elseif (
            $nuevaPassword !== "" &&
            mb_strlen($nuevaPassword) < 8
        ) {
            $mensaje = "La contraseña debe tener al menos 8 caracteres.";
            $tipoMensaje = "danger";
        } else {
            try {
                /* Verificar que el email no esté utilizado por otro usuario */
                $sqlEmail = "
                    SELECT id
                    FROM users
                    WHERE email = :email
                      AND id <> :id
                    LIMIT 1
                ";

                $stmtEmail = $conn->prepare($sqlEmail);
                $stmtEmail->execute([
                    ":email" => $email,
                    ":id" => $usuario_id
                ]);

                if ($stmtEmail->fetch()) {
                    $mensaje = "El email ingresado ya pertenece a otro usuario.";
                    $tipoMensaje = "danger";
                } else {
                    $camposModificados = [];

                    if ($nombre !== $usuario["nombre"]) {
                        $camposModificados[] = "Nombre";
                    }

                    if ($email !== $usuario["email"]) {
                        $camposModificados[] = "Email";
                    }

                    if ($rol !== $usuario["rol"]) {
                        $camposModificados[] = "Rol";
                    }

                    if ($nuevaPassword !== "") {
                        $camposModificados[] = "Contraseña";
                    }

                    if (count($camposModificados) === 0) {
                        $mensaje = "No se realizaron cambios en el usuario.";
                        $tipoMensaje = "warning";
                    } else {
                        $camposActualizar = [
                            "nombre = :nombre",
                            "email = :email",
                            "rol = :rol"
                        ];

                        $parametros = [
                            ":nombre" => $nombre,
                            ":email" => $email,
                            ":rol" => $rol,
                            ":id" => $usuario_id
                        ];

                        if ($nuevaPassword !== "") {
                            $camposActualizar[] = "password = :password";
                            $parametros[":password"] = password_hash(
                                $nuevaPassword,
                                PASSWORD_DEFAULT
                            );
                        }

                        $sqlActualizar = "
                            UPDATE users
                            SET " . implode(", ", $camposActualizar) . "
                            WHERE id = :id
                        ";

                        $stmtActualizar = $conn->prepare($sqlActualizar);
                        $stmtActualizar->execute($parametros);

                        $usuario["nombre"] = $nombre;
                        $usuario["email"] = $email;
                        $usuario["rol"] = $rol;

                        if ((int) $_SESSION["user_id"] === $usuario_id) {
                            $_SESSION["user_nombre"] = $nombre;
                            $_SESSION["user_rol"] = $rol;
                        }

                        $cantidadCambios = count($camposModificados);

                        if ($cantidadCambios === 1) {
                            $detalleCambios = $camposModificados[0];
                            $mensaje = "Usuario actualizado correctamente. Se modificó: {$detalleCambios}.";
                        } else {
                            $ultimoCampo = array_pop($camposModificados);
                            $detalleCambios = implode(", ", $camposModificados)
                                . " y "
                                . $ultimoCampo;

                            $mensaje = "Usuario actualizado correctamente. Se modificaron: {$detalleCambios}.";
                        }

                        $tipoMensaje = "success";
                    }
                }
            } catch (PDOException $e) {
                error_log(
                    "Error al actualizar usuario ID {$usuario_id}: "
                    . $e->getMessage()
                );

                $mensaje = "No se pudo actualizar el usuario. Intentá nuevamente.";
                $tipoMensaje = "danger";
            }
        }
    }
}
?>

<?php include("../templates/header.php"); ?>

<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">

            <?php
            $breadcrumb = [
                "Inicio" => "/index.php",
                "Administración" => "/admin.php",
                "Editar usuario" => null
            ];

            require_once("../templates/breadcrumb.php");
            ?>

            <a href="/admin.php#usuarios" class="btn btn-outline-secondary mb-4">
                ← Volver al panel de administración
            </a>

            <div class="mb-4">
                <h1 class="h2 mb-1">Editar usuario</h1>

                <p class="text-muted mb-0">
                    Actualizá los datos de la cuenta o establecé una nueva contraseña.
                </p>
            </div>

            <?php if ($mensaje) : ?>
                <div
                    class="alert alert-<?= e($tipoMensaje) ?> alert-dismissible fade show"
                    role="alert"
                >
                    <?= e($mensaje) ?>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"
                    ></button>
                </div>
            <?php endif; ?>

            <div class="card shadow-sm border-0">
                <div class="card-body p-4">

                    <form method="POST" novalidate>
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($_SESSION["csrf_editar_usuario"]) ?>"
                        >

                        <h2 class="h5 mb-3">Datos del usuario</h2>

                        <div class="mb-3">
                            <label for="nombre" class="form-label">
                                Nombre
                            </label>

                            <input
                                type="text"
                                id="nombre"
                                name="nombre"
                                class="form-control"
                                value="<?= e($usuario["nombre"]) ?>"
                                maxlength="150"
                                required
                            >
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">
                                Email
                            </label>

                            <input
                                type="email"
                                id="email"
                                name="email"
                                class="form-control"
                                value="<?= e($usuario["email"]) ?>"
                                maxlength="190"
                                required
                            >
                        </div>

                        <div class="mb-4">
                            <label for="rol" class="form-label">
                                Rol
                            </label>

                            <select
                                id="rol"
                                name="rol"
                                class="form-select"
                                required
                            >
                                <option
                                    value="feriante"
                                    <?= $usuario["rol"] === "feriante" ? "selected" : "" ?>
                                >
                                    feriante
                                </option>

                                <option
                                    value="admin"
                                    <?= $usuario["rol"] === "admin" ? "selected" : "" ?>
                                >
                                    admin
                                </option>
                            </select>
                        </div>

                        <hr class="my-4">

                        <h2 class="h5 mb-1">
                            Cambiar contraseña
                        </h2>

                        <p class="text-muted small mb-3">
                            Este cambio es opcional. Dejá ambos campos vacíos para conservar la contraseña actual.
                        </p>

                        <div class="mb-3">
                            <label for="nueva_password" class="form-label">
                                Nueva contraseña
                            </label>

                            <div class="input-group">
                                <input
                                    type="password"
                                    id="nueva_password"
                                    name="nueva_password"
                                    class="form-control"
                                    minlength="8"
                                    autocomplete="new-password"
                                >

                                <button
                                    type="button"
                                    class="btn btn-outline-secondary"
                                    id="mostrarNuevaPassword"
                                >
                                    Mostrar
                                </button>
                            </div>

                            <div class="form-text">
                                Debe tener al menos 8 caracteres.
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="confirmar_password" class="form-label">
                                Confirmar nueva contraseña
                            </label>

                            <div class="input-group">
                                <input
                                    type="password"
                                    id="confirmar_password"
                                    name="confirmar_password"
                                    class="form-control"
                                    minlength="8"
                                    autocomplete="new-password"
                                >

                                <button
                                    type="button"
                                    class="btn btn-outline-secondary"
                                    id="mostrarConfirmarPassword"
                                >
                                    Mostrar
                                </button>
                            </div>
                        </div>

                        <div class="d-flex flex-column flex-sm-row gap-2">
                            <button type="submit" class="btn btn-primary">
                                Guardar cambios
                            </button>

                            <a
                                href="/admin.php#usuarios"
                                class="btn btn-outline-secondary"
                            >
                                Cancelar
                            </a>
                        </div>
                    </form>

                </div>
            </div>

        </div>
    </div>
</main>

<script>
document.addEventListener("DOMContentLoaded", function () {
    function configurarMostrarPassword(botonId, inputId) {
        const boton = document.getElementById(botonId);
        const input = document.getElementById(inputId);

        if (!boton || !input) {
            return;
        }

        boton.addEventListener("click", function () {
            const estaOculta = input.type === "password";

            input.type = estaOculta ? "text" : "password";
            boton.textContent = estaOculta ? "Ocultar" : "Mostrar";
        });
    }

    configurarMostrarPassword(
        "mostrarNuevaPassword",
        "nueva_password"
    );

    configurarMostrarPassword(
        "mostrarConfirmarPassword",
        "confirmar_password"
    );
});
</script>

<?php include("../templates/footer.php"); ?>