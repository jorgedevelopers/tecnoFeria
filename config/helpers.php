<?php

/**
 * Formatea una fecha al formato argentino DD/MM/AAAA
 */
function formatearFecha($fecha)
{
    if (empty($fecha)) {
        return "Sin fecha";
    }

    return date("d/m/Y", strtotime($fecha));
}

/**
 * Escapa texto para HTML
 */
function e($texto)
{
    return htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
}

/**
 * Devuelve "Hace 5 minutos", "Hace 2 días", etc.
 */
function tiempoTranscurrido($fecha)
{
    $timestamp = strtotime($fecha);
    $diferencia = time() - $timestamp;

    if ($diferencia < 60) {
        return "Hace unos segundos";
    }

    if ($diferencia < 3600) {
        $minutos = floor($diferencia / 60);
        return $minutos == 1 ? "Hace 1 minuto" : "Hace $minutos minutos";
    }

    if ($diferencia < 86400) {
        $horas = floor($diferencia / 3600);
        return $horas == 1 ? "Hace 1 hora" : "Hace $horas horas";
    }

    $dias = floor($diferencia / 86400);

    return $dias == 1 ? "Hace 1 día" : "Hace $dias días";
}