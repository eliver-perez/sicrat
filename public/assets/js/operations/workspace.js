'use strict';

window.SicratOperationDialogGuard = function (dialog) {
    let dirty = false;
    dialog.addEventListener('input',()=>{dirty=true;});
    dialog.addEventListener('change',()=>{dirty=true;});
    dialog.addEventListener('close',()=>{if (!dialog.open) dirty=false;});
    const discard = async event => {
        if (!dirty) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (await window.SicratFeedback.confirm('¿Descartar los cambios de este formulario?',{confirm:'Descartar cambios'})) dialog.close();
    };
    dialog.addEventListener('cancel',discard);
    dialog.addEventListener('click',event=>{
        const button=event.target.closest('[data-close], [data-work-discard]');
        if (!button) return;
        if (dirty) void discard(event);
        else if (button.hasAttribute('data-work-discard')) dialog.close();
    },true);
};

window.SicratWorkWorkspace = function (app) {
    const ui = window.SicratUI;
    const root = app.node('work-workspace');
    const filters = app.node('operation-filter');
    const panel = app.node('work-panel');
    const toggle = app.node('work-toggle-list');
    const entity = app.entity;
    const survey = entity === 'encuestas';
    const task = entity === 'tareas';
    const states = survey ? app.definition.states : task ? app.definition.states : ['activa','finalizada','cancelada'];
    const modes = task ? {individual:'Individual',colaborativa:'Colaborativa'} : {individual:'Individual',equipo:'Equipo',general:'General'};
    const storage = 'sicrat.work.'+app.me.id+'.'+app.me.process_id+'.'+entity;
    let initial = {};
    try { initial = JSON.parse(sessionStorage.getItem(storage) || '{}') || {}; } catch {}
    const query = new URLSearchParams(location.search);
    const state = {selected:query.get('record') || initial.selected, filters:initial.filters || {}, records:initial.records || {}, offset:initial.offset || 0};
    if (app.linkedFilters) Object.assign(state,{filters:app.linkedFilters,selected:null,offset:0});
    let selectedRow, masterRows=[], ticket=0, dispose=null, mapSelection={};
    const endpoint = (id = '',action = '') => 'operations/'+entity+(id ? '/'+id : '')+(action ? '/'+action : '');
    const geo = (action,id = '') => 'operations/work/'+entity+(id ? '/'+id : '')+'/'+action;
    const dateTime = value => value ? String(value).replace('T',' ').slice(0,16) : '—';
    const format = ui.instantFormatter(root.dataset.timezone);
    const instant = (utc,fallback) => utc ? format(utc) : dateTime(fallback);
    const number = value => Number(value).toLocaleString('es-MX');
    const canMap = !survey || app.can('encuestas.ver_resultados');
    const settings = app.node('operation-settings-dialog');
    window.SicratOperationDialogGuard(settings);

    function label(text,icon,action,tone='') {
        const button = ui.labeledAction(app.button(text,action,tone==='primary'),text,icon);
        if (tone==='danger') button.classList.add('events-danger');
        if (tone==='success') button.classList.add('work-positive');
        if (tone==='warning') button.classList.add('work-warning');
        return button;
    }

    const small = (text,icon,action) => ui.action(app.button(text,action),text,icon);

    function status(text,condition='') {
        const badge = app.text('span',app.label(text),'events-state');
        badge.dataset.state = condition || ({completada:'finalizado',finalizada:'finalizado',publicada:'finalizado',
            validacion:'en_curso',correccion:'en_curso',cancelada:'cancelado'}[text] || text);
        return badge;
    }

    function actions(target) {
        const group = app.text('div','','work-detail-actions');
        target.append(group);
        return group;
    }

    function metrics(target,entries) {
        target.replaceChildren(...entries.map(([text,value,icon,tone])=>ui.metric(text,
            typeof value === 'number' ? number(value) : value,icon,tone)));
    }

    function progress(target,current,total,tone,description) {
        if (!(total>0)) return;
        const value = 100*current/total;
        const area = app.text('div','','work-progress');
        area.dataset.tone = tone;
        const bar = app.text('progress');
        bar.max = 100;
        bar.value = Math.max(0,Math.min(value,100));
        bar.setAttribute('aria-label',description);
        area.append(app.text('strong',description+' · '+number(Math.round(value*100)/100)+' %'),bar);
        target.append(area);
    }

    function save() {
        state.offset = list.offset();
        sessionStorage.setItem(storage,JSON.stringify(state));
    }

    function configured(form,values) {
        for (const [key,value] of Object.entries(values || {})) if (form.elements[key]) form.elements[key].value = value;
    }

    function selectOptions(control,values) {
        for (const [key,name] of Object.entries(values)) window.SicratPhase3.option(control,key,name);
    }

    function fields(form,master = false) {
        app.field(form,'search',survey ? 'Nombre de encuesta' : 'Título','search');
        app.field(form,'state','Estado','select','',false,{'':'Todos',...Object.fromEntries(states.filter(value=>!survey || master || ['publicada','archivada'].includes(value)).map(value=>[value,app.label(value)]))});
        if (!survey) app.field(form,'mode','Modalidad','select','',false,{'':'Todas',...modes});
        app.field(form,'from','Desde','date');
        app.field(form,'to','Hasta','date');
    }

    function detailNote(row) {
        const value = task && row.progress?.total ? row.progress.completed+'/'+row.progress.total+' completadas'
            : !survey && !task && row.progress != null ? row.progress+'/'+row.cantidad : '';
        return [app.label(row.estado),survey ? 'Versión '+row.numero_version+(row.captures!=null ? ' · '+row.captures+' capturas' : '') : modes[row.modalidad],row.limite ? dateTime(row.limite) : '',value].filter(Boolean).join(' · ');
    }

    function renderMaster(target,rows) {
        masterRows = rows;
        ui.selectionPanel(target,()=>ui.selectionTable(target,{rows:rows.map(row=>({...row,detail:detailNote(row)})),
            selected:new Set([state.selected]),label:app.definition.title,choose:row=>open(row.uuid),
            actions:(cell,row)=>{
                cell.append(small('Ver detalle','eye',()=>open(row.uuid,true)));
                if (survey && row.estado==='borrador' && app.can('encuestas.crear')) cell.append(small('Editar borrador','pencil',async()=>{
                    const entry = await app.api(endpoint(row.uuid));
                    if (entry.actions.crear && !entry.responses) await app.editSurvey(entry);
                }));
            }}));
        save();
    }

    const list = app.pager(app.node('operation-list'),()=>endpoint()+'?'+new URLSearchParams(app.filters),[],null,renderMaster,state.offset);

    function mobile(opened) {
        root.dataset.listOpen = String(opened);
        toggle.setAttribute('aria-expanded',String(opened));
        ui.labeledAction(toggle,selectedRow?.titulo || selectedRow?.encuesta || (survey ? 'Seleccionar encuesta' : task ? 'Seleccionar tarea' : 'Seleccionar meta'),'chevron-down');
    }

    function recordState(id) {
        state.records[id] ??= {view:survey ? 'captures' : 'tracking',captureFilters:{},workFilters:{},resultFilters:{},offset:0};
        return state.records[id];
    }

    function settingsForm(title,build,submit,button='Guardar',icon='save',tone='primary') {
        const content = app.node('operation-settings-content');
        content.replaceChildren();
        app.node('operation-settings-title').textContent = title;
        const form = app.form(content,'',build,async (values,form)=>{
            await submit(values,form);
            settings.close();
            await refresh();
        },button);
        const action = form.querySelector('[type=submit]');
        ui.labeledAction(action,button,icon);
        if (tone==='warning') action.className='btn work-warning ux-labeled-action';
        if (tone==='success') action.className='btn work-positive ux-labeled-action';
        app.openModal(settings);
        const cancel=form.querySelector('.ux-modal-footer button[type=button]');
        if (cancel) {
            cancel.dataset.workDiscard='1';
            ui.labeledAction(cancel,'Descartar edición','x');
        }
        return form;
    }

    async function confirm(text,button,tone='') {
        return window.SicratFeedback.confirm(text,{confirm:button,customClass:{confirmButton:'btn '+tone,cancelButton:'btn'}});
    }

    function modal(title,content) {
        const dialog = app.text('dialog','','card p-4 w-full max-w-3xl');
        const heading = app.text('h6',title);
        heading.id = 'work-modal-'+(++app.sequence);
        dialog.setAttribute('aria-labelledby',heading.id);
        const close = app.button('Cerrar',()=>dialog.close());
        close.dataset.close = '1';
        const header = app.text('header','','ux-modal-header');
        header.append(heading,close);
        dialog.append(header,content);
        document.querySelector('main').append(dialog);
        dialog.addEventListener('close',()=>dialog.remove(),{once:true});
        app.openModal(dialog);
        return dialog;
    }

    const person = (cell,uuid) => {
        if (uuid && typeof window.openPerson==='function') cell.append(small('Consultar ficha de Persona','contact-round',()=>window.openPerson(uuid)));
    };

    function history(target,row) {
        return app.pager(target,endpoint(row.uuid,'history'),[['Fecha',entry=>instant(entry.utc,entry.fecha)],
            ['Actividad',entry=>app.label(entry.accion)],['Usuario','usuario'],['Seguimiento','nota']]).load();
    }

    function tabs(target,items,active,activate) {
        const nav = app.text('div','','ux-tabs');
        nav.setAttribute('role','tablist');
        nav.setAttribute('aria-label','Vistas del registro');
        const content = app.text('section');
        for (const [key,name] of items) {
            const icon = {captures:'files',results:'layout-grid',map:'map-pin',evidence:'image',tracking:'list-checks',history:'history'}[key];
            const button = ui.labeledAction(app.text('button',name,active===key ? 'active' : ''),name,icon);
            button.type = 'button';
            button.setAttribute('role','tab');
            button.setAttribute('aria-selected',String(active===key));
            button.tabIndex = active===key ? 0 : -1;
            button.id = 'work-tab-'+key;
            button.setAttribute('aria-controls','work-view');
            nav.append(button);
        }
        ui.tabs(nav,button=>app.guard(()=>activate(button.id.slice('work-tab-'.length)))());
        content.id = 'work-view';
        content.setAttribute('role','tabpanel');
        content.setAttribute('aria-labelledby','work-tab-'+active);
        target.append(nav,content);
        return content;
    }

    async function open(uuid,showDetail=false) {
        state.selected = uuid;
        const url = new URL(location.href);
        if (url.searchParams.get('record')!==uuid) {
            url.searchParams.set('record',uuid);
            window.history.replaceState(null,'',url);
        }
        save();
        const own = ++ticket;
        dispose?.(); dispose=null;
        const stored = recordState(uuid);
        panel.setAttribute('aria-busy','true');
        try {
            const row = await app.api(endpoint(survey ? stored.version || uuid : uuid));
            if (own!==ticket) return;
            selectedRow=row;
            app.selected=uuid;
            renderMaster(app.node('operation-list').firstElementChild,masterRows);
            mobile(false);
            const heading=app.text('header');
            heading.append(app.text('h5',row.encuesta || row.titulo),status(row.estado));
            if (row.descripcion) heading.append(app.text('p',row.descripcion));
            panel.replaceChildren(heading);
            const api = {app,row,stored,save,label,small,status,actions,metrics,progress,endpoint,geo,person,history,confirm,modal,settingsForm,instant,
                stale:()=>ticket!==own,refresh,select:open,dispose:handler=>{if (ticket===own) dispose=handler;else handler();}};
            if (survey) await window.SicratWorkSurvey(api,panel,tabs,showDetail);
            else await follow(api,panel,showDetail);
        } catch (error) {
            if (own!==ticket) return;
            panel.replaceChildren(app.text('p',error.message,'operation-empty'));
            throw error;
        } finally {
            if (own===ticket) panel.removeAttribute('aria-busy');
        }
    }

    async function follow(api,target,showDetail) {
        const {row,stored} = api;
        const progressInfo = task ? row.progress : null;
        const achieved = !task && row.progress >= row.cantidad;
        const cards = app.text('div','','events-indicators');
        target.append(cards);
        if (task) {
            metrics(cards,[['Asignaciones',progressInfo.total,'users'],['Pendientes',progressInfo.pending,'pin'],
                ['En proceso',progressInfo.working,'refresh-cw'],['En validación',progressInfo.validation,'check-check','warning'],
                ['Completadas',progressInfo.completed,'circle-check','success'],['Vencidas',progressInfo.overdue,'history','danger']]);
            progress(target,progressInfo.completed,progressInfo.total,row.estado==='completada' ? 'success'
                : progressInfo.overdue ? 'danger' : progressInfo.validation ? 'warning' : '', 'Cumplimiento de la tarea');
        } else {
            metrics(cards,[['Objetivo',Number(row.cantidad),'locate-fixed'],['Avance',row.progress,'arrow-right'],
                ['Cantidad pendiente',Math.max(0,row.cantidad-row.progress),'pin'],['Responsables',row.participants,'users'],['Fecha límite',row.fecha_fin,'list-todo']]);
            progress(target,row.progress,row.cantidad,achieved ? 'success' : '',
                achieved && row.estado==='activa' ? 'Objetivo alcanzado · Meta abierta' : achieved ? 'Objetivo alcanzado' : 'Cumplimiento de la meta');
        }
        const detail = ui.accordion(app.text('details','','ux-section'),'Detalle del registro','clipboard-check');
        const summary = app.text('div');
        app.description(summary,{'Modalidad':modes[row.modalidad],'Inicio':dateTime(row.fecha_inicio),'Fecha límite':dateTime(row.fecha_limite || row.fecha_fin),
            'Unidad':row.indicator_label,'Origen del avance':row.origin_label,'Responsable':row.owner?.name,
            'Validación':task ? Number(row.requiere_validacion) ? 'Requerida' : 'Directa' : undefined});
        detail.append(summary);
        if (row.owner) person(detail,row.owner.uuid);
        target.append(detail);
        detail.open=showDetail || false;
        const group = actions(target);
        const editable = row.actions.editar;
        if (editable) group.append(label(task ? 'Editar tarea' : 'Editar meta','pencil',()=>settingsForm(
            task ? 'Editar tarea' : 'Editar meta',form=>{
                app.field(form,'title','Título','text',row.titulo,true);
                app.field(form,'description','Descripción','textarea',row.descripcion);
                if (task) app.field(form,'deadline','Fecha límite','datetime-local',row.fecha_limite?.replace(' ','T') || '');
            },data=>app.api(endpoint(row.uuid),'PUT',{...data,version:row.version}))));
        if (task && editable && row.actions.crear && row.modalidad==='individual' && !['completada','cancelada'].includes(row.estado)) {
            group.append(label('Agregar asignaciones','user-plus',()=>assign(api)));
        }
        if (!task && row.estado==='activa') {
            if (row.actions.crear) group.append(label('Distribuir meta','network',()=>app.create(row)));
            if (row.origen==='manual' && !row.distributed && row.actions.registrar) group.append(label('Registrar avance','plus',()=>settingsForm('Registrar avance manual',form=>{
                app.field(form,'progress','Avance acumulado','number',row.progreso_manual,true).min='0';
                app.field(form,'reason','Motivo y fuente del conteo','textarea','',true);
            },values=>app.api(endpoint(row.uuid,'progress'),'POST',{...values,version:row.version}))));
            if (editable && achieved) group.append(label('Finalizar meta','circle-check',()=>settingsForm('Finalizar meta',form=>{
                app.field(form,'reason','Motivo de la finalización','textarea','',true);
            },values=>app.api(endpoint(row.uuid),'PUT',{...values,state:'finalizada',version:row.version}),'Confirmar finalización','check','success'),'success'));
        }
        if (!task && editable && row.estado!=='activa') group.append(label('Reabrir meta','rotate-ccw',async()=>{
            if (!await confirm('¿Reabrir esta meta para registrar avances?','Reabrir meta','work-warning')) return;
            await app.api(endpoint(row.uuid),'PUT',{state:'activa',version:row.version});
            await refresh();
        },'warning'));
        if (editable && row.estado!=='cancelada') {
            const cancel = task ? 'Cancelar tarea' : 'Cancelar meta';
            group.append(label(cancel,'ban',async()=>{
                if (!await confirm('¿'+cancel.toLowerCase()+' y conservar su historial?',cancel,'events-danger')) return;
                await app.api(endpoint(row.uuid),'PUT',{state:'cancelada',version:row.version});
                await refresh();
            },'danger'));
        }
        if (editable && !['cancelada','completada','finalizada'].includes(row.estado)) group.append(label('Editar sede pública','map-pin',()=>window.SicratWorkMap.edit(api)));
        const views = [['tracking',task ? 'Asignaciones' : 'Distribuciones'],['history','Seguimiento']];
        if (app.can('archivos.ver')) views.push(['evidence','Evidencias']);
        views.push(['map','Mapa']);
        const activate = key=>{stored.view=key;save();return open(state.selected);};
        const active = views.some(([key])=>key===stored.view) ? stored.view : 'tracking';
        const view = tabs(target,views,active,activate);
        if (active==='map') return window.SicratWorkMap.render(api,view,{ids:[row.uuid]});
        if (active==='evidence') return app.evidence(view,row);
        if (active==='history') return history(view,row);
        const form = app.text('form','','operation-filters');
        app.field(form,'search','Nombre de persona','search');
        app.field(form,'state','Estado','select','',false,{'':'Todos',...Object.fromEntries(
            (task ? ['pendiente','en_proceso','validacion','correccion','completada'] : ['activa','finalizada','cancelada']).map(value=>[value,app.label(value)]))});
        app.field(form,'compliance',task ? 'Cumplimiento' : 'Cierre administrativo','select','',false,task
            ? {'':'Todos',completed:'Completado',open:'Sin completar',overdue:'Vencido'}
            : {'':'Todos',closed:'Finalizada',open:'Abierta',overdue:'Abierta fuera de plazo'});
        const search = ui.labeledAction(app.text('button','Buscar','btn'),'Buscar','search');
        search.type='submit'; form.append(search); configured(form,stored.workFilters);
        const table = app.text('div');
        view.append(form,table);
        const columns = task ? [[row.modalidad==='individual' ? 'Persona asignada' : 'Subtarea',item=>item.titulo ? item.titulo+(item.persona_nombre ? ' · '+item.persona_nombre : '') : item.persona_nombre || 'Asignación histórica'],
            ['Estado',item=>status(item.estado)],['Completada',item=>dateTime(item.completada_en)]] :
            [['Distribución','titulo'],['Responsable','responsable'],['Objetivo','cantidad'],['Avance',item=>item.progress ?? 'Sin acceso al origen'],['Estado',item=>status(item.estado)]];
        const pager=app.pager(table,()=>endpoint(row.uuid,task ? 'items' : 'children')+'?'+new URLSearchParams(stored.workFilters),columns,(cell,item)=>{
            person(cell,item.persona_uuid);
            if (!task) {cell.append(small('Consultar distribución','eye',()=>open(item.uuid)));return;}
            if (item.approval_uuid && app.can('aprobaciones.ver')) cell.append(small('Revisar validación','check-check',()=>app.approval(item.approval_uuid)));
            if (row.estado==='cancelada' || item.estado==='validacion') return;
            if (item.estado==='completada') {
                if (editable) cell.append(small('Reabrir asignación','rotate-ccw',()=>settingsForm('Reabrir asignación',form=>{
                    app.field(form,'reason','Motivo de reapertura','textarea','',true);
                },values=>app.api(endpoint(row.uuid,'reopen'),'POST',{...values,item:item.uuid,version:item.version}),'Reabrir','rotate-ccw','warning')));
                return;
            }
            if (row.actions.completar) cell.append(small('Actualizar estado','pencil',()=>settingsForm('Estado de la asignación',form=>{
                app.field(form,'state','Nuevo estado','select',item.estado==='correccion' ? 'en_proceso' : item.estado,true,
                    {pendiente:'Pendiente',en_proceso:'En proceso',completada:Number(row.requiere_validacion) ? 'Enviar para validación' : 'Completada'});
                app.field(form,'reason','Seguimiento','textarea');
            },values=>app.api(endpoint(row.uuid,'state'),'POST',{...values,item:item.uuid,version:item.version}),'Actualizar','check','success')));
        },(into,items,buttons)=>{app.table(into,columns,items,buttons);stored.offset=pager.offset();save();},stored.offset);
        form.addEventListener('submit',app.guard(()=>{stored.workFilters=app.values(form);return pager.reset();}));
        await pager.load();
    }

    async function assign(api) {
        const content=app.text('div');
        const selection=app.text('div');
        const footer=actions(content);
        footer.before(selection);
        const close=modal('Agregar asignaciones',content);
        const choose = label('Confirmar asignaciones','user-plus',async()=>{
            if (!await confirm('¿Agregar las personas seleccionadas a esta tarea?','Confirmar asignaciones','work-positive')) return;
            const result=await app.api(endpoint(api.row.uuid,'assign'),'POST',selector.state());
            close.close();
            app.notice(result.added+' asignaciones agregadas.');
            await refresh();
        },'primary');
        footer.append(choose);
        choose.disabled=true;
        const selector=window.SicratEventSelection(app,selection,{
            availableTitle:'Personas disponibles', fields:form=>app.field(form,'search','Nombre de persona','search'),
            available:(filters,offset)=>app.api('operations/task-assignees','POST',{...filters,available:true,offset}),
            selected:data=>app.api('operations/task-assignees','POST',data),
            matches:(row,filter)=>!filter.search || row.nombre.toLowerCase().includes(filter.search.toLowerCase()),
            changed:count=>{choose.disabled=!count || count>100;}
        });
        await selector.load();
    }

    async function search() {
        state.filters=app.filters;
        await list.reset();
        if (!selectedRow && masterRows.length) await open(masterRows[0].uuid);
    }

    async function refresh() {
        await Promise.all([list.load(),state.selected ? open(state.selected) : null]);
    }

    async function saved(result,editing) {
        await list.load();
        if (editing && selectedRow?.uuid===result.uuid) return refresh();
        if (result.uuid) await open(result.uuid);
    }

    async function start() {
        if (filters.elements.mode) selectOptions(filters.elements.mode,modes);
        if (!survey && !task) selectOptions(filters.elements.state,{finalizada:'Finalizada'});
        app.filters={...state.filters};
        configured(filters,app.filters);
        mobile(!state.selected);
        toggle.addEventListener('click',()=>mobile(toggle.getAttribute('aria-expanded')!=='true'));
        const all=app.node('work-map-all');
        all.hidden=!canMap;
        all.addEventListener('click',app.guard(()=>window.SicratWorkMap.multi({app,geo,label,modal,actions,fields,metrics,
            initial:mapSelection,change:data=>{mapSelection=data;}})));
        await list.load();
        if (state.selected) await open(state.selected);
        else if (masterRows.length) await open(masterRows[0].uuid);
        else panel.append(app.text('p','No hay registros disponibles.','operation-empty'));
    }

    return {list,start,open,search,refresh,saved};
};
