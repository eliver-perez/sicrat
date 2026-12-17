'use strict';
(() => {
    const tab = document.getElementById('administration-tab-territory');
    const form = document.getElementById('territory-admin-form');
    if (!tab || !form) return;
    const status = document.getElementById('territory-admin-status');
    const rows = document.querySelector('#territory-admin-versions tbody');
    const fields = form.elements;
    const choices = new Map();
    const number = new Intl.NumberFormat('es-MX');
    const types = {estado:'Entidad',municipio:'Municipios geoestadísticos',municipio_electoral:'Municipios electorales',
        distrito_local:'Distritos locales',distrito_federal:'Distritos federales',seccion:'Secciones',localidad:'Localidades'};
    let cancellation, started = false;
    const node = (tag,text) => {const element=document.createElement(tag);if(text!=null)element.textContent=text;return element;};
    const size = bytes => bytes>=1048576 ? `${number.format(Math.round(bytes/10485.76)/100)} MiB` : `${number.format(Math.ceil(bytes/1024))} KiB`;
    const path = selection => '/administration?'+window.SicratTerritory.params(selection);
    const context = () => ({organization:fields.organization.value,process:fields.process.value});
    function render(data) {
        const releases = new Map();
        rows.replaceChildren();
        for (const item of data.releases) {
            const row = node('tr');
            const counts = Object.entries(item.layers).map(([key,layer])=>`${types[key]} · ${number.format(layer.count)}${key==='municipio' || key==='seccion' ? ` (${layer.linked} vínculos internos)` : ''}`);
            const validation = item.validation.status==='legacy' ? 'Verificada en Etapa 6' : `Verificada · ${item.validation.repairs?.length ?? 0} reparaciones · ${item.validation.pending ?? 0} relaciones pendientes`;
            const cutoff = item.cutoff ?? (item.catalog_cutoff ? `Vectorial por confirmar\nCatálogo ${item.catalog_cutoff}` : 'Por confirmar');
            for (const value of [item.name,`${item.source} · ${item.version}`,cutoff,item.status,counts.join('\n'),
                number.format(item.relations),size(item.bytes),item.imported,validation]) {
                const cell = node('td',value); cell.style.whiteSpace='pre-line'; row.append(cell);
            }
            rows.append(row);
            if (item.status==='preparada') continue;
            if (!releases.has(item.state)) releases.set(item.state,[]);
            releases.get(item.state).push(item);
        }
        const organization = data.organization || data.organizations[0]?.id;
        fields.organization.replaceChildren(...data.organizations.map(entry=>new Option(entry.name,entry.id)));
        fields.organization.value=organization ?? '';
        fields.process.replaceChildren(new Option('Toda la organización',''),...data.elections.filter(entry=>String(entry.organization)===String(organization))
            .map(entry=>new Option(entry.name,entry.id)));
        fields.process.value=data.process ?? '';
        fields.inherit.checked=data.selection===null;
        fields.states.replaceChildren(node('legend','Entidades y versiones preferidas'));
        choices.clear();
        for (const [state,versions] of releases) {
            const block = node('div');
            const title = node('label',versions[0].name); title.className='territory-field';
            const enabled = node('input'); enabled.type='checkbox'; enabled.checked=Boolean(data.selection?.[state]);
            title.prepend(enabled); block.append(title);
            const pins = new Map();
            for (const source of new Set(versions.map(entry=>entry.source))) {
                const label=node('label',`Versión ${source}`); label.className='territory-field';
                const select=node('select');
                select.append(new Option(versions.some(row=>row.source===source && row.status==='activa') ? 'Versión activa' : 'Sin versión preferida',''),...versions.filter(row=>row.source===source).map(row=>{
                    const option=new Option(row.version,row.version);
                    option.disabled=Boolean(data.process && source==='INE' && !row.process_evidence);
                    return option;
                }));
                select.value=data.selection?.[state]?.[source] ?? '';
                label.append(select); block.append(label); pins.set(source,select);
            }
            choices.set(state,{enabled,pins});
            enabled.onchange = ()=>pins.forEach(select=>select.disabled=!enabled.checked);
            enabled.onchange(); fields.states.append(block);
        }
        fields.states.disabled=fields.inherit.checked;
    }
    async function load(selection = context(), data) {
        cancellation?.abort(); cancellation=new AbortController();
        const {signal}=cancellation;
        status.textContent='Consultando configuración territorial…';
        try {
            const result=await window.SicratTerritory.api(path(selection),{signal,data});
            if (signal.aborted) return;
            render(result); status.textContent=data ? 'Configuración guardada.' : '';
        } catch (error) {if (!signal.aborted) status.textContent=error.message;}
    }
    function start() {
        if (!started) {started=true; load({});}
    }
    tab.addEventListener('click',start);
    new MutationObserver(()=>{if (!document.getElementById('administration-territory').hidden) start();})
        .observe(document.getElementById('administration-territory'),{attributes:true,attributeFilter:['hidden','class']});
    fields.organization.onchange=()=>load({organization:fields.organization.value});
    fields.process.onchange=()=>load();
    fields.inherit.onchange=()=>{fields.states.disabled=fields.inherit.checked;};
    form.onsubmit=event=>{
        event.preventDefault();
        const selection={};
        for (const [state,{enabled,pins}] of choices) {
            if (enabled.checked) selection[state]=Object.fromEntries([...pins].filter(([,select])=>select.value).map(([source,select])=>[source,select.value]));
        }
        load(context(),{selection:fields.inherit.checked ? null : selection});
    };
})();
