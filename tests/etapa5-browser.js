const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');

module.exports=async ({base,directory,call,evaluate,waitFor,navigate,pause})=>{
    const fixture=JSON.parse(fs.readFileSync(path.join(directory,'etapa5.json'),'utf8'));
    let checks=0;
    const verify=(value,message)=>{assert.ok(value,message);checks++;};
    const json=JSON.stringify;
    const click=selector=>evaluate(`document.querySelector(${json(selector)}).click()`);
    const button=(target,label)=>evaluate(`[...document.querySelectorAll(${json(target+' button')})]
        .find(button=>button.textContent.trim()===${json(label)} || button.getAttribute('aria-label')===${json(label)}).click()`);
    const route=(entity,id='')=>navigate('/operations/?module='+entity+(id ? '&record='+id : ''));
    const hints=(selector,content)=>waitFor(`document.querySelector(${json(selector)})?.innerText.includes(${json(content)})`);
    const viewport=width=>call('Emulation.setDeviceMetricsOverride',{width,height:980,deviceScaleFactor:1,mobile:width<768});
    const theme=value=>evaluate(`document.documentElement.dataset.theme=${json(value)}`);
    const shot=async name=>{
        const image=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,'etapa5-'+name+'.png'),Buffer.from(image.data,'base64'),{mode:0o600});
    };
    const close=async ()=>{
        await evaluate("[...document.querySelectorAll('dialog[open]')].at(-1).close()");
        await waitFor("!document.querySelector('dialog[open]')");
    };
    const change=(selector,value)=>evaluate(`(()=>{const node=document.querySelector(${json(selector)});node.value=${json(value)};
        node.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    await call('Network.enable');
    await call('Browser.grantPermissions',{origin:base,permissions:['geolocation']});
    await call('Network.setBlockedURLs',{urls:['https://tile.openstreetmap.org/*','https://api.geoapify.com/*','https://*.locationiq.com/*']});
    await navigate('/autenticacion/');
    const post=(url,data)=>evaluate(`(async()=>{const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};
        return (await fetch(${json(url)},{method:'POST',headers,body:JSON.stringify(${json(data)})})).status;})()`);
    verify(await post('/api/auth/login',{username:'administrador',password:' nueva contraseña '})===200,'Inicio de sesión de Chrome.');
    await navigate('/');
    verify(await post('/api/auth/election',{process:fixture.election})===200,'Elección sintética seleccionada.');
    await route('peticiones',fixture.case);
    await hints('#records-detail','Iluminación en la plaza');
    await waitFor("document.querySelector('#records-indicators').textContent.includes('Resolución')");
    for (const width of [320,390,768,1280,1920]) {
        await viewport(width);
        for (const value of ['light','dark']) {
            await theme(value);
            await evaluate(`document.getElementById('records-indicator-panel').open=false;window.scrollTo(0,0);`);
            await pause(220);
            verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),`Sin desborde a ${width} px en ${value}.`);
            verify(await evaluate("getComputedStyle(document.getElementById('records-toggle-list')).display!=='none'")===(width<1280),'Selector compacto según el ancho.');
            await shot('peticiones-'+width+'-'+value);
        }
    }
    await viewport(1280);await theme('light');
    await evaluate("document.getElementById('records-indicator-panel').open=true");
    await shot('indicadores');
    await evaluate("document.getElementById('records-indicator-panel').open=false");
    const stale=await evaluate(`(async()=>{
        const app=SicratOperations,original=app.api.bind(app);
        app.api=async (path,...args)=>{const result=await original(path,...args);
            if(path===${json('operations/peticiones/'+fixture.other)}) await new Promise(done=>setTimeout(done,450));return result;};
        await Promise.all([app.records.open(${json(fixture.other)}),app.records.open(${json(fixture.case)})]);
        app.api=original;
        return document.querySelector('#records-detail h5').textContent;
    })()`);
    verify(stale==='Iluminación en la plaza','Una respuesta tardía conserva la selección vigente.');
    await evaluate("document.querySelector('#records-detail details:last-child').scrollIntoView({block:'center'})");
    await hints('#records-detail','Se inspeccionó la luminaria');
    await shot('seguimiento-y-historial');
    await evaluate(`[...document.querySelectorAll('#records-detail details')].find(panel=>panel.querySelector('summary').textContent==='Evidencias').open=true`);
    await hints('#records-detail','muestra-publica.png');
    await evaluate(`[...document.querySelectorAll('#records-detail summary')].find(summary=>summary.textContent==='Evidencias').scrollIntoView({block:'center'})`);
    await shot('evidencia-protegida');
    await evaluate("document.querySelector('#records-detail summary').scrollIntoView({block:'center'})");
    await shot('detalle-y-seguimiento');
    await click('#operation-settings');
    await hints('dialog[open]','Alumbrado municipal');
    await shot('catalogo-categorias');await close();
    await evaluate('window.scrollTo(0,0)');
    await button('#records-views','Mapa');
    await waitFor("document.querySelector('#records-map .leaflet-container')");
    await waitFor("document.querySelectorAll('#records-map .leaflet-marker-icon').length>0");
    await shot('peticiones-mapa');
    await click('#records-map .leaflet-marker-icon');
    await waitFor("document.querySelector('#records-map .leaflet-popup')");
    if (await evaluate("!![...document.querySelectorAll('#records-map .leaflet-popup button')].find(b=>b.textContent==='Ver registros')")) {
        await button('#records-map .leaflet-popup','Ver registros');
    }
    await hints('#records-map .leaflet-popup','Ver petición');
    await hints('#records-map .leaflet-popup','PET-');
    verify(await evaluate("document.querySelector('#records-map .leaflet-popup').textContent.includes('Estado')"),'Popup identifica el folio y el estado.');

    await evaluate("document.querySelector('#records-map .leaflet-container').scrollIntoView({block:'center'})");
    await shot('mapa-popup');
    const mapPosition=await evaluate('JSON.parse(sessionStorage.getItem(Object.keys(sessionStorage).find(key=>key.endsWith(".peticiones")))).map.position');
    await button('#records-map .leaflet-popup','Ver petición');
    verify(await evaluate("document.querySelector('#records-workspace').dataset.view==='map'"),'Abrir el detalle mantiene la vista cartográfica.');
    verify(JSON.stringify(await evaluate('JSON.parse(sessionStorage.getItem(Object.keys(sessionStorage).find(key=>key.endsWith(".peticiones")))).map.position'))===JSON.stringify(mapPosition),'El detalle conserva zoom y centro.');
    await evaluate("document.querySelector('#records-filter-options details').open=true");
    await button('#records-filter-options','Seleccionar coincidencias');
    await waitFor("document.querySelectorAll('#records-filter-options .op-picker-chosen button').length>=3");
    await evaluate("document.querySelector('#records-filter-options').scrollIntoView({block:'center'})");
    await shot('mapa-seleccion-categorias');
    await button('#operation-filter .operation-filter-actions','Buscar');
    await waitFor("SicratOperations.filters.category.length>=3");
    await button('#records-views','Lista');
    verify(await evaluate("SicratOperations.filters.category.length>=3"),'Lista y mapa conservan el mismo filtro de categorías.');

    await waitFor("!document.querySelector('#records-map .leaflet-map-pane')");
    await button('#records-views','Limpiar filtros');
    await waitFor("document.querySelectorAll('#records-filter-options .op-picker-chosen button').length===0");

    await evaluate(`SicratOperations.records.open(${json(fixture.open)})`);
    await button('#records-detail','Editar gestión');
    await waitFor("document.querySelector('dialog[open] select[name=priority]') && [...document.querySelectorAll('dialog[open] label')].some(label=>label.textContent.startsWith('Municipio declarado'))");
    await change('dialog[open] select[name=priority]','ALTA');
    await evaluate(`(async()=>{
        const app=SicratOperations,original=app.api.bind(app);
        app.api=async (path,method,...args)=>{
            if (path===${json('operations/peticiones/'+fixture.other)}) await new Promise(done=>setTimeout(done,600));
            return original(path,method,...args);
        };
        [...document.querySelectorAll('dialog[open] button')].find(button=>button.textContent==='Guardar cambios').click();
        await app.records.open(${json(fixture.other)});
        app.api=original;
    })()`);
    await waitFor("!document.querySelector('dialog[open]')");
    verify(await evaluate(`SicratOperations.selected===${json(fixture.other)}`),'Guardar y consultar otro registro mantiene la selección más reciente.');
    await evaluate(`SicratOperations.records.open(${json(fixture.open)})`);
    await button('#records-detail','Cancelar registro');
    await hints('dialog[open]','Motivo de cancelación');
    await change('dialog[open] textarea[name=reason]','Verificación visual ficticia');
    await shot('cancelacion-formulario');
    await button('dialog[open]','Cancelar registro');
    await waitFor("document.body.innerText.includes('¿Confirmas la cancelación definitiva')");
    await shot('cancelacion-confirmacion');
    await evaluate("document.querySelector('.swal2-cancel')?.click()");
    await close();
    await viewport(320);
    await click('#operation-new');
    await waitFor("document.querySelector('dialog[open] input[name=title]')");
    verify(await evaluate(`(()=>{const r=document.querySelector('dialog[open] button[type=submit]').getBoundingClientRect();
        return r.top>=0 && r.bottom<=innerHeight;})()`),'El pie de guardado se mantiene visible a 320 px.');
    await shot('formulario-movil');
    await viewport(1280);
    await waitFor("document.querySelector('dialog[open] select[name=location_mode_ui]') || document.querySelector('dialog[open] .person-map-section select')");
    const locator="dialog[open] select[name=location_mode_ui]";
    await evaluate("document.querySelectorAll('dialog[open] details').forEach(d=>d.open=true)");
    await change(locator,'point');
    await waitFor("document.querySelector('dialog[open] .person-map-section input[name=latitude]')");
    await call('Emulation.setGeolocationOverride',{latitude:19.4471,longitude:-99.1511,accuracy:19});
    await evaluate("document.querySelector('dialog[open] .person-map-section .sicrat-map-shell')?.closest('details')?.setAttribute('open','')");
    await evaluate("document.querySelectorAll('dialog[open] .person-map-section details').forEach(details=>details.open=true)");
    await waitFor("document.querySelector('dialog[open] .person-map-section .leaflet-container')");
    await evaluate("document.querySelector('dialog[open] .person-map-section').scrollIntoView({block:'center'})");
    await shot('captura-ubicacion');
    await waitFor("[...document.querySelectorAll('dialog[open] button')].some(button=>button.textContent.includes('Usar mi ubicación actual')&&!button.disabled)");
    const gps=await evaluate(`(()=>{const button=[...document.querySelectorAll('dialog[open] button')].find(el=>/ubicación actual|usar gps/i.test(el.textContent));
        button?.click();return !!button;})()`);
    verify(gps,'Captura GPS accesible.');
    await waitFor("Number(document.querySelector('dialog[open] input[name=latitude]').value)===19.4471");
    await shot('gps-emulado');
    await close();
    await route('incidencias',fixture.incident);
    await hints('#records-detail','Reporte público QA1212');
    await shot('incidencias');
    const widths=[320,390,768,1280,1920];
    for (const width of widths) {
        await viewport(width);
        for (const value of ['light','dark']) {
            await theme(value);
            verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),`Incidencias se adapta a ${width} px en ${value}.`);
        }
    }
    await viewport(1280);await theme('light');
    await route('interacciones');
    await waitFor("document.querySelector('#records-indicators').textContent.includes('Personas únicas')");
    await shot('interacciones');
    for (const width of widths) {
        await viewport(width);
        for (const value of ['light','dark']) {
            await theme(value);
            verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),`Interacciones se adapta a ${width} px en ${value}.`);
        }
    }
    await viewport(1280);await theme('light');
    await evaluate(`SicratOperations.records.open(${json(fixture.interaction)})`);
    await hints('dialog[open]','Atención bibliotecaria QA1212');
    verify(await evaluate("document.querySelector('#operation-tab-actions').hidden"),'La ficha cronológica oculta la pestaña vacía.');
    await shot('interaccion-ficha');
    await click('#operation-tab-history');
    await hints('dialog[open]','Seguimiento');
    await shot('interaccion-historial');await close();
    await button('#records-views','Mapa');
    await waitFor("document.querySelectorAll('#records-map .leaflet-marker-icon').length>0");
    await theme('dark');await shot('interacciones-mapa-oscuro');
    await button('#records-views','Lista');
    await waitFor("!document.querySelector('#records-map .leaflet-map-pane')");
    return checks;
};
