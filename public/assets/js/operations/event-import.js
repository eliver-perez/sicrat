'use strict';

window.SicratEventImport = async function (app,events,event) {
    const modal = events.dialog('Importar participantes · '+event.evento,true);
    const body = modal.body;
    const base = events.path(event.uuid)+'/imports';
    const labels = {filled:'Personas completadas',attended:'Asistencias registradas',conflicts:'Conflictos de identidad',read:'Filas leídas',valid:'Filas válidas',existing:'Personas existentes',created:'Personas nuevas',linked:'Nuevas vinculaciones',
        updated:'Participaciones actualizadas',already_linked:'Ya vinculadas',duplicates:'Duplicados omitidos',unresolved:'Pendientes de revisión',
        skipped_review:'Omitidos por decisión',rejected:'Filas rechazadas'};
    const types = {nueva:'Persona nueva',existente:'Coincidencia por código',vinculada:'Ya vinculada',ambigua:'Revisión de identidad',
        insuficiente:'Datos insuficientes',duplicada:'Duplicada en el archivo',invalida:'Fila inválida'};
    let batch = null, timer, disposed = false, view = 0;
    modal.box.addEventListener('close',()=>{ disposed=true; clearTimeout(timer); },{once:true});

    const text = app.text.bind(app);
    const operation = (action,data=null) => app.api(base+'/'+batch+'/'+action,data === null ? 'GET' : 'POST',data);
    const refresh = fn => app.guard(fn)();
    const nextView = ()=>{
        clearTimeout(timer);
        const version = ++view;
        body.replaceChildren();
        return () => !disposed && version === view;
    };
    const btn = events.button;
    const footer = (...items)=>{
        const box = text('div','','ux-modal-footer');
        box.append(...items); body.append(box);
        return box;
    };
    const back = () => btn('Ver lotes','list',open);
    const report = data =>{
        const list = text('div','','events-indicators');
        Object.entries(labels).forEach(([key,label])=>{
            const card = text('dl','','events-indicator');
            card.append(text('dt',label),text('dd',Number(data[key] || 0).toLocaleString('es-MX')));
            list.append(card);
        });
        return list;
    };

    async function multipart(action,form) {
        const response = await fetch(window.SicratPhase3.base+'/api/'+base+'/'+action,{
            method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content},
            body:new FormData(form)
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'No fue posible leer el archivo.');
        return result.data;
    }

    async function open() {
        const valid = nextView();
        modal.dirty(false);
        let pager;
        if (event.can_import) {
            const form = text('form','','op-form-fields');
            const file = app.field(form,'file','Archivo XLSX o CSV','file','',true); file.accept='.xlsx,.csv';
            const sheet = app.field(form,'sheet','Hoja de Excel','select','0',true,{'0':'Primera hoja'});
            const line = app.field(form,'header','Fila del encabezado','number','1',true);
            line.min = 1; line.max = 100;
            const separator = app.field(form,'delimiter','Separador CSV','select',',',true,{',':'Coma',';':'Punto y coma','\t':'Tabulador'});
            const status = text('p','Selecciona el archivo y revisa su encabezado.','ux-full ux-help');
            form.append(status);
            const advance = events.submit(form,'Relacionar columnas','arrow-right');
            sheet.closest('label').hidden = separator.closest('label').hidden = true;
            let request = 0;
            file.addEventListener('change',app.guard(async()=>{
                const selected = ++request;
                const excel = /\.xlsx$/i.test(file.files[0]?.name || '');
                const csv = /\.csv$/i.test(file.files[0]?.name || '');
                sheet.closest('label').hidden = !excel;
                separator.closest('label').hidden = !csv;
                sheet.replaceChildren(new Option('Primera hoja','0'));
                advance.disabled = excel;
                modal.dirty(Boolean(file.files.length));
                if (!excel) return;
                status.textContent = 'Leyendo las hojas del libro…';
                try {
                    const data = await multipart('sheets',form);
                    if (!valid() || selected !== request) return;
                    sheet.replaceChildren(...data.sheets.map((name,index)=>new Option(name,String(index))));
                    advance.disabled = !data.sheets.length;
                    status.textContent = 'Elige la hoja y la fila que contiene los encabezados.';
                } catch (error) {
                    if (valid() && selected === request) status.textContent = error.message;
                    throw error;
                }
            }));
            form.addEventListener('submit',app.guard(async()=>{
                modal.busy(true);
                try {
                    const result = await multipart('upload',form);
                    if (!valid()) return;
                    batch = result.id;
                    modal.dirty(false);
                    mapping(result);
                } finally { modal.busy(false); }
            }));
            body.append(form);
        }
        const batchSection = text('details','','ux-full ux-section');
        window.SicratUI.accordion(batchSection,'Lotes de este evento','history');
        batchSection.open = !event.can_import;
        const list = text('div');
        batchSection.append(list); body.append(batchSection);
        pager = app.pager(list,base,[['Registro',row=>row.registro_utc ? events.dates(row.registro_utc) : events.date(row.f_registro)],['Filas','total'],['Estado',row=>app.label(row.job_state || row.estado)]],
            (cell,row)=>cell.append(events.icon('Consultar lote','eye',async()=>{
                batch=row.id;
                const data=await operation('status');
                if (!valid()) return;
                if (data.state==='cargado') mapping(data);
                else if (['revision','revisado'].includes(data.state)) await review(0);
                else await progress();
            })));
        await pager.load();
    }

    function mapping(data) {
        const valid = nextView();
        const form = text('form','','op-form-fields');
        const columns = {'':'Sin asignar',...Object.fromEntries(data.headers.map((label,index)=>[index,'Columna '+(index+1)+' · '+(label || '(sin título)')]))};
        const controls=[];
        form.append(text('p',data.total+' filas para previsualizar. Relaciona los encabezados con los campos autorizados.','ux-full ux-help'));
        for (const [key,label] of Object.entries(data.fields)) {

            const field = app.field(form,key,label,'select','',false,columns);
            field.insertBefore(field.querySelector('option[value=""]'),field.firstChild);
            controls.push([key,field]);
        }
        const template=window.SicratMapping(form,data,controls);
        events.submit(form,'Previsualizar filas','eye').parentElement.prepend(back());
        form.onchange = () => modal.dirty(true);
        form.addEventListener('submit',app.guard(async()=>{
            const mapping=Object.fromEntries(controls.filter(([,field])=>field.value!=='').map(([key,field])=>[key,field.value]));
            await operation('configure',{mapping,template:template.value.trim(),geography:template.geography()});
            if (valid()) {modal.dirty(false); await review(0);}
        }));
        body.append(form);
    }

    async function review(after) {
        const valid = nextView();
        body.append(text('p','Preparando vista previa…','ux-help'));
        const data = await operation('review',{after});
        if (!valid()) return;
        body.replaceChildren();
        window.SicratGeography.groups(body,input=>operation('geography',input));
        const count = data.total-data.summary.pendiente;
        body.append(text('p',`${count} de ${data.total} filas revisadas · ${data.summary.decision} requieren una decisión`,'events-import-status'));
        const choices = text('form','','ux-inline-form events-import-review');
        const fields = [];
        for (const entry of data.rows) {
            const row = text('fieldset');
            const person = [entry.data.name,entry.data.last_name,entry.data.last_name_2].filter(Boolean).join(' ');
            row.append(text('legend','Fila '+entry.row+(person ? ' · '+person : '')));
            row.append(text('p',types[entry.review.kind] || 'Fila revisada'));
            if (entry.review.level) row.append(text('p','Identidad '+entry.review.level+' · Revisión de formato, sin verificación oficial.'));
            const mapped=Object.entries(entry.data || {}).filter(([key,value])=>value && data.fields?.[key] && !['name','last_name','last_name_2','code'].includes(key));
            if (mapped.length) row.append(text('small',mapped.map(([key,value])=>data.fields[key]+' · '+value).join(' / ')));
            if (entry.data.code) row.append(text('p','Código del archivo · '+entry.data.code));
            if (entry.review.geography) row.append(text('p',entry.review.geography,'ux-help'));
            if (entry.review.message) row.append(text('p',entry.review.message));
            if (entry.review.differences?.length) row.append(text('p','Discrepancias para revisar · '+entry.review.differences.join(', ')));
            if (entry.review.rows?.length) row.append(text('p','Coincidencias en las filas '+entry.review.rows.join(', ')));
            const configurable = !['duplicada','insuficiente','invalida'].includes(entry.review.kind);
            if (configurable) {
                const values = {'':'Revisar más tarde',skip:'Omitir esta fila'};
                if (['nueva','ambigua'].includes(entry.review.kind) && !entry.review.blocked && data.can_create) values.new = 'Crear Persona y vincularla';
                entry.review.matches?.forEach(match=>{
                    if (data.can_fill && entry.review.level==='confirmada') values['fill:'+match.id]='Fusionar campos vacíos · '+match.name;
                    if (match.reasons?.length) row.append(text('small',[match.code,...match.reasons,...match.conflicts].join(' · ')));
                    values[match.id] = 'Vincular · '+[match.name,match.code].filter(Boolean).join(' · ');
                });
                const selected = entry.decision?.action==='fill' ? 'fill:'+entry.decision.person : entry.decision?.person || entry.decision?.action || '';
                const field = app.field(row,'row_'+entry.row,'Decisión','select',selected,false,values);
                fields.push({field,row:entry.row,selected});
            }
            choices.append(row);
        }
        choices.addEventListener('change',()=>modal.dirty(true));
        body.append(choices);
        async function persist(allNew = false) {
            if (allNew) fields.filter(({row})=>data.rows.find(entry=>entry.row===row).review.kind==='nueva').filter(({field})=>[...field.options].some(option=>option.value==='new') && !field.value)
                .forEach(({field})=>field.value='new');
            const rows = fields.filter(({field,selected})=>field.value!==selected).map(item=>({
                row:item.row, action:item.field.value.startsWith('fill:') ? 'fill' : ['new','skip'].includes(item.field.value) ? item.field.value : (item.field.value ? 'existing' : 'pending'),person:item.field.value.replace(/^fill:/,'')
            }));
            if (rows.length) await operation('decide',{rows});
            modal.dirty(false);
        }
        footer(back(),
            ...(fields.some(({field})=>field.querySelector('option[value^="fill:"]')) ? [
                btn('Fusionar confirmadas de esta página','git-merge',async()=>{
                    for (const {field} of fields) {
                        const option=field.querySelector('option[value^="fill:"]');
                        if (option && field.value===option.value.slice(5)) field.value=option.value;
                    }
                    await persist(); await review(after);
                })
            ] : []),
            ...(data.can_create && fields.some(({field})=>field.querySelector('option[value="new"]')) ? [
                btn('Autorizar altas nuevas de esta página','user-plus',async()=>{
                    if (await window.SicratFeedback.confirm('¿Autorizar el alta de las filas nuevas visibles con nombre y apellidos?',{confirm:'Autorizar altas'})) {
                        await persist(true); await review(after);
                    }
                })
            ] : []),
            ...(after ? [btn('Anterior','chevron-left',async()=>{await persist();await review(Math.max(0,after-100));})] : []),
            ...(data.next_after < data.total ? [btn('Guardar y revisar siguiente','chevron-right',async()=>{await persist();await review(data.next_after);},'primary')] : []),
            ...(!data.summary.pendiente ? [btn('Configurar importación','arrow-right',async()=>{await persist();await confirm();},'primary')] : [])
        );
    }

    async function confirm() {
        const valid = nextView();
        const data = await operation('status');
        if (!valid()) return;
        const form = text('form','','op-form-fields');
        const state = app.field(form,'state','Modalidad','select',event.historical ? 'asistio' : 'invitado',true,
            {invitado:'Registrar participantes únicamente',asistio:'Registrar participantes y marcar asistencia'});
        const finalize = app.check(form,'finalize','¿Ya se realizó? Se sugiere finalizar el evento al concluir la importación sin pendientes.');
        const message = text('p',`${data.total} filas revisadas. ${data.summary.decision} pendientes y ${data.summary.invalido} inválidas se incluirán en el informe de incidencias.`,'ux-full events-import-status');
        form.append(message);
        const toggle = () => {
            finalize.disabled = !(data.can_finalize && state.value==='asistio');
            finalize.checked = false;
            finalize.closest('label').hidden = finalize.disabled;
        };
        state.addEventListener('change',toggle); toggle();
        if (event.historical) form.append(text('p','La asistencia se registrará con la fecha del evento y sin hora de llegada.','ux-full ux-help'));
        events.submit(form,'Confirmar importación','upload').parentElement.prepend(btn('Regresar a la revisión','chevron-left',()=>review(0)));
        form.addEventListener('submit',app.guard(async()=>{
            if (!await window.SicratFeedback.confirm('¿Enviar el lote revisado a Servicios del sistema?',{confirm:'Confirmar importación'})) return;
            await operation('confirm',{state:state.value,finalize:Number(finalize.checked && !finalize.disabled)});
            modal.dirty(false); await progress();
        }));
        body.append(form);
    }

    async function progress() {
        const valid = nextView();
        body.append(text('h6','Lote '+batch),text('p','Consultando progreso…','ux-help'));
        const data = await operation('status');
        if (!valid()) return;
        const processed = data.total-data.summary.pendiente-data.summary.decision-data.summary.listo-data.summary.invalido;
        body.replaceChildren(text('h6','Lote '+batch));
        const bar = text('progress','','events-import-progress');
        bar.max = Math.max(1,data.total); bar.value = processed;
        bar.setAttribute('aria-label','Progreso de importación');
        body.append(bar,text('p',`${processed} de ${data.total} filas procesadas · ${app.label(data.job || data.state)}`,'events-import-status'));
        if (data.state==='terminado') {
            await results();
            await events.refresh(event,data.outcome?.closure==='finalizado');
        } else if (['fallido','cancelado'].includes(data.job)) {
            body.append(text('p','El lote puede reanudarse desde la última fila procesada con éxito.','ux-help'));
            footer(back(),...(event.can_import ? [btn('Reanudar lote','refresh-cw',async()=>{await operation('resume',{});await progress();},'primary')] : []));
        } else {
            footer(back(),btn('Actualizar progreso','refresh-cw',progress));
            timer = setTimeout(()=>{if (valid()) refresh(progress);},3000);
        }
    }

    async function results(after=0) {
        const valid = nextView();
        const data = await app.api(base+'/'+batch+'/results?'+new URLSearchParams({after}));
        if (!valid()) return;
        body.append(text('h6','Lote '+batch),report(data.summary));
        if (data.outcome?.closure==='finalizado') body.append(text('p','El evento quedó finalizado.','events-import-status'));
        if (data.outcome?.closure==='requiere_revision') body.append(text('p','La finalización quedó pendiente. Revisa las incidencias y el estado del evento.','events-import-status'));
        const table = text('div');
        app.table(table,[['Fila','row'],['Resultado',row=>app.label(row.state)],['Incidencia',row=>row.message || types[row.kind] || '—']],data.rows);
        body.append(table);
        const arrows = [];
        if (after) arrows.push(btn('Anterior','chevron-left',()=>results(Math.max(0,after-100))));
        if (data.next_after < data.summary.read) arrows.push(btn('Siguiente','chevron-right',()=>results(data.next_after)));
        footer(back(),...arrows,btn('Descargar incidencias','download',()=>download()));
    }

    function download() {
        const file = text('a');
        file.href = window.SicratPhase3.base+'/api/'+base+'/'+batch+'/report';
        file.download = 'incidencias-evento-'+batch+'.csv';
        file.click();
    }

    await open();
};
