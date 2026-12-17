'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async ({directory,call,evaluate,waitFor,navigate,pause})=>{
    let checks=0;
    const timings={};
    const verify=(condition,label)=>{assert.ok(condition,label);checks++;};
    const viewport=async(width,height=1020)=>{
        await call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<768});
        await call('Emulation.setTouchEmulationEnabled',{enabled:width<768,maxTouchPoints:1});
        await pause(200);
    };
    const capture=async name=>{
        const {width,height,scroll} = await evaluate(`({width:innerWidth,height:innerHeight,
            scroll:document.querySelector('.page-content')?.scrollHeight || innerHeight})`);
        const tall = !name.includes('exportaciones') && scroll>height;
        if (tall) await viewport(width,Math.min(scroll+36,8500));
        const {cssContentSize}=await call('Page.getLayoutMetrics');
        const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,
            clip:{x:0,y:0,width:cssContentSize.width,height:Math.min(cssContentSize.height,9000),scale:1}});
        fs.writeFileSync(path.join(directory,name+'.png'),Buffer.from(shot.data,'base64'));
        if (tall) await viewport(width,height);
    };
    const login=async (username,password,election)=>{
        await navigate('/autenticacion/');
        await waitFor('window.SicratPwa && navigator.serviceWorker.controller && document.querySelector("meta[name=csrf-token]")');
        await evaluate('SicratPwa.refresh(true)');
        const success=await evaluate(`(async()=>{
            const headers={'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content};
            const request=await fetch('/api/auth/login',{method:'POST',headers,body:JSON.stringify({username:${JSON.stringify(username)},password:${JSON.stringify(password)}})});
            if(!request.ok) return false;
            const session=await fetch('/api/auth/me');
            if(!session.ok) throw new Error('Sesión de Estadísticas: HTTP '+session.status);
            const me=await session.json();
            headers['X-CSRF-Token']=me.data.csrf_token;
            return (await fetch('/api/auth/election',{method:'POST',headers,body:JSON.stringify({process:${JSON.stringify(election)}})})).ok;
        })()`);
        verify(success,'Sesión de navegador sintética');
    };
    const setup=JSON.parse(fs.readFileSync(path.join(directory,'etapa6.json')));
    await login('administrador',' nueva contraseña ',setup.election);
    await viewport(1280);
    await navigate('/');
    await waitFor('document.getElementById("dashboard")?.dataset.loaded==="true" && document.querySelector("#db-quick a")');
    timings.dashboardMs=await evaluate('Math.round(performance.now())');
    verify(await evaluate('document.querySelectorAll("#db-quick a").length===8'),'Acciones rápidas según autorización');
    await capture('01-dashboard-escritorio');
    await viewport(390);
    verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),'Dashboard móvil sin desborde');
    await capture('02-dashboard-movil');
    await viewport(1920);
    await evaluate('document.getElementById("light-dark-mode").click()');
    await waitFor('document.documentElement.dataset.theme==="dark"');
    await capture('03-dashboard-oscuro');
    await evaluate('document.getElementById("light-dark-mode").click()');
    await waitFor('document.documentElement.dataset.theme==="light"');
    await navigate('/statistics/');
    const tab=async (key,label)=>{
        await waitFor(`document.querySelector('[data-section="${key}"]')`);
        const start=Date.now();
        await evaluate(`document.querySelector('[data-section="${key}"]').click()`);
        await waitFor(`document.querySelector(".stats-result-title h3")?.textContent===${JSON.stringify(label)} && document.getElementById("stats-status").textContent===""`);
        timings[key]=Date.now()-start;
        checks++;
        await pause(350);
    };
    await waitFor('document.querySelector(".stats-result-title h3")?.textContent==="Panorama general" && !!document.querySelector(".apexcharts-canvas")');
    timings.initialStatisticsMs=await evaluate('Math.round(performance.now())');
    for (const width of [320,390,768,1280,1920]) {
        await viewport(width);
        verify(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),'Estadísticas sin desborde en '+width);
    }
    await viewport(1280);
    await capture('04-panorama-general');
    await waitFor('[...document.querySelectorAll(".stats-charts button")].some(button=>!button.hidden)');
    const visibleCut = await evaluate('document.querySelector(".stats-result-title time").dateTime');
    await evaluate(`(() => {
        const click = HTMLAnchorElement.prototype.click;
        const fillText = CanvasRenderingContext2D.prototype.fillText;
        CanvasRenderingContext2D.prototype.fillText = function (label, ...args) {
            if (label.startsWith('Corte UTC')) window.__chartCutoff = label;
            return fillText.call(this, label, ...args);
        };
        HTMLAnchorElement.prototype.click = function () {
            if (this.download === 'sicrat-grafica.png') {
                window.__chartPng = this.href;
                CanvasRenderingContext2D.prototype.fillText = fillText;
                HTMLAnchorElement.prototype.click = click;
                return;
            }
            return click.call(this);
        };
        [...document.querySelectorAll(".stats-charts button")].find(button=>!button.hidden).click();
    })()`);
    await waitFor('window.__chartPng?.startsWith("data:image/png;base64,")');
    const png = Buffer.from((await evaluate('window.__chartPng')).split(',')[1],'base64');
    verify(await evaluate('window.__chartCutoff')==='Corte UTC · '+visibleCut.replace('T',' ').replace('Z',''),
        'La gráfica PNG conserva el corte de la consulta representada.');
    verify(png.subarray(0,8).equals(Buffer.from([137,80,78,71,13,10,26,10])) &&
        png.readUInt32BE(16)>640 && png.readUInt32BE(20)>200,'Descarga PNG de ApexCharts con resolución ampliada.');
    fs.writeFileSync(path.join(directory,'estadisticas-grafica.png'),png);
    await tab('population','Composición poblacional');await capture('05-composicion-poblacional');
    await tab('territory','Distribución territorial');
    await waitFor('document.querySelector(".stats-map .leaflet-overlay-pane svg path")');
    await capture('06-distribucion-territorial');
    await tab('structure','Composición organizacional');await capture('07-composicion-organizacional');
    await tab('operations','Seguimiento operativo');
    verify(await evaluate('!document.querySelector(".leaflet-container")'),'La pestaña anterior libera Leaflet');
    await capture('08-seguimiento-operativo');
    await tab('care','Atención y solicitudes');await capture('09-atencion-y-solicitudes');
    await tab('surveys','Encuestas');await capture('10-encuestas');
    await tab('resources','Recursos');await capture('11-finanzas');
    await evaluate('(()=>{const select=document.querySelector("#stats-options [name=source]"); select.value="inventario";select.dispatchEvent(new Event("change",{bubbles:true}));})()');
    await waitFor('document.getElementById("stats-results").textContent.includes("Existencias al corte operativo")');
    await capture('12-inventario');
    await tab('quality','Calidad de información');await capture('13-calidad');
    await tab('overview','Panorama general');
    await evaluate('(()=>{const form=document.getElementById("stats-filters");form.elements.compare.checked=true;form.elements.compare.dispatchEvent(new Event("change"));})()');
    await waitFor('document.getElementById("stats-results").textContent.includes("Comparación de periodos")');
    await capture('14-filtros-y-comparacion');
    await evaluate('document.getElementById("stats-export").click()');
    verify(await evaluate('document.getElementById("stats-export-dialog").open'),'Exportación disponible');
    await capture('15-exportaciones');
    await evaluate('document.getElementById("stats-export-close").click()');
    await tab('care','Atención y solicitudes');
    await evaluate(`(()=>{
        const form=document.getElementById("stats-filters");
        form.elements.period.value="custom";
        form.elements.period.dispatchEvent(new Event("change"));
        form.elements.from.value="2001-01-01";
        form.elements.to.value="2001-01-31";
        form.requestSubmit();
    })()`);
    await waitFor('document.querySelector(".stats-result-title")?.textContent.includes("2001-01-31") && document.getElementById("stats-results").textContent.includes("No disponible")');
    await capture('18-sin-informacion');
    await evaluate(`(()=>{
        const form=document.getElementById("stats-filters");
        form.elements.period.value="month";
        form.elements.period.dispatchEvent(new Event("change"));
    })()`);
    await tab('overview','Panorama general');
    await evaluate('document.getElementById("light-dark-mode").click()');
    await waitFor('document.documentElement.dataset.theme==="dark" && !!document.querySelector(".apexcharts-theme-dark")');
    await capture('16-estadisticas-oscuro');
    await login('dashboard-a','Dashboard segura 2026',setup.election);
    await viewport(390);
    await navigate('/statistics/');
    await waitFor('document.querySelector(".stats-result-title h3")?.textContent==="Panorama general"');
    verify(await evaluate('!document.querySelector("[data-section=resources]")'),'La navegación restringida oculta Recursos');
    await capture('17-permisos-restringidos');
    await navigate('/');
    await waitFor('document.querySelector("#db-quick a[href*=eventos]")');
    await evaluate('document.querySelector("#db-quick a[href*=eventos]").click()');
    await waitFor('document.getElementById("operation-create-dialog")?.open===true');
    verify(await evaluate('location.search.includes("return=dashboard")'),'Acceso rápido abre el formulario existente de Eventos');
    fs.writeFileSync(path.join(directory,'etapa6-navegador.json'),JSON.stringify(timings,null,2));
    return checks;
};
