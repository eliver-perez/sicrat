'use strict';
(() => {
    const base = document.currentScript.dataset.base;
    const node = (tag, text, className) => {
        const element = document.createElement(tag);
        if (text != null) element.textContent = text;
        if (className) element.className = className;
        return element;
    };
    const button = (label, action) => {
        const control = node('button', label, 'btn territory-button');
        control.type = 'button';
        control.addEventListener('click', action);
        return control;
    };
    const field = (label, control) => {
        const wrapper = node('label',label,'territory-field');
        wrapper.append(control);
        return wrapper;
    };
    const option = (value,label) => new Option(label,value);
    const check = (label,initial,action) => {
        const input = node('input');
        input.type = 'checkbox'; input.checked = initial;
        input.addEventListener('change',action);
        return [input,field(label,input)];
    };
    async function api(path, {signal, data} = {}) {
        const options = {credentials:'same-origin',signal};
        if (data) Object.assign(options,{method:'PUT',headers:{'Content-Type':'application/json',
            'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(data)});
        const response = await fetch(base+'api/territory'+path,options);
        const body = await response.json();
        if (!response.ok || !body.success) throw new Error(body.message || 'No fue posible consultar la cartografía.');
        return body.data;
    }
    const params = values => new URLSearchParams(values).toString();

    const divisions = {municipio:'Municipio',estado:'Estado',distrito_federal:'Distrito federal',
        distrito_local:'Distrito local',seccion:'Sección',localidad:'Localidad'};
    const numbered = type => ['distrito_federal','distrito_local','seccion'].includes(type);
    const title = (row,type) => numbered(type) ? `${divisions[type]} ${row.code}` : row.name;
    const palette = ['#159294','#3478c9','#c3488a','#b37322','#6459bf','#4e8839','#bf514a','#2978a5','#8a618c','#5f7b29'];
    const fitOptions = {padding:[22,22],maxZoom:15,animate:false};
    const hash = code => [...code].reduce((value,letter)=>Math.imul(value,31)+letter.charCodeAt(0),0) >>> 0;

    function polygonColors(features) {
        const assigned = new Map();
        const vertices = new Map();
        for (const {geometry,properties:{code}} of features) {
            const adjacent = new Set();
            const touched = new Set();
            const visit = coordinates => {
                if (typeof coordinates[0] !== 'number') {
                    coordinates.forEach(visit);
                    return;
                }
                const key = coordinates.slice(0,2).join(',');
                if (touched.has(key)) return;
                touched.add(key);
                const neighborColors = vertices.get(key);
                if (neighborColors) neighborColors.forEach(color=>adjacent.add(color));
            };
            if (geometry.type !== 'Point') visit(geometry.coordinates);
            const start = hash(code) % palette.length;
            const alternatives = palette.map((_,index)=>(start+index)%palette.length);
            const color = palette[alternatives.find(index=>!adjacent.has(index)) ?? start];
            assigned.set(code,color);
            for (const key of touched) {
                if (!vertices.has(key)) vertices.set(key,new Set());
                vertices.get(key).add(palette.indexOf(color));
            }
        }
        return assigned;
    }

    async function mount(root) {
        const target = root.querySelector('[data-territory-content]');
        const scope = `sicrat:territory:state:${root.dataset.context}`;
        const status = node('p','Consultando estados autorizados…','territory-muted territory-status');
        status.setAttribute('role','status');
        const boot = new AbortController();
        target.append(status);
        let map, state, type, parent, selection, primary, boundary, highlight, colors = new Map();
        let stateRequest, viewportRequest, listRequest, selectionRequest, typing, pagination;
        let stateView, boundaryCredits, mainCredits, parentCredits, fitState;
        let resumed = false;
        const cancel = () => {
            clearTimeout(typing);
            for (const request of [boot,stateRequest,viewportRequest,listRequest,selectionRequest]) request?.abort();
        };
        window.addEventListener('pagehide',event=>{
            cancel();
            if (!event.persisted) map?.remove();
        });
        window.addEventListener('pageshow',event=>{if (event.persisted) location.reload();});

        let catalog;
        try { catalog = await api('',{signal:boot.signal}); }
        catch (error) { if (!boot.signal.aborted) status.textContent=error.message; return; }
        if (!catalog.states.length) {
            status.textContent='No hay estados autorizados para este contexto.';
            return;
        }

        const stateSelect = node('select'), divisionSelect = node('select');
        stateSelect.name='territory-state'; divisionSelect.name='territory-type';
        const stateField = field('Estado',stateSelect);
        stateField.hidden = catalog.states.length === 1;
        stateSelect.replaceChildren(...catalog.states.map(row=>option(row.code,row.name)));
        const controls = node('div',null,'territory-controls territory-explorer-controls');
        controls.append(stateField,field('División territorial',divisionSelect));
        const trail = node('nav',null,'territory-trail');
        trail.setAttribute('aria-label','Ruta territorial');
        const historyNote = node('p',null,'territory-history');
        historyNote.hidden=true;

        const workspace = node('div',null,'territory-workspace');
        const mapPane = node('div',null,'territory-map-pane');
        const canvas = node('div',null,'territory-canvas');
        canvas.setAttribute('aria-label','Mapa de Territorio');
        const opacity = node('input');
        Object.assign(opacity,{type:'range',min:'8',max:'70',value:'36'});
        const [labels,labelField] = check('Etiquetas',false,refreshLabels);
        const center = button('Centrar mapa',()=>fit(parent ? boundary : highlight ?? boundary ?? primary));
        const fullscreen = button('Pantalla completa',async ()=>{
            try {
                if (document.fullscreenElement) await document.exitFullscreen();
                else await mapPane.requestFullscreen();
            } catch { status.textContent='No fue posible abrir el mapa en pantalla completa.'; }
        });
        fullscreen.hidden = !document.fullscreenEnabled;
        const appearance = node('div',null,'territory-actions territory-map-controls');
        appearance.append(labelField,field('Opacidad',opacity),center,fullscreen);
        const credits = node('p',null,'territory-muted territory-credits');
        mapPane.append(canvas,appearance,credits);

        const aside = node('aside',null,'territory-results');
        const details = node('div',null,'territory-info');
        details.setAttribute('aria-live','polite');
        const listTitle = node('h2');
        const search = node('input');
        Object.assign(search,{type:'search',placeholder:'Nombre o clave oficial',maxLength:60});
        const searchField = field('Buscar',search);
        const list = node('ul',null,'territory-list');
        list.setAttribute('aria-label','Resultados territoriales');
        const listStatus = node('p',null,'territory-muted');
        listStatus.setAttribute('role','status');
        const pages = node('div',null,'territory-actions territory-pages');
        const previous = button('Anterior',()=>loadList(Math.max(0,pagination.offset-pagination.limit)));
        const next = button('Siguiente',()=>loadList(pagination.offset+pagination.limit));
        pages.append(previous,next);
        aside.append(details,listTitle,searchField,listStatus,list,pages);
        workspace.append(mapPane,aside);
        target.replaceChildren(controls,trail,historyNote,status,workspace);

        const snapshot = () => ({center:map.getCenter(),zoom:map.getZoom()});
        const restore = view => map.setView(view.center,view.zoom,{animate:false});
        const current = () => ({state:state.code,type,...(parent ? {parent_type:parent.type,parent_code:parent.code} : {})});
        const layer = (query,signal) => api('/layer?'+params(query),{signal});

        function fit(layer) {
            if (layer?.getBounds().isValid()) map.fitBounds(layer.getBounds(),fitOptions);
        }

        function updateTrail() {
            const stateLabel = type==='estado' && !selection ? node('span',state.name) : button(state.name,()=>{
                const view = parent?.stateView ?? stateView;
                parent=null;
                chooseDivision('estado',view);
            });
            trail.replaceChildren(stateLabel);
            if (parent) trail.append(node('span','/'),selection ? button(parent.name,backToParent) : node('span',parent.name));
            if (selection && type!=='estado') trail.append(node('span','/'),node('span',selection.name));
        }

        function updateCredits() {
            const sources = [...new Map([mainCredits,boundaryCredits,parentCredits].filter(Boolean)
                .map(data=>[data.attribution,data])).values()];
            credits.replaceChildren();
            for (const data of sources) {
                if (credits.childNodes.length) credits.append(document.createTextNode(' · '));
                const link = node('a',data.attribution);
                const url = new URL(data.reference,location.href);
                if (url.protocol==='https:' || url.protocol==='http:') link.href=url.href;
                link.target='_blank'; link.rel='noopener';
                credits.append(link);
            }
            const historical = [...new Set([state.divisions[type]?.historical,...sources.map(data=>data.historical)].filter(Boolean))];
            historyNote.hidden = !historical.length;
            historyNote.textContent = historical.length ? `Cartografía histórica · ${historical.join(' · ')}` : '';
        }

        function refreshLabels() {
            primary?.eachLayer(shape=>{
                shape.unbindTooltip();
                if (!labels.checked || map.getZoom() < (type==='seccion' || type==='localidad' ? 11 : 6)) return;
                const row = shape.feature.properties;
                shape.bindTooltip(node('span',numbered(type) ? row.code : row.name),
                    {permanent:true,direction:'center',className:'territory-code'});
            });
        }

        function style(feature) {
            const selected = feature.properties.code === selection?.code;
            return {color:selected ? '#92400e' : '#344b5e',weight:selected ? 2.5 : 1.15,
                fillColor:selected ? '#f59e0b' : colors.get(feature.properties.code) ?? palette[0],
                fillOpacity:Math.min(.85,Number(opacity.value)/100+(selected ? .20 : 0))};
        }

        function paint(collection) {
            primary?.remove();
            colors = polygonColors(collection.features);
            primary = L.geoJSON(collection,{
                style,
                pointToLayer:(feature,point)=>L.circleMarker(point,{radius:4,...style(feature)}),
                onEachFeature(feature,shape) {
                    shape.on('click',event=>{
                        L.DomEvent.stopPropagation(event);
                        selectArea(feature.properties);
                    });
                }
            }).addTo(map);
            if (parent) boundary?.bringToFront();
            highlight?.bringToFront();
            refreshLabels();
        }

        async function loadViewport() {
            if (!resumed) return;
            viewportRequest?.abort();
            viewportRequest=new AbortController();
            const {signal}=viewportRequest;
            const dense = type==='seccion' || type==='localidad';
            const closely = parent && parent.count <= 450;
            if (dense && !closely && map.getZoom() < (type==='seccion' ? 10 : 12)) {
                primary?.remove(); primary=null;
                status.textContent='Acerca el mapa para ver esta división o busca un territorio.';
                return;
            }
            const bounds=map.getBounds().pad(.1);
            const bbox = [Math.max(-180,bounds.getWest()),Math.max(-90,bounds.getSouth()),
                Math.min(180,bounds.getEast()),Math.min(90,bounds.getNorth())].map(value=>value.toFixed(5)).join(',');
            try {
                const collection=await layer({...current(),...(dense && !closely ? {bbox} : {})},signal);
                if (signal.aborted) return;
                mainCredits=collection.metadata;
                paint(collection);
                if (type==='estado' && fitState) { fit(primary); stateView=snapshot(); fitState=false; }
                updateCredits();
                status.textContent=collection.truncated ? 'Acerca el mapa para ver todos los territorios de la zona.' : '';
            } catch (error) { if (!signal.aborted) status.textContent=error.message; }
        }

        async function loadList(offset=0) {
            listRequest?.abort();
            listRequest=new AbortController();
            const {signal}=listRequest;
            list.replaceChildren();
            pages.hidden=true;
            listStatus.textContent='Buscando…';
            const term=search.value.trim();
            try {
                const result=await layer({...current(),mode:'list',offset,limit:30,...(term ? {search:term} : {})},signal);
                if (signal.aborted) return;
                pagination=result.pagination;
                for (const row of result.areas) {
                    const item=node('li');
                    const action=button(title(row,type),()=>selectArea(row));
                    if (row.code===selection?.code) action.setAttribute('aria-current','true');
                    item.append(action); list.append(item);
                }
                listStatus.textContent=result.areas.length ? '' : 'No hay coincidencias.';
                pages.hidden=!offset && !pagination.has_more;
                previous.disabled=!offset;
                next.disabled=!pagination.has_more;
            } catch (error) { if (!signal.aborted) listStatus.textContent=error.message; }
        }

        function showDetails(data) {
            const facts=node('dl');
            const add=(key,value)=>facts.append(node('dt',key),node('dd',value));
            add('Estado',state.name);
            for (const row of data.relations ?? []) {
                const label=row.type==='municipio_electoral' ? 'Municipio' : divisions[row.type];
                add(label,row.type==='municipio_electoral' ? row.name : row.code);
            }
            if (data.sections != null) add('Secciones',data.sections.toLocaleString('es-MX'));
            if (data.municipalities?.length) add('Municipios',data.municipalities.join(', '));
            details.replaceChildren(node('h2',selection.name),facts);
            if (data.sections) details.append(button('Ver secciones',()=>{
                parent={type,code:selection.code,name:selection.name,count:data.sections,
                    geometry:selection.geometry,credits:selection.credits,view:snapshot(),stateView};
                chooseDivision('seccion',parent.view);
            }));
        }

        async function selectArea(row, zoom=true, known=null) {
            selectionRequest?.abort();
            selectionRequest=new AbortController();
            const {signal}=selectionRequest;
            const query={...current(),code:row.code};
            selection={code:row.code,name:title(row,type)};
            details.replaceChildren(node('h2',selection.name));
            highlight?.remove(); highlight=null;
            primary?.setStyle(style);
            updateTrail();
            for (const action of list.querySelectorAll('button')) {
                if (action.textContent===selection.name) action.setAttribute('aria-current','true');
                else action.removeAttribute('aria-current');
            }
            if (!known) primary?.eachLayer(shape=>{
                if (shape.feature.properties.code===row.code) known={features:[shape.feature],metadata:mainCredits};
            });
            try {
                const [data,shape]=await Promise.all([layer({...query,mode:'info'},signal),
                    known ? Promise.resolve(known) : layer({...query,mode:'detail'},signal)]);
                if (signal.aborted) return;
                selection.geometry=shape.features[0];
                selection.credits=shape.metadata;
                if (selection.geometry) {
                    highlight=L.geoJSON(selection.geometry,{interactive:false,style:feature=>({...style(feature),fillOpacity:0}),
                        pointToLayer:(feature,point)=>L.circleMarker(point,{radius:7,...style(feature)})}).addTo(map);
                    if (zoom) fit(highlight);
                }
                showDetails(data);
            } catch (error) { if (!signal.aborted) details.append(node('p',error.message,'territory-muted')); }
        }

        function backToParent() {
            const previous=parent;
            parent=null;
            chooseDivision(previous.type,previous.view,{code:previous.code,name:previous.name},previous.geometry && {
                features:[previous.geometry],metadata:previous.credits
            });
        }

        async function chooseDivision(nextType,view=null,selected=null,known=null) {
            clearTimeout(typing);
            for (const request of [stateRequest,viewportRequest,listRequest,selectionRequest]) request?.abort();
            stateRequest=new AbortController();
            const {signal}=stateRequest;
            resumed=false;
            fitState=nextType==='estado' && !view;
            type=divisionSelect.value=nextType;
            for (const overlay of [primary,boundary,highlight]) overlay?.remove();
            primary=boundary=highlight=selection=null;
            mainCredits=boundaryCredits=parentCredits=null;
            details.replaceChildren(); list.replaceChildren();
            updateTrail();
            updateCredits();
            const available=Boolean(state.divisions[type]);
            workspace.hidden=!available;
            if (!available) {
                status.textContent='No hay cartografía disponible para este estado.';
                return;
            }
            listTitle.textContent=parent ? `${parent.count.toLocaleString('es-MX')} secciones` : catalog.types[type];
            searchField.hidden=type==='estado';
            search.placeholder=numbered(type) ? 'Número oficial' : 'Nombre o clave oficial';
            search.value='';
            status.textContent='Consultando cartografía…';
            try {
                if (!map) {
                    await window.SicratMaps.ready();
                    if (signal.aborted) return;
                    map=window.SicratMaps.create(canvas,[23.6345,-102.5528],5,{preferCanvas:true});
                    map.on('moveend',()=>{
                        if (type==='localidad' || type==='seccion' && (!parent || parent.count>450)) loadViewport();
                        else refreshLabels();
                    });
                }
                map.invalidateSize({animate:false});
                // El contorno de sección filtrada proviene del distrito o municipio seleccionado.
                if (parent?.geometry) {
                    boundary=L.geoJSON(parent.geometry,{interactive:false,style:{color:'#873c11',weight:2.5,fill:false}}).addTo(map);
                    parentCredits=parent.credits;
                } else if (type!=='estado' && state.divisions.estado && (!view || type==='seccion' || type==='localidad')) {
                    const extent=await layer({state:state.code,type:'estado'},signal);
                    if (signal.aborted) return;
                    boundary=L.geoJSON(extent,{interactive:false,style:{color:'#52677c',weight:1.3,fill:false}}).addTo(map);
                    boundaryCredits=extent.metadata;
                }
                if (view) restore(view);
                else if (boundary) { fit(boundary); if (!parent) stateView=snapshot(); }
                resumed=true;
                updateCredits();
                if (type!=='estado') loadList();
                else {pages.hidden=true; listStatus.textContent='';}
                loadViewport();
                if (selected) selectArea(selected,false,known);
            } catch (error) { if (!signal.aborted) status.textContent=error.message; }
        }

        function chooseState(code,requested) {
            state=catalog.states.find(row=>row.code===code);
            stateSelect.value=state.code;
            if (catalog.states.length>1) {
                try { localStorage.setItem(scope,state.code); } catch {}
            }
            parent=null; stateView=null;
            const options=Object.entries(catalog.types).map(([key,label])=>{
                const entry=option(key,state.divisions[key] ? label : `${label} · No disponible`);
                entry.disabled=!state.divisions[key];
                return entry;
            });
            divisionSelect.replaceChildren(...options);
            divisionSelect.disabled=options.every(entry=>entry.disabled);
            chooseDivision(state.divisions[requested] ? requested : options.find(entry=>!entry.disabled)?.value ?? 'estado');
        }

        stateSelect.onchange=()=>chooseState(stateSelect.value);
        divisionSelect.onchange=()=>{
            parent=null;
            chooseDivision(divisionSelect.value,stateView);
        };
        opacity.oninput=()=>primary?.setStyle(style);
        search.oninput=()=>{
            clearTimeout(typing);
            listRequest?.abort();
            typing=setTimeout(()=>loadList(),220);
        };
        let saved;
        try { saved=localStorage.getItem(scope); } catch {}
        const entry=new URLSearchParams(location.search);
        const initial=[entry.get('state'),saved].find(code=>catalog.states.some(row=>row.code===code));
        chooseState(initial ?? catalog.states[0].code,entry.get('type'));
    }

    window.SicratTerritory = {api,params,start() {
        const target=document.querySelector('[data-territory-explorer]');
        if (target) mount(target);
    }};
})();
