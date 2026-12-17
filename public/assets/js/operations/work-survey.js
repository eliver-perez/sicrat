'use strict';

window.SicratWorkSurvey = async function (work,target,tabs,showDetail) {
    const {app,row,stored,label,small,metrics,actions,endpoint,confirm,modal,settingsForm,save,refresh} = work;
    const ui = window.SicratUI;
    const active = stored.view==='results' && !row.actions.ver_resultados || stored.view==='map' && !row.actions.ver_resultados
        ? 'captures' : stored.view;
    const selectVersion = app.text('form','','operation-filters');
    const version = app.field(selectVersion,'version','Versión consultada','select',row.uuid,true,{[row.uuid]:'Versión '+row.numero_version+' · '+app.label(row.estado)});
    target.append(selectVersion);
    version.addEventListener('change',app.guard(()=>{
        stored.version=version.value;
        save();
        return refresh();
    }));
    const loadedVersions = await app.api(endpoint(row.uuid,'versions')+'?limit=100');
    if (work.stale()) return;
    for (const entry of loadedVersions.rows) if (entry.uuid!==row.uuid) {
        window.SicratPhase3.option(version,entry.uuid,'Versión '+entry.numero_version+' · '+app.label(entry.estado));
    }
    const summary = app.text('div');
    app.description(summary,{'Inicio de aplicación':work.instant(null,row.inicio),'Fin de aplicación':work.instant(null,row.fin),
        'Privacidad':{identificada:'Administrativa identificada',anonima:'Administrativa anónima',historica:'Histórica con resultados agregados'}[row.privacidad]});
    target.append(summary);
    const group=actions(target);
    const consult=()=> {
        const body=app.text('div');
        app.description(body,{'Versión':row.numero_version,'Descripción':row.descripcion,'Estado':app.label(row.estado),
            'Inicio':row.inicio,'Fin':row.fin});
        const questions=app.text('div');
        body.append(questions);
        app.table(questions,[['Pregunta','title'],['Tipo',item=>questionType(item.type)],['Obligatoria',item=>Number(item.required) ? 'Sí' : 'No']],row.questions);
        modal(row.encuesta,body);
    };
    group.append(label('Consultar encuesta','eye',consult));
    if (showDetail) consult();
    if (row.actions.aplicar) group.append(label('Nueva captura','pencil',()=>window.SicratOperations.answerSurvey(app,row,null,false,work.stale),'primary'));
    if (row.estado==='borrador' && row.actions.crear && !row.responses) group.append(label('Editar borrador','pencil',()=>app.editSurvey(row)));
    if (row.estado==='borrador' && (row.actions.crear || row.actions.publicar)) {
        const button=row.actions.publicar ? 'Publicar encuesta' : 'Solicitar publicación';
        group.append(label(button,'send',async()=>{
            if (!await confirm('¿'+button.toLowerCase()+' con las preguntas de esta versión?',button,'bg-primary text-white')) return;
            await app.api(endpoint(row.uuid,'publish'),'POST',{version:row.version});
            await refresh();
        },'primary'));
    }
    if (row.approval_uuid && app.can('aprobaciones.ver')) group.append(label('Consultar aprobación','check-check',()=>app.approval(row.approval_uuid)));
    if (row.actions.crear && row.estado!=='borrador') group.append(label('Crear nueva versión','copy',async()=>{
        const next=await app.api(endpoint(row.uuid,'version'),'POST',{});
        stored.version=next.uuid; save(); await refresh();
    }));
    if (row.actions.administrar && ['publicada','archivada'].includes(row.estado)) {
        group.append(label('Editar periodo','list-todo',()=>settingsForm('Periodo de aplicación',form=>{
            app.field(form,'start','Inicio','datetime-local',row.inicio?.replace(' ','T') || '');
            app.field(form,'end','Fin','datetime-local',row.fin?.replace(' ','T') || '');
        },values=>app.api(endpoint(row.uuid,'administer'),'POST',{...values,version:row.version}))));
        const archive=row.estado==='publicada';
        const button=archive ? 'Archivar versión' : 'Restablecer aplicación';
        group.append(label(button,archive ? 'archive' : 'rotate-ccw',async()=>{
            if (!await confirm(archive ? '¿Archivar la aplicación y publicar la cobertura disponible?' : '¿Volver a habilitar la aplicación de esta versión?',button)) return;
            await app.api(endpoint(row.uuid,'administer'),'POST',{state:archive ? 'archivada' : 'publicada',version:row.version});
            await refresh();
        },archive ? 'warning' : ''));
    }
    const views=[['captures','Capturas']];
    if (row.actions.ver_resultados) views.push(['results','Resultados'],['map','Mapa']);
    if (app.can('archivos.ver') && row.privacidad==='identificada') views.push(['evidence','Evidencias']);
    const view=tabs(target,views,active,key=>{stored.view=key;save();return refresh();});
    if (active==='map') return window.SicratWorkMap.render(work,view,{ids:[row.uuid]});
    if (active==='evidence') return app.evidence(view,row);
    if (active==='results') return resultView();
    if (row.privacidad!=='identificada') {
        view.append(app.text('p',row.privacidad==='anonima' ? 'Las capturas anónimas se consultan en Resultados cuando existe una publicación.' :
            'Las versiones históricas se consultan mediante publicaciones agregadas.','operation-empty'));
        return;
    }
    const indicators=app.text('div','','events-indicators');
    const form=app.text('form','','operation-filters');
    app.field(form,'search','Nombre de persona','search');
    app.field(form,'state','Estado','select','',false,{'':'Todos',borrador:'Borrador',enviada:'Completada'});
    app.field(form,'from','Desde','date');
    app.field(form,'to','Hasta','date');
    const choices={all:'Todas las versiones',...Object.fromEntries(loadedVersions.rows.map(entry=>[entry.uuid,'Versión '+entry.numero_version]))};
    app.field(form,'version','Versión aplicada','select','all',false,choices);
    const recorder=app.field(form,'recorder','Responsable de captura','select','',false,{'':'Todos'});
    const go=ui.labeledAction(app.text('button','Buscar','btn'),'Buscar','search');go.type='submit';form.append(go);
    const table=app.text('div');
    view.append(indicators,form,table);
    const captureFilters={version:'all',...stored.captureFilters};
    for (const [name,val] of Object.entries(captureFilters)) if (form.elements[name]) form.elements[name].value=val;
    const columns=[['Persona','persona_nombre'],['Fecha',item=>work.instant(item.captura_utc,item.f_aplicacion)],
        ['Versión','numero_version'],['Estado',item=>work.status(item.estado==='enviada' ? 'completada' : item.estado)],['Capturada por','capturista_nombre']];
    const pager=app.pager(table,()=>endpoint(row.uuid,'applications')+'?'+new URLSearchParams({version:'all',...stored.captureFilters}),columns,
        (cell,item)=>{
            cell.append(small('Consultar respuesta','eye',()=>individual(item)));
            if (item.estado==='borrador' && Number(item.es_propia) && item.encuesta_estado==='publicada' && app.can('encuestas.aplicar')) {
                cell.append(small('Continuar borrador','pencil',()=>capture(item,false)));
            }
            if (item.estado==='enviada' && app.can('encuestas.corregir')) cell.append(small('Corregir con historial','pencil',()=>capture(item,true)));
        },(into,items,buttons,result)=>{
            if (work.stale()) return;
            app.table(into,columns,items,buttons);
            const counts=result.indicators || {total:0,completed:0,drafts:0,people:0};
            const entries=[['Capturas',counts.total,'files'],['Completadas',counts.completed,'circle-check','success'],
                ['Borradores',counts.drafts,'pencil'],['Personas únicas',counts.people,'users'],
                ['Versiones disponibles',loadedVersions.rows.length+(loadedVersions.pagination.has_more ? '+' : ''),'layers'],
                ['Finalización',counts.total ? Math.round(counts.completed/counts.total*100)+' %' : '—','hash']];
            if (row.objetivo && stored.captureFilters.version===row.uuid && !stored.captureFilters.from && !stored.captureFilters.to && !stored.captureFilters.search && !stored.captureFilters.recorder) {
                entries.push(['Avance del objetivo',Math.round(100*counts.completed/row.objetivo)+' %','locate-fixed']);
            }
            metrics(indicators,entries);
            const previous=stored.captureFilters.recorder || '';
            recorder.replaceChildren();
            window.SicratPhase3.option(recorder,'','Todos');
            result.recorders.forEach(user=>window.SicratPhase3.option(recorder,user.uuid,user.nombre));
            recorder.value=previous;
            stored.offset=pager.offset(); save();
        },stored.offset);
    form.addEventListener('submit',app.guard(()=>{stored.captureFilters=app.values(form);return pager.reset();}));
    await pager.load();

    async function capture(item,correct) {
        const source=item.version_uuid===row.uuid ? row : await app.api(endpoint(item.version_uuid));
        if (!work.stale()) await window.SicratOperations.answerSurvey(app,source,item.uuid,correct,work.stale);
    }

    async function individual(item) {
        const response=await app.api(endpoint(item.version_uuid,'responses/'+item.uuid));
        if (work.stale()) return;
        const content=app.text('div');
        app.description(content,{'Persona':response.person_name,'Versión':response.version,'Fecha':work.instant(response.utc,response.date),
            'Estado':app.label(response.state==='enviada' ? 'completada' : response.state)});
        const answers=app.text('ul','','work-answer-list');
        for (const question of response.questions) {
            const value=response.answers[question.key];
            const options=Object.fromEntries(question.options.map(option=>[option.value,option.label]));
            const answer=value==null ? 'Sin respuesta' : Array.isArray(value) ? value.map(key=>options[key] || key).join(', ')
                : question.type==='SI_NO' ? value===true || value===1 || value==='1' ? 'Sí' : 'No' : options[value] || String(value);
            const line=app.text('li');
            line.append(app.text('strong',question.title),app.text('p',answer));
            answers.append(line);
        }
        content.append(answers);
        if (response.evidence?.length) {
            const section=ui.accordion(app.text('details','','ux-section'),'Evidencias autorizadas','image');
            for (const file of response.evidence) {
                const link=ui.labeledAction(app.text('a',file.name,'btn'),file.name,'image');
                link.href=window.SicratPhase3.base+'/media/'+file.uuid;
                link.target='_blank'; link.rel='noopener';
                section.append(link);
            }
            content.append(section);
        }
        modal(response.survey,content);
    }

    async function resultView() {
        const toolbar=app.text('form','','operation-filters');
        for (const [name,title] of [['from','Desde'],['to','Hasta']]) app.field(toolbar,name,title,'date',stored.resultFilters[name] || '');
        const submit=ui.labeledAction(app.text('button','Filtrar','btn'),'Filtrar','search');
        submit.type='submit';toolbar.append(submit);
        toolbar.addEventListener('submit',app.guard(()=>{
            stored.resultFilters=app.values(toolbar);save();return refresh();
        }));
        view.append(toolbar,app.text('p','Los filtros incluyen meses completos de la publicación. Cada periodo reúne únicamente capturas completadas.','ux-help'));
        const results=await app.api(endpoint(row.uuid,'results')+'?'+new URLSearchParams(stored.resultFilters));
        if (work.stale()) return;
        const buttons=actions(view);
        if (!results.released && row.actions.administrar && ['publicada','archivada'].includes(row.estado)) {
            buttons.append(label('Publicar resultados','layout-grid',async()=>{
                if (!await confirm('¿Publicar un corte fijo de las capturas disponibles para esta versión?','Publicar resultados','bg-primary text-white')) return;
                await app.api(endpoint(row.uuid,'release'),'POST',{version:row.version});
                await refresh();
            },'primary'));
        }
        if (app.can('exportaciones.generar') && results.periods.length) buttons.append(label('Exportar resultados','download',
            ()=>app.exportDialog(row,stored.resultFilters)));
        if (!results.periods.length) {
            view.append(app.text('p',results.released ? 'El filtro no incluye meses publicados.' :
                'Aún no hay resultados publicados para tu alcance.','operation-empty'));
            return;
        }
        const cards=app.text('div','','events-indicators');
        metrics(cards,[['Capturas completadas publicadas',results.responses,'files'],['Versión',results.version,'layers']]);
        view.append(cards);
        const charts=new Set();
        work.dispose(()=>charts.forEach(chart=>chart.destroy()));
        const plots=[];
        for (const period of results.periods) {
            const section=ui.accordion(app.text('details','','ux-section work-results'),period.from.slice(0,7)+' · '+period.responses+' capturas','list-todo');
            section.open=results.periods.length===1;
            view.append(section);
            for (const question of period.questions) {
                const block=ui.accordion(app.text('details','','ux-section'),question.title,'layout-grid');
                block.open=true;
                const summary=question.answered===null ? 'Conteos reservados' : question.answered+' válidas · '+question.omitted+' omitidas';
                block.append(app.text('p',questionType(question.type)+' · '+summary,'ux-help'));
                if (question.modal_intervals?.length) block.append(app.text('p','Intervalo de mayor frecuencia: '+question.modal_intervals.join(', '),'ux-help'));
                if (question.reserved) block.append(app.text('p','Distribución reservada por tamaño de grupo.','ux-help'));
                else if (question.values.length) {
                    if (question.type==='SELECCION_MULTIPLE') block.append(app.text('p','Cada porcentaje usa las respuestas válidas. La suma puede superar el 100 %.','ux-help'));
                    const chart=app.text('div','','work-chart');
                    block.append(chart);
                    plots.push({element:chart,question});
                    const table=app.text('div');
                    block.append(table);
                    app.table(table,[['Opción o intervalo','label'],['Frecuencia','count'],['Porcentaje',item=>item.percent+' %']],question.values);
                } else if (question.type==='TEXTO' || question.type==='TEXTO_LARGO') {
                    block.append(app.text('p',row.privacidad==='identificada' ? 'El texto se consulta desde las respuestas individuales autorizadas.' :
                        'El texto se contabiliza en forma agregada.','ux-help'));
                }
                section.append(block);
            }
        }
        if (!plots.length) return;
        try {
            const {u:ApexCharts}=await import(app.node('work-workspace').dataset.charts);
            for (const plot of plots) {
                if (work.stale()) return;
                const mode=document.documentElement.getAttribute('data-theme')==='dark' ? 'dark' : 'light';
                const chart=new ApexCharts(plot.element,{theme:{mode},chart:{type:'bar',height:200,background:'transparent',
                    foreColor:mode==='dark' ? '#cbd5e1' : '#475569',toolbar:{show:false},animations:{enabled:false}},
                    colors:[getComputedStyle(document.documentElement).getPropertyValue('--sicrat-primary').trim() || '#0c5a9f'],
                    series:[{name:'Capturas',data:plot.question.values.map(item=>item.count)}],
                    xaxis:{categories:plot.question.values.map(item=>item.label)},
                    plotOptions:{bar:{horizontal:plot.question.type.startsWith('SELECCION'),borderRadius:3}},
                    dataLabels:{enabled:false}});
                charts.add(chart);
                await chart.render();
            }
        } catch (error) {
            if (!work.stale()) app.notice('Las gráficas no pudieron cargarse. Las tablas conservan los resultados.','error');
        }
    }

    function questionType(type) {
        return {TEXTO:'Texto breve',TEXTO_LARGO:'Texto largo',NUMERO:'Número',SI_NO:'Sí / No',
            SELECCION_UNICA:'Una opción',SELECCION_MULTIPLE:'Varias opciones',ESCALA:'Escala',FECHA:'Fecha'}[type];
    }
};
