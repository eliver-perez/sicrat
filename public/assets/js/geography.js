'use strict';

window.SicratGeography = (() => {
    const canManage=document.currentScript.dataset.admin==='1';
    const root=document.currentScript.dataset.api;
    const make=(tag,css='',text='')=>{
        const node=document.createElement(tag);
        node.className=css;
        node.textContent=text;
        return node;
    };
    const button=(label,callback)=>{
        const control=make('button','btn btn-sm',label);
        control.type='button';
        control.onclick=callback;
        return control;
    };
    const api=async (params={},action='')=>{
        const response=await $.ajax({url:root+(action ? '/'+action : '?'+new URLSearchParams(params)),
            method:action ? 'POST' : 'GET',dataType:'json',contentType:'application/json',
            data:action ? JSON.stringify(params) : undefined});
        return response.data;
    };
    const message=error=>error.responseJSON?.message || 'Error al consultar el catálogo.';
    let context;
    const defaults=()=>context ??= api({action:'context'}).catch(error=>{context=null;throw error;});
    function search(parent,title,kind,params,onSelect,initial={},name='') {
        const wrap=make('div','min-w-0');
        const input=make('input','form-input');
        input.type='search';
        input.placeholder=kind==='colonia' ? 'Nombre o CP' : 'Buscar…';
        const value=make('input');
        value.type='hidden';
        if (name) value.name=name;
        const label=make('label','block',title);
        label.append(input);
        wrap.append(label,value);
        parent.append(wrap);
        let current;
        function set(row,notify=true) {
            close();
            current=row;
            value.value=row?.id || '';
            input.value=row?.label || row?.name || '';
            input.setCustomValidity('');
            if (notify) onSelect(row);
        }
        async function load(query,offset) {
            let options=params();
            if (!options && kind==='colonia' && /^\d{5}$/.test(query)) options={};
            if (!options) return;
            const rows=await api({...options,kind,search:query,offset});
            return {rows,next:rows.length===50 ? offset+50 : null};
        }
        const {show,close}=SicratSearch.connect(input,title,load,set,{
            query:()=>current ? '' : input.value,
            clear:()=>{
                if (current) {
                    current=null;
                    value.value='';
                    onSelect(null);
                }
                input.setCustomValidity(input.value ? 'Selecciona un resultado del catálogo.' : '');
            },
            error:error=>input.placeholder=message(error)
        });
        set(initial,false);
        return {wrap,input,value,set,show,get row(){return current;}};
    }

    function territory(parent,person={},onlyCity=false) {
        const fields=make('div','ux-form-grid ux-full');
        parent.append(fields);
        const current=person.location || {};
        const status=make('p','ux-help ux-full');
        status.setAttribute('role','status');
        const form=parent.closest('form');
        const postal=()=>form?.querySelector('[name=postal_code]');
        let locality,neighborhood,municipality,editing=false;
        const initial=(id,label)=>id ? {id,name:label} : null;
        const state=search(fields,'Estado','estado',()=>({}),()=>{
            editing=true;
            municipality.set(null);
        },initial(current.state,current.estado),onlyCity?'':'state');
        municipality=search(fields,'Municipio','municipio',()=>state.value.value ? {state:state.value.value} : null,()=>{
            editing=true;
            locality?.set(null,false);
            neighborhood?.set(null,false);
            status.textContent='';
        },initial(current.municipality,current.municipio),onlyCity?'':'municipality');
        const params=()=>municipality.value.value ? {municipality:municipality.value.value} : null;
        function notice() {
            const cp=postal()?.value;
            const row=neighborhood.row;
            if (row?.codes && row.codes.includes(', ')) {
                status.textContent=cp && !row.codes.split(', ').includes(cp)
                    ? 'Se conservará el CP capturado. Códigos asociados · '+row.codes
                    : 'Códigos asociados · '+row.codes;
                return;
            }
            const expected=row?.cp;
            status.textContent=expected && cp && cp!==expected ? 'El catálogo indica '+expected+'. Se conservará el CP capturado.' : '';
        }
        if (!onlyCity) {
            neighborhood=search(fields,'Colonia','colonia',()=>params() && {...params(),locality:locality?.value.value || ''},row=>{
                if (row?.municipality && !municipality.value.value) {
                    state.set({id:row.state,name:row.estado},false);
                    municipality.set({id:row.municipality,name:row.municipio},false);
                }
                if (row?.locality) locality.set({id:row.locality,name:row.localidad},false);
                if (row?.cp && postal() && !postal().value) postal().value=row.cp;
                notice();
            },person.neighborhood ? {id:person.neighborhood,cp:current.cp,label:current.neighborhood+' ['+(current.cp || 'Sin CP')+']'} : null,'neighborhood');
            locality=search(fields,'Localidad (opcional)','localidad',params,row=>{
                if (neighborhood.row?.locality && row?.id!=neighborhood.row.locality) neighborhood.set(null);
            },initial(person.locality,current.localidad),'locality');
            const editor=make('div','ux-full');
            function create(kind,field) {
                if (!params()) {status.textContent='Elige primero estado y municipio.';return;}
                editor.replaceChildren();
                const name=make('input','form-input'), cp=make('input','form-input');
                name.maxLength=150;
                name.placeholder='Nombre de la '+kind;
                name.value=field.value.value ? '' : field.input.value;
                cp.maxLength=5;
                cp.placeholder='CP de catálogo (opcional)';
                cp.inputMode='numeric';
                const group=make('div','ux-form-grid');
                const city=municipality.value.value;
                const submit=button('Guardar '+kind,async()=>{
                    submit.disabled=true;
                    try {
                        const result=await api({kind,municipality:city,locality:locality.value.value,cp:cp.value,
                            name:name.value,person:person.id || null},'capture');
                        if (city===municipality.value.value) field.set({...result,label:result.name+' ['+(result.cp || 'Sin CP')+']'});
                        editor.replaceChildren();
                    } catch (error) {status.textContent=message(error);}
                    finally {submit.disabled=false;}
                });
                group.append(name,cp,submit,button('Cancelar',()=>editor.replaceChildren()));
                editor.append(group);
                name.focus();
            }
            for (const [field,kind] of [[neighborhood,'colonia'],[locality,'localidad']]) {
                field.wrap.append(button('Crear nueva '+kind,()=>create(kind,field)));
            }
            fields.append(editor,status);
            if (person.pending_geography) fields.append(make('p','ux-full ux-help','Referencia pendiente · '+Object.values(person.pending_geography).filter(Boolean).join(' · ')));
            queueMicrotask(()=>{
                const cp=postal();
                if (!cp) return;
                cp.maxLength=5;
                cp.oninput=()=>{
                    notice();
                    if (/^\d{5}$/.test(cp.value) && !neighborhood.value.value) neighborhood.show(cp.value);
                };
                notice();
            });
        }
        async function preset(options) {
            const data=await defaults();
            if (editing || !fields.isConnected || state.input.value) return;
            const values=options ?? data.defaults;
            const stateRow=data.states.find(row=>row.id==values.state);
            state.set(stateRow && {id:stateRow.id,name:stateRow.estado},false);
            municipality.set(null,false);
            if (!stateRow || !values.municipality) return;
            const rows=await api({kind:'municipio',state:stateRow.id,id:values.municipality});
            if (!editing && rows.length===1 && state.value.value==stateRow.id) municipality.set(rows[0],false);
        }
        if (!person.id && !onlyCity) preset().catch(error=>status.textContent=message(error));
        return {state,municipality,preset:options=>{state.set(null,false);editing=false;return preset(options).catch(error=>status.textContent=message(error));}};
    }

    function mapping(block,selector,templates) {
        const box=make('fieldset','ux-full my-3');
        box.append(make('legend','font-semibold','Domicilios del archivo'));
        const controls=territory(box,{},true);
        const options={};
        for (const [key,label] of Object.entries({defaults:'Usar predeterminados cuando falten datos',create:'Crear colonias faltantes al procesar',complete:'Completar CP con una coincidencia única'})) {
            const field=make('label','block my-2');
            options[key]=make('input');
            options[key].type='checkbox';
            field.append(options[key],document.createTextNode(' '+label));
            box.append(field);
        }
        block.append(box);
        function restore() {
            const settings=selector.value==='' ? {} : templates[Number(selector.value)].geography || {};
            controls.preset(Object.keys(settings).length ? settings : undefined);
            for (const [key,input] of Object.entries(options)) input.checked=Boolean(settings[key]);
        }
        selector.addEventListener('change',restore);
        queueMicrotask(restore);
        return ()=>({state:controls.state.value.value || 0,municipality:controls.municipality.value.value || 0,
            ...Object.fromEntries(Object.entries(options).map(([key,control])=>[key,control.checked]))});
    }

    async function groups(parent,operation) {
        const box=make('details','ux-full card p-3 my-3');
        parent.prepend(box);
        const summary=make('summary','font-semibold','Revisar referencias geográficas del lote');
        box.append(summary);
        async function load(input={}) {
            try {
                const rows=await operation(input);
                box.replaceChildren(summary);
                if (!rows.length) box.append(make('p','ux-help','Sin decisiones pendientes.'));
                for (const row of rows) {
                    const raw=JSON.parse(row.original), proposal=JSON.parse(row.propuesta);
                    const line=make('div','ux-form-grid my-3');
                    const reference=[raw.neighborhood,raw.locality,raw.postal_code,raw.municipality,raw.state].filter(Boolean);
                    line.append(make('strong','ux-full',reference.join(' · ')+' · '+row.total+(Number(row.total)===1?' fila · ':' filas · ')+proposal.reason));
                    const controls=territory(line,{},true);
                    const area=search(line,'Vincular colonia','colonia',()=>controls.municipality.value.value ? {municipality:controls.municipality.value.value} : null,()=>{});
                    controls.municipality.input.addEventListener('input',()=>area.set(null,false));
                    controls.state.input.addEventListener('input',()=>area.set(null,false));
                    const name=make('input','form-input');
                    name.placeholder='Nombre corregido para alta';
                    name.value=raw.neighborhood || '';
                    const send=action=>load({key:row.clave,action,municipality:controls.municipality.value.value || 0,
                        neighborhood:area.value.value,name:name.value,remember:remember.checked});
                    const remember=make('input');
                    remember.type='checkbox';
                    const label=make('label','ux-help');
                    label.append(remember,document.createTextNode(' Guardar equivalencia en el catálogo (administración)'));
                    label.hidden=!canManage;
                    name.setAttribute('aria-label','Nombre para alta de colonia');
                    line.append(name,label,button('Vincular grupo',()=>send('link')),button('Corregir municipio',()=>send('correct')),button('Crear colonia',()=>send('create')),button('Dejar pendiente',()=>send('pending')));
                    if (!raw.neighborhood) label.hidden=true;
                    box.append(line);
                    controls.preset(proposal.fields).then(()=>{
                        if (/^\d{5}$/.test(raw.postal_code || '') && controls.municipality.value.value) {
                            area.input.placeholder='Nombre o CP · '+raw.postal_code;
                        }
                    });
                }
            } catch (error) {box.append(make('p','text-danger',message(error)));}
        }
        box.ontoggle=()=>{if (box.open) load();};
    }
    return {canManage,api,search,territory,mapping,groups,make,button,message};
})();
