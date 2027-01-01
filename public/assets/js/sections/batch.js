'use strict';

(() => {
    const node=id=>document.getElementById('batch-'+id);
    const form=node('form'), state=node('state'), method=node('method'), confirm=node('confirm');
    const fields={section:'Sección (obligatoria)',state:'Estado',city:'Municipio',local:'Distrito local',
        federal:'Distrito federal',type:'Tipo de distrito',district:'Número de distrito'};
    const controls=new Map();
    let release,preview,revision=0;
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
        node('result').replaceChildren();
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
    function details(label,rows) {
        if (!rows.length) return;
        const group=document.createElement('details'),title=document.createElement('summary'),list=document.createElement('p');
        title.textContent=label+' ('+rows.length+')';
        list.textContent=rows.join(' · ');
        list.style.overflowWrap='anywhere';
        group.append(title,list);
        node('result').append(group);
    }
    async function submit(action) {
        const file=method.value==='file';
        const mapping={};
        for (const select of node('columns').querySelectorAll('select')) {
            if (select.value!=='') mapping[select.dataset.key]=Number(select.value);
        }
        if (file && mapping.section===undefined) {node('status').textContent='Relaciona primero las columnas del archivo.';return;}
        const criteria=node('all').checked ? {} : Object.fromEntries([...controls].map(([key,chosen])=>[key,[...chosen.keys()]]));
        const payload={action,method:method.value,state:state.value,release,criteria,all:node('all').checked,mapping,preview,...fileOptions()};
        form.inert=confirm.disabled=true;
        try {
            const result=await work(()=>request(payload,file));
            if (!result) return;
            const counts=result.summary;
            const done=action==='confirm';
            node('status').textContent=(done ? 'Alta completada. ' : 'Vista previa. ')+
                'Encontradas '+counts.found+' · '+(done ? 'Habilitadas ' : 'Nuevas ')+counts.new+
                ' · Ya registradas '+counts.registered+' · Duplicados '+counts.duplicates+' · En revisión '+counts.conflicts;
            node('result').replaceChildren();
            details('Revisar antes de corregir o volver a importar',result.issues);
            details('Duplicados',result.duplicates);
            details(done ? 'Habilitadas' : 'Nuevas',result.numbers);
            details('Ya registradas',result.registered);
            preview=result.preview;
            confirm.hidden=done || !counts.new;
            confirm.textContent='Confirmar alta de '+counts.new+' secciones';
            if (done) GetSections();
        } finally {form.inert=confirm.disabled=false;}
    }
    form.onsubmit=event=>{event.preventDefault();invalidate();submit('preview');};
    confirm.onclick=()=>submit('confirm');
})();
