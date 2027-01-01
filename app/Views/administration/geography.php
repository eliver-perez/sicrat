<section id="administration-geography" role="tabpanel" aria-labelledby="administration-tab-geography" class="card p-5 mb-5" hidden>
    <h6 class="card-title">Catálogos · Geografía</h6>
    <div id="geo-filters" class="ux-form-grid my-3">
        <label>Catálogo<select id="geo-kind" class="form-input">
            <option value="colonia">Colonias y códigos postales</option>
            <option value="localidad">Localidades</option>
            <option value="estado">Estados</option>
            <option value="municipio">Municipios</option>
            <?php if (\App\Core\Auth::isSuperAdmin()): ?>
            <option value="review">Revisión del catálogo postal</option>
            <?php endif; ?>
        </select></label>
        <label>Buscar<input type="search" class="form-input" placeholder="Nombre o código postal" id="geo-query"></label>
    </div>
    <div class="ux-actions" id="geo-actions"></div>
    <div id="geo-editor" class="my-3"></div>
    <p id="geo-notice" role="status" class="ux-help"></p>
    <div id="geo-list" class="overflow-x-auto"></div>
    <div id="geo-pages" class="ux-actions my-3"></div>
</section>
<script data-admin="<?= \App\Core\Auth::isSuperAdmin() ? '1' : '0' ?>" data-api="<?= escape_html(base_url('api/geography')) ?>" src="<?= escape_html(asset('js/geography.js')) ?>"></script>
<script src="<?= escape_html(asset('js/administration/geography.js')) ?>"></script>
