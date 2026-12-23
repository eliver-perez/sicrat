<link rel="stylesheet" href="<?= escape_html(asset('css/territory.css')) ?>">
<?php
$can = static fn(array $permissions): bool => \App\Auth\Authorization::canAny($permissions);
?>
<?php if ($can(['estructura.territorio_ver','estructura.territorio_asignar','estructura.territorio_modificar'])): ?>
<dialog id="structure-territorial-editor" class="card p-5 w-full max-w-2xl" aria-labelledby="territorial-editor-title">
    <div class="ux-modal-header"><h6 id="territorial-editor-title">Responsabilidades directas</h6><button type="button" class="btn" data-close>Cerrar</button></div>
    <form id="territorial-editor-form" class="grid gap-3">
        <div id="territorial-editor-content"></div>
        <div class="ux-actions">
            <button id="territorial-editor-save" type="submit" class="btn bg-primary text-white">Guardar responsabilidades</button>
            <?php if ($can(['estructura.territorio_modificar'])): ?>
            <button id="territorial-reassign-open" type="button" class="btn">Reasignar territorios</button>
            <?php endif; ?>
        </div>
    </form>
    <?php if ($can(['estructura.territorio_ver'])): ?>
    <details id="territorial-editor-reach" class="ux-section">
        <summary>Consultar alcance territorial</summary>
        <div id="territorial-editor-reach-results" aria-live="polite"></div>
        <button id="territorial-editor-reach-more" type="button" class="btn" hidden>Más territorios</button>
    </details>
    <?php endif; ?>
    <?php if ($can(['estructura.territorio_modificar'])): ?>
    <form id="territorial-reassign" class="grid gap-3 ux-section" hidden>
        <fieldset id="territorial-reassign-items"><legend>Territorios a reasignar</legend></fieldset>
        <div class="ux-search-row"><label>Nuevo responsable<input name="search" type="search" maxlength="160" class="form-input" placeholder="Clave o nombre"></label>
            <button id="territorial-reassign-find" type="button" class="btn">Buscar</button></div>
        <label>Integrante<select name="target" class="form-input" required><option value="">Seleccionar</option></select></label>
        <label>Motivo<input name="reason" class="form-input" maxlength="500"></label>
        <button class="btn bg-primary text-white" type="submit">Confirmar reasignación</button>
    </form>
    <?php endif; ?>
</dialog>
<?php endif; ?>

<?php if ($can(['estructura.territorio_historial'])): ?>
<dialog id="structure-territorial-history" class="card p-5 w-full max-w-2xl" aria-labelledby="territorial-history-title">
    <div class="ux-modal-header"><h6 id="territorial-history-title">Historial territorial</h6><button type="button" class="btn" data-close>Cerrar</button></div>
    <div id="territorial-history-rows" class="grid gap-3" aria-live="polite"></div>
    <button id="territorial-history-more" class="btn mt-3" type="button" hidden>Ver más</button>
</dialog>
<?php endif; ?>

<?php if ($can(['estructura.territorio_mapa']) && $can(['estructura.territorio_ver'])): ?>
<dialog id="structure-territorial-map" class="card p-5" aria-labelledby="territorial-map-title">
    <div class="ux-modal-header"><h6 id="territorial-map-title">Mapa territorial</h6><button type="button" class="btn" data-close>Cerrar</button></div>
    <?php if ($territoryAvailable ?? false): ?>
        <a class="btn ux-secondary-action" data-structure-territory-link href="<?= escape_html(base_url('territory/')) ?>">Explorar en Territorio</a>
    <?php endif; ?>
    <div id="territorial-map-content"></div>
    <?php if ($can(['niveles.administrar'])): ?>
    <details class="ux-section">
        <summary>Registrar una zona personalizada</summary>
        <form id="territorial-zone-form" class="ux-form-grid mt-3">
            <label>Nombre<input name="name" class="form-input" maxlength="160" required></label>
            <label>Clave<input name="code" class="form-input" maxlength="20" pattern="[A-Za-z0-9_\-]+" required></label>
            <label class="ux-full">Geometría GeoJSON<textarea name="geometry" class="form-input" rows="4" maxlength="1000000" required placeholder="Polygon o MultiPolygon en WGS84"></textarea></label>
            <button class="btn bg-primary text-white" type="submit">Registrar zona</button>
        </form>
    </details>
    <?php endif; ?>
</dialog>
<?php endif; ?>
