'use strict';

(() => {
    const {api,territory,search,make,button,message}=window.SicratGeography;
    const admin=window.SicratGeography.canManage;
    const el=id=>document.getElementById('geo-'+id);
    const filters=territory(el('filters'),{},true);
    const selected=new Map();
    const kind=()=>el('kind').value;
    const city=()=>filters.municipality.value.value;
    let offset=0,version=0;
    const editor=el('editor'), notice=el('notice');
    const action=(title,handle)=>button(title,async event=>{
        event.currentTarget.disabled=true;
        try {await handle();}
        catch (error) {notice.textContent=message(error);}
        finally {event.target.disabled=false;}
    });
    const field=(parent,label,value='',type='text')=>{
        const wrap=make('label','block',label);
        const control=make(type==='select' ? type : 'input','form-input');
        if (type!=='select') {control.type=type;control.value=value || '';}
        wrap.append(control);
        parent.append(wrap);
        return control;
    };
    async function save(values,operation='save') {
        await api(values,operation);
        selected.clear();
        editor.replaceChildren();
        await list();
        notice.textContent='Cambios guardados.';
    }
    function edit(row={}) {
        if (!row.id && !city()) {notice.textContent='Selecciona el municipio para el alta.';return;}
        const form=make('form','ux-form-grid');
        const type=kind(), municipality=row.municipality || city();
        form.append(make('h6','ux-full',row.id ? 'Editar '+type+' · '+row.municipio : 'Nueva '+type));
        const name=field(form,'Nombre',row.name),cp=field(form,'Código postal del catálogo',row.cp);
        name.required=true;
        name.maxLength=150;
        cp.maxLength=5;
        cp.pattern='[0-9]{5}';
        const place=type==='colonia' && search(form,'Localidad opcional','localidad',()=>({municipality}),()=>{},
            row.locality ? {id:row.locality,name:row.localidad} : null);
        const aliases=field(form,'Equivalencias separadas por coma · nombre [CP]',(row.aliases || []).map(a=>a.alias+(a.cp?' ['+a.cp+']':'')).join(', '));
        const active=field(form,'Disponible en captura','','checkbox');
        active.checked=row.activo!=0;
        const submit=make('button','btn bg-primary text-white','Guardar');
        submit.type='submit';
        form.append(submit,button('Cancelar',()=>editor.replaceChildren()));
        form.onsubmit=async event=>{
            event.preventDefault();
            submit.disabled=true;
            try {
                const entries=aliases.value.split(',').filter(a=>a.trim()).map(a=>{
                    const parts=a.trim().match(/^(.*?)(?:\s*\[(\d{5})\])?$/);
                    return {name:parts[1],cp:parts[2] || ''};
                });
                await save({kind:type,id:row.id || 0,municipality,name:name.value,cp:cp.value,locality:place?.value.value || null,
                    active:Number(active.checked),aliases:entries});
            } catch (error) {notice.textContent=message(error);}
            finally {submit.disabled=false;}
        };
        editor.replaceChildren(form);
        name.focus();
    }
    function compare() {
        const items=[...selected.values()];
        if (items.length<2) {notice.textContent='Marca dos o más registros del mismo municipio.';return;}
        const form=make('div','ux-form-grid');
        const inputs={};
        const labels={target:'Principal',name:'Conservar nombre',codigo_postal:'Conservar CP'};
        if (kind()==='colonia') labels.localidad='Conservar localidad';
        const preview=make('div','ux-full');
        for (const [key,label] of Object.entries(labels)) {
            const control=inputs[key]=field(form,label,'','select');
            for (const item of items) {
                const value=key==='codigo_postal' ? item.cp || 'Sin CP' : key==='localidad' ? item.localidad || 'Sin localidad' : item.label;
                control.add(new Option('#'+item.id+' · '+value,item.id));
            }
            control.onchange=()=>preview.replaceChildren();
        }
        const reason=field(form,'Justificación (obligatoria si cambia el CP)');
        form.append(action('Ver impacto',async()=>{
            const {target,name,...keep}=Object.fromEntries(Object.entries(inputs).map(([key,item])=>[key,item.value]));
            keep[kind()]=name;
            const payload={kind:kind(),ids:items.map(item=>item.id),target,keep};
            const result=await api(payload,'merge');
            const counts=Object.entries(result.references).filter(([,value])=>typeof value!=='object').map(([key,count])=>count+' '+key);
            preview.replaceChildren(make('p','ux-help','Reasignaciones · '+counts.join(' · ')));
            if (result.references.collisions?.length) {
                for (const row of result.references.collisions) preview.append(make('p','ux-help','Conciliar primero '+row.colonia+' · '+row.ids));
                return;
            }
            preview.append(make('p','my-2','Los códigos postales particulares se conservan. La fusión es irreversible.'),
                action('Confirmar fusión',()=>save({...payload,reason:reason.value,token:result.token,confirm:true},'merge')));
        }),button('Cancelar',()=>editor.replaceChildren()),preview);
        editor.replaceChildren(form);
    }
    function reviewSource(row) {
        const box=make('div','ux-form-grid');
        const key=row.entidad+row.clave+row.asentamiento;
        box.append(make('h6','ux-full',key+' · '+row.tipo+' · '+row.nombre+' ['+row.cp+']'),
            make('p','ux-full ux-help',row.local_name ? 'Catálogo local · '+row.local_name+' ['+(row.local_cp || 'Sin CP')+']' : 'Sin asociación confirmada'),
            make('p','ux-full ux-help','SHA-256 · '+row.archivo));
        const note=field(box,'Observación y fuente de la revisión',row.nota);
        note.maxLength=500;
        box.append(action('Registrar revisión',()=>save({reference:key,note:note.value},'annotate')),
            button('Cerrar',()=>editor.replaceChildren()));
        editor.replaceChildren(box);
        note.focus();
    }
    async function list() {
        const request=++version;
        const type=kind(), review=type==='review', writable=admin && ['colonia','localidad'].includes(type);
        notice.textContent='Consultando…';
        el('actions').replaceChildren();
        try {
            const rows=await api({admin:Number(admin),browse:1,kind:type,state:filters.state.value.value,municipality:city(),
                search:el('query').value,offset,action:review ? 'review' : 'search'});
            if (version!==request) return;
            const table=make('table','table w-full');
            const header=make('tr');
            const labels=review ? ['Entidad y municipio','Asentamiento','CP','Edición','Revisión','Acciones'] :
                writable ? ['Elegir','Nombre','Municipio','CP','Localidad','Origen','Acciones'] : ['Nombre','Estado'];
            for (const title of labels) header.append(make('th','text-left p-2',title));
            table.createTHead().append(header);
            const body=table.createTBody();
            for (const row of rows) {
                const line=body.insertRow();
                function cell(value) {
                    const node=line.insertCell();
                    node.className='p-2';
                    if (value instanceof Node) node.append(value); else node.textContent=value || '—';
                }
                if (review) {
                    [row.entidad+row.clave+' · '+row.municipio_fuente,row.nombre,row.cp,row.edicion,row.revision].forEach(cell);
                    cell(button(row.nota ? 'Ver revisión' : 'Revisar',()=>reviewSource(row)));
                    continue;
                }
                if (writable) {
                    const mark=make('input');
                    mark.type='checkbox';
                    mark.checked=selected.has(row.id);
                    mark.disabled=!Number(row.activo);
                    mark.setAttribute('aria-label','Seleccionar '+row.label);
                    mark.onchange=()=>{
                        if (mark.checked) selected.set(row.id,row); else selected.delete(row.id);
                        editor.replaceChildren();
                        merge.textContent='Fusionar ('+selected.size+')';
                    };
                    cell(mark);
                }
                cell(!admin ? row.label : row.name+(row.activo==0?' · Inactiva':''));
                if (writable) {
                    cell(row.municipio+' · '+row.estado);
                    cell(row.codes || row.cp || 'Sin CP');
                    cell(row.localidad);
                    cell([row.origen,row.edition].filter(Boolean).join(' · '));
                    cell(button('Editar',()=>edit(row)));
                } else cell(row.estado);
            }
            const merge=button('Fusionar ('+selected.size+')',compare);
            if (writable) el('actions').append(button('Nueva '+type,()=>edit()),merge);
            el('list').replaceChildren(table);
            el('pages').replaceChildren();
            if (offset) el('pages').append(button('Anterior',()=>{offset-=50;list();}));
            if (rows.length===50) el('pages').append(button('Siguiente',()=>{offset+=50;list();}));
            notice.textContent=rows.length ? 'Registros '+(offset+1)+' a '+(offset+rows.length) : 'Sin registros';
        } catch (error) {notice.textContent=message(error);}
    }
    let timer;
    const filter=()=>{
        selected.clear();
        editor.replaceChildren();
        clearTimeout(timer);
        offset=0;
        timer=setTimeout(list,250);
    };
    el('kind').onchange=filter;
    el('query').oninput=filter;
    el('filters').addEventListener('click',event=>{if(event.target.closest('[role=option]')) filter();});
    el('filters').addEventListener('input',event=>{if (event.target.type==='search') filter();});
    document.getElementById('administration-tab-geography').addEventListener('click',list);
})();
