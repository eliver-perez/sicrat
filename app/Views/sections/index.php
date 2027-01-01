<?php
    $title = "Secciones";
    $section = "Secciones";

    require_once __DIR__.'/../layout/title.php';
?>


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
    <div id="batch-result" class="my-3"></div>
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
<script src="<?= escape_html(asset('js/sections/batch.js')); ?>"></script>

<script>
    var currentLink = <?= json_script(base_url('sections')); ?>;
</script>