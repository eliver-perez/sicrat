const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate,pause}) => {
    const fixture = JSON.parse(fs.readFileSync(path.join(directory,'etapa3.json'),'utf8'));
    let checks = 0;
    const verify = (condition,message) => { assert.ok(condition,message); checks++; };
    const click = selector => evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
    const clickLabel = (root,label) => evaluate(`[...document.querySelectorAll(${JSON.stringify(root+' button')})]
        .find(button=>button.textContent.trim()===${JSON.stringify(label)} || button.getAttribute('aria-label')===${JSON.stringify(label)}).click()`);
    const shot = async name => {
        const {data} = await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,'etapa3-'+name+'.png'),Buffer.from(data,'base64'),{mode:0o600});
    };
    const setViewport = width => call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<768});
    const close = async ()=>{
        await evaluate(`[...document.querySelectorAll('#events-workspace dialog[open]')].at(-1).close()`);
        await waitFor('!document.querySelector("#events-workspace dialog")');
    };
    await call('Network.enable');
    await call('Network.setBlockedURLs',{urls:['https://tile.openstreetmap.org/*','https://api.geoapify.com/*','https://*.locationiq.com/*']});
    await navigate('/autenticacion/');
    const login = await evaluate(`(async()=>{
        const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};
        const response=await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({username:'administrador',password:' nueva contraseña '})});
        return {http:response.status,application:(await response.json()).status};
    })()`);
    verify(login.http===200 && login.application==='OK','Inicio de sesión de prueba.');
    const election = await evaluate(`(async()=>{
        const session=await fetch('/api/auth/me',{cache:'no-store'});
        if (!session.ok) return {session:session.status,election:null};
        const {data}=await session.json();
        const headers={'Content-Type':'application/json','X-CSRF-Token':data.csrf_token};
        const response=await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(fixture.process)}})});
        return {session:session.status,election:response.status};
    })()`);
    verify(election.session===200 && election.election===200,'Elección desechable seleccionada. '+JSON.stringify(election));
    if (fs.existsSync(path.join(directory,'geography.json'))) {
        await require('./geography-browser.js')({call,evaluate,waitFor,navigate,shot,click,verify,setViewport,directory,pause});
        if (process.argv.includes('--only-geography')) return checks;
    }
    await navigate('/operations/?module=eventos&event='+fixture.single);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Brigada en plaza")');
    await waitFor('document.querySelector("#events-participant-list tbody tr")');
    for (const width of [320,390,768,1280,1920]) {
        await setViewport(width);
        for (const theme of ['light','dark']) {
            await evaluate(`document.documentElement.dataset.theme=${JSON.stringify(theme)}`);
            await pause(100);
            verify(await evaluate('document.documentElement.scrollWidth <= innerWidth+1'),`Sin desbordamiento a ${width} px en ${theme}.`);
            const list = await evaluate('getComputedStyle(document.getElementById("events-choices")).display!=="none"');
            verify(list===(width>=1280),`Selector compacto a ${width} px.`);
            await shot('panel-'+width+'-'+theme);
        }
    }
    await setViewport(1280);
    await evaluate('document.documentElement.dataset.theme="light"');
    const late = await evaluate(`(async()=>{
        const app=window.SicratOperations, original=app.api.bind(app);
        app.api=async (path,...rest)=>{
            const result=await original(path,...rest);
            if (path===${JSON.stringify('operations/eventos/'+fixture.single)}) await new Promise(resolve=>setTimeout(resolve,350));
            return result;
        };
        try {
            const first=app.events.select(${JSON.stringify(fixture.single)});
            await new Promise(resolve=>setTimeout(resolve,20));
            const second=app.events.select(${JSON.stringify(fixture.none)});
            await Promise.all([first,second]);
            return document.querySelector('#events-heading h5').textContent;
        } finally { app.api=original; }
    })()`);
    verify(late.includes('Reunión sin sede'),'La respuesta retrasada del evento anterior se ignora.');
    await click(`[data-select-event="${fixture.single}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Brigada en plaza")');
    await evaluate(`const pfilter=document.querySelector('#events-participant-filter');pfilter.elements.search.value='Invitado';pfilter.requestSubmit()`);
    await waitFor('document.querySelectorAll("#events-participant-list tbody tr").length===1 && document.querySelector("#events-participant-list tbody").textContent.includes("Invitado de muestra")');
    await click(`[data-select-event="${fixture.none}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Reunión sin sede")');
    await waitFor('!document.querySelector("#events-participant-list[aria-busy=true]")');
    await click(`[data-select-event="${fixture.single}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Brigada en plaza")');
    await waitFor('!document.querySelector("#events-participant-list[aria-busy=true]")');
    verify(await evaluate('document.querySelector("#events-participant-filter").elements.search.value==="Invitado"'),'Se conserva la búsqueda del evento.');
    await clickLabel('#events-actions','Agregar participantes');
    await waitFor('document.querySelector("dialog[open] .events-selector tbody tr")');
    verify(await evaluate('document.querySelector("dialog[open] [name=external_name]").disabled && !document.querySelector("dialog[open] [name=external_name]").required'),'Campos externos ocultos y deshabilitados al abrir.');
    await click('dialog[open] [name=external]');
    verify(await evaluate('document.querySelector("dialog[open] [name=external_name]").required && !document.querySelector("dialog[open] [name=external_name]").disabled'),'Campos externos visibles al habilitar.');
    await evaluate('document.querySelector("dialog[open] [name=external_name]").value="Invitado descartado"');
    await click('dialog[open] [name=external]');
    verify(await evaluate('document.querySelector("dialog[open] [name=external_name]").value==="" && document.querySelector("dialog[open] [name=external_name]").disabled'),'Al ocultarlos se descartan los valores.');
    await evaluate('(()=>{const form=document.querySelector("dialog[open] .structure-branch-controls");form.elements.search.value="Prueba volumen";form.requestSubmit();})()');
    await waitFor('document.querySelector("dialog[open] .structure-branch-available h6").textContent.includes("2998")');
    await clickLabel('dialog[open] .structure-branch-available','Seleccionar página');
    await waitFor('document.querySelector("dialog[open] .structure-branch-selected h6").textContent.includes("(25)")');
    await clickLabel('dialog[open] .structure-branch-available','Siguiente');
    await waitFor('document.querySelector("dialog[open] .structure-branch-available nav, dialog[open] .structure-branch-available .ux-pagination").textContent.includes("Página 2")');
    await clickLabel('dialog[open] .structure-branch-available','Todos los resultados');
    await waitFor('document.querySelector("dialog[open] .structure-branch-selected h6").textContent.includes("2,998")');
    verify(await evaluate('document.querySelectorAll("dialog[open] .structure-branch-selected tbody tr").length===25'),'Todos los resultados usan lista seleccionada paginada.');
    await shot('seleccion-multiple');
    await close();
    await click(`[data-select-event="${fixture.event}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Feria futura")');
    await waitFor(`document.querySelector('#events-participant-list button[aria-label="Confirmar asistencia"]')`);
    await click('#events-participant-list button[aria-label="Confirmar asistencia"]');
    await waitFor('document.querySelector("#events-participant-list tbody")?.textContent.includes("Asistió")');
    verify(await evaluate('document.querySelector("#events-indicators").textContent.includes("Asistencias registradas1")'),'La acción rápida cambia fila e indicadores.');
    await click(`[data-select-event="${fixture.single}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Brigada en plaza")');
    await clickLabel('#events-actions','Consultar mapa');
    await waitFor('document.querySelector("dialog[open] .leaflet-marker-pane .events-map-pin")');
    await shot('mapa-individual');
    await close();
    await click('#events-map-all');
    await waitFor('document.querySelector("dialog[open] .structure-branch-available tbody tr")');
    await evaluate(`for(const id of ${JSON.stringify([fixture.single,fixture.map])}) document.querySelector('dialog[open] .structure-branch-available tr[data-value="'+id+'"]').click()`);
    await waitFor('document.querySelector("dialog[open] .structure-branch-selected h6").textContent.includes("(2)")');
    await clickLabel('dialog[open]','Actualizar mapa');
    await waitFor('document.querySelectorAll("dialog[open] .leaflet-marker-pane .events-map-pin").length===2');
    await waitFor('!document.querySelector("dialog[open] details").open');
    await shot('mapa-multiple');
    await click('dialog[open] [name=points]');
    await waitFor('!document.querySelector("dialog[open] .leaflet-marker-pane .events-map-pin")');
    verify(await evaluate('document.querySelector("dialog[open] .events-map-key").hidden'),'La capa y la leyenda de sedes se ocultan juntas.');
    await click('dialog[open] [name=points]');
    await close();
    verify(await evaluate('!document.querySelector(".events-map-canvas")'),'Se liberó el mapa al cerrar.');
    await click(`[data-select-event="${fixture.coverage}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Cobertura territorial")');
    await clickLabel('#events-actions','Consultar mapa');
    await waitFor('document.querySelector("dialog[open] .events-map-body tbody")?.textContent.includes("Municipio de prueba")');
    verify(await evaluate('!document.querySelector("dialog[open] .events-map-body tbody").textContent.includes("Municipio pequeño")'),'El mapa muestra sólo los municipios publicables.');
    await evaluate('document.querySelector("dialog[open] .events-map-body section").scrollIntoView({block:"end"})');
    await shot('cobertura-territorial');
    await close();
    await click(`[data-select-event="${fixture.single}"]`);
    await waitFor('document.querySelector("#events-heading h5")?.textContent.includes("Brigada en plaza")');
    await clickLabel('#events-actions','Importar participantes');
    await waitFor('document.querySelector("dialog[open] input[type=file]")');
    const {root} = await call('DOM.getDocument');
    const result = await call('DOM.querySelector',{nodeId:root.nodeId,selector:'dialog[open] input[type=file]'});
    const geoFixture=path.join(directory,'geography.json');
    const geoSample=fs.existsSync(geoFixture) && JSON.parse(fs.readFileSync(geoFixture,'utf8'));
    if (geoSample) {
        const unique=path.join(directory,'grupos.csv');
        const rows=fs.readFileSync(fixture.fixture,'utf8').trim().split(/\r?\n/);
        fs.writeFileSync(unique,rows.map((row,i)=>row+(i===0?',Colonia,Municipio':',Barrio sin clasificar,'+geoSample.city)).join('\n')+'\n',{mode:0o600});
        fixture.fixture=unique;
    }
    await call('DOM.setFileInputFiles',{nodeId:result.nodeId,files:[fixture.fixture]});
    await clickLabel('dialog[open]','Relacionar columnas');
    await waitFor('document.querySelector("dialog[open] select[name=last_name]")');
    await evaluate(`(()=>{const form=document.querySelector('dialog[open] form');form.elements.name.value='0';form.elements.last_name.value='1';form.elements.code.value='2';form.elements.code.dispatchEvent(new Event('change',{bubbles:true}));form.elements.email.value='3';})()`);
    await evaluate('document.querySelector("dialog[open] fieldset legend").scrollIntoView({block:"center"})');
    await pause(300);
    if (geoSample) await evaluate(`(()=>{const form=document.querySelector('dialog[open] form');form.elements.neighborhood.value='4';form.elements.municipality.value='5';return true})()`);
    await shot('columnas-plantilla');
    await clickLabel('dialog[open]','Previsualizar filas');
    await waitFor('document.querySelectorAll("dialog[open] .events-import-review fieldset").length===6');
    await click('dialog[open] details summary');
    if (geoSample) {
        await waitFor('document.querySelector("dialog[open] details")?.textContent.includes("Barrio sin clasificar")');
        await evaluate('document.querySelector("dialog[open] details").scrollIntoView({block:"start"})');
        await pause(300);
        await shot('grupos-geograficos');
        await clickLabel('dialog[open] details','Dejar pendiente');
        verify(await evaluate('document.querySelectorAll("dialog[open] .events-import-review fieldset").length===6'),'La revisión geográfica conserva las decisiones de identidad.');
    }
    await waitFor('document.querySelector("dialog[open] details")?.textContent.includes("Sin decisiones pendientes")');
    await shot('revision-importacion');
    await setViewport(390);
    await evaluate("document.documentElement.dataset.theme='dark'");
    await shot('revision-movil-oscuro');
    await setViewport(1280);
    await evaluate("document.documentElement.dataset.theme='light'");
    await close();
    await call('Browser.grantPermissions',{permissions:['geolocation'],origin:await evaluate('location.origin')});
    await call('Emulation.setGeolocationOverride',{latitude:25.6701,longitude:-100.309,accuracy:14});
    await evaluate(`SicratOperations.events.edit(${JSON.stringify(fixture.single)})`);
    await waitFor('document.querySelector("dialog[open] [name=location_mode_ui]")');
    await evaluate(`(()=>{const field=document.querySelector('dialog[open] [name=location_mode_ui]');field.closest('details').open=true;
        field.value='point';field.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    await waitFor('document.querySelector("dialog[open] .person-location-map .leaflet-map-pane")');
    await clickLabel('dialog[open]','Usar mi ubicación actual');
    await waitFor('document.querySelector("dialog[open] [name=latitude]")?.value==="25.6701000"');
    await shot('seleccion-gps');
    await clickLabel('dialog[open]','Guardar cambios');
    await waitFor('!document.querySelector("#events-workspace dialog")');
    const gps = await evaluate(`SicratOperations.api('operations/eventos/'+${JSON.stringify(fixture.single)})`);
    verify(gps.origen_ubicacion==='gps' && Number(gps.precision_metros)===14,'La captura GPS comparte Leaflet y conserva su precisión.');
    await click('#operation-settings');
    await waitFor('document.querySelector("dialog[open] tbody")?.textContent.includes("Brigada comunitaria")');
    await shot('tipos');
    await close();
    verify(await evaluate(`performance.getEntriesByType('resource').every(r=>!/(geoapify|locationiq)/i.test(r.name))`),'La visualización no vuelve a geocodificar.');
    await navigate('/persons/');
    await waitFor("document.querySelector('#merge-compare') && document.querySelectorAll('#select-filter-section option').length>1 && document.querySelectorAll('.merge-check').length>=3 && !searching");
    await evaluate("document.querySelector('#field-filter-search').value='Prueba volumen';document.querySelector('#btn-filter-search')?.click()");
    await waitFor("!searching && document.querySelectorAll('.merge-check').length>=3 && document.querySelector('#table-persons tbody').textContent.includes('Prueba volumen')");
    await evaluate("[...document.querySelectorAll('.merge-check')].slice(0,3).forEach(c=>c.click())");
    await click('#merge-compare');
    await waitFor("document.querySelector('#merge-panel[open] .merge-grid')");
    for (const width of [390,1280]) {
        await setViewport(width);
        for (const theme of ['light','dark']) {
            await evaluate('document.documentElement.dataset.theme='+JSON.stringify(theme));
            await pause(250);
            verify(await evaluate("document.querySelector('#merge-panel').scrollWidth<=innerWidth"),'Comparador adaptable.');
            await shot('comparador-'+width+'-'+theme);
        }
    }
    return checks;
};
