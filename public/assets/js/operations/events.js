'use strict';

window.SicratEvents = function (app) {
    const ui = window.SicratUI, feedback = window.SicratFeedback;
    const node = app.node.bind(app), text = app.text.bind(app);
    const root = node('events-workspace'), master = node('operation-filter'), filters = node('events-participant-filter');
    const limit = 25;
    const ns = 'sicrat.events.'+[app.me.id,app.me.process_id].join('.');
    const states = {invitado:'Invitado',confirmado:'Confirmación de participación',asistio:'Asistió',no_asistio:'No asistió',cancelo:'Participación cancelada'};
    const newStates = {invitado:'Invitado',asistio:'Asistió · asistencia comprobada'};
    const path = id => 'operations/eventos/'+id;
    const options = fields => new URLSearchParams(fields);
    const run = work => app.guard(work)();
    const act = (label,icon,work,style = '') => {
        const button = app.button(label,work,style === 'primary');
        if (style && style !== 'primary') button.classList.add(style);
        return ui.labeledAction(button,label,icon);
    };
    const icon = (label,name,work,style = '') => {
        const button = app.button(label,work);
        if (style) button.classList.add(style);
        return ui.action(button,label,name);
    };
    const dates = ui.instantFormatter(root.dataset.timezone);
    const calendar = new Intl.DateTimeFormat('es-MX',{dateStyle:'medium',timeStyle:'short',timeZone:'UTC'});
    const date = value => {
        if (!value) return '—';
        const local = new Date(value.replace(' ','T')+'Z');
        return Number.isNaN(local.getTime()) ? value : calendar.format(local);
    };
    const attendanceDate = entry => entry.asistencia_utc
        ? dates(entry.asistencia_utc)
        : date(entry.asistencia_en);
    const stamp = () => window.SicratSecurity.uuid();
    let state;
    try { state = JSON.parse(sessionStorage.getItem(ns) || '{}'); } catch { state = {}; }
    state = {event:null,master:{},offset:0,participants:{},map:{ids:[],queries:[],except:[]},...state};
    let current, listSeq = 0, selectSeq = 0, partSeq = 0, eventRows = [], eventTypes = [];
    const marked = new Map();
    const save = () => { try { sessionStorage.setItem(ns,JSON.stringify(state)); } catch {} };
    const addOptions = (select,entries) => Object.entries(entries).forEach(([value,label])=>window.SicratPhase3.option(select,value,label));
    const forms = (form,values) => Object.entries(values || {}).forEach(([key,value])=>{ if (form.elements[key]) form.elements[key].value = value; });
    const active = id => current?.uuid === id && state.event === id;
    const visible = (element,value) => { element.hidden = !value; };
    const badge = value => {
        const element = text('span',states[value] || app.label(value),'events-state');
        element.dataset.state = value;
        return element;
    };

    function dialog(title, wide = false) {
        const box = text('dialog','','card p-5 w-full '+(wide ? 'max-w-6xl' : 'max-w-2xl'));
        const header = text('header','','ux-modal-header');
        const heading = text('h6',title);
        heading.id = 'events-dialog-'+(++app.sequence);
        box.setAttribute('aria-labelledby',heading.id);
        const close = text('button','Cerrar','btn');
        close.type = 'button';
        close.dataset.close = 'events';
        let dirty = false, busy = false;
        const dismiss = async () => {
            if (!busy && (!dirty || await feedback.confirm('¿Descartar los cambios pendientes?',{confirm:'Descartar'}))) box.close();
        };
        close.addEventListener('click',app.guard(dismiss));
        box.addEventListener('cancel',event=>{event.preventDefault();run(dismiss);});
        const body = text('div');
        header.append(heading,close); box.append(header,body); root.append(box);
        ui.dialog(box);
        box.showModal();
        box.addEventListener('close',()=>{
            box.querySelectorAll('.person-map-section').forEach(section=>section.disposeEventLocation?.());
            box.remove();
        },{once:true});
        return {box,body,dismiss,close:()=>box.close(),dirty:value=>{dirty=value;},busy:value=>{busy=value;},title:heading};
    }

    function submit(form,label,iconName) {
        const control = text('button',label,'btn bg-primary text-white');
        control.type = 'submit';
        ui.labeledAction(control,label,iconName);
        const footer = text('div','','ux-modal-footer');
        footer.append(control); form.append(footer);
        form.classList.add('ux-modal-form');
        return control;
    }

    function pager(target, page, callback) {
        if (!page.offset && !page.has_more) return;
        const bar = text('nav','','ux-pagination mt-4');
        bar.setAttribute('aria-label','Paginación');
        const back = act('Anterior','chevron-left',()=>callback(page.offset-limit));
        const next = act('Siguiente','chevron-right',()=>callback(page.offset+limit));
        back.disabled = !page.offset; next.disabled = !page.has_more;
        bar.append(back,text('span','Página '+(Math.floor(page.offset/limit)+1)),next);
        target.append(bar);
    }

    function eventTitle(event) {
        const wrap = text('div');
        const choose = text('button',event.titulo,'events-row-title');
        choose.type = 'button'; choose.dataset.selectEvent = event.uuid;
        const compact = text('div','','events-row-compact');
        compact.append(text('span',event.tipo),badge(event.display_state || event.estado));
        wrap.append(choose,text('time',date(event.fecha),'events-row-date'),compact);
        return wrap;
    }

    function chooseRow() {
        node('operation-list').querySelectorAll('tbody tr').forEach(row=>{
            const event = row.querySelector('[data-select-event]')?.dataset.selectEvent;
            row.setAttribute('aria-selected',String(event === state.event));
            row.querySelector('[data-select-event]')?.setAttribute('aria-pressed',String(event === state.event));
        });
    }

    async function loadList(offset = state.offset) {
        const ticket = ++listSeq;
        state.offset = offset;
        state.master = app.filters;
        save();
        const result = await app.api('operations/eventos?'+options({...app.filters,offset,limit}));
        if (ticket !== listSeq) return;
        if (!result.rows.length && offset) return loadList(Math.max(0,offset-limit));
        eventRows = result.rows;
        const target = node('operation-list');
        app.table(target,[['Evento y fecha',eventTitle],['Tipo','tipo'],['Estado',event=>badge(event.display_state || event.estado)]],eventRows,(cell,event)=>{
            cell.append(icon('Ver detalle','eye',()=>app.open(event.uuid)));
            if (app.can('eventos.editar') && event.estado !== 'cancelado') cell.append(icon('Editar evento','pencil',()=>edit(event.uuid)));
        });
        pager(target,result.pagination,loadList);
        chooseRow();
    }

    function toggleList(open) {
        root.dataset.listOpen = String(open);
        node('events-toggle-list').setAttribute('aria-expanded',String(open));
    }

    async function select(id, refresh = false) {
        const newEvent = id !== current?.uuid;
        const ticket = ++selectSeq;
        ++partSeq;
        if (id !== state.event || !refresh) marked.clear();
        state.event = id;
        if (!refresh) {
            const url = new URL(location.href);
            if (url.searchParams.get('event') !== id) url.searchParams.delete('participant');
            url.searchParams.delete('record');
            url.searchParams.set('event',id);
            history.replaceState(null,'',url);
        }
        save();
        chooseRow();
        if (newEvent) {
            current = null;
            visible(node('events-selected'),false);
            visible(node('events-empty'),true);
            node('events-empty').querySelector('p').textContent = 'Consultando evento…';
        }
        let event;
        try { event = await app.api(path(id)); }
        catch (error) {
            if (ticket !== selectSeq) return;
            current = null; state.event = null; save(); chooseRow();
            node('events-empty').querySelector('p').textContent = 'Selecciona un evento para consultar su asistencia.';
            visible(node('events-selected'),false);
            visible(node('events-empty'),true); toggleList(true); throw error;
        }
        if (ticket !== selectSeq) return;
        current = event;
        if (newEvent) {
            toggleList(false);
            filters.reset();
            forms(filters,state.participants[id]?.filters);
        }
        node('events-toggle-list').querySelector('span').textContent = event.evento;
        visible(node('events-empty'),false); visible(node('events-selected'),true);
        renderHeading(event);
        await loadParticipants();
    }

    function indications(summary) {
        const target = node('events-indicators');
        const values = current.control_participantes === 'individual' ? [
            ['Invitaciones y registros',summary.total,'users'],['Asistencias registradas',summary.asistio,'check','green'],
            ['Pendientes de confirmar',summary.invitado,'history','amber'],['Confirmaron participación',summary.confirmado,'clipboard-check'],
            ['Inasistencias',summary.no_asistio,'ban'],['Invitados externos',summary.externos,'user-round'],
            ['Asistencia',summary.porcentaje == null ? '—' : summary.porcentaje+' %','circle-check']
        ] : [];
        if (current.control_participantes === 'agregado' || summary.agregado !== null) values.push(['Conteo agregado',summary.agregado ?? '—','hash']);
        target.replaceChildren(...values.map(([label,value,symbol,tone])=>
            ui.metric(label,typeof value === 'number' ? value.toLocaleString('es-MX') : value,symbol,tone)));
    }

    function renderHeading(event) {
        const header = text('header');
        const line = text('div','','ux-actions');
        line.append(text('h5',event.evento),badge(event.display_state || event.estado));
        header.append(line,text('p',[event.type_name,[date(event.fecha_inicio),event.fecha_fin && date(event.fecha_fin)].filter(Boolean).join(' – '),event.lugar].filter(Boolean).join(' · ')));
        node('events-heading').replaceChildren(header);
        const actions = node('events-actions');
        actions.replaceChildren(act('Consultar mapa','map-pin',()=>window.SicratEventMaps.open(app,api,event)));
        if (event.control_participantes === 'individual') {
            if (event.can_attend) actions.prepend(act('Agregar participantes','user-plus',()=>invite(event),'primary'));
            if (event.can_import) actions.append(act('Importar participantes','upload',()=>window.SicratEventImport(app,api,event)));
            else if (app.can('personas.importar') && Number(event.administrativo)) actions.append(act('Consultar importaciones','history',()=>window.SicratEventImport(app,api,event)));
            if (event.can_attend) actions.append(act('Registrar asistencia','check',()=>bulk(event),'events-confirm'));
            if (app.can('exportaciones.generar')) actions.append(act('Exportar participantes','download',()=>exportParticipants(event)));
        } else if (event.can_attend && event.control_participantes === 'agregado') {
            actions.prepend(act('Registrar conteo','hash',()=>aggregate(event),'primary'));
        }
        visible(node('events-participants'),event.control_participantes === 'individual');
    }

    function checkButton(entry) {
        const input = document.createElement('input');
        input.type = 'checkbox'; input.className = 'form-checkbox'; input.checked = marked.has(entry.uuid);
        input.setAttribute('aria-label','Seleccionar a '+entry.nombre);
        input.addEventListener('change',()=>{if (input.checked) marked.set(entry.uuid,entry); else marked.delete(entry.uuid); renderBulk();});
        return input;
    }

    function eligible(entry) { return ['invitado','confirmado'].includes(entry.estado); }

    function renderBulk() {
        const bar = node('events-bulk');
        visible(bar,current?.can_attend && current.control_participantes === 'individual');
        bar.replaceChildren();
        if (bar.hidden) return;
        bar.append(act('Seleccionar página','list-checks',()=>{
            pageEntries.forEach(entry=>marked.set(entry.uuid,entry));
            node('events-participant-list').querySelectorAll('tbody input[type=checkbox]').forEach(input=>input.checked=true);
            renderBulk();
        }));
        if (marked.size) bar.append(text('span',marked.size+' seleccionados · '+[...marked.values()].filter(eligible).length+' elegibles'),
            act('Limpiar selección','x',()=>{
                marked.clear(); node('events-participant-list').querySelectorAll('tbody input[type=checkbox]').forEach(input=>input.checked=false);
                renderBulk();
            }));
    }

    let pageEntries = [];
    async function loadParticipants(offset = state.participants[state.event]?.offset ?? 0) {
        if (!current) return;
        const event = current;
        const ticket = ++partSeq;
        const values = app.values(filters);
        state.participants[event.uuid] = {filters:values,offset};
        save();
        const list = node('events-participant-list');
        list.setAttribute('aria-busy','true');
        try {
            const data = await app.api(path(event.uuid)+'/participants?'+options({...values,offset,limit}));
            if (ticket !== partSeq || !active(event.uuid)) return;
            indications(data.summary);
            if (event.control_participantes !== 'individual') return;
            if (!data.rows.length && offset) return loadParticipants(Math.max(0,offset-limit));
            pageEntries = data.rows;
            const columns = [['Participante',entry=>{
                const label = text('div',entry.nombre);
                if (entry.nombre_externo) label.append(text('small','Externo','events-row-date'));
                return label;
            }],['Asistencia',entry=>{
                const label = text('div');
                label.append(badge(entry.estado));
                if (entry.fecha_asistencia) label.append(text('small',entry.fecha_asistencia+' · Sin hora','events-row-date'));
                else if (entry.asistencia_en) label.append(text('small',attendanceDate(entry),'events-row-date'));
                return label;
            }]];
            if (event.can_attend) columns.unshift(['Selección',checkButton]);
            app.table(list,columns,pageEntries,(cell,entry)=>{
                cell.append(icon('Consultar participación','eye',()=>participant(event,entry,false)));
                if (event.can_attend && eligible(entry)) cell.append(icon('Confirmar asistencia','check',()=>record(event,entry,'asistio'),'events-confirm'));
                if (event.can_attend) cell.append(icon('Editar participación','pencil',()=>participant(event,entry,true)));
                if (entry.persona_uuid && typeof window.openPerson === 'function') cell.append(icon('Consultar ficha de Persona','contact-round',()=>window.openPerson(entry.persona_uuid)));
            });
            pager(list,data.pagination,loadParticipants);
            renderBulk();
        } finally { if (ticket === partSeq) list.removeAttribute('aria-busy'); }
    }

    async function record(event,entry,state) {
        await app.api(path(event.uuid)+'/attendance','POST',{participant:entry.uuid,expected_state:entry.estado,state});
        marked.delete(entry.uuid);
        if (active(event.uuid)) await loadParticipants();
        app.notice('Asistencia guardada.');
    }

    async function bulk(event) {
        if (!marked.size) { app.notice('Selecciona participantes en la tabla para registrar su asistencia.','info'); return; }
        const records = [...marked.values()];
        const eligibleCount = records.filter(eligible).length;
        if (!eligibleCount) { app.notice('La selección no contiene asistencias pendientes de registrar.','info'); return; }
        if (records.length > 500) throw new Error('Selecciona hasta 500 participantes por operación.');
        if (!await feedback.confirm(`${records.length} seleccionados. ${eligibleCount} elegibles. Aplica el estado Asistió únicamente a participaciones comprobadas.`,{confirm:'Confirmar asistencias'})) return;
        const result = await app.api(path(event.uuid)+'/confirm-attendance','POST',{participants:records.map(entry=>entry.uuid)});
        marked.clear();
        if (active(event.uuid)) await loadParticipants();
        const outcome = dialog('Resultado del registro en bloque');
        outcome.body.append(text('p',`${result.updated} actualizados · ${result.skipped} omitidos · ${result.rejected} rechazados`));
        if (result.issues.length) {
            const failures = text('ul');
            result.issues.forEach(issue=>{
                const entry = records.find(item=>item.uuid===issue.participant);
                failures.append(text('li',(entry?.nombre || 'Participante')+' · '+issue.message));
            });
            outcome.body.append(failures);
        }
    }

    function participant(event,entry,editing) {
        const modal = dialog(editing ? 'Editar participación' : 'Consultar participación');
        app.description(modal.body,{'Participante':entry.nombre,'Participación':entry.nombre_externo ? 'Externa' : 'Persona','Estado':states[entry.estado],
            'Registro de participación':entry.registro_ts ? dates(entry.registro_ts) : date(entry.fecha),
            'Asistencia registrada':attendanceDate(entry),'Último registro por':entry.usuario_registro,'Contacto':entry.contacto_externo});
        if (event.qr_habilitado && event.can_attend) modal.body.append(act('Mostrar QR','qr-code',async()=>{
            const {image} = await app.api(path(event.uuid)+'/participants/'+entry.uuid+'/qr');
            const qr = text('img'); qr.src = image; qr.alt = 'QR de asistencia autorizado'; qr.width = 240;
            modal.body.querySelector('img')?.remove(); modal.body.append(qr);
        }));
        if (!editing) return;
        const form = text('form','','op-form-fields');
        app.field(form,'state','Estado','select',entry.estado,true,states);
        submit(form,'Guardar asistencia','save');
        form.onchange = () => modal.dirty(true);
        form.addEventListener('submit',app.guard(async()=>{
            const {state} = app.values(form);
            if (state === 'cancelo' && !await feedback.confirm('¿Cancelar esta participación?',{confirm:'Cancelar participación',danger:true})) return;
            await record(event,entry,state);
            modal.close();
        }));
        modal.body.append(form);
    }

    async function invite(event) {
        const modal = dialog('Agregar participantes',true);
        const content = text('div');
        const mode = text('form','','op-form-fields');
        const start = app.field(mode,'state','Estado inicial','select','invitado',true,newStates);
        const external = event.can_external ? app.check(mode,'external','Registrar invitado externo') : null;
        const externalFields = text('div','','op-form-fields ux-full');
        const name = app.field(externalFields,'external_name','Nombre del invitado');
        const contact = app.field(externalFields,'external_contact','Contacto opcional');
        name.maxLength = 180; contact.maxLength = 150;
        mode.append(externalFields);
        const add = submit(mode,'Agregar participantes','user-plus');
        modal.body.append(content,mode);
        const selector = window.SicratEventSelection(app,content,{
            availableTitle:'Personas disponibles',
            fields:form=>app.field(form,'search','Nombre o código','search'),
            available:(values,offset)=>app.api(path(event.uuid)+'/candidates?'+options({...values,offset,limit})),
            selected:selection=>app.api(path(event.uuid)+'/selection','POST',selection),
            matches:(person,query)=>normalized(person.nombre+' '+(person.codigo_persona || '')).includes(normalized(query.search)),
            changed:count=>{ add.disabled = !external?.checked && !count; modal.dirty(Boolean(count)||Boolean(external?.checked)); }
        });
        const refreshExternal = () => {
            const on = Boolean(external?.checked);
            externalFields.hidden = !on; content.hidden = on;
            name.disabled = contact.disabled = !on; name.required = on;
            if (!on) { name.value = ''; contact.value = ''; }
            add.disabled = !on && !selector.count();
            modal.dirty(on || Boolean(selector.count()));
        };
        external?.addEventListener('change',refreshExternal);
        let key = stamp();
        refreshExternal();
        mode.addEventListener('submit',app.guard(async()=>{
            modal.busy(true);
            try {
                if (external?.checked) {
                    await app.api(path(event.uuid)+'/attendance','POST',{state:start.value,external_name:name.value,external_contact:contact.value,idempotency:key});
                    key = stamp();
                    app.notice('Invitado externo registrado.');
                } else {
                    const count = selector.count();
                    if (!count) return;
                    if ((count >= 20 || start.value === 'asistio') && !await feedback.confirm(`¿Agregar ${count} participantes con el estado ${newStates[start.value]}?`,{confirm:'Agregar participantes'})) return;
                    const result = await app.api(path(event.uuid)+'/invite','POST',{...selector.state(),expected:count,state:start.value});
                    app.notice(`${result.updated} participantes agregados · ${result.skipped} omitidos.`);
                }
                modal.close();
                if (active(event.uuid)) await loadParticipants();
            } finally { modal.busy(false); }
        }));
        await selector.load();
    }

    function aggregate(event) {
        const modal = dialog('Registrar conteo agregado');
        const form = text('form','','op-form-fields');
        const count = app.field(form,'count','Cantidad de asistentes','number',event.cantidad_asistentes ?? '',true);
        count.min = 0; count.max = 10000000; count.step = 1;
        submit(form,'Guardar conteo','save');
        form.onchange = () => modal.dirty(true);
        form.addEventListener('submit',app.guard(async()=>{
            await app.api(path(event.uuid)+'/attendance','POST',{count:count.value,version:event.version});
            modal.close();
            if (active(event.uuid)) await select(event.uuid,true);
        }));
        modal.body.append(form);
    }

    function exportParticipants(event) {
        const modal = dialog('Exportar participantes');
        const form = text('form','','op-form-fields');
        app.field(form,'format','Formato','select','xlsx',true,{xlsx:'Excel',csv:'CSV',pdf:'PDF'});
        submit(form,'Solicitar exportación','download');
        form.addEventListener('submit',app.guard(async()=>{
            const applied = state.participants[event.uuid]?.filters || {};
            await app.api('exports','POST',{process:app.me.process_id,type:'asistencias',format:form.elements.format.value,
                filters:{event:event.uuid,participant_kind:applied.kind,participant_state:applied.state,participant_search:applied.search}});
            modal.close(); app.notice('Exportación en cola. Consulta Servicios del sistema.');
        }));
        modal.body.append(form);
    }

    async function edit(id) {
        const event = await app.api(path(id));
        if (!event.can_edit || event.estado === 'cancelado') throw new Error('El evento no está disponible para editar.');
        const modal = dialog('Editar evento');
        const form = text('form','','op-form-fields');
        const local = value=>value ? value.replace(' ','T').slice(0,16) : '';
        app.field(form,'title','Nombre','text',event.evento,true).maxLength = 180;
        app.field(form,'place','Lugar','text',event.lugar).maxLength = 255;
        app.field(form,'start','Inicio','datetime-local',local(event.fecha_inicio),true);
        app.field(form,'end','Fin','datetime-local',local(event.fecha_fin));
        app.field(form,'state','Estado','select',event.estado,true,{programado:'Programado',en_curso:'En curso',finalizado:'Finalizado'});
        app.field(form,'description','Descripción','textarea',event.descripcion);
        app.field(form,'notes','Notas','textarea',event.notas).maxLength = 4000;
        const designate = event.can_designate_import
            ? app.check(form,'designate_admin','Autorizar este evento para importaciones administrativas o comunitarias') : null;
        const location = window.SicratEventMaps.location(app,form,event);
        const footer = submit(form,'Guardar cambios','save').parentElement;
        footer.prepend(act('Cancelar edición','x',modal.dismiss));
        footer.prepend(act('Cancelar evento','ban',async()=>{
            if (!await feedback.confirm('¿Cancelar definitivamente este evento?',{confirm:'Cancelar evento',danger:true})) return;
            await saveEvent({state:'cancelado',version:event.version});
        },'events-danger'));
        async function saveEvent(changes) {
            modal.busy(true);
            try {
                await app.api(path(id),'PUT',changes);
                modal.close();
                await loadList();
                if (active(id)) await select(id,true);
                app.notice('Evento actualizado.');
            } finally { modal.busy(false); }
        }
        form.oninput = () => modal.dirty(true);
        let type;
        form.addEventListener('submit',app.guard(()=>saveEvent({...app.values(form),...location.value(),type:type?.values(),designate_admin:Number(Boolean(designate?.checked)),version:event.version})));
        modal.body.append(form);
        type = await app.picker(form,'Tipo de evento','operations/event-types?active=1',false,event.type_uuid ? [{uuid:event.type_uuid,label:event.type_name}] : []);
    }

    function normalized(value) {
        return String(value || '').normalize('NFD').replace(/\p{Diacritic}/gu,'').toLocaleLowerCase('es-MX').trim();
    }

    function matches(event,query) {
        return normalized(event.titulo).includes(normalized(query.search))
            && (!query.state || query.state === (event.display_state || event.estado))
            && (!query.type || eventTypes.find(type=>type.uuid===query.type)?.nombre===event.tipo)
            && (!query.from || event.fecha.slice(0,10)>=query.from)
            && (!query.to || event.fecha.slice(0,10)<=query.to);
    }

    async function loadTypes() {
        eventTypes = [];
        for (let offset=0;;offset+=100) {
            const result = await app.api('operations/event-types?'+options({limit:100,offset}));
            eventTypes.push(...result.rows);
            if (!result.pagination.has_more) break;
        }
        const select = master.elements.type;
        const value = select.value;
        select.replaceChildren();
        addOptions(select,{'':'Todos',...Object.fromEntries(eventTypes.map(type=>[type.uuid,type.nombre]))});
        select.value = value;
    }

    function eventFilters(form) {
        app.field(form,'search','Nombre','search');
        app.field(form,'type','Tipo','select','',false,{'':'Todos',...Object.fromEntries(eventTypes.map(type=>[type.uuid,type.nombre]))});
        app.field(form,'state','Estado','select','',false,{'':'Todos',...Object.fromEntries(app.definition.states.map(value=>[value,app.label(value)]))});
        app.field(form,'from','Desde','date');
        app.field(form,'to','Hasta','date');
    }

    async function types() {
        const modal = dialog('Tipos de evento',true);
        const target = text('div');
        modal.body.append(target);
        let selected;
        const form = text('form','','op-form-fields');
        const title = text('h6','Crear tipo','ux-full'); form.append(title);
        const name = app.field(form,'name','Nombre','text','',true); name.maxLength = 100;
        app.field(form,'description','Descripción','textarea').maxLength = 500;
        app.field(form,'active','Estado','select','1',true,{'1':'Activo','0':'Inactivo'});
        const allow = app.check(form,'allow_import','Autorizar importación para eventos de finalidad administrativa o comunitaria');
        const reset = ()=>{
            selected = null; title.textContent = 'Crear tipo'; form.reset();
            modal.dirty(false);
        };
        const list = app.pager(target,'operations/event-types',[['Tipo','nombre'],['Estado',row=>Number(row.activo) ? 'Activo' : 'Inactivo'],
            ['Eventos visibles','eventos'],['Importación',row=>Number(row.admite_importacion) ? 'Autorizada' : 'Deshabilitada']],(cell,row)=>cell.append(
            icon('Editar tipo','pencil',()=>{
                selected = row; title.textContent = 'Editar tipo';
                forms(form,{name:row.nombre,description:row.descripcion,active:row.activo});
                allow.checked = Boolean(Number(row.admite_importacion));
                modal.dirty(false); name.focus();
            }),
            icon(Number(row.activo) ? 'Desactivar tipo' : 'Activar tipo',Number(row.activo) ? 'ban' : 'check',async()=>{
                await app.api('operations/event-types/'+row.uuid,'PUT',{active:Number(row.activo) ? 0 : 1});
                if (selected?.uuid === row.uuid) reset();
                await Promise.all([list.load(),loadTypes()]);
            })));
        submit(form,'Guardar tipo','save').parentElement.prepend(act('Limpiar formulario','x',reset));
        form.oninput = () => modal.dirty(true);
        form.addEventListener('submit',app.guard(async()=>{
            await app.api('operations/event-types'+(selected ? '/'+selected.uuid : ''),selected ? 'PUT' : 'POST',
                {...app.values(form),allow_import:Number(allow.checked)});
            reset();
            await Promise.all([list.load(),loadTypes(),loadList()]);
            if (current) await select(current.uuid,true);
        }));
        modal.body.append(form);
        await list.load();
    }

    async function start() {
        addOptions(filters.elements.state,states);
        await loadTypes();
        if (app.linkedFilters) {
            state.master=app.linkedFilters;
            state.offset=0;
            state.event=null;
        }
        forms(master,state.master);
        app.filters = app.values(master);
        forms(filters,state.participants[state.event]?.filters);
        filters.addEventListener('submit',app.guard(()=>loadParticipants(0)));
        node('operation-list').addEventListener('click',app.guard(eventClick=>{
            if (eventClick.target.closest('a,button') && !eventClick.target.closest('[data-select-event]')) return;
            const id = eventClick.target.closest('tr')?.querySelector('[data-select-event]')?.dataset.selectEvent;
            if (id) return select(id);
        }));
        node('events-toggle-list').addEventListener('click',()=>{
            toggleList(root.dataset.listOpen !== 'true');
            if (root.dataset.listOpen === 'true') master.elements.search.focus();
        });
        node('events-map-all').addEventListener('click',app.guard(()=>window.SicratEventMaps.open(app,api)));
        const createDialog = node('operation-create-dialog');
        let dirtyCreate = false;
        createDialog.addEventListener('input',()=>{dirtyCreate=true;});
        const discardCreate = async () => {
            if (await feedback.confirm('¿Descartar la edición del nuevo evento?',{confirm:'Descartar'})) createDialog.close();
        };
        createDialog.addEventListener('cancel',event=>{
            if (dirtyCreate) {event.preventDefault();event.stopImmediatePropagation();run(discardCreate);}
        },true);
        createDialog.addEventListener('click',event=>{
            if (dirtyCreate && event.target.closest('[data-close]')) {event.preventDefault();event.stopImmediatePropagation();run(discardCreate);}
        },true);
        createDialog.addEventListener('close',()=>{
            dirtyCreate = false;
            createDialog.querySelectorAll('.person-map-section').forEach(section=>section.disposeEventLocation?.());
        });
        await loadList();
        const query = new URLSearchParams(location.search);
        const event = query.get('event') || query.get('record') || state.event || eventRows[0]?.uuid;
        if (event) await select(event);
        else toggleList(true);
        if (query.get('participant') && current) {
            const result = await app.api(path(current.uuid)+'/participants?'+options({participant:query.get('participant')}));
            if (active(event) && result.rows[0]) participant(current,result.rows[0],false);
        }
    }

    const civilInput = ui.civilInputFormatter(root.dataset.timezone);
    const localNow = () => civilInput(new Date());
    const api = {start,select,edit,types,localNow,button:act,icon,dialog,submit,date,dates,path,pager,eventFilters,matches,
        get mapSelection() {return state.map;},set mapSelection(selection){state.map=selection;save();},
        refresh:async (event,changedState)=>{
            if (changedState) await loadList();
            if (active(event.uuid)) await select(event.uuid,true);
        }};
    api.list = {load:loadList,reset:()=>loadList(0)};
    return api;
};
