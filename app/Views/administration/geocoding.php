<section id="administration-geocoding" role="tabpanel" aria-labelledby="administration-tab-geocoding" class="card p-5 mb-5" hidden>
    <h6>Geocodificación</h6>
    <div id="geocoding-status" class="ux-help" role="status"></div>
    <form id="geocoding-mode" class="ux-form-grid my-3">
        <label>Modalidad<select name="mode" class="form-input">
            <option value="automatica">Automática</option><option value="geoapify">Sólo Geoapify</option><option value="locationiq">Sólo LocationIQ</option>
        </select></label>
        <label>Proveedor principal en modo automático<select name="primary" class="form-input">
            <option value="geoapify">Geoapify</option><option value="locationiq">LocationIQ</option>
        </select></label>
        <div class="ux-actions ux-full"><button class="btn bg-primary text-white" type="submit" id="geocoding-save">Guardar modalidad</button></div>
    </form>
    <div id="geocoding-providers" class="ux-module-grid"></div>
    <section class="ux-section">
        <h6>Ubicaciones autorizadas</h6>
        <label>Organización<select id="geocoding-organization" class="form-input"></select></label>
        <div id="geocoding-locations"></div>
        <div class="ux-actions">
            <button class="btn bg-primary text-white" type="button" id="geocoding-start" disabled>Solicitar búsqueda</button>
            <button class="btn" type="button" id="geocoding-refresh">Actualizar</button>
        </div>
    </section>
    <section class="ux-section">
        <h6>Trabajos de geocodificación</h6>
        <div id="geocoding-batches"></div>
    </section>
</section>
<dialog id="geocoding-review" class="card p-5 w-full max-w-2xl" aria-labelledby="geocoding-review-title">
    <h6 id="geocoding-review-title"></h6>
    <div id="geocoding-review-body" class="my-3"></div>
    <div class="ux-actions"><button class="btn" type="button" id="geocoding-close">Cerrar</button></div>
</dialog>
<?php require __DIR__.'/../persons/map-assets.php'; ?>
<script src="<?= escape_html(asset('js/administration/geocoding.js')); ?>"></script>
