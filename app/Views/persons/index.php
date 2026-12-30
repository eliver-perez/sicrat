<?php
    $title = "Personas";
    $section = "Personas";
    $personCapabilities = ['create'=>\App\Auth\Authorization::canAny(['personas.crear']), 'edit'=>\App\Auth\Authorization::canAny(['personas.editar']), 'participate'=>\App\Auth\Authorization::canAny(['personas.participar']), 'import'=>\App\Auth\Authorization::canAny(['personas.importar']) && (\App\Core\Auth::isSuperAdmin() || in_array('organizacion',$_SESSION['SICRAT_PERMISSION_SCOPES']['personas.importar'] ?? [],true))];

    $personCapabilities['automatic']=$personCapabilities['import'] && $personCapabilities['create'] && (\App\Core\Auth::isSuperAdmin() || in_array('organizacion',$_SESSION['SICRAT_PERMISSION_SCOPES']['personas.ver'] ?? [],true));
    $personCapabilities['merge']=true;
    foreach (['personas.ver','personas.editar','personas.fusionar'] as $permission) {
        if (!\App\Core\Auth::isSuperAdmin() && !in_array('organizacion',$_SESSION['SICRAT_PERMISSION_SCOPES'][$permission] ?? [],true)) {
            $personCapabilities['merge']=false;
        }
    }
    require_once __DIR__.'/../layout/title.php';
?>


                <div class="grid lg:grid-cols-12 gap-5 mb-5">

                    <div class="<?= $personCapabilities['create'] ? 'min-w-0 lg:col-span-8' : 'min-w-0 lg:col-span-12'; ?>">
                        <div class="card">
                            <div class="card-header person-list-header">
                                <h6 class="card-title">Personas</h6>
                                <button id="persons-return-territory" class="btn" type="button" hidden>Volver al mapa</button>

                                <div class="flex gap-3 items-center person-filters">
                                    <div class="relative">
                                        <select class="form-input form-input-sm"
                                            id="select-filter-section" aria-label="Filtrar por sección"
                                            name="select-filter-section"
                                            data-choices data-choices-search-false data-choices-removeItem>
                                        </select>
                                    </div>

                                    <div class="relative">
                                        <input id="field-filter-search" aria-label="Buscar personas por código o nombre" type="text" class="form-input form-input-sm ps-9" placeholder="Buscar por código o nombre">
                                        <div class="absolute inset-y-0 start-0 flex items-center ps-3">
                                            <i data-lucide="search" class="size-3.5 text-default-500"></i>
                                        </div>
                                    </div>

                                    <button id="btn-filter-search" class="btn btn-sm bg-transparent text-primary border border-dashed border-primary hover:bg-primary/20 ">
                                        <i data-lucide="search" class="size-4 me-1"></i>Buscar
                                    </button>
                                </div>
                                <div class="person-view-switch">
                                    <button class="btn" type="button" id="persons-view-toggle" aria-haspopup="menu" aria-expanded="false" aria-controls="persons-view-menu"></button>
                                    <div id="persons-view-menu" class="person-view-menu" role="menu" aria-label="Vista de personas" hidden>
                                        <button class="btn" type="button" id="persons-list-toggle" role="menuitemradio" aria-checked="true"><i data-lucide="list" class="size-4" aria-hidden="true"></i>Lista<i data-lucide="check" class="size-4 person-view-check" aria-hidden="true"></i></button>
                                        <button class="btn" type="button" id="persons-map-toggle" role="menuitemradio" aria-checked="false"><i data-lucide="map" class="size-4" aria-hidden="true"></i>Mapa<i data-lucide="check" class="size-4 person-view-check" aria-hidden="true"></i></button>
                                    </div>
                                </div>
                            </div>

                            <div id="persons-list-panel"><div class="overflow-x-auto">
                                <div class="min-w-full inline-block align-middle">
                                    <div class="overflow-y-auto min-h-[480px] max-h-[480px]">
                                        <table id="table-persons" class="min-w-full divide-y divide-default-200 dark:divide-white/14">
                                            <thead>
                                                <tr>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Sección</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Clave</th><th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Nombre</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Fecha de Nacimiento</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Dirección</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Género</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Teléfono</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Teléfono Móvil</th>
                                                    <th scope="col" class="px-3.5 py-3 text-start text-sm font-medium">Correo</th>
                                                </tr>
                                            </thead>

                                            <tbody class="divide-y divide-default-200 dark:divide-white/14">
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            </div>
                            <div id="persons-map-panel" class="p-3" hidden>
                                <div id="persons-overview-map" aria-label="Personas con ubicación en la elección"></div>
                                <p id="persons-map-status" class="ux-help" role="status"></p>
                            </div>
                        </div>
                    </div>

                    
                    <?php if ($personCapabilities['create']): ?>
                    <div class="min-w-0 lg:col-span-4">
                        <div class="card">
                            <div class="card-body">
                                <h6 class="card-title mb-4">Alta rápida</h6>

                                <form id="form-register-persons" no-validate action="javascript:RegisterPerson()">
                                    <div class="grid gap-x-5">
                                        <div class="col-span-2 mb-4">
                                            <label for="select-persons-organization" class="inline-block mb-2 font-medium">Organización</label>
                                                <select class="form-input"
                                                    id="select-persons-organization"
                                                    name="select-persons-organization"
                                                    data-choices data-choices-search-false data-choices-removeItem
                                                    disabled>
                                                </select>
                                        </div>

                                        <div class="col-span-1 mb-4">
                                            <label for="select-persons-section" class="inline-block mb-2 font-medium">Sección</label>
                                                <select class="form-input"
                                                    id="select-persons-section"
                                                    name="select-persons-section"
                                                    data-choices data-choices-search-false data-choices-removeItem
                                                    disabled>
                                                </select>
                                        </div>

                                        <div class="col-span-3 mb-4">
                                            <label for="select-persons-gender" class="inline-block mb-2 font-medium">Género</label>
                                                <select class="form-input"
                                                    id="select-persons-gender"
                                                    name="select-persons-gender"
                                                    data-choices data-choices-search-false data-choices-removeItem
                                                    disabled>
                                                </select>
                                        </div>

                                        <div class="col-span-3 mb-4">
                                            <label for="field-persons-name" class="inline-block mb-2 font-medium">Nombre</label>
                                            <input type="text" id="field-persons-name" class="form-input" placeholder="Nombre" value="" readonly required>
                                        </div>

                                        <div class="col-span-3 mb-4">
                                            <label for="field-persons-last-name" class="inline-block mb-2 font-medium">Apellido Paterno</label>
                                            <input type="text" id="field-persons-last-name" class="form-input" placeholder="Apellido Paterno" value="" readonly>
                                        </div>

                                        <div class="col-span-3 mb-4">
                                            <label for="field-persons-last-name-2" class="inline-block mb-2 font-medium">Apellido Materno</label>
                                            <input type="text" id="field-persons-last-name-2" class="form-input" placeholder="Apellido Materno" value="" readonly>
                                        </div>

                                        <details class="mb-4 ux-full">
                                            <summary>Más datos (opcionales)</summary>
                                            <div class="ux-form-grid">
                                            <?php foreach (['phone' => 'Teléfono', 'email' => 'Correo', 'curp' => 'CURP', 'elector_key' => 'Clave de elector'] as $field => $label): ?>
                                            <label class="block mt-3"><?= escape_html($label) ?><input id="person-quick-<?= escape_html($field) ?>" class="form-input person-quick-optional" type="text" readonly></label>
                                            <?php endforeach; ?>
                                            </div>
                                        </details>

                                        <div id="person-quick-photo" class="ux-full" hidden></div>
                                        <details id="person-quick-address" class="ux-full" hidden>
                                            <summary>Domicilio (opcional)</summary>
                                            <div class="ux-form-grid my-3">
                                                <label>Calle<input class="form-input" name="street" maxlength="150"></label>
                                                <label>Número exterior<input class="form-input" name="exterior_number" maxlength="20"></label>
                                                <label>Número interior<input class="form-input" name="interior_number" maxlength="20"></label>
                                                <label>Código postal<input class="form-input" name="postal_code" inputmode="numeric" maxlength="5"></label>
                                                <div id="person-quick-territory" class="ux-full"></div>
                                                <label>Referencias<input class="form-input" name="references" maxlength="255"></label>
                                            </div>
                                        </details>
                                        <div id="person-quick-location" class="ux-full" hidden>
                                            <input type="hidden" name="latitude"><input type="hidden" name="longitude"><input type="hidden" name="coordinate_source">
                                        </div>
                                        <div class="lg:col-span-3 col-span-1">
                                            <div class="flex justify-end gap-2">
                                                <button id="btn-persons-cancel" type="button" class="btn btn-sm hidden">Cancelar</button>
                                                <button id="btn-persons-new" type="button" class="btn bg-primary text-white btn-sm hover:bg-primary-hbr">Nueva Persona</button>
                                                <button id="btn-persons-register" type="submit" class="btn bg-primary text-white btn-sm hover:bg-primary-hbr hidden">Registrar</button>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>


                    <?php endif; ?>
                </div>

<link rel="stylesheet" href="<?= escape_html(asset('css/person-merge.css')); ?>">
<?php require __DIR__ . '/phase2.php'; ?>
<script src="<?= escape_html(asset('js/persons/index.js')); ?>"></script>
<script src="<?= escape_html(asset('js/phase3.js')); ?>"></script>
<link rel="stylesheet" href="<?= escape_html(asset('css/structure-assignment.css')); ?>">
<link rel="stylesheet" href="<?= escape_html(asset('css/territory.css')) ?>">
<script src="<?= escape_html(asset('js/structure/territorial-assignment.js')); ?>"></script>
<script src="<?= escape_html(asset('js/structure/assignment.js')); ?>"></script>
<?php require __DIR__ . '/detail.php'; ?>
<?php require_once __DIR__.'/../persons/map-assets.php'; ?>
<script src="<?= escape_html(asset('js/persons/points-map.js')); ?>"></script>
<script src="<?= escape_html(asset('js/persons/overview-map.js')); ?>"></script>
<script src="<?= escape_html(asset('js/persons/mapping.js')); ?>"></script>
<script src="<?= escape_html(asset('js/persons/import.js')); ?>"></script>
<script src="<?= escape_html(asset('js/persons/merge.js')); ?>"></script>

<script>
    var currentLink = <?= json_script(base_url('persons')); ?>;
</script>
