'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');

module.exports=async ({directory,call,evaluate,waitFor,navigate})=>{
    const [password,processId,officialProcess]=JSON.parse(fs.readFileSync(directory+'/session.json'));
    await navigate('/autenticacion/');
    async function post(path,data) {
        const status=await evaluate("(async()=>{const r=await fetch("+JSON.stringify(path)+",{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':(location.pathname.startsWith('/autenticacion') && "+JSON.stringify(path)+"==='/api/auth/login' ? document.querySelector('meta[name=csrf-token]').content : (await (await fetch('/api/auth/me')).json()).data.csrf_token)},body:"+JSON.stringify(JSON.stringify(data))+"});return r.status;})()");
        assert.equal(status,200);
    }
    await post('/api/auth/login',{username:'administrador',password});
    await post('/api/auth/election',{process:processId});
    await navigate('/administration/?tab=geography');
    await waitFor('document.querySelector("#geo-kind [value=review]") && !document.querySelector("#administration-geography").hidden');
    assert.ok(await evaluate('document.querySelector("#geo-kind [value=review]").textContent.includes("catálogo postal") && !document.querySelector("aside a[href*=geography]")'));
    await navigate('/sections/');
    await waitFor('document.querySelector("#sections-batch")?.offsetWidth');
    await evaluate('document.getElementById("sections-batch").click()');
    await waitFor('document.getElementById("batch-state").options.length>1');
    await evaluate('document.getElementById("batch-state").value="19";document.getElementById("batch-state").dispatchEvent(new Event("change"));true');
    await waitFor('document.querySelector("#batch-criteria input")');
    const field='document.querySelector("#batch-criteria input")';
    for (const width of [1280,390]) {
        await call('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:width===390});
        await evaluate('document.documentElement.dataset.theme="'+(width===390?'dark':'light')+'";true');
        await evaluate('(()=>{const el='+field+';el.focus();el.value="nicolas";el.dispatchEvent(new Event("input",{bubbles:true}));return true;})()');
        await waitFor('document.querySelector("#batch-criteria [role=option] mark")');
        assert.ok(await evaluate('(()=>{const list=document.querySelector("#batch-criteria [role=listbox]"); const b=list.getBoundingClientRect();return list.innerText.includes("Nicolás") && b.left>=0 && b.right<=innerWidth && !list.querySelector("button")})()'));
        const key=async key=>call('Input.dispatchKeyEvent',{type:'keyDown',key,code:key,windowsVirtualKeyCode:{ArrowDown:40,Escape:27,Enter:13}[key]});
        await key('ArrowDown');
        assert.ok(await evaluate(field+'.hasAttribute("aria-activedescendant")'));
        await key('Escape');
        assert.equal(await evaluate(field+'.getAttribute("aria-expanded")'),'false');
        await key('ArrowDown');
        await waitFor(field+'.getAttribute("aria-expanded")==="true"');
        await key('Enter');
        await waitFor('document.querySelector("#batch-criteria button")');
        if (width===1280) await evaluate('document.querySelector("#batch-criteria button").click()');
    }
    await evaluate('document.getElementById("batch-preview").click()');
    await waitFor('!document.getElementById("batch-confirm").hidden');
    assert.ok(await evaluate('document.getElementById("batch-result").textContent.includes("0102")'));
    await evaluate('document.getElementById("batch-method").value="file";document.getElementById("batch-method").dispatchEvent(new Event("change"));true');
    const {root}=await call('DOM.getDocument');
    const {nodeId}=await call('DOM.querySelector',{nodeId:root.nodeId,selector:'#batch-upload'});
    for (const name of ['qa.csv','qa.xlsx']) {
        await evaluate('document.getElementById("batch-columns").replaceChildren()');
        await call('DOM.setFileInputFiles',{nodeId,files:[directory+'/'+name]});
        await evaluate('document.getElementById("batch-read").click()');
        await waitFor('document.querySelector("#batch-columns select")');
        await evaluate('document.querySelector("#batch-columns select").value="0";document.getElementById("batch-preview").click()');
        await waitFor('!document.getElementById("batch-result").hidden && !document.getElementById("batch-form").inert');
    }
    await evaluate('document.getElementById("batch-confirm").click()');
    await waitFor('document.getElementById("batch-confirm").hidden && document.getElementById("batch-status").textContent.includes("1")');
    if (officialProcess) {
        await post('/api/auth/election',{process:officialProcess});
        await call('Network.enable');
        await call('Network.setBlockedURLs',{urls:['https://tile.openstreetmap.org/*']});
        await call('Page.addScriptToEvaluateOnNewDocument',{source: String.raw`
            Object.defineProperty(window,'SicratMaps',{configurable:true,set(maps) {
                const create=maps.create;
                maps.create=(...args)=>{const map=create(...args);window.officialMap=map;return map;};
                Object.defineProperty(window,'SicratMaps',{value:maps,writable:true});
            }});
        `});
        await navigate('/territory/?type=distrito_local');
        await waitFor('document.querySelector(".territory-list button") && window.officialMap && Object.values(officialMap._layers).filter(layer=>layer.feature?.properties.type==="distrito_local").length===26');
        const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(directory+'/ine-oficial-territorio.png',Buffer.from(shot.data,'base64'));
        await navigate('/sections/');
        await waitFor('document.querySelector("#sections-batch")?.offsetWidth');
        await evaluate('document.getElementById("sections-batch").click()');
        await waitFor('document.querySelector("#batch-criteria input")');
        await evaluate('(()=>{const f=document.querySelector("#batch-criteria input");f.focus();f.value="monterrey";f.dispatchEvent(new Event("input"));return true})()');
        await waitFor('document.querySelector("#batch-criteria [role=option]")');
        await evaluate('document.querySelector("#batch-criteria [role=option]").click();document.getElementById("batch-preview").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("Encontradas 747")');
        await evaluate('document.getElementById("batch-all").checked=true;document.getElementById("batch-all").dispatchEvent(new Event("change"));document.getElementById("batch-preview").click()');
        await waitFor('document.getElementById("batch-summary").textContent.includes("Nuevas: 3132") && !document.getElementById("batch-form").inert');
        const rows='document.querySelectorAll("#batch-table tbody tr")';
        assert.equal(await evaluate(rows+'.length'),10);
        assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Catálogo oficial: 3156") && document.getElementById("batch-summary").textContent.includes("En revisión: 24")'));
        assert.equal(await evaluate('document.querySelectorAll("#batch-result details").length'),0);
        const change=async (id,value)=>evaluate('document.getElementById('+JSON.stringify('batch-'+id)+').value='+JSON.stringify(value)+';document.getElementById('+JSON.stringify('batch-'+id)+').dispatchEvent(new Event("change"));true');
        await change('category','new');
        await waitFor('document.getElementById("batch-page-info").textContent.includes("de 3132") && !document.getElementById("batch-form").inert');
        const first=await evaluate(rows+'[0].dataset.code');
        await evaluate('[...document.querySelectorAll("#batch-result button")].find(b=>b.textContent==="Siguiente").click()');
        await waitFor('document.getElementById("batch-page-info").textContent.includes("11–20") && !document.getElementById("batch-form").inert');
        assert.notEqual(await evaluate(rows+'[0].dataset.code'),first);
        assert.equal(await evaluate(rows+'.length'),10);
        for (const limit of [25,50,10]) {
            await change('limit',String(limit));
            await waitFor(rows+'.length==='+limit+' && !document.getElementById("batch-form").inert');
            assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Nuevas: 3132")'));
        }
        await evaluate('document.getElementById("batch-search").value="0100";document.getElementById("batch-search").dispatchEvent(new Event("input"));true');
        await waitFor(rows+'.length===1 && '+rows+'[0].dataset.code==="0100" && !document.getElementById("batch-form").inert');
        assert.equal(await evaluate(rows+'[0].dataset.status'),'new');
        await evaluate('document.getElementById("batch-search").value="";true');
        await change('category','review');
        await waitFor('document.getElementById("batch-page-info").textContent.includes("de 24") && !document.getElementById("batch-form").inert');
        assert.equal(await evaluate(rows+'.length'),10);
        for (const width of [1280,390]) {
            await call('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:width===390});
            await evaluate('document.getElementById("batch-table").scrollIntoView({block:"start"});true');
            assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1 && document.querySelectorAll("#batch-table tbody tr").length<=50 && document.getElementById("batch-result").textContent.length<12000'));
            const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
            fs.writeFileSync(directory+'/alta-masiva-3156-'+width+'.png',Buffer.from(shot.data,'base64'));
        }
        await evaluate('document.querySelector("#batch-table tbody [aria-label=\\"Revisar sección 0219\\"]").click()');
        await waitFor('!document.getElementById("batch-review").hidden');
        assert.ok(await evaluate('document.getElementById("batch-review-data").textContent.includes("CARMEN") && document.getElementById("batch-candidate").options.length===2'));
        assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'));
        const reviewShot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(directory+'/alta-masiva-revisar-390.png',Buffer.from(reviewShot.data,'base64'));
        async function fillResolution(group) {
            await evaluate('document.getElementById("batch-candidate").selectedIndex=1;document.getElementById("batch-candidate").dispatchEvent(new Event("change"));'+
                'document.getElementById("batch-group").checked='+group+';document.getElementById("batch-group").dispatchEvent(new Event("change"));'+
                'document.getElementById("batch-justification").value="Referencia documental municipal: El Carmen, Nuevo León. Revisión Chrome.";document.getElementById("batch-acknowledged").checked=true;true');
        }
        await fillResolution(false);
        await evaluate('document.getElementById("batch-apply").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("1 equivalencias registradas") && !document.getElementById("batch-form").inert');
        assert.ok(await evaluate('document.getElementById("batch-category").value==="review" && document.getElementById("batch-summary").textContent.includes("En revisión: 23") && document.getElementById("batch-confirm").textContent.includes("3133")'));
        await evaluate('document.querySelector("#batch-table tbody [aria-label=\\"Revisar sección 2437\\"]").click()');
        await waitFor('!document.getElementById("batch-review").hidden');
        await fillResolution(true);
        assert.ok(await evaluate('document.getElementById("batch-group-info").textContent.includes("23 secciones") && document.getElementById("batch-group-info").textContent.includes("distrito local 04")'));
        await evaluate('document.getElementById("batch-apply").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("23 equivalencias registradas") && !document.getElementById("batch-form").inert');
        assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Nuevas: 3156") && document.getElementById("batch-summary").textContent.includes("En revisión: 0") && document.getElementById("batch-category").value==="review"'));
        await change('category','new');
        await waitFor('document.getElementById("batch-page-info").textContent.includes("de 3156") && !document.getElementById("batch-form").inert');
        assert.equal(await evaluate(rows+'.length'),10);
        console.log('Chrome · 3156 oficiales, tabla de 10/25/50, búsqueda, categorías, revisión individual/grupal y diseño móvil.');
    }

};
