<?php
$title='Estadísticas e indicadores';
require __DIR__.'/../layout/title.php';
?>
<link rel="stylesheet" href="<?= escape_html(asset('css/statistics.css')) ?>">
<link rel="stylesheet" href="<?= escape_html(base_url('template/assets/maps-leaflet-CIGW-MKW.css')) ?>">
<div id="statistics" data-base="<?= escape_html(base_url('')) ?>"
    data-charts="<?= escape_html(base_url('template/assets/apexcharts.esm-DPbJ6jlt.js')) ?>">
    <header class="stats-header">
        <div>
            <p class="stats-eyebrow">VISIÓN ESTRATÉGICA</p>
            <h2>Indicadores de resultados</h2>
            <p>Consulta, analiza y compara la evolución de tu operación.</p>
            <p id="stats-context" class="stats-muted"></p>
        </div>
        <button id="stats-export" class="btn bg-primary text-white" type="button" hidden>Exportar</button>
    </header>
    <nav id="stats-tabs" aria-label="Secciones estadísticas" class="stats-tabs"></nav>
    <form id="stats-filters" class="stats-filters stats-panel">
        <label>Periodo
            <select name="period">
                <option value="month">Este mes</option>
                <option value="quarter">Este trimestre</option>
                <option value="year">Este año</option>
                <option value="all">Todo el periodo</option>
                <option value="custom">Personalizado</option>
            </select>
        </label>
        <span id="stats-dates" class="stats-dates" hidden>
            <label>Desde <input name="from" type="date"></label>
            <label>Hasta <input name="to" type="date"></label>
        </span>
        <label class="stats-check"><input type="checkbox" name="compare" value="1"> Comparar con el periodo anterior</label>
        <span id="stats-options" class="stats-options"></span>
        <button class="btn bg-primary text-white" type="submit">Actualizar</button>
    </form>
    <p id="stats-status" class="stats-muted" role="status" aria-live="polite"></p>
    <section id="stats-results" aria-label="Resultados estadísticos"></section>
    <dialog id="stats-export-dialog" class="stats-panel" aria-labelledby="stats-export-title">
        <form id="stats-export-form">
            <h3 id="stats-export-title">Exportar estadísticas</h3>
            <label>Contenido <select name="report">
                <option value="section">Sección actual</option>
                <option value="indicators">Indicadores seleccionados</option>
                <option value="all">Todas las secciones autorizadas</option>
            </select></label>
            <fieldset id="stats-export-metrics" hidden><legend>Indicadores</legend></fieldset>
            <label>Formato <select name="format"><option>PDF</option><option>XLSX</option><option>CSV</option></select></label>
            <p id="stats-export-status" role="status"></p>
            <div class="stats-actions">
                <button id="stats-export-close" type="button" class="btn">Cerrar</button>
                <button type="submit" class="btn bg-primary text-white">Solicitar exportación</button>
            </div>
        </form>
    </dialog>
</div>
<script src="<?= escape_html(asset('js/persons/map.js')) ?>" data-library="<?= escape_html(base_url('template/assets/maps-leaflet-kSd10Sau.js')) ?>"></script>
<?php require_once __DIR__.'/../territory/assets.php'; ?>
<script src="<?= escape_html(asset('js/statistics/index.js')) ?>" defer></script>
<script>var currentLink=<?= json_script(base_url('statistics')) ?>;</script>
