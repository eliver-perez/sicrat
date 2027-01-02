'use strict';

(() => {
    const node=id=>document.getElementById('batch-'+id);
    const form=node('form'), state=node('state'), method=node('method'), confirm=node('confirm');
    const fields={section:'Sección (obligatoria)',state:'Estado',city:'Municipio',local:'Distrito local',
        federal:'Distrito federal',type:'Tipo de distrito',district:'Número de distrito'};
    const controls=new Map();
    let release,preview,selection,review,revision=0,searchTimer,table,operation,storageKey,lastResult,proposalData,canCreate=false;
    let latestDraw=0;
    let operative={municipality:null,local:null,federal:null};
    async function request(payload,file=false) {
        const data=new FormData();
        data.append('payload',JSON.stringify(payload));
        if (file) data.append('file',node('upload').files[0]);
        const response=await fetch(homeURL+'/api/sections/batch',{method:'POST',body:data,
            headers:{'X-CSRF-Token':document.querySelector('meta[name=csrf-token]').content}});
        const json=await response.json();
        if (!response.ok || !json.success) throw new Error(json.message || 'No se pudo consultar el catálogo.');
        return json.data;
    }
    function invalidate() {
        revision++;
        preview=null;
        confirm.hidden=true;
        node('status').textContent='';
        selection=null;
        node('result').hidden=true;
        if (table) table.clear().draw();
        node('review').hidden=true;
        node('excluded').hidden=true;
    }
    async function work(callback) {
        const current=revision;
        node('status').textContent='Consultando…';
        try {
            const data=await callback();
            if (revision!==current) return;
            node('status').textContent='';
            return data;
        } catch (error) {
            if (revision===current) node('status').textContent=error.message;
        }
    }
    function criterion(key,label,items=[]) {
        const group=document.createElement('div'), input=document.createElement('input');
        const caption=document.createElement('label'), selected=document.createElement('div');
        group.className='min-w-0';
        input.type='search';
        input.className='form-input';
        input.placeholder=items.length ? 'Buscar…' : 'Sin capa oficial';
        input.disabled=!items.length;
        caption.textContent=label;
        caption.append(input);
        selected.className='ux-actions my-2';
        group.append(caption,selected);
        node('criteria').append(group);
        const chosen=new Map();
        controls.set(key,chosen);
        const rows=items.map(item=>({...item,label:item.code+' · '+item.name}));
        const add=row=>{
            invalidate();chosen.set(row.code,row);input.value='';
            const remove=document.createElement('button');remove.type='button';remove.className='btn btn-sm';
            remove.textContent=row.label+' ×';remove.setAttribute('aria-label','Quitar '+row.label);
            remove.onclick=()=>{invalidate();chosen.delete(row.code);remove.remove();};selected.append(remove);
        };
        chosen.restore=code=>{const row=rows.find(item=>item.code===code);if (row) add(row);};
        SicratSearch.connect(input,label,async query=>({
            rows:rows.filter(row=>!chosen.has(row.code) && SicratSearch.fold(row.label).includes(SicratSearch.fold(query.trim())))
        }),add);
    }
    async function options() {
        invalidate();
        controls.clear();
        node('criteria').replaceChildren();
        node('criteria').hidden=false;
        node('version').textContent='';
        node('preview').disabled=true;
        node('all').checked=false;
        if (!state.value) return;
        const result=await work(()=>request({action:'options',state:state.value}));
        if (!result) {
            node('version').textContent=node('status').textContent;
            return;
        }
        release=result.release;
        node('version').textContent=['INE',result.period || result.version,result.cutoff ? 'Corte '+result.cutoff : 'Corte no informado'].filter(Boolean).join(' · ');
        const missing=[];
        for (const [key,label] of Object.entries({city:'Municipios',local:'Distritos locales',federal:'Distritos federales'})) {
            criterion(key,label,result.options[key]);
            if (!result.options[key]?.length) missing.push(label.toLowerCase());
        }
        if (missing.length) node('version').textContent+=' · Sin información oficial de '+missing.join(', ')+'.';
        node('preview').disabled=false;
    }
    document.getElementById('sections-batch').onclick=async()=>{
        invalidate();
        form.reset();
        method.onchange();
        node('columns').replaceChildren();
        node('panel').hidden=false;
        node('criteria').replaceChildren();
        node('version').textContent='';
        state.replaceChildren(new Option('Selecciona un estado',''));
        node('preview').disabled=true;
        const data=await work(()=>request({action:'context'}));
        if (!data) return;
        node('context').textContent=data.organization+' · '+data.election;
        canCreate=data.can_create;
        method.querySelector('[value=file]').disabled=!canCreate;
        storageKey='sicrat.section-batch.'+data.context_key;
        let saved;
        try {saved=JSON.parse(sessionStorage.getItem(storageKey));} catch {}
        operation=saved?.operation || crypto.randomUUID();
        for (const item of data.states) state.add(new Option(item.name,item.code));
        if (!data.states.length) node('status').textContent='La elección no tiene entidades autorizadas en Cartografía territorial.';
        if (saved?.selection?.method==='catalog' && data.states.some(row=>row.code===saved.selection.state)) {
            state.value=saved.selection.state;await options();
            if (release===saved.selection.release) {
                node('all').checked=saved.selection.all;node('criteria').hidden=saved.selection.all;
                for (const [key,codes] of Object.entries(saved.selection.criteria || {})) for (const code of codes) {
                    controls.get(key)?.restore(code);
                }
                selection={...saved.selection,operation};
                node('search').value=saved.search || '';node('category').value=saved.status || 'all';node('limit').value=saved.limit || 10;
                ensureTable();table.page.len(Number(node('limit').value));table.search(node('search').value);
                table.order(saved.order || [[0,'asc']]);table.page(saved.page || 0).draw(false);
            }
        } else if (data.states.length===1) {state.selectedIndex=1;await options();}
    };
    node('close').onclick=()=>{invalidate();node('panel').hidden=true;};
    form.oninput=invalidate;
    state.onchange=options;
    node('all').onchange=()=>node('criteria').hidden=node('all').checked;
    method.onchange=()=>{
        invalidate();
        for (const key of ['file','catalog']) node(key).hidden=node(key).disabled=method.value!==key;
    };
    const fileOptions=()=>({sheet:Number(node('sheet').value)-1,header:Number(node('header').value),delimiter:node('delimiter').value});
    node('file').oninput=event=>{if (!node('columns').contains(event.target)) node('columns').replaceChildren();};
    node('read').onclick=async()=>{
        invalidate();
        if (!form.reportValidity()) return;
        const result=await work(()=>request({action:'headers',...fileOptions()},true));
        if (!result) return;
        node('columns').replaceChildren();
        for (const [key,label] of Object.entries(fields)) {
            const wrap=document.createElement('label'),select=document.createElement('select');
            wrap.textContent=label;
            select.dataset.key=key;
            select.className='form-input';
            select.required=key==='section';
            select.add(new Option('Omitir',''));
            result.columns.forEach((name,index)=>select.add(new Option((index+1)+' · '+name,index)));
            select.value=String(result.mapping[key] ?? '');
            wrap.append(select);
            node('columns').append(wrap);
        }
    };
    const labels={new:'Nueva',registered:'Ya registrada',duplicate:'Duplicada',review:'En revisión',discarded:'Descartada',provisional:'Provisional · Pendiente de completar'};
    function filters() {
        const info=table?.page.info();const order=table?.order()[0] || [0,'asc'];
        return {table:true,limit:info?.length || 10,offset:info?.start || 0,status:node('category').value,
            search:node('search').value,sort:['code','city','local','federal','status'][order[0]] || 'code',direction:order[1]};
    }
    function persist() {
        if (!storageKey || !selection) return;
        const info=table.page.info();
        sessionStorage.setItem(storageKey,JSON.stringify({operation,selection,search:node('search').value,
            status:node('category').value,limit:info.length,page:info.page,order:table.order()}));
    }
    function ensureTable() {
        if (table) return;
        table=new DataTable(node('table'),{
            serverSide:true,processing:true,deferRender:true,pageLength:10,lengthMenu:[10,25,50],
            layout:{topStart:null,topEnd:null,bottomStart:'info',bottomEnd:'paging'},
            language:{emptyTable:'Sin registros',zeroRecords:'Sin registros para esta búsqueda y categoría.',processing:'Consultando…',
                info:'Registros _START_–_END_ de _TOTAL_',infoEmpty:'0 registros',infoFiltered:'',
                paginate:{first:'Primera',previous:'Anterior',next:'Siguiente',last:'Última'},aria:{orderable:'Ordenar por esta columna',orderableReverse:'Invertir orden'}},
            columns:[{data:'code',render:DataTable.render.text()},{data:'city',render:(value,type,row)=>DataTable.render.text().display(value ? row.city_code+' · '+value : 'Sin relación municipal')},
                {data:'local',defaultContent:'—',render:DataTable.render.text()},{data:'federal',defaultContent:'—',render:DataTable.render.text()},
                {data:'status',render:value=>labels[value]},{data:null,orderable:false,defaultContent:''}],
            columnDefs:[{targets:[0,1,2,3,4],createdCell:(cell)=>{cell.textContent=cell.textContent;}}],
            createdRow:(tr,row)=>{
                tr.dataset.code=row.code;tr.dataset.status=row.status;
                // API values are text, including municipality names and diagnostics.
                const values=[row.code,row.city ? row.city_code+' · '+row.city : 'Sin relación municipal',row.local || '—',row.federal || '—',labels[row.status]];
                values.forEach((value,index)=>tr.cells[index].textContent=value);
                if (row.message) tr.cells[4].title=row.message;
                if (row.reviewable && row.status!=='duplicate' && row.status!=='registered' && !row.saved) {
                    const button=document.createElement('button');button.type='button';button.className='btn btn-sm';
                    button.title='Revisar sección';button.setAttribute('aria-label','Revisar sección');button.dataset.section=row.section;
                    button.append(SicratUI.icon('eye'));
                    button.onclick=()=>openReview(row.section);tr.cells[5].append(button);
                }
            },
            ajax:async (data,callback)=>{
                if (!selection) {callback({draw:data.draw,recordsTotal:0,recordsFiltered:0,data:[]});return;}
                const current=revision;latestDraw=data.draw;
                confirm.disabled=true;
                const order=data.order[0] || {column:0,dir:'asc'};
                try {
                    const result=await request({...selection,action:'preview',...filters(),limit:data.length,offset:data.start,
                        sort:['code','city','local','federal','status'][order.column] || 'code',direction:order.dir},selection.method==='file');
                    if (current!==revision) return;
                    if (data.draw!==latestDraw) {callback({draw:data.draw,recordsTotal:result.recordsTotal,recordsFiltered:result.pagination.total,data:result.rows});return;}
                    lastResult=result;render(result);
                    callback({draw:data.draw,recordsTotal:result.recordsTotal,recordsFiltered:result.pagination.total,data:result.rows});
                    // A resolution can remove the last page of a category.
                    if (result.pagination.offset!==data.start) {table.page(Math.floor(result.pagination.offset/data.length)).draw(false);return;}
                    node('page-info').textContent=result.pagination.total ? 'Registros '+(result.pagination.offset+1)+'–'+Math.min(result.pagination.offset+data.length,result.pagination.total)+' de '+result.pagination.total : '0 registros';
                    persist();
                } catch(error) {
                    node('status').textContent=error.message;
                    callback({draw:data.draw,recordsTotal:0,recordsFiltered:0,data:[]});
                } finally {confirm.disabled=false;}
            }
        });
    }
    function makeSelection() {
        const mapping={};
        for (const select of node('columns').querySelectorAll('select')) {
            if (select.value!=='') mapping[select.dataset.key]=Number(select.value);
        }
        if (method.value==='file' && mapping.section===undefined) throw new Error('Relaciona primero las columnas del archivo.');
        const criteria=node('all').checked ? {} : Object.fromEntries([...controls].map(([key,chosen])=>[key,[...chosen.keys()]]));
        return {operation,method:method.value,state:state.value,release,criteria,all:node('all').checked,mapping,...fileOptions()};
    }
    function paragraph(text,parent=node('review-data')) {
        const p=document.createElement('p');
        p.className='my-3';
        p.style.overflowWrap='anywhere';
        p.textContent=text;
        parent.append(p);
        return p;
    }
    function render(result) {
        const counts=result.summary;
        node('result').hidden=false;
        node('summary').textContent='Catálogo oficial: '+counts.catalog+' · Registrables: '+counts.found+
            ' · Nuevas: '+counts.new+' · Ya registradas: '+counts.registered+' · Duplicadas: '+counts.duplicates+
            ' · En revisión: '+counts.conflicts+' · Provisionales por confirmar: '+counts.provisional+
            ' · Pendientes de completar: '+counts.pending_completion+' · Descartadas: '+counts.discarded;
        preview=result.preview;
        confirm.hidden=!canCreate || !(counts.new+counts.provisional);
        confirm.textContent='Confirmar alta de '+(counts.new+counts.provisional)+' secciones';
        node('excluded').hidden=!counts.conflicts && !counts.discarded;
        node('excluded').textContent=counts.conflicts+' pendientes y '+counts.discarded+' descartadas quedarán excluidas.';
    }
    async function reload() {
        ensureTable();
        await new Promise(resolve=>table.ajax.reload(resolve,false));
    }
    async function submit(action) {
        try {if (!selection) selection=makeSelection();}
        catch(error) {node('status').textContent=error.message;return;}
        ensureTable();
        if (action==='preview') {
            await reload();
            if (lastResult) node('status').textContent='Vista previa. Encontradas '+lastResult.summary.found+' secciones registrables.';
            return;
        }
        form.inert=confirm.disabled=true;
        try {
            const result=await request({...selection,...filters(),action,preview},selection.method==='file');
            await reload();
            const done=result.outcome;
            node('status').textContent='Alta completada. Registradas '+done.added+' · Provisionales '+done.provisional+
                ' · Previamente existentes '+done.existing+' · Descartadas '+done.discarded+' · Pendientes de revisión '+done.review+
                ' · Pendientes de completar '+done.pending_completion;
            GetSections();
        } catch(error) {node('status').textContent=error.message;}
        finally {form.inert=confirm.disabled=false;}
    }
    async function openReview(section) {
        node('review').hidden=true;
        const result=await work(()=>request({...selection,action:'review',section},selection.method==='file'));
        if (!result) return;
        review=result;proposalData=null;
        node('review-title').textContent='Revisar sección '+result.section.code+' · '+result.state;
        node('review-data').replaceChildren();
        paragraph('Edición autorizada: INE '+result.edition.version+' · Corte '+(result.edition.cutoff || 'no informado'));
        paragraph('Original INE: municipio '+(result.official.municipality_code || '—')+' '+(result.official.municipality_name || 'sin dato')+
            ' · Distrito local '+(result.official.local || 'sin dato')+' · Distrito federal '+(result.official.federal || 'sin dato'));
        paragraph('Equivalencia operativa: '+(result.operative.name || 'Sin asignar'));
        paragraph(result.section.message || labels[result.section.status]);paragraph(result.explanation);paragraph(result.scope);
        for (const relations of Object.values(result.official.relations)) for (const relation of relations) {
            const source=paragraph('Relación oficial '+relation.code+'. ');
            try {
                const url=new URL(relation.evidence);
                if (!['https:','http:'].includes(url.protocol)) throw new Error();
                const link=document.createElement('a');link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';
                link.className='underline';link.textContent='Ver evidencia oficial';source.append(link);
            } catch {source.append('Evidencia: '+relation.evidence);}
        }
        node('resolution').reset();node('resolution').hidden=!result.can_resolve;
        operative={municipality:result.operative.municipality,local:result.operative.local,federal:result.operative.federal};
        const ids={municipality:'candidate',local:'local',federal:'federal'};
        for (const [key,id] of Object.entries(ids)) {
            let input=node(id);
            if (input.parentElement.classList.contains('sicrat-search-anchor')) {const fresh=input.cloneNode();input.parentElement.replaceWith(fresh);input=fresh;}
            const items=[{id:null,label:'Sin asignar'},...result.options[key]];
            input.value=items.find(row=>row.id===operative[key])?.label || 'Sin asignar';
            // Existing shared search component supports keyboard, debounce and accessible listbox.
            SicratSearch.connect(input,input.closest('label').firstChild.textContent,async query=>({rows:items.filter(row=>SicratSearch.fold(row.label).includes(SicratSearch.fold(query)))}),row=>{
                operative[key]=row.id;input.value=row.label;invalidateProposal();
            },{clear:()=>{operative[key]=undefined;invalidateProposal();}});
        }
        node('suggestions').replaceChildren();
        for (const city of result.candidates) {
            const button=document.createElement('button');button.type='button';button.className='btn btn-sm';
            button.textContent='Sugerencia: '+city.label;button.title=city.evidence;
            button.onclick=()=>{operative.municipality=city.id;node('candidate').value=city.label;invalidateProposal();};
            node('suggestions').append(button);
        }
        node('decisions').hidden=!canCreate || Boolean(result.section.saved);
        node('provisional').hidden=!result.can_provisional;
        node('discard').hidden=result.section.status==='discarded';
        node('revert').hidden=!['discarded','provisional'].includes(result.section.status);
        node('decision-reason').value='';
        node('review').hidden=false;invalidateProposal();node('review').focus();
    }
    function invalidateProposal() {
        proposalData=null;node('proposal-data').replaceChildren();node('acknowledged').checked=false;node('apply').disabled=true;
        if (review) node('group-info').textContent=review.criterion+' La vista previa calculará las compatibles sin conflictos adicionales.';
    }
    function resolutionPayload(action) {
        if (Object.values(operative).some(value=>value===undefined)) throw new Error('Selecciona una opción de cada catálogo; puedes elegir Sin asignar.');
        return {...selection,action,section:review.section.section,review_token:review.token,...operative,
            group:node('group').checked,justification:node('justification').value,acknowledged:node('acknowledged').checked,
            expected_count:proposalData?.count};
    }
    node('group').onchange=invalidateProposal;
    node('proposal').onclick=async()=>{
        try {
            proposalData=await request(resolutionPayload('resolution-preview'),selection.method==='file');
            node('proposal-data').textContent=proposalData.criterion+' Se aplicará a '+proposalData.count+' secciones: '+proposalData.sections.join(', ')+
                '. Destinos: '+[node('candidate').value,node('local').value,node('federal').value].join(' · ');
            node('acknowledged').checked=false;node('apply').disabled=false;
        } catch(error) {node('status').textContent=error.message;}
    };
    node('review-close').onclick=()=>node('review').hidden=true;
    node('resolution').onsubmit=async event=>{
        event.preventDefault();
        if (!proposalData || !node('resolution').reportValidity()) return;
        node('resolution').inert=true;
        try {
            const result=await request(resolutionPayload('resolve'),selection.method==='file');
            node('review').hidden=true;await reload();
            node('status').textContent=result.resolved+' equivalencias registradas y auditadas. Vista previa actualizada.';
        } catch(error) {node('status').textContent=error.message;}
        finally {node('resolution').inert=false;}
    };
    async function decision(value) {
        const message={discard:'¿Descartar esta sección únicamente de esta alta?',provisional:'¿Preparar esta sección como provisional pendiente de completar?',revert:'¿Revertir esta decisión de alta?'}[value];
        if (!window.confirm(message)) return;
        node('decisions').inert=true;
        try {
            const result=await request({...selection,action:'decision',decision:value,section:review.section.section,preview,
                acknowledged:true,justification:node('decision-reason').value},selection.method==='file');
            node('review').hidden=true;await reload();node('status').textContent=result.message;
        } catch(error) {node('status').textContent=error.message;}
        finally {node('decisions').inert=false;}
    }
    node('discard').onclick=()=>decision('discard');node('provisional').onclick=()=>decision('provisional');node('revert').onclick=()=>decision('revert');
    for (const key of ['category','limit']) node(key).onchange=()=>{
        ensureTable();table.page.len(Number(node('limit').value));table.page(0).draw();
    };
    node('search').oninput=()=>{
        clearTimeout(searchTimer);
        searchTimer=setTimeout(()=>{ensureTable();table.search(node('search').value).page(0).draw();},300);
    };
    form.onsubmit=event=>{
        event.preventDefault();invalidate();
        try {selection=makeSelection();ensureTable();node('search').value='';node('category').value='all';table.search('').page(0).draw();}
        catch(error) {node('status').textContent=error.message;}
    };
    confirm.onclick=()=>submit('confirm');
})();
