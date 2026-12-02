<?php

if (!function_exists('pdf_path')) {
    function pdf_path($path)
    {
        return 'file://' . public_path($path);
    }
}

if (!function_exists('format_duration')) {
    function format_duration($startDate, $endDate)
    {
        if (!$startDate || !$endDate) {
            return '';
        }
        $start = \Carbon\Carbon::parse($startDate);
        $end = \Carbon\Carbon::parse($endDate);

        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $end->translatedFormat('d F Y');
        }

        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->translatedFormat('d') . ' - ' . $end->translatedFormat('d F Y');
        } elseif ($start->format('Y') === $end->format('Y')) {
            return $start->translatedFormat('d F') . ' - ' . $end->translatedFormat('d F Y');
        } else {
            return $start->translatedFormat('d F Y') . ' - ' . $end->translatedFormat('d F Y');
        }
    }
}
