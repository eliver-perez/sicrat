'use strict';

function InitializeValues(url) {
	window.homeURL=(url || '').replace(/\/$/,'');
	window.SicratPhase3.base=(url || '').replace(/\/$/,''); const app=window.SicratOperations;app.entity=app.node('operations-root').dataset.entity;app.definition=app.handlers[app.entity];app.filters={};
	window.SicratPhase3.closeButtons();document.querySelectorAll('dialog').forEach(dialog=>dialog.addEventListener('close',()=>dialog.querySelector('[data-operation-message]')?.remove()));
	if(!app.node('operation-filter'))return;
    const pageQuery=new URLSearchParams(location.search);
    const quickCreate=pageQuery.get('new')==='1' && pageQuery.get('return')==='dashboard';
	window.SicratOperationCreate(app,async (result,entity,editing)=>{
        if (quickCreate && !editing) {
            location.assign(window.homeURL+'/');
            return;
        }
		if (app.records) {
            await app.records.saved(result);
        } else if (app.workspace) {
            await app.workspace.saved(result,editing);
        } else if (app.events) {
            await app.list.load();
            if (result.uuid) await app.events.select(result.uuid);
        } else {
            await app.list.reset();
            if (result.uuid) await app.open(result.uuid);
        }
		if (entity!=='conversaciones') app.notice(editing ? 'Borrador guardado.' : 'Registro guardado.');
	});

	if(app.entity!=='conversaciones') app.node('operation-new').addEventListener('click',app.guard(()=>app.create()));
	app.node('operation-filter').addEventListener('submit',app.guard(async event=>{
		app.filters=app.values(event.currentTarget);
		if(app.transport) {
			app.filters={...app.filters,search:app.filters.search.trim(),...app.transport.filter()};
			await app.transport.refresh(true);
		} else if (app.records) await app.records.search();
        else if (app.workspace) await app.workspace.search();
        else await app.list.reset();
	}));
	app.node('operation-refresh').addEventListener('click',app.guard(async()=>{
		if(app.transport) await app.transport.refresh();
		else if (app.records) await app.records.refresh();
        else if (app.workspace) await app.workspace.refresh();
        else await app.list.load();
		if(app.entity==='conversaciones') await app.messagePager?.load();
	}));
	app.node('operation-export').addEventListener('click',app.guard(()=>app.exportDialog()));
	app.node('operation-settings').addEventListener('click',app.guard(async()=> {
		const target=app.node('operation-settings-content');target.replaceChildren();app.node('operation-settings-title').textContent=app.entity==='eventos' ? 'Tipos de evento' : 'Política de comunicación';
		if(app.entity==='eventos') {
            return app.events.types();
		}else if(['peticiones','incidencias'].includes(app.entity)) {
			app.node('operation-settings-title').textContent='Categorías de '+app.definition.title.toLowerCase();let editing=null;let form;
			const list=app.text('div');target.append(list);const pager=app.pager(list,'operations/case-categories/'+app.entity,[['Categoría','nombre'],['Estado',row=>Number(row.activo) ? 'Activa' : 'Inactiva'],['Registros','asociados']],(cell,row)=>cell.append(app.button('Editar',()=>{editing=row.uuid;form.elements.name.value=row.nombre;form.elements.active.value=String(row.activo);form.elements.description.value=row.descripcion || '';form.elements.name.focus();})));
			form=app.form(target,'Agregar o editar categoría',fields=>{app.field(fields,'name','Nombre','text','',true).maxLength=100;app.field(fields,'description','Descripción','textarea').maxLength=500;app.field(fields,'active','Estado','select','1',true,{'1':'Activa','0':'Inactiva'});},async data=>{await app.api('operations/case-categories/'+app.entity+(editing ? '/'+editing : ''),editing ? 'PUT' : 'POST',data);editing=null;form.reset();await pager.reset();app.notice('Categoría guardada correctamente.');});await pager.load();
		}else {
			const policy=await app.api('operations/message-policy');app.form(target,'Contacto directo en esta elección',form=>app.field(form,'policy','Política','select',policy.policy,true,{coordinacion:'Línea de coordinación: superiores y equipo propio',equipo:'Equipo o ámbito territorial',todos:'Todas las cuentas autorizadas de la elección'}),async data=>{await app.api('operations/message-policy','PUT',data);app.notice('Política de comunicación guardada.');});
			if(app.can('notificaciones.administrar') && app.can('mensajes.enviar')) {
				let person=null;const form=app.form(target,'Comunicación externa autorizada',fields=>{fields.append(app.text('p','Sólo se encola con canal verificado, consentimiento y configuración habilitada. No crea una conversación interna para contactos sin cuenta.','ux-full op-small-note'));app.field(fields,'channel','Canal','select','email',true,{email:'Correo',whatsapp:'WhatsApp con plantilla autorizada'});app.field(fields,'title','Asunto del correo','text');app.field(fields,'summary','Mensaje operativo','textarea');app.field(fields,'template','Plantilla autorizada de WhatsApp','text');app.field(fields,'language','Idioma de plantilla','text','es_MX');},async data=>{await app.api('operations/outgoing','POST',{person:person.values(),channel:data.channel,idempotency:window.SicratSecurity.uuid(),template:data.template || null,content:data.channel==='email' ? {title:data.title,summary:data.summary} : {language:data.language,parameters:[]}});app.notice('Comunicación autorizada en cola.');},'Solicitar envío');person=await app.personPicker(form,'Contacto autorizado','enviar',false,[],true,'conversaciones',false);
			}
		}app.node('operation-settings-dialog').showModal();
	}));
	async function initialize() {
		if (app.entity === 'conversaciones') {
			window.addEventListener('sicrat:csrf-invalid', () => window.SicratMessaging.sessionChanged(app));
		}
		app.me=await app.api('auth/me');app.modules=(await app.api('operations/capabilities')).modules;app.node('operation-help').textContent=app.definition.help;
		const canCreate=app.entity==='conversaciones' ? ['mensajes.enviar','mensajes.crear_grupos','mensajes.crear_grupos_estructura'].some(permission=>app.can(permission)) : !!app.definition.create && app.can(app.definition.permission+'.crear');
		app.node('operation-new').hidden=!canCreate;window.SicratUI.labeledAction(app.node('operation-new'),app.definition.newLabel || 'Nuevo registro','plus');
		app.node('operation-settings').hidden=!(app.entity==='eventos' && app.can('eventos.administrar')) && !(app.entity==='conversaciones' && app.can('mensajes.administrar_grupos')) && !(['peticiones','incidencias'].includes(app.entity) && app.can(app.entity+'.categorias'));
		app.node('operation-export').hidden=!app.can('exportaciones.generar') || ['conversaciones','encuestas'].includes(app.entity);
		const transport=app.entity==='transporte' ? window.SicratTransport : null;
		const state=app.node('operation-filter').elements.state;
		app.definition.states.forEach(value=>window.SicratPhase3.option(state,value,transport?.needs[value] || app.label(value)));
        const contextualStates = {
            eventos: {pendiente_cierre:'Pendiente de cierre',upcoming:'Próximos siete días'},
            tareas: {open:'Pendientes de cierre'},
            metas: {activa:'Activa'},
            peticiones: {open:'Abiertas y en trámite'},
            incidencias: {open:'Abiertas y en trámite'},
            encuestas: {active:'Publicadas y vigentes'}
        }[app.entity] || {};
        for (const [value,label] of Object.entries(contextualStates)) {
            if (![...state.options].some(option=>option.value===value)) window.SicratPhase3.option(state,value,label);
        }
        const linkedState = new URLSearchParams(location.search).get('state');
        app.linkedFilters = Object.hasOwn(contextualStates,linkedState) ? {state:linkedState} : null;
		app.node('operation-state-filter').hidden=!app.definition.states.length;
        if (app.entity==='eventos') {
            app.events = window.SicratEvents(app);
            app.list = app.events.list;
            await app.events.start();
            if (quickCreate && canCreate) await app.create();
            return;
        }
        if (app.node('records-workspace')) {
            app.records=window.SicratRecords(app);
            app.list=app.records.list;
            app.open=app.records.open;
            await app.records.start();
            if (quickCreate && canCreate) await app.create();
            return;
        }
        if (app.node('work-workspace')) {
            app.workspace = window.SicratWorkWorkspace(app);
            app.list = app.workspace.list;
            app.open = app.workspace.open;
            app.afterSurveySaved = app.workspace.refresh;
            await app.workspace.start();
            if (quickCreate && canCreate) await app.create();
            return;
        }
		if(app.entity==='conversaciones') window.SicratMessaging.layout(app);
		const columns=transport ? transport.columns(app) : [
			['Registro',row=>row.folio ? row.folio+' · '+row.titulo : row.titulo],
			['Estado',row=>window.SicratUI.badge(app.label(row.estado),['completada','cerrada','publicada','finalizado'].includes(row.estado))],
			['Fecha','fecha'],
		];
		const rowAction=(cell,row)=>{
			const ui=window.SicratUI;
			cell.append(ui.action(app.button('Ver detalle',()=>app.open(row.uuid)),'Ver detalle','eye'));
			if(transport && Number(row.can_coordinate)) {
				cell.append(ui.action(app.button('Coordinar',()=>app.openDetail(row.uuid,'actions')),'Coordinar','bus'));
			}
		};
		app.list=app.entity==='conversaciones'
			? window.SicratChatHistory.conversations(app,app.node('operation-list'))
			: app.pager(app.node('operation-list'),()=> 'operations/'+app.entity+'?'+new URLSearchParams(app.filters),columns,rowAction);
		if(transport) {
			app.transport=transport.init(app);
			await app.transport.refresh();
		} else await app.list.load();
        if (quickCreate && canCreate) await app.create();
		const params=new URLSearchParams(location.search);
		if(params.get('record'))await app.open(params.get('record'));
		if(app.entity==='eventos' && params.get('event')) { const event=await app.api('operations/eventos/'+params.get('event'));if(Number(event.proceso)!==Number(app.me.process_id))app.notice('Selecciona la elección del evento en el encabezado para registrar asistencia.');else{await app.open(params.get('event'));app.notice('QR reconocido. Revisa al participante y registra la asistencia mediante la acción autorizada.');} }
	}
	app.guard(initialize)();
}
