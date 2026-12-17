/* Dashboard has no offline writes. The existing service worker owns encrypted reads. */
var homeURL;
function InitializeValues(home) {
    homeURL = home;
    if (typeof callBack !== 'undefined' && ['missingInfo', 'deniedAccess'].includes(callBack)) {
        ShowToastMessage(callBack === 'missingInfo' ? 'Falta Información' : 'Acceso denegado', 'error');
    }
    window.SicratDashboard?.start();
}
window.SicratDashboard = (() => {
    'use strict';
    const node = id => document.getElementById(id);
    const make = (tag, text, className) => { const el = document.createElement(tag); if (text !== undefined) el.textContent = text; if (className) el.className = className; return el; };
    const dark = () => document.documentElement.dataset.theme === 'dark';
    const chartTheme = () => ({theme:{mode:dark()?'dark':'light'},chart:{background:'transparent',foreColor:dark()?'#b8c5d5':'#64748b'},grid:{borderColor:dark()?'#334155':'#e2e8f0'},tooltip:{theme:dark()?'dark':'light'}});
    const timeZone = document.documentElement.dataset.appTimezone || 'America/Mexico_City';
    const date = window.SicratUI.instantFormatter(timeZone);
    const calendar = new Intl.DateTimeFormat('es-MX', {dateStyle:'medium',timeZone:'UTC'});
    const civilStamp = new Intl.DateTimeFormat('es-MX', {dateStyle:'medium',timeStyle:'short',timeZone:'UTC'});
    const civilDetail = new Intl.DateTimeFormat('es-MX', {dateStyle:'full',timeStyle:'medium',timeZone:'UTC'});
    const civilInput = window.SicratUI.civilInputFormatter(timeZone);
    const reminderValue = instant => instant ? civilInput(new Date(instant)) : '';
    const colors = ['#0f766e','#4f46e5','#b45309','#0369a1','#7c3aed','#be185d','#25695b','#475569'];
    let started = false, base, charts = [], chartLibrary, editing = null, deleting = null, offset = 0, notes = [], summaryLocal = false, notesLocal = false, busy = false, generation = 0;
    const status = (id, text) => { const target = node(id); if (target) { target.textContent = text; target.hidden = !text; } };
    const writeState = () => { document.querySelectorAll('#dashboard [data-note-write]').forEach(el => { el.disabled = !navigator.onLine || notesLocal || busy; }); };
    async function request(path, method = 'GET', body) {
        if (method !== 'GET' && (!navigator.onLine || notesLocal)) throw new Error('Conéctate y actualiza tus notas para guardar cambios.');
        const response = await fetch(base + 'api/' + path, {method, credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content}, ...(body ? {body: JSON.stringify(body)} : {})});
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'No fue posible consultar la información.');
        return {data: result.data, local: response.headers.get('X-Sicrat-Local') === '1', updated: Number(response.headers.get('X-Sicrat-Updated'))};
    }
    const empty = (target, text) => target.append(make('p', text, 'db-empty'));
    async function renderSummary(data, nonce) {
        node('db-greeting').textContent = data.first_name ? 'Bienvenido, ' + data.first_name : 'Bienvenido';
        const period = data.election && data.from && data.to
            ? [data.from,data.to].map(day=>calendar.format(new Date(day+'T00:00:00Z'))).join(' – ') : null;
        node('db-context').textContent = [data.organization,data.election || 'Tu espacio de trabajo',period].filter(Boolean).join(' · ');
        status('db-message', data.message);
        const quick = node('db-quick');
        quick.replaceChildren();
        node('db-quick-panel').hidden = !data.quick_actions?.length;
        for (const item of data.quick_actions || []) {
            const action = make('a',undefined,'db-quick-action');
            action.href = base + item.url;
            action.append(window.SicratUI.icon(item.icon),make('span',item.label));
            quick.append(action);
        }
        const kpis = node('db-kpis');
        kpis.replaceChildren();
        kpis.style.setProperty('--db-count', Math.min(data.kpis.length || 1, 4));
        kpis.style.setProperty('--db-tablet-count', Math.min(data.kpis.length || 1, 3));
        kpis.style.setProperty('--db-mobile-count', Math.min(data.kpis.length || 1, 2));
        data.kpis.forEach((item, i) => {
            const card = make(item.url ? 'a' : 'article', undefined, 'db-kpi');
            if (item.url) card.href = base + item.url;
            card.dataset.key = item.key;
            card.style.setProperty('--kpi-color', colors[i]);
            const top = make('div', undefined, 'db-kpi-top'), badge = make('span', undefined, 'db-kpi-icon');
            badge.append(window.SicratUI.icon(item.icon));
            top.append(make('h3', item.label, 'db-kpi-label'), badge);
            card.append(top, make('div', new Intl.NumberFormat('es-MX').format(item.value), 'db-kpi-value'), make('p', item.detail, 'db-kpi-detail')); kpis.append(card);
        });
        node('db-pending-panel').hidden = !data.pending_available;
        node('db-activity-panel').hidden = !data.activity_available;
        node('db-pending-count').textContent = data.pending.length === 12 ? '12 mostrados' : String(data.pending.length);
        const pending = node('db-pending'); pending.replaceChildren();
        if (!data.pending.length) empty(pending, 'No hay pendientes que requieran tu atención en este momento.');
        data.pending.forEach(item => {
            const row = make('article', undefined, 'db-list-item'); const link = make('a', item.title, 'db-item-title'); link.href = base + item.url;
            row.append(make('p', [item.module,item.status || (item.urgent ? 'Prioritario' : '')].filter(Boolean).join(' · '),
                'db-item-meta' + (item.urgent ? ' db-item-urgent' : '')), link);
            if (item.deadline) {
                const deadline = item.deadline_local ? civilStamp.format(new Date(item.deadline_local.replace(' ','T')+'Z')) : date(item.deadline);
                row.append(make('p', 'Fecha límite: ' + deadline, 'db-item-meta'));
            }
            pending.append(row);
        });
        const upcoming = node('db-upcoming');
        node('db-upcoming-panel').hidden = !data.upcoming;
        if (data.upcoming) node('db-upcoming-all').href = base + 'operations/?module=eventos&state=upcoming';
        else node('db-upcoming-all').removeAttribute('href');
        upcoming.replaceChildren();
        if (data.upcoming) {
            if (!data.upcoming.rows.length) empty(upcoming, 'No hay eventos próximos en tu ámbito.');
            data.upcoming.rows.forEach(item => {
                const row = make('article',undefined,'db-list-item');
                const link = make('a',item.title,'db-item-title');
                link.href = base + 'operations/?module=eventos&record=' + encodeURIComponent(item.uuid);
                const day = calendar.format(new Date(item.date.slice(0,10)+'T00:00:00Z'));
                const when = make('time',day + ' · ' + item.date.slice(11,16),'db-item-meta');
                when.dateTime = item.date.replace(' ','T');
                row.append(when,link,make('p',item.type + ' · ' + (item.state === 'en_curso' ? 'En curso' : 'Programado'),'db-item-meta'));
                upcoming.append(row);
            });
        }
        const activity = node('db-activity'); activity.replaceChildren();
        if (!data.activity.length) empty(activity, 'Aún no hay movimientos recientes en tu ámbito.');
        data.activity.forEach((item,index) => {
            const row = make('article', undefined, 'db-list-item db-timeline-item'), content = make('div');
            content.append(make('p', item.actor + ' · ' + item.action, 'db-item-title'));
            if(item.subject)content.append(make('p',item.subject,'db-activity-subject'));
            const civil = new Date(item.date.replace(' ','T')+'Z');
            content.append(make('p', item.module + ' · ' + civilStamp.format(civil), 'db-item-meta'));row.append(make('span',undefined,'db-dot'),content);
            const detail = make('div',undefined,'db-activity-detail');
            detail.id = 'db-movement-'+index; detail.hidden = true;
            const when = civilDetail.format(civil) + (item.date_utc === null ? ' · registro histórico' : '');
            const fields = make('dl');
            for (const [label,value] of [['Usuario',item.actor],['Acción',item.action],['Módulo',item.module],['Elemento',item.subject],['Fecha y hora',when]]) {
                if (value) fields.append(make('dt',label),make('dd',value));
            }
            detail.append(fields);
            if(item.url){const link=make('a','Abrir registro','text-primary');link.href=base+item.url;detail.append(link);}
            const eye = make('button',undefined,'db-activity-link');
            eye.type='button'; eye.title='Ver detalle del movimiento'; eye.setAttribute('aria-label',eye.title);
            eye.setAttribute('aria-controls',detail.id); eye.setAttribute('aria-expanded','false'); eye.append(window.SicratUI.icon('eye'));
            eye.onclick=()=>{detail.hidden=!detail.hidden;eye.setAttribute('aria-expanded',String(!detail.hidden));};
            row.append(eye,detail);
            activity.append(row);
        });
        charts.forEach(chart => chart.destroy()); charts = []; const container = node('db-charts'); container.replaceChildren();
        container.hidden = !data.charts.length;
        const slots = data.charts.map(item => {
            const panel = make('section', undefined, 'db-panel'); panel.dataset.chart = item.key;
            const plot = make('div', undefined, 'db-chart');
            plot.setAttribute('role','group');
            plot.setAttribute('aria-label',item.title);
            const details = make('details', undefined, 'db-chart-data');
            details.append(make('summary', 'Consultar cifras de la gráfica'));
            const series = item.series || [{label:'Registros',rows:item.rows}];
            series.forEach(metric=>{
                const values = make('ul');
                if (item.series) details.append(make('h4',metric.label));
                metric.rows.forEach(row=>{const li=make('li');li.append(make('span',row.label),make('strong',row.value));values.append(li);});
                details.append(values);
            });
            panel.append(make('h3', item.title), make('p', item.type === 'bar' ? 'Estado actual' : 'Últimos ' + data.days + ' días', 'db-muted'), plot, details);
            container.append(panel);
            return {item,plot,series};
        });
        if (!slots.length) return;
        try {
            chartLibrary ||= import(node('dashboard').dataset.charts);
            const {u: ApexCharts} = await chartLibrary;
            if (nonce !== generation) return;
            for (const {item,plot,series} of slots) {
                if (nonce !== generation) return;
                const theme = chartTheme();
                const options = {
                    ...theme,
                    chart:{...theme.chart,type:item.type,height:item.series ? 285 : 235,width:'100%',
                        toolbar:{show:false},animations:{enabled:false},fontFamily:'inherit',parentHeightOffset:0},
                    series:series.map(metric=>({name:metric.label,data:metric.rows.map(row=>row.value)})),
                    colors:['#0d9488','#6366f1','#c56b16','#0284c7','#b83978'],
                    xaxis:{categories:item.rows.map(row=>row.label),tickAmount:5,labels:{hideOverlappingLabels:true,
                        formatter:value=>/^\d{4}-/.test(value) ? value.slice(5).split('-').reverse().join('/') : value}},
                    yaxis:{min:0,forceNiceScale:true,labels:{formatter:value=>Number.isInteger(value) ? String(value) : ''}},
                    legend:{show:series.length>1,position:'bottom'},
                    plotOptions:{bar:{borderRadius:4,columnWidth:'45%'}},
                    stroke:{width:item.type==='bar' ? 0 : 2,curve:'straight'},
                    grid:{...theme.grid,strokeDashArray:4},dataLabels:{enabled:false},
                    fill:{opacity:item.type==='area' ? .15 : 1}
                };
                const chart = new ApexCharts(plot,options);
                charts.push(chart);
                await chart.render();
                if (nonce !== generation) return;
                series.slice(3).forEach(metric=>chart.hideSeries(metric.label));
            }
        } catch {
            if (nonce !== generation) return;
            container.querySelectorAll('.db-chart').forEach(el=>{el.hidden=true;});
            container.querySelectorAll('details').forEach(el=>{el.open=true;});
        }
    }
    async function summary() {
        const nonce = ++generation;
        try {
            const response = await request('dashboard?days=' + node('db-period').value);
            if (nonce !== generation) return;
            summaryLocal = response.local;
            status('db-status', summaryLocal ? 'Información guardada · ' + date(new Date(response.updated).toISOString()) + '. Conéctate para actualizarla.' : '');
            await renderSummary(response.data, nonce);
            if (nonce === generation) node('dashboard').dataset.loaded = 'true';
        } catch (error) {
            if (nonce === generation) status('db-status', error.message);
        }
    }
    function noteButton(label, action) { const button = make('button', label); button.type = 'button'; button.dataset.noteWrite = ''; button.addEventListener('click', action); return button; }
    function edit(note = null) {
        editing = note;
        node('db-note-title').textContent = note ? 'Editar nota personal' : 'Nueva nota personal';
        node('db-note-text').value = note?.texto || ''; node('db-note-pin').checked = !!note?.fijada;
        node('db-note-reminder').value = reminderValue(note?.recordatorio);
        status('db-note-error',''); node('db-note-dialog').showModal(); node('db-note-text').focus();
    }
    async function loadNotes() {
        try {
            const response = await request('dashboard/notes?offset=' + offset); if (!node('dashboard')?.isConnected) return; notesLocal = response.local; notes = response.data.rows;
            status('db-notes-status', notesLocal ? 'Notas guardadas. Se necesita conexión para modificarlas.' : '');
            const target = node('db-notes'); target.replaceChildren();
            if (!notes.length) empty(target, 'Anota una idea o un recordatorio. Sólo tú podrás consultarlo.');
            notes.forEach(note => {
                const row = make('article', undefined, 'db-list-item' + (note.realizada ? ' db-note-done' : ''));
                row.classList.toggle('db-note-pinned',note.fijada);
                const heading=make('div',undefined,'db-note-heading');heading.append(window.SicratUI.icon(note.realizada?'circle-check':note.fijada?'pin':note.recordatorio?'bell':'sticky-note'),make('span',note.realizada?'Realizada':note.fijada?'Fijada':note.recordatorio?'Recordatorio':'Nota personal'));row.append(heading);
                row.append(make('p', note.texto, 'db-note-text'));
                if (note.recordatorio) row.append(make('p', 'Recordatorio: ' + date(note.recordatorio), 'db-item-meta' + (!note.realizada && Date.parse(note.recordatorio) <= Date.now() ? ' db-item-urgent' : '')));
                if (note.realizada) row.append(make('p', 'Realizada', 'db-item-meta'));
                const actions = make('div', undefined, 'db-note-actions');
                actions.append(noteButton('Editar', () => edit(note)), noteButton(note.realizada ? 'Reabrir' : 'Realizada', () => mutate(() => request('dashboard/notes/' + note.uuid, 'PUT', dto(note, {realizada: !note.realizada})))), noteButton(note.fijada ? 'Desfijar' : 'Fijar', () => mutate(() => request('dashboard/notes/' + note.uuid, 'PUT', dto(note, {fijada: !note.fijada})))), noteButton('Eliminar', () => { deleting = note; status('db-delete-error',''); node('db-delete-dialog').showModal(); })); row.append(actions); target.append(row);
            });
            node('db-notes-prev').hidden = offset === 0; node('db-notes-next').hidden = !response.data.more;
        } catch (error) { status('db-notes-status', error.message); }
        writeState();
    }
    const dto = (note, changes = {}) => { const value = {...note, ...changes}; return {texto: value.texto, recordatorio: value.recordatorio, fijada: Number(value.fijada), realizada: Number(value.realizada)}; };
    async function mutate(action, errorTarget = 'db-notes-status', dialog = null) {
        if (busy) return;
        busy = true; writeState();
        try { await action(); if (dialog) node(dialog).close(); await loadNotes(); }
        catch (error) { status(errorTarget, error.message); }
        finally { busy = false; writeState(); }
    }
    function start() {
        if (started || !node('dashboard')) return; started = true; base = node('dashboard').dataset.base.replace(/\/$/, '') + '/';
        window.addEventListener('sicrat:theme',()=>{charts.forEach(chart=>chart.updateOptions(chartTheme(),false,false));});
        node('db-period').addEventListener('change', summary);
        node('db-refresh').addEventListener('click', () => { summary(); loadNotes(); });
        node('db-note-new').addEventListener('click', () => edit());
        node('db-note-cancel').addEventListener('click', () => node('db-note-dialog').close());
        node('db-delete-cancel').addEventListener('click', () => node('db-delete-dialog').close());
        node('db-delete-confirm').addEventListener('click', () => mutate(() => request('dashboard/notes/' + deleting.uuid, 'DELETE'), 'db-delete-error', 'db-delete-dialog'));
        node('db-note-form').addEventListener('submit', event => {
            event.preventDefault(); const reminder = node('db-note-reminder').value;
            const schedule = editing && reminder === reminderValue(editing.recordatorio)
                ? {recordatorio: editing.recordatorio} : {recordatorio_local: reminder};
            const data = {texto: node('db-note-text').value, ...schedule, fijada: Number(node('db-note-pin').checked), realizada: Number(editing?.realizada || false)};
            mutate(() => request('dashboard/notes' + (editing ? '/' + editing.uuid : ''), editing ? 'PUT' : 'POST', data), 'db-note-error', 'db-note-dialog');
        });
        node('db-notes-prev').addEventListener('click', () => { offset = Math.max(0,offset - 50); loadNotes(); });
        node('db-notes-next').addEventListener('click', () => { offset += 50; loadNotes(); });
        window.addEventListener('sicrat:pwa-locked', () => { generation++; editing = deleting = null; notes = []; });
        window.addEventListener('offline',writeState);
        window.addEventListener('online',async ()=>{
            await window.SicratPwa?.refresh(true);
            summary();
            loadNotes();
        });
        writeState();
        const initialRead = ()=>{summary();loadNotes();};
        if (navigator.serviceWorker?.controller && window.SicratPwa) {
            // El Dashboard deja que la pestaña autorice su caché antes de las primeras lecturas.
            Promise.resolve(window.SicratPwa.prepare()).then(initialRead,initialRead);
        } else initialRead();
    }
    return {start};
})();
