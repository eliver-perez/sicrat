<?php
    $title = "Secciones";
    $section = "Secciones";

    require_once __DIR__.'/../layout/title.php';
?>


<link rel="stylesheet" href="<?= escape_html(asset('vendor/datatables/dataTables-2.3.7.min.css')); ?>">
<link rel="stylesheet" href="<?= escape_html(asset('css/section-batch.css')); ?>">
<div class="ux-actions mb-4">
    <button id="sections-batch" class="btn bg-primary text-white hidden" type="button">Alta masiva</button>
</div>
<section id="batch-panel" class="card p-5 mb-5" hidden aria-labelledby="batch-title">
    <h6 id="batch-title" class="card-title">Alta masiva</h6>
    <p id="batch-context" class="my-3"></p>
    <form id="batch-form">
        <div class="ux-form-grid">
            <label>Estado<select id="batch-state" class="form-input" required></select></label>
            <label>Método<select id="batch-method" class="form-input">
                <option value="catalog">Catálogo electoral</option>
                <option value="file">Importar Excel o CSV</option>
            </select></label>
        </div>
        <p id="batch-version" class="ux-help my-3"></p>
        <fieldset id="batch-catalog">
            <label><input id="batch-all" type="checkbox"> Todas las secciones del estado</label>
            <p class="ux-help">Se incluirá cada sección que coincida con al menos uno de los criterios.</p>
            <div class="ux-form-grid my-3" id="batch-criteria"></div>
        </fieldset>
        <fieldset id="batch-file" hidden disabled>
            <div class="ux-form-grid">
                <label>Archivo con encabezados<input class="form-input" id="batch-upload" type="file" accept=".csv,.xlsx" required></label>
                <label>Separador CSV<select class="form-input" id="batch-delimiter">
                    <option value=",">Coma</option><option value=";">Punto y coma</option><option value="&#9;">Tabulador</option>
                </select></label>
                <label>Hoja de Excel<input class="form-input" id="batch-sheet" type="number" min="1" max="200" value="1" required></label>
                <label>Fila de encabezados<input class="form-input" id="batch-header" type="number" min="1" max="100" value="1" required></label>
            </div>
            <button class="btn my-3" id="batch-read" type="button">Relacionar columnas</button>
            <div id="batch-columns" class="ux-form-grid"></div>
        </fieldset>
        <div class="ux-actions my-3">
            <button class="btn bg-primary text-white" type="submit" id="batch-preview" disabled>Vista previa</button>
            <button class="btn" type="button" id="batch-close">Cerrar</button>
        </div>
    </form>
    <p id="batch-status" role="status"></p>
    <div id="batch-result" class="my-3" hidden>
        <p id="batch-summary" class="my-3" aria-live="polite"></p>
        <div class="batch-toolbar my-3">
            <label>Buscar sección, municipio o distrito<input id="batch-search" class="form-input" type="search" maxlength="100"></label>
            <label>Estado del registro<select id="batch-category" class="form-input">
                <option value="all">Todas</option><option value="new">Nuevas</option>
                <option value="registered">Ya registradas</option><option value="duplicate">Duplicadas</option>
                <option value="review">En revisión</option><option value="discarded">Descartadas</option><option value="provisional">Provisionales</option>
            </select></label>
            <label>Registros por página<select id="batch-limit" class="form-input">
                <option value="10">10</option><option value="25">25</option><option value="50">50</option>
            </select></label>
        </div>
        <div class="overflow-x-auto">
            <table id="batch-table" class="min-w-full divide-y divide-default-200 dark:divide-white/14">
                <caption id="batch-page-info" class="text-start my-3"></caption>
                <thead><tr>
                    <th scope="col">Sección</th><th scope="col">Municipio</th><th scope="col">Distrito local</th>
                    <th scope="col">Distrito federal</th><th scope="col">Estado</th><th scope="col">Acciones</th>
                </tr></thead>
                <tbody class="divide-y divide-default-200 dark:divide-white/14"></tbody>
            </table>
        </div>
        <section id="batch-review" class="card p-5 my-3" hidden aria-labelledby="batch-review-title" tabindex="-1">
            <h6 id="batch-review-title" class="card-title"></h6>
            <div id="batch-review-data" class="my-3"></div>
            <form id="batch-resolution" hidden>
                <div class="ux-form-grid">
                    <label>Municipio operativo<input id="batch-candidate" type="search" class="form-input" autocomplete="off"></label>
                    <label>Distrito local<input id="batch-local" type="search" class="form-input" autocomplete="off"></label>
                    <label>Distrito federal<input id="batch-federal" type="search" class="form-input" autocomplete="off"></label>
                </div>
                <div id="batch-suggestions" class="ux-actions my-3"></div>
                <label class="block my-3"><input id="batch-group" type="checkbox"> Todas las secciones compatibles</label>
                <p id="batch-group-info" class="ux-help my-3"></p>
                <label>Justificación y referencia documental<textarea id="batch-justification" class="form-input" minlength="15" maxlength="1000" required></textarea></label>
                <button id="batch-proposal" type="button" class="btn my-3">Vista previa de resolución</button>
                <div id="batch-proposal-data" class="my-3" aria-live="polite"></div>
                <label class="block my-3"><input id="batch-acknowledged" type="checkbox" required> <span id="batch-acknowledgement">Confirmo los destinos y las secciones de la vista previa.</span></label>
                <button id="batch-apply" type="submit" class="btn bg-primary text-white" disabled>Guardar resolución</button>
            </form>
            <div class="my-3" id="batch-decisions">
                <label>Justificación de la decisión (opcional)<textarea id="batch-decision-reason" class="form-input" maxlength="1000"></textarea></label>
                <div class="ux-actions my-3">
                    <button id="batch-provisional" type="button" class="btn">Preparar registro provisional</button>
                    <button id="batch-discard" type="button" class="btn">Descartar de esta alta</button>
                    <button id="batch-revert" type="button" class="btn">Revertir decisión</button>
                </div>
                <p class="ux-help">El provisional se dará de alta como Pendiente de completar cuando confirmes el alta. No habilita responsabilidades territoriales.</p>
            </div>
            <button id="batch-review-close" class="btn my-3" type="button">Cerrar revisión</button>
        </section>
    </div>
    <p id="batch-excluded" class="ux-help my-3" hidden></p>
    <button id="batch-confirm" type="button" class="btn bg-primary text-white" hidden>Confirmar alta</button>
</section>

                <div class="grid lg:grid-cols-12 gap-5 mb-5">
                    <div class="lg:col-span-8">
                        <div class="card">
                            <div class="card-header">
                                <h6 class="card-title">Secciones</h6>
                            </div>

                            <div class="overflow-x-auto">
                                <div class="min-w-full inline-block align-middle">
                                    <div class="overflow-y-auto max-h-[480px]">
                                        <table id="table-sections" class="min-w-full divide-y divide-default-200 dark:divide-white/14">
                                            <thead>
                                                <tr>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Sección</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Estado</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Municipio</th><th scope="col">Acciones</th>
                                                </tr>
                                            </thead>

                                            <tbody class="divide-y divide-default-200 dark:divide-white/14">
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>


                    <div class="lg:col-span-4">
                        <div class="card">
                            <div class="card-body">
                                <h6 class="card-title mb-4">Detalles</h6><p id="sections-detail-message" class="ux-help"></p>

                                <form id="form-register-sections" no-validate action="javascript:RegisterSection()">
                                    <div class="grid lg:grid-cols-3 md:grid-cols-2 grid-cols-1 gap-x-5">
                                        <div class="ux-full mb-4">
                                            <label for="select-sections-state" class="inline-block mb-2 font-medium">Estado</label>
                                                <select class="form-input"
                                                    id="select-sections-state"
                                                    name="select-sections-state"
                                                    data-choices data-choices-search-false data-choices-removeItem
                                                    disabled>
                                                </select>
                                        </div>

                                        <div class="ux-full mb-4">
                                            <label for="select-sections-municipality" class="inline-block mb-2 font-medium">Municipio</label>
                                                <select class="form-input"
                                                    id="select-sections-municipality"
                                                    name="select-sections-municipality"
                                                    data-choices data-choices-search-false data-choices-removeItem
                                                    disabled>
                                                </select>
                                        </div>

                                        <div class="ux-full mb-4">
                                            <label for="field-sections-section" class="inline-block mb-2 font-medium">Sección</label>
                                            <input type="text" id="field-sections-section" class="form-input" placeholder="Sección" value="" readonly required>
                                        </div>

                                        <div id="sections-completion" class="ux-full" hidden>
                                            <p id="sections-origin" class="ux-help"></p>
                                            <div class="ux-form-grid">
                                                <label>Distrito local<select id="section-complete-local" class="form-input"></select></label>
                                                <label>Distrito federal<select id="section-complete-federal" class="form-input"></select></label>
                                            </div>
                                            <label>Justificación para completar<textarea id="section-complete-reason" class="form-input" minlength="15" maxlength="1000"></textarea></label>
                                        </div>
                                        <div class="lg:col-span-3 col-span-1">
                                            <div class="flex justify-end gap-2">
                                                <button id="btn-sections-cancel" type="button" class="btn btn-sm hidden ux-labeled-action"><i data-lucide="x" aria-hidden="true"></i>Cancelar</button>
                                                <button id="btn-sections-new" type="button" class="hidden btn bg-primary text-white btn-sm hover:bg-primary-hbr ux-labeled-action"><i data-lucide="plus" aria-hidden="true"></i>Nueva Sección</button>
                                                <button id="btn-sections-register" type="submit" class="btn bg-primary text-white btn-sm hover:bg-primary-hbr hidden ux-labeled-action"><i data-lucide="save" aria-hidden="true"></i><span>Registrar</span></button>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

<script src="<?= escape_html(asset('js/sections/index.js')); ?>"></script>
<script defer src="<?= escape_html(asset('vendor/datatables/dataTables-2.3.7.min.js')); ?>"></script>
<script src="<?= escape_html(asset('js/sections/batch.js')); ?>"></script>

<script>
    var currentLink = <?= json_script(base_url('sections')); ?>;
</script>
