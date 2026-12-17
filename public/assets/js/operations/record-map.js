'use strict';

window.SicratRecordMap = function (app,target,api,filters,state,persist,open,metrics) {
    const ui=window.SicratUI;
    const interaction=app.entity==='interacciones';
    const styles={
        urgent:['#861d32','U','Urgente'],abierta:['#986107','A','Abierta'],en_atencion:['#1762a6','E','En atención'],
        correccion:['#986107','I','Requiere corrección'],validacion:['#1762a6','V','Pendiente de validación'],
        cerrada:['#176746','C','Cerrada'],cancelada:['#535c67','×','Cancelada'],registrada:['#176746','R','Registrada']
    };
    const bar=app.text('div','','records-layer-controls');
    const physical=app.check(bar,'physical','Ubicaciones físicas',state.physical!==false);
    const territory=app.check(bar,'territory','Cobertura territorial',!!state.territory);
    const missing=app.check(bar,'missing','Ver registros sin ubicación',!!state.missing);
    const cancelled=interaction ? null : app.check(bar,'show_cancelled','Incluir canceladas',!!state.cancelled);
    const status=app.text('p','','ux-help');
    status.setAttribute('role','status');
    const cards=app.text('div','','events-indicators');
    const canvas=app.text('div','','events-map-canvas');
    canvas.setAttribute('aria-label','Mapa de ubicaciones físicas');
    const coverage=app.text('section');
    const legend=app.text('ul','','events-map-key');
    for (const [key,[color,code,label]] of Object.entries(styles)) {
        if (interaction !== (key==='registrada')) continue;
        const item=app.text('li');
        const symbol=app.text('strong',code,'records-marker');
        symbol.style.backgroundColor=color;
        item.append(symbol,document.createTextNode(' '+label));
        legend.append(item);
    }
    const without=app.text('div');
    target.replaceChildren(bar,status,canvas,legend,cards,coverage,without);
    let revision=0,geometryCleanup;
    const map=window.SicratPointsMap({canvas,status,filters,
        labels:{plural:'registros',singular:'registro',group:'Ver registros'},
        query:async params=>{
            const result=await api('map',{...params,include_cancelled:cancelled?.checked ? 1 : 0});
            if (params.view==='initial') {await window.SicratMaps.ready();return {data:state.position || initial(result.points)};}
            const points=result.points.map(point=>({...point,id:point.uuid,name:point.folio || point.category,count:1}));
            if (params.view==='people') {
                const offset=params.offset || 0;
                return {data:{points:points.slice(offset,offset+25),has_more:offset+25<points.length}};
            }
            return {data:{...result,points:group(points,params)}};
        },
        markerIcon:point=>{
            const urgent=point.priority==='Urgente' && !['cerrada','cancelada'].includes(point.estado);
            const [color,code]=styles[urgent ? 'urgent' : point.estado] || styles.registrada;
            const approximate=point.precision_label!=='punto' || Number(point.accuracy)>0;
            const symbol=app.text('span',approximate ? code+'~' : code,'records-marker');
            symbol.style.backgroundColor=color;
            return L.divIcon({className:'records-map-icon',html:symbol,iconSize:[32,32]});
        },
        describe:point=>{
            const box=app.text('div','','records-popup');
            box.append(app.text('strong',point.folio || point.category || 'Interacción'));
            const facts=app.text('dl');
            const precision=point.precision_label!=='punto' || Number(point.accuracy)>0
                ? 'Aproximada'+(point.accuracy ? ' · '+Math.round(point.accuracy)+' m' : '') : 'Punto registrado';
            const entries={'Categoría o tipo':point.category,'Estado':app.label(point.estado),'Prioridad':point.priority,
                'Fecha':point.fecha,'Ubicación':precision,'Verificación':point.verification==='verificada' ? 'Verificada' : 'Pendiente'};
            for (const [label,value] of Object.entries(entries)) {
                if (value) facts.append(app.text('dt',label),app.text('dd',value));
            }
            box.append(facts);
            for (const credit of point.attribution || []) {
                try {
                    const href=new URL(credit.url);
                    if (href.protocol!=='https:') continue;
                    const link=app.text('a',credit.label || credit.name || href.hostname,'text-primary');
                    link.href=href.href;link.target='_blank';link.rel='noopener';
                    box.append(link);
                } catch {}
            }
            return box;
        },
        actions:(popup,point)=> {
            const label=interaction ? 'Ver interacción' : app.entity==='peticiones' ? 'Ver petición' : 'Ver incidencia';
            popup.append(ui.labeledAction(app.button(label,()=>open(point.uuid,true)),label,'eye'));
        },
        updated:(data,total)=>{
            metrics(cards,data.totals,[['Ubicaciones representadas',total,'map-pin']]);
            if (data.limited) status.textContent+=' Acerca el mapa para consultar más ubicaciones.';
        },
        moved:(center,zoom)=>{state.position={latitude:center.lat,longitude:center.lng,zoom};persist();}
    });

    function initial(points) {
        if (!points.length) return {latitude:23.6345,longitude:-102.5528,zoom:5};
        const box=L.latLngBounds(points.map(point=>[point.latitude,point.longitude]));
        const center=box.getCenter();
        const span=Math.max(box.getNorth()-box.getSouth(),box.getEast()-box.getWest());
        return {latitude:center.lat,longitude:center.lng,zoom:Math.max(2,Math.min(14,Math.floor(Math.log2(60/(span || .001)))))};
    }

    function group(points,params) {
        const grid=new Map();
        for (const point of points) {
            const latBin=Math.floor(params.rows*(point.latitude-params.south)/(params.north-params.south || 1));
            const lngBin=Math.floor(params.columns*(point.longitude-params.west)/(params.east-params.west || 1));
            const key=latBin+':'+lngBin;
            if (!grid.has(key)) grid.set(key,[]);
            grid.get(key).push(point);
        }
        return [...grid.values()].map(items=>{
            if (items.length===1) return items[0];
            const area=L.latLngBounds(items.map(point=>[point.latitude,point.longitude]));
            const center=area.getCenter();
            return {count:items.length,latitude:center.lat,longitude:center.lng,
                bounds:{south:area.getSouth(),west:area.getWest(),north:area.getNorth(),east:area.getEast()}};
        });
    }

    async function layers() {
        const request=++revision;
        geometryCleanup?.();
        state.physical=physical.checked;
        state.territory=territory.checked;
        state.missing=missing.checked;
        state.cancelled=!!cancelled?.checked;
        persist();
        canvas.hidden=legend.hidden=!physical.checked;
        coverage.hidden=!territory.checked;
        without.hidden=!missing.checked;
        if (physical.checked) {
            if (map.active) map.refresh(); else await map.open();
        } else {
            map.close();
            status.textContent='';
        }
        if (request!==revision) return;
        if (!physical.checked || territory.checked) {
            const result=await api('map',{coverage:territory.checked ? 1 : 0});
            if (request!==revision) return;
            if (!physical.checked) metrics(cards,result.totals,[['Ubicaciones representadas',0,'map-pin']]);
            if (territory.checked) {
                const table=app.text('div');
                coverage.replaceChildren(app.text('h6','Cobertura de sedes públicas por municipio'),
                    app.text('p',result.coverage.length
                        ? 'Rangos de la elección para referencias verificadas del catálogo.'
                        : 'Cobertura agregada no disponible para este alcance.'),table);
                if (result.coverage.length) app.table(table,[['Municipio','name'],
                    ['Registros',row=>row.minimum+'–'+row.maximum]],result.coverage);
                if (result.coverage.length) geometryCleanup=window.SicratMaps.publishedCoverage(coverage,result.coverage,path=>app.api(path));
                if (!interaction) {
                    const areas=app.text('div');
                    coverage.append(app.text('h6','Procedencia municipal declarada'),
                        app.text('p',result.provenance.length ? 'Rangos de la elección para el municipio declarado.'
                            : 'Sin grupos publicables de procedencia declarada.'),areas);
                    if (result.provenance.length) app.table(areas,[['Municipio','name'],
                        ['Registros',row=>row.minimum+'–'+row.maximum]],result.provenance);
                }
            }
        }
        if (missing.checked) {
            without.replaceChildren(app.text('h6','Registros sin ubicación física'));
            const table=app.text('div');without.append(table);
            await app.pager(table,()=>api.path('',{...filters(),without_location:1}),
                [['Registro',row=>row.folio || row.type],['Fecha','fecha']],(cell,row)=>{
                    cell.append(ui.action(app.button('Consultar',()=>open(row.uuid,true)),'Consultar','eye'));
                }).load();
        }
    }
    bar.addEventListener('change',app.guard(layers));
    return {refresh:layers,close:()=>{++revision;map.close();geometryCleanup?.();}};
};
