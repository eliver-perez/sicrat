'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate}) => {
    const fixture = JSON.parse(fs.readFileSync(path.join(directory,'structure-territorial.json')));
    let checks = 0;
    const verify = (condition,label)=>{assert.ok(condition,label);checks++;};
    const click = selector => evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
    const set = (selector,value,event = 'change') => evaluate(`(() => {
        const node = document.querySelector(${JSON.stringify(selector)});
        node.value = ${JSON.stringify(value)};
        node.dispatchEvent(new Event(${JSON.stringify(event)},{bubbles:true}));
    })()`);
    await call('Network.enable');
    await call('Network.setBlockedURLs',{urls:['*tile.openstreetmap.org*']});
    await navigate('/autenticacion/');
    verify(await evaluate(`(async () => {
        const headers = {'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content};
        const login = await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({username:'administrador',password:' nueva contraseña '})});
        if (!login.ok) return false;
        headers['X-CSRF-Token'] = (await (await fetch('/api/auth/me')).json()).data.csrf_token;
        return (await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(fixture.election)}})})).ok;
    })()`),'Inicio de sesión de prueba.');
    await navigate('/structure/?structure='+fixture.structure);
    const root = '#territorial-map-content';
    await waitFor('!document.getElementById("structure-territorial-map-open").disabled');
    await evaluate(`(() => {
        const create=SicratMaps.create;
        SicratMaps.create=(node,...args)=>{
            const map=create(node,...args);
            if (node.closest('#territorial-map-content')) window.territorialTestMap=map;
            return map;
        }
    })()`);
    await click('#structure-territorial-map-open');
    await waitFor(`document.querySelector('${root} .territory-list')?.textContent.includes('Raíz territorial QA')`);
    await evaluate(`[...document.querySelectorAll('${root} .territory-list button')].find(button=>button.textContent==='Raíz territorial QA').click()`);
    await waitFor(`document.querySelector('${root} .territorial-counts table') && territorialTestMap.getZoom()>5`);
    verify(await evaluate(`document.querySelector('${root} .territorial-counts').textContent.includes('Distrito federal')`),'El mapa centra los polígonos y cuenta por tipo.');
    const positions = await evaluate(`(() => {
        const point=territorialTestMap.latLngToContainerPoint([25.5,-99.5]);
        const box=territorialTestMap.getContainer().getBoundingClientRect();
        return {x:box.left+point.x,y:box.top+point.y};
    })()`);
    await call('Input.dispatchMouseEvent',{type:'mousePressed',...positions,button:'left',clickCount:1});
    await call('Input.dispatchMouseEvent',{type:'mouseReleased',...positions,button:'left',clickCount:1});
    await waitFor(`document.querySelector('${root} .territory-info')?.textContent.includes('Raíz territorial QA')`);
    verify(await evaluate(`document.querySelector('${root} .territory-info').textContent.includes('Directa')`),'Pulsar un polígono muestra sus responsables.');
    await set(`${root} label:first-child select`,'territory');
    await waitFor(`[...document.querySelectorAll('${root} select')][2].value==='municipio'`);
    await set(`${root} label:nth-child(3) select`,'zona');
    await waitFor(`document.querySelector('${root} .territory-list')?.textContent.includes('Zona de prueba')`);
    await click(`${root} .territory-list button`);
    await waitFor(`document.querySelector('${root} .territory-info')?.textContent.includes('Rama territorial QA')`);
    verify(await evaluate(`getComputedStyle(document.querySelector('${root} .territorial-polygons')).opacity === '0.55'`),'La opacidad se aplica una vez a la capa de polígonos.');
    await call('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true});
    verify(await evaluate(`document.getElementById('structure-territorial-map').getBoundingClientRect().width<=390`),'El diálogo se ajusta a 390 px.');
    await click('#structure-territorial-map [data-close]');
    await click('#structure-territorial-history-open');
    await waitFor('document.querySelector("#territorial-history-rows")?.textContent.includes("Reasignación QA")');
    verify(await evaluate('document.getElementById("structure-territorial-history").open'),'El historial muestra la reasignación auditada.');
    await click('#structure-territorial-history [data-close]');
    await navigate('/structure/?structure='+fixture.structure+'&member='+fixture.parent);
    await waitFor('document.getElementById("structure-member-dialog").open');
    await click('#structure-territorial-editor-open');
    await waitFor('document.querySelector("#territorial-editor-content").textContent.includes("Distrito federal 01")');
    const remove = await evaluate(`(() => {
        const control = [...document.querySelectorAll('#territorial-editor-content .territory-chips button')]
            .find(button=>button.getAttribute('aria-label').includes('Distrito federal 01'));
        if (!control) return false;
        control.click(); return true;
    })()`);
    verify(remove,'El editor muestra una acción explícita para retirar.');
    await click('#territorial-editor-save');
    await waitFor('!document.getElementById("structure-territorial-editor").open');
    await click('#structure-territorial-editor-open');
    await waitFor('document.getElementById("structure-territorial-editor").open && document.querySelector("#territorial-editor-content").textContent.includes("Distrito local 02")');
    verify(await evaluate('!document.querySelector("#territorial-editor-content").textContent.includes("Distrito federal 01")'),'El retiro persiste y conserva los demás territorios.');
    await set('#territorial-editor-content select','zona');
    await evaluate(`(() => {
        document.querySelector('#territorial-editor-content input[type=search]').value='QA-01';
        document.querySelector('#territorial-editor-content .territory-controls button').click();
    })()`);
    await waitFor('document.querySelector("#territorial-editor-content .territory-list button")?.textContent.includes("Zona de prueba")');
    await click('#territorial-editor-content .territory-list button');
    await click('#territorial-editor-save');
    await waitFor('!document.getElementById("structure-territorial-editor").open');
    await click('#structure-territorial-editor-open');
    await waitFor('document.querySelector("#territorial-editor-content .territory-chips")?.textContent.includes("Zona de prueba")');
    verify(await evaluate('document.querySelector("#territorial-editor-content .territory-chips").textContent.includes("Distrito local 02")'),
        'El buscador agrega la zona y conserva las asignaciones previas.');
    await navigate('/structure/?structure='+fixture.structure);
    await waitFor('document.querySelector("#structure-members button")');
    await click('#structure-diagram');
    await waitFor('document.querySelectorAll("#structure-diagram-root .coordination-node").length>=2');
    await evaluate('Array.from(document.querySelectorAll(".coordination-node")).find(n=>n.textContent.includes("Raíz territorial QA")).querySelector("[aria-expanded]").click()');
    await waitFor('document.querySelector("#structure-diagram-root .coordination-secondary .coordination-link")');
    verify(await evaluate('document.querySelector("#structure-diagram-root .coordination-secondary").textContent.includes("Coordinación adicional")'),
        'El organigrama diferencia la rama coordinada sin duplicar la persona.');
    for (const [width,mode] of [[1440,'light'],[390,'dark']]) {
        await call('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width<768});
        await evaluate(`document.documentElement.dataset.theme='${mode}';document.getElementById('structure-diagram-root').scrollIntoView({block:'nearest'})`);
        await new Promise(resolve=>setTimeout(resolve,250));
        verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),'Organigrama en '+width+' px sin desbordamiento de página.');
        verify(await evaluate(String.raw`(()=>{
            const node=document.querySelector('.coordination-node');
            const luminance=selector=>getComputedStyle(node)[selector].match(/\d+/g).slice(0,3)
                .map(n=>Number(n)/255).map(c=>c<=.04045?c/12.92:Math.pow((c+.055)/1.055,2.4))
                .reduce((sum,c,i)=>sum+c*[.2126,.7152,.0722][i],.05);
            const text=luminance('color'),bg=luminance('backgroundColor');
            return Math.max(text,bg)/Math.min(text,bg)>=4.5;
        })()`),'Contraste legible en las tarjetas de coordinación.');
        const screenshot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(path.join(directory,'coordinacion-'+mode+'.png'),Buffer.from(screenshot.data,'base64'),{mode:0o600});
    }
    return checks;
};
