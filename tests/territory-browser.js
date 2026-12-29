'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate}) => {
    const fixture=JSON.parse(fs.readFileSync(path.join(directory,'territory-fixtures.json')));
    let checks=0;
    const verify=(value,label)=>{assert.ok(value,label);checks++;};
    const options = (width,height,mobile=false)=>call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile});
    const capture=async name=>{
        if (!name.startsWith('configuracion')) await waitFor("document.querySelector('.territory-canvas .leaflet-tile-loaded')");
        const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,`territory-${name}.png`),Buffer.from(shot.data,'base64'),{mode:0o600});
    };
    const clickText=text=>evaluate(`[...document.querySelectorAll('[data-territory-explorer] button')].find(el=>el.textContent===${JSON.stringify(text)}).click()`);
    const change=(selector,value,event='change')=>evaluate(`(() => {
        const el=document.querySelector(${JSON.stringify(selector)});
        el.value=${JSON.stringify(value)};
        el.dispatchEvent(new Event(${JSON.stringify(event)},{bubbles:true}));
    })()`);
    await call('Page.addScriptToEvaluateOnNewDocument',{source:`
        Object.defineProperty(window,'SicratMaps',{configurable:true,set(maps) {
            const create=maps.create;
            maps.create=(canvas,...settings)=>{
                const map=create(canvas,...settings);
                if (canvas.closest('[data-territory-explorer]')) window.qaTerritoryMap=map;
                return map;
            };
            Object.defineProperty(window,'SicratMaps',{value:maps,writable:true});
        }});
    `});
    async function login(username) {
        await navigate('/autenticacion/');
        return evaluate(`(async () => {
            const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content};
            const login=await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({
                username:${JSON.stringify(username)},password:${JSON.stringify(fixture.password)}
            })});
            if (!login.ok) return false;
            headers['X-CSRF-Token']=(await (await fetch('/api/auth/me')).json()).data.csrf_token;
            return (await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(fixture.process)}})})).ok;
        })()`);
    }
    const colors = () => evaluate(`(() => {
        const result = {};
        qaTerritoryMap.eachLayer(layer=>{
            if (layer.feature && layer.options.interactive!==false && layer.feature.properties.type?.startsWith('distrito')) {
                result[layer.feature.properties.code]=[layer.options.fillColor,layer.options.fillOpacity];
            }
        });
        return result;
    })()`);
    await options(1440,1050);
    verify(await login('captura-a'),'Acceso de la cuenta ficticia y su elección.');
    await navigate('/territory/?state=28&type=distrito_federal');
    await waitFor("document.querySelector('.territory-list button')?.textContent.startsWith('Distrito federal')");
    await waitFor("window.qaTerritoryMap && Object.values(qaTerritoryMap._layers).some(layer=>layer.feature?.properties.type==='distrito_federal')");
    verify(await evaluate("document.querySelector('.territory-trail').textContent==='Nuevo León' && document.querySelector('[name=territory-state]').closest('label').hidden"),
        'La única entidad se selecciona automáticamente y la URL no vence su restricción.');
    verify(await evaluate("!document.querySelector('[name=territory-version]') && document.querySelector('.territory-history').textContent.includes('2023-2024')"),
        'Consulta sin controles técnicos y con aviso histórico.');
    verify(await evaluate("document.querySelector('.menu-link.active')?.textContent.includes('Territorio')"),
        'Territorio queda marcado como módulo activo.');
    await evaluate("document.querySelector('.territory-map-controls input[type=checkbox]').click()");
    await waitFor("document.querySelector('.territory-code')");
    await change('.territory-map-controls input[type=range]','42','input');
    verify(Object.values(await colors()).every(item=>item[1]===.42),'Etiquetas y opacidad se aplican al mapa.');
    await change('.territory-map-controls input[type=range]','36','input');
    const federal=await colors();
    verify(Object.keys(federal).length===14 && new Set(Object.values(federal).map(item=>item[0])).size>=3
        && Object.values(federal).every(item=>item[1]>0 && item[1]<.65),'Los distritos federales tienen rellenos distinguibles.');
    await navigate('/territory/?type=distrito_federal');
    await waitFor("window.qaTerritoryMap && Object.values(qaTerritoryMap._layers).some(layer=>layer.feature?.properties.type==='distrito_federal')");
    assert.deepEqual(await colors(),federal);
    checks++;
    await capture('distritos');
    await clickText('Distrito federal 01');
    await waitFor("[...document.querySelectorAll('.territory-info button')].some(el=>el.textContent==='Ver secciones')");
    const snapshot=await evaluate('[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]');
    await clickText('Ver secciones');
    await waitFor("document.querySelector('.territory-results h2').textContent.endsWith('secciones') && Object.values(qaTerritoryMap._layers).some(layer=>layer.feature?.properties.type==='seccion')");
    verify(await evaluate("Object.values(qaTerritoryMap._layers).some(layer=>layer.feature?.properties.type==='distrito_federal' && layer.options.interactive===false)"),
        'El contorno distrital permanece durante la consulta de secciones.');
    await change('.territory-results input','0356','input');
    await waitFor("document.querySelector('.territory-list button')?.textContent==='Sección 0356'");
    await evaluate(`void Object.values(qaTerritoryMap._layers).find(layer=>layer.feature?.properties.code==='0356' && layer.options.interactive).fire('click',{originalEvent:new MouseEvent('click')})`);
    await waitFor("document.querySelector('.territory-info dl')?.textContent.includes('San Pedro Garza García')");
    verify(await evaluate("document.querySelector('.territory-trail').textContent.includes('Distrito federal 01/Sección 0356')"),
        'La selección desde el mapa actualiza la ruta y la ficha.');
    verify(await evaluate("document.querySelector('[name=district-type]').value==='distrito_federal' && document.querySelector('[name=district]').value==='01'"),
        'La sección hereda tipo y clave del distrito.');
    const beforeWheel=await evaluate('qaTerritoryMap.getZoom()');
    await evaluate("qaTerritoryMap.getContainer().dispatchEvent(new WheelEvent('wheel',{bubbles:true,cancelable:true,deltaY:-120,clientX:360,clientY:390}))");
    await waitFor('qaTerritoryMap.getZoom()>'+beforeWheel);
    await new Promise(resolve=>setTimeout(resolve,330));
    verify(await evaluate("document.querySelector('.territory-controls').dispatchEvent(new WheelEvent('wheel',{bubbles:true,cancelable:true,deltaY:100}))"),
        'La rueda fuera del mapa conserva el desplazamiento de página.');
    await evaluate('void qaTerritoryMap.setZoom('+beforeWheel+', {animate:false})');
    await capture('seccion');
    const detailPosition=await evaluate('[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]');
    await clickText('Personas');
    await waitFor("document.querySelector('.territory-record button')?.textContent.includes('Integrante cartográfico')");
    await change('.territory-records input','cartográfico','input');
    await waitFor("document.querySelector('.territory-record button')?.textContent.includes('Integrante cartográfico')");
    await evaluate("document.querySelector('.territory-record button').click()");
    await waitFor('document.querySelector("#person-detail").open');
    await capture('ficha-territorio');
    await evaluate('document.querySelector("#person-detail-close").click()');
    await waitFor('!document.querySelector("#person-detail").open');
    const afterCard=await evaluate('[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]');
    verify(detailPosition.every((number,i)=>Math.abs(number-afterCard[i])<.002) &&
        await evaluate("document.querySelector('.territory-records input').value==='cartográfico' && document.querySelector('.territory-trail').textContent.includes('0356')"),
        'La ficha nominal conserva el mapa, la selección y la búsqueda.');
    await clickText('Distrito federal 01');
    await waitFor("document.querySelector('.territory-info button')?.textContent==='Ver secciones'");
    const restored=await evaluate('[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]');
    verify(snapshot.every((number,index)=>Math.abs(number-restored[index])<.002),'Volver al distrito restaura la extensión anterior.');
    await evaluate("qaTerritoryMap.setView([25.66,-100.32],11,{animate:false});true");
    const beforeChange=await evaluate("[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]");
    await change('[name=territory-type]','distrito_local');
    await waitFor("Object.values(qaTerritoryMap._layers).some(layer=>layer.feature?.properties.type==='distrito_local' && layer.options.interactive)");
    const afterChange=await evaluate("[qaTerritoryMap.getCenter().lat,qaTerritoryMap.getCenter().lng,qaTerritoryMap.getZoom()]");
    verify(beforeChange.every((value,i)=>Math.abs(value-afterChange[i])<.002),'Cambiar división conserva el centro y zoom de la vista actual.');
    await clickText('Ocultar panel');
    await waitFor("document.querySelector('.territory-results').hidden");
    await clickText('Mostrar panel');
    await waitFor("!document.querySelector('.territory-results').hidden");
    await clickText('Vista general');
    await new Promise(resolve=>setTimeout(resolve,350));
    const local=await colors();
    verify(Object.keys(local).length===26 && Object.values(local).every(item=>item[1]>0),'Los distritos locales usan polígonos completos coloreados.');
    await clickText('Distrito local 18');
    await waitFor("document.querySelector('.territory-info button')?.textContent==='Ver secciones'");
    await clickText('Ver secciones');
    await waitFor("document.querySelector('.territory-trail').textContent.includes('Distrito local 18') && document.querySelector('.territory-list button')");
    verify(await evaluate("document.querySelector('[name=district-type]').value==='distrito_local' && document.querySelector('[name=district]').value==='18'"),
        'La lista hereda el distrito local.');
    await change('[name=district-type]','distrito_federal');
    await waitFor("document.querySelector('[name=district]').options.length===15");
    await change('[name=district]','01');
    await waitFor("document.querySelector('.territory-trail').textContent.includes('Distrito federal 01') && document.querySelector('.territory-list button')");
    await waitFor("!document.querySelector('.territory-status').textContent.includes('Consultando')");
    await capture('filtro-federal');
    await change('[name=district-type]','');
    await waitFor("document.querySelector('[name=district]').disabled && !document.querySelector('.territory-trail').textContent.includes('Distrito federal')");
    await change('[name=territory-type]','municipio');
    await change('.territory-results input','San Pedro','input');
    await waitFor("document.querySelector('.territory-list button')?.textContent==='San Pedro Garza García'");
    await clickText('San Pedro Garza García');
    await waitFor("document.querySelector('.territory-info button')?.textContent==='Ver secciones'");
    await clickText('Ver secciones');
    await waitFor("document.querySelector('.territory-results h2').textContent.endsWith('secciones') && document.querySelector('.territory-list button')");
    await evaluate("document.documentElement.dataset.theme='dark'");
    await options(820,1000);
    verify(await evaluate("document.documentElement.scrollWidth<=innerWidth"),'La vista de tableta conserva el ancho.');
    await options(390,844,true);
    await waitFor("document.querySelector('.territory-canvas').getBoundingClientRect().width<390");
    await evaluate("document.getElementById('custom-backdrop')?.click()");
    await waitFor("document.getElementById('app-menu').getBoundingClientRect().right<2");
    verify(await evaluate("document.documentElement.scrollWidth<=innerWidth && document.querySelector('.territory-canvas').clientHeight>=300"),'La vista móvil conserva el mapa y evita desbordamiento horizontal.');
    verify(await evaluate("getComputedStyle(document.querySelector('.territory-canvas .leaflet-tile-pane')).filter.includes('brightness')"),'El tema oscuro se aplica al mapa base.');
    await capture('movil-oscuro');
    await options(1440,1050);
    await evaluate(`(async()=>{await fetch('/api/auth/logout',{method:'POST',headers:{'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content}});})()`);
    verify(await login('administrador'),'Acceso de Superadministrador ficticio.');
    await navigate('/administration/?tab=territory');
    await waitFor("!document.getElementById('administration-territory').hidden && document.querySelector('#territory-admin-form fieldset').textContent.includes('Nuevo León')");
    verify(await evaluate("document.querySelector('#territory-admin-form fieldset').textContent.includes('Zacatecas')"),
        'La configuración incluye estados sin cartografía.');
    await capture('configuracion');
    await change('#territory-admin-form [name=account_search]','captura-a','input');
    await waitFor("document.querySelector('#territory-admin-form [name=user]')?.options.length===2");
    await change('#territory-admin-form [name=user]','2');
    await waitFor("document.querySelector('#territory-admin-form legend').textContent.includes('cuenta')");
    verify(await evaluate("document.querySelector('#territory-admin-form fieldset input:checked').parentElement.textContent==='Nuevo León'"),
        'El Superadministrador puede revisar la restricción individual guardada.');
    await capture('configuracion-cuenta');
    await navigate('/territory/');
    await waitFor("document.querySelector('[name=territory-state]')?.options.length===2");
    await change('[name=territory-state]','28');
    await waitFor("document.querySelector('[name=territory-state]').value==='28' && document.querySelector('[name=territory-type] option[value=seccion]').disabled");
    await navigate('/territory/');
    await waitFor("document.querySelector('[name=territory-state]')?.value==='28'");
    verify(await evaluate("!document.querySelector('[name=territory-state]').closest('label').hidden"),'Se conserva el último estado válido en el contexto.');
    verify(await evaluate(`(async()=>{
        const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content};
        return (await fetch('/api/auth/election',{method:'POST',headers,
            body:JSON.stringify({process:${JSON.stringify(fixture.otherProcess)}})})).ok;
    })()`),'Cambio a otra organización con una elección de prueba.');
    await navigate('/territory/?state=28');
    await waitFor("document.querySelector('.territory-status').textContent.includes('No hay estados autorizados')");
    verify(await evaluate("!document.querySelector('.territory-canvas')"),'Un contexto sin estados descarta la vista anterior y no crea un mapa.');
    return checks;
};
