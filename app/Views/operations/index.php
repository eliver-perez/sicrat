<?php
	$icons=['interacciones'=>'phone','peticiones'=>'clipboard-list','incidencias'=>'circle-alert','transporte'=>'bus',
		'conversaciones'=>'messages-square','tareas'=>'list-checks','metas'=>'target','eventos'=>'calendar-days','encuestas'=>'list-checks'];
	$isEvents=$operationEntity==='eventos';
    $isRecord=\App\Services\Operations\RecordQuery::supports($operationEntity);
    $isCase=$isRecord && $operationEntity!=='interacciones';
    $isWork=in_array($operationEntity,['encuestas','tareas','metas'],true);
	$title=escape_html($isEvents ? 'Eventos y brigadas' : $operationDefinition['title']); $titleIcon=$icons[$operationEntity] ?? null;
	$section='Operación'; require __DIR__.'/../layout/title.php';
	$isTransport=$operationEntity==='transporte';
	$personDetail=($isTransport || $isEvents || $isWork || $isRecord) && \App\Core\Auth::processId() && \App\Auth\Authorization::canAny(['personas.ver']);
	$related=$operationDefinition['module']==='tareas_metas' ? ['tareas','metas'] : ($operationDefinition['module']==='peticiones_incidencias' ? ['peticiones','incidencias'] : []);
?>
<link rel="stylesheet" href="<?= escape_html(asset('css/operations.css')); ?>">
<div id="operations-root" data-entity="<?= escape_html($operationEntity); ?>">
	<?php if ($related) { ?><nav class="ux-tabs" aria-label="Módulos relacionados">
	<?php foreach ($related as $entity) { if (!$session->verifyUserRights([$entity.'.ver'])) continue; ?>
		<a class="inline-flex items-center gap-2" href="<?= escape_html(base_url('/operations/?module='.$entity)); ?>" <?= $entity===$operationEntity ? 'aria-current="page"' : ''; ?>><i data-lucide="<?= escape_html($icons[$entity]); ?>" class="size-4" aria-hidden="true"></i><?= escape_html(\App\Services\Operations\Catalog::entity($entity)['title']); ?></a>
	<?php } ?></nav><?php } ?>
	<p id="operations-message" class="mb-4 text-primary" role="status" aria-live="polite"></p>
	<?php if (!\App\Core\Auth::processId()) { ?><div class="card p-5"><p>Selecciona una elección de trabajo en el encabezado para consultar este módulo.</p></div><?php } else { ?>
	<div class="card operation-card p-5">
		<header class="operation-card-header">
			<p id="operation-help" class="text-sm text-default-600"<?= $isEvents || $isWork || $isRecord ? ' hidden' : ''; ?>></p>
			<div class="ux-actions">
				<button id="operation-new" type="button" class="btn bg-primary text-white" hidden>Nuevo registro</button>
				<button id="operation-settings" type="button" class="btn" hidden><i data-lucide="settings" class="size-4" aria-hidden="true"></i>Configuración</button>
                <?php if ($isEvents) { ?>
                    <button id="events-map-all" type="button" class="btn"><i data-lucide="map" class="size-4" aria-hidden="true"></i>Mapa de eventos y brigadas</button>
                <?php } ?>
                <?php if ($isWork) { ?>
                    <button id="work-map-all" type="button" class="btn" hidden><i data-lucide="map" class="size-4" aria-hidden="true"></i>Mapa de <?= escape_html(strtolower($operationDefinition['title'])); ?></button>
                <?php } ?>
				<button id="operation-export" type="button" class="btn" hidden><i data-lucide="download" class="size-4" aria-hidden="true"></i>Exportar</button>
			</div>
		</header>
        <?php if ($isRecord) { ?>
        <div id="records-workspace" class="records-workspace work-workspace" data-timezone="<?= escape_html(\App\Services\Operations\OperationalTime::zone()->getName()); ?>">
            <div id="records-views" class="ux-tabs records-views" aria-label="Vista de registros"></div>
            <details id="records-indicator-panel"><div id="records-indicators" class="events-indicators" aria-live="polite"></div></details>
            <?php if ($isCase) { ?>
            <div id="records-layout" class="events-workspace records-layout">
                <section class="events-master" id="records-master" aria-label="Registros disponibles">
                    <button id="records-toggle-list" type="button" class="btn events-mobile-select" aria-expanded="false" aria-controls="records-choices"></button>
            <?php } ?>
            <div id="records-choices">
        <?php } ?>
        <?php if ($isEvents) { ?>
        <div class="events-workspace" id="events-workspace" data-timezone="<?= escape_html(date_default_timezone_get()); ?>">
        <section class="events-master" aria-label="Eventos y brigadas disponibles">
            <button id="events-toggle-list" class="btn events-mobile-select" type="button" aria-expanded="false" aria-controls="events-choices"><i data-lucide="calendar-days" class="size-4" aria-hidden="true"></i><span>Seleccionar evento</span></button>
            <div id="events-choices">
        <?php } ?>
        <?php if ($isWork) { ?>
            <div class="events-workspace work-workspace" id="work-workspace" data-timezone="<?= escape_html(date_default_timezone_get()); ?>"
                data-charts="<?= escape_html(base_url('template/assets/apexcharts.esm-DPbJ6jlt.js')); ?>">
                <section class="events-master" aria-label="Registros disponibles">
                    <button id="work-toggle-list" class="btn events-mobile-select" type="button" aria-expanded="false" aria-controls="work-choices"></button>
                    <div id="work-choices">
        <?php } ?>
		<div class="operation-toolbar">
			<form id="operation-filter" class="operation-filters">
				<label><?= $isEvents ? 'Nombre del evento' : ($isRecord ? ($isCase ? 'Folio, asunto o descripción' : 'Resultado o notas') : ($isWork ? ($operationEntity==='encuestas' ? 'Nombre de encuesta' : 'Título') : 'Nombre o referencia')); ?><input name="search" class="form-input" maxlength="150" autocomplete="off"></label>
				<label id="operation-state-filter"><?= $isTransport ? 'Necesidad' : 'Estado'; ?><select name="state" class="form-input"><option value=""><?= $isTransport ? 'Todas' : 'Todos'; ?></option></select></label>
                <?php if ($isRecord) { ?>
                    <label>Desde<input name="from" type="date" class="form-input"></label>
                    <label>Hasta<input name="to" type="date" class="form-input"></label>
                    <div id="records-filter-options" class="ux-full"></div>
                <?php } ?>
                <?php if ($isWork) { ?>
                    <?php if ($operationEntity!=='encuestas') { ?><label>Modalidad<select name="mode" class="form-input"><option value="">Todas</option></select></label><?php } ?>
                    <label>Desde<input name="from" type="date" class="form-input"></label>
                    <label>Hasta<input name="to" type="date" class="form-input"></label>
                <?php } ?>
                <?php if ($isEvents) { ?>
                    <label>Tipo<select name="type" class="form-input"><option value="">Todos</option></select></label>
                    <label>Desde<input name="from" type="date" class="form-input"></label>
                    <label>Hasta<input name="to" type="date" class="form-input"></label>
                <?php } ?>
				<?php if ($isTransport) { ?>
					<label>Sección<input name="section_number" class="form-input" inputmode="numeric" maxlength="4" pattern="[0-9]{1,4}" autocomplete="off"></label>
					<label>Coordinación<select name="coordination" class="form-input"><option value="">Todas</option><option value="pendiente">Pendiente</option><option value="coordinada">Coordinada</option></select></label>
					<div id="transport-coordinator-filter" class="transport-picker"></div>
				<?php } ?>
				<div class="operation-filter-actions">
					<button class="btn"><i data-lucide="search" class="size-4" aria-hidden="true"></i>Buscar</button>
					<button id="operation-refresh" type="button" class="btn"><i data-lucide="refresh-cw" class="size-4" aria-hidden="true"></i>Actualizar</button>
				</div>
			</form>
			<?php if ($isTransport) { ?>
			<div class="person-view-switch">
				<button class="btn" type="button" id="transport-view-toggle" aria-haspopup="menu" aria-expanded="false" aria-controls="transport-view-menu"></button>
				<div id="transport-view-menu" class="person-view-menu" role="menu" aria-label="Vista de transporte" hidden>
					<button class="btn" type="button" role="menuitemradio" aria-checked="true"><i data-lucide="list" class="size-4" aria-hidden="true"></i>Lista<i data-lucide="check" class="size-4 person-view-check" aria-hidden="true"></i></button>
					<button class="btn" type="button" role="menuitemradio" aria-checked="false"><i data-lucide="map" class="size-4" aria-hidden="true"></i>Mapa<i data-lucide="check" class="size-4 person-view-check" aria-hidden="true"></i></button>
				</div>
			</div>
			<?php } ?>
		</div>
		<?php if ($isTransport) { ?><div id="operation-summary" class="transport-summary" aria-live="polite" hidden></div><?php } ?>
		<div id="operation-list"></div>
        <?php if ($isRecord) { ?>
            </div>
            <section id="records-map" aria-label="Mapa de ubicaciones físicas" hidden></section>
            <?php if ($isCase) { ?>
                </section>
                <section id="records-detail" class="events-detail" aria-label="Detalle y seguimiento"></section>
            </div>
            <?php } ?>
        </div>
        <?php } ?>
        <?php if ($isWork) { ?>
                    </div>
                </section>
                <section class="events-detail" id="work-panel" aria-label="Seguimiento del registro" aria-live="polite"></section>
            </div>
        <?php } ?>
        <?php if ($isEvents) { ?>
            </div>
        </section>
        <section class="events-detail" id="events-panel" aria-label="Participantes del evento">
            <div id="events-empty" class="operation-empty"><i data-lucide="calendar-days" aria-hidden="true"></i><p>Selecciona un evento para consultar su asistencia.</p></div>
            <div id="events-selected" hidden>
                <div id="events-heading"></div>
                <div id="events-indicators" class="events-indicators" aria-label="Indicadores del evento" aria-live="polite"></div>
                <div id="events-actions" class="ux-actions events-actions"></div>
                <div id="events-participants">
                    <form id="events-participant-filter" class="operation-filters">
                        <label>Participante<input name="search" type="search" class="form-input" maxlength="150" autocomplete="off"></label>
                        <label>Asistencia<select name="state" class="form-input"><option value="">Todos los estados</option></select></label>
                        <label>Participación<select name="kind" class="form-input"><option value="">Todas</option><option value="internal">Personas</option><option value="external">Externos</option></select></label>
                        <button class="btn" type="submit"><i data-lucide="search" class="size-4" aria-hidden="true"></i>Buscar</button>
                    </form>
                    <div id="events-bulk" class="ux-actions events-bulk" hidden></div>
                    <div id="events-participant-list"></div>
                </div>
            </div>
        </section>
        </div>
        <?php } ?>
		<?php if ($isTransport) { ?>
			<section id="transport-map-panel" aria-label="Mapa de transporte" hidden>
				<p id="transport-map-status" class="ux-help" role="status"></p>
				<div id="transport-map" class="person-overview-canvas" aria-label="Ubicaciones de participantes"></div>
			</section>
		<?php } ?>
	</div>
	<?php
    $operationRecordForm = in_array($operationEntity,['interacciones','peticiones','incidencias','encuestas','tareas','metas'],true);
    require __DIR__.'/form-dialogs.php';
    ?>
	<dialog id="operation-detail-dialog" class="card p-5 w-full max-w-3xl<?= $isTransport ? ' transport-detail-dialog' : ''; ?>" aria-labelledby="operation-detail-title">
		<div class="ux-actions mb-4"><h6 id="operation-detail-title"></h6><button type="button" class="btn" data-close>Cerrar</button></div>
		<nav id="operation-detail-tabs" class="ux-tabs" role="tablist" aria-label="Ficha operativa">
		<?php foreach (['summary'=>'Detalle','actions'=>'Acciones','history'=>'Seguimiento','evidence'=>'Evidencias'] as $key=>$label) { ?>
		<button id="operation-tab-<?= $key; ?>" type="button" role="tab" <?= $isRecord && !$isCase && $key==='actions' ? 'hidden' : ''; ?> aria-controls="operation-panel-<?= $key; ?>" data-hs-tab="#operation-panel-<?= $key; ?>"><?= $label; ?></button>
		<?php } ?></nav>
		<?php foreach (['summary','actions','history','evidence'] as $key) { ?><section id="operation-panel-<?= $key; ?>" role="tabpanel" aria-labelledby="operation-tab-<?= $key; ?>" hidden></section><?php } ?>
	</dialog>
	<dialog id="operation-approval-dialog" class="card p-5 w-full max-w-xl" aria-labelledby="operation-approval-title"><h6 id="operation-approval-title">Validación</h6><div id="operation-approval-content"></div><button type="button" data-close class="btn mt-4">Cerrar</button></dialog>
	<?php } ?>
</div>
<script src="<?= escape_html(asset('js/phase3.js')); ?>"></script>
<?php require_once __DIR__.'/form-assets.php'; ?>
<script src="<?= escape_html(asset('js/messaging-poll.js')); ?>"></script>
<script src="<?= escape_html(asset('js/messaging-media.js')); ?>"></script>
<script src="<?= escape_html(asset('js/messaging-history.js')); ?>"></script>
<script src="<?= escape_html(asset('js/messaging.js')); ?>"></script>
<?php if (($isTransport || $isEvents || $isWork || $isRecord) && \App\Core\Auth::processId()) {
	require_once __DIR__.'/../persons/map-assets.php';
	if ($personDetail) require __DIR__.'/../persons/detail.php';
?>
<?php if ($isTransport) { ?>
<script src="<?= escape_html(asset('js/persons/points-map.js')); ?>"></script>
<script src="<?= escape_html(asset('js/operations/transport.js')); ?>"></script>
<?php } else { ?>
<link rel="stylesheet" href="<?= escape_html(asset('css/structure.css')); ?>">
<link rel="stylesheet" href="<?= escape_html(asset('css/events.css')); ?>">
<?php if ($isWork || $isRecord) { ?><link rel="stylesheet" href="<?= escape_html(asset('css/operations-workspace.css')); ?>"><?php } ?>
<?php if ($isRecord) { ?><link rel="stylesheet" href="<?= escape_html(asset('css/records.css')); ?>"><?php } ?>
<?php if ($isRecord) { ?><script src="<?= escape_html(asset('js/persons/points-map.js')); ?>"></script><?php } ?>
<?php require_once __DIR__.'/../persons/geography-assets.php'; ?>
<script src="<?= escape_html(asset('js/persons/mapping.js')); ?>"></script>
<?php foreach ($isWork ? ['event-selection','work-map','work-survey','workspace'] :
    ($isRecord ? ['workspace','record-map','records'] : ['event-selection','event-import','events']) as $script) { ?>
<script src="<?= escape_html(asset('js/operations/'.$script.'.js')); ?>"></script>
<?php } ?>
<?php } } ?>
<script src="<?= escape_html(asset('js/operations/index.js')); ?>"></script>
<script>var currentLink=<?= json_script(base_url('/operations/?module='.$operationEntity)); ?>;</script>
