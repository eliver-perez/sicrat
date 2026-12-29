'use strict';

document.addEventListener('DOMContentLoaded',()=>{
    if (!document.getElementById('merge-panel')) return;
    const selected=new Map();
    const panel=document.getElementById('merge-panel');
    const content=$('#merge-content');
    const selection=$('#merge-selection');
    const action=(text,run)=>$('<button>',{type:'button',class:'btn'}).text(text).on('click',run);
    const line=text=>$('<p>').text(text);
    const api=(data,done)=>identityRequest('person-merges','post',data).done(response=>done(response.data)).fail(identityError);
    const organization=()=>$('#select-persons-organization').val() || null;
    const open=title=>{
        $('#merge-title').text(title);
        content.empty();
        if (!panel.open) panel.showModal();
    };

    $('#merge-close').on('click',()=>panel.close());
    function redraw() {
        selection.empty();
        for (const [id,title] of selected) {
            selection.append(action(title+' ×',()=>{selected.delete(id);redraw();}).attr('aria-label','Retirar '+title));
        }
        $('.merge-check').each(function(){this.checked=selected.has(this.value);});
        $('#merge-compare').text('Fusionar personas'+(selected.size?' ('+selected.size+')':''));
    }
    window.personMergeCheckbox=person=>$('<input>',{type:'checkbox',class:'merge-check',value:person.id,
        'aria-label':'Seleccionar '+person.name,'data-title':person.name,checked:selected.has(person.id)})[0].outerHTML
        .replace('type="checkbox"','type="checkbox" '+(selected.has(person.id)?'checked':''));
    $(document).on('change','.merge-check',function(){
        if (this.checked) selected.set(this.value,this.dataset.title);
        else selected.delete(this.value);
        redraw();
    });
    $('#merge-log').on('click',()=>api({action:'history',organization:organization()},data=>{
        open('Historial de fusiones');
        if (!data.history.length) content.append(line('Sin fusiones en esta elección.'));
        for (const row of data.history) {
            const block=$('<details>');
            block.append($('<summary>').text(row.codes.join(' + ')+' → '+row.codigo_persona));
            block.append(line(row.usuario+' · '+row.fecha_utc+' · '+row.origen),line(row.motivo),line(row.diferencias));
            content.append(block);
        }
    }));
    $('#merge-candidates').on('click',()=>{
        open('Posibles duplicados');
        const input=$('<input>',{type:'search',class:'form-input',placeholder:'Nombre o código','aria-label':'Buscar coincidencias'});
        const list=$('<div>');
        const load=(after=0)=>api({action:'candidates',organization:organization(),search:input.val(),after},data=>{
            list.empty();
            if (!data.pairs.length) list.append(line('Sin coincidencias en este grupo.'));
            for (const pair of data.pairs) {
                const row=$('<article>');
                const reasons=[...pair.reasons,...pair.conflicts].join(', ') || 'Datos insuficientes';
                row.append(line(pair.level+' · '+reasons));
                pair.ids.forEach((id,i)=>row.append(action(pair.names[i],()=>{panel.close();openPerson(id);})));
                row.append(action('Comparar',()=>{
                    pair.ids.forEach((id,i)=>selected.set(id,pair.names[i]));
                    redraw(); compare();
                }),action('Descartar',async()=>{
                    if (await window.SicratFeedback.confirm('¿Descartar este par de la lista de posibles duplicados?',{confirm:'Descartar'})) {
                        api({action:'dismiss',ids:pair.ids},()=>row.remove());
                    }
                }));
                list.append(row);
            }
            if (data.after) list.append(action('Revisar grupo siguiente',()=>load(data.after)));
        });
        input.on('keydown',e=>{if (e.key==='Enter') load();});
        content.append(input,action('Buscar',()=>load()),list);
        load();
    });

    function compare(main) {
        if (selected.size<2) {
            ShowToastMessage('Selecciona dos o más fichas en el listado.','warning');
            return;
        }
        const ids=[...selected.keys()];
        api({ids,main},preview=>{
            open('Fusionar personas');
            const form=$('<form>');
            const principal=$('<select>',{class:'form-input'});
            const records=Object.entries(preview.records);
            for (const [id,entry] of records) principal.append(new Option(entry.code+' · '+entry.name,id));
            principal.val(preview.main).on('change',()=>compare(principal.val()));
            form.append($('<label>').text('Registro principal').append(principal));
            const conflict=preview.conflicts.length>0;
            if (conflict) form.append(line('Hay diferencias importantes en la identificación. Podrían ser personas distintas. Revisa '+preview.conflicts.join(', ')+'.').addClass('merge-warning'));
            for (const block of preview.blocks) form.append(line(block).addClass('merge-warning'));
            const controls=new Map();
            const previewBox=$('<div>',{class:'merge-preview'});
            const grid=$('<div>',{class:'merge-grid'});
            for (const [key,options] of Object.entries(preview.options)) {
                const label=key==='address' ? 'Domicilio principal' : personLabels[key] || (key==='photo'?'Foto de perfil':key);
                const box=$('<label>').text(label);
                const field=$('<select>',{class:'form-input'});
                const correction=$('<input>',{class:'form-input',placeholder:'Corregir valor','aria-label':'Corregir '+label});
                const different=preview.required.includes(key);
                if (different) {
                    field.append(new Option('Selecciona el valor que se conservará',''));
                    field.prop('required',true);
                    box.addClass('merge-different');
                }
                for (const [id,value] of Object.entries(options)) {
                    field.append(new Option(preview.records[id].code+' · '+(key==='photo'?'Fotografía':value),id));
                    if (key==='photo') {
                        const holder=$('<div>').text(preview.records[id].code);
                        box.append(holder);
                        window.SicratPersonPhoto.mount(holder[0],{photo:value,editable:false});
                    }
                }
                if (!different && options[preview.main]) field.val(preview.main);
                box.append(field);
                if (!['section','photo','address'].includes(key)) box.append(correction);
                controls.set(key,{field,correction,options,label});
                grid.append(box);
            }
            function result() {
                const values=[];
                for (const [key,{field,correction,label,options}] of controls) {
                    const value=correction.val().trim() || (key==='photo' ? preview.records[field.val()]?.code : options[field.val()]);
                    values.push(label+' · '+(value || 'Por resolver'));
                }
                previewBox.empty().append($('<strong>').text('Ficha resultante · '+preview.records[preview.main].code),
                    line(values.join('   /   ')));
            }
            const reason=$('<textarea>',{class:'form-input',maxlength:500,required:conflict,placeholder:'Motivo de la fusión'});
            const same=$('<input>',{type:'checkbox',required:true});
            form.on('input change',result);
            result();
            form.append(grid,previewBox,$('<strong>').text('Relaciones que se consolidarán'),
                line(Object.entries(preview.counts).filter(([,n])=>n).map(([k,n])=>k.replaceAll('_',' ')+' · '+n).join(' / ')),
                $('<label>').text(conflict?'Justificación obligatoria':'Justificación').append(reason),
                $('<label>').append(same,document.createTextNode(' Verifiqué que es la misma persona. Se conservarán los valores elegidos y sus relaciones. Esta operación es irreversible.')));
            const submit=$('<button>',{type:'submit',class:'btn bg-primary text-white',disabled:Boolean(preview.blocks.length)}).text('Confirmar fusión');
            form.append(submit);
            form.on('submit',e=>{
                e.preventDefault();
                const choices={}, corrections={};
                for (const [key,{field,correction}] of controls) {
                    choices[key]=field.val();
                    if (correction.val().trim()) corrections[key]=correction.val().trim();
                }
                submit.prop('disabled',true);
                api({action:'merge',ids,main:preview.main,choices,corrections,snapshot:preview.snapshot,reason:reason.val(),
                    same:same.prop('checked'),confirm:true},()=>{
                    selected.clear();redraw();panel.close();GetPersons(true);
                    ShowToastMessage('Fusión registrada en el historial.','success');
                }).always(()=>submit.prop('disabled',false));
            });
            content.append(form); panel.scrollTop=0;
        });
    }
    $('#merge-compare').on('click',()=>compare());
    for (const row of document.querySelectorAll('tr.person-open[data-id]')) {
        if (!row.querySelector('.merge-check')) {
            const name=row.cells[2].textContent;
            row.cells[0].insertAdjacentHTML('afterbegin',window.personMergeCheckbox({name,id:row.dataset.id}));
        }
    }
});
