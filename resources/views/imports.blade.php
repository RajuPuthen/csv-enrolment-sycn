<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Preview and synchronize Moodle enrolments from a CSV export.">
        <title>Enrolment Sync</title>
        @fonts
        @vite(['resources/css/app.css', 'resources/js/imports.tsx'])
    </head>
    <body class="bg-slate-50 font-sans text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
        <div id="app"></div>
    </body>
</html>
