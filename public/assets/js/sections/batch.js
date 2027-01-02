'use strict';

(() => {
    const node=id=>document.getElementById('batch-'+id);
    const form=node('form'), state=node('state'), method=node('method'), confirm=node('confirm');
    const fields={section:'Sección (obligatoria)',state:'Estado',city:'Municipio',local:'Distrito local',
        federal:'Distrito federal',type:'Tipo de distrito',district:'Número de distrito'};
    const controls=new Map();
    let release,preview,selection,review,revision=0,searchTimer;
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
        node('table').querySelector('tbody').replaceChildren();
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
        SicratSearch.connect(input,label,async query=>({
            rows:rows.filter(row=>!chosen.has(row.code) && SicratSearch.fold(row.label).includes(SicratSearch.fold(query.trim())))
        }),row=>{
            invalidate();
            chosen.set(row.code,row);
            input.value='';
            const remove=document.createElement('button');
            remove.type='button';
            remove.className='btn btn-sm';
            remove.textContent=row.label+' ×';
            remove.setAttribute('aria-label','Quitar '+row.label);
            remove.onclick=()=>{invalidate();chosen.delete(row.code);remove.remove();};
            selected.append(remove);
        });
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
        for (const item of data.states) state.add(new Option(item.name,item.code));
        if (!data.states.length) node('status').textContent='La elección no tiene entidades autorizadas en Cartografía territorial.';
        if (data.states.length===1) {state.selectedIndex=1;await options();}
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
    const labels={new:'Nueva',registered:'Ya registrada',duplicate:'Duplicada',review:'En revisión'};
    const pagination=createPagination('#batch-table',()=>submit('preview'));
    pagination.limit=10;
    function filters() {
        return {table:true,...pagination.params(),status:node('category').value,search:node('search').value};
    }
    function makeSelection() {
        const mapping={};
        for (const select of node('columns').querySelectorAll('select')) {
            if (select.value!=='') mapping[select.dataset.key]=Number(select.value);
        }
        if (method.value==='file' && mapping.section===undefined) throw new Error('Relaciona primero las columnas del archivo.');
        const criteria=node('all').checked ? {} : Object.fromEntries([...controls].map(([key,chosen])=>[key,[...chosen.keys()]]));
        return {method:method.value,state:state.value,release,criteria,all:node('all').checked,mapping,...fileOptions()};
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
            ' · Nuevas: '+counts.new+' · Ya registradas: '+counts.registered+
            ' · Duplicadas: '+counts.duplicates+' · En revisión: '+counts.conflicts;
        const body=node('table').querySelector('tbody');
        body.replaceChildren();
        for (const row of result.rows) {
            const tr=document.createElement('tr');
            tr.dataset.code=row.code;
            tr.dataset.status=row.status;
            for (const value of [row.code,row.city ? row.city_code+' · '+row.city : 'Sin relación municipal',row.local || '—',row.federal || '—',labels[row.status]]) {
                const cell=document.createElement('td');
                cell.className='px-3.5 py-3 text-sm';
                cell.textContent=value;
                tr.append(cell);
            }
            if (row.message) {
                const explanation=paragraph(row.message,tr.lastElementChild);
                explanation.style.maxWidth='28rem';
                explanation.style.minWidth='12rem';
            }
            const actions=document.createElement('td');
            if (row.status==='review' && row.reviewable) {
                const button=document.createElement('button');
                button.type='button';button.className='btn btn-sm';button.textContent='Revisar';
                button.setAttribute('aria-label','Revisar sección '+row.code);
                button.onclick=()=>openReview(row.section);
                actions.append(button);
            } else actions.textContent='—';
            tr.append(actions);body.append(tr);
        }
        if (!result.rows.length) {
            const tr=document.createElement('tr'),cell=document.createElement('td');
            cell.colSpan=6;cell.textContent='Sin registros para esta búsqueda y categoría.';
            tr.append(cell);body.append(tr);
        }
        pagination.update(result.pagination);
        const {offset,total}=result.pagination;
        node('page-info').textContent=total ? 'Registros '+(offset+1)+'–'+Math.min(offset+pagination.limit,total)+' de '+total : '0 registros';
        preview=result.preview;
        confirm.hidden=!counts.new;
        confirm.textContent='Confirmar alta de '+counts.new+' secciones';
        node('excluded').hidden=!counts.conflicts;
        node('excluded').textContent=counts.conflicts+' pendientes de revisión quedarán excluidas. Las duplicadas se omiten y las ya registradas se conservan.';
    }
    async function submit(action) {
        revision++;
        try {if (!selection) selection=makeSelection();}
        catch(error) {node('status').textContent=error.message;return;}
        form.inert=node('result').inert=confirm.disabled=true;
        try {
            const result=await work(()=>request({...selection,...filters(),action,preview},selection.method==='file'));
            if (!result) return;
            render(result);
            if (action==='confirm') {
                const done=result.outcome;
                node('status').textContent='Alta completada. Registradas '+done.added+' · Previamente existentes '+done.existing+
                    ' · Omitidas '+done.omitted+' (incluye pendientes) · Pendientes de revisión '+done.review;
                confirm.hidden=true;
                GetSections();
                const updated=await request({...selection,...filters(),action:'preview'},selection.method==='file');
                render(updated);
            } else node('status').textContent='Vista previa. Encontradas '+result.summary.found+' secciones registrables.';
        } catch(error) {node('status').textContent=error.message;}
        finally {form.inert=node('result').inert=confirm.disabled=false;}
    }
    async function openReview(section) {
        node('review').hidden=true;
        const result=await work(()=>request({...selection,action:'review',section},selection.method==='file'));
        if (!result) return;
        review=result;
        node('review-title').textContent='Revisar sección '+result.section.code;
        node('review-data').replaceChildren();
        paragraph('Edición autorizada: INE '+result.edition.version+' · Corte '+(result.edition.cutoff || 'no informado'));
        paragraph('Original INE: municipio '+(result.official.municipality_code || '—')+' '+(result.official.municipality_name || 'sin dato')+
            ' · Distrito local '+(result.official.local || 'sin dato')+' · Distrito federal '+(result.official.federal || 'sin dato'));
        paragraph('Equivalencia operativa: '+(result.operative.municipality ? result.operative.municipality+' · '+result.operative.name : 'sin vínculo municipal')+
            (result.operative.section_override ? ' (equivalencia explícita de esta sección)' : ''));
        const physical=result.operative.physical;
        paragraph(physical ? 'Registro físico: municipio ID '+physical.municipio+' · Distrito local '+(physical.distrito_local ?? 'sin dato')+
            ' · Distrito federal '+(physical.distrito_federal ?? 'sin dato') : 'No existe un registro físico para esta sección en la entidad.');
        paragraph('Bloqueo: '+result.section.message);
        paragraph(result.explanation);
        paragraph(result.scope);
        const relationLabels={city:'Municipio',local:'Distrito local',federal:'Distrito federal'};
        for (const [type,relations] of Object.entries(result.official.relations)) for (const relation of relations) {
            const source=paragraph('Relación oficial · '+relationLabels[type]+': '+relation.code+
                (relation.destination ? '. ' : ' · Destino oficial no resuelto. '));
            try {
                const url=new URL(relation.evidence);
                if (!['https:','http:'].includes(url.protocol)) throw new Error('Fuente sin URL pública');
                const link=document.createElement('a');
                link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';
                link.className='underline';link.textContent='Ver evidencia oficial';
                source.append(link);
            } catch {source.append('Evidencia: '+relation.evidence);}
        }
        node('resolution').reset();
        node('candidate').replaceChildren(new Option('Selecciona un municipio operativo',''));
        for (const candidate of result.candidates) {
            node('candidate').add(new Option('ID '+candidate.id+' · '+candidate.name+' · Clave '+(candidate.code || 'sin clave'),candidate.id));
            paragraph('Candidato ID '+candidate.id+' · '+candidate.name+': '+candidate.evidence+
                ' '+candidate.group_count+' secciones elegibles sin otros conflictos en esta selección.');
        }
        node('resolution').hidden=!result.can_resolve;
        node('review').hidden=false;
        proposal();
        node('review').focus();
    }
    function proposal() {
        if (!review) return;
        const candidate=review.candidates.find(row=>row.id===Number(node('candidate').value));
        const count=candidate ? (node('group').checked ? candidate.group_count : 1) : 0;
        node('group').disabled=!candidate || candidate.group_count<2 || !candidate.individual;
        node('apply').disabled=!candidate?.individual;
        node('group-info').textContent=review.criterion+' Se aplicará a '+count+' secciones de esta selección.';
        node('acknowledgement').textContent='Confirmo el destino operativo, el criterio y la aplicación a '+count+' secciones de esta edición.';
        node('apply').textContent='Aplicar equivalencia a '+count+' secciones';
        node('acknowledged').checked=false;
    }
    node('candidate').onchange=()=>{node('group').checked=false;proposal();};
    node('group').onchange=proposal;
    node('review-close').onclick=()=>node('review').hidden=true;
    node('resolution').onsubmit=async event=>{
        event.preventDefault();
        if (!node('resolution').reportValidity()) return;
        const candidate=review.candidates.find(row=>row.id===Number(node('candidate').value));
        const payload={...selection,action:'resolve',section:review.section.section,review_token:review.token,candidate:candidate.id,
            justification:node('justification').value,group:node('group').checked,acknowledged:node('acknowledged').checked,
            expected_count:node('group').checked ? candidate.group_count : 1};
        form.inert=node('result').inert=confirm.disabled=true;
        try {
            const result=await work(()=>request(payload,selection.method==='file'));
            if (!result) return;
            node('review').hidden=true;
            await submit('preview');
            node('status').textContent=result.resolved+' equivalencias registradas y auditadas. Vista previa actualizada.';
        } finally {form.inert=node('result').inert=confirm.disabled=false;}
    };
    for (const key of ['category','limit']) node(key).onchange=()=>{
        pagination.limit=Number(node('limit').value);pagination.reset();node('review').hidden=true;submit('preview');
    };
    node('search').oninput=()=>{
        clearTimeout(searchTimer);
        searchTimer=setTimeout(()=>{pagination.reset();node('review').hidden=true;submit('preview');},300);
    };
    form.onsubmit=event=>{
        event.preventDefault();invalidate();pagination.reset();
        node('search').value='';node('category').value='all';submit('preview');
    };
    confirm.onclick=()=>submit('confirm');
})();
