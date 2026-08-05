<?php
require_once("../config/app.php");
require_once("../config/database.php");

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$mensaje = null;
$tipoMensaje = "danger";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {
        $mensaje = "Completá el email y la contraseña.";
        $tipoMensaje = "warning";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $mensaje = "El email ingresado no es válido.";
        $tipoMensaje = "warning";
    } else {
        try {
            $sql = "
                SELECT *
                FROM users
                WHERE LOWER(email) = LOWER(:email)
                LIMIT 1
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ":email" => $email
            ]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user["password"])) {
                $estadoVerificacion = $user["estado_verificacion"] ?? "verificado";

                if ($estadoVerificacion === "rechazado") {
                    $motivo = trim($user["motivo_rechazo"] ?? "");

                    $mensaje = "Tu solicitud de registro fue rechazada.";

                    if ($motivo !== "") {
                        $mensaje .= " Motivo: " . $motivo;
                    }

                    $tipoMensaje = "danger";
                } elseif ($estadoVerificacion === "pendiente") {
                    $mensaje = "Tu cuenta todavía está pendiente de verificación por un administrador.";
                    $tipoMensaje = "warning";
                } else {
                    session_regenerate_id(true);

                    $_SESSION["user_id"] = $user["id"];
                    $_SESSION["user_nombre"] = $user["nombre"];
                    $_SESSION["user_rol"] = $user["rol"];
                    $_SESSION["tipo_participacion"] =
                        $user["tipo_participacion"] ?? "participante";

                    header("Location: /index.php");
                    exit;
                }
            } else {
                $mensaje = "Email o contraseña incorrectos.";
                $tipoMensaje = "danger";
            }
        } catch (PDOException $e) {
            error_log("Error al iniciar sesión: " . $e->getMessage());

            $mensaje = "No se pudo iniciar sesión por un inconveniente del sistema.";
            $tipoMensaje = "danger";
        }
    }
}
?>

<?php include("../templates/header.php"); ?>

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-6">

            <div class="card shadow-sm">
                <div class="card-body">

                    <h2 class="mb-4">
                        Iniciar sesión
                    </h2>

                    <?php if ($mensaje) : ?>
                        <div
                            class="alert alert-<?= htmlspecialchars(
                                $tipoMensaje,
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>"
                            role="alert"
                        >
                            <div class="fw-semibold mb-1">
                                <?php if ($tipoMensaje === "warning") : ?>
                                    Cuenta pendiente
                                <?php elseif ($tipoMensaje === "danger") : ?>
                                    No se pudo iniciar sesión
                                <?php else : ?>
                                    Información
                                <?php endif; ?>
                            </div>

                            <div>
                                <?= htmlspecialchars(
                                    $mensaje,
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </div>

                            <?php if (
                                $tipoMensaje === "danger" &&
                                str_contains($mensaje, "rechazada")
                            ) : ?>
                                <div class="mt-3">
                                    <a
                                        href="/contacto.php"
                                        class="btn btn-sm btn-outline-danger"
                                    >
                                        Contactar a la administración
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (isset($_SESSION["password_reset_success"])) : ?>
                        <div class="alert alert-success">
                            <?= htmlspecialchars(
                                $_SESSION["password_reset_success"],
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </div>

                        <?php unset($_SESSION["password_reset_success"]); ?>
                    <?php endif; ?>

                    <?php if (isset($_SESSION["registro_success"])) : ?>
                        <div class="alert alert-success">
                            <?= htmlspecialchars(
                                $_SESSION["registro_success"],
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </div>

                        <?php unset($_SESSION["registro_success"]); ?>
                    <?php endif; ?>

                    <form method="POST">
                        <div class="mb-3">
                            <label class="form-label" for="email">
                                Email
                            </label>

                            <input
                                type="email"
                                id="email"
                                name="email"
                                class="form-control"
                                value="<?= htmlspecialchars(
                                    $_POST["email"] ?? "",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>"
                                required
                            >
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="password">
                                Contraseña
                            </label>

                            <input
                                type="password"
                                id="password"
                                name="password"
                                class="form-control"
                                required
                            >
                        </div>

                        <button
                            type="submit"
                            class="btn btn-primary w-100"
                        >
                            Ingresar
                        </button>

                        <div class="text-center mt-3">
                            <a
                                href="/recuperar_password.php"
                                class="text-decoration-none"
                            >
                                ¿Olvidaste tu contraseña?
                            </a>
                        </div>
                    </form>

                </div>
            </div>

        </div>
    </div>
</div>

<?php include("../templates/footer.php"); ?>