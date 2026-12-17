/* Prueba de cierre real de Chrome: perfil de disco temporal y proxy local con corte de red. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { spawn, execFileSync } = require('node:child_process');
const { once } = require('node:events');
const { createHash } = require('node:crypto');
const [base, directory] = process.argv.slice(2);
const releaseUpgrade = process.argv.includes('--release-upgrade');
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base || '') || !/^sicrat_phase1_test_[a-f0-9]{12}$/.test(path.basename(directory || ''))) throw new Error('Se requiere el entorno desechable de integration.php.');
const fixture = JSON.parse(fs.readFileSync(path.join(directory, 'pwa.json'), 'utf8'));
const profileDirectory = path.join(directory, 'chrome-persistence');
fs.mkdirSync(profileDirectory, { mode: 0o700 });
let online = true;
let blockedRequests = 0;
let interruptInstall = false;
let blockValidation = false;
let browser;
let browserDone;
let socket;
let checks = 0;
const failures = [];
const pause = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
const check = (condition, message) => { assert.ok(condition, message); checks++; };

// El corte afecta también al worker y a un proceso Chrome recién abierto, antes de cargar JavaScript.
const proxy = http.createServer((request, response) => {
    const url = new URL(request.url);
    if (url.origin !== base || !online) { if (url.origin === base) blockedRequests++; request.socket.destroy(); return; }
    if ((interruptInstall && url.pathname === '/assets/pwa/icon-512.png')
        || (blockValidation && url.pathname.startsWith('/api/pwa/'))) {
        blockedRequests++;
        request.socket.destroy();
        return;
    }
    const upstream = http.request(url, { method: request.method, headers: request.headers }, incoming => {
        response.writeHead(incoming.statusCode, incoming.headers);
        incoming.pipe(response);
    });
    upstream.on('error', () => response.destroy());
    request.pipe(upstream);
});
proxy.on('connect', (request, connection) => connection.destroy());
let call;
let evaluate;
let waitFor;
let navigate;
let pageSession;
const workerStates = [];
const send = (type, values = {}) => evaluate(`SicratPwa.send(${JSON.stringify(type)}, ${JSON.stringify(values)})`);

async function closeBrowser() {
    if (!browser) return;
    const process = browser;
    if (process.exitCode === null && process.signalCode === null && process.pid) {
        const deadline = setTimeout(() => process.kill('SIGKILL'), 5000);
        try {
            if (socket?.readyState === WebSocket.OPEN) await Promise.race([call('Browser.close'), browserDone]);
            else process.kill('SIGTERM');
            await browserDone;
        } finally { clearTimeout(deadline); }
    }
    if (socket?.readyState === WebSocket.OPEN) socket.close();
    browser = null;
    socket = null;
}
async function openBrowser() {
    const portFile = path.join(profileDirectory, 'DevToolsActivePort');
    fs.rmSync(portFile, { force: true });
    const log = fs.openSync(path.join(directory, 'pwa-persistence-chrome.log'), 'a', 0o600);
    try {
        browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
            '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
            '--disable-background-networking', '--disable-extensions', '--disable-sync', '--metrics-recording-only',
            releaseUpgrade ? '--remote-debugging-pipe' : '--remote-debugging-port=0', `--user-data-dir=${profileDirectory}`,
            `--proxy-server=http://127.0.0.1:${proxy.address().port}`, '--proxy-bypass-list=<-loopback>', 'about:blank'
        ], { stdio: ['ignore', 'ignore', log, ...(releaseUpgrade ? ['pipe','pipe'] : [])] });
    } finally { fs.closeSync(log); }
    let termination;
    browserDone = new Promise(resolve => {
        browser.once('error', error => { termination = error.message; resolve(); });
        browser.once('close', (code, signal) => { termination ??= String(signal ?? code); resolve(); });
    });
    if (releaseUpgrade) {
        // El dominio PWA de Chrome solo está disponible a clientes conectados por pipe.
        const pipe = new EventTarget();
        const [input,output] = browser.stdio.slice(3);
        pipe.readyState = WebSocket.OPEN;
        pipe.send = data => input.write(data+'\0');
        pipe.close = () => input.end();
        let buffer = '';
        output.setEncoding('utf8');
        output.on('data', chunk => {
            const messages = (buffer+chunk).split('\0');
            buffer = messages.pop();
            for (const data of messages) pipe.dispatchEvent(new MessageEvent('message',{data}));
        });
        socket = pipe;
    } else {
        let endpoint;
        for (let attempt = 0; attempt < 100 && !endpoint; attempt++) {
            if (termination !== undefined) throw new Error('Chrome terminó durante el arranque (' + termination + ').');
            if (fs.existsSync(portFile)) endpoint = /^(\d+)\n(\/devtools\/browser\/\S+)/.exec(fs.readFileSync(portFile, 'utf8'));
            if (!endpoint) await pause(100);
        }
        assert.ok(endpoint, 'Chrome publicó el puerto y el WebSocket de su perfil temporal.');
        const [, port, browserPath] = endpoint;
        socket = new WebSocket(`ws://127.0.0.1:${port}${browserPath}`);
        await new Promise((resolve, reject) => { socket.addEventListener('open', resolve, { once: true }); socket.addEventListener('error', reject, { once: true }); });
    }
    const pending = new Map();
    let sequence = 0;
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (message.method === 'ServiceWorker.workerVersionUpdated') {
            for (const version of message.params.versions) {
                if (version.scriptURL === base+'/service-worker.js') {
                    workerStates.push({ id: version.versionId, status: version.status, running: version.runningStatus });
                }
            }
        }
        if (message.method === 'Runtime.exceptionThrown') failures.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
        if (!message.id) return;
        const callback = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) callback.reject(new Error(message.error.message)); else callback.resolve(message.result);
    });
    call = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        const id = ++sequence;
        const timeout = setTimeout(() => {
            pending.delete(id);
            reject(new Error('Chrome no respondió a '+method));
        }, 20000);
        pending.set(id, { resolve: value => { clearTimeout(timeout); resolve(value); },
            reject: error => { clearTimeout(timeout); reject(error); } });
        socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
    });
    const targets = await call('Target.getTargets');
    const target = targets.targetInfos.find(target => target.type === 'page');
    await usePage(target.targetId);
    return target.targetId;
}

async function usePage(targetId) {
    const target = await call('Target.getTargetInfo',{targetId});
    let { sessionId } = await call('Target.attachToTarget', { targetId, flatten: true });
    if (target.targetInfo.type === 'tab') {
        const tabSession = sessionId;
        let page;
        const onAttach = event => {
            const message = JSON.parse(event.data);
            if (message.sessionId === tabSession && message.method === 'Target.attachedToTarget'
                && message.params.targetInfo.type === 'page') page = message.params.sessionId;
        };
        socket.addEventListener('message',onAttach);
        try {
            await call('Target.setAutoAttach',{autoAttach:true,waitForDebuggerOnStart:false,flatten:true,filter:[{type:'page'}]},tabSession);
            for (let attempt=0;attempt<100 && !page;attempt++) await pause(100);
            assert.ok(page,'Chrome adjuntó el documento de la PWA instalada.');
            sessionId = page;
        } finally { socket.removeEventListener('message',onAttach); }
    }
    pageSession = sessionId;
    await call('Page.enable', {}, sessionId);
    await call('Page.setLifecycleEventsEnabled', { enabled: true }, sessionId);
    await call('Runtime.enable', {}, sessionId);
    evaluate = async expression => {
        const result = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, sessionId);
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    };
    waitFor = async expression => {
        for (let attempt = 0; attempt < 200; attempt++) {
            if (await evaluate(expression)) return true;
            await pause(100);
        }
        throw new Error('Tiempo agotado: ' + expression + '\n' + await evaluate('document.body.innerText'));
    };
    navigate = async route => {
        const loaded = new Set();
        const onLoad = event => {
            const message = JSON.parse(event.data);
            if (message.sessionId === sessionId && message.method === 'Page.lifecycleEvent' && message.params.name === 'load') loaded.add(message.params.loaderId);
        };
        socket.addEventListener('message', onLoad);
        try {
            const navigation = await call('Page.navigate', { url: base + route }, sessionId);
            for (let attempt = 0; attempt < 200 && !loaded.has(navigation.loaderId); attempt++) await pause(100);
            assert.ok(loaded.has(navigation.loaderId), 'Carga del nuevo documento: ' + route);
        } finally { socket.removeEventListener('message', onLoad); }
    };
}
async function login(user, alreadyOnLogin = false) {
    if (!alreadyOnLogin) await navigate('/autenticacion/');
    await waitFor('Boolean(window.SicratPwa && navigator.serviceWorker.controller && document.querySelector("meta[name=csrf-token]"))');
    await evaluate('SicratPwa.refresh(true)');
    check(await evaluate(`(async () => (await fetch('/api/auth/login', { method:'POST', headers:{'Content-Type':'application/json', 'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content}, body:JSON.stringify({username:${JSON.stringify(user)},password:'Prueba PWA segura 2026'}) })).status === 200)()`), 'Login online');
    await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa?.state.unlocked)');
}
async function workerEval(expression) {
    const targets = await call('Target.getTargets');
    const worker = targets.targetInfos.find(target => target.type === 'service_worker' && target.url === base + '/service-worker.js');
    const { sessionId } = await call('Target.attachToTarget', { targetId: worker.targetId, flatten: true });
    try {
        const result = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, sessionId);
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    } finally { await call('Target.detachFromTarget', { sessionId }); }
}
async function readPersons() {
    return evaluate(`(async () => { const response = await fetch(${JSON.stringify(fixture.personsPath)}); return {status:response.status, body:await response.json()}; })()`);
}
async function ageGrant(milliseconds, futureSeen = 0) {
    // Solo la prueba modifica y vuelve a cifrar la fecha de su concesión ficticia; no hay endpoint productivo.
    return evaluate(`(async () => {
        const db = await new Promise((resolve, reject) => { const request=indexedDB.open('sicrat-offline'); request.onsuccess=()=>resolve(request.result); request.onerror=()=>reject(request.error); });
        const get=(store,id)=>new Promise(resolve=>{const r=db.transaction(store).objectStore(store).get(id);r.onsuccess=()=>resolve(r.result);});
        const current=await get('recovery','active');
        const row=await get('profiles',current.profile);
        const {key}=await get('keys',current.profile);
        const aad=new TextEncoder().encode(row.id);
        const grant=JSON.parse(new TextDecoder().decode(await crypto.subtle.decrypt({name:'AES-GCM',iv:row.sealed.iv,additionalData:aad},key,row.sealed.ciphertext)));
        grant.serverAt=Date.now()-${milliseconds}; grant.expiresAt=grant.serverAt+43200000;
        grant.context.validated_at=grant.serverAt; grant.context.expires_at=grant.expiresAt;
        grant.localAt=grant.serverAt; grant.lastSeen=${futureSeen} ? Date.now()+${futureSeen} : grant.localAt; grant.elapsedMs=0;
        const iv=crypto.getRandomValues(new Uint8Array(12));
        row.sealed={iv,ciphertext:await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad},key,new TextEncoder().encode(JSON.stringify(grant)))};
        await new Promise((resolve,reject)=>{const tx=db.transaction('profiles','readwrite');tx.objectStore('profiles').put(row);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);});
        db.close();
        return {serverAt:grant.serverAt,expiresAt:grant.expiresAt,localAt:grant.localAt};
    })()`);
}
async function upgradeRelease(originalTab) {
    const report = { browser: (await call('Browser.getVersion')).product, states: workerStates, scenarios: {} };
    const manifestId = base+'/';
    const cacheNames = () => evaluate('caches.keys()');
    const fingerprint = async file => {
        const body = Buffer.from(await (await fetch(base+file)).arrayBuffer());
        return { sha256: createHash('sha256').update(body).digest('hex'),
            version: /SICRAT_STATIC_VERSION = "([a-f0-9]{16})"/.exec(body.toString())?.[1] };
    };
    const capture = async name => {
        const { data } = await call('Page.captureScreenshot',{format:'png'},pageSession);
        fs.writeFileSync(path.join(directory,'pwa-release-'+name+'.png'),Buffer.from(data,'base64'),{mode:0o600});
    };
    const saveReport = () => fs.writeFileSync(path.join(directory,'pwa-release-result.json'),
        JSON.stringify({...report,checks,blockedRequests},null,2)+'\n',{mode:0o600});
    const statics = values => values.filter(value => value.startsWith('sicrat-static-'));
    const openPage = async (targetId,route) => { await usePage(targetId); await navigate(route); };
    const selectElection = election => evaluate(`(async () => {
        const me = (await (await fetch('/api/auth/me')).json()).data;
        const result = await fetch('/api/auth/election',{method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-Token':me.csrf_token},
            body:JSON.stringify({process:${JSON.stringify(election)}})});
        if (!result.ok) throw new Error('No se seleccionó la elección de prueba: '+result.status);
    })()`);
    try {
        await call('ServiceWorker.enable',{},pageSession);
        await navigate('/autenticacion/');
        await waitFor('window.SicratPwa && navigator.serviceWorker.controller');
        report.previous = { worker: await fingerprint('/service-worker.js'), assets: await fingerprint('/pwa-assets.js') };
        report.previous.caches = await cacheNames();
        check(statics(report.previous.caches).includes('sicrat-static-'+report.previous.assets.version),'La caché corresponde al manifiesto histórico real.');
        const standalone = await call('PWA.install',{manifestId,installUrlOrBundleUrl:base+'/autenticacion/'},pageSession);
        report.install = { completed: true };
        assert.ok(standalone);
        await call('PWA.changeAppUserSettings',{manifestId,displayMode:'standalone'},pageSession);
        const app = await call('PWA.launch',{manifestId,url:base+'/autenticacion/'},pageSession);
        await usePage(app.targetId);
        await waitFor('location.pathname.startsWith("/autenticacion") && window.SicratPwa && navigator.serviceWorker.controller');
        await call('Target.closeTarget',{targetId:originalTab});
        await call('ServiceWorker.enable',{},pageSession);
        check(await evaluate('matchMedia("(display-mode: standalone)").matches'),'La compilación anterior se abrió como app instalada.');
        await login('pwa-a',true);
        await selectElection(fixture.election);
        await navigate('/persons/');
        await waitFor('window.SicratPwa?.state.unlocked');
        const priorRead = await readPersons();
        report.previousRead = { status:priorRead.status, rows:priorRead.body?.data?.persons?.length ?? 0 };
        check(priorRead.status === 200 && JSON.stringify(priorRead.body).includes('Persona privada PWA A'),'La aplicación anterior guardó una consulta autorizada.');
        await capture('anterior');

        const draftSelector = '#pwa-release-test-draft';
        const second = await call('Target.createTarget',{url:'about:blank'});
        await openPage(second.targetId,'/assets/pwa/icon-192.png');
        check(await evaluate('location.pathname === "/assets/pwa/icon-192.png" && Boolean(navigator.serviceWorker.controller)'),
            'La segunda vista sigue controlada por el worker anterior.');
        await usePage(app.targetId);
        await call('Page.bringToFront',{},pageSession);
        // La segunda navegación puede concluir una revalidación del worker anterior.
        await send('PROBE');
        check((await readPersons()).status===200,'Se guarda una lectura tras quedar abiertas las dos vistas.');
        const grant = await send('STATUS');
        report.grantBefore = { validated:grant.context.validated_at, expires:grant.context.expires_at, records:grant.count };
        check(grant.persistent && grant.count > 0 && grant.context.expires_at-grant.context.validated_at===43200000,'La concesión original está persistida y dura doce horas.');
        // Abrir el formulario real de alta rápida y conservar la edición durante el relevo.
        const draft = await evaluate(`(() => {
            document.querySelector('#btn-persons-new')?.click();
            const input = document.querySelector('#form-register-persons #field-persons-name');
            if (!input || input.readOnly) return false;
            input.id = ${JSON.stringify(draftSelector.slice(1))};
            input.value = 'borrador ficticio';
            return true;
        })()`);
        check(draft,'La app instalada contiene un formulario con una edición pendiente.');
        report.migrations = execFileSync(process.argv.at(-1),[path.resolve(__dirname,'../database/migrate.php')],
            {env:process.env,encoding:'utf8'}).trim().split('\n');
        fs.writeFileSync(process.env.PWA_RELEASE_SWITCH,'ready\n',{mode:0o600});
        report.current = { worker: await fingerprint('/service-worker.js'), assets: await fingerprint('/pwa-assets.js') };
        check(report.previous.worker.sha256 !== report.current.worker.sha256
            && report.previous.assets.sha256 !== report.current.assets.sha256,'Worker y manifiesto cambian de huella.');
        await call('ServiceWorker.enable',{},pageSession);
        const trigger = 'navigator.serviceWorker.getRegistration().then(registration => registration.update()).then(()=>true,()=>false)';
        interruptInstall = true;
        await evaluate(trigger);
        for (let attempt=0;attempt<200 && !workerStates.some(row=>row.id!==workerStates[0]?.id && row.status==='redundant');attempt++) await pause(100);
        check(workerStates.some(row=>row.id!==workerStates[0]?.id && row.status==='redundant'),'La descarga interrumpida abandona la instalación.');
        check((await cacheNames()).includes('sicrat-static-'+report.previous.assets.version),'La interrupción conserva la caché activa previa.');
        report.scenarios.interruption = true;
        interruptInstall = false;
        blockValidation = true;
        await evaluate(trigger);
        await waitFor(`caches.keys().then(keys=>keys.includes('sicrat-static-${report.current.assets.version}')&&!keys.includes('sicrat-static-${report.previous.assets.version}'))`);
        check(await evaluate(`document.querySelector('${draftSelector}')?.value === 'borrador ficticio'`),'El relevo no recarga la pestaña ni borra el campo editado.');
        check(!await evaluate('navigator.serviceWorker.getRegistration().then(r=>Boolean(r.waiting || r.installing))'),'El nuevo Worker terminó la activación.');
        check(workerStates.some(row=>row.id!==workerStates[0]?.id && row.status==='installed')
            && workerStates.some(row=>row.id!==workerStates[0]?.id && row.status==='activated'),'Chrome observó la espera y la activación.');
        report.scenarios.tabsAndDraft = true;
        await evaluate(`document.querySelector('${draftSelector}').scrollIntoView({block:'center'})`);
        await capture('relevo');
        online = false;
        await usePage(second.targetId);
        await navigate('/assets/pwa/icon-192.png');
        check(await evaluate('document.contentType === "image/png" && !window.SicratPwa'),
            'La pestaña del icono sigue mostrando un recurso público sin recuperar la concesión.');
        await usePage(app.targetId);
        await call('Page.bringToFront',{},pageSession);
        await navigate('/persons/');
        await waitFor('document.querySelector("[data-offline-shell]") && window.SicratPwa?.state.unlocked');
        check(await waitFor('document.querySelector(".pwa-heading img")?.naturalWidth>0 && !!window.SicratSession'),
            'La pantalla sin red cargó el logotipo y el script de sesión de la compilación nueva.');
        const after = await send('STATUS');
        report.grantAfter = { validated:after.context.validated_at, expires:after.context.expires_at, records:after.count };
        check(after.profile===grant.profile && after.context.validated_at===grant.context.validated_at
            && after.context.expires_at===grant.context.expires_at && after.remainingMs<=grant.remainingMs,'El nuevo worker recupera el mismo ámbito y límite, sin reiniciar el plazo.');
        check((await send('LIST')).some(row=>JSON.stringify(row.body).includes('Persona privada PWA A')),'Los datos privados cifrados se recuperan desde IndexedDB.');
        await call('Emulation.setTimezoneOverride',{timezoneId:'America/Tijuana'},pageSession);
        check((await send('STATUS')).context.expires_at===after.context.expires_at,'Cambiar la zona civil del dispositivo mantiene el límite absoluto.');
        report.current.caches = await cacheNames();
        check(report.current.caches.length===1 && report.current.caches[0]==='sicrat-static-'+report.current.assets.version
            && await evaluate(`caches.open(${JSON.stringify(report.current.caches[0])}).then(cache=>cache.keys()).then(rows=>rows.every(row=>!/^\\/(api|media)\\//.test(new URL(row.url).pathname)))`),'Cache Storage contiene exclusivamente recursos estáticos.');
        await capture('offline');
        await usePage(second.targetId);
        await evaluate(`new Promise(resolve=>{
            const channel = new MessageChannel();
            channel.port1.onmessage = () => resolve();
            navigator.serviceWorker.controller.postMessage({type:'LOCK',quiet:true},[channel.port2]);
        })`);
        await usePage(app.targetId);
        check((await send('STATUS')).context.expires_at===after.context.expires_at,'El aviso tardío de la otra pestaña no bloquea ni renueva la concesión.');
        report.scenarios.offlineGrant = true;
        online = true;
        blockValidation = false;
        await navigate('/persons/');
        await waitFor('window.SicratPwa?.state.unlocked');
        check((await readPersons()).status === 200,'Backend y cliente nuevos funcionan con la misma cuenta y base migrada.');
        report.scenarios.navigation = true;

        await selectElection(fixture.secondElection);
        await navigate('/persons/');
        await waitFor('window.SicratPwa?.state.unlocked');
        const otherElection = await send('STATUS');
        check(otherElection.profile!==grant.profile && otherElection.context.election!==grant.context.election,'El cambio de elección usa otro perfil.');
        online = false;
        await send('PROBE');
        check(await evaluate(`SicratPwa.send('RECOVER',{profile:${JSON.stringify(grant.profile)}}).then(()=>false,()=>true)`),'La nueva elección no puede recuperar por petición la concesión anterior.');
        report.scenarios.election = true;
        execFileSync(process.argv.at(-1),[path.resolve(__dirname,'pwa-control.php'),fixture.database,'revoke-session'],{env:process.env});
        check((await send('STATUS')).unlocked,'Durante el corte continúa la concesión local.');
        online = true;
        await send('PROBE').catch(error=>{
            if (!/context|navigat/i.test(error.message)) throw error;
        });
        await waitFor('location.pathname.startsWith("/autenticacion") && window.SicratPwa && navigator.serviceWorker.controller');
        check(!(await send('STATUS')).unlocked,'Al reconectar se aplica la revocación de la sesión y la app bloquea el perfil.');
        report.scenarios.revocation = true;

        await login('pwa-a');
        check(await evaluate(`(async()=> (await fetch('/api/auth/logout',{method:'POST',
            headers:{'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content}})).ok)()`),'La app actualizada cierra la sesión en el servidor.');
        await login('pwa-b');
        check(!(await send('STATUS')).profiles.some(row=>row.user===grant.context.user),'El cambio de cuenta elimina el acceso a los perfiles anteriores.');
        check(JSON.stringify((await readPersons()).body).includes('Persona privada PWA B'),'La otra organización conserva su propio alcance.');
        report.scenarios.account = true;
    } catch (error) {
        report.failure = error.message;
        try {
            report.views = await workerEval(`(async () => (await self.clients.matchAll({type:'window'})).map(view=>({
                path:new URL(view.url).pathname, focused:view.focused, visibility:view.visibilityState, authorized:vault.authorized(view.id)
            })))()`);
        } catch { /* El resultado principal conserva el fallo aunque el worker ya haya terminado. */ }
        throw error;
    } finally {
        try {
            if (report.install?.completed) {
                await call('PWA.uninstall',{manifestId});
                report.uninstalled = true;
            }
        } catch (error) {
            report.cleanupFailure = error.message;
            if (!report.failure) throw error;
        } finally { saveReport(); }
    }
    console.log(`Actualización de release PWA: ${checks} comprobaciones Chrome.`);
}
async function main() {
    proxy.listen(0, '127.0.0.1');
    await once(proxy, 'listening');
    const tab = await openBrowser();
    if (releaseUpgrade) return upgradeRelease(tab);
    await navigate('/assets/pwa/icon-192.png');
    await evaluate(`new Promise((resolve,reject)=>{
        const request=indexedDB.open('sicrat-offline',1);
        request.onupgradeneeded=()=>{const db=request.result;db.createObjectStore('profiles',{keyPath:'id'});const records=db.createObjectStore('records',{keyPath:['profile','key']});records.createIndex('profile','profile');records.createIndex('module',['profile','module']);};
        request.onsuccess=()=>{const db=request.result;const tx=db.transaction('profiles','readwrite');tx.objectStore('profiles').put({id:'legacy-test',user:-1,schema:1});tx.oncomplete=()=>{db.close();resolve();};};request.onerror=()=>reject(request.error);
    })`);
    await login('pwa-a');
    check(!(await send('STATUS')).profiles.some(row=>row.id==='legacy-test'), 'Migración de esquema 1 a 2 y limpieza de perfil anterior tras validar');
    await evaluate(`(async () => { const me=(await(await fetch('/api/auth/me')).json()).data; await fetch('/api/auth/election',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':me.csrf_token},body:JSON.stringify({process:${JSON.stringify(fixture.election)}})}); })()`);
    await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa?.state.unlocked)');
    check((await send('STATUS')).persistent, 'El perfil tiene recuperación persistente');
    check((await readPersons()).status === 200, 'Consulta autorizada guardada');
    const keyAudit = await workerEval(`(async () => {
        const {key}=await storage.get('keys',vault.active.profile.id);
        let rejected=0; for(const format of ['raw','jwk']) {try {await crypto.subtle.exportKey(format,key);} catch {rejected++;}}
        return {native:key instanceof CryptoKey,extractable:key.extractable,rejected,raw:JSON.stringify(await storage.get('keys',vault.active.profile.id))};
    })()`);
    check(keyAudit.native && !keyAudit.extractable && keyAudit.rejected === 2 && !keyAudit.raw.includes('"k":'), 'CryptoKey recuperada no exportable; sin representación raw/JWK');
    check(await evaluate('sessionStorage.getItem("sicrat-pwa-session") === null && localStorage.getItem("sicrat-pwa-session") === null'), 'No se guarda el secreto anterior en Web Storage');
    online = false;
    for (const age of [30 * 60000, 2 * 3600000, 6 * 3600000, 12 * 3600000 - 60000]) {
        const grant = await ageGrant(age);
        await evaluate('sessionStorage.clear()');
        await closeBrowser();
        await openBrowser();
        await navigate('/persons/');
        await waitFor('Boolean(document.querySelector("[data-offline-shell]") && window.SicratPwa?.state.unlocked)');
        const status = await send('STATUS');
        check(status.context.validated_at === grant.serverAt && status.context.expires_at === grant.expiresAt, 'Reapertura no renueva la concesión a los ' + age / 60000 + ' minutos');
        check(status.remainingMs > 0 && status.remainingMs <= 43200000 - age, 'El tiempo restante descuenta el cierre completo');
        check((await send('LIST')).some(row => JSON.stringify(row.body).includes('Persona privada PWA A')), 'Datos autorizados recuperados tras reiniciar Chrome');
        check(await evaluate('sessionStorage.getItem("sicrat-pwa-session") === null'), 'Recuperación sin sessionStorage');
    }
    check(blockedRequests > 0, 'El servidor fue inaccesible también para procesos recién abiertos');
    await ageGrant(2 * 3600000, 3600000);
    await evaluate('sessionStorage.clear()');
    await closeBrowser(); await openBrowser(); await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa && document.getElementById("offline-state").textContent.includes("reloj"))');
    check(!(await send('STATUS')).unlocked, 'Retroceder el reloj respecto al último uso bloquea la recuperación');
    await ageGrant(43200001);
    await evaluate('sessionStorage.clear()');
    await closeBrowser(); await openBrowser(); await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa && document.getElementById("offline-state").textContent.includes("12 horas"))');
    check(!(await send('STATUS')).unlocked && await evaluate('document.getElementById("offline-content").hidden'), 'Concesión vencida no muestra datos');
    check(await evaluate('SicratPwa.send("LIST").then(()=>false,()=>true)'), 'Concesión vencida tampoco permite LIST');

    online = true;
    await login('pwa-a');
    const renewed = await send('STATUS');
    check(renewed.context.expires_at - renewed.context.validated_at === 43200000 && renewed.remainingMs > 43100000, 'Una nueva validación real renueva 12 horas');
    await readPersons();
    await login('pwa-b');
    const b = await send('STATUS');
    check(b.profile !== fixture.a.profile && !b.profiles.some(row => row.user === fixture.a.user), 'B no conserva perfiles de A');
    check(await workerEval(`(async () => !(await storage.get('keys',${JSON.stringify(fixture.a.profile)})))()`), 'Cambiar de cuenta elimina la clave de A');
    await readPersons();
    online = false;
    check(await evaluate(`SicratPwa.send('RECOVER',{profile:${JSON.stringify(fixture.a.profile)}}).then(()=>false,()=>true)`), 'La página no puede pedir recuperar A');
    await evaluate('sessionStorage.clear()');
    await closeBrowser(); await openBrowser(); await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa?.state.unlocked)');
    const records = JSON.stringify(await send('LIST'));
    check(records.includes('Persona privada PWA B') && !records.includes('Persona privada PWA A'), 'Tras otro cierre, solo se recupera B');

    online = true;
    await login('pwa-b');
    check(await evaluate(`(async () => (await fetch('/api/auth/logout',{method:'POST',headers:{'X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content}})).status === 200)()`), 'Logout del servidor');
    check(await workerEval("(async () => !(await storage.get('recovery','active')) && !(await storage.profiles()).length && !(await storage.get('keys'," + JSON.stringify(b.profile) + ")))()"), 'Logout elimina claves, perfiles y autorización recuperable');
    online = false;
    await evaluate('sessionStorage.clear()');
    await closeBrowser(); await openBrowser(); await navigate('/persons/');
    await waitFor('Boolean(window.SicratPwa && document.getElementById("offline-state").textContent.includes("requiere conexión"))');
    check(!(await send('STATUS')).unlocked && await evaluate('SicratPwa.send("RECOVER").then(()=>false,()=>true)'), 'Reabrir después de logout no recupera datos');

    online = true;
    await login('pwa-b');
    await workerEval(`(async () => { globalThis.originalPutIf=storage.putIf; storage.putIf=(store,...args)=>{if(store==='keys')throw new DOMException('Prueba de clonación','DataCloneError');return originalPutIf(store,...args);};await storage.clear(vault.active.profile.id,true);vault.lock(); })()`);
    const fallback = await send('CONNECT');
    check(fallback.unlocked && !fallback.persistent, 'Fallback conserva solo acceso de sesión cuando CryptoKey no puede persistir');
    check(await workerEval("(async () => !(await storage.get('recovery','active')) && !(await storage.get('keys',vault.active.profile.id)))()"), 'Fallback no guarda claves exportadas ni habilita recuperación falsa');
    await workerEval('storage.putIf=originalPutIf');
    assert.deepEqual(failures, []);
    console.log(`Persistencia PWA: ${checks} comprobaciones Chrome, cierres completos y reapertura sin red.`);
}
main().catch(error => { console.error(error.stack || error); process.exitCode = 1; }).finally(async () => {
    await closeBrowser();
    proxy.closeAllConnections();
    proxy.close();
});
