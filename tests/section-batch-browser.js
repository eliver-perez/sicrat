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
    // Native confirmation dialogs, persistent discard/revert and a real provisional enrollment.
    await evaluate('document.getElementById("batch-method").value="catalog";document.getElementById("batch-method").dispatchEvent(new Event("change"));document.querySelectorAll("#batch-criteria button").forEach(button=>button.click());true');
    await evaluate('(()=>{const input=document.querySelector("#batch-criteria input");input.focus();input.value="carmen";input.dispatchEvent(new Event("input"));return true})()');
    await waitFor('document.querySelector("#batch-criteria [role=option]")');
    await evaluate('document.querySelector("#batch-criteria [role=option]").click();document.getElementById("batch-preview").click()');
    await waitFor('document.getElementById("batch-summary").textContent.includes("En revisión: 2")');
    assert.ok(await evaluate('document.querySelector("#batch-table button[data-section] svg[data-lucide=eye]")?.getBoundingClientRect().width>0'));
    async function open(number) {
        await evaluate('[...document.querySelectorAll("#batch-table button[data-section]")].find(button=>button.dataset.section==='+JSON.stringify(String(number))+').click()');
        await waitFor('!document.getElementById("batch-review").hidden');
    }
    async function decide(id) {
        const click=evaluate('document.getElementById('+JSON.stringify('batch-'+id)+').click()');
        await new Promise(resolve=>setTimeout(resolve,200));
        await call('Page.handleJavaScriptDialog',{accept:true});await click;
        await waitFor('document.getElementById("batch-review").hidden && document.getElementById("batch-status").textContent.includes("Decisión guardada")');
    }
    await open(9106);await decide('discard');
    assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Descartadas: 1")'));
    await navigate('/sections/');
    await waitFor('document.querySelector("#sections-batch")?.offsetWidth');
    await evaluate('document.getElementById("sections-batch").click()');
    await waitFor('document.getElementById("batch-summary").textContent.includes("Descartadas: 1")');
    await open(9106);await decide('revert');
    assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Descartadas: 0")'));
    await open(9106);await decide('discard');
    await open(9107);await decide('provisional');
    await evaluate('document.getElementById("batch-confirm").click()');
    await waitFor('document.getElementById("batch-status").textContent.includes("Provisionales 1") && document.getElementById("batch-confirm").hidden');
    assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Pendientes de completar: 1")'));
    await waitFor('[...document.querySelectorAll("#table-sections tbody tr")].some(row=>row.textContent.includes("9107") && row.textContent.includes("Pendiente de completar"))');
    await evaluate('[...document.querySelectorAll("#table-sections tbody tr")].find(row=>row.textContent.includes("9107")).querySelector("button").click()');
    await waitFor('!document.getElementById("sections-completion").hidden && [...document.getElementById("select-sections-municipality").options].some(option=>option.textContent.includes("El Carmen"))');
    await evaluate('(()=>{const city=document.getElementById("select-sections-municipality");city.value=[...city.options].find(option=>option.textContent.includes("El Carmen")).value;city.dispatchEvent(new Event("change"));document.getElementById("section-complete-local").value="1";document.getElementById("section-complete-federal").value="3";document.getElementById("section-complete-reason").value="Municipio y distritos cotejados con el catálogo autorizado en Chrome.";document.getElementById("btn-sections-register").click();return true})()');
    await waitFor('document.getElementById("sections-completion").hidden && !document.getElementById("btn-sections-register").offsetWidth');
    assert.ok(await evaluate('[...document.querySelectorAll("#table-sections tbody tr")].some(row=>row.textContent.includes("9107") && !row.textContent.includes("Pendiente de completar"))'));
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
        await waitFor('document.getElementById("batch-summary").textContent.includes("Registrables: 747")');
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
        await evaluate('[...document.querySelectorAll("#batch-result button")].find(b=>b.textContent==="Siguiente" || b.title==="Siguiente").click()');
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
        await evaluate('document.getElementById("batch-search").focus();document.getElementById("batch-search").value="";document.getElementById("batch-search").dispatchEvent(new Event("input"));true');
        await call('Input.insertText',{text:'carmen'});
        await waitFor('document.getElementById("batch-page-info").textContent==="0 registros"');
        assert.ok(await evaluate('document.activeElement===document.getElementById("batch-search") && document.activeElement.selectionStart===6'));
        await call('Input.dispatchKeyEvent',{type:'keyDown',key:'Backspace',code:'Backspace',windowsVirtualKeyCode:8});
        await call('Input.dispatchKeyEvent',{type:'keyUp',key:'Backspace',code:'Backspace',windowsVirtualKeyCode:8});
        await waitFor('document.getElementById("batch-search").value==="carme"');
        assert.ok(await evaluate('document.activeElement===document.getElementById("batch-search") && document.activeElement.selectionStart===5'));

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
        await evaluate('document.querySelector("#batch-table tbody button[data-section]").click()');
        await waitFor('!document.getElementById("batch-review").hidden');
        assert.ok(await evaluate('document.getElementById("batch-review-data").textContent.includes("CARMEN") && document.querySelectorAll("#batch-suggestions button").length===1'));
        assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'));
        const reviewShot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        fs.writeFileSync(directory+'/alta-masiva-revisar-390.png',Buffer.from(reviewShot.data,'base64'));
        async function selectOperative(id,query,label) {
            await evaluate('(()=>{const input=document.getElementById('+JSON.stringify('batch-'+id)+');input.focus();input.value="";input.dispatchEvent(new Event("input"));return true})()');
            await call('Input.insertText',{text:query});
            await waitFor('document.getElementById('+JSON.stringify('batch-'+id)+').parentElement.querySelector("[role=option]")');
            await evaluate('[...document.getElementById('+JSON.stringify('batch-'+id)+').parentElement.querySelectorAll("[role=option]")].find(item=>item.textContent.includes('+JSON.stringify(label)+')).click()');
        }
        async function fillResolution(group) {
            await selectOperative('candidate','carmen','El Carmen');
            await selectOperative('local','04','04');
            await selectOperative('federal','13','13');
            await evaluate('document.getElementById("batch-group").checked='+group+';document.getElementById("batch-group").dispatchEvent(new Event("change"));'+
                'document.getElementById("batch-justification").value="Referencia documental municipal: El Carmen, Nuevo León. Revisión Chrome.";document.getElementById("batch-proposal").click();true');
            await waitFor('!document.getElementById("batch-apply").disabled');
            await evaluate('document.getElementById("batch-acknowledged").checked=true;true');
        }
        await fillResolution(false);
        await evaluate('document.getElementById("batch-apply").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("1 equivalencias registradas") && !document.getElementById("batch-form").inert');
        assert.ok(await evaluate('document.getElementById("batch-category").value==="review" && document.getElementById("batch-summary").textContent.includes("En revisión: 23") && document.getElementById("batch-confirm").textContent.includes("3133")'));
        await evaluate('document.querySelector("#batch-table tbody button[data-section]").click()');
        await waitFor('!document.getElementById("batch-review").hidden');
        await fillResolution(true);
        assert.ok(await evaluate('document.getElementById("batch-proposal-data").textContent.includes("23 secciones") && document.getElementById("batch-proposal-data").textContent.includes("distrito local 04")'));
        await evaluate('document.getElementById("batch-apply").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("23 equivalencias registradas") && !document.getElementById("batch-form").inert');
        assert.ok(await evaluate('document.getElementById("batch-summary").textContent.includes("Nuevas: 3156") && document.getElementById("batch-summary").textContent.includes("En revisión: 0") && document.getElementById("batch-category").value==="review"'));
        await change('category','new');
        await waitFor('document.getElementById("batch-page-info").textContent.includes("de 3156") && !document.getElementById("batch-form").inert');
        assert.equal(await evaluate(rows+'.length'),10);
        assert.ok(await evaluate('DataTable.isDataTable(document.getElementById("batch-table"))'));
        await evaluate('document.querySelector("#batch-table th").click()');
        await waitFor('new DataTable.Api("#batch-table").order()[0][1]==="desc"');
        await waitFor('document.querySelector("#batch-table tbody tr").dataset.code==="3156" || Number(document.querySelector("#batch-table tbody tr").dataset.code)>3000');
        await evaluate('document.getElementById("batch-confirm").click()');
        await waitFor('document.getElementById("batch-status").textContent.includes("Registradas 3156") && document.getElementById("batch-confirm").hidden');
        await navigate('/sections/');
        await waitFor('document.querySelector("#sections-batch")?.offsetWidth');
        await evaluate('document.getElementById("sections-batch").click()');
        await waitFor('document.getElementById("batch-summary").textContent.includes("Ya registradas: 3156")');
        assert.ok(await evaluate('document.getElementById("batch-category").value==="new" && document.getElementById("batch-confirm").hidden && new DataTable.Api("#batch-table").order()[0][1]==="desc"'));
        console.log('Chrome · 3156 oficiales, tabla de 10/25/50, búsqueda, categorías, revisión individual/grupal y diseño móvil.');
    }

};
