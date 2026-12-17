'use strict';

window.SicratEventMaps = {
    location(app,target,event = null,{sites='operations/event-sites',title='Ubicación física del evento'} = {}) {
        const ui = window.SicratUI;
        const section = app.text('details','','ux-full ux-section');
        ui.accordion(section,'Ubicación física (opcional)','map-pin');
        const content = app.text('div','','op-form-fields');
        section.append(content); app.place(target,section);
        const modes = {'':'Conservar ubicación actual',point:'Seleccionar punto en el mapa',catalog:'Elegir sede pública del catálogo'};
        if (!event?.latitud) modes[''] = 'Sin ubicación seleccionada';
        if (event?.latitud != null && event?.longitud != null) modes.remove = 'Retirar ubicación registrada';
        if (event?.latitud != null && event?.longitud != null) {
            content.append(app.text('p',[event.latitud+', '+event.longitud,event.origen_ubicacion || 'Histórica',
                event.precision_ubicacion,event.verificacion_ubicacion].filter(Boolean).join(' · '),'ux-full ux-help'));
        }
        const mode = app.field(content,'event_location_mode','Ubicación','select','',false,modes);
        mode.name = 'location_mode_ui';
        const chooser = app.text('div','','ux-full');
        content.append(chooser);
        let maps, picker, selectedFields, version = 0, source = 'manual', accuracy = null;
        function dispose() { maps?.(); maps = null; }
        section.classList.add('person-map-section');
        section.disposeEventLocation = () => { ++version; dispose(); };
        mode.addEventListener('change',app.guard(async()=>{
            ++version; const request = version;
            dispose(); chooser.replaceChildren(); picker = selectedFields = null;
            if (mode.value === 'catalog') {
                const staged = app.text('div');
                const found = await app.picker(staged,'Sede pública verificada',sites,false,[],true);
                if (request !== version || !section.isConnected) return;
                picker = found; chooser.append(...staged.children);
            }
            if (mode.value === 'point') {
                const controls = app.text('div','','op-form-fields');
                const fields = [['latitude','Latitud',90,event?.latitud],['longitude','Longitud',180,event?.longitud]].map(([name,label,max,value])=>{
                    const input = app.field(controls,name,label,'number',value,true);
                    input.step='any'; input.min=-max; input.max=max;
                    return input;
                });
                selectedFields = fields; source = 'manual'; accuracy = null;
                maps = window.SicratMaps.mount(chooser,{id:'event-location-'+(++app.sequence),fields,controls,
                    markerTitle:title,onSource:(origin,precision)=>{source=origin;accuracy=precision;}});
            }
        }));
        return {fields:content,value:()=>{
            if (mode.value === 'remove') return {location:null};
            if (mode.value === 'catalog') {
                if (!picker?.values()) throw new Error('Selecciona una sede pública del catálogo.');
                return {location:{source:'catalogo',site:picker.values()}};
            }
            if (mode.value === 'point') {
                if (!selectedFields?.every(field=>field.value!=='')) throw new Error('Selecciona el punto en el mapa.');
                return {location:{source,accuracy,latitude:selectedFields[0].value,longitude:selectedFields[1].value}};
            }
            return {};
        }};
    },

    async open(app,events,event = null) {
        const modal = events.dialog(event ? 'Mapa · '+event.evento : 'Mapa de eventos y brigadas',true);
        const body = app.text('div','','events-map-body');
        const status = app.text('p','Preparando mapa…','ux-help'); status.setAttribute('role','status');
        const metrics = app.text('div','','events-indicators');
        const canvas = app.text('div','','events-map-canvas');
        canvas.setAttribute('aria-label','Mapa de sedes físicas');
        const toggles = app.text('div','','ux-actions');
        const pointToggle = app.check(toggles,'points','Sedes físicas',true);
        const coverageToggle = app.check(toggles,'coverage','Cobertura territorial',true);
        const legend = app.text('ul','','events-map-key');
        legend.setAttribute('aria-label','Leyenda de eventos');
        const attributions = app.text('div','','ux-help');
        const coverage = app.text('section');
        const coverageNote = app.text('p','','ux-help');
        coverage.append(app.text('h6','Cobertura por municipio'),coverageNote);
        const coverageRows = app.text('div');
        coverage.append(coverageRows);
        body.append(status,metrics,toggles,canvas,legend,attributions,coverage);
        modal.body.append(body);
        const palette = ['#0c5a9f','#b14318','#167650','#704ac0','#be2256','#765517','#226775','#53332a'];
        const colors = new Map();
        const referenceOrder = new Map();
        let map, markers, request = 0, fitted = false, selector = null, disposed = false, geometryCleanup;

        modal.box.addEventListener('close',()=>{
            disposed = true; ++request; map?.remove(); geometryCleanup?.();
        },{once:true});

        if (!event) {
            const chooser = app.text('details','','ux-section');
            window.SicratUI.accordion(chooser,'Seleccionar eventos','list-checks');
            chooser.open = !(events.mapSelection.ids.length || events.mapSelection.queries.length);
            const selectionBody = app.text('div');
            const footer = app.text('div','','ux-modal-footer');
            const update = events.button('Actualizar mapa','refresh-cw',async()=>{
                events.mapSelection = selector.state();
                await refresh();
                chooser.open = false;
            },'primary');
            update.disabled = true;
            footer.append(update); chooser.append(selectionBody,footer); modal.body.prepend(chooser);
            selector = window.SicratEventSelection(app,selectionBody,{
                initial:events.mapSelection, availableTitle:'Eventos disponibles',
                fields:events.eventFilters,
                available:(filters,offset)=>app.api('operations/eventos?'+new URLSearchParams({...filters,offset})),
                selected:selection=>app.api('operations/event-selection','POST',selection),
                matches:events.matches,
                changed:count=>{update.disabled = count === null;}
            });
            await selector.load();
        }

        function layers() {
            if (map && markers) {
                if (pointToggle.checked && !map.hasLayer(markers)) markers.addTo(map);
                else if (!pointToggle.checked && map.hasLayer(markers)) map.removeLayer(markers);
            }
            coverage.hidden = !coverageToggle.checked;
            legend.hidden = !pointToggle.checked;
            attributions.hidden = !pointToggle.checked;
        }
        pointToggle.addEventListener('change',layers);
        coverageToggle.addEventListener('change',layers);

        function indicators(totals) {
            metrics.replaceChildren(...Object.entries({'Eventos seleccionados':totals.events,'Participaciones':totals.participations,
                'Personas únicas':totals.unique_people,'Asistencias registradas':totals.attended,
                'Conteos agregados':totals.aggregate_count,'Sedes con ubicación':totals.located}).map(([label,value])=>{
                const card = app.text('dl','','events-indicator');
                card.append(app.text('dt',label),app.text('dd',Number(value).toLocaleString('es-MX')));
                return card;
            }));
        }

        function attribution(points) {
            const links = new Map();
            for (const point of points) for (const item of point.attribution || []) {
                try {
                    const link = new URL(item.url);
                    if (link.protocol === 'https:') links.set(link.href,item.label || item.name || link.hostname);
                } catch {}
            }
            attributions.replaceChildren();
            for (const [href,label] of links) {
                const link = app.text('a',label,'text-primary me-3'); link.href=href; link.rel='noopener'; link.target='_blank';
                attributions.append(link);
            }
        }

        function markerLabel(number,color) {
            const label = app.text('span',String(number),'events-map-pin');
            label.style.setProperty('--event-color',color);
            return label;
        }

        async function refresh() {
            const ticket = ++request;
            status.textContent = 'Consultando ubicaciones autorizadas…';
            const selection = event ? {ids:[event.uuid]} : selector.state();
            const result = await app.api('operations/event-map','POST',selection);
            if (disposed || ticket !== request) return;
            indicators(result.totals);
            coverageNote.textContent = result.coverage.length
                ? 'Rangos publicados al finalizar cada evento. Los grupos con menos de '+result.threshold+' asistencias quedan reservados.'
                : 'Cobertura territorial no disponible para esta selección.';
            geometryCleanup?.();
            if (result.coverage.length) {
                app.table(coverageRows,[['Municipio o disponibilidad','name'],['Asistencias publicadas',group=>group.minimum+'–'+group.maximum]],result.coverage);
                geometryCleanup=window.SicratMaps.publishedCoverage(coverage,result.coverage,path=>app.api(path));
            }
            else coverageRows.replaceChildren();
            status.textContent = !result.totals.events ? 'Selecciona los eventos que quieres consultar.'
                : !result.points.length ? 'Los eventos seleccionados carecen de sede geográfica.'
                : result.totals.located > result.points.length ? 'Se muestran las primeras '+result.points.length+' sedes con ubicación.' : '';
            try { await window.SicratMaps.ready(); }
            catch { if (!disposed && ticket === request) status.textContent = 'No fue posible cargar Leaflet.'; return; }
            if (disposed || ticket !== request) return;
            map ??= window.SicratMaps.create(canvas,[23.6345,-102.5528],5);
            markers ??= L.layerGroup();
            markers.clearLayers(); legend.replaceChildren();
            const points = [];
            for (const eventPoint of result.points) {
                const point = window.SicratMaps.coordinates(eventPoint.latitude,eventPoint.longitude);
                if (!point) continue;
                const key = eventPoint.uuid;
                if (!colors.has(key)) {
                    colors.set(key,palette[colors.size%palette.length]);
                    referenceOrder.set(key,referenceOrder.size+1);
                }
                const color = colors.get(key), number = referenceOrder.get(key);
                const marker = L.marker(point,{icon:L.divIcon({html:markerLabel(number,color),className:'',iconSize:[27,27],iconAnchor:[13,13]}),
                    title:eventPoint.title,alt:eventPoint.title});
                const popup = app.text('div');
                popup.append(app.text('strong',eventPoint.title),app.text('p',eventPoint.place || ''),
                    events.button('Consultar evento','eye',async()=>{ modal.close(); await events.select(key); await app.open(key); }));
                marker.bindPopup(popup);
                markers.addLayer(marker);
                const item = app.text('li');
                item.append(markerLabel(number,color),document.createTextNode(eventPoint.title)); legend.append(item);
                points.push(point);
            }
            attribution(result.points);
            layers();
            if (!fitted && points.length) { map.fitBounds(points,{padding:[24,24],maxZoom:15,animate:false}); fitted=true; }
        }

        await refresh();
    }
};
