'use strict';
(() => {
    const ui = window.SicratPhase3;
    const {Assignment,key,title,button,field,select,search,query} = window.SicratTerritorialAssignment;
    const element = id => document.getElementById(id);
    const status = () => {
        const p = ui.text('p','','ux-help');
        p.setAttribute('role','status');
        return p;
    };
    const reachLabels = {total:'Alcance total',direct:'Directa',indirect:'Indirecta'};
    const colors = {direct:'#006d85',indirect:'#8c4caa',context:'#68758a',unassigned:'#8a5500'};
    const drawOrder = {estado:0,municipio:1,distrito_federal:2,distrito_local:3,seccion:4,zona:5};
    const relationship = row => row.direct ? (row.indirect ? 'Directa e indirecta' : 'Directa') : 'Indirecta';

    async function mountMap(target,path) {
        const mode = select({person:'Por persona',territory:'Por territorio'});
        const reach = select(reachLabels);
        const type = select({'':'Todos los tipos'});
        const level = select({'':'Todos los niveles'});
        const state = select({'':'Todos los estados'});
        const stateField = field('Estado',state);
        const explorerLink = target.closest('dialog').querySelector('[data-structure-territory-link]');
        const stateReference = ui.text('span','','territory-state-name');
        stateReference.hidden=true;
        const term = search('Clave o nombre');
        const vacant = document.createElement('input');
        vacant.type = 'checkbox';
        const vacantField = ui.text('label','Territorios sin responsable','territorial-vacant');
        vacantField.prepend(vacant);
        const selected = ui.text('strong','');
        const form = document.createElement('form');
        form.className = 'territory-controls';
        const submit = ui.text('button','Buscar','btn bg-primary text-white');
        submit.type = 'submit';
        form.append(field('Consulta',mode),field('Alcance',reach),field('Tipo de territorio',type),
            field('Nivel jerárquico',level),stateField,stateReference,field('Buscar',term),submit,vacantField);
        const message = status();
        const canvas = ui.text('div','','territory-canvas');
        canvas.setAttribute('aria-label','Polígonos de responsabilidad territorial');
        const listing = ui.text('ul','','territory-list');
        const detail = ui.text('div','','territory-info');
        detail.setAttribute('aria-live','polite');
        const counts = ui.text('div','','territorial-counts');
        const reachList = ui.text('div');
        const attribution = ui.text('p','','ux-help');
        const historical = ui.text('p','','territory-history');
        historical.hidden=true;
        const legend = ui.text('ul','','territory-legend');
        for (const [style,label] of Object.entries({direct:'Responsabilidad directa',indirect:'Responsabilidad indirecta',unassigned:'Sin responsable'})) {
            const marker = ui.text('span','');
            marker.style.backgroundColor = colors[style];
            const row = ui.text('li',label);
            row.prepend(marker);
            legend.append(row);
        }
        const workspace = ui.text('div','','territory-workspace');
        const mapPane = ui.text('div');
        const listPane = ui.text('div');
        const navigation = ui.text('div','','ux-actions');
        const previous = button('Anterior',()=>loadResults(offset - 25));
        const next = button('Siguiente',()=>loadResults(offset + 25));
        navigation.append(previous,next);
        mapPane.append(canvas,legend,attribution,historical,counts,reachList,detail);
        listPane.append(selected,listing,navigation);
        workspace.append(mapPane,listPane);
        target.classList.add('territory');
        target.replaceChildren(form,message,workspace);
        const get = async (action,filters,signal) => (await ui.request(query(path + action,filters),'GET',null,signal)).data;
        let map, boot = true, closed = false, selection, offset = 0, generation = 0, detailGeneration = 0;
        let catalog, overlay, renderer, drawn = new Map(), browseRows = [], highlighted;
        let request = new AbortController(), detailRequest;
        const boundsOptions = {padding:[20,20],maxZoom:15,animate:false};
        function cleanup() {
            closed = true; generation++; detailGeneration++;
            request.abort(); detailRequest?.abort();
            map?.remove(); target.replaceChildren();
        }
        target.closest('dialog').addEventListener('close',cleanup,{once:true});

        function paint(rows, fit) {
            if (!map || closed) return;
            overlay?.remove();
            const features = rows.filter(item=>item.geometry).sort((a,b)=>
                drawOrder[a.type] - drawOrder[b.type] || Number(!!a.direct) - Number(!!b.direct)
            ).map(item=>({type:'Feature',geometry:item.geometry,properties:item}));
            overlay = L.geoJSON(features,{
                renderer,
                style: ({properties:item}) => {
                    const style = vacant.checked ? 'unassigned' : item.direct ? 'direct' : item.indirect ? 'indirect' : 'context';
                    return {color:colors[style],fillColor:colors[style],fillOpacity:1,opacity:1,
                        weight:key(item) === highlighted ? 4 : 1.4};
                },
                onEachFeature: ({properties:item},layer) => {
                    const label = ui.text('span',title(item));
                    layer.bindTooltip(label);
                    layer.on('click',()=>pickTerritory(item,false));
                }
            }).addTo(map);
            if (fit && overlay.getBounds().isValid()) map.fitBounds(overlay.getBounds(),boundsOptions);
            attribution.textContent = [...new Set(rows.map(item=>item.attribution).filter(Boolean))].join(' · ');
            const periods = [...new Set(rows.map(item=>item.historical).filter(Boolean))];
            historical.hidden=!periods.length;
            historical.textContent=periods.length ? `Cartografía histórica · ${periods.join(' · ')}` : '';
        }

        function clear() {
            detailGeneration++;
            detailRequest?.abort();
            detail.replaceChildren(); counts.replaceChildren(); reachList.replaceChildren();
            drawn.clear(); browseRows = []; highlighted = undefined;
            paint([],false);
        }

        async function pickTerritory(item, fit = false, directoryOffset = 0) {
            const token = ++detailGeneration;
            detailRequest?.abort(); detailRequest=new AbortController();
            highlighted = key(item);
            detail.replaceChildren(ui.text('strong',title(item)),ui.text('p','Consultando responsables…','ux-help'));
            try {
                const response = await get('territory',{type:item.type,ref:item.id,level:level.value,reach:reach.value,
                    limit:25,offset:directoryOffset},detailRequest.signal);
                if (closed || token !== detailGeneration) return;
                const territory = response.territory;
                const relation = drawn.get(key(territory));
                const rows = mode.value === 'person' ? [...drawn.values()] : browseRows.map(row=>key(row) === key(territory) ? territory : row);
                if (rows.length) paint(rows,false);
                if (fit && territory.geometry) map.fitBounds(L.geoJSON(territory.geometry).getBounds(),boundsOptions);
                detail.replaceChildren(ui.text('strong',title(territory)));
                if (relation) detail.append(ui.text('p',`Relación con ${selection.name} · ${relationship(relation)}`));
                if (!territory.geometry) detail.append(ui.text('p','Sin polígono disponible en la cartografía de la elección.','ux-help'));
                if (response.unassigned) detail.append(ui.text('p','Sin responsable directo.'));
                else if (!response.items.length) detail.append(ui.text('p','No hay responsables visibles con estos filtros.'));
                const people = ui.text('ul','','territory-list');
                for (const person of response.items) {
                    const row = ui.text('li');
                    row.append(ui.text('strong',person.name),ui.text('small',
                        [person.code,person.level_name,relationship(person)].filter(Boolean).join(' · '),'ux-help block'));
                    people.append(row);
                }
                detail.append(people);
                if (directoryOffset) detail.append(button('Responsables anteriores',()=>pickTerritory(territory,false,directoryOffset-25)));
                if (response.has_more) detail.append(button('Más responsables',()=>pickTerritory(territory,false,directoryOffset+25)));
            } catch (error) { if (token === detailGeneration) detail.replaceChildren(ui.text('p',error.message,'ux-help')); }
        }

        function showCounts(values) {
            const table = document.createElement('table');
            const heading = table.createTHead().insertRow();
            for (const label of ['Tipo','Directa','Indirecta','Total']) heading.append(ui.text('th',label));
            const body = table.createTBody();
            for (const [name,row] of Object.entries(values)) {
                const line = body.insertRow();
                line.append(ui.text('th',catalog.types[name]),...['direct','indirect','total'].map(col=>ui.text('td',row[col])));
            }
            counts.replaceChildren();
            if (body.rows.length) counts.append(table);
        }

        async function drawPerson() {
            if (!selection || closed) return;
            const token = ++generation;
            request.abort(); request=new AbortController();
            const {signal}=request;
            clear();
            message.textContent = 'Cargando alcance territorial…';
            const filters = {member:selection.id,type:type.value,state:type.value==='zona' || stateField.hidden ? '' : state.value,reach:reach.value,level:level.value,limit:100};
            try {
                const page = await get('reach',filters,signal);
                if (closed || token !== generation) return;
                showCounts(page.counts);
                page.items.forEach(item=>drawn.set(key(item),item));
                let position = 100;
                const total = Object.values(page.counts).reduce((sum,row)=>sum + row[reach.value],0);
                const additional = Array.from({length:Math.max(0,Math.ceil(total/100)-1)},()=>{const nextOffset = position;position += 100;return nextOffset;});
                while (additional.length) {
                    const pages = await Promise.all(additional.splice(0,3).map(offset=>get('reach',{...filters,offset},signal)));
                    if (closed || token !== generation) return;
                    for (const entry of pages) entry.items.forEach(item=>drawn.set(key(item),item));
                }
                const rows = [...drawn.values()];
                paint(rows,true);
                const missing = rows.filter(item=>!item.geometry).length;
                message.textContent = !rows.length ? 'No hay territorios con los filtros seleccionados.'
                    : missing ? `${missing} territorios carecen de polígono en esta elección.` : '';
                if (rows.length) {
                    const summary = document.createElement('details');
                    const items = ui.text('ul','','territory-list');
                    const pages = ui.text('div','','ux-actions');
                    const renderPage = start => {
                        items.replaceChildren();
                        for (const item of rows.slice(start,start + 50)) {
                            const line = ui.text('li');
                            line.append(button(title(item),()=>pickTerritory(item,true)),ui.text('small',relationship(item),'ux-help block'));
                            if (item.via_shared) line.append(ui.text('small',item.via_primary ?
                                'Por equipo principal y coordinación adicional' : 'Por coordinación adicional','coordination-link'));
                            items.append(line);
                        }
                        pages.replaceChildren();
                        if (start) pages.append(button('Territorios anteriores',()=>renderPage(start - 50)));
                        if (rows.length > start + 50) pages.append(button('Más territorios',()=>renderPage(start + 50)));
                    };
                    summary.append(ui.text('summary','Territorios del alcance'),items,pages);
                    reachList.replaceChildren(summary);
                    renderPage(0);
                }
            } catch (error) { if (token === generation) message.textContent = error.message; }
        }

        async function loadResults(start = 0) {
            if (boot || closed) return;
            const token = ++generation;
            request.abort(); request=new AbortController();
            const {signal}=request;
            offset = start;
            listing.replaceChildren();
            navigation.hidden = true;
            message.textContent = 'Buscando…';
            if (mode.value === 'territory') clear();
            const byPerson = mode.value === 'person';
            const territoryType = type.value || 'municipio';
            try {
                const response = await get(byPerson ? 'members' : 'options',{
                    type:byPerson ? '' : territoryType,state:byPerson || territoryType === 'zona' ? '' : state.value,
                    search:term.value,limit:25,offset,unassigned:vacant.checked ? 1 : ''
                },signal);
                if (closed || token !== generation) return;
                message.textContent = response.items.length ? '' : 'No se encontraron resultados.';
                for (const row of response.items) {
                    const entry = ui.text('li');
                    const control = button(byPerson ? row.name : title(row),()=>{
                        if (byPerson) {
                            selection = row;
                            selected.textContent = row.name;
                            reach.value = 'total';
                            drawPerson();
                        } else pickTerritory(row,true);
                    });
                    entry.append(control);
                    if (byPerson) entry.append(ui.text('small',[row.code,row.level_name].filter(Boolean).join(' · '),'ux-help block'));
                    listing.append(entry);
                }
                navigation.hidden = !offset && !response.has_more;
                previous.disabled = !offset;
                next.disabled = !response.has_more;
                if (!byPerson) {
                    browseRows = response.items;
                    paint(browseRows,true);
                }
            } catch (error) { if (token === generation) message.textContent = error.message; }
        }

        function switchMode() {
            const byPerson = mode.value === 'person';
            selection = undefined;
            selected.textContent = '';
            vacant.checked = false;
            vacantField.hidden = byPerson || !catalog.can_unassigned;
            reach.value = 'total';
            type.value = byPerson ? '' : 'municipio';
            type.options[0].disabled = !byPerson;
            state.disabled = false;
            term.value = '';
            clear();
            updateExplorerLink();
            loadResults();
        }
        function updateExplorerLink() {
            if (!explorerLink) return;
            const url=new URL(explorerLink.href);
            url.search='';
            if (state.value) url.searchParams.set('state',state.value);
            if (type.value && type.value!=='zona') url.searchParams.set('type',type.value);
            explorerLink.href=url.href;
        }
        function refresh() {
            updateExplorerLink();
            state.disabled = type.value === 'zona';
            if (mode.value === 'person' && selection) drawPerson();
            else loadResults();
        }

        form.onsubmit = event=>{event.preventDefault();loadResults();};
        mode.onchange = switchMode;
        reach.onchange = level.onchange = ()=>{
            if (mode.value === 'person') refresh();
            else if (highlighted) {
                const item = browseRows.find(row=>key(row) === highlighted);
                if (item) pickTerritory(item);
            }
        };
        type.onchange = state.onchange = vacant.onchange = refresh;
        message.textContent = 'Cargando cartografía…';
        try {
            [catalog] = await Promise.all([get('options',{},request.signal),window.SicratMaps.ready()]);
            if (closed) return;
            type.append(...Object.entries(catalog.types).map(([id,label])=>new Option(label,id)));
            state.append(...catalog.states.map(row=>new Option(row.name,row.code)));
            stateField.hidden=catalog.states.length<2;
            if (catalog.states.length===1) {
                state.value=catalog.states[0].code;
                stateReference.textContent=catalog.states[0].name;
                stateReference.hidden=false;
            }
            if (!catalog.states.length) workspace.before(ui.text('p','No hay estados autorizados para este contexto.','territory-muted'));
            level.append(...catalog.levels.map(row=>new Option(row.name,row.id)));
            map = window.SicratMaps.create(canvas,[23.6345,-102.5528],5);
            const pane = map.createPane('responsibilities');
            pane.classList.add('territorial-polygons');
            renderer = L.canvas({pane:'responsibilities',padding:0.3});
            boot = false;
            switchMode();
        } catch (error) { if (!closed) message.textContent = error.message; }
    }

    function connect(state, reload) {
        const path = () => `structures/${state.id}/territorial/`;
        const memberPath = () => `structures/${state.id}/members/${state.member.id}/territorial`;
        const click = (id,work)=>element(id)?.addEventListener('click',event=>ui.run(work,event.currentTarget));
        const onSubmit = (id,work)=>element(id)?.addEventListener('submit',event=>{
            event.preventDefault();
            ui.run(()=>work(new FormData(event.target)),event.target);
        });
        click('structure-territorial-map-open',()=>{
            const dialog = element('structure-territorial-map');
            dialog.showModal();
            return mountMap(element('territorial-map-content'),path());
        });

        const details = element('structure-territorial-editor');
        const reassignForm = element('territorial-reassign');
        let editor, current, reachOffset = 0, summaryVersion = 0;
        const summary = element('territorial-editor-reach');
        async function openEditor() {
            current = (await ui.request(query(memberPath(),{mode:'editor'}))).data;
            editor = new Assignment(element('territorial-editor-content'),{
                ...current,request:route=>ui.request(route),structure:state.id,canWrite:current.can_write
            });
            if (summary) {
                summaryVersion++;
                summary.open = false;
                summary.hidden = !current.active || !current.can_read;
                element('territorial-editor-reach-results').replaceChildren();
                element('territorial-editor-reach-more').hidden = true;
            }
            element('territorial-editor-title').textContent = `Responsabilidades directas · ${state.member.name}`;
            element('territorial-editor-save').hidden = !current.can_write || (!current.rule.enabled && !current.items.length);
            if (reassignForm) {
                element('territorial-reassign-open').hidden = !current.can_write || !current.items.length;
                reassignForm.hidden = true;
                reassignForm.reset();
            }
            if (!details.open) details.showModal();
        }
        async function loadSummary(reset = false) {
            const version = ++summaryVersion;
            const target = element('territorial-editor-reach-results');
            if (reset) {target.replaceChildren(); reachOffset = 0;}
            const offset = reachOffset;
            const {data} = await ui.request(query(path()+'summary',{member:state.member.id,limit:25,offset}));
            if (version !== summaryVersion || !summary.open) return;
            if (reset && !data.items.length) target.append(ui.text('p','Sin territorios en el alcance.','ux-help'));
            const list = ui.text('ul','','territory-list');
            for (const item of data.items) list.append(ui.text('li',title(item)+' · '+relationship(item)));
            target.append(list);
            element('territorial-editor-reach-more').hidden = !data.has_more;
            reachOffset += 25;
        }
        summary?.addEventListener('toggle',()=>{if (summary.open) ui.run(()=>loadSummary(true));});
        click('territorial-editor-reach-more',()=>loadSummary());
        click('structure-territorial-editor-open',openEditor);
        onSubmit('territorial-editor-form',async ()=>{
            const payload = editor.payload();
            if (payload) await ui.request(memberPath(),'PUT',payload);
            details.close();
            if (payload) {await reload();ui.message('Responsabilidades guardadas.');}
        });
        click('territorial-reassign-open',()=>{
            const items = element('territorial-reassign-items');
            items.replaceChildren(ui.text('legend','Territorios a reasignar'));
            for (const item of current.items) ui.checkbox(items,key(item),title(item));
            reassignForm.hidden = false;
        });
        click('territorial-reassign-find',async ()=>{
            const {data} = await ui.request(query(path() + 'members',{
                mode:'reassign',search:reassignForm.elements.search.value,exclude:state.member.id,limit:100
            }));
            reassignForm.elements.target.replaceChildren(new Option(data.items.length ? 'Seleccionar' : 'Sin integrantes disponibles',''));
            reassignForm.elements.target.append(...data.items.map(row=>new Option([row.code,row.name,row.level_name].filter(Boolean).join(' · '),row.id)));
        });
        onSubmit('territorial-reassign',async values=>{
            const checked = new Set(ui.selected(element('territorial-reassign-items')));
            const items = current.items.filter(item=>checked.has(key(item))).map(({type,id})=>({type,id}));
            if (!items.length) throw new Error('Selecciona los territorios a reasignar.');
            await ui.request(memberPath()+'/reassign','POST',{items,target:values.get('target'),reason:values.get('reason'),revision:current.revision});
            await openEditor();
            ui.message('Responsabilidades reasignadas.');
        });
        onSubmit('territorial-zone-form',async values=>{
            let geometry;
            try {geometry = JSON.parse(values.get('geometry'));}
            catch {throw new Error('El contenido debe ser una geometría GeoJSON válida.');}
            await ui.request(path()+'zones','POST',{name:values.get('name'),code:values.get('code'),geometry});
            element('territorial-zone-form').reset();
            ui.message('Zona registrada. Busca su clave con el tipo Zona personalizada.');
        });

        let historyOffset = 0;
        async function loadHistory(reset = false) {
            const body = element('territorial-history-rows');
            if (reset) {body.replaceChildren();historyOffset = 0;}
            const {data,pagination} = await ui.request(query(path()+'history',{offset:historyOffset,limit:25}));
            const labels = {asignacion:'Asignación',retiro:'Retiro',modificacion:'Modificación',reasignacion:'Reasignación',
                suspension:'Suspensión por baja',reactivacion:'Reactivación'};
            for (const row of data) {
                const card = ui.text('article','','ux-section');
                card.append(ui.text('strong',`${labels[row.accion.slice(12)]} · ${row.integrante}`),
                    ui.text('p',[row.fecha,row.usuario,row.motivo].filter(Boolean).join(' · '),'ux-help'));
                for (const [label,snapshot] of [['Anterior',row.antes],['Nuevo',row.despues]]) {
                    if (!snapshot || (!snapshot.responsable && !snapshot.territorios?.length)) continue;
                    const territories = snapshot.territorios.map(title).join(', ');
                    card.append(ui.text('p',`${label} · ${[snapshot.responsable?.name,territories].filter(Boolean).join(' · ')}`));
                }
                body.append(card);
            }
            if (reset && !data.length) body.append(ui.text('p','Sin movimientos territoriales en tu alcance.','ux-help'));
            element('territorial-history-more').hidden = !pagination.has_more;
            historyOffset += 25;
        }
        click('structure-territorial-history-open',async ()=>{
            await loadHistory(true);
            element('structure-territorial-history').showModal();
        });
        click('territorial-history-more',()=>loadHistory());
    }

    window.SicratTerritorialStructure = {connect};
})();
