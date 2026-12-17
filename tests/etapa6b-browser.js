'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate,pause}) => {
    let checks = 0;
    const numeric = {};
    const verify = (condition,message)=>{assert.ok(condition,message);checks++;};
    await call('Network.enable');
    await call('Network.setBlockedURLs',{urls:['*tile.openstreetmap.org*','*geoapify.com*','*locationiq.com*']});
    const setup = JSON.parse(fs.readFileSync(path.join(directory,'etapa6.json')));
    await navigate('/autenticacion/');
    await waitFor('window.SicratPwa && navigator.serviceWorker.controller && document.querySelector("meta[name=csrf-token]")');
    await evaluate('SicratPwa.refresh(true)');
    verify(await evaluate(`(async()=>{
        const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content};
        const login=await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({username:'administrador',password:' nueva contraseña '})});
        if (!login.ok) return false;
        const session=await fetch('/api/auth/me');
        if (!session.ok) throw new Error('Sesión de Cartografía: HTTP '+session.status);
        const me=await session.json(); headers['X-CSRF-Token']=me.data.csrf_token;
        return (await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(setup.election)}})})).ok;
    })()`),'Sesión ficticia validada');
    const viewport=async(width,height=1100)=>{
        await call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<768});
        await call('Emulation.setTouchEmulationEnabled',{enabled:width<768,maxTouchPoints:1});
        await pause(160);
    };
    const capture=async (name,selector)=>{
        if (selector) await evaluate(`document.querySelector(${JSON.stringify(selector)}).scrollIntoView({block:'start'})`);
        await pause(140);
        const shot=await call('Page.captureScreenshot',{format:'png'});
        fs.writeFileSync(path.join(directory,`6b-${name}.png`),Buffer.from(shot.data,'base64'));
    };
    await viewport(1280);
    await navigate('/statistics/');
    await waitFor('document.querySelector("[data-section=territory]")');
    await evaluate('document.querySelector("[data-section=territory]").click()');
    await waitFor('document.querySelector("#stats-results .territory-panel summary")');
    await evaluate(`(()=>{
        const create=window.SicratMaps.create;
        window.SicratMaps.create=(canvas,...args)=>{
            const instance=create(canvas,...args);
            if (canvas.classList.contains('territory-canvas')) window.__territoryUnderTest=instance;
            return instance;
        };
        document.querySelector('#stats-results .territory-panel summary').click();
    })()`);
    const select=(name,value)=>evaluate(`(()=>{
        const select=document.querySelector('.territory-controls select[name=territory-${name}]');
        select.value=${JSON.stringify(value)}; select.dispatchEvent(new Event('change',{bubbles:true}));
    })()`);
    const records=()=>waitFor('document.querySelector(".territory-list li") && document.querySelector(".territory-canvas canvas") && document.querySelector(".territory-map-pane .territory-muted a")');
    await records();
    for (const [state,label] of [['28','tamaulipas'],['19','nuevo-leon']]) {
        const started=Date.now();
        await select('state',state); await records();
        numeric[label]={municipiosMs:Date.now()-started};
        verify(await evaluate(`document.querySelector('[name=territory-state]').value===${JSON.stringify(state)}`),`Entidad ${label}`);
        await capture(`${label}-municipios`,'.territory-panel');
    }
    const search = value=>evaluate(`(()=>{const search=document.querySelector('.territory input[type=search]');search.value=${JSON.stringify(value)};search.dispatchEvent(new Event('input'));})()`);
    await evaluate(`document.querySelector('.territory-canvas').scrollIntoView({block:'center'});`);
    await pause(300);
    const point = await evaluate(`(()=>{
        const map=window.__territoryUnderTest;
        const p=map.latLngToContainerPoint([25.67,-100.31]);
        const rect=map.getContainer().getBoundingClientRect();
        return {x:Math.round(rect.left+p.x),y:Math.round(rect.top+p.y)};
    })()`);
    const mapClick = async ()=>{
        await call('Input.dispatchMouseEvent',{type:'mousePressed',...point,button:'left',clickCount:1});
        await call('Input.dispatchMouseEvent',{type:'mouseReleased',...point,button:'left',clickCount:1});
    };
    await mapClick();
    await waitFor('document.querySelector(".territory strong").textContent.startsWith("1 ")');
    verify(await evaluate(`document.querySelector('.territory-list [data-code="19039"]').checked`),'El clic sobre el mapa marca el municipio en el selector');
    await mapClick();
    await waitFor('document.querySelector(".territory strong").textContent.startsWith("0 ")'); checks++;
    await search('monterrey');
    verify(await evaluate('document.querySelector(".territory-list").children.length===1'),'Búsqueda por nombre');
    await capture('buscador','.territory-panel');
    await evaluate('document.querySelector(".territory-list input").click()');
    await waitFor('document.querySelector(".territory-info h4")?.textContent==="Monterrey"');
    await capture('ficha-municipal','.territory');
    await search('abasolo'); await evaluate('document.querySelector(".territory-list input").click()');
    await search('galeana'); await evaluate('document.querySelector(".territory-list input").click()');
    verify(await evaluate('document.querySelector(".territory strong").textContent.startsWith("3 ")'),'Selección de tres municipios no consecutivos');
    await search('');
    await capture('seleccion-multiple','.territory-panel');
    await evaluate('document.querySelector(".territory-chips button").click()');
    verify(await evaluate('document.querySelector(".territory strong").textContent.startsWith("2 ")'),'Retiro individual');
    const clickControl = label=>evaluate(`[...document.querySelectorAll('.territory button')].find(button=>button.textContent===${JSON.stringify(label)}).click()`);
    await clickControl('Limpiar'); await clickControl('Seleccionar todos');
    verify(await evaluate('document.querySelector(".territory strong").textContent.startsWith("51 ")'),'Selección total conserva la cantidad del catálogo');
    await clickControl('Limpiar');
    verify(await evaluate('document.querySelector(".territory strong").textContent.startsWith("0 ")'),'Limpieza sincronizada');
    await select('type','localidad'); await records();
    await search('190390001');
    verify(await evaluate('document.querySelector(".territory-list").children.length===1'),'Búsqueda por clave conserva ceros');
    await evaluate('document.querySelector(".territory-list input").click()');
    await clickControl('Centrar selección');
    await waitFor('document.querySelector(".territory-info h4") && document.querySelector(".territory p[role=status]").textContent===""');
    await clickControl('Restablecer vista');
    await capture('nuevo-leon-localidades','.territory-panel');
    const hasHistory=await evaluate(`!document.querySelector('[name=territory-type] [value=distrito_local]').disabled`);
    if (hasHistory) {
        for (const [type,label] of [['municipio_electoral','municipios-electorales'],['distrito_local','distritos-locales'],['distrito_federal','distritos-federales']]) {
            await select('type',type); await records();
            await capture(`nuevo-leon-historico-${label}`,'.territory-panel');
        }
        await select('type','seccion'); await records();
        await search('0356');
        await evaluate('document.querySelector(".territory-list input").click()');
        await clickControl('Centrar selección');
        await waitFor('document.querySelector(".territory-info h4") && document.querySelector(".territory p[role=status]").textContent===""');
        verify(await evaluate('document.querySelector(".territory-info").textContent.includes("0356")'),'Ficha de sección histórica');
        await capture('nuevo-leon-historico-secciones','.territory-panel');
        await capture('detalle-seccion','.territory-info');
        await evaluate('document.querySelector(".territory-overlays input").click()');
        await waitFor('document.querySelector(".territory-line-alt")'); checks++;
        await pause(350);
        await capture('capas-complementarias','.territory-panel');
    }
    await select('state','28'); await select('type','municipio'); await records();
    const legacy=await evaluate(`[...document.querySelector('[name=territory-version]').options].find(option=>option.textContent.includes('Catálogo') || !option.value.includes('mg-eic'))?.value`);
    verify(Boolean(legacy),'Versión histórica disponible');
    await select('version',legacy); await records();
    await capture('tamaulipas-version-historica','.territory-panel');
    await select('version','INEGI/mg-eic-2025-edicion-2026'); await records();
    verify(await evaluate(`[...document.querySelector('[name=territory-type]').options].filter(option=>['distrito_local','distrito_federal','seccion'].includes(option.value)).every(option=>option.disabled)`),
        'Las capas electorales pendientes de Tamaulipas se identifican como no disponibles');
    await evaluate(`(()=>{const fetchOriginal=window.fetch; window.fetch=(input,options)=>String(input).includes('state=19') && String(input).includes('/layer?')
        ? fetchOriginal(input,{...options,signal:undefined}).then(response=>new Promise(resolve=>setTimeout(()=>resolve(response),650))) : fetchOriginal(input,options);})()`);
    await select('state','19'); await select('state','28'); await records(); await pause(800);
    verify(await evaluate('document.querySelector(".territory-list").textContent.includes("28001") && !document.querySelector(".territory-list").textContent.includes("19001")'),'Una respuesta tardía no sustituye la entidad visible');
    for (const theme of ['light','dark']) {
        if (await evaluate('document.documentElement.dataset.theme')!==theme) await evaluate('document.getElementById("light-dark-mode").click()');
        await waitFor(`document.documentElement.dataset.theme===${JSON.stringify(theme)}`);
        for (const width of [320,390,768,1280,1920]) {
            await viewport(width);
            verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1 && document.querySelector(".territory-canvas").getBoundingClientRect().width<=innerWidth'),`${theme} ${width} px sin desborde`);
            if (width===390 && theme==='light') {
                const control = await evaluate(`(()=>{const input=document.querySelectorAll('.territory-map-pane .territory-actions input[type=checkbox]')[1];
                    input.scrollIntoView({block:'center'}); const rect=input.getBoundingClientRect();
                    return {x:Math.round(rect.left+rect.width/2),y:Math.round(rect.top+rect.height/2)};})()`);
                await call('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[control]});
                await call('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
                await waitFor(`document.querySelectorAll('.territory-map-pane .territory-actions input[type=checkbox]')[1].checked`); checks++;
            }
            if (width===390 || width===1920) await capture(`${theme}-${width}` ,'.territory-panel');
        }
    }
    await evaluate('document.querySelector(".territory-panel summary").click()');
    await waitFor('!document.querySelector(".territory-canvas")'); checks++;
    await capture('estadisticas-cobertura','.stats-map');
    await viewport(1440);
    await navigate('/polling-booth/');
    await waitFor('document.querySelector("[data-territory-panel] summary")');
    await evaluate('document.querySelector("[data-territory-panel] summary").click()');
    await waitFor('document.querySelector(".territory-canvas canvas")'); checks++;
    await capture('casillas-cartografia','[data-territory-panel]');
    await navigate('/administration/');
    await waitFor('document.querySelector("#administration-tab-territory")');
    await evaluate('document.querySelector("#administration-tab-territory").click()');
    await waitFor('document.querySelectorAll("#territory-admin-versions tbody tr").length>=3'); checks++;
    await capture('administracion','#administration-territory');
    numeric.memory=await evaluate('performance.memory?.usedJSHeapSize ?? null');
    fs.writeFileSync(path.join(directory,'etapa6b-browser.json'),JSON.stringify(numeric,null,2));
    return checks;
};
