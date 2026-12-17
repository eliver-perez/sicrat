'use strict';

window.SicratEventSelection = function (app, target, options) {
    const ui = window.SicratUI;
    const explicit = new Set(options.initial?.ids || []);
    const except = new Map((options.initial?.except || []).map(id=>[id,null]));
    let queries = options.initial?.queries || [];
    let filters = {}, rows = [], offset = 0, pickedOffset = 0, expected = 0;
    let requested = 0, selectedRequest = 0;
    const limit = 25;
    const state = () => ({ids:[...explicit],except:[...except.keys()],queries});
    const button = (label, icon, action) => ui.labeledAction(app.button(label,action),label,icon);
    const panels = app.text('div','','structure-branch-panels events-selector');
    const available = app.text('section','','structure-branch-panel structure-branch-available');
    const selected = app.text('section','','structure-branch-panel structure-branch-selected');
    const search = app.text('form','','ux-inline-form structure-branch-controls');
    const controls = app.text('div','','events-page-buttons');
    const results = app.text('div'), chosen = app.text('div');
    const availableTitle = app.text('h6',options.availableTitle);
    const count = app.text('h6','Seleccionados (0)');
    count.setAttribute('aria-live','polite');
    let validCount = false;
    const matches = row => !except.has(row.uuid) && (explicit.has(row.uuid) || queries.some(query=>options.matches(row,query)));
    const clear = button('Quitar todos','x',async()=>{
        explicit.clear(); except.clear(); queries = [];
        await changed();
    });
    const all = button('Todos los resultados','list-checks',async()=>{
        if (!queries.some(query=>JSON.stringify(query)===JSON.stringify(filters))) {
            if (queries.length >= 20) throw new Error('Usa hasta 20 búsquedas simultáneas o limpia la selección.');
            queries = [...queries,{...filters}];
        }
        except.forEach((row,id)=>{if (!filters.search && Object.values(filters).every(value=>!value) || row && options.matches(row,filters)) except.delete(id);});
        rows.forEach(row=>except.delete(row.uuid));
        await changed();
    });
    const page = button('Seleccionar página','square-check',async()=>{
        if (explicit.size + rows.filter(row=>!matches(row)).length > 500) throw new Error('Usa Todos los resultados para seleccionar más de 500.');
        rows.forEach(row=>{
            if (!matches(row)) explicit.add(row.uuid);
            except.delete(row.uuid);
        });
        await changed();
    });
    const searchButton = button('Buscar','search',()=>load(true));
    searchButton.type = 'submit';
    search.append(searchButton);
    options.fields(search);
    search.addEventListener('submit',app.guard(()=>load(true)));
    const pager = (previous,next) => {
        const nav = app.text('div','','ux-pagination');
        const back = button('Anterior','chevron-left',previous);
        const forward = button('Siguiente','chevron-right',next);
        const current = app.text('span');
        nav.append(back,current,forward);
        return {nav,show: (offset,more)=>{
            nav.hidden = !offset && !more;
            back.disabled = !offset;
            forward.disabled = !more;
            current.textContent = 'Página '+(offset/limit+1);
        }};
    };
    const left = pager(()=>{offset-=limit; return load();},()=>{offset+=limit; return load();});
    const right = pager(()=>{pickedOffset-=limit; return loadChosen();},()=>{pickedOffset+=limit; return loadChosen();});
    controls.append(page,all);
    available.append(availableTitle,search,controls,results,left.nav);
    const heading = app.text('div','','structure-branch-header');
    heading.append(count,clear); selected.append(heading,chosen,right.nav);
    panels.append(available,selected); target.append(panels);

    function render() {
        ui.selectionPanel(results,()=>ui.selectionTable(results,{rows,selected:new Set(rows.filter(matches).map(row=>row.uuid)),multiple:true,label:options.availableTitle,
            choose:async row=>{
                if (matches(row)) {
                    if (!explicit.has(row.uuid) && except.size >= 500) throw new Error('Puedes retirar hasta 500 registros de una búsqueda.');
                    explicit.delete(row.uuid);
                    if (queries.some(query=>options.matches(row,query))) except.set(row.uuid,row);
                } else {
                    if (!except.has(row.uuid) && explicit.size >= 500) throw new Error('Usa Todos los resultados para ampliar la selección.');
                    explicit.add(row.uuid); except.delete(row.uuid);
                }
                await changed();
            }}));
    }

    async function load(reset = false) {
        if (reset) { offset = 0; filters = app.values(search); }
        const request = ++requested;
        results.setAttribute('aria-busy','true');
        try {
            const data = await options.available(filters,offset);
            if (request !== requested || !target.isConnected) return;
            rows = data.rows;
            availableTitle.textContent = options.availableTitle+(data.total !== undefined ? ' ('+data.total+')' : '');
            page.disabled = all.disabled = !rows.length;
            left.show(offset,data.pagination.has_more);
            render();
        } finally { if (request === requested) results.removeAttribute('aria-busy'); }
    }

    async function loadChosen() {
        const request = ++selectedRequest;
        validCount = false;
        options.changed?.(null);
        const data = await options.selected({...state(),offset:pickedOffset});
        if (request !== selectedRequest || !target.isConnected) return;
        if (!data.rows.length && pickedOffset) { pickedOffset = 0; return loadChosen(); }
        expected = data.total;
        validCount = true;
        count.textContent = 'Seleccionados ('+expected.toLocaleString('es-MX')+')';
        clear.disabled = !expected && !queries.length && !explicit.size;
        ui.selectionPanel(chosen,()=>ui.selectionTable(chosen,{rows:data.rows,selected:new Set(data.rows.map(row=>row.uuid)),multiple:true,label:'Seleccionados',
            choose: async row=>{
                if (except.size >= 500) throw new Error('Puedes quitar hasta 500 registros de una búsqueda.');
                explicit.delete(row.uuid); except.set(row.uuid,row); await changed(false);
            }}));
        right.show(pickedOffset,data.pagination.has_more);
        options.changed?.(expected);
    }

    async function changed(reset = true) {
        if (reset) pickedOffset = 0;
        render();
        await loadChosen();
    }
    return {state,count:()=>validCount ? expected : 0, load:()=>Promise.all([load(true),loadChosen()])};
};
