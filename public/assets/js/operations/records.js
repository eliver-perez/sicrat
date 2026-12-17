'use strict';

window.SicratRecordPlace = row => ({
    'Referencia física':row.lugar || row.site?.lugar || 'Sin ubicación registrada',
    'Origen':({manual:'Selección manual',gps:'GPS',catalogo:'Catálogo autorizado'})[row.site?.origen_ubicacion],
    'Precisión':row.site ? (row.site.precision_ubicacion==='punto' && !Number(row.site.precision_metros)
        ? 'Punto registrado' : 'Aproximada'+(row.site.precision_metros ? ' · '+Math.round(row.site.precision_metros)+' m' : '')) : null,
    'Verificación':({pendiente:'Pendiente',verificada:'Verificada',requiere_revision:'Requiere revisión'})[row.site?.verificacion_ubicacion],
    'Obtención':row.site?.obtenida_utc ? window.SicratUI.instantFormatter(
        document.getElementById('records-workspace')?.dataset.timezone)(row.site.obtenida_utc) : null
});

window.SicratRecords = function (app) {
    const ui=window.SicratUI;
    const root=app.node('records-workspace');
    const entity=app.entity;
    const cases=entity!=='interacciones';
    const detail=app.node('records-detail');
    const master=app.node('records-master');
    const toggle=app.node('records-toggle-list');
    const form=app.node('operation-filter');
    const mapRoot=app.node('records-map');
    const listRoot=app.node('operation-list');
    const indicators=app.node('records-indicators');
    const indicatorPanel=ui.accordion(app.node('records-indicator-panel'),'Indicadores','activity');
    const settings=app.node('operation-settings-dialog');
    const storage='sicrat.records.'+app.me.id+'.'+app.me.process_id+'.'+entity;
    let initial={};
    try {initial=JSON.parse(sessionStorage.getItem(storage)) || {};} catch {}
    const state={...initial,selected:new URLSearchParams(location.search).get('record') || initial.selected,
        filters:initial.filters || {},expanded:initial.expanded || {},map:initial.map || {}};
    if (app.linkedFilters) Object.assign(state,{filters:app.linkedFilters,selected:null,offset:0,view:'list'});
    const format=ui.instantFormatter(root.dataset.timezone,'medium');
    const date=row=>row.fecha_utc ? format(row.fecha_utc) : row.fecha;
    const chips={};
    let map,selectedTitle,requestedRecord=state.selected,detailTicket=0,indicatorTicket=0;
    const endpoint=(id='',action='')=>'operations/'+entity+(id ? '/'+id : '')+(action ? '/'+action : '');
    function params(filters) {
        const result=new URLSearchParams();
        for (const [key,value] of Object.entries(filters)) {
            if (Array.isArray(value)) value.forEach(item=>result.append(key+'[]',item));
            else if (value!=='' && value!=null) result.set(key,value);
        }
        return result;
    }
    const api=(action,extra={})=>app.api('operations/records/'+entity+'/'+action+'?'+params({...app.filters,...extra}));
    api.path=(_action,filters)=>endpoint()+'?'+params(filters);

    const compact=(text,icon,action)=>ui.action(app.button(text,action),text,icon);
    const button=(text,icon,action,tone='')=>{
        const node=ui.labeledAction(app.button(text,action,tone==='primary'),text,icon);
        if (tone) node.classList.add(tone);
        return node;
    };
    const badge=(value,caption=app.label(value))=>{
        const node=app.text('span',caption,'events-state records-state');
        node.dataset.state=({abierta:'programado',en_atencion:'en_curso',validacion:'en_curso',correccion:'programado',
            cerrada:'finalizado',cancelada:'cancelado',registrada:'finalizado'})[value] || value;
        return node;
    };
    const rowTitle=row=>{
        const box=app.text('div','','records-title-cell');
        const heading=app.text('span',String(row.titulo || 'Sin asunto'),'records-title');
        heading.title=String(row.titulo || '');
        box.append(heading);
        if (cases) {
            const meta=app.text('small',[row.category,row.priority].filter(Boolean).join(' · '),'records-compact-meta');
            meta.append(app.text('span',' · '+app.label(row.estado),'records-mobile-status'));
            box.append(meta);
        }
        return box;
    };
    const columns=cases ? [
        ['Folio','folio'],['Asunto',rowTitle],['Categoría','category'],
        ['Prioridad',row=>badge(['ALTA','URGENTE'].includes(row.priority_code) ? 'programado' : 'normal',row.priority || '—')],
        ['Estado',row=>badge(row.estado)],['Fecha',date],['Responsable',row=>row.responsible || '—']
    ] : [['Resultado',rowTitle],['Tipo','type'],['Fecha',date],['Registró','recorder']];

    const list=app.pager(listRoot,()=>api.path('',app.filters),columns,(cell,row)=>{
        cell.append(compact('Ver detalle','eye',()=>open(row.uuid)));
        if (cases && app.can(entity+'.editar') && !['cerrada','cancelada','validacion'].includes(row.estado)) {
            cell.append(compact('Editar','pencil',()=>open(row.uuid,false,true)));
        }
    },(target,rows,actions)=>{
        ui.selectionPanel(target,()=>{
            app.table(target,columns,rows,actions);
            target.querySelectorAll('tbody tr').forEach((line,index)=>{
                const uuid=rows[index].uuid;
                line.dataset.record=uuid;
                line.tabIndex=0;
                line.setAttribute('aria-selected',String(uuid===state.selected));
                line.addEventListener('click',app.guard(event=>{
                    if (!event.target.closest('button,a')) return open(uuid);
                }));
                line.addEventListener('keydown',event=>{
                    if (event.target===line && ['Enter',' '].includes(event.key)) app.guard(()=>open(uuid))(event);
                });
            });
        },{key:'record'});
        persist();
    },state.offset || 0);

    function persist() {
        state.offset=list.offset();
        state.filters=app.filters;
        try {sessionStorage.setItem(storage,JSON.stringify(state));} catch {}
    }
    function selected(uuid) {
        state.selected=uuid;
        listRoot.querySelectorAll('tr[data-record]').forEach(line=>{
            line.setAttribute('aria-selected',String(line.dataset.record===uuid));
        });
        const url=new URL(location.href);
        if (uuid) url.searchParams.set('record',uuid);
        else url.searchParams.delete('record');
        history.replaceState(history.state,'',url);
        persist();
    }
    function mobile(expanded) {
        if (!cases) return;
        root.dataset.listOpen=String(expanded);
        toggle.setAttribute('aria-expanded',String(expanded));
        ui.labeledAction(toggle,selectedTitle || 'Seleccionar registro','list');
    }

    function metrics(target,values,more=[]) {
        const rows=[['Total',values.records,'layers']];
        if (cases) {
            rows.push(['Abiertas',values.abierta,'clipboard-list','warning'],['En atención',values.en_atencion,'clock','info'],
                ['Requieren corrección',values.correccion,'circle-alert','warning'],['En validación',values.validacion,'shield'],
                ['Cerradas',values.cerrada,'check','success'],['Canceladas',values.cancelada,'x'],
                ['Sin responsable',values.unassigned,'user-round'],['Resolución',values.resolution_percent==null ? '—' : values.resolution_percent+' %','activity','success']);
        } else {
            if (values.people!=null) rows.push(['Personas únicas',values.people,'users']);
            rows.push(['Con seguimiento',values.followups,'message-circle']);
            if (values.evidence!=null) rows.push(['Con evidencias',values.evidence,'paperclip']);
        }
        rows.push(['Con ubicación',values.located,'map-pin'],['Sin ubicación',values.missing,'pin'],...more);
        target.replaceChildren(...rows.map(([label,value,icon,tone])=>ui.metric(label,
            typeof value==='number' ? value.toLocaleString('es-MX') : value,icon,tone)));
    }
    async function loadIndicators() {
        const request=++indicatorTicket;
        const data=await api('indicators');
        if (request!==indicatorTicket) return;
        metrics(indicators,data.totals);
        if (data.times?.resolution_count>0) {
            const duration=value=>{
                const seconds=Number(value);
                const [amount,unit]=seconds<60 ? [seconds,'s'] : seconds<3600 ? [seconds/60,'min'] : [seconds/3600,'h'];
                return new Intl.NumberFormat('es-MX',{maximumFractionDigits:1}).format(amount)+' '+unit;
            };
            indicators.append(ui.metric('Resolución promedio',duration(data.times.resolution_avg),'clock'),
                ui.metric('Resolución mediana',duration(data.times.resolution_median),'clock'));
        }
    }

    function section(target,id,title,icon,opened=false) {
        const section=ui.accordion(app.text('details','','ux-section records-section'),title,icon);
        section.open=state.expanded[id] ?? opened;
        section.addEventListener('toggle',()=>{if (section.isConnected) {state.expanded[id]=section.open;persist();}});
        const body=app.text('div');
        section.append(body);
        target.append(section);
        return {section,body};
    }
    function lazy(entry,handler) {
        let loaded=false;
        const load=app.guard(async()=>{
            if (loaded || !entry.section.open || !entry.section.isConnected) return;
            loaded=true;
            try {await handler(entry.body);} catch(error) {loaded=false;entry.body.textContent=error.message;}
        });
        entry.section.addEventListener('toggle',load);
        void load();
    }
    function caseDetail(row) {
        const heading=app.text('header');
        const title=row.titulo || String(row.descripcion || '').slice(0,120) || 'Sin asunto';
        heading.append(app.text('p',row.folio,'records-folio'),app.text('h5',title),badge(row.estado));
        const actions=app.text('div','','work-detail-actions');
        const finished=['cerrada','cancelada'].includes(row.estado);
        const editing=!finished && row.estado!=='validacion';
        if (editing && row.actions.editar) actions.append(button('Editar gestión','pencil',()=>edit(row),'primary'));
        if (!finished && row.actions.transferir) {
            const label=row.responsable ? 'Reasignar' : 'Asignar';
            actions.append(button(label,'user-round',()=>assign(row,label)));
        }
        if (editing && row.actions.cerrar) actions.append(button(row.requiere_validacion==1 ? 'Solicitar validación' : 'Cerrar registro',
            'check',()=>operation(row,'close','Resolución','resolution',row.requiere_validacion==1 ? 'Enviar para validación' : 'Cerrar registro'),'work-positive'));
        if (editing && row.actions.cancelar) actions.append(button('Cancelar registro','circle-x',
            ()=>operation(row,'cancel','Motivo de cancelación','reason','Cancelar registro','events-danger'),'events-danger'));
        if (row.approval_uuid && app.can('aprobaciones.ver')) actions.append(button('Revisar validación','shield',()=>app.approval(row.approval_uuid),'work-warning'));
        detail.replaceChildren(heading,actions);
        const general=section(detail,'general','Datos generales','clipboard-list',true).body;
        app.description(general,{...(row.type ? {'Tipo':row.type} : {}),'Categoría':row.categoria_nombre,'Prioridad':row.priority?.prioridad,
            'Registrada':date({...row,fecha:row.fecha || row.f_reporte}),'Registró':row.capturista_nombre,'Responsable':row.responsable_nombre || 'Sin asignar',
            'Solicitante o persona relacionada':row.solicitante_externo || row.persona_nombre,...(row.contacto_externo ? {'Contacto externo':row.contacto_externo} : {})});
        if (row.descripcion) {
            const description=section(detail,'description','Descripción completa','file-text',true).body;
            description.append(app.text('p',row.descripcion,'records-full-description'));
        }
        if (row.person_card && typeof window.openPerson==='function') general.append(button('Consultar ficha de Persona','contact-round',()=>window.openPerson(row.person_card)));
        const place=section(detail,'location','Ubicación física','map-pin',!!row.site).body;
        app.description(place,window.SicratRecordPlace(row));
        const follow=section(detail,'follow','Seguimiento','message-circle',true).body;
        if (row.resolucion) {
            app.description(follow,{'Resolución registrada':row.resolucion});
            if (row.estado === 'cerrada' && row.f_resolucion) {
                app.description(follow,row.resolucion_utc
                    ? {'Fecha de resolución':format(row.resolucion_utc)}
                    : {'Fecha de resolución histórica':row.f_resolucion});
            }
        }
        if (!finished && row.actions.comentar) follow.append(button('Agregar seguimiento','message-circle',
            ()=>operation(row,'comment','Comentario de seguimiento','note','Guardar seguimiento')));
        const evidence=section(detail,'evidence','Evidencias','paperclip');
        lazy(evidence,target=>app.evidence(target,row));
        const trace=section(detail,'trace','Huella y trazabilidad','history',true);
        lazy(trace,target=>app.pager(target,endpoint(row.uuid,'history'),[
            ['Fecha',date],['Actividad',item=>({crear:'Registro',editar:'Actualización',reasignar:'Asignación de responsable',
                comentar:'Seguimiento',solicitar_cierre:'Solicitud de cierre',validacion:'Validación',cancelar:'Cancelación'})[item.accion] || app.label(item.accion)],
            ['Registró','usuario'],['Motivo o comentario','nota']]).load());
    }

    async function open(uuid,fromMap=false,editing=false) {
        if (!cases) {
            selected(uuid);
            return app.openDetail(uuid);
        }
        const request=++detailTicket;
        requestedRecord=uuid;
        let row;
        try {row=await app.api(endpoint(uuid));}
        catch(error) {
            if (request!==detailTicket) return;
            requestedRecord=state.selected;
            throw error;
        }
        if (request!==detailTicket) return;
        app.selected=uuid;
        selectedTitle=row.folio+' · '+(row.titulo || String(row.descripcion).slice(0,60));
        selected(uuid);
        caseDetail(row);
        if (!fromMap) mobile(false);
        else detail.scrollIntoView({block:'nearest'});
        if (editing && row.actions.editar) await edit(row);
    }

    function modal(title,fields,submit,label,icon,tone='primary') {
        const target=app.node('operation-settings-content');
        target.replaceChildren();
        app.node('operation-settings-title').textContent=title;
        const editor=app.form(target,'',fields,submit,label);
        const control=editor.querySelector('[type="submit"]');
        control.classList.remove('bg-primary','text-white');
        control.classList.add(tone==='primary' ? 'bg-primary' : tone);
        if (tone==='primary') control.classList.add('text-white');
        ui.labeledAction(control,label,icon);
        const footer=app.text('div','','ux-full ux-modal-footer');
        const discard=button('Descartar edición','x',()=>{});
        discard.dataset.workDiscard='1';
        footer.append(discard,control);
        editor.append(footer);
        app.openModal(settings);
        return editor;
    }
    async function changed(row) {
        settings.close();
        app.notice('Cambios guardados.');
        const tasks=[list.load(),loadIndicators()];
        if (state.view==='map') tasks.push(map.refresh());
        if (requestedRecord===row.uuid) tasks.push(open(row.uuid,state.view==='map'));
        await Promise.all(tasks);
    }
    async function edit(row) {
        let location,category,municipality;
        const editor=modal('Editar gestión',fields=>{
            app.field(fields,'title','Asunto','text',row.titulo || '').maxLength=180;
            app.field(fields,'description','Descripción completa','textarea',row.descripcion,true);
            const priorities=Object.fromEntries(row.options.priorities.filter(item=>Number(item.activo) || item.id===row.priority?.codigo).map(item=>[item.id,item.nombre]));
            app.field(fields,'priority','Prioridad','select',row.priority?.codigo,true,priorities);
            app.field(fields,'state','Estado','select',row.estado,true,{abierta:'Abierta',en_atencion:'En atención',correccion:'Solicitar información o corrección'});
            app.field(fields,'reason','Motivo del cambio','textarea');
            location=window.SicratOperationForms.recordLocation(app,fields,row);
        },async data=>{
            if (!category || !municipality) throw new Error('Espera a que carguen los catálogos.');
            if (data.state!==row.estado && ['en_atencion','correccion'].includes(data.state) && !data.reason.trim()) throw new Error('Indica el motivo del cambio de estado.');
            if (data.priority===row.priority?.codigo) delete data.priority;
            await app.api(endpoint(row.uuid),'PUT',{...data,...location.value(),category_id:category.values(),origin_municipality:municipality.values(),version:row.version});
            await changed(row);
        },'Guardar cambios','save');
        settings.addEventListener('close',()=>editor.querySelector('.person-map-section')?.disposeEventLocation?.(),{once:true});
        category=await app.picker(editor,'Categoría','operations/case-categories/'+entity+'?active=1',false,
            row.categoria_uuid ? [{uuid:row.categoria_uuid,label:row.categoria_nombre}] : [],true);
        municipality=await window.SicratOperationForms.provenance(app,editor,row);
    }
    async function assign(row,label) {
        let picker;
        const retained={};
        const editor=modal(label+' responsable',fields=>{
            app.field(fields,'reason','Motivo','textarea','',true);
            const access=app.section(fields,'Acceso conservado por el capturista (opcional)');
            const permissions={ver:'Consultar',comentar:'Agregar seguimiento',editar:'Editar',transferir:'Reasignar',cancelar:'Cancelar'};
            Object.entries(permissions).forEach(([key,name])=>{
                if (app.can(entity+'.'+key)) retained[key]=app.check(access,'retain_'+key,name,key==='ver');
            });
        },async data=>{
            if (!picker?.values()) throw new Error('Selecciona al responsable.');
            await app.api(endpoint(row.uuid,'reassign'),'POST',{reason:data.reason,responsible:picker.values(),
                retained:Object.fromEntries(Object.entries(retained).map(([key,input])=>[key,input.checked ? 1 : 0])),version:row.version});
            await changed(row);
        },label,'user-round');
        picker=await app.personPicker(editor,'Responsable','transferir',false,[],true);
    }
    function operation(row,action,title,field,label,tone='primary') {
        modal(title,fields=>app.field(fields,field,title,'textarea','',true),async data=>{
            if (action==='cancel' && !await window.SicratFeedback.confirm('¿Confirmas la cancelación definitiva del registro '+row.folio+'?',
                {confirm:'Cancelar registro',cancel:'Volver',customClass:{confirmButton:'btn events-danger',cancelButton:'btn'}})) return;
            await app.api(endpoint(row.uuid,action),'POST',{...data,version:row.version});
            await changed(row);
        },label,({cancel:'circle-x',close:'check',comment:'message-circle'})[action],tone);
    }

    const views={};
    async function view(mode) {
        state.view=mode;
        root.dataset.view=mode;
        Object.entries(views).forEach(([key,control])=>control.setAttribute('aria-pressed',String(key===mode)));
        mapRoot.hidden=mode!=='map';
        listRoot.hidden=mode==='map';
        indicatorPanel.hidden=mode==='map';
        if (mode==='map') {
            mobile(true);
            await map.refresh();
        } else {
            map?.close();
            await Promise.all([list.load(),loadIndicators()]);
        }
        persist();
    }
    function readFilters() {
        const filters=Object.fromEntries(['search','requester','state','from','to','priority']
            .filter(key=>form.elements[key]?.value).map(key=>[key,form.elements[key].value.trim()]));
        for (const [key,picker] of Object.entries(chips)) filters[key]=picker.values();
        if (form.elements.unassigned?.checked) filters.responsible='none';
        return filters;
    }
    async function search() {
        app.filters=readFilters();persist();
        const tasks=[list.reset()];
        if (state.view==='map') tasks.push(map.refresh());else tasks.push(loadIndicators());
        await Promise.all(tasks);
    }
    async function start() {
        indicatorPanel.open=!!state.expanded.indicators;
        indicatorPanel.addEventListener('toggle',()=>{state.expanded.indicators=indicatorPanel.open;persist();});
        const data=await api('options');
        const extra=app.node('records-filter-options');
        const controls=ui.accordion(app.text('details','','ux-section records-filter-details'),'Más filtros','list-filter');
        controls.open=!!state.filters.requester || !!state.filters.priority || !!state.filters.category?.length || !!state.filters.type?.length;
        const options=app.text('div','','op-form-fields');
        controls.append(options);extra.append(controls);
        if (data.requester) app.field(options,'requester',cases ? 'Solicitante o persona relacionada' : 'Persona atendida','search');
        if (cases) app.field(options,'priority','Prioridad','select','',false,{'':'Todas',...Object.fromEntries(data.priorities.map(item=>[item.id,item.nombre]))});
        const add=async (key,label,path,multiple=false)=>{
            const saved=state.filters[key]==='none' ? '' : state.filters[key];
            const seeds=(Array.isArray(saved) ? saved : saved ? [saved] : []).map(uuid=>({uuid,label:state.labels?.[uuid] || 'Selección guardada'}));
            chips[key]=await app.picker(options,label,path,multiple,seeds,false,multiple ? 'catalog' : 'select');
            chips[key].select.addEventListener('change',()=>{
                state.labels={...state.labels,...Object.fromEntries(chips[key].chosen)};
            });
        };
        if (cases) await add('category','Categorías','operations/case-categories/'+entity,true);
        if (data.types.length) await add('type','Tipos','operations/records/'+entity+'/options?kind=type',true);
        if (cases) {
            await add('responsible','Responsable','operations/records/'+entity+'/options?kind=responsible');
            app.check(options,'unassigned','Solo registros sin responsable').checked=state.filters.responsible==='none';
            
        } else await add('recorder','Registró','operations/records/'+entity+'/options?kind=recorder');
        for (const [key,value] of Object.entries(state.filters)) {
            if (form.elements[key] && !Array.isArray(value)) form.elements[key].value=value;
        }
        const container=app.node('records-views');
        for (const [key,text,icon] of [['list','Lista','list'],['map','Mapa','map']]) {
            views[key]=button(text,icon,()=>view(key));container.append(views[key]);
        }
        container.append(button('Limpiar filtros','filter-x',async()=>{
            form.reset();
            await Promise.all(Object.values(chips).map(picker=>picker.reset()));
            await search();
        }));
        window.SicratOperationDialogGuard(settings);
        map=window.SicratRecordMap(app,mapRoot,api,()=>app.filters,state.map,persist,open,metrics);
        if (cases) {
            mobile(!state.selected);
            toggle.onclick=()=>mobile(root.dataset.listOpen!=='true');
            detail.append(app.text('p','Selecciona un registro para consultar su atención.','operation-empty'));
        }
        app.filters=state.filters;
        await view(state.view==='map' ? 'map' : 'list');
        if (state.selected && (cases || new URLSearchParams(location.search).has('record'))) {
            try {await open(state.selected,state.view==='map');} catch(error) {selected(null);mobile(true);app.notice(error.message,'error');}
        }
    }
    return {start,search,open,list,refresh:()=>view(state.view || 'list'),
        saved:async result=>{await Promise.all([list.load(),loadIndicators()]);if (result.uuid) await open(result.uuid);}};
};
