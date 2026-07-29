<?php

// Mostrar errores durante el desarrollo.
// Cuando el sistema esté definitivamente en producción,
// estas dos líneas pueden desactivarse.
ini_set("display_errors", 1);
error_reporting(E_ALL);

// Conexión con PostgreSQL.
require_once("../config/database.php");

// Iniciar la sesión solamente si todavía no está iniciada.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| CONSULTAR LAS ÚLTIMAS 3 FERIAS
|--------------------------------------------------------------------------
|
| Se obtienen las tres ferias agregadas más recientemente.
| También se consulta el nombre del usuario organizador.
|
| Solamente se muestran las ferias cuyo estado de publicación
| fue aprobado por un administrador.
|
*/

$sql = "
    SELECT
        ferias.*,
        users.nombre AS organizador
    FROM ferias
    LEFT JOIN users
        ON ferias.organizador_id = users.id
    WHERE ferias.estado_publicacion = 'publicada'
    ORDER BY ferias.created_at DESC
    LIMIT 3
";

$stmt = $conn->prepare($sql);
$stmt->execute();

$ultimasFerias = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Cargar encabezado general del sitio.
include("../templates/header.php");
?>

<main>

    <!-- =========================================================
         SECCIÓN PRINCIPAL
    ========================================================== -->

    <section class="bg-light border-bottom">
        <div class="container py-5">

            <div class="row align-items-center">

                <div class="col-lg-8">

                    <span class="badge bg-primary mb-3">
                        TecnoFeria Argentina
                    </span>

                    <h1 class="display-5 fw-bold mb-3">
                        Bienvenido a TecnoFeria 🚀
                    </h1>

                    <p class="lead text-muted mb-0">
                        Plataforma para organizar, publicar y descubrir
                        ferias tecnológicas.
                    </p>

                </div>

            </div>

        </div>
    </section>


    <!-- =========================================================
         ÚLTIMAS FERIAS
    ========================================================== -->

    <section class="container py-5">

        <div class="text-center mb-5">

            <h2 class="fw-bold mb-2">
                Últimas ferias publicadas
            </h2>

            <p class="text-muted mb-0">
                Conocé las ferias tecnológicas incorporadas recientemente
                a la plataforma.
            </p>

        </div>


        <?php if (count($ultimasFerias) === 0) : ?>

            <!-- Mensaje cuando todavía no existen ferias -->

            <div class="alert alert-info text-center">
                Todavía no hay ferias publicadas en el sistema.
            </div>

        <?php else : ?>

            <div class="row justify-content-center">

                <?php foreach ($ultimasFerias as $feria) : ?>

                    <div class="col-lg-4 col-md-6 mb-4">

                        <div class="card h-100 shadow-sm border-0">

                            <!-- Imagen o flyer -->

                            <?php if (!empty($feria["flyer"])) : ?>

                                <img
                                    src="<?= htmlspecialchars($feria["flyer"]) ?>"
                                    class="card-img-top"
                                    alt="Flyer de <?= htmlspecialchars($feria["titulo"]) ?>"
                                    style="height: 220px; object-fit: cover;"
                                >

                            <?php else : ?>

                                <div
                                    class="bg-secondary text-white d-flex
                                           align-items-center justify-content-center"
                                    style="height: 220px;"
                                >
                                    Sin flyer
                                </div>

                            <?php endif; ?>


                            <!-- Información de la feria -->

                            <div class="card-body d-flex flex-column">

                                <h5 class="card-title fw-bold">
                                    <?= htmlspecialchars($feria["titulo"]) ?>
                                </h5>


                                <?php if (!empty($feria["categoria"])) : ?>

                                    <span class="badge bg-primary mb-3 align-self-start">
                                        <?= htmlspecialchars($feria["categoria"]) ?>
                                    </span>

                                <?php endif; ?>


                                <p class="card-text text-muted">

                                    <?php
                                    $descripcion = $feria["descripcion"] ?? "";

                                    if (mb_strlen($descripcion) > 150) {
                                        $descripcion = mb_substr($descripcion, 0, 150) . "...";
                                    }

                                    echo htmlspecialchars($descripcion);
                                    ?>

                                </p>


                                <div class="mt-auto">

                                    <p class="mb-2">

                                        <strong>Fecha:</strong>

                                        <?php
                                        if (!empty($feria["fecha"])) {
                                            echo date(
                                                "d/m/Y",
                                                strtotime($feria["fecha"])
                                            );
                                        } else {
                                            echo "Sin fecha";
                                        }
                                        ?>

                                    </p>


                                    <p class="mb-2">

                                        <strong>Ubicación:</strong>

                                        <?= htmlspecialchars(
                                            $feria["ubicacion"] ?? "Sin ubicación"
                                        ) ?>

                                    </p>


                                    <p class="text-muted small mb-3">

                                        Organiza:

                                        <?= htmlspecialchars(
                                            $feria["organizador"]
                                            ?? "Sin organizador"
                                        ) ?>

                                    </p>


                                    <a
                                        href="/feria.php?id=<?= (int) $feria["id"] ?>"
                                        class="btn btn-outline-primary w-100"
                                    >
                                        Ver detalle
                                    </a>

                                </div>

                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>


        <!-- Botón inferior hacia la galería -->

        <div class="text-center mt-3">

            <a
                href="/ferias.php"
                class="btn btn-primary btn-lg px-5"
            >
                Ver más ferias
            </a>

        </div>

    </section>

</main>

<?php include("../templates/footer.php"); ?>