<section id="administration-territory" role="tabpanel" aria-labelledby="administration-tab-territory" class="card p-5 mb-5 territory-admin" hidden>
    <h6>Cartografía territorial</h6>
    <p id="territory-admin-status" class="territory-muted" role="status"></p>
    <div class="territory-admin-wrap" tabindex="0" aria-label="Versiones territoriales">
        <table id="territory-admin-versions">
            <thead><tr><th scope="col">Entidad</th><th scope="col">Fuente y versión</th><th scope="col">Fecha de corte</th>
                <th scope="col">Estado</th><th scope="col">Capas y geometrías</th><th scope="col">Relaciones verificadas</th>
                <th scope="col">Tamaño</th><th scope="col">Importación</th><th scope="col">Validación</th></tr></thead>
            <tbody></tbody>
        </table>
    </div>
    <form id="territory-admin-form">
        <h6>Entidades habilitadas</h6>
        <div class="territory-actions">
            <label class="territory-field">Organización<select name="organization" required></select></label>
            <label class="territory-field">Elección<select name="process"><option value="">Toda la organización</option></select></label>
        </div>
        <label class="territory-field"><input type="checkbox" name="inherit"> Usar la configuración heredada</label>
        <fieldset name="states" class="territory-controls"><legend>Entidades y versiones preferidas</legend></fieldset>
        <button class="btn bg-primary text-white" type="submit">Guardar configuración territorial</button>
    </form>
</section>
<script src="<?= escape_html(asset('js/administration/territory.js')) ?>" defer></script>
