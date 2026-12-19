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
    const simplify = text => text.toLowerCase().normalize('NFD').replace(/\p{Diacritic}/gu,'');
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
    const choice = (state,release,type) => ({state,source:release.source,version:release.version,type});
    const identity = release => `${release.source}/${release.version}`;
    const grids = ['municipio','municipio_electoral','distrito_local','distrito_federal','seccion','localidad','estado'];
    const numbered = type => ['distrito_local','distrito_federal','seccion'].includes(type);
    const dense = type => type==='seccion' || type==='localidad';
    const alphabetical = new Intl.Collator('es-MX',{sensitivity:'base'}).compare;
    const numerical = new Intl.Collator('es-MX',{numeric:true}).compare;
    const name = (row,type) => type==='seccion' ? `Sección ${row.code}`
        : type==='distrito_local' ? `Distrito local ${row.code}`
        : type==='distrito_federal' ? `Distrito federal ${row.code}` : row.name;
    const releaseStatus = release => release.status==='histórica' ? 'Histórica' : 'Vigente';
    const labelZoom = {estado:5,municipio:8,municipio_electoral:8,distrito_local:9,distrito_federal:8,seccion:13,localidad:13};
    const colors = ['#0e7490','#d18413','#8857b2'];

    function mount(target, context = {}) {
        let restored = context.restored;
        delete context.restored;
        let map, state, release, types, entities, primary, outline, detailFeature, viewRequest, changeRequest, detailRequest;
        let disposed = false, page = 0, view = [], records = new Map(), revision = 0, selected = new Set();
        const secondary = new Map();
        const selectState = node('select'), selectType = node('select'), selectVersion = node('select');
        selectState.name='territory-state'; selectType.name='territory-type'; selectVersion.name='territory-version';
        const search = node('input'); search.type = 'search'; search.placeholder = 'Clave o nombre oficial';
        const opacity = node('input'); Object.assign(opacity,{type:'range',min:'5',max:'85',value:'34'});
        const canvas = node('div',null,'territory-canvas'); canvas.setAttribute('aria-label','Mapa de cartografía territorial');
        const workspace = node('div',null,'territory-workspace');
        const settings = node('div',null,'territory-controls');
        const pane = node('div',null,'territory-map-pane');
        const table = node('div',null,'territory-results');
        const list = node('ul',null,'territory-list'); list.setAttribute('aria-label','Resultados de búsqueda territorial');
        const chips = node('ul',null,'territory-chips'); chips.setAttribute('aria-label','Selección territorial');
        const status = node('p',null,'territory-muted'); status.setAttribute('role','status');
        const total = node('strong'); total.setAttribute('aria-live','polite');
        const legal = node('p',null,'territory-muted');
        const info = node('div',null,'territory-info'); info.setAttribute('aria-live','polite');
        const layers = node('fieldset',null,'territory-overlays');
        const layerLegend = node('legend','Capas complementarias');
        const legend = node('ul',null,'territory-legend');
        const contextNote = context.statistics ? node('p','Consulta cartográfica. Los intervalos publicados se muestran en su mapa municipal.','territory-muted') : null;
        const [labels,labelField] = check('Etiquetas',false,refreshLabels);
        const [visible,visibleField] = check('Capa principal',true,draw);
        const nav = node('div',null,'territory-actions');
        const previous = button('Anterior',()=>{page--; renderList();});
        const next = button('Siguiente',()=>{page++; renderList();});
        const pageLabel = node('span');
        const all = button('Seleccionar todos',()=>{for (const row of view) selected.add(row.code); synchronize();});
        const clear = button('Limpiar',()=>{
            selected.clear(); detailRequest?.abort(); info.replaceChildren(); delete info.dataset.code;
            if (detailFeature) { detailFeature=null; draw(); }
            synchronize();
        });
        const entityFit = button('Centrar entidad',fitEntity);
        const selectedFit = button('Centrar selección',fitSelected);
        const reset = button('Restablecer vista',()=>{labels.checked=false; visible.checked=true; opacity.value='34'; secondary.clear();
            renderOverlays(); fitEntity(); loadViewport();});
        const fullscreen = button('Pantalla completa',async ()=>{
            try { if (document.fullscreenElement) await document.exitFullscreen(); else await pane.requestFullscreen(); }
            catch { status.textContent='La pantalla completa no está disponible en este navegador.'; }
        });
        fullscreen.hidden = !document.fullscreenEnabled;
        nav.append(previous,pageLabel,next);
        settings.append(field('Entidad federativa',selectState),field('Versión territorial',selectVersion),field('División territorial',selectType));
        const selection = node('div',null,'territory-actions'); selection.append(all,clear,total);
        table.append(field('Buscar territorios',search),selection,list,nav,chips);
        const mapActions = node('div',null,'territory-actions'); mapActions.append(entityFit,selectedFit,reset,fullscreen);
        const appearance = node('div',null,'territory-actions'); appearance.append(visibleField,labelField,field('Opacidad',opacity));
        pane.append(mapActions,canvas,appearance,info,legend,layers,legal);
        workspace.append(pane,table);
        target.classList.add('territory');
        target.append(settings,status,workspace);
        if (contextNote) target.append(contextNote);
        selectState.onchange = () => configure();
        selectType.onchange = () => startLayer();
        selectVersion.onchange = () => configureTypes();
        search.oninput = () => {page=0; renderList();};
        opacity.oninput = () => primary?.setStyle(style);
        const overlays = new Map();
        let currentFeatures = [];

        function configure() {
            state = entities.find(entity=>entity.code===selectState.value);
            if (!state) return;
            const versions = state.versions;
            selectVersion.replaceChildren(...versions.map(entry=>option(identity(entry),`${releaseStatus(entry)} · ${entry.source} · ${entry.version}`)));
            selectVersion.value = versions.some(entry=>identity(entry)===context.version) ? context.version
                : identity(versions.find(entry=>entry.preferred && entry.layers[context.type ?? 'municipio'])
                    ?? versions.find(entry=>entry.preferred && entry.status==='activa') ?? versions.find(entry=>entry.preferred) ?? versions[0]);
            configureTypes();
        }
        function configureTypes() {
            release = state.versions.find(entry=>identity(entry)===selectVersion.value);
            const available = grids.filter(key=>release.layers[key]?.count>0);
            selectType.replaceChildren(...available.map(key=>option(key,types[key])));
            selectType.value = available.includes(context.type) ? context.type : available[0];
            startLayer();
        }
        const layer = (settings, signal) => api('/layer?'+params(settings),{signal});
        function fitEntity() {
            if (outline?.getBounds().isValid()) map.fitBounds(outline.getBounds(),{padding:[14,14],animate:false});
        }
        function fitSelected() {
            if (!selected.size || !map) return;
            const bounds = L.latLngBounds([]);
            for (const key of selected) {
                const record = records.get(key);
                if (record?.west!=null) bounds.extend([[record.south,record.west],[record.north,record.east]]);
            }
            primary?.eachLayer(shape=>{
                if (selected.has(shape.feature.properties.code) && shape.getBounds) bounds.extend(shape.getBounds());
            });
            if (bounds.isValid()) map.fitBounds(bounds,{padding:[18,18],maxZoom:15,animate:false});
        }
        function style(feature) {
            const on = selected.has(feature.properties.code);
            const dark = document.documentElement.dataset.theme==='dark';
            return {color:on ? (dark ? '#ffbf67' : '#af4800') : (dark ? '#73cdd4' : '#156875'),
                weight:on ? 2.5 : 1,fillColor:on ? '#f59e0b' : '#31a7b1',
                fillOpacity:Math.min(.85,Number(opacity.value)/100+(on ? .22 : 0))};
        }
        function refreshLabels() {
            primary?.eachLayer(shape=>{
                shape.unbindTooltip();
                if (labels.checked && map.getZoom()>=labelZoom[selectType.value]) {
                    const feature = shape.feature.properties;
                    const label = node('span',numbered(feature.type) ? feature.code : name(feature,feature.type));
                    shape.bindTooltip(label,{permanent:true,direction:'center',className:'territory-code'});
                }
            });
        }
        function draw() {
            if (!map) return;
            primary?.remove();
            if (!visible.checked) return;
            const features = detailFeature
                ? [...currentFeatures.filter(feature=>feature.properties.code!==detailFeature.properties.code),detailFeature] : currentFeatures;
            primary = L.geoJSON(features,{style,pointToLayer:(feature,point)=>L.circleMarker(point,{radius:4,...style(feature)}),
                onEachFeature(feature,shape) { shape.on('click',event=>{ L.DomEvent.stopPropagation(event); toggle(feature.properties.code,true); }); }
            }).addTo(map);
            refreshLabels();
        }
        function synchronize() {
            total.textContent = `${selected.size.toLocaleString('es-MX')} ${selected.size===1 ? 'seleccionado' : 'seleccionados'}`;
            clear.disabled=!selected.size; selectedFit.disabled=!selected.size;
            primary?.setStyle(style);
            renderList();
            const fragment = document.createDocumentFragment();
            for (const row of [...records.values()].filter(row=>selected.has(row.code)).slice(0,75)) {
                const item = node('li'); item.append(button(`${name(row,selectType.value)} ×`,()=>toggle(row.code,false)));
                fragment.append(item);
            }
            if (selected.size>75) fragment.append(node('li','Las demás selecciones se pueden retirar desde la lista.','territory-muted'));
            chips.replaceChildren(fragment);
        }
        function renderList() {
            const query = simplify(search.value.trim());
            view = [...records.values()].filter(row=>!query || simplify(`${row.code} ${row.name}`).includes(query));
            const size = 60;
            const last = Math.max(0,Math.ceil(view.length/size)-1);
            page = Math.max(0,Math.min(page,last));
            previous.disabled=page===0; next.disabled=page>=last; all.disabled=!view.length;
            pageLabel.textContent = view.length ? `${page*size+1}–${Math.min(view.length,(page+1)*size)} de ${view.length}` : 'Sin coincidencias';
            const fragment = document.createDocumentFragment();
            for (const record of view.slice(page*size,(page+1)*size)) {
                const item = node('li');
                const checkbox = node('input'); checkbox.type='checkbox'; checkbox.checked=selected.has(record.code);
                checkbox.onchange = ()=>{toggle(record.code,checkbox.checked); list.querySelector(`[data-code="${CSS.escape(record.code)}"]`)?.focus();};
                checkbox.dataset.code=record.code;
                const title = name(record,selectType.value);
                const label = node('label'); label.append(checkbox,node('span',title));
                const identify = button('Ver',()=>showInfo(record.code,false)); identify.setAttribute('aria-label',`Ver ${title}`);
                item.append(label,identify); fragment.append(item);
            }
            list.replaceChildren(fragment);
        }
        function toggle(code, wantInfo) {
            if (selected.has(code)) { selected.delete(code); if (info.dataset.code===code) {
                detailRequest?.abort(); info.replaceChildren(); delete info.dataset.code;
                if (detailFeature) { detailFeature=null; draw(); }
            } } else {selected.add(code); if (wantInfo) showInfo(code,true);}
            synchronize();
        }
        async function showInfo(code, withDetail) {
            detailRequest?.abort(); detailRequest = new AbortController();
            const {signal} = detailRequest;
            const query = {...choice(state.code,release,selectType.value),code};
            info.dataset.code=code;
            info.replaceChildren();
            if (detailFeature) { detailFeature=null; draw(); }
            try {
                const detail = await layer({...query,mode:'info'},signal);
                if (signal.aborted || disposed) return;
                const summary = node('dl');
                const add = (title,data) => {summary.append(node('dt',title),node('dd',data));};
                add('División',types[detail.type]); add('Entidad',state.name);
                for (const relationship of detail.relations) {
                    if (relationship.type==='estado') continue;
                    add(relationship.type==='municipio_electoral' ? 'Municipio' : types[relationship.type],
                        relationship.name ? name(relationship,relationship.type) : 'Pendiente de revisión');
                }
                if (detail.sections!=null) add('Secciones vinculadas',detail.sections);
                for (const equivalent of detail.equivalences ?? []) {
                    add('Correspondencia oficial',equivalent.name ? `${name(equivalent,equivalent.type)} · ${equivalent.source} ${equivalent.version}` : 'Pendiente de revisión');
                }
                add('Fuente',detail.metadata.source); add('Versión',`${detail.metadata.version} · ${releaseStatus(release)}`);
                add('Corte',detail.metadata.cutoff ?? 'Sin fecha de corte vectorial comprobada');
                if (detail.metadata.catalog_cutoff) add('Corte de catálogo',detail.metadata.catalog_cutoff);
                if (detail.metadata.process) add('Proceso',detail.metadata.process);
                info.replaceChildren(node('h4',name(detail,detail.type)),summary);
                if (detail.personsSection) {
                    const link = node('a','Consultar personas','btn territory-button');
                    const url = new URL(base+'persons/');
                    url.searchParams.set('section',detail.personsSection);
                    url.searchParams.set('from','territory');
                    link.href=url.href;
                    link.addEventListener('click',event=>{
                        if (event.button!==0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                        event.preventDefault();
                        const {lat,lng}=map.getCenter();
                        history.replaceState({...history.state,territory:{state:state.code,type:selectType.value,version:identity(release),
                            selection:[...selected],center:[lat,lng],zoom:map.getZoom(),code,labels:labels.checked,visible:visible.checked,
                            opacity:opacity.value,search:search.value,secondary:[...secondary],
                            structure:document.getElementById('structure-select')?.value}},'');
                        url.searchParams.set('return','territory');
                        location.assign(url.href);
                    });
                    info.append(link);
                }
                if (!withDetail) return;
                const detailed = await layer({...query,mode:'detail'},signal);
                if (signal.aborted || disposed || !selected.has(code)) return;
                detailFeature = detailed.features[0];
                if (detailFeature) draw();
            } catch (error) {
                if (!signal.aborted && !disposed) info.textContent=error.message;
            }
        }
        function renderOverlays() {
            layers.replaceChildren(layerLegend);
            const names = [node('li',types[selectType.value]+' · línea continua','territory-line')];
            const available = new Set(state.versions.flatMap(version=>Object.keys(version.layers)));
            for (const [index,type] of ['municipio','distrito_local','distrito_federal'].entries()) {
                if (!available.has(type) || type===selectType.value) continue;
                const [input,label] = check(types[type],secondary.has(type),()=>{
                    if (input.checked) secondary.set(type,index); else secondary.delete(type);
                    renderOverlays(); loadViewport();
                });
                layers.append(label);
                if (secondary.has(type)) {
                    const entry = node('li',types[type]+[' · trazos largos',' · trazos cortos',' · puntos'][index],'territory-line territory-line-alt');
                    entry.style.setProperty('--territory-swatch',colors[index]); names.push(entry);
                }
            }
            legend.replaceChildren(...names);
            layers.hidden = layers.children.length===1;
        }
        async function loadViewport() {
            if (disposed || !outline || !release) return;
            viewRequest?.abort(); viewRequest = new AbortController();
            const {signal} = viewRequest;
            const type = selectType.value;
            const bounds = map.getBounds().pad(.10);
            const bbox = [Math.max(-180,bounds.getWest()),Math.max(-90,bounds.getSouth()),Math.min(180,bounds.getEast()),Math.min(90,bounds.getNorth())]
                .map(value=>value.toFixed(5)).join(',');
            const visibleLayer = !dense(type) || map.getZoom()>=(type==='seccion' ? 9 : 11);
            const target = choice(state.code,release,type);
            try {
                const [main,complementary] = await Promise.all([
                    visibleLayer ? layer(dense(type) ? {...target,bbox} : target,signal) : null,
                    Promise.all([...secondary].map(async ([key,index])=>{
                        const versions = state.versions.filter(entry=>entry.layers[key]);
                        const chosen = versions.find(entry=>identity(entry)===identity(release)) ?? versions.find(entry=>entry.preferred) ?? versions[0];
                        const collection = await layer(choice(state.code,chosen,key),signal);
                        return [key,index,collection,chosen];
                    }))
                ]);
                if (signal.aborted || disposed) return;
                currentFeatures = main?.features ?? [];
                for (const old of overlays.values()) old.remove();
                overlays.clear();
                for (const [key,index,collection] of complementary) {
                    overlays.set(key,L.geoJSON(collection,{interactive:false,style:{color:colors[index],weight:2,fill:false,
                        dashArray:['12 6','6 4','2 5'][index]}}).addTo(map));
                }
                draw();
                status.textContent=!visibleLayer ? 'Acerca el mapa para ver esta división. Puedes buscar por clave o nombre.'
                    : main.truncated ? 'Acerca el mapa para ver todos los territorios de la zona.' : '';
                const references = [[outline.territoryMetadata,release],...complementary.map(entry=>[entry[2].metadata,entry[3]])];
                legal.replaceChildren();
                for (const [data,referenceRelease] of new Map(references.map(entry=>[identity(entry[0]),entry])).values()) {
                    if (legal.childNodes.length) legal.append(document.createElement('br'));
                    const link = node('a',data.attribution); link.href=data.reference; link.target='_blank'; link.rel='noopener';
                    legal.append(link,document.createTextNode(` · ${data.version} · ${releaseStatus(referenceRelease)} · ${data.cutoff ?? 'Corte vectorial sin confirmar'}${data.process ? ' · '+data.process : ''}`));
                }
            } catch (error) { if (!signal.aborted && !disposed) status.textContent=error.message; }
        }
        async function startLayer() {
            const turn = ++revision;
            changeRequest?.abort(); viewRequest?.abort(); detailRequest?.abort();
            changeRequest = new AbortController();
            const {signal} = changeRequest;
            context.state=state.code; context.type=selectType.value; context.version=selectVersion.value;
            if (contextNote) contextNote.textContent=selectType.value==='municipio'
                ? 'Los intervalos publicados se consultan en el mapa municipal de la publicación.'
                : 'No hay estadísticas publicadas para esta división territorial.';
            records.clear(); selected.clear(); secondary.clear(); page=0; search.value=''; currentFeatures=[];
            outline?.remove(); outline=null; primary?.remove(); detailFeature=null;
            for (const overlay of overlays.values()) overlay.remove();
            overlays.clear(); info.replaceChildren(); delete info.dataset.code; legal.replaceChildren(); synchronize(); renderOverlays();
            status.textContent='Consultando cartografía oficial…';
            try {
                const [listing,boundary] = await Promise.all([
                    layer({...choice(state.code,release,selectType.value),mode:'list'},signal),
                    layer(choice(state.code,release,'estado'),signal)
                ]);
                if (disposed || signal.aborted || turn!==revision) return;
                const compare = numbered(selectType.value) ? (a,b)=>numerical(a.code,b.code) : (a,b)=>alphabetical(a.name,b.name);
                records=new Map(listing.areas.sort(compare).map(row=>[row.code,row]));
                outline=L.geoJSON(boundary,{interactive:false,style:{color:'#52667a',weight:1.5,fill:false}}).addTo(map);
                outline.territoryMetadata=boundary.metadata;
                document.dispatchEvent(new CustomEvent('sicrat:territory:ready',{detail:{state:state.code,type:selectType.value}}));
                if (restored?.state===state.code && restored.type===selectType.value && restored.version===identity(release)) {
                    selected = new Set(restored.selection.filter(code=>records.has(code)));
                    labels.checked=restored.labels; visible.checked=restored.visible;
                    opacity.value=restored.opacity; search.value=restored.search;
                    for (const [key,index] of restored.secondary) secondary.set(key,index);
                    renderOverlays();
                    map.setView(restored.center,restored.zoom,{animate:false});
                    if (records.has(restored.code)) showInfo(restored.code,selected.has(restored.code));
                    canvas.scrollIntoView({block:'nearest'});
                } else fitEntity();
                restored=null;
                synchronize(); loadViewport();
            } catch (error) { if (!signal.aborted && !disposed) status.textContent=error.message; }
        }
        const boot = new AbortController();
        const theme = new MutationObserver(()=>primary?.setStyle(style));
        theme.observe(document.documentElement,{attributes:true,attributeFilter:['data-theme']});
        status.textContent='Cargando entidades disponibles…';
        Promise.all([api('',{signal:boot.signal}),window.SicratMaps.ready()]).then(([catalog])=>{
            if (disposed) return;
            ({states:entities,types}=catalog);
            if (!entities.length) {workspace.hidden=true; settings.hidden=true; status.textContent='No hay cartografía habilitada para este contexto.'; return;}
            entities.sort((a,b)=>alphabetical(a.name,b.name));
            selectState.replaceChildren(...entities.map(entity=>option(entity.code,entity.name)));
            if (entities.some(entity=>entity.code===context.state)) selectState.value=context.state;
            map=window.SicratMaps.create(canvas,[23.6345,-102.5528],5,{preferCanvas:true});
            map.on('moveend',()=>{if (dense(selectType.value)) loadViewport(); else refreshLabels();});
            configure();
        }).catch(error=>{if (!disposed) status.textContent=error.message;});
        return ()=>{disposed=true;theme.disconnect();boot.abort();changeRequest?.abort();viewRequest?.abort();detailRequest?.abort();map?.remove();target.replaceChildren();};
    }
    function panel(target, context = {}) {
        let cleanup;
        if (history.state?.territory && !context.open && !context.version) {
            context.restored=history.state.territory;
            context.state=context.restored.state; context.type=context.restored.type; context.version=context.restored.version;
            context.open=true;
        }
        const details = node('details',null,'territory-panel');
        const summary = node('summary','Cartografía territorial');
        if (window.SicratUI?.icon) summary.prepend(window.SicratUI.icon('map'));
        const content = node('div');
        details.append(summary,content); target.append(details);
        if (context.open) details.open=true;
        target.closest('dialog')?.addEventListener('close',()=>{details.open=false;});
        details.addEventListener('toggle',()=>{
            context.open=details.open;
            if (details.open && !cleanup) cleanup=mount(content,context);
            else if (!details.open && cleanup) {cleanup();cleanup=null;}
        });
        return ()=>{cleanup?.();details.remove();};
    }
    window.SicratTerritory = {mount,panel,api,params};
    document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-territory-panel]').forEach(target=>panel(target)),{once:true});
})();
