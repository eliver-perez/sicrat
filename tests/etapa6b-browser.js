'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,on,evaluate,waitFor,navigate,pause}) => {
    let checks = 0;
    const numeric = {};
    const verify = (condition,message)=>{assert.ok(condition,message);checks++;};
    await call('Network.enable');
    await call('Network.setBlockedURLs',{urls:['*geoapify.com*','*locationiq.com*']});
    const tile = Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256" width="256" height="256">
        <path fill="#ece8da" d="M0 0h256v256H0z"/><path fill="#c9deb8" d="M0 0h100l40 64-30 46L0 90z"/>
        <path fill="none" stroke="#fff" stroke-width="4" d="M40 256V110L174 0M96 256V150L254 9M0 190h256M0 210h256M168 100v156M180 100v156M194 100v156M210 100v156"/>
        <path fill="none" stroke="#e3ad73" stroke-width="5" d="M0 105l132 35 124-35M0 244l58-64 55-25 42-76 4-79"/>
        <text x="158" y="126" font-size="10" fill="#526050">Tesela de prueba</text></svg>`).toString('base64');
    if (process.env.SICRAT_TERRITORY_LIVE_TILES!=='1') {
        await call('Fetch.enable',{patterns:[{urlPattern:'https://tile.openstreetmap.org/*'}]});
        on('Fetch.requestPaused',({requestId})=>{
            call('Fetch.fulfillRequest',{requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:'image/svg+xml'}],body:tile}).catch(()=>{});
        });
    }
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
    const trackMap = `()=>{
        if (!window.SicratMaps) return;
        const create=window.SicratMaps.create;
        window.SicratMaps.create=(canvas,...args)=>{
            const instance=create(canvas,...args);
            if (canvas.classList.contains('territory-canvas')) window.__territoryUnderTest=instance;
            return instance;
        };
    }`;
    await call('Page.addScriptToEvaluateOnNewDocument',{source:`document.addEventListener('DOMContentLoaded',${trackMap});`});
    await evaluate(`(()=>{
        (${trackMap})();
        document.querySelector('#stats-results .territory-panel summary').click();
    })()`);
    const select=(name,value)=>evaluate(`(()=>{
        const select=document.querySelector('.territory-controls select[name=territory-${name}]');
        select.value=${JSON.stringify(value)}; select.dispatchEvent(new Event('change',{bubbles:true}));
    })()`);
    const records=()=>waitFor('document.querySelector(".territory-list li") && document.querySelector(".territory-canvas canvas") && document.querySelector(".territory-map-pane .territory-muted a")');
    const peopleLink = `document.querySelector('.territory-info a[href*="persons/"]')`;
    await records();
    await waitFor('document.querySelector(".territory-canvas img.leaflet-tile-loaded[src*=openstreetmap]")');
    verify(await evaluate(`Boolean(document.querySelector('.territory-canvas .leaflet-control-attribution a[href*="openstreetmap.org/copyright"]'))`),
        'Teselas de OpenStreetMap cargadas y con atribución');
    for (const [state,label] of [['28','tamaulipas'],['19','nuevo-leon']]) {
        const started=Date.now();
        await select('state',state); await records();
        numeric[label]={municipiosMs:Date.now()-started};
        verify(await evaluate(`document.querySelector('[name=territory-state]').value===${JSON.stringify(state)}`),`Entidad ${label}`);
        await capture(`${label}-municipios`,'.territory-panel');
    }
    verify(await evaluate(`(()=>{const names=[...document.querySelectorAll('.territory-list label span')].map(el=>el.textContent);
        return names[0]==='Abasolo' && names.every((name,index)=>!index || names[index-1].localeCompare(name,'es-MX',{sensitivity:'base'})<=0);})()`),
        'Municipios sin claves en orden alfabético');
    const search = value=>evaluate(`(()=>{const search=document.querySelector('.territory input[type=search]');search.value=${JSON.stringify(value)};search.dispatchEvent(new Event('input'));})()`);
    await evaluate(`document.querySelector('.territory-canvas').scrollIntoView({block:'center'});`);
    await pause(300);
    const point = await evaluate(`(()=>{
        const map=window.__territoryUnderTest;
        const p=map.latLngToContainerPoint([25.67,-100.31]);
        const rect=map.getContainer().getBoundingClientRect();
        return {x:Math.round(rect.left+p.x),y:Math.round(rect.top+p.y)};
    })()`);
    const mapClick = async (where=point)=>{
        await call('Input.dispatchMouseEvent',{type:'mousePressed',...where,button:'left',clickCount:1});
        await call('Input.dispatchMouseEvent',{type:'mouseReleased',...where,button:'left',clickCount:1});
    };
    await mapClick();
    await waitFor('document.querySelector(".territory strong").textContent.startsWith("1 ")');
    verify(await evaluate(`document.querySelector('.territory-list [data-code="19039"]').checked`),'El clic sobre el mapa marca el municipio en el selector');
    verify(await evaluate(`(()=>{const map=window.__territoryUnderTest; let selected,other;
        map.eachLayer(layer=>{if(layer.feature?.properties.type==='municipio') {
            if(layer.feature.properties.code==='19039') selected=layer; else other=layer;
        }});
        const opacity=document.querySelector('.territory input[type=range]');
        opacity.value='25'; opacity.dispatchEvent(new Event('input'));
        return selected.options.weight>other.options.weight && other.options.fillOpacity===.25 && selected.options.fillOpacity===.47;
    })()`),'El mapa base conserva el resaltado y el control de opacidad');
    await mapClick();
    await waitFor('document.querySelector(".territory strong").textContent.startsWith("0 ")'); checks++;
    await search('monterrey');
    verify(await evaluate('document.querySelector(".territory-list").children.length===1 && document.querySelector(".territory-list label span").textContent==="Monterrey"'),
        'Búsqueda por nombre y etiqueta municipal sin clave');
    await search('19039');
    verify(await evaluate('document.querySelector(".territory-list label span").textContent==="Monterrey"'),'La clave oficial sigue siendo buscable');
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
    await evaluate(`(()=>{ const map=window.__territoryUnderTest;
        map.setView([25.67,-100.31],9,{animate:false});
        document.querySelectorAll('.territory-map-pane .territory-field input[type=checkbox]')[1].click();
    })()`);
    verify(await evaluate(`[...document.querySelectorAll('.territory-canvas .leaflet-tooltip')].some(label=>label.textContent==='Monterrey')`),
        'Etiquetas de municipios por nombre');
    if (await evaluate('document.fullscreenEnabled')) {
        const fullscreenPoint = await evaluate(`(()=>{const button=[...document.querySelectorAll('.territory button')].find(button=>button.textContent==='Pantalla completa');
            button.scrollIntoView({block:'center'}); const rect=button.getBoundingClientRect();
            return {x:Math.round(rect.left+rect.width/2),y:Math.round(rect.top+rect.height/2)};
        })()`);
        await mapClick(fullscreenPoint);
        await waitFor(`document.fullscreenElement?.matches('.territory-map-pane') ||
            document.querySelector('.territory p[role=status]').textContent.includes('La pantalla completa no está disponible')`); checks++;
        numeric.fullscreen = await evaluate('Boolean(document.fullscreenElement)');
        if (numeric.fullscreen) {
            await clickControl('Pantalla completa');
            await waitFor('!document.fullscreenElement');
        }
    }
    await clickControl('Restablecer vista');
    await select('type','localidad'); await records();
    await search('190390001');
    verify(await evaluate('document.querySelector(".territory-list").children.length===1'),'Búsqueda por clave conserva ceros');
    await evaluate('document.querySelector(".territory-list input").click()');
    await clickControl('Centrar selección');
    await waitFor('document.querySelector(".territory-info h4") && document.querySelector(".territory p[role=status]").textContent===""');
    await clickControl('Restablecer vista');
    await capture('nuevo-leon-localidades','.territory-panel');
    const historical='INE/ieepcnl-pe-2023-2024';
    const hasHistory=await evaluate(`Boolean(document.querySelector('[name=territory-version] [value="${historical}"]'))`);
    if (hasHistory) {
        verify(await evaluate('!document.querySelector("[name=territory-type] [value=seccion]")'),'INEGI no anuncia secciones');
        await select('version',historical); await records();
        for (const [type,label] of [['municipio_electoral','municipios-electorales'],['distrito_local','distritos-locales'],['distrito_federal','distritos-federales']]) {
            await select('type',type); await records();
            await capture(`nuevo-leon-historico-${label}`,'.territory-panel');
        }
        await select('type','seccion'); await records();
        verify(await evaluate('document.querySelector(".territory-results .territory-actions span").textContent.endsWith("de 2912")'),
            'Las 2,912 secciones aparecen al elegir la versión histórica');
        verify(await evaluate(`(()=>{const keys=[...document.querySelectorAll('.territory-list input')].map(el=>Number(el.dataset.code));
            return keys[0]===1 && keys.every((key,index)=>!index || keys[index-1]<key);})()`),'Secciones en orden numérico');
        await search('0356');
        await evaluate('document.querySelector(".territory-list input").click()');
        await clickControl('Centrar selección');
        await waitFor('document.querySelector(".territory-info h4") && document.querySelector(".territory p[role=status]").textContent===""');
        verify(await evaluate(`document.querySelector('.territory-info h4').textContent==='Sección 0356' &&
            document.querySelector('.territory-info').textContent.includes('San Pedro Garza García') &&
            document.querySelector('.territory-info').textContent.includes('Histórica')`),'Ficha de sección histórica con número y municipio');
        const sectionPoint = await evaluate(`(()=>{
            const map=window.__territoryUnderTest;
            const canvas=map.getContainer(); canvas.scrollIntoView({block:'center'});
            let section; map.eachLayer(layer=>{if(layer.feature?.properties.code==='0356') section=layer;});
            const point=map.latLngToContainerPoint(section.getCenter());
            const rect=canvas.getBoundingClientRect();
            return {x:Math.round(rect.left+point.x),y:Math.round(rect.top+point.y)};
        })()`);
        await evaluate('document.querySelector(".territory-list input").click()');
        await mapClick(sectionPoint);
        await waitFor('document.querySelector(".territory-list input").checked && document.querySelector(".territory-info h4")?.textContent==="Sección 0356"'); checks++;
        await capture('nuevo-leon-historico-secciones','.territory-panel');
        await capture('detalle-seccion','.territory-info');
        await evaluate('document.querySelector(".territory-overlays input").click()');
        await waitFor('document.querySelector(".territory-line-alt")'); checks++;
        await pause(350);
        await capture('capas-complementarias','.territory-panel');
        const savedView = await evaluate(`(()=>{const map=window.__territoryUnderTest; return [map.getCenter().lat,map.getCenter().lng,map.getZoom()];})()`);
        await evaluate(`setTimeout(()=>${peopleLink}.click(),0)`);
        await waitFor('location.pathname==="/persons/" && document.querySelectorAll("#table-persons tbody tr.person-open").length===2');
        verify(await evaluate(`[...document.querySelectorAll('#table-persons tbody tr')].every(row=>row.cells[0].textContent==='0356') &&
            document.querySelector('#select-filter-section').selectedOptions[0].textContent==='0356'`),'Personas abre con la sección filtrada');
        await evaluate('setTimeout(()=>document.getElementById("persons-return-territory").click(),0)');
        await waitFor('location.pathname==="/statistics/" && document.querySelector(".territory-info h4")?.textContent==="Sección 0356"');
        verify(await evaluate(`(()=>{const map=window.__territoryUnderTest; const [lat,lng,zoom]=${JSON.stringify(savedView)};
            return Math.abs(map.getCenter().lat-lat)<.0001 && Math.abs(map.getCenter().lng-lng)<.0001 && map.getZoom()===zoom &&
                document.querySelector('.territory-list [data-code="0356"]').checked;})()`),'Volver al mapa restaura la sección, el centro y el zoom');
    }
    await select('state','28'); await records(); await select('type','municipio'); await records();
    const legacy=await evaluate(`[...document.querySelector('[name=territory-version]').options].find(option=>option.textContent.includes('Catálogo') || !option.value.includes('mg-eic'))?.value`);
    verify(Boolean(legacy),'Versión histórica disponible');
    await select('version',legacy); await records();
    await capture('tamaulipas-version-historica','.territory-panel');
    await select('version','INEGI/mg-eic-2025-edicion-2026'); await records();
    verify(await evaluate(`![...document.querySelector('[name=territory-type]').options].some(option=>['distrito_local','distrito_federal','seccion'].includes(option.value))`),
        'Tamaulipas solo ofrece las capas disponibles en la versión elegida');
    await evaluate(`(()=>{const fetchOriginal=window.fetch; window.fetch=(input,options)=>String(input).includes('state=19') && String(input).includes('/layer?')
        ? fetchOriginal(input,{...options,signal:undefined}).then(response=>new Promise(resolve=>setTimeout(()=>resolve(response),650))) : fetchOriginal(input,options);})()`);
    await select('state','19'); await select('state','28'); await records(); await pause(800);
    verify(await evaluate('document.querySelector(".territory-list [data-code=\\"28001\\"]") && !document.querySelector(".territory-list [data-code=\\"19001\\"]")'),'Una respuesta tardía no sustituye la entidad visible');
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
    if (hasHistory) {
        await navigate('/structure/');
        await waitFor('document.querySelector("#structure-select option") && !document.getElementById("structure-map-open").disabled');
        await evaluate(`document.getElementById('structure-map-open').click(); document.querySelector('#structure-map-dialog .territory-panel summary').click()`);
        await records();
        await select('state','19'); await select('version',historical); await select('type','seccion'); await records();
        await search('0356');
        await evaluate('document.querySelector(".territory-list input").click()'); await clickControl('Centrar selección');
        await waitFor(peopleLink);
        await evaluate(`setTimeout(()=>${peopleLink}.click(),0)`);
        await waitFor('location.pathname==="/persons/" && document.querySelectorAll("#table-persons tbody tr.person-open").length===2');
        await evaluate('setTimeout(()=>document.getElementById("persons-return-territory").click(),0)');
        await waitFor('document.getElementById("structure-map-dialog")?.open && document.querySelector(".territory-list input")?.checked'); checks++;
    }
    await navigate('/administration/');
    await waitFor('document.querySelector("#administration-tab-territory")');
    await evaluate('document.querySelector("#administration-tab-territory").click()');
    await waitFor('document.querySelectorAll("#territory-admin-versions tbody tr").length>=3'); checks++;
    await capture('administracion','#administration-territory');
    numeric.memory=await evaluate('performance.memory?.usedJSHeapSize ?? null');
    fs.writeFileSync(path.join(directory,'etapa6b-browser.json'),JSON.stringify(numeric,null,2));
    return checks;
};
