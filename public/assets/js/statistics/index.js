'use strict';
var homeURL;
function InitializeValues(home) {
    homeURL = home;
    window.SicratStatistics?.start();
}

window.SicratStatistics = (() => {
    const root = document.getElementById('statistics');
    if (!root) return;
    const id = name => document.getElementById('stats-' + name);
    const make = (tag,text,css) => {
        const node = document.createElement(tag);
        if (text != null) node.textContent = text;
        if (css) node.className = css;
        return node;
    };
    const base = root.dataset.base.replace(/\/$/,'') + '/';
    const cutoffTime = window.SicratUI.instantFormatter(document.documentElement.dataset.appTimezone);
    const number = new Intl.NumberFormat('es-MX',{maximumFractionDigits:3});
    const format = (value,unit) => value == null ? 'No disponible' : unit==='MXN'
        ? new Intl.NumberFormat('es-MX',{style:'currency',currency:'MXN',minimumFractionDigits:2}).format(value)
        : Number.isFinite(Number(value)) ? number.format(value) + (unit==='%' ? ' %' : '') : String(value);
    const palette = ['#15857f','#3666bc','#995914','#6855a5','#a82f60','#496779'];
    const form = id('filters');
    const result = id('results');
    const rendered = new Set();
    const sectionFilters = new Map();
    let section, metadata, payload, request, generation=0, maps=[], chartLibrary, territoryCleanup;
    const territoryContext = {statistics:true};
    const chartText = value => String(value).replace(/[<>&]/g,char=>({'<':'‹','>':'›','&':'＆'}[char]));
    const flash = message => { id('status').textContent = message; };

    async function api(path,options={}) {
        const response = await fetch(base+'api/'+path,{cache:'no-store',credentials:'same-origin',...options});
        const json = await response.json();
        if (!response.ok || !json.success) throw new Error(json.message || 'No fue posible consultar la información.');
        return json.data;
    }
    const post = body => ({method:'POST',headers:{'Content-Type':'application/json',
        'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(body)});
    const filters = () => Object.fromEntries([...new FormData(form)].filter(([_,value])=>value!==''));
    const query = data => new URLSearchParams(data).toString();
    function dispose() {
        territoryCleanup?.();
        territoryCleanup=undefined;
        for (const chart of rendered) chart.destroy();
        rendered.clear();
        maps.forEach(map=>map.remove());
        maps=[];
    }
    function currentFilters() {
        return {...filters(),...sectionFilters.get(section)};
    }
    function saveOptions() {
        const options = {};
        id('options').querySelectorAll('select').forEach(select=>{
            if (select.value!=='') options[select.name]=select.value;
        });
        sectionFilters.set(section,options);
    }
    function setOptions(options) {
        const saved = sectionFilters.get(section) || {};
        id('options').replaceChildren();
        for (const [key,description] of Object.entries(options)) {
            const label = make('label',description.label);
            const select = make('select');
            select.name = key;
            if (key!=='source') select.append(new Option(key==='version' || key==='area' || key==='layer' ? 'Predeterminado' : 'Todos',''));
            for (const [value,text] of Object.entries(description.choices)) select.append(new Option(text,value));
            if (saved[key] && Object.hasOwn(description.choices,saved[key])) select.value=saved[key];
            label.append(select); id('options').append(label);
        }
        saveOptions();
    }
    function panel(title) {
        const block = make('section',null,'stats-panel');
        block.append(make('h3',title));
        return block;
    }
    function table(item) {
        const block = panel(item.label);
        if (!item.rows.length) {
            block.append(make('p','Sin datos disponibles','stats-muted'));
            return block;
        }
        const scroll = make('div',null,'stats-table-wrap');
        scroll.tabIndex = 0;
        scroll.setAttribute('aria-label',item.label);
        const table = make('table'), head = make('thead'), row = make('tr'), body = make('tbody');
        item.columns.forEach(label=>{const cell=make('th',label); cell.scope='col'; row.append(cell);});
        head.append(row);
        item.rows.forEach(entry=>{
            const line = make('tr');
            entry.forEach(value=>line.append(make('td',value ?? 'No disponible')));
            body.append(line);
        });
        table.append(head,body); scroll.append(table); block.append(scroll);
        return block;
    }
    function chartTheme() {
        const dark = document.documentElement.dataset.theme==='dark';
        return {theme:{mode:dark?'dark':'light'},chart:{background:'transparent',foreColor:dark?'#c0cede':'#53677b'},
            grid:{borderColor:dark?'#334155':'#dce5ed'},tooltip:{theme:dark?'dark':'light'}};
    }
    async function chartDownload(chart,item,report) {
        const dark = document.documentElement.dataset.theme==='dark';
        const {imgURI} = await chart.dataURI({scale:2});
        const image = new Image();
        image.src = imgURI;
        await image.decode();
        const canvas = make('canvas');
        const header = 154;
        canvas.width = Math.max(680,image.naturalWidth);
        canvas.height = image.naturalHeight+header;
        const context = canvas.getContext('2d');
        context.fillStyle = dark ? '#172235' : '#ffffff';
        context.fillRect(0,0,canvas.width,canvas.height);
        context.drawImage(image,(canvas.width-image.naturalWidth)/2,header);
        context.fillStyle = dark ? '#eef4fb' : '#192b40';
        context.font = 'bold 28px sans-serif';
        context.fillText(item.label,24,42,canvas.width-48);
        context.font = '20px sans-serif';
        context.fillText([report.title,item.unit,report.period].filter(Boolean).join(' · '),24,78,canvas.width-48);
        context.fillText(metadata.election,24,106,canvas.width-48);
        context.fillText(report.cutoff ? 'Corte UTC · '+report.cutoff.replace('T',' ').replace('Z','') : '',24,134,canvas.width-48);
        return canvas.toDataURL('image/png');
    }
    async function draw(item,slot,button,ticket) {
        chartLibrary ||= import(root.dataset.charts);
        const {u: ApexCharts} = await chartLibrary;
        if (ticket!==generation) return;
        const theme = chartTheme();
        const donut = item.type==='donut';
        const categories = item.rows.map(row=>chartText(row.label));
        const values = item.rows.map(row=>Number(row.value));
        const chart = new ApexCharts(slot,{...theme,chart:{...theme.chart,type:donut ? 'donut' : item.type==='line' ? 'line' : 'bar',
            height:item.type==='horizontal' ? Math.min(460,Math.max(230, item.rows.length*27+50)) : 255,
            toolbar:{show:false},animations:{enabled:false},fontFamily:'inherit'},
            colors:paletteFor(donut),series:donut ? values : [{name:item.unit,data:values}],
            labels:donut ? categories : undefined,xaxis:{categories,tickAmount:Math.min(categories.length,8),labels:{trim:true}},
            legend:{position:'bottom'},dataLabels:{enabled:donut},
            markers:{size:item.type==='line' && categories.length===1 ? 5 : 0},
            plotOptions:{bar:{horizontal:item.type==='horizontal',borderRadius:3}},stroke:{curve:'straight',width:item.type==='line' ? 2 : 0},
            tooltip:{...theme.tooltip,y:{formatter:value=>format(value,item.unit)}}});
        rendered.add(chart);
        await chart.render();
        if (ticket!==generation) return;
        if (metadata.can_export) {
            button.hidden=false;
            button.onclick=async ()=>{
                try {
                    const [permissions,response] = await Promise.all([
                        api('statistics'),api('statistics/'+section+'?'+query(currentFilters()))
                    ]);
                    if (!permissions.can_export) {
                        flash('La exportación ya no está autorizada para tu cuenta.');
                        return;
                    }
                    if (ticket!==generation || JSON.stringify(response.charts)!==JSON.stringify(payload.charts)) {
                        flash('Los datos cambiaron. Actualiza la sección antes de exportar la gráfica.');
                        return;
                    }
                    const imgURI = await chartDownload(chart,item,payload);
                    if (ticket!==generation) return;
                    const link = make('a');link.href=imgURI;link.download='sicrat-grafica.png';link.click();
                } catch (error) { flash(error.message); }
            };
        }
    }
    function paletteFor(donut) { return donut ? palette : [palette[0]]; }

    async function drawMap(info,canvas,ticket) {
        await window.SicratMaps.ready();
        if (ticket!==generation) return;
        const map = window.SicratMaps.create(canvas,[23.7,-98.7],6,{tiles:false});
        maps.push(map);
        const layer = window.SicratMaps.choropleth(map,info.collection,info.metadata);
        if (layer.getBounds().isValid()) map.fitBounds(layer.getBounds(),{padding:[12,12],animate:false});
    }

    function render(data,ticket) {
        payload=data;
        result.replaceChildren();
        const intro=make('header',null,'stats-result-title');
        const period = make('p',[data.period,data.previous && 'Periodo anterior '+data.previous].filter(Boolean).join(' · '),'stats-muted');
        if (data.cutoff) {
            const cutoff = make('time',cutoffTime(data.cutoff));
            cutoff.dateTime = data.cutoff;
            period.append(' · Corte de consulta ',cutoff);
        }
        intro.append(make('h3',data.title),period);
        result.append(intro);
        if (section==='population' && metadata.can_publish && !data.metrics.length) {
            const button=make('button','Publicar composición administrativa','btn bg-primary text-white');
            button.type='button';
            button.onclick=async ()=>{
                if (!await window.SicratFeedback.confirm('Publicar una copia congelada de la composición administrativa de esta elección?',{confirm:'Publicar'})) return;
                button.disabled=true;
                try { await api('statistics/publications',post({})); await load(); }
                catch (error) { flash(error.message); button.disabled=false; }
            };
            intro.append(button);
        }
        if (data.metrics.length) {
            const cards=make('div',null,'stats-metrics');
            for (const metric of data.metrics) {
                const card=make('article',null,'stats-panel stats-card');
                card.append(make('h4',metric.label),make('strong',format(metric.value,metric.unit)));
                const label={actual:'Existencia actual',cohorte:'Estado actual de la cohorte',publicacion:'Publicación congelada',catalogo:'Catálogo',periodo:'Periodo consultado'}[metric.nature];
                const previous=metric.previous==null ? '' : ' · Anterior '+format(metric.previous,metric.unit);
                card.append(make('p',label+(metric.unit!=='%' && metric.unit!=='MXN' ? ' · '+metric.unit : '')+previous,'stats-muted'));
                const detail=make('details');detail.append(make('summary','Definición'),make('p',metric.definition.formula),make('p',metric.definition.source,'stats-muted'));
                card.append(detail);cards.append(card);
            }
            result.append(cards);
        }
        const charts=make('div',null,'stats-charts');
        if (data.charts.length) result.append(charts);
        for (const item of data.charts) {
            const block=panel(item.label), slot=make('div',null,'stats-chart');
            const button=make('button','Descargar PNG','btn');button.type='button';button.hidden=true;
            const fallback=make('details');
            fallback.append(make('summary','Ver datos'),table({label:item.unit,columns:['Categoría','Valor'],
                rows:item.rows.map(row=>[row.label,format(row.value,item.unit)])}));
            block.append(slot,button,fallback);charts.append(block);
            draw(item,slot,button,ticket).catch(()=>{if(ticket===generation){fallback.open=true;slot.hidden=true;}});
        }
        if (data.map) {
            const block=panel(data.map.label), canvas=make('div',null,'stats-map');
            canvas.setAttribute('aria-label','Mapa de áreas geoestadísticas');
            block.append(make('p','Intervalos publicados · Cohorte territorial completa','stats-muted'),canvas);
            const legend=make('ul',null,'stats-legend');
            [['#256f66','20 o más (límite inferior del intervalo)'],['#79b3aa','10 a 19 (límite inferior)'],
                ['#d4e7e2','Cero publicado'],['#bbbec5','Sin publicación disponible'],['#c9ab85','Sin vínculo verificado']].forEach(([color,label])=>{
                const row=make('li',label);row.style.setProperty('--swatch',color);legend.append(row);
            });
            block.append(legend,make('p',data.map.metadata.atribucion+' · '+data.map.metadata.version+' · '+data.map.metadata.fecha,'stats-muted'));
            result.append(block);
            drawMap(data.map,canvas,ticket).catch(()=>{if(ticket===generation)canvas.textContent='No fue posible cargar el mapa. Consulta la tabla territorial.';});
        }
        if (section==='territory' && window.SicratTerritory) {
            territoryCleanup=window.SicratTerritory.panel(result,territoryContext);
        }
        for (const item of data.tables) result.append(table(item));
        if (data.links.length) {
            const block=panel('Herramientas de revisión');
            const links=make('div',null,'stats-actions');
            for (const item of data.links) {
                const link=make('a',item.label,'btn');
                link.href=base+item.url;
                links.append(link);
            }
            block.append(links);result.append(block);
        }
        if (data.notes.length) {
            const block=panel('Notas metodológicas');
            data.notes.forEach(note=>block.append(make('p',note)));
            result.append(block);
        }
        if (!result.querySelector('section') && !data.notes.length) result.append(make('p','No hay indicadores autorizados en este contexto.','stats-muted'));
    }

    async function load() {
        request?.abort();
        request = new AbortController();
        const ticket=++generation;
        dispose();
        result.replaceChildren();
        payload=null;
        flash('Cargando indicadores…');
        result.setAttribute('aria-busy','true');
        try {
            const data=await api('statistics/'+section+'?'+query(currentFilters()),{signal:request.signal});
            if (ticket!==generation) return;
            setOptions(data.options);
            render(data,ticket);
            flash('');
        } catch (error) {
            if (ticket===generation && error.name!=='AbortError') flash(error.message);
        } finally {
            if (ticket===generation) result.setAttribute('aria-busy','false');
        }
    }
    function activate(key) {
        section=key;
        id('options').replaceChildren();
        id('tabs').querySelectorAll('button').forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.section===key)));
        load();
    }

    async function init() {
        metadata=await api('statistics');
        id('context').textContent=metadata.organization+' · '+metadata.election;
        for (const part of metadata.sections) {
            const button=make('button',part.label);
            button.type='button';button.dataset.section=part.id;
            button.onclick=()=>{
                activate(part.id);
                button.scrollIntoView({block:'nearest',inline:'nearest'});
            };
            id('tabs').append(button);
        }
        form.elements.period.addEventListener('change',()=>{
            const custom=form.elements.period.value==='custom';
            id('dates').hidden=!custom;
            ['from','to'].forEach(key=>{form.elements[key].disabled=!custom;form.elements[key].required=custom;});
            form.elements.compare.disabled=form.elements.period.value==='all';
            if (!custom) load();
        });
        ['from','to'].forEach(key=>form.elements[key].disabled=true);
        form.addEventListener('submit',event=>{event.preventDefault();saveOptions();load();});
        id('options').addEventListener('change',event=>{
            saveOptions();
            if (event.target.name==='source') {
                sectionFilters.set(section,{source:event.target.value});
                id('options').replaceChildren();
            }
            if (event.target.name==='version') delete sectionFilters.get(section).release;
            load();
        });
        form.elements.compare.addEventListener('change',()=>{if(form.reportValidity())load();});
        id('export').hidden=!metadata.can_export;
        id('export').onclick=()=>{
            if (!payload) return;
            id('export-metrics').querySelectorAll('label').forEach(label=>label.remove());
            for (const metric of payload.metrics) {
                const label=make('label',null,'stats-check'), input=make('input');
                input.type='checkbox';input.name='metric';input.value=metric.id;
                label.append(input,document.createTextNode(metric.label));id('export-metrics').append(label);
            }
            id('export-form').elements.report.value='section';
            id('export-metrics').hidden=true;
            id('export-status').replaceChildren();
            id('export-dialog').showModal();
        };
        id('export-form').elements.report.onchange=event=>{id('export-metrics').hidden=event.target.value!=='indicators';};
        id('export-close').onclick=()=>id('export-dialog').close();
        id('export-form').onsubmit=async event=>{
            event.preventDefault();
            const data=new FormData(event.currentTarget), mode=data.get('report'), keys=data.getAll('metric');
            if (mode==='indicators' && !keys.length) {id('export-status').textContent='Selecciona al menos un indicador.';return;}
            const submit=event.submitter;
            submit.disabled=true;
            try {
                await api('exports',post({type:'estadisticas',format:data.get('format').toLowerCase(),filters:{
                    ...currentFilters(),report:mode==='all'?'all':section,...(mode==='indicators'?{indicator:keys.join(',')}:{})
                }}));
                const link=make('a','Consultar en Servicios del sistema');link.href=base+'services/?tab=exports';
                id('export-status').replaceChildren(document.createTextNode('Exportación en cola. '),link);
            } catch(error) {id('export-status').textContent=error.message;}
            finally {submit.disabled=false;}
        };
        window.addEventListener('sicrat:theme',()=>{for(const chart of rendered)chart.updateOptions(chartTheme(),false,false);});
        window.addEventListener('pagehide',event=>{if (!event.persisted) {request?.abort();dispose();}});
        activate(history.state?.territory && metadata.sections.some(part=>part.id==='territory') ? 'territory' : 'overview');
    }
    return {start:()=>init().catch(error=>flash(error.message))};
})();
