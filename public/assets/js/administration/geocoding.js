'use strict';
(() => {
    const get = id => document.getElementById('geocoding-'+id);
    const labels = {
        inmueble:'Inmueble',numero_aproximado:'Número aproximado',calle:'Calle',colonia:'Colonia',localidad:'Localidad',
        municipio:'Municipio',ambigua:'Ambigua',incorrecta:'Incorrecta',sin_resultado:'Sin resultado',error:'Error',
        pendiente:'Pendiente',pausado:'Pausado',completado:'Completado',cancelado:'Cancelado',conciliacion:'Requiere conciliación',
        confirmada:'Confirmada',descartada:'Descartada',revision:'Requiere revisión',verificada:'Verificada',
        disponible:'Disponible',credenciales:'Credenciales sin configurar o rechazadas',deshabilitado:'Deshabilitado',
        espera:'En espera de capacidad',frecuencia:'Límite de frecuencia',cuota:'Cuota agotada',
        proveedor:'Error del proveedor',conexion:'Fallo de conexión',timeout:'Tiempo de espera agotado',
        respuesta:'Respuesta inválida',solicitud:'Petición rechazada',limite_configurado:'Límite configurado insuficiente',
        manual:'Selección manual',gps:'Captura GPS',importacion:'Importación',geocodificacion:'Geocodificación',
        street:'Calle',exterior_number:'Número exterior',neighborhood:'Colonia',locality:'Localidad',municipality:'Municipio',
        state:'Estado',postal_code:'Código postal',country:'País',
    };
    const stateText = key => labels[key] || 'Sin comprobar';
    const text = (...args) => SicratPhase3.text(...args);
    const request = async (...args) => (await SicratPhase3.request(...args)).data;
    const ready = () => !get('organization').value ? '' : 'organizations/'+encodeURIComponent(get('organization').value)+'/geocoding';
    const attributions = [
        ['Powered by Geoapify','https://www.geoapify.com/'],
        ['Search by LocationIQ.com','https://locationiq.com/'],
        ['© OpenStreetMap contributors','https://www.openstreetmap.org/copyright'],
    ];
    let locations = new Map(), selected = new Set(), cleanups = [], viewVersion = 0, loaded = false;
    const clearMaps = () => { cleanups.forEach(close=>close()); cleanups = []; };
    const run = (fn,button) => SicratPhase3.run(fn,button);
    function button(label, icon, work, style = 'btn btn-sm') {
        const control = SicratUI.labeledAction(text('button','',style),label,icon);
        control.type = 'button';
        if (work) control.onclick = () => run(work,control);
        return control;
    }
    function link(label, url) {
        const anchor = text('a',label,'text-primary underline');
        if (url && /^https:\/\//.test(url)) Object.assign(anchor,{href:url,target:'_blank',rel:'noopener noreferrer'});
        return anchor;
    }
    function detail(parent, label, value) {
        const item = text('div');
        item.append(text('dt',label,'ux-help'),text('dd',value ?? 'Sin registro'));
        parent.append(item);
    }
    const date = window.SicratUI.instantFormatter(document.documentElement.dataset.appTimezone,'medium');
    const dates = value => value ? date(value) : 'Sin registro';
    async function configuration() {
        const data = await request('geocoding/configuration');
        const form = get('mode'), providers = get('providers');
        form.elements.mode.value = data.mode;
        form.elements.primary.value = data.primary;
        providers.replaceChildren();
        data.providers.forEach(provider=>{
            const card = text('section','','card ux-module-card');
            card.append(text('h6',provider.label),SicratUI.badge(provider.enabled ? 'Habilitado' : 'Deshabilitado',provider.enabled));
            const facts = text('dl','','ux-form-grid my-3');
            detail(facts,'Prioridad',provider.id===data.primary ? 'Principal' : 'Secundario');
            detail(facts,'Disponibilidad',provider.configured ? stateText(provider.availability) : 'Credenciales sin configurar');
            detail(facts,'Consumo estimado en 24 h',provider.estimated.units+' '+(provider.id==='geoapify'?'créditos':'solicitudes'));
            detail(facts,'Reservado',provider.estimated.reserved);
            detail(facts,'Saldo del proveedor','Sin saldo confirmado');
            detail(facts,'Última consulta',dates(provider.last_request));
            detail(facts,'Última comprobación',dates(provider.last_check));
            detail(facts,'Último error',provider.last_error ? stateText(provider.last_error) : 'Sin registro');
            card.append(facts);
            const limits = text('form','','ux-form-grid');
            for (const [key,label,min,max] of [['daily','Límite en 24 h',1,1000000],['second','Por segundo',1,500],
                ['minute','Por minuto (0 si no aplica)',0,30000],['margin','Margen (%)',0,90]]) {
                const wrapper = text('label',label);
                const input = text('input','','form-input');
                Object.assign(input,{name:key,value:provider[key],type:'number',min,max,required:true});
                wrapper.append(input);
                limits.append(wrapper);
            }
            const controls = text('div','','ux-actions ux-full');
            const save = button('Guardar límites','save',null,'btn btn-sm bg-primary text-white');
            save.type = 'submit';
            controls.append(save,button(provider.enabled?'Deshabilitar':'Habilitar',provider.enabled?'power-off':'power',async ()=>{
                await request('geocoding/configuration','PUT',{provider:provider.id,enabled:provider.enabled?0:1});
                await configuration();
            }),button('Comprobar conexión','plug-zap',async ()=>{
                const check = await request(`geocoding/providers/${provider.id}/check`,'POST',{});
                get('status').textContent = provider.label+' · '+stateText(check.result);
                await configuration();
            }));
            limits.append(controls);
            limits.onsubmit = event => {
                event.preventDefault();
                run(async ()=>{
                    await request('geocoding/configuration','PUT',{provider:provider.id,...Object.fromEntries(new FormData(limits))});
                    await configuration();
                    get('status').textContent = 'Límites guardados.';
                },save);
            };
            const attribution = attributions[provider.id==='geoapify'?0:1];
            card.append(limits,link(...attribution));
            providers.append(card);
        });
    }
    function table(parent, headings) {
        const wrapper = text('div','','overflow-x-auto my-3');
        const table = text('table','','w-full ux-table');
        const heading = table.createTHead().insertRow();
        headings.forEach(label=>heading.append(text('th',label)));
        const body = table.createTBody();
        wrapper.append(table);
        parent.append(wrapper);
        return body;
    }
    function address(value) {
        if (!value) return 'Sin domicilio';
        return ['street','exterior_number','neighborhood','locality','municipality','state','postal_code'].map(key=>value[key]).filter(Boolean).join(' · ');
    }
    const syncStart = () => { get('start').disabled = selected.size===0; };
    function renderLocations() {
        const parent = get('locations');
        parent.replaceChildren();
        if (!locations.size) { parent.append(text('p','No hay ubicaciones autorizadas para esta organización.','ux-help')); return; }
        const body = table(parent,['Seleccionar','Ubicación','Verificación','Acciones']);
        for (const loc of locations.values()) {
            const row = body.insertRow();
            const check = text('input');
            Object.assign(check,{type:'checkbox',checked:selected.has(loc.id)});
            check.setAttribute('aria-label','Seleccionar '+loc.name);
            check.onchange = () => {
                if (check.checked && selected.size>=250) {
                    check.checked = false;
                    get('status').textContent = 'Puedes seleccionar hasta 250 ubicaciones por trabajo.';
                    return;
                }
                if (check.checked) selected.add(loc.id);
                else selected.delete(loc.id);
                syncStart();
            };
            row.insertCell().append(check);
            row.insertCell().append(text('strong',loc.name),text('p',address(loc.address),'ux-help'));
            row.insertCell().append(SicratUI.badge(loc.verification ? stateText(loc.verification) : 'Sin coordenadas',loc.verification==='verificada'));
            row.insertCell().append(button('Revisar','map-pin',()=>review(loc)));
        }
    }
    async function refresh() {
        const base = ready(), version = ++viewVersion;
        if (!base) return;
        const [list,batches] = await Promise.all([request(base+'/locations'),request(base+'/batches')]);
        if (version!==viewVersion || base!==ready()) return;
        locations = new Map(list.map(loc=>[loc.id,loc]));
        selected = new Set([...selected].filter(id=>locations.has(id)));
        renderLocations();
        renderBatches(batches);
        syncStart();
    }
    function renderBatches(rows) {
        const parent = get('batches');
        parent.replaceChildren();
        if (!rows.length) { parent.append(text('p','Todavía no hay trabajos.','ux-help')); return; }
        const body = table(parent,['Solicitud','Estado','Procesadas','Acciones']);
        rows.forEach(batch=>{
            const row = body.insertRow();
            row.insertCell().textContent = dates(batch.created_at);
            row.insertCell().append(SicratUI.badge(stateText(batch.state),batch.state==='completado'));
            row.insertCell().textContent = batch.processed+' de '+batch.unique;
            const progress = button('Ver progreso','list-checks',()=>batchView(batch.id));
            progress.dataset.batch = batch.id;
            row.insertCell().append(progress);
        });
    }
    function dialog(title) {
        clearMaps();
        get('review-title').textContent = title;
        const body = get('review-body');
        body.replaceChildren();
        if (!get('review').open) get('review').showModal();
        return body;
    }
    async function batchView(id) {
        const base = ready();
        const batch = await request(`${base}/batches/${id}`);
        if (base!==ready()) return;
        const body = dialog('Progreso de geocodificación');
        body.append(SicratUI.badge(stateText(batch.state),batch.state==='completado'));
        const metrics = text('div','','ux-module-grid my-3');
        for (const [key,label] of Object.entries({selected:'Seleccionadas',unique:'Consultas únicas',avoided:'Evitadas por deduplicación',
            pending:'Pendientes',processed:'Procesadas',useful:'Útiles',approximate:'Aproximadas',review:'Requieren revisión',
            unmatched:'Sin coincidencia',errors:'Errores'})) {
            metrics.append(SicratUI.metric(label,batch[key],key==='errors' ? 'circle-x' : 'list-checks',key==='errors' && batch[key] ? 'warning' : undefined));
        }
        metrics.append(SicratUI.metric('Consumo estimado',batch.usage.map(row=>row.provider+' · '+row.units+(row.reserved ? ' + '+row.reserved+' reservada' : '')).join(' | ') || '0','coins'));
        body.append(metrics);
        const actions = text('div','','ux-actions');
        const control = async action => {
            if (action==='cancelar' && !await SicratFeedback.confirm('¿Cancelar este trabajo? El proveedor puede cobrar una operación ya enviada.',{confirm:'Cancelar trabajo'})) return;
            await request(`${base}/batches/${id}`,'PUT',{action});
            await batchView(id);
            await refresh();
        };
        actions.append(button('Actualizar progreso','refresh-cw',()=>batchView(id)));
        if (batch.state==='pendiente') {
            actions.append(button('Pausar','pause',()=>control('pausar')));
            if (batch.recoverable) actions.append(button('Recuperar ejecución','rotate-ccw',()=>control('recuperar')));
        }
        if (batch.state==='pausado' || (batch.state==='conciliacion' && batch.can_poll)) actions.append(button('Reanudar','play',()=>control('reanudar')));
        if (batch.state==='conciliacion' && !batch.can_poll) body.append(text('p','El proveedor pudo haber recibido el lote. Revisa el identificador remoto en el servidor antes de reanudar.','ux-help'));
        if (['pendiente','pausado','conciliacion'].includes(batch.state)) actions.append(button('Cancelar trabajo','circle-x',()=>control('cancelar'),'btn btn-sm text-danger'));
        body.append(actions);
        const rows = table(body,['Ubicación','Resultado','Acciones']);
        batch.locations.forEach(result=>{
            const row = rows.insertRow();
            row.insertCell().textContent = result.name;
            row.insertCell().textContent = result.review ? stateText(result.review) : stateText(result.state);
            const loc = locations.get(result.id);
            if (loc) row.insertCell().append(button('Revisar','eye',()=>review(loc,result,batch.id)));
        });
    }
    function review(loc, result, batch) {
        const base = ready();
        const body = dialog(loc.name);
        const facts = text('dl','','ux-form-grid');
        detail(facts,'Dirección original',address(loc.address));
        detail(facts,'Verificación',loc.verification ? stateText(loc.verification) : 'Sin coordenadas');
        if (loc.origin) detail(facts,'Origen del punto',stateText(loc.origin));
        if (loc.provider) detail(facts,'Proveedor del punto guardado',loc.provider);
        if (loc.latitude!=null && loc.longitude!=null) {
            request(`${base}/locations/${loc.id}/territory`).then(({reference,official})=>{
                if (!facts.isConnected) return;
                if (reference) detail(facts,'Contraste municipal de Etapa 6', (reference.inside ? 'Dentro del área simplificada' : 'Revisar límite o referencia')
                    +' · '+reference.code+' · '+reference.version);
                for (const entry of official ?? []) {
                    const labels={municipio:'Municipio geoestadístico',municipio_electoral:'Municipio electoral',
                        distrito_local:'Distrito local',distrito_federal:'Distrito federal',seccion:'Sección electoral'};
                    const result={interior:entry.matches.map(item=>`${item.name} (${item.code})`).join(', '),exterior:'Fuera de la división',
                        limite_ambiguo:'Límite ambiguo',precision_insuficiente:'Precisión insuficiente'};
                    detail(facts,labels[entry.type],`${result[entry.status]} · ${entry.source} · ${entry.version}`);
                }
            }).catch(()=>{});
        }
        body.append(facts);
        const source = loc.source && /^https:\/\//.test(loc.source) ? link('Consultar fuente pública',loc.source) : null;
        if (source) body.append(source);
        if (loc.attribution?.length) body.append(text('p','Atribución del punto guardado','ux-help'),attributionLinks(loc.attribution));
        const stored = SicratMaps.coordinates(loc.latitude,loc.longitude);
        if (stored) cleanups.push(SicratMaps.mount(body,{point:stored,id:'geocoding-saved-map',expandable:true,
            markerTitle:'Ubicación guardada',description:'Ubicación guardada'}));

        const suggestion = result?.suggestion;
        if (suggestion && result.review!=='descartada') {
            const section = text('section','','ux-section');
            section.append(text('h6','Sugerencias'),SicratUI.badge(stateText(suggestion.classification),false));
            suggestion.candidates.forEach((candidate,index)=>{
                const candidateBody = text('details','','my-3');
                SicratUI.accordion(candidateBody,`Sugerencia ${index+1} · ${stateText(candidate.precision)}`,'map-pin');
                candidateBody.open = index===0;
                const info = text('dl','','ux-form-grid');
                detail(info,'Dirección interpretada',candidate.formatted || address(candidate.components));
                detail(info,'Proveedor',result.provider);
                detail(info,'Coincidencias',candidate.matches.map(stateText).join(', ') || 'Sin coincidencias');
                detail(info,'Discrepancias',candidate.differences.map(stateText).join(', ') || 'Sin discrepancias declaradas');
                candidateBody.append(info,attributionLinks(candidate.attribution));
                const point = SicratMaps.coordinates(candidate.latitude,candidate.longitude);
                if (point) cleanups.push(SicratMaps.mount(candidateBody,{point,id:'geocoding-suggestion-'+index,expandable:true,suggested:true,
                    markerTitle:'Sugerencia sin confirmar',description:'Sugerencia sin confirmar'}));
                section.append(candidateBody);
            });
            body.append(section);
        }
        const actions = text('div','','ux-actions my-3');
        const search = async (mode,previous) => {
            const started = await request(base+'/batches','POST',{locations:[loc.id],mode,...(previous ? {previous} : {})});
            await batchView(started.id);
            await refresh();
        };
        actions.append(button('Consultar de nuevo','search',()=>search('configurada')));
        actions.append(button('Seleccionar en mapa','map-pin',()=>manual(loc)));
        if (stored && loc.verification!=='verificada') actions.append(button('Verificar punto guardado','circle-check',()=>verify(loc)));
        if (result?.provider_id && result.current && result.state!=='pendiente') actions.append(button('Consultar alternativo','arrow-right-left',
            ()=>search(result.provider_id==='geoapify'?'locationiq':'geoapify',batch)));
        if (suggestion && result.current && !result.review) {
            const resolve = async action => {
                await request(`${base}/batches/${batch}/locations/${loc.id}`,'PUT',{action});
                await refresh();
                await batchView(batch);
            };
            if (!stored && suggestion.classification==='inmueble') actions.append(button('Confirmar ubicación','check',async ()=>{
                if (await SicratFeedback.confirm('Confirma que la evidencia identifica el inmueble.',{confirm:'Confirmar ubicación'})) await resolve('confirmar');
            },'btn btn-sm bg-primary text-white'));
            actions.append(button('Descartar sugerencia','x',()=>resolve('descartar')));
        }
        if (batch) actions.append(button('Volver al progreso','arrow-left',()=>batchView(batch)));
        body.append(actions);
    }
    function attributionLinks(items) {
        const group = text('p','','ux-help flex gap-2 flex-wrap');
        items.filter(item=>item.label).forEach(item=>group.append(link(item.label,item.url)));
        return group;
    }
    function manual(loc) {
        const base = ready();
        const body = dialog('Ubicación manual · '+loc.name);
        const map = text('div');
        const fields = [text('input'),text('input')];
        fields.forEach(field=>field.type='hidden');
        if (loc.latitude!=null) [fields[0].value,fields[1].value] = [loc.latitude,loc.longitude];
        let origin = 'manual', changed = false, accuracy = null;
        body.append(map);
        cleanups.push(SicratMaps.mount(map,{fields,id:'geocoding-manual-map',markerTitle:'Punto seleccionado',onSource:(source,meters)=>{origin=source; accuracy=meters ?? null; changed=true;}}));
        body.append(button('Guardar punto','save',async ()=>{
            if (!changed || !SicratMaps.coordinates(fields[0].value,fields[1].value)) throw new Error('Selecciona un punto en el mapa.');
            if (loc.latitude!=null && !await SicratFeedback.confirm('¿Sustituir el punto guardado?',{confirm:'Sustituir punto'})) return;
            const updated = await request(`${base}/locations/${loc.id}/point`,'PUT',{latitude:fields[0].value,longitude:fields[1].value,
                origin,accuracy,version:loc.version,coordinate_revision:loc.coordinate_revision,replace:loc.latitude!=null});
            await refresh();
            review(updated);
        },'btn bg-primary text-white'));
    }
    function verify(loc) {
        const base = ready();
        const body = dialog('Verificar ubicación · '+loc.name);
        const label = text('label','Evidencia de la ubicación');
        const evidence = text('textarea','','form-input');
        evidence.maxLength = 300;
        label.append(evidence);
        body.append(label,button('Confirmar verificación','check',async ()=>{
            const updated = await request(`${base}/locations/${loc.id}/verification`,'PUT',{version:loc.version,
                coordinate_revision:loc.coordinate_revision,evidence:evidence.value});
            await refresh();
            review(updated);
        },'btn bg-primary text-white'));
    }
    function initialize(organizations) {
        if (!get('mode')) return;
        const select = get('organization');
        organizations.forEach(org=>SicratPhase3.option(select,org.id,org.organization));
        select.onchange = () => { selected.clear(); syncStart(); run(refresh); };
        const profile = document.getElementById('administration-tab-geocoding');
        profile.addEventListener('click',()=>{
            if (loaded) return;
            run(async ()=>{ await Promise.all([configuration(),refresh()]); loaded = true; });
        });
        get('mode').onsubmit = event => {
            event.preventDefault();
            run(async ()=>{
                await request('geocoding/configuration','PUT',Object.fromEntries(new FormData(event.currentTarget || get('mode'))));
                await configuration();
                get('status').textContent = 'Modalidad guardada.';
            },get('save'));
        };
        SicratUI.labeledAction(get('save'),'Guardar modalidad','save');
        SicratUI.labeledAction(get('start'),'Solicitar búsqueda','search');
        SicratUI.labeledAction(get('refresh'),'Actualizar','refresh-cw');
        SicratUI.labeledAction(get('close'),'Cerrar','x');
        get('refresh').onclick = () => run(refresh,get('refresh'));
        get('start').onclick = () => run(async ()=>{
            const batch = await request(ready()+'/batches','POST',{locations:[...selected]});
            selected.clear();
            await refresh();
            await batchView(batch.id);
        },get('start'));
        get('close').onclick = () => get('review').close();
        get('review').addEventListener('close',clearMaps);
    }
    window.SicratGeocoding = {initialize};
})();
