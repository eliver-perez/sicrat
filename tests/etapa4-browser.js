const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate,pause}) => {
    const fixture=JSON.parse(fs.readFileSync(path.join(directory,'etapa4.json'),'utf8'));
    let checks=0;
    const verify=(condition,message)=>{assert.ok(condition,message);checks++;};
    const hit=selector=>evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
    const visible=text=>waitFor(`document.querySelector('#work-panel')?.innerText.includes(${JSON.stringify(text)})`);
    const button=(root,label)=>evaluate(`[...document.querySelectorAll(${JSON.stringify(root+' button')})]
        .find(button=>button.textContent.trim()===${JSON.stringify(label)} || button.getAttribute('aria-label')===${JSON.stringify(label)}).click()`);
    const viewport=width=>call('Emulation.setDeviceMetricsOverride',{width,height:960,deviceScaleFactor:1,mobile:width<768});
    const theme=value=>evaluate(`document.documentElement.dataset.theme=${JSON.stringify(value)}`);
    const shot=async name=>{
        const {data}=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,'etapa4-'+name+'.png'),Buffer.from(data,'base64'),{mode:0o600});
    };
    const route=(entity,id)=>navigate('/operations/?module='+entity+'&record='+id);
    const close=async()=>{
        await evaluate("[...document.querySelectorAll('dialog[open]')].at(-1).close()");
        await waitFor("!document.querySelector('dialog[open]')");
    };

    await call('Network.enable');
    await call('Network.setBlockedURLs',{urls:['https://tile.openstreetmap.org/*','https://api.geoapify.com/*','https://*.locationiq.com/*']});
    await navigate('/autenticacion/');
    const login=await evaluate(`(async()=>{
        const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};
        return (await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({username:'administrador',password:' nueva contraseña '})})).status;
    })()`);
    verify(login===200,'Inicio de sesión en Chrome.');
    await navigate('/');
    verify(await evaluate(`(async()=>{const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content};
        return (await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(fixture.process)}})})).status===200;
    })()`),'Elección de pruebas seleccionada.');
    await route('encuestas',fixture.recent);
    await visible('Lector QA1212');
    for (const width of [320,390,768,1280,1920]) {
        await viewport(width);
        for (const value of ['light','dark']) {
            await theme(value);
            await pause(290);
            verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),'Sin desbordamiento a '+width+' px en '+value+'.');
            verify(await evaluate("getComputedStyle(document.getElementById('work-toggle-list')).display!=='none'") === (width<1280),'Selector responsivo a '+width+' px.');
            await shot('encuestas-'+width+'-'+value);
        }
    }
    await viewport(1280); await theme('light');
    const latest=await evaluate(`(async()=>{
        const app=SicratOperations, original=app.api.bind(app);
        app.api=async(path,...args)=>{
            const result=await original(path,...args);
            if(path===${JSON.stringify('operations/encuestas/'+fixture.anonymous)}) await new Promise(resolve=>setTimeout(resolve,350));
            return result;
        };
        await Promise.all([app.workspace.open(${JSON.stringify(fixture.anonymous)}),app.workspace.open(${JSON.stringify(fixture.recent)})]);
        app.api=original;
        return document.querySelector('#work-panel h5').textContent;
    })()`);
    verify(latest.includes('Servicios de biblioteca'),'La respuesta tardía no reemplaza la última selección.');
    await button('#work-panel','Consultar respuesta');
    await waitFor("document.querySelector('dialog[open]')?.innerText.includes('¿Usó la biblioteca?')");
    verify(await evaluate("!document.querySelector('dialog[open]').innerText.includes('Pregunta de la versión posterior')"),'La consulta de Chrome conserva la versión original.');
    await shot('respuesta-historica'); await close();
    await visible('Lector QA1212');
    await evaluate(`document.querySelector('#work-panel select[name=version]').value=${JSON.stringify(fixture.survey)};
        document.querySelector('#work-panel select[name=version]').dispatchEvent(new Event('change'));`);
    await waitFor("document.querySelector('#work-panel select[name=version]')?.value==="+JSON.stringify(fixture.survey));
    await button('#work-panel','Resultados');
    await visible('Capturas completadas publicadas');
    await waitFor("document.querySelector('#work-panel .apexcharts-canvas')");
    await evaluate("document.querySelector('.work-chart').scrollIntoView({block:'center'})");
    await shot('resultados-light');
    await theme('dark'); await button('#work-panel','Capturas'); await visible('Lector QA1212');
    verify(await evaluate("document.querySelectorAll('#work-panel .apexcharts-canvas').length===0"),'Salir de Resultados libera las gráficas.');
    await button('#work-panel','Resultados');
    await waitFor("document.querySelector('#work-panel .apexcharts-canvas')");
    await evaluate("document.querySelector('.work-chart').scrollIntoView({block:'center'})");
    await shot('resultados-dark');
    await button('#work-panel','Mapa');
    await visible('Sin territorio disponible');
    await evaluate('window.scrollTo(0,0)');
    await shot('encuestas-cobertura');
    await hit('#work-map-all');
    await waitFor("document.querySelector('dialog[open] .events-selector tbody tr')");
    await button('dialog[open]','Seleccionar página');
    await waitFor("document.querySelector('dialog[open] .structure-branch-selected tbody tr')");
    await shot('encuestas-selector');
    await button('dialog[open]','Consultar cobertura');
    await waitFor("document.querySelector('dialog[open]')?.innerText.includes('Rango de capturas')");
    await close();

    await viewport(320);
    await hit('#operation-new');
    await waitFor("document.querySelector('#operation-create-fields input[name=title]')");
    verify(await evaluate(`(()=>{const r=document.querySelector('#operation-create-form button[type=submit]').getBoundingClientRect();
        return r.top>=0 && r.bottom<=innerHeight;})()`),'Guardar permanece a la vista en 320 px.');
    await shot('encuesta-formulario-320-dark');
    await evaluate("document.getElementById('operation-create-fields').scrollTo(0,10000)");
    await shot('encuesta-preguntas-y-acciones');
    await theme('light'); await shot('encuesta-formulario-320-light'); await close();

    for (const [entity,id,title,check] of [
        ['tareas',fixture.individual,'tarea-individual','Inventario individual'],
        ['tareas',fixture.collaborative,'tarea-colaborativa','Clasificar libros'],
        ['metas',fixture.goal,'meta-individual-100','Objetivo alcanzado · Meta abierta'],
        ['metas',fixture.parent,'meta-colaborativa','Colección infantil']
    ]) {
        await route(entity,id); await visible(check);
        for (const width of [320,390,768,1280,1920]) {
            await viewport(width);
            await pause(260);
            await evaluate('window.scrollTo(0,0)');
            for (const value of ['light','dark']) {
                await theme(value);
                await pause(60);
                verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),title+' sin desbordamiento a '+width+' px en '+value+'.');
                if ([320,1280].includes(width)) await shot(title+'-'+width+'-'+value);
            }
        }
    }
    await viewport(1280); await theme('light');
    await route('tareas',fixture.individual); await visible('Inventario individual');
    await button('#work-panel','Editar tarea');
    await waitFor("document.querySelector('#operation-settings-dialog[open] input[name=title]')");
    await evaluate(`(()=>{const form=document.querySelector('#operation-settings-content form');form.elements.title.value='QA1212 · Inventario actualizado';form.requestSubmit();})()`);
    await waitFor("!document.querySelector('#operation-settings-dialog[open]')");
    await evaluate('SicratOperations.workspace.open('+JSON.stringify(fixture.collaborative)+')');
    await visible('Organización colaborativa');
    await button('#work-panel','Editar tarea');
    await waitFor("document.querySelector('#operation-settings-dialog[open] input[name=title]')");
    verify(await evaluate("document.querySelectorAll('dialog[open]').length===1 && document.querySelector('#operation-settings-content input[name=title]').value.includes('colaborativa')"),'Guardar y editar otro registro deja un único diálogo activo.');
    await shot('edicion-despues-de-guardar'); await close();
    await button('#work-panel','Cancelar tarea');
    await waitFor("document.querySelector('.swal2-popup')?.innerText.includes('Cancelar tarea')");
    await shot('cancelar-tarea');
    await hit('.swal2-cancel');
    await button('#work-panel','Mapa');
    await visible('Archivo público ficticio');
    await shot('tarea-mapa');
    await route('metas',fixture.goal); await visible('Objetivo alcanzado');
    await button('#work-panel','Cancelar meta');
    await waitFor("document.querySelector('.swal2-popup')?.innerText.includes('Cancelar meta')");
    await shot('cancelar-meta');
    await hit('.swal2-cancel');
    return checks;
};
