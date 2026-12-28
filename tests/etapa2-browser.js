const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate,pause}) => {
    const fixture = JSON.parse(fs.readFileSync(path.join(directory,'etapa2.json'),'utf8'));
    let checks = 0;
    const check = (value,message) => { assert.ok(value,message); checks++; };
    const click = selector => evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
    const shot = async name => {
        const {data} = await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,`etapa2-${name}.png`),Buffer.from(data,'base64'),{mode:0o600});
    };
    const setViewport = width => call('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width<768});
    const theme = async value => {
        if (await evaluate(`document.documentElement.dataset.theme!==${JSON.stringify(value)}`)) await click('#light-dark-mode');
        await waitFor(`document.documentElement.dataset.theme===${JSON.stringify(value)}`);
    };
    await navigate('/autenticacion/');
    const login = await evaluate(`(async ()=> {
        const csrf=document.querySelector('meta[name="csrf-token"]').content;
        const response=await fetch('/api/auth/login',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
            body:JSON.stringify({username:'administrador',password:' nueva contraseña '})});
        return response.status;
    })()`);
    check(login===200,'Cuenta ficticia de administrador.');
    await navigate('/persons/');
    await waitFor('typeof openPerson==="function" && document.getElementById("select-persons-organization").options.length>=1');
    await evaluate(`openPerson(${JSON.stringify(fixture.person)}); true`);
    await waitFor('document.querySelector("#person-consult .person-photo img")?.naturalWidth===240');
    check(await evaluate('document.querySelector("#person-consult .person-photo img").src.includes("/media/")'),'Vista protegida en ficha.');
    await click('[data-detail-page=photos]');
    await waitFor("document.querySelector('#person-gallery .gallery-preview img')?.naturalWidth>0");
    await click('#person-gallery .gallery-preview');
    await waitFor("document.querySelector('#person-gallery .gallery-reader img')?.naturalWidth===600");
    await shot('galeria-ampliada');
    await evaluate('document.querySelector("#person-gallery .gallery-reader button").click()');
    const picker=await call('DOM.getDocument');
    const upload=await call('DOM.querySelector',{nodeId:picker.root.nodeId,selector:'#person-gallery input[multiple]'});
    await call('DOM.setFileInputFiles',{nodeId:upload.nodeId,files:[fixture.photo,fixture.photo]});
    await waitFor("document.querySelectorAll('#person-gallery .person-gallery-card').length===4");
    await evaluate('Array.from(document.querySelectorAll("#person-gallery button")).find(b=>b.textContent.includes("Usar de perfil")).click()');
    await waitFor("document.querySelector('#person-gallery .gallery-preview img')?.naturalWidth===240 && !document.querySelector('#person-gallery>div').inert");
    check(await evaluate('!document.querySelector("#person-gallery").hidden && document.querySelectorAll("#person-gallery .gallery-preview").length===4'),'La carga múltiple y el cambio de perfil mantienen abierta la galería.');
    await waitFor('Array.from(document.querySelectorAll("#person-gallery .gallery-preview img")).every(img=>img.naturalWidth>0)');
    await shot('galeria');
    await setViewport(390);
    await theme('dark');
    await pause(150);
    check(await evaluate('document.querySelector("#person-detail").scrollWidth<=document.querySelector("#person-detail").clientWidth+1'),
        'Galería móvil en tema oscuro sin desbordamiento horizontal.');
    await shot('galeria-movil-oscuro');
    await setViewport(1280);
    await theme('light');
    await evaluate('Array.from(document.querySelectorAll("#person-gallery button")).find(b=>b.textContent.includes("Encuadrar")).click()');
    await waitFor('document.querySelector("#person-gallery canvas") && document.querySelector("#person-gallery .gallery-reader img").naturalWidth');
    await waitFor('document.querySelector("#person-gallery .person-crop-panel")?.getBoundingClientRect().bottom<=innerHeight');
    await shot('galeria-encuadre');
    await evaluate('document.querySelector("#person-gallery input[type=range]").value=.85;document.querySelector("#person-gallery input[type=range]").dispatchEvent(new Event("input"))');
    await evaluate('Array.from(document.querySelectorAll("#person-gallery button")).find(b=>b.textContent.includes("Guardar encuadre")).click()');
    await waitFor('document.querySelectorAll("#person-gallery .person-gallery-card").length===4 && !document.querySelector("#person-gallery canvas")');
    check(await evaluate('document.querySelector("#person-gallery .gallery-preview img").naturalWidth===240'),'El reencuadre conserva la galería y el tamaño de la miniatura.');

    await click('[data-detail-page=structure]');
    await waitFor("document.querySelector('#person-coordination').textContent.trim().length>0");
    await shot('ficha-estructura');
    await click('[data-detail-page=record]');
    for (const width of [320,390,768,1280,1920]) {
        await setViewport(width);
        for (const mode of ['light','dark']) {
            await evaluate(`document.documentElement.dataset.theme=${JSON.stringify(mode)}`);
            await pause(120);
            check(await evaluate('document.querySelector("#person-detail").getBoundingClientRect().width<=innerWidth+1'),
                `Ficha dentro del ancho ${width} ${mode}.`);
            await shot(`ficha-${width}-${mode}`);
        }
    }
    await setViewport(390);
    await evaluate('document.documentElement.dataset.theme="light"');
    await click('#person-edit');
    await waitFor('document.querySelector("#person-edit-fields .person-photo input[type=file]")');
    const {root} = await call('DOM.getDocument');
    const {nodeId} = await call('DOM.querySelector',{nodeId:root.nodeId,selector:'#person-edit-fields .person-photo input[type=file]'});
    await call('DOM.setFileInputFiles',{nodeId,files:[fixture.photo]});
    await waitFor('document.querySelector("#person-edit-fields .person-photo canvas")?.hidden===false');
    check(await evaluate('document.querySelector("#person-edit-fields .person-photo canvas").width===96'),'Vista previa vertical.');
    await evaluate(`Array.from(document.querySelectorAll('#person-edit-fields button')).find(b=>b.textContent.includes('Descartar selección')).click()`);
    await evaluate("Array.from(document.querySelectorAll('#person-edit-fields button')).find(b=>b.textContent.includes('Seleccionar localidad')).click()");
    await waitFor('document.querySelector("#person-neighborhood-dialog select[aria-label=Estado]")?.options.length>1');
    await waitFor('document.querySelector("#person-neighborhood-dialog select[aria-label=Localidad]")?.value');
    await waitFor('document.querySelector("#person-neighborhood-dialog button[type=submit]")?.disabled===false');
    check(await evaluate('document.querySelector("#person-neighborhood-dialog select[aria-label=Colonia]").value===""'),
        'Selector confirma localidad sin colonia.');
    await shot('localidad-rural');
    await evaluate('document.getElementById("person-neighborhood-dialog").close(); document.getElementById("person-detail").close()');
    await navigate('/administration/?tab=photos');
    await waitFor("document.querySelector('#photo-settings [name=edge]')?.value==='1920'");
    check(await evaluate("document.querySelector('#photo-settings [name=count]').value==='10'"),'Límites de galería del Superadministrador.');
    await shot('configuracion-fotos');
    await navigate('/administration/?tab=geocoding');
    await waitFor('document.querySelectorAll("#geocoding-providers section").length===2');
    check(await evaluate('document.getElementById("geocoding-providers").textContent.includes("Saldo del proveedor")'),'Panel de cuotas.');
    await evaluate(`(()=>{const field=document.getElementById('geocoding-organization');field.value=${JSON.stringify(fixture.organization)}; field.dispatchEvent(new Event('change'));})()`);
    await waitFor('document.getElementById("geocoding-locations").textContent.includes("Escuela pública de Arcabuz")');
    for (const width of [320,390,768,1280,1920]) {
        await setViewport(width);
        for (const mode of ['light','dark']) {
            await theme(mode);
            await pause(120);
            check(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),`Panel sin desbordamiento ${width} ${mode}.`);
            await shot(`configuracion-${width}-${mode}`);
        }
    }
    await setViewport(1280);
    await theme('light');
    const response = await evaluate(`SicratPhase3.request('organizations/'+${JSON.stringify(fixture.organization)}+'/geocoding/batches/'+${JSON.stringify(fixture.lot)}).then(r=>r.data.state)`);
    check(response==='completado','Estado persistente visible desde el navegador.');
    await click(`#geocoding-batches button[data-batch="${fixture.lot}"]`);
    await waitFor('document.getElementById("geocoding-review").open && document.getElementById("geocoding-review-body").textContent.includes("Progreso") || document.getElementById("geocoding-review-title").textContent==="Progreso de geocodificación"');
    await evaluate('Array.from(document.querySelectorAll("#geocoding-review-body tbody tr")).find(row=>row.textContent.includes("Escuela pública de Arcabuz")).querySelector("button").click()');
    await waitFor('document.getElementById("geocoding-review-body").textContent.includes("Dirección interpretada")');
    const mapSelector = '#geocoding-suggestion-0';
    for (let repeat=0;repeat<2;repeat++) {
        await evaluate(`document.querySelector('${mapSelector}').closest('details').open=true`);
        await waitFor(`document.querySelector('${mapSelector} .leaflet-marker-pane .sicrat-map-suggestion')`);
        check(await evaluate('document.querySelectorAll("#geocoding-suggestion-0 .leaflet-map-pane").length===1'),'Mapa sin instancias duplicadas.');
        if (repeat===0) {
            await evaluate(`document.querySelector('${mapSelector}').scrollIntoView({block:'center'})`);
            await pause(180);
            await shot('revision-mapa');
        }
        await evaluate("Array.from(document.querySelectorAll('#geocoding-review-body button')).find(b=>b.textContent.includes('Volver al progreso')).click()");
        await waitFor('!document.querySelector("#geocoding-suggestion-0") && document.getElementById("geocoding-review-title").textContent==="Progreso de geocodificación"');
        await evaluate('Array.from(document.querySelectorAll("#geocoding-review-body tbody tr")).find(row=>row.textContent.includes("Escuela pública de Arcabuz")).querySelector("button").click()');
        await waitFor('document.querySelector("#geocoding-suggestion-0")');
    }
    await click('#geocoding-close');
    await waitFor('!document.getElementById("geocoding-review").open && !document.querySelector("#geocoding-suggestion-0")');
    await call('Browser.grantPermissions',{permissions:['geolocation'],origin:await evaluate('location.origin')});
    await call('Emulation.setGeolocationOverride',{latitude:26.31,longitude:-99.31,accuracy:12});
    await evaluate('Array.from(document.querySelectorAll("#geocoding-locations tbody tr")).find(row=>row.textContent.includes("Otra referencia pública")).querySelector("button").click()');
    await waitFor('document.getElementById("geocoding-review").open');
    await evaluate('Array.from(document.querySelectorAll("#geocoding-review-body button")).find(b=>b.textContent.includes("Seleccionar en mapa")).click()');
    await waitFor('document.querySelector("#geocoding-manual-map .leaflet-map-pane")');
    await evaluate('Array.from(document.querySelectorAll("#geocoding-review-body button")).find(b=>b.textContent.includes("Usar mi ubicación actual")).click()');
    await waitFor('document.querySelector("#geocoding-manual-map .leaflet-marker-pane .person-map-pin")');
    check(await evaluate('document.getElementById("geocoding-review-body").textContent.includes("Puedes ajustar el punto")'),
        'GPS emulado actualiza el marcador dentro del modal.');
    await evaluate('document.querySelector("#geocoding-manual-map").dispatchEvent(new MouseEvent("click",{bubbles:true,clientX:280,clientY:440}))');
    check(await evaluate('document.querySelectorAll("#geocoding-manual-map .leaflet-marker-pane .person-map-pin").length===1'),
        'Selección manual actualiza el marcador compartido.');
    check(await evaluate("performance.getEntriesByType('resource').every(r=>!['api.geoapify.com','us1.locationiq.com'].includes(new URL(r.name).hostname))"),
        'Las coordenadas guardadas y la selección en mapa no llaman al geocodificador desde el navegador.');
    return checks;
};
